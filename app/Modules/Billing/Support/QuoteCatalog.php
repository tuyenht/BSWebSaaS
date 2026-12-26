<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Shared\Support\Cast;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the quote Actions read from the catalog, shared by both: the price and cost rows in force at one
 * instant, the catalog version they belong to, and the line text of an item.
 */
final class QuoteCatalog
{
    /** How many times a quote reads again when a catalog write lands while it reads. */
    public const int READ_ATTEMPTS = 3;

    /**
     * Runs $read between two reads of the catalog version and returns its result with that version. Each
     * catalog writer raises the version as the last row it locks, in the transaction that writes its
     * prices, so equal versions before and after mean every row $read saw belongs to that version. When
     * a write lands in between, reads again, up to READ_ATTEMPTS times.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return array{0: T, 1: int}
     *
     * @throws QuoteRefused catalog_changing when the version moved on every attempt
     */
    public static function consistent(Closure $read): array
    {
        for ($attempt = 1; $attempt <= self::READ_ATTEMPTS; $attempt++) {
            $before = CatalogSettings::version();
            $result = $read();
            if (CatalogSettings::version() === $before) {
                return [$result, $before];
            }
        }

        throw new QuoteRefused(QuoteRefused::CATALOG_CHANGING);
    }

    /**
     * The price row of each item a new buyer pays at $at: the newest not cancelled with effective_from ≤
     * $at, whichever customers it reaches (apply_to `renewal` or `new_only`), with its tiers (PriceTiers;
     * none for most rows), read in one more query.
     *
     * @param  list<int>  $itemIds
     * @return array<int, array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int, tiers: list<array{from: int, vnd: int|null}>}>
     */
    public static function prices(array $itemIds, DateTimeInterface $at): array
    {
        if ($itemIds === []) {
            return [];
        }
        $rows = DB::select(
            'select distinct on (item_id) item_id, id, price_vnd, yearly_months, tax_code, vat_rate_bp
            from billing_item_prices
            where item_id in ('.implode(',', array_fill(0, count($itemIds), '?')).')
              and cancelled_at is null and effective_from <= ?::timestamptz
            order by item_id, effective_from desc, id desc',
            [...$itemIds, Catalog::at($at)],
        );

        $prices = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $prices[Cast::int($r['item_id'])] = [
                'id' => Cast::int($r['id']),
                'vnd' => Cast::int($r['price_vnd']),
                'yearly_months' => $r['yearly_months'] === null ? null : Cast::int($r['yearly_months']),
                'tax_code' => Cast::string($r['tax_code']),
                'vat_rate_bp' => Cast::int($r['vat_rate_bp']),
                'tiers' => [],
            ];
        }
        $tiers = PriceTiers::of(array_values(array_map(static fn (array $price): int => $price['id'], $prices)));
        foreach ($prices as &$price) {
            $price['tiers'] = $tiers[$price['id']] ?? [];
        }
        unset($price);

        return $prices;
    }

    /**
     * The marginal cost of each item in force at $at (the newest cost row with effective_from ≤ $at; 0
     * for an item with none).
     *
     * @param  list<int>  $itemIds
     * @return array<int, int>
     */
    public static function costs(array $itemIds, DateTimeInterface $at): array
    {
        if ($itemIds === []) {
            return [];
        }
        $rows = DB::select(
            'select distinct on (item_id) item_id, cost_vnd
            from billing_item_costs
            where item_id in ('.implode(',', array_fill(0, count($itemIds), '?')).') and effective_from <= ?::timestamptz
            order by item_id, effective_from desc, id desc',
            [...$itemIds, Catalog::at($at)],
        );

        $costs = array_fill_keys($itemIds, 0);
        foreach ($rows as $row) {
            $r = (array) $row;
            $costs[Cast::int($r['item_id'])] = Cast::int($r['cost_vnd']);
        }

        return $costs;
    }

    /**
     * labels() for the one item of a row `i` of billing_items, inside a query that reads other things too:
     * its name in the locale bound to the placeholder (the source text or an approved translation), else the
     * source text, else its code.
     */
    public const string LABEL_SQL = "coalesce((select n.name from billing_item_translations n where n.item_id = i.id and n.locale = ? and n.status in ('source', 'approved') and btrim(n.name) <> ''),"
        ." (select n.name from billing_item_translations n where n.item_id = i.id and n.status = 'source' and btrim(n.name) <> ''), i.code::text)";

    /**
     * The line text of each item in the buyer's $locale: its text in that language when it is the source
     * or approved (never an AI draft), else the source text, else the item code. Each run of control
     * characters becomes one space and the ends are trimmed, so a bill line never holds a line break or a
     * tab (CheckoutLine refuses them).
     *
     * @param  array<int, string>  $codes  item id → code
     * @return array<int, string>
     */
    public static function labels(array $codes, string $locale): array
    {
        if ($codes === []) {
            return [];
        }
        $rows = DB::table('billing_item_translations')
            ->whereIn('item_id', array_keys($codes))
            ->where(fn (Builder $q): Builder => $q->where('status', 'source')->orWhere(fn (Builder $q): Builder => $q->where('locale', $locale)->where('status', 'approved')))
            ->get(['item_id', 'locale', 'status', 'name']);

        $labels = [];
        foreach ($codes as $id => $code) {
            $labels[$id] = $code;
        }
        $fromLocale = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $id = Cast::int($r['item_id']);
            $name = self::tidy(Cast::string($r['name']));
            if ($name === '') {
                continue;
            }
            if (Cast::string($r['locale']) === $locale) {
                $labels[$id] = $name;
                $fromLocale[$id] = true;
            } elseif (! isset($fromLocale[$id])) {
                $labels[$id] = $name;
            }
        }

        return $labels;
    }

    /** A feature's name without the detail after « · »: how it is named among others. */
    public static function short(string $name): string
    {
        return explode(' · ', $name, 2)[0];
    }

    /** Each run of control characters (and of white space next to them) as one space, the ends trimmed. */
    public static function tidy(string $text): string
    {
        return trim((string) preg_replace('/\s*\p{Cc}[\p{Cc}\s]*/u', ' ', $text));
    }

    /**
     * $snapshot, refused when a checkout's composition could not hold it: measured as the database
     * measures it (octet_length(composition::text), jsonb's own text with its spaces), not as PHP encodes it.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function bounded(array $snapshot): array
    {
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // jsonb's text adds at most one space per separator, so it is at most twice this encoding: a
        // snapshot under half the bound needs no query
        if (strlen($json) * 2 > Quote::SNAPSHOT_MAX_BYTES
            && Cast::int(DB::scalar('select octet_length(?::jsonb::text)', [$json])) > Quote::SNAPSHOT_MAX_BYTES) {
            throw new QuoteRefused(QuoteRefused::TOO_LARGE);
        }

        return $snapshot;
    }
}
