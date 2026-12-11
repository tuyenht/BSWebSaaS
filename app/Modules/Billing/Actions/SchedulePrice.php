<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\PriceFloor;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Give an item a new price from a date on (billing_item_prices, append-only; billing-pricing-spec §2.2 b,
 * §4, §5, §12.2, §12.7, §12.11). The price is BEFORE tax, integer VND; the tax code and rate are on the
 * row. The item's row is locked from the checks to the insert.
 *
 *  - from now or later: a date in the past would rewrite what customers were charged (a minute of
 *    slack for the time the form took; the database refuses more than five). "Now" is the database's
 *    clock read after the item's lock (clock_timestamp(), Catalog::now), stored to the microsecond, and
 *    what is in force or still pending is read against that clock too: a price saved without a date is
 *    in force for the rest of its transaction, and a price another save committed before this lock is in
 *    force here, never mistaken for a schedule waiting;
 *  - one schedule at a time per item (G:665-677): cancel the pending one first;
 *  - tiers (PriceTiers, billing-pricing-spec §13.11–13.12): the unit price from a unit on, written with the
 *    row in its transaction, only on a feature or a service; ascending from unit 2, at most 8; a tier
 *    quoted by hand (no price) only on a service and only last; a feature's tier never above the row's
 *    price. Left out, the row keeps the tiers of the row it replaces for its customers (a renewal price: the
 *    renewal row in force; an offer to new buyers: the row a new buyer pays now, of any apply_to), so a
 *    change of the price alone never drops them, and refuses a feature's price below one of them
 *    (below_tier); an empty list drops them;
 *  - a service with price levels has no price of its own («Từ» is its cheapest level, §13.10 item 2);
 *  - «Trả trước 12 tháng chỉ tính» (yearly_months, 9–12) only on a plan (§2.2 a);
 *  - never below the floor (Shared\Contracts\PriceFloor), monthly or per purchase, and the yearly
 *    price counted per month (price × months ÷ 12) too (G:656), nor any tier's price; the floor is
 *    recorded on the row;
 *  - a plan made of two or more feature lines costs less than those features bought one by one at
 *    their prices in force, each at its tiered amount for its quantity (§12.2); a plan of a single line
 *    may cost the same (§12.6). A discount below 10% or above 35% is allowed with a warning;
 *  - a rise for customers already on the item (apply_to `renewal`, «Khách đang dùng» > 0) starts at
 *    least N days ahead (platform setting, 15 by default, §12.7 a), N recorded on the row. A cut, or a
 *    price for new buyers only, may start today (§5). A customer may hold any earlier price, one bought
 *    under a `new_only` row included, and a new `renewal` row moves every holder of an older price at
 *    renewal (§5): so a rise is a higher monthly price than the lowest price any customer could hold
 *    (every row not cancelled that is or was in force, of any apply_to), or a higher yearly price
 *    (price × months, a row without «Trả trước 12 tháng chỉ tính» counted as 12 months) than the lowest
 *    yearly price of those rows, or a higher price of any one unit than the lowest those rows give it
 *    (the first unit and each unit a tier of either side starts at; a unit quoted by hand is dearer
 *    than any price);
 *  - the catalog version moves on (§13.4.4) and the trail gets one line, in the same transaction. The
 *    version row is the last row this locks, so a save of several items that locked them all first
 *    never waits on another save while holding it.
 */
