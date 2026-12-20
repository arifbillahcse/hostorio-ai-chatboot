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
                        badge_text, yearly_price, monthly_price, order_url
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

            $body = $this->normalizer->normalize($this->buildBody($row));

            if ($body === '') {
                continue;
            }

            $documents[] = new Document(
                source: Document::SOURCE_LARAVEL,
                sourceRef: (string) ($row['id'] ?? ''),
                title: $title,
                body: $body,
                url: $this->nonEmpty((string) ($row['order_url'] ?? '')),
                priority: 0,
            );
        }

        Logger::info('Laravel products fetched', ['documents' => count($documents)]);

        return $documents;
    }

    /**
     * Render one product row as plain-text copy: description, popularity
     * badge, decoded feature bullets, then price.
     *
     * @param array<string, mixed> $row
     */
    private function buildBody(array $row): string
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

        return implode("\n", $lines);
    }

    /**
     * The `features` column is a JSON array of {value, text, is_new} objects
     * rendered by the pricing page as bullet points. `text` is always the
     * human-readable line; `value` is usually null in the data we've seen
     * and `is_new` is purely a UI badge, so only `text` is worth indexing.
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
                $text = trim((string) ($item['text'] ?? ''));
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
