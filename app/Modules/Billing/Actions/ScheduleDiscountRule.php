<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Give a discount group a new step from a date on (billing_discount_rules, append-only; billing-pricing-
 * spec §13.4 item 4): «from `min_value` of `basis`, `discount_bp` off» — e.g. quantity 10 → 5%, cap →
 * 15%. A step is identified by its group, basis and threshold; each new row for it replaces the one in
 * force from its date. The rules are dated like prices, so they follow the price rules:
 *
 *  - from now or later (a minute of slack), one schedule at a time per step;
 *  - a renewal row (`apply_to` `renewal`) in a group someone is on (any item of it, by the live check
 *    of Catalog::withCustomers, not the nightly counters alone) can make their next renewal dearer, so
 *    it starts at least N days ahead (the platform's notice, §12.7 a; «đổi bậc qua lịch đổi giá có báo
 *    trước 15 ngày», §13.4 item 4), unless it is a step that customers
 *    already hold and it keeps or raises their discount. A customer may hold any earlier row of the
 *    step, one under `new_only` included, and a new `renewal` row reaches them all at renewal (§5), so
 *    the base is the largest discount of the rows of the step not cancelled that are or were in force
 *    from the newest renewal row on, of any apply_to. A step new to the group needs the notice: a
 *    threshold above the others with a smaller discount lowers what those who reach it get, as the
 *    discounts within a basis are not added (the highest step reached applies). So does every new or
 *    changed `cap` row: the cap bounds the whole group's discount. A row for new buyers only, a larger
 *    discount on a step held, and any row in a group nobody is on may start today;
 *  - the catalog version moves on and the trail gets one line, in the same transaction; the version row
 *    is the last row this locks.
 *
 * The group row is locked from the checks to the insert, so two staff never schedule the same step at once.
 * "Now" is the database's clock read after that lock (clock_timestamp(), Catalog::now) and stored to the
 * microsecond, and the step's rows in force or pending are read against that clock, like a price's.
 */
final readonly class ScheduleDiscountRule
{
    public const array BASES = ['task_count', 'quantity', 'commitment_months', 'cap'];

    private const int SLACK_SECONDS = 60;

    public function __construct(private BillingAccess $access) {}

    /**
     * @return array{effective_from: CarbonImmutable, notice_days: int|null}
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected invalid · unknown_group · past · schedule_pending · notice
     */
    public function handle(User $actor, string $group, string $basis, int $minValue, int $discountBp, ?DateTimeInterface $from = null, string $applyTo = 'renewal'): array
    {
        $this->access->authorize($actor);

        if (! in_array($basis, self::BASES, true)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'basis']);
        }
        if ($minValue < 0 || $minValue > 32_767 || ($basis === 'cap' && $minValue !== 0)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'min_value']);
        }
        if ($discountBp < 0 || $discountBp > 5000) {
            throw new CatalogChangeRejected('invalid', ['field' => 'discount_bp']);
        }
        if (! in_array($applyTo, ['renewal', 'new_only'], true)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'apply_to']);
        }
        try {
            return DB::transaction(function () use ($actor, $group, $basis, $minValue, $discountBp, $from, $applyTo): array {
                $groupKey = DB::table('billing_discount_groups')->where('key', $group)->lockForUpdate()->value('key');
                if ($groupKey === null) {
                    throw new CatalogChangeRejected('unknown_group', ['group' => $group]);
                }
                $now = Catalog::now();
                $at = $from === null ? $now : CarbonImmutable::instance($from)->utc();
                if ($at->lt($now->subSeconds(self::SLACK_SECONDS))) {
                    throw new CatalogChangeRejected('past');
                }
                $at = $at->max($now);

                $step = DB::table('billing_discount_rules')->where('group_key', $groupKey)->where('basis', $basis)
                    ->where('min_value', $minValue)->whereNull('cancelled_at');
                if ((clone $step)->whereRaw('effective_from > clock_timestamp()')->exists()) {
                    throw new CatalogChangeRejected('schedule_pending', ['group' => $groupKey]);
                }
                // the step in force for those who renew now, for the trail
                $current = (clone $step)->where('apply_to', 'renewal')->whereRaw('effective_from <= clock_timestamp()')
                    ->orderByDesc('effective_from')->orderByDesc('id')->first();
                // the largest discount a customer may hold: customers renew onto the newest renewal step, so they
                // hold it or a step in force after it (new_only included), never an older one
                $held = $current === null
                    ? (clone $step)->whereRaw('effective_from <= clock_timestamp()')->max('discount_bp')
                    : (clone $step)->whereRaw('effective_from <= clock_timestamp()')
                        ->whereRaw('(effective_from, id) >= (?::timestamptz, ?)', [$current->effective_from, $current->id])
                        ->max('discount_bp');

                // only a step customers already renew onto, kept or raised, never makes a renewal dearer; a step offered
                // to new buyers alone is not held by those who renew, so extending it to them needs notice
                $kept = $basis !== 'cap' && $current !== null && $held !== null && $discountBp >= Cast::int($held);
                $notice = null;
                if (! $kept && $applyTo === 'renewal' && self::hasCustomers(Cast::string($groupKey))) {
                    $notice = CatalogSettings::noticeDays();
                    $earliest = $now->addDays($notice);
                    if ($at->lt($earliest)) {
                        throw new CatalogChangeRejected('notice', ['days' => $notice, 'earliest' => $earliest->toIso8601String()]);
                    }
                }

                DB::table('billing_discount_rules')->insert([
                    'group_key' => $groupKey, 'basis' => $basis, 'min_value' => $minValue, 'discount_bp' => $discountBp,
                    'effective_from' => Catalog::at($at), 'apply_to' => $applyTo, 'created_by' => Cast::int($actor->getKey()),
                ]);
                $version = CatalogSettings::bumpVersion();

                Catalog::audit($actor, 'billing.discount.scheduled', [
                    'group' => $groupKey, 'basis' => $basis, 'min_value' => $minValue, 'discount_bp' => $discountBp,
                    'was_bp' => $current instanceof stdClass ? Cast::int($current->discount_bp) : null, 'apply_to' => $applyTo,
                    'effective_from' => Catalog::at($at), 'notice_days' => $notice, 'catalog_version' => $version,
                ]);

                return ['effective_from' => $at, 'notice_days' => $notice];
            });
        } catch (UniqueConstraintViolationException) {
            // not a schedule waiting: under the group's lock one is refused above. Another row of the step
            // starts at this very instant, written earlier in the same transaction
            throw new CatalogChangeRejected('same_moment', ['group' => $group]);
        }
    }

    /**
     * Whether anyone is on an item of the group now (Catalog::withCustomers: the counters and the live check).
     *
     * Features are left out: a feature's group steps are read only when a custom plan is quoted, for a new
     * sale or a change (QuoteSiteComposition: the commitment steps, the task-count step, the step of the
     * tasks added). A custom plan that runs keeps the amount its set holds and is renewed from that set,
     * never from today's steps, so a step change reaches no one who holds the feature and needs no notice.
     */
    public static function hasCustomers(string $groupKey): bool
    {
        $items = array_values(array_map(static fn (mixed $id): int => Cast::int($id),
            DB::table('billing_items')->where('discount_group', $groupKey)->where('kind', '<>', 'feature')->orderBy('id')->pluck('id')->all()));

        return Catalog::withCustomers($items) !== [];
    }
}
