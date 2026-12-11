<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\PriceFloor;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use stdClass;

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
 *  - a service with price levels has no price of its own («Từ» is its cheapest level, §13.10 item 2);
 *  - «Trả trước 12 tháng chỉ tính» (yearly_months, 9–12) only on a plan (§2.2 a);
 *  - never below the floor (Shared\Contracts\PriceFloor), monthly or per purchase, and the yearly
 *    price counted per month (price × months ÷ 12) too (G:656); the floor is recorded on the row;
 *  - a plan made of two or more feature lines costs less than those features bought one by one at
 *    their prices in force (§12.2); a plan of a single line may cost the same (§12.6). A discount below
 *    10% or above 35% is allowed with a warning;
 *  - a rise for customers already on the item (apply_to `renewal`, «Khách đang dùng» > 0) starts at
 *    least N days ahead (platform setting, 15 by default, §12.7 a), N recorded on the row. A cut, or a
 *    price for new buyers only, may start today (§5). A customer may hold any earlier price, one bought
 *    under a `new_only` row included, and a new `renewal` row moves every holder of an older price at
 *    renewal (§5): so a rise is a higher monthly price than the lowest price any customer could hold
 *    (every row not cancelled that is or was in force, of any apply_to), or a higher yearly price
 *    (price × months, a row without «Trả trước 12 tháng chỉ tính» counted as 12 months) than the lowest
 *    yearly price of those rows;
 *  - the catalog version moves on (§13.4.4) and the trail gets one line, in the same transaction. The
 *    version row is the last row this locks, so a save of several items that locked them all first
 *    never waits on another save while holding it.
 */
final readonly class SchedulePrice
{
    /** The highest price taken: far above anything sold; every sum and product checked here stays an int. */
    public const int MAX_PRICE = 1_000_000_000_000;

    /** A schedule this far in the past means «now» (the form took a while to send). */
    private const int SLACK_SECONDS = 60;

    public function __construct(private BillingAccess $access, private PriceFloor $floor) {}

    /**
     * @param  array{price_vnd?: mixed, effective_from?: mixed, yearly_months?: mixed, tax_code?: mixed, vat_rate_bp?: mixed, apply_to?: mixed}  $price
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

        try {
            return DB::transaction(function () use ($actor, $code, $vnd, $yearly, $taxCode, $rate, $applyTo, $given): array {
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

                $floor = $this->floor->floorFor(Cast::string($item->code), $from);
                if ($floor !== null && ($vnd < $floor || ($yearly !== null && $vnd * $yearly < $floor * 12))) {
                    throw new CatalogChangeRejected('below_floor', ['floor_vnd' => $floor]);
                }

                $warnings = $item->kind === 'plan' ? self::retailCheck($itemId, $vnd) : [];

                $current = Catalog::priceInForce($itemId, 'renewal');
                $rise = self::isRise($itemId, $vnd, $yearly);
                $notice = null;
                if ($rise && $applyTo === 'renewal' && Catalog::hasCustomers($item)) {
                    $notice = CatalogSettings::noticeDays();
                    $earliest = $now->addDays($notice);
                    if ($from->lt($earliest)) {
                        throw new CatalogChangeRejected('notice', ['days' => $notice, 'earliest' => $earliest->toIso8601String()]);
                    }
                }

                DB::table('billing_item_prices')->insert([
                    'item_id' => $itemId, 'effective_from' => Catalog::at($from), 'price_vnd' => $vnd, 'yearly_months' => $yearly,
                    'tax_code' => $taxCode, 'vat_rate_bp' => $rate, 'apply_to' => $applyTo, 'floor_vnd' => $floor,
                    'notice_days' => $notice, 'reason' => 'manual', 'created_by' => Cast::int($actor->getKey()),
                ]);
                $version = CatalogSettings::bumpVersion();

                Catalog::audit($actor, 'billing.price.scheduled', [
                    'item' => $item->code, 'price_vnd' => $vnd, 'yearly_months' => $yearly, 'tax_code' => $taxCode, 'vat_rate_bp' => $rate,
                    'apply_to' => $applyTo, 'effective_from' => Catalog::at($from), 'floor_vnd' => $floor, 'notice_days' => $notice,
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
     */
    private static function isRise(int $itemId, int $vnd, ?int $yearly): bool
    {
        $held = DB::selectOne(
            'with held as (select id, effective_from, price_vnd, yearly_months, apply_to from billing_item_prices
                where item_id = ? and cancelled_at is null and effective_from <= clock_timestamp()),
            renewal as (select effective_from, id from held where apply_to = \'renewal\' order by effective_from desc, id desc limit 1)
            select min(price_vnd) as monthly, min(price_vnd * coalesce(yearly_months, 12)) as yearly
            from held where not exists (select 1 from renewal) or (effective_from, id) >= (select effective_from, id from renewal)',
            [$itemId],
        );
        if (! $held instanceof stdClass || $held->monthly === null) {
            return false;
        }

        return $vnd > Cast::int($held->monthly) || $vnd * ($yearly ?? 12) > Cast::int($held->yearly);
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
     * force; returns the warnings (a discount outside 10–35%).
     *
     * @return list<string>
     *
     * @throws CatalogChangeRejected components_unpriced · not_below_retail
     */
    private static function retailCheck(int $planItemId, int $vnd): array
    {
        /** @var list<object{code: string, qty: int|string, price_vnd: int|string|null}> $lines */
        $lines = DB::select(
            'select f.code, pi.qty,
                (select p.price_vnd from billing_item_prices p
                 where p.item_id = f.id and p.cancelled_at is null and p.effective_from <= clock_timestamp()
                 order by p.effective_from desc, p.id desc limit 1) as price_vnd
            from billing_plan_items pi join billing_items f on f.id = pi.feature_item_id
            where pi.plan_item_id = ?',
            [$planItemId],
        );
        if (count($lines) < 2) {
            return [];
        }

        $retail = 0;
        $unpriced = [];
        foreach ($lines as $line) {
            if ($line->price_vnd === null) {
                $unpriced[] = Cast::string($line->code);

                continue;
            }
            $retail += Cast::int($line->price_vnd) * Cast::int($line->qty);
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
