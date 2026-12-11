<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\DiscountSteps;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\QuoteLine;
use App\Modules\Shared\Billing\CheckoutLine;
use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * The price of an order of services (items × quantity), worked out by the server from the catalog
 * (billing-pricing-spec §13.4 item 4): never a figure from the browser. Reads only; writes nothing and
 * checks no permission (the Action that opens the checkout does both).
 *
 * Each item is a service on sale with a price in force (a quote-only level is asked for by contact, not
 * bought), and a price with no tiers (a service priced by tier is not ordered here yet). The items of one discount group are counted together: their summed quantity is the `quantity`
 * reached, the commitment in months the `commitment_months` reached; the group's steps give its discount
 * (DiscountSteps: highest step per basis, bases added, the cap bounding the sum), and fewer items than the
 * group's minimum order are refused. A commitment (0 or null: none) is one a group of the order offers a
 * step for, else refused. Each line's discount is its amount × that discount, rounded half up. An item in
 * no group has no discount. Services carry no price floor.
 *
 * Every price and step is the one a new buyer gets at one instant, now (clock_timestamp()). For a new
 * order only: a renewal prices from the rows the subscription holds (billing-pricing-spec §5).
 */
final class QuoteOrder
{
    /** The most of one item an order holds. */
    public const int MAX_QTY = 10_000;

    /** The longest commitment, in months. */
    public const int MAX_COMMITMENT_MONTHS = 36;

    /** The most a unit price may be for its line to be worked out within 64 bits. */
    private const int MAX_UNIT_VND = 10_000_000_000;

    /**
     * @param  array<array-key, mixed>  $items  service item code → quantity
     */
    public function handle(array $items, ?int $commitmentMonths = null, string $locale = 'vi'): Quote
    {
        if ($items === []) {
            throw new QuoteRefused(QuoteRefused::EMPTY);
        }
        $commitment = $commitmentMonths ?? 0;
        if ($commitment < 0 || $commitment > self::MAX_COMMITMENT_MONTHS) {
            throw new QuoteRefused(QuoteRefused::INVALID, ['field' => 'commitment_months']);
        }
        $want = [];
        foreach ($items as $code => $qty) {
            $key = mb_strtolower((string) $code);
            if (! is_int($qty) || $qty < 1 || $qty > self::MAX_QTY || isset($want[$key])) {
                throw new QuoteRefused(QuoteRefused::INVALID, ['items' => [(string) $code]]);
            }
            $want[$key] = $qty;
        }
        ksort($want, SORT_STRING);

        $at = Catalog::now();
        [[$rows, $prices, $groups, $steps], $version] = QuoteCatalog::consistent(function () use ($want, $at): array {
            $rows = DB::table('billing_items')
                ->whereIn('code', array_keys($want)) // citext: case-insensitive, on its unique index
                ->orderBy('id')
                ->get(['id', 'code', 'kind', 'is_sold', 'is_coming_soon', 'is_quote_only', 'discount_group'])
                ->map(static fn (object $row): array => (array) $row)->all();
            $ids = array_values(array_map(static fn (array $row): int => Cast::int($row['id']), $rows));
            $groupKeys = array_values(array_unique(array_filter(array_map(
                static fn (array $row): ?string => $row['discount_group'] === null ? null : mb_strtolower(Cast::string($row['discount_group'])),
                $rows,
            ))));
            $groups = [];
            if ($groupKeys !== []) {
                foreach (DB::table('billing_discount_groups')->whereIn('key', $groupKeys)->get(['key', 'min_order_qty']) as $group) {
                    $g = (array) $group;
                    $groups[mb_strtolower(Cast::string($g['key']))] = $g['min_order_qty'] === null ? null : Cast::int($g['min_order_qty']);
                }
            }

            return [$rows, QuoteCatalog::prices($ids, $at), $groups, DiscountSteps::at($groupKeys, $at)];
        });

        $byCode = [];
        foreach ($rows as $row) {
            $byCode[mb_strtolower(Cast::string($row['code']))] = $row;
        }

        $groupQty = [];
        foreach ($want as $code => $qty) {
            $row = $byCode[$code] ?? null;
            if ($row === null || $row['kind'] !== 'service') {
                throw new QuoteRefused(QuoteRefused::UNKNOWN_ITEM, ['items' => [$code]]);
            }
            $label = Cast::string($row['code']);
            if (! Cast::bool($row['is_sold']) || Cast::bool($row['is_coming_soon']) || Cast::bool($row['is_quote_only'])) {
                throw new QuoteRefused(QuoteRefused::NOT_ON_SALE, ['items' => [$label]]);
            }
            $price = $prices[Cast::int($row['id'])] ?? null;
            if ($price === null) {
                throw new QuoteRefused(QuoteRefused::NOT_PRICED, ['items' => [$label]]);
            }
            if ($price['vnd'] > self::MAX_UNIT_VND) {
                throw new QuoteRefused(QuoteRefused::TOO_LARGE);
            }
            // a service priced by tier is not ordered here yet: how its bands are billed (one line per band)
            // comes with the first service that has them
            if ($price['tiers'] !== []) {
                throw new QuoteRefused(QuoteRefused::NOT_ON_SALE, ['items' => [$label]]);
            }
            if ($row['discount_group'] !== null) {
                $group = mb_strtolower(Cast::string($row['discount_group']));
                $groupQty[$group] = ($groupQty[$group] ?? 0) + $qty;
            }
        }

        if ($commitment !== 0 && ! in_array($commitment, $steps->commitments(array_keys($groupQty)), true)) {
            throw new QuoteRefused(QuoteRefused::INVALID, ['field' => 'commitment_months']);
        }

        $groupBp = [];
        foreach ($groupQty as $group => $qty) {
            $minimum = $groups[$group] ?? null;
            if ($minimum !== null && $qty < $minimum) {
                throw new QuoteRefused(QuoteRefused::BELOW_MINIMUM, ['group' => $group, 'min' => $minimum]);
            }
            $groupBp[$group] = $steps->discountBp($group, $commitment === 0 ? ['quantity' => $qty] : ['quantity' => $qty, 'commitment_months' => $commitment]);
        }

        $labels = QuoteCatalog::labels(array_combine(
            array_map(static fn (array $row): int => Cast::int($row['id']), $rows),
            array_map(static fn (array $row): string => Cast::string($row['code']), $rows),
        ), $locale);

        $lines = [];
        foreach ($rows as $row) {
            $id = Cast::int($row['id']);
            $qty = $want[mb_strtolower(Cast::string($row['code']))];
            $price = $prices[$id];
            $amount = $price['vnd'] * $qty;
            $bp = $row['discount_group'] === null ? 0 : $groupBp[mb_strtolower(Cast::string($row['discount_group']))];
            $discount = intdiv($amount * $bp + 5_000, 10_000);
            $lines[] = new QuoteLine(
                new CheckoutLine(Cast::string($row['code']), $labels[$id], $qty, $price['vnd'], $discount, $amount - $discount,
                    TaxCode::from($price['tax_code']), $price['vat_rate_bp']),
                $id,
                $price['id'],
            );
        }

        $snapshot = QuoteCatalog::bounded([
            'kind' => 'order',
            'items' => $want,
            'commitment_months' => $commitment === 0 ? null : $commitment,
            'discount_bp' => $groupBp === [] ? (object) [] : $groupBp,
        ]);

        return new Quote($lines, $version, $at, $snapshot);
    }
}
