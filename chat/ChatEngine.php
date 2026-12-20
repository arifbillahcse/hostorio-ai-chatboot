<?php

declare(strict_types=1);

namespace Hostorio\Chat;

use Hostorio\Chat\Tools\ToolRegistry;
use Hostorio\Chat\Tools\ToolResult;
use Hostorio\Context\ContextBuilder;
use Hostorio\Context\CustomerIdentity;
use Hostorio\Core\Config;
use Hostorio\Core\CostGuard;
use Hostorio\Core\Logger;
use Hostorio\Core\Mailer;
use Hostorio\Llm\Classification;
use Hostorio\Llm\LlmException;
use Hostorio\Llm\LlmRequest;
use Hostorio\Llm\LlmResponse;
use Hostorio\Llm\LlmRouter;
use Hostorio\Llm\QueryClassifier;
use Hostorio\Llm\ToolCall;
use Throwable;

/**
 * The chat pipeline: question in, grounded answer out.
 *
 * Order of work, and why:
 *
 *  1. Resolve identity (Phase 4) — everything downstream depends on whether
 *     account data and tools are permitted.
 *  2. Load history — so follow-ups like "and the price?" make sense.
 *  3. Classify (Phase 2) — but with tools folded in: a question that could
 *     lead to an action must go to a tool-capable provider regardless of how
 *     the keywords read.
 *  4. Build context (Phase 4).
 *  5. Call the model, running the tool loop if it asks for tools.
 *  6. Persist both turns.
 *
 * Persistence deliberately happens after a successful answer. Saving the
 * question before the call would leave orphaned user turns whenever a provider
 * fails, and those corrupt the alternation of future history windows.
 */
final class ChatEngine
{
    private readonly LlmRouter $router;
    private readonly ContextBuilder $contextBuilder;
    private readonly ToolRegistry $tools;
    private readonly SystemPrompt $systemPrompt;
    private readonly QueryClassifier $classifier;
    private readonly ?ConversationStore $conversations;
    private readonly string $visitorName;
    private readonly string $visitorEmail;
    private readonly string $visitorDepartment;

    public function __construct(
        ?LlmRouter $router = null,
        ?ContextBuilder $contextBuilder = null,
        ?ToolRegistry $tools = null,
        ?ConversationStore $conversations = null,
        ?SystemPrompt $systemPrompt = null,
        ?QueryClassifier $classifier = null,
        string $visitorName = '',
        string $visitorEmail = '',
        string $visitorDepartment = '',
    ) {
        $this->router         = $router ?? new LlmRouter();
        $this->contextBuilder = $contextBuilder ?? new ContextBuilder();
        $this->tools          = $tools ?? ToolRegistry::make();
        $this->systemPrompt   = $systemPrompt ?? new SystemPrompt();
        $this->classifier     = $classifier ?? new QueryClassifier();
        $this->conversations  = $conversations;
        $this->visitorName = $visitorName;
        $this->visitorEmail = $visitorEmail;
        $this->visitorDepartment = $visitorDepartment;
    }

