<?php

declare(strict_types=1);

namespace Hostorio\Knowledge\Sources;

use Hostorio\Core\Config;
use Hostorio\Core\Logger;
use Hostorio\Database\LaravelDatabase;
use Hostorio\Knowledge\Document;
use Hostorio\Knowledge\TextNormalizer;

/**
 * Pulls hosting-plan content from the Laravel frontend's `products` table.
 *
 * Unlike a WordPress install, a Laravel marketing site rarely stores its
 * pricing-page copy as prose — it stores structured rows (plan name,
 * description, a JSON feature list, prices) that a page template renders.
 * This source turns each visible product row into readable text so the
 * chatbot can answer "what's in the Alpha plan?" the same way it would
 * answer from a WordPress article.
 *
 * Other Laravel tables inspected for this (`comparison_rows`,
 * `domain_extensions`, `seo_pages`) were left out: they hold only labels,
 * a bare TLD list, or SEO metadata — no values or body copy of their own.
 */
final class LaravelProductsSource
{
    public function __construct(
        private readonly LaravelDatabase $laravel,
        private readonly TextNormalizer $normalizer = new TextNormalizer(),
    ) {
    }

    public static function make(): self
    {
        return new self(LaravelDatabase::instance());
    }

    public function isAvailable(): bool
    {
        return $this->laravel->isConfigured();
    }

    /**
     * Fetch visible products as Documents.
     *
     * @return array<int, Document>
     */
    public function fetch(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        $maxDocs = max(1, (int) Config::get('knowledge.laravel.max_documents', 2000));

        $rows = $this->laravel->select(
            sprintf(
                'SELECT id, page_key, name, description, features, is_popular,
                        badge_text, yearly_price, monthly_price, order_url, whmcs_pid
                   FROM `%s`
                  WHERE is_visible = 1
                  ORDER BY page_key, sort_order
                  LIMIT %d',
                $this->laravel->table('products'),
                $maxDocs
            )
        );

        $documents = [];

        foreach ($rows as $row) {
            $title = trim((string) ($row['name'] ?? ''));

            if ($title === '') {
                continue;
            }

            $orderUrl = $this->resolveOrderUrl($row);
            $body     = $this->normalizer->normalize($this->buildBody($row, $orderUrl));

            if ($body === '') {
                continue;
            }

            $documents[] = new Document(
                source: Document::SOURCE_LARAVEL,
                sourceRef: (string) ($row['id'] ?? ''),
                title: $title,
                body: $body,
                url: $orderUrl,
                priority: 0,
            );
        }

        Logger::info('Laravel products fetched', ['documents' => count($documents)]);

        return $documents;
    }

    /**
     * Render one product row as plain-text copy: description, popularity
     * badge, decoded feature bullets, price, then the order link.
     *
     * The order link is spelled out as its own labelled line — not just set
     * as the Document's `url` — so it sits directly in the text the model
     * reads. Leaving it only in metadata invites the model to pattern-match
     * a plausible-looking but wrong cart URL instead of quoting the real one.
     *
     * @param array<string, mixed> $row
     */
    private function buildBody(array $row, ?string $orderUrl): string
    {
        $lines = [];

        $category = $this->categoryLabel((string) ($row['page_key'] ?? ''));

        if ($category !== '') {
            $lines[] = 'Category: ' . $category;
        }

        $description = trim((string) ($row['description'] ?? ''));

        if ($description !== '') {
            $lines[] = $description;
        }

        $badge = trim((string) ($row['badge_text'] ?? ''));

        if ((int) ($row['is_popular'] ?? 0) === 1) {
            $lines[] = $badge !== '' ? "Badge: {$badge} (most popular plan)" : 'This is the most popular plan.';
        } elseif ($badge !== '') {
            $lines[] = 'Badge: ' . $badge;
        }

        foreach ($this->decodeFeatures((string) ($row['features'] ?? '')) as $feature) {
            $lines[] = '- ' . $feature;
        }

        $price = $this->priceLine($row);

        if ($price !== '') {
            $lines[] = $price;
        }

        if ($orderUrl !== null) {
            $lines[] = 'Order link: ' . $orderUrl;
        }

        return implode("\n", $lines);
    }