final readonly class SchedulePrice
{
    /** The highest price taken: far above anything sold; every sum and product checked here stays an int. */
    public const int MAX_PRICE = 1_000_000_000_000;

    /** The highest unit a tier starts at (the database counts units in an integer). */
    public const int MAX_UNITS = 1_000_000;

    /** A schedule this far in the past means «now» (the form took a while to send). */
    private const int SLACK_SECONDS = 60;

    public function __construct(private BillingAccess $access, private PriceFloor $floor) {}

    /**
     * @param  array{price_vnd?: mixed, effective_from?: mixed, yearly_months?: mixed, tax_code?: mixed, vat_rate_bp?: mixed, apply_to?: mixed, tiers?: mixed}  $price
     * @return array{effective_from: CarbonImmutable, floor_vnd: int|null, notice_days: int|null, warnings: list<string>}
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected
     */
    public function handle(User $actor, string $code, array $price): array
    {
        $this->access->authorize($actor);

        $vnd = $price['price_vnd'] ?? null;
        if (! is_int($vnd) || $vnd < 0 || $vnd > self::MAX_PRICE) {
            throw new CatalogChangeRejected('invalid', ['field' => 'price_vnd']);
        }
        $yearly = $price['yearly_months'] ?? null;
        if ($yearly !== null && (! is_int($yearly) || $yearly < 9 || $yearly > 12)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'yearly_months']);
        }
        $taxCode = $price['tax_code'] ?? 'vat';
        $rate = $price['vat_rate_bp'] ?? ($taxCode === 'vat' ? 1000 : 0);
        if (! in_array($taxCode, ['vat', 'exempt', 'none'], true) || ! is_int($rate) || $rate < 0 || $rate > 2000 || ($taxCode !== 'vat' && $rate !== 0)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'tax_code']);
        }
        $applyTo = $price['apply_to'] ?? 'renewal';
        if (! in_array($applyTo, ['renewal', 'new_only'], true)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'apply_to']);
        }
        $given = $price['effective_from'] ?? null;
        if ($given !== null && ! $given instanceof DateTimeInterface) {
            throw new CatalogChangeRejected('invalid', ['field' => 'effective_from']);
        }
        $asked = array_key_exists('tiers', $price) ? self::tiers($price['tiers']) : null;

        try {
            return DB::transaction(function () use ($actor, $code, $vnd, $yearly, $taxCode, $rate, $applyTo, $given, $asked): array {
                $item = Catalog::lockItem($code);
                $itemId = Cast::int($item->id);
                // the custom plan costs the sum of its features (the database refuses a price on it too)
                if ((bool) $item->is_composition) {
                    throw new CatalogChangeRejected('composition_plan', ['code' => $item->code]);
                }
                $now = Catalog::now();
                $from = self::from($given, $now);

                if (DB::table('billing_items')->where('parent_item_id', $itemId)->exists()) {
                    throw new CatalogChangeRejected('has_levels', ['code' => $item->code]);
                }
                if ($yearly !== null && $item->kind !== 'plan') {
                    throw new CatalogChangeRejected('yearly_plan_only');
                }
                if (Catalog::pendingPrice($itemId) !== null) {
                    throw new CatalogChangeRejected('schedule_pending', ['code' => $item->code]);
                }
                $tiers = $asked ?? self::keptTiers($itemId, $applyTo, Cast::string($item->kind), $vnd);
                self::tiersFit($tiers, Cast::string($item->kind), $vnd);

                $floor = $this->floor->floorFor(Cast::string($item->code), $from);
                $lowest = min([$vnd, ...array_filter(array_column($tiers, 'vnd'), static fn (?int $v): bool => $v !== null)]);
                if ($floor !== null && ($lowest < $floor || ($yearly !== null && $vnd * $yearly < $floor * 12))) {
                    throw new CatalogChangeRejected('below_floor', ['floor_vnd' => $floor]);
                }

                $warnings = $item->kind === 'plan' ? self::retailCheck($itemId, $vnd) : [];

                $current = Catalog::priceInForce($itemId, 'renewal');
                $rise = self::isRise($itemId, $vnd, $yearly, $tiers);
                $notice = null;
                if ($rise && $applyTo === 'renewal' && Catalog::hasCustomers($item)) {
                    $notice = CatalogSettings::noticeDays();
                    $earliest = $now->addDays($notice);
                    if ($from->lt($earliest)) {
                        throw new CatalogChangeRejected('notice', ['days' => $notice, 'earliest' => $earliest->toIso8601String()]);
                    }
                }

                $priceId = DB::table('billing_item_prices')->insertGetId([
                    'item_id' => $itemId, 'effective_from' => Catalog::at($from), 'price_vnd' => $vnd, 'yearly_months' => $yearly,
                    'tax_code' => $taxCode, 'vat_rate_bp' => $rate, 'apply_to' => $applyTo, 'floor_vnd' => $floor,
                    'notice_days' => $notice, 'reason' => 'manual', 'created_by' => Cast::int($actor->getKey()),
                ]);
                if ($tiers !== []) {
                    DB::table('billing_item_price_tiers')->insert(array_map(static fn (array $tier): array => [
                        'price_id' => $priceId, 'from_unit' => $tier['from'], 'unit_price_vnd' => $tier['vnd'],
                    ], $tiers));
                }
                $version = CatalogSettings::bumpVersion();

                Catalog::audit($actor, 'billing.price.scheduled', [
                    'item' => $item->code, 'price_vnd' => $vnd, 'yearly_months' => $yearly, 'tax_code' => $taxCode, 'vat_rate_bp' => $rate,
                    'apply_to' => $applyTo, 'effective_from' => Catalog::at($from), 'floor_vnd' => $floor, 'notice_days' => $notice,
                    'tiers' => array_map(static fn (array $tier): array => [$tier['from'], $tier['vnd']], $tiers),
                    'was_vnd' => $current === null ? null : Cast::int($current->price_vnd), 'catalog_version' => $version,
                ]);

                return ['effective_from' => $from, 'floor_vnd' => $floor, 'notice_days' => $notice, 'warnings' => $warnings];
            });
        } catch (UniqueConstraintViolationException) {
            // not a schedule waiting: under the item's lock one is refused above. Another price of the item
            // starts at this very instant, written earlier in the same transaction
            throw new CatalogChangeRejected('same_moment', ['code' => $code]);
        }
    }

    /**
     * Whether the price is higher than one some customer on the item may hold. Customers renew onto the
     * newest `renewal` row, so they hold that row or a newer one: a row in force after it (one bought
     * under a `new_only` row included), never one older (billing-pricing-spec §5,
     * docs/notes/billing-pricing-spec.md:404). The subscriptions are not recorded yet, so the base is the
     * lowest of those rows, not cancelled and in force: monthly, and yearly (price × months, 12 when a row
     * has no yearly_months, on both sides). With no `renewal` row in force yet, every row in force counts.
     *
     * An item with no such row has no price anyone holds, so nothing is a rise yet: §5 moves a customer
     * only to a `renewal` row newer than the price they hold, and without one there is none to move from.
     *
     * With tiers on either side, each unit is compared too: the first unit and every unit a tier of the new
     * row or of a held row starts at (between two such units every schedule holds its price). A unit the
     * new row quotes by hand is dearer than any price a held row gives it; one no held row prices (each
     * quotes it by hand) takes no new price as a rise.
     *
     * @param  list<array{from: int, vnd: int|null}>  $tiers  the new row's
     */
    private static function isRise(int $itemId, int $vnd, ?int $yearly, array $tiers): bool
    {
        $rows = DB::select(
            'with held as (select id, effective_from, price_vnd, yearly_months, apply_to from billing_item_prices
                where item_id = ? and cancelled_at is null and effective_from <= clock_timestamp()),
            renewal as (select effective_from, id from held where apply_to = \'renewal\' order by effective_from desc, id desc limit 1)
            select id, price_vnd, price_vnd * coalesce(yearly_months, 12) as yearly
            from held where not exists (select 1 from renewal) or (effective_from, id) >= (select effective_from, id from renewal)',
            [$itemId],
        );
        if ($rows === []) {
            return false;
        }
        $held = [];
        $monthly = PHP_INT_MAX;
        $year = PHP_INT_MAX;
        foreach ($rows as $row) {
            $r = (array) $row;
            $held[Cast::int($r['id'])] = Cast::int($r['price_vnd']);
            $monthly = min($monthly, Cast::int($r['price_vnd']));
            $year = min($year, Cast::int($r['yearly']));
        }
        if ($vnd > $monthly || $vnd * ($yearly ?? 12) > $year) {
            return true;
        }

        $heldTiers = PriceTiers::of(array_keys($held));
        $units = [1];
        foreach ([$tiers, ...array_values($heldTiers)] as $schedule) {
            foreach ($schedule as $tier) {
                $units[] = $tier['from'];
            }
        }
        foreach (array_unique($units) as $unit) {
            $lowest = null;
            foreach ($held as $id => $heldVnd) {
                $price = PriceTiers::unitAt($heldVnd, $heldTiers[$id] ?? [], $unit);
                $lowest = $price === null ? $lowest : min($lowest ?? $price, $price);
            }
            $new = PriceTiers::unitAt($vnd, $tiers, $unit);
            if ($lowest !== null && ($new === null || $new > $lowest)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tiers asked for: a list of [from unit, unit price or null], ascending from unit 2, at most
     * PriceTiers::MAX_TIERS, each price a whole number of VND up to MAX_PRICE, a null price only last.
     *
     * @return list<array{from: int, vnd: int|null}>
     *
     * @throws CatalogChangeRejected invalid (tiers)
     */
    private static function tiers(mixed $given): array
    {
        $invalid = new CatalogChangeRejected('invalid', ['field' => 'tiers']);
        if (! is_array($given) || ! array_is_list($given) || count($given) > PriceTiers::MAX_TIERS) {
            throw $invalid;
        }
        $tiers = [];
        $last = 1;
        foreach ($given as $tier) {
            if (! is_array($tier) || ! array_is_list($tier) || count($tier) !== 2) {
                throw $invalid;
            }
            [$from, $vnd] = $tier;
            if (! is_int($from) || $from <= $last || $from > self::MAX_UNITS
                || ($vnd !== null && (! is_int($vnd) || $vnd < 0 || $vnd > self::MAX_PRICE))
                || ($tiers !== [] && $tiers[count($tiers) - 1]['vnd'] === null)) {
                throw $invalid;
            }
            $tiers[] = ['from' => $from, 'vnd' => $vnd];
            $last = $from;
        }

        return $tiers;
    }

    /**
     * The tiers a price saved without any keeps: those of the row it replaces for its customers. A renewal
     * price keeps the renewal row's in force, never an offer's to new buyers; an offer to new buyers keeps
     * those of the row a new buyer pays now (QuoteCatalog::prices: the newest in force, of any apply_to), so a
     * price-only offer never drops the tiers a new buyer has, nor revives those of an offer since replaced;
     * none when no such row is in force. A feature's new price below one of them is refused in words of its
     * own: the tiers have to be set again with it.
     *
     * @return list<array{from: int, vnd: int|null}>
     *
     * @throws CatalogChangeRejected below_tier (`from`, `tier_vnd`: the first tier above the new price)
     */
    private static function keptTiers(int $itemId, string $applyTo, string $kind, int $vnd): array
    {
        $row = Catalog::priceInForce($itemId, $applyTo === 'renewal' ? 'renewal' : null);
        if ($row === null) {
            return [];
        }
        $id = Cast::int($row->id);
        $tiers = PriceTiers::of([$id])[$id] ?? [];
        foreach ($tiers as $tier) {
            if ($kind === 'feature' && $tier['vnd'] !== null && $tier['vnd'] > $vnd) {
                throw new CatalogChangeRejected('below_tier', ['from' => $tier['from'], 'tier_vnd' => $tier['vnd']]);
            }
        }

        return $tiers;
    }

    /**
     * Whether $tiers fit an item of $kind priced $vnd: only a feature or a service has tiers, only a service
     * quotes by hand, and a feature's tier costs no more than its unit price (its line is billed at that
     * price, less what the tiers take off).
     *
     * @param  list<array{from: int, vnd: int|null}>  $tiers
     *
     * @throws CatalogChangeRejected invalid (tiers)
     */
    private static function tiersFit(array $tiers, string $kind, int $vnd): void
    {
        foreach ($tiers as $tier) {
            if (! in_array($kind, ['feature', 'service'], true) || ($tier['vnd'] === null && $kind !== 'service')
                || ($kind === 'feature' && $tier['vnd'] > $vnd)) {
                throw new CatalogChangeRejected('invalid', ['field' => 'tiers']);
            }
        }
    }

    /**
     * When the price starts: now when no date is given, else the date, a little in the past read as now.
     *
     * @throws CatalogChangeRejected past
     */
    private static function from(?DateTimeInterface $given, CarbonImmutable $now): CarbonImmutable
    {
        if ($given === null) {
            return $now;
        }
        $from = CarbonImmutable::instance($given)->utc();
        if ($from->lt($now->subSeconds(self::SLACK_SECONDS))) {
            throw new CatalogChangeRejected('past');
        }

        return $from->max($now);
    }

    /**
     * A plan of two or more feature lines must cost less than those lines at their retail prices in
     * force, each its tiered amount for its quantity; returns the warnings (a discount outside 10–35%).
     *
     * @return list<string>
     *
     * @throws CatalogChangeRejected components_unpriced · not_below_retail
     */
    private static function retailCheck(int $planItemId, int $vnd): array
    {
        /** @var list<object{code: string, qty: int|string, price_id: int|string|null, price_vnd: int|string|null}> $lines */
        $lines = DB::select(
            'select f.code, pi.qty, p.id as price_id, p.price_vnd
            from billing_plan_items pi join billing_items f on f.id = pi.feature_item_id
            left join lateral (
                select p.id, p.price_vnd from billing_item_prices p
                where p.item_id = f.id and p.cancelled_at is null and p.effective_from <= clock_timestamp()
                order by p.effective_from desc, p.id desc limit 1
            ) p on true
            where pi.plan_item_id = ?',
            [$planItemId],
        );
        if (count($lines) < 2) {
            return [];
        }
        $tiers = PriceTiers::of(array_values(array_map(static fn (object $line): int => Cast::int($line->price_id),
            array_filter($lines, static fn (object $line): bool => $line->price_id !== null))));

        $retail = 0;
        $unpriced = [];
        foreach ($lines as $line) {
            if ($line->price_id === null) {
                $unpriced[] = Cast::string($line->code);

                continue;
            }
            // a feature's tiers never quote by hand (the database refuses it), so the amount is a number
            $retail += PriceTiers::amount(Cast::int($line->price_vnd), $tiers[Cast::int($line->price_id)] ?? [], Cast::int($line->qty)) ?? 0;
        }
        if ($unpriced !== []) {
            throw new CatalogChangeRejected('components_unpriced', ['codes' => $unpriced]);
        }
        if ($vnd >= $retail) {
            throw new CatalogChangeRejected('not_below_retail', ['retail_vnd' => $retail]);
        }

        // the discount in whole basis points, floor((retail − price) × 10 000 ÷ retail), is outside 1 000–3 500;
        // compared without multiplying a sum of up to 60 × 20 × MAX_PRICE by 10 000, which would not fit an int
        $cut = $retail - $vnd;
        $below = $cut * 10 < $retail;
        $above = $cut >= intdiv(3501 * $retail + 9_999, 10_000);

        return $below || $above ? ['discount_outside_range'] : [];
    }
}