    /**
     * Answer a question.
     *
     * @throws LlmException when no provider could produce an answer
     */
    public function ask(
        string $message,
        CustomerIdentity $identity,
        ?string $conversationPublicId = null,
        string $clientIp = ''
    ): ChatReply {
        /*
         * Check spend before doing any work. Placed here rather than after
         * retrieval so a runaway does not keep paying for embeddings and
         * database reads on requests that will be refused anyway.
         */
        if (CostGuard::shouldBlock()) {
            throw new LlmException(
                'Spending limit reached; refusing new requests.',
                'cost-guard',
                0,
                'budget_exceeded',
                false
            );
        }

        $conversationId = null;
        $publicId       = null;
        $history        = [];

        if ($this->conversations !== null) {
            try {
                $conversation = $this->conversations->resumeOrCreate(
                    $conversationPublicId,
                    $identity,
                    ConversationStore::clientKey($clientIp)
                );

                $conversationId = $conversation['id'];
                $publicId       = $conversation['public_id'];
            } catch (Throwable $e) {
                // Persistence is an enhancement, not a prerequisite. A database
                // that is down should cost the customer their history, not their
                // answer — so carry on stateless rather than failing the request.
                Logger::error('Conversation storage failed; answering without history', [
                    'error' => $e->getMessage(),
                ]);

                $conversationId = null;
                $publicId       = null;
                $history        = [];
            }

            /*
             * Metadata and history are best-effort extras on top of an already
             * -resolved conversation id. Either one throwing must not discard
             * the id itself — that would make the reply un-resumable over a
             * failure that has nothing to do with identifying the thread.
             */
            if ($conversationId !== null) {
                if (!$conversation['resumed'] && ($this->visitorName || $this->visitorEmail)) {
                    try {
                        $this->conversations->setVisitorMetadata(
                            $conversationId,
                            $this->visitorName,
                            $this->visitorEmail,
                            $this->visitorDepartment
                        );
                    } catch (Throwable $e) {
                        Logger::error('Storing visitor metadata failed', ['error' => $e->getMessage()]);
                    }
                }

                if (!$conversation['resumed']) {
                    $this->notifyNewConversation($publicId, $message);
                }

                if ($conversation['resumed']) {
                    try {
                        $history = $this->conversations->history($conversationId);
                    } catch (Throwable $e) {
                        Logger::error('Loading conversation history failed', ['error' => $e->getMessage()]);
                        $history = [];
                    }
                }
            }
        }

        /*
         * An agent has taken this thread over. Generating an AI answer on
         * top of theirs would mean two replies arriving for one question —
         * worse than the customer just waiting — so the model is never
         * called at all; only the question is stored, for the agent to see.
         *
         * Checked defensively, same as the storage calls above: an unmigrated
         * database (phase7.sql not yet applied) must not take the whole chat
         * down over a feature the customer never asked for.
         */
        $humanHandled = false;

        if ($conversationId !== null) {
            try {
                $humanHandled = $this->conversations->isHumanHandled($conversationId);
            } catch (Throwable $e) {
                Logger::error('Checking human-handoff status failed', ['error' => $e->getMessage()]);
            }
        }

        if ($humanHandled) {
            $reply = new ChatReply(
                text: (string) Config::get(
                    'chat.human_handoff_message',
                    "Thanks — I've passed this along to our support team and they'll reply here shortly."
                ),
                conversationId: $publicId,
                provider: 'human',
                model: 'handoff',
                queryType: 'human_handoff',
                costUsd: 0.0,
                inputTokens: 0,
                outputTokens: 0,
                contextTokens: 0,
            );

            $this->persist($conversationId, $message, $reply, 0);

            return $reply;
        }

        $context = $this->contextBuilder->build($message, $identity);

        $toolDefinitions = $this->tools->definitionsFor($identity);

        $system = $this->systemPrompt->build($context, $identity, $toolDefinitions !== []);

        $messages = array_merge($history, [['role' => 'user', 'content' => $message]]);

        $classification = $this->classify($message, $toolDefinitions !== []);

        $rule = Config::get('routing.rules.' . $classification->type, []);

        $request = new LlmRequest(
            messages: $messages,
            system: $system,
            maxTokens: (int) (is_array($rule) ? ($rule['max_tokens'] ?? 1024) : 1024),
            temperature: $this->temperature(),
            tools: $toolDefinitions,
            thinking: (bool) (is_array($rule) ? ($rule['thinking'] ?? false) : false),
        );

        $outcome = $this->runWithTools($request, $classification, $identity, $conversationId);

        /*
         * An empty answer is a failure, not an answer.
         *
         * Reasoning models bill their thinking against the output budget while
         * producing no visible text, so a budget that runs out mid-thought
         * returns success, a "length" stop reason, a real token charge — and
         * nothing to say. Rendering that verbatim shows the customer a blank
         * bubble and records it as a good reply, which hides the fault from the
         * transcripts and the dashboard alike. Better to fail loudly, so the
         * widget offers a retry and the log names the cause.
         */
        if (trim($outcome['response']->text) === '') {
            Logger::error('Model returned an empty answer', [
                'provider'      => $outcome['response']->provider,
                'model'         => $outcome['response']->model,
                'stop_reason'   => $outcome['response']->stopReason,
                'truncated'     => $outcome['response']->wasTruncated(),
                'max_tokens'    => $request->maxTokens,
                'output_tokens' => $outcome['response']->outputTokens,
                'query_type'    => $classification->type,
            ]);

            throw new LlmException(
                $outcome['response']->wasTruncated()
                    ? 'The model ran out of output budget before writing an answer. '
                      . 'Raise max_tokens for this question type in Admin → Routing.'
                    : 'The model returned an empty answer.',
                $outcome['response']->provider,
                0,
                'empty_response',
                false
            );
        }

        $reply = new ChatReply(
            text: $outcome['response']->text,
            conversationId: $publicId,
            provider: $outcome['response']->provider,
            model: $outcome['response']->model,
            queryType: $classification->type,
            costUsd: $outcome['cost'],
            inputTokens: $outcome['input_tokens'],
            outputTokens: $outcome['output_tokens'],
            contextTokens: $context->estimatedTokens,
            sources: $context->sourcesUsed,
            toolCalls: $outcome['tool_calls'],
            truncated: $outcome['response']->wasTruncated(),
        );

        $this->persist($conversationId, $message, $reply, $context->estimatedTokens);

        return $reply;
    }

