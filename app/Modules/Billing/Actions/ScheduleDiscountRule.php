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
 *  - a smaller discount than one some customer of the group may hold is a price rise for them. A
 *    customer may hold any earlier row of the step, one under `new_only` included, and a new `renewal`
 *    row reaches them all at renewal (§5), so the base is the largest discount of every row of the step
 *    not cancelled that is or was in force, of any apply_to. With `apply_to` `renewal` and
 *    customers on any item of the group, it starts at least N days ahead (the platform's notice, §12.7 a;
 *    «đổi bậc qua lịch đổi giá có báo trước 15 ngày», §13.4 item 4). A new step, a larger discount, or
 *    a step for new buyers only may start today;
 *  - the catalog version moves on and the trail gets one line, in the same transaction.
 *
 * The group row is locked from the checks to the insert, so two staff never schedule the same step at once.
 * "Now" is the database's, taken after that lock and stored to the microsecond (Catalog::now), like a
 * price's.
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
                if ((clone $step)->whereRaw('effective_from > now()')->exists()) {
                    throw new CatalogChangeRejected('schedule_pending', ['group' => $groupKey]);
                }
                // the step in force for those who renew now, for the trail
                $current = (clone $step)->where('apply_to', 'renewal')->whereRaw('effective_from <= now()')
                    ->orderByDesc('effective_from')->orderByDesc('id')->first();
                // the largest discount a customer may hold: customers renew onto the newest renewal step, so they
                // hold it or a step in force after it (new_only included), never an older one
                $held = $current === null
                    ? (clone $step)->whereRaw('effective_from <= now()')->max('discount_bp')
                    : (clone $step)->whereRaw('effective_from <= now()')
                        ->whereRaw('(effective_from, id) >= (?::timestamptz, ?)', [$current->effective_from, $current->id])
                        ->max('discount_bp');

                $notice = null;
                if ($held !== null && $discountBp < Cast::int($held) && $applyTo === 'renewal'
                    && self::customers(Cast::string($groupKey)) > 0) {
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
                    'effective_from' => $at->toIso8601String(), 'notice_days' => $notice, 'catalog_version' => $version,
                ]);

                return ['effective_from' => $at, 'notice_days' => $notice];
            });
        } catch (UniqueConstraintViolationException) {
            // not a schedule waiting: under the group's lock one is refused above. Another row of the step
            // starts at this very instant, written earlier in the same transaction
            throw new CatalogChangeRejected('same_moment', ['group' => $group]);
        }
    }

    /** Customers on any item of the group (billing_item_counters). */
    public static function customers(string $groupKey): int
    {
        return Cast::int(DB::table('billing_item_counters as c')->join('billing_items as b', 'b.id', '=', 'c.item_id')
            ->where('b.discount_group', $groupKey)->sum('c.active_count'));
    }
}
