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
 * 1-year price is surfaced here.
 *
 * Only one currency is surfaced (`knowledge.whmcs.currency_code`, BDT by
 * default), not every currency WHMCS knows about. A full dump of the real
 * pricing table showed the primary currency (BDT) is internally consistent —
 * every cell is either a real positive price or the proper "not sold" sentinel
 * (-1.00) — while the secondary currency mixes that sentinel with bogus 0.00
 * placeholders and, for several TLDs, values that are obvious data-entry
 * mistakes (".org" priced at $1,644/year — the exact same number as its BDT
 * price, not a real USD registrar rate). Quoting that column to a customer
 * would mean confidently stating a wrong price, which is worse than not
 * mentioning it. Restricting to the one currency that's actually trustworthy
 * sidesteps that rather than trying to heuristically guess which USD values
 * are real.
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

        $maxDocs    = max(1, (int) Config::get('knowledge.whmcs.max_documents', 500));
        $currencyId = $this->resolveCurrencyId();

        if ($currencyId === null) {
            Logger::warning('WHMCS domain pricing skipped: configured currency not found in tblcurrencies');

            return [];
        }

        $extensions = $this->whmcs->select(
            sprintf(
                'SELECT id, extension FROM tbldomainpricing ORDER BY `order`, extension LIMIT %d',
                $maxDocs
            )
        );

        if ($extensions === []) {
            return [];
        }

        $currencyCode = (string) Config::get('knowledge.whmcs.currency_code', 'BDT');
        $prices       = $this->priceMap($currencyId);
        $pageUrl      = trim((string) Config::get('knowledge.whmcs.domains_page_url', ''));
        $documents    = [];

        foreach ($extensions as $row) {
            $id        = (int) ($row['id'] ?? 0);
            $extension = trim((string) ($row['extension'] ?? ''));

            if ($id <= 0 || $extension === '') {
                continue;
            }

            $body = $this->normalizer->normalize($this->buildBody($extension, $id, $prices, $currencyCode));

            if ($body === '') {
                // Not sold in this currency on any cycle — nothing worth
                // telling a customer, so skip it rather than index an empty
                // "we don't sell this" line.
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
     * @param array<int, array<string, float>> $prices keyed [relid][type] => price
     */
    private function buildBody(string $extension, int $relid, array $prices, string $currencyCode): string
    {
        $lines = ['Domain extension: ' . $extension];

        foreach (self::TYPES as $type => $label) {
            $value = $prices[$relid][$type] ?? null;

            // 0.00 shows up as frequently as -1.00 as this schema's "not sold"
            // placeholder for the renew/transfer cycles, so both are treated
            // as absent rather than as a real, free price.
            if ($value === null || $value <= 0) {
                continue;
            }

            $lines[] = sprintf('%s: %s %s/year', $label, number_format($value, 2), $currencyCode);
        }

        return count($lines) > 1 ? implode("\n", $lines) : '';
    }

    /**
     * @return array<int, array<string, float>> keyed [relid][type] => 1-year price, one currency only
     */
    private function priceMap(int $currencyId): array
    {
        $rows = $this->whmcs->select(
            'SELECT type, relid, msetupfee
               FROM tblpricing
              WHERE currency = :currency
                AND type IN (\'domainregister\', \'domainrenew\', \'domaintransfer\')',
            ['currency' => $currencyId]
        );

        $map = [];

        foreach ($rows as $row) {
            $relid = (int) ($row['relid'] ?? 0);
            $type  = (string) ($row['type'] ?? '');

            if ($relid <= 0 || $type === '') {
                continue;
            }

            $map[$relid][$type] = (float) ($row['msetupfee'] ?? -1);
        }

        return $map;
    }

    /**
     * Resolve the configured currency code to its WHMCS `tblcurrencies.id`.
     * Looked up by code rather than hardcoding an id — currency ids are
     * assigned in whatever order they were added in WHMCS, not guaranteed
     * portable across installs.
     */
    private function resolveCurrencyId(): ?int
    {
        $code = strtoupper(trim((string) Config::get('knowledge.whmcs.currency_code', 'BDT')));

        if ($code === '') {
            return null;
        }

        $row = $this->whmcs->selectOne(
            'SELECT id FROM tblcurrencies WHERE UPPER(code) = :code LIMIT 1',
            ['code' => $code]
        );

        return $row === null ? null : (int) $row['id'];
    }
}