    /**
     * Classify, then force a tool-capable route when tools are on the table.
     *
     * Without this a question like "my site is down, can you restart it?" could
     * classify as troubleshooting and land on a provider that cannot call
     * tools — which would answer in prose while the action silently never
     * happened. Offering tools and then routing somewhere that ignores them is
     * worse than not offering them at all.
     */
    private function classify(string $message, bool $hasTools): Classification
    {
        $classification = $this->classifier->classify($message);

        if ($hasTools && $classification->type === Classification::SIMPLE) {
            return new Classification(
                Classification::COMPLEX,
                $classification->reason . '; upgraded because tools are available'
            );
        }

        return $classification;
    }

    /**
     * Call the model, servicing tool calls until it produces a final answer.
     *
     * The iteration cap is a cost control as much as a safety one: each round
     * is a full paid request, and a model that keeps re-calling a failing tool
     * would otherwise bill indefinitely.
     *
     * @return array{response: LlmResponse, cost: float, input_tokens: int, output_tokens: int, tool_calls: array<int, array<string, mixed>>}
     */
    private function runWithTools(
        LlmRequest $request,
        Classification $classification,
        CustomerIdentity $identity,
        ?int $conversationId
    ): array {
        $maxRounds = max(1, (int) Config::get('chat.tools.max_rounds', 3));

        $cost         = 0.0;
        $inputTokens  = 0;
        $outputTokens = 0;
        $toolCalls    = [];

        $messages = $request->messages;

        for ($round = 1; $round <= $maxRounds; $round++) {
            $current = new LlmRequest(
                messages: $messages,
                system: $request->system,
                maxTokens: $request->maxTokens,
                temperature: $request->temperature,
                tools: $request->tools,
                thinking: $request->thinking,
            );

            $response = $this->router->route($current, $classification);

            $cost         += $response->costUsd;
            $inputTokens  += $response->inputTokens;
            $outputTokens += $response->outputTokens;

            if (!$response->hasToolCalls()) {
                return [
                    'response'      => $response,
                    'cost'          => $cost,
                    'input_tokens'  => $inputTokens,
                    'output_tokens' => $outputTokens,
                    'tool_calls'    => $toolCalls,
                ];
            }

            if ($round === $maxRounds) {
                // Out of rounds with tool calls still pending. Returning the
                // partial text would imply the actions happened, so say
                // plainly that they did not.
                Logger::warning('Tool loop hit its round limit', ['rounds' => $maxRounds]);

                return [
                    'response' => $response->with([
                        'text' => trim($response->text) !== ''
                            ? $response->text
                            : 'I was not able to finish that. Nothing has been changed. '
                            . 'Please open a support ticket so a human can take a look.',
                    ]),
                    'cost'          => $cost,
                    'input_tokens'  => $inputTokens,
                    'output_tokens' => $outputTokens,
                    'tool_calls'    => $toolCalls,
                ];
            }

            // Echo the assistant turn back verbatim — a tool_result must be
            // preceded by the tool_use it answers, or the API rejects the turn.
            $assistantBlocks = [];

            if (trim($response->text) !== '') {
                $assistantBlocks[] = ['type' => 'text', 'text' => $response->text];
            }

            $resultBlocks = [];

            foreach ($response->toolCalls as $call) {
                $assistantBlocks[] = [
                    'type'  => 'tool_use',
                    'id'    => $call->id,
                    'name'  => $call->name,
                    'input' => $call->input,
                ];

                $result = $this->tools->execute($call->name, $call->input, $identity, $conversationId);

                $toolCalls[] = [
                    'name'    => $call->name,
                    'outcome' => $result->outcome,
                ];

                $resultBlocks[] = [
                    'type'        => 'tool_result',
                    'tool_use_id' => $call->id,
                    'content'     => $result->message,
                    'is_error'    => $result->isError,
                ];
            }

            if ($assistantBlocks === []) {
                // Nothing to echo back means we cannot form a valid next turn.
                return [
                    'response'      => $response,
                    'cost'          => $cost,
                    'input_tokens'  => $inputTokens,
                    'output_tokens' => $outputTokens,
                    'tool_calls'    => $toolCalls,
                ];
            }

            $messages[] = ['role' => 'assistant', 'content' => $assistantBlocks];
            $messages[] = ['role' => 'user', 'content' => $resultBlocks];
        }

        throw new LlmException('Tool loop ended without a response.', 'chat', 0, 'tool_loop_failed', false);
    }