    /**
     * The real order URL for this plan — mirrors `Product::productUrl()` in
     * the Laravel app exactly, rather than trusting `order_url` verbatim.
     *
     * That method never trusts a stored `order_url`'s own `pid=` either: it
     * always overwrites it with the product's actual `whmcs_pid`, because the
     * two can drift out of sync (an `order_url` copy-pasted from another
     * plan, or a product's WHMCS id changed after the link was typed in).
     * Skipping that step is exactly what caused the wrong cart links seen in
     * production, so it is reproduced here rather than just taking
     * `order_url` at face value.
     *
     * Falls back to a cart link built from `whmcs_pid` when `order_url` is
     * blank, and returns null — never a guess — when neither is available.
     *
     * @param array<string, mixed> $row
     */
    private function resolveOrderUrl(array $row): ?string
    {
        $explicit = $this->nonEmpty((string) ($row['order_url'] ?? ''));
        $whmcsPid = (int) ($row['whmcs_pid'] ?? 0);

        if ($explicit !== null) {
            // A no-op when `explicit` has no `pid=` to replace — safe either way.
            return $whmcsPid > 0
                ? (string) preg_replace('/([?&])pid=\d+/', '${1}pid=' . $whmcsPid, $explicit, 1)
                : $explicit;
        }

        $cartBase = trim((string) Config::get('knowledge.laravel.cart_url', ''));

        if ($cartBase === '' || $whmcsPid <= 0) {
            return null;
        }

        return rtrim($cartBase, '/') . '?a=add&pid=' . $whmcsPid;
    }

    /**
     * The `features` column is a JSON array of {value, text, is_new} objects
     * rendered by the pricing page as bullet points.
     *
     * Two shapes show up in practice: some rows bake the quantity straight
     * into `text` ("100% Pure 2GB NVMe", `value` null); others split it out
     * into `value` with just the label in `text` (`value` 150, `text`
     * "GB NVMe Space" — the page renders them together as "150 GB NVMe
     * Space"). Dropping `value` loses every number on the second shape, which
     * is most of the real plan specs (RAM, CPU, bandwidth, storage), so both
     * are handled here.
     *
     * @return array<int, string>
     */
    private function decodeFeatures(string $json): array
    {
        if ($json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $features = [];

        foreach ($decoded as $item) {
            if (is_array($item)) {
                $text  = trim((string) ($item['text'] ?? ''));
                $value = $item['value'] ?? null;
                $valueText = (is_string($value) || is_numeric($value)) ? trim((string) $value) : '';

                // Only prefix when `text` doesn't already start with the
                // value, so the baked-in-text shape isn't double-prefixed.
                if ($valueText !== '' && !str_starts_with($text, $valueText)) {
                    $text = $text === '' ? $valueText : $valueText . ' ' . $text;
                }
            } else {
                $text = trim((string) $item);
            }

            if ($text !== '') {
                $features[] = $text;
            }
        }

        return $features;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function priceLine(array $row): string
    {
        $yearly  = $row['yearly_price'] ?? null;
        $monthly = $row['monthly_price'] ?? null;

        $parts = [];

        if ($monthly !== null && $monthly !== '') {
            $parts[] = sprintf('%s/month', $this->formatPrice($monthly));
        }

        if ($yearly !== null && $yearly !== '') {
            $parts[] = sprintf('%s/year', $this->formatPrice($yearly));
        }

        return $parts === [] ? '' : 'Price: ' . implode(', ', $parts);
    }

    private function formatPrice(mixed $value): string
    {
        return number_format((float) $value, 2);
    }

    /**
     * `page_key` values are slugs like `web_hosting` or `turbo_hosting`; turn
     * them into a readable label rather than indexing the raw slug.
     */
    private function categoryLabel(string $pageKey): string
    {
        if ($pageKey === '') {
            return '';
        }

        return ucwords(str_replace(['_', '-'], ' ', $pageKey));
    }

    private function nonEmpty(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
