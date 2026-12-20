<?php

declare(strict_types=1);

namespace Hostorio\Core;

/**
 * The thinnest possible outbound email, for operator notifications only.
 *
 * Deliberately PHP's built-in mail() rather than an SMTP client: this project
 * has no external dependencies and no Composer, and virtually every shared
 * cPanel host (the deployment target throughout this app) ships a working
 * local MTA that mail() talks to for free. That trades some deliverability
 * (more likely to land in spam than a real SMTP relay would) for zero setup —
 * acceptable for an internal "a customer needs you" ping, not something this
 * class should ever be asked to do for customer-facing email.
 */
final class Mailer
{
    /**
     * @return bool whether the message was handed off to the mail transport —
     *         not proof of delivery, just that sending did not immediately fail.
     */
    public static function send(string $to, string $subject, string $body): bool
    {
        $to = trim($to);

        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        if (!function_exists('mail')) {
            Logger::warning('Mailer: PHP mail() is unavailable; notification not sent', ['to' => $to]);

            return false;
        }

        $fromAddress = (string) Config::get('notifications.from_email', 'no-reply@localhost');
        $fromName    = (string) Config::get('notifications.from_name', 'Hostorio AI Chatbot');

        // Headers are built from config values, never from request input —
        // this is called only with operator-configured addresses, so there is
        // no user-controlled data here to inject a header through.
        $headers = implode("\r\n", [
            'From: ' . self::encodeHeaderWord($fromName) . ' <' . $fromAddress . '>',
            'Content-Type: text/plain; charset=UTF-8',
            'X-Mailer: Hostorio-AI-Chatbot',
        ]);

        $sent = @mail($to, self::encodeHeaderWord($subject), $body, $headers);

        if (!$sent) {
            Logger::warning('Mailer: mail() reported failure', ['to' => $to, 'subject' => $subject]);
        }

        return $sent;
    }

    /**
     * RFC 2047 encode a header value so a non-ASCII company/subject name
     * cannot break the raw header block mail() builds from these strings.
     */
    private static function encodeHeaderWord(string $value): string
    {
        return preg_match('/[^\x20-\x7E]/', $value) === 1
            ? '=?UTF-8?B?' . base64_encode($value) . '?='
            : $value;
    }
}