    private function persist(?int $conversationId, string $question, ChatReply $reply, int $contextTokens): void
    {
        if ($this->conversations === null || $conversationId === null) {
            return;
        }

        try {
            $this->conversations->addMessage($conversationId, 'user', $question);

            $this->conversations->addMessage($conversationId, 'assistant', $reply->text, [
                'provider'       => $reply->provider,
                'model'          => $reply->model,
                'query_type'     => $reply->queryType,
                'input_tokens'   => $reply->inputTokens,
                'output_tokens'  => $reply->outputTokens,
                'cost_usd'       => $reply->costUsd,
                'context_tokens' => $contextTokens,
            ]);

            $this->conversations->ensureTitle($conversationId, $question);
        } catch (Throwable $e) {
            // The customer already has their answer; losing the transcript is
            // not worth turning a good reply into an error.
            Logger::error('Could not persist conversation turn', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Ping the team the moment a brand-new conversation starts — separate
     * from, and off by default unlike, the "Talk to a human" escalation
     * email. Best-effort: a mail failure here must never turn a perfectly
     * good first answer into an error for the customer.
     */
    private function notifyNewConversation(?string $publicId, string $message): void
    {
        if ($publicId === null || !Config::get('notifications.notify_new_conversation', false)) {
            return;
        }

        $to = trim((string) Config::get('notifications.escalation_email', ''));

        if ($to === '') {
            return;
        }

        try {
            $adminUrl = rtrim((string) Config::get('app.url', ''), '/') . '/admin/conversations?id=' . $publicId;
            $who      = trim($this->visitorName . ($this->visitorEmail !== '' ? " ({$this->visitorEmail})" : ''));

            Mailer::send(
                $to,
                'New chat conversation started — ' . Config::get('app.name', 'Hostorio AI Chatbot'),
                "A new conversation just started in the chat widget"
                . ($who !== '' ? " with {$who}" : '') . ".\n\n"
                . "Their first message:\n{$message}\n\n"
                . "View the conversation: {$adminUrl}"
            );
        } catch (Throwable $e) {
            Logger::error('New-conversation notification failed', ['error' => $e->getMessage()]);
        }
    }

    private function temperature(): ?float
    {
        $temperature = Config::get('routing.temperature');

        return is_numeric($temperature) ? (float) $temperature : null;
    }
}
