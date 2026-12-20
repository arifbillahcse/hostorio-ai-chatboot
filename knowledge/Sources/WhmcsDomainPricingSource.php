<?php

declare(strict_types=1);

namespace Hostorio\Knowledge\Sources;

use Hostorio\Core\Config;
use Hostorio\Core\Logger;
use Hostorio\Database\WhmcsDatabase;
use Hostorio\Knowledge\Document;
use Hostorio\Knowledge\TextNormalizer;

/**
 * Pulls domain registration/renewal/transfer pricing straight from WHMCS.
 *
 * The Laravel frontend shows these same prices on its domain-registration
 * page, but it fetches them live from the WHMCS API on every page load and
 * never stores them anywhere — there is no database table on the Laravel
 * side with a domain price in it (`domain_extensions` is just a list of
 * supported TLDs). Reading WHMCS's own tables directly — the same read-only
 * connection `WhmcsContext` already uses for per-customer lookups — is the
 * only way to get this data into the knowledge base at all.
 *
 * WHMCS 8's schema splits domain pricing across two tables: `tbldomainpricing`
 * holds one row per TLD with registrar/feature configuration and no prices,
 * while the actual fees live in the generic `tblpricing` table, keyed by
 * `type` ('domainregister' | 'domainrenew' | 'domaintransfer'), `relid`
 * (-> tbldomainpricing.id) and `currency`. For a domain row the 1-year price
 * sits in `msetupfee` — `qsetupfee`/`ssetupfee`/`asetupfee`/`bsetupfee` and
 * then `monthly`/`quarterly`/`semiannually`/`annually`/`biennially` continue
 * the sequence for years 2-10, which customers rarely ask about, so only the
 * 1-year price is surfaced here. A value of -1.00 means that cycle isn't
 * sold for that TLD/currency and is skipped.
 */
final class WhmcsDomainPricingSource
{
    private const TYPES = [
        'domainregister' => 'Register price',
        'domainrenew'    => 'Renew price',
        'domaintransfer' => 'Transfer price',
    ];

    /**
     * Above WordPress/Laravel content (priority 0): a direct, factual price
     * lookup should win a ranking tie against marketing copy that merely
     * mentions the same TLD in passing (e.g. a hosting plan's "free .shop
     * domain" bonus line), not lose to it just for being indexed later.
     */
    private const PRIORITY = 10;

    public function __construct(
        private readonly WhmcsDatabase $whmcs,
        private readonly TextNormalizer $normalizer = new TextNormalizer(),
    ) {
    }

    public static function make(): self
    {
        return new self(WhmcsDatabase::instance());
    }

    public function isAvailable(): bool
    {
        return $this->whmcs->isConfigured();
    }

    /**
     * @return array<int, Document>
     */
    public function fetch(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        $maxDocs = max(1, (int) Config::get('knowledge.whmcs.max_documents', 500));

        $extensions = $this->whmcs->select(
            sprintf(
                'SELECT id, extension FROM tbldomainpricing ORDER BY `order`, extension LIMIT %d',
                $maxDocs
            )
        );

        if ($extensions === []) {
            return [];
        }

        $currencies = $this->currencyCodes();
        $prices     = $this->priceMap();
        $pageUrl    = trim((string) Config::get('knowledge.whmcs.domains_page_url', ''));
        $documents  = [];

        foreach ($extensions as $row) {
            $id        = (int) ($row['id'] ?? 0);
            $extension = trim((string) ($row['extension'] ?? ''));

            if ($id <= 0 || $extension === '') {
                continue;
            }

            $body = $this->normalizer->normalize($this->buildBody($extension, $id, $prices, $currencies));

            if ($body === '') {
                // No cycle is priced for this TLD in any currency — nothing
                // worth telling a customer, so skip it rather than index an
                // empty "we don't sell this" line.
                continue;
            }

            $documents[] = new Document(
                source: Document::SOURCE_WHMCS_DOMAINS,
                sourceRef: (string) $id,
                title: $extension . ' domain pricing',
                body: $body,
                url: $pageUrl !== '' ? $pageUrl : null,
                priority: self::PRIORITY,
            );
        }

        Logger::info('WHMCS domain pricing fetched', ['documents' => count($documents)]);

        return $documents;
    }

    /**
     * @param array<int, array<string, array<int, float>>> $prices keyed [relid][type][currency]
     * @param array<int, string> $currencies keyed by currency id
     */
    private function buildBody(string $extension, int $relid, array $prices, array $currencies): string
    {
        $lines = ['Domain extension: ' . $extension];

        foreach (self::TYPES as $type => $label) {
            $parts = [];

            foreach ($currencies as $currencyId => $code) {
                $value = $prices[$relid][$type][$currencyId] ?? null;

                if ($value === null || $value < 0) {
                    continue;
                }

                $parts[] = sprintf('%s %s/year', number_format($value, 2), $code);
            }

            if ($parts !== []) {
                $lines[] = $label . ': ' . implode(', ', $parts);
            }
        }

        return count($lines) > 1 ? implode("\n", $lines) : '';
    }

    /**
     * @return array<int, array<string, array<int, float>>> keyed [relid][type][currency] => 1-year price
     */
    private function priceMap(): array
    {
        $rows = $this->whmcs->select(
            "SELECT type, currency, relid, msetupfee
               FROM tblpricing
              WHERE type IN ('domainregister', 'domainrenew', 'domaintransfer')"
        );

        $map = [];

        foreach ($rows as $row) {
            $relid    = (int) ($row['relid'] ?? 0);
            $type     = (string) ($row['type'] ?? '');
            $currency = (int) ($row['currency'] ?? 0);

            if ($relid <= 0 || $type === '' || $currency <= 0) {
                continue;
            }

            $map[$relid][$type][$currency] = (float) ($row['msetupfee'] ?? -1);
        }

        return $map;
    }

    /**
     * @return array<int, string> currency id => code (e.g. 1 => 'BDT')
     */
    private function currencyCodes(): array
    {
        $rows = $this->whmcs->select('SELECT id, code FROM tblcurrencies');

        $codes = [];

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);

            if ($id > 0) {
                $codes[$id] = (string) ($row['code'] ?? '');
            }
        }

        return $codes;
    }
}
