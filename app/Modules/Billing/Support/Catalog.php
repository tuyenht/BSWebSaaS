<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Reads shared by the catalog's Actions (billing-pricing-spec §2.2 b): an item by its code, the price in
 * force (the newest row not cancelled with effective_from ≤ the database's clock) and the schedule (the
 * one later row not cancelled). "Now" is clock_timestamp() (see now()). Small, indexed lookups: UNIQUE code, (item_id, effective_from DESC, id DESC).
 */
final class Catalog
{
    /**
     * The item with $code, its row locked until the caller's transaction ends: every writer of an item
     * or of what hangs from it (prices, texts, components) locks it first, so two staff never interleave.
     *
     * @throws CatalogChangeRejected item_not_found
     */
    public static function lockItem(string $code): stdClass
    {
        $item = DB::table('billing_items')->where('code', $code)->lockForUpdate()->first();
        if (! $item instanceof stdClass) {
            throw new CatalogChangeRejected('item_not_found', ['code' => $code]);
        }

        return $item;
    }

    /**
     * "Now" for a catalog write: the database's clock when it is read (clock_timestamp()), to the
     * microsecond. Callers read it after their lock, and every check of what is in force or still pending
     * compares with clock_timestamp() too, never with now() (the transaction's start): a row that a save
     * begun later committed before this lock is then in force here, not pending. A row written from it is
     * in force for the rest of the transaction (a feature priced and a plan checked against it in one
     * save), and two writes of one item read two instants. PHP's clock is never used: it runs apart from
     * the database's, and a bound date loses its microseconds (at()). The database's own guard
     * (billing_dated_row_guard) refuses an insert more than five minutes before now(), which this clock
     * never is.
     */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::parse(Cast::string(DB::scalar('select clock_timestamp()')))->utc();
    }

    /**
     * An instant as written to or compared in a query: UTC to the microsecond, with its offset. Laravel
     * binds a date as 'Y-m-d H:i:s', cutting the microseconds off, so a date is never bound as it is.
     */
    public static function at(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.uP');
    }

    /**
     * Locks plan rows until the caller's transaction ends, in id order: $planIds, or every plan when null.
     * Every catalog writer that touches a plan takes its locks in one order — the plan row, then the
     * plan's item, then component items in id order — the order SavePlan already follows (the plan row
     * is saved, then its item is kept in step), so two writers never wait on each other in a circle.
     *
     * @param  list<int>|null  $planIds
     */
    public static function lockPlans(?array $planIds = null): void
    {
        if ($planIds === []) {
            return;
        }

        DB::table('plans')->when($planIds !== null, fn (Builder $q): Builder => $q->whereIn('id', $planIds ?? []))
            ->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Locks items until the caller's transaction ends, in one pass in id order: those of $update for
     * update, the others of $share shared (an id in both is locked for update). One statement for each
     * run of ids taken the same way, so the rows are still taken in id order and two writers locking
     * overlapping items never wait on each other in a circle.
     *
     * @param  list<int>  $update
     * @param  list<int>  $share
     */
    public static function lockItemIds(array $update, array $share = []): void
    {
        $mode = array_fill_keys($share, false);
        foreach ($update as $id) {
            $mode[$id] = true;
        }
        ksort($mode);

        /** @var list<array{0: bool, 1: list<int>}> $runs */
        $runs = [];
        foreach ($mode as $id => $forUpdate) {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last][0] === $forUpdate) {
                $runs[$last][1][] = $id;
            } else {
                $runs[] = [$forUpdate, [$id]];
            }
        }
        foreach ($runs as [$forUpdate, $ids]) {
            $query = DB::table('billing_items')->whereIn('id', $ids)->orderBy('id');
            ($forUpdate ? $query->lockForUpdate() : $query->sharedLock())->pluck('id');
        }
    }

    /**
     * The price in force: the newest row not cancelled with effective_from ≤ clock_timestamp(). With $applyTo
     * `renewal`, only a row that reaches customers already on the item when they renew (§5). Not the
     * base of a rise: a customer may hold any earlier price (SchedulePrice).
     */
    public static function priceInForce(int $itemId, ?string $applyTo = null): ?stdClass
    {
        return self::newestInForce(DB::table('billing_item_prices')->where('item_id', $itemId)
            ->when($applyTo !== null, fn (Builder $q): Builder => $q->where('apply_to', $applyTo)));
    }

    /** The price in force (priceInForce()) of the item a plan is sold as; one query, null when it has none. */
    public static function planPriceInForce(int $planId): ?stdClass
    {
        return self::newestInForce(DB::table('billing_item_prices')
            ->where('item_id', fn (Builder $q): Builder => $q->select('id')->from('billing_items')->where('plan_id', $planId)));
    }

    /** The schedule waiting: the row not cancelled with effective_from > clock_timestamp(). */
    public static function pendingPrice(int $itemId): ?stdClass
    {
        $row = DB::table('billing_item_prices')->where('item_id', $itemId)->whereNull('cancelled_at')
            ->whereRaw('effective_from > clock_timestamp()')
            ->orderBy('effective_from')->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * The schedule waiting for each of $itemIds (pendingPrice), in one query whatever their number: item id
     * → its row (id, item_id, effective_from, price_vnd, yearly_months, tax_code, vat_rate_bp, apply_to). An
     * item with nothing scheduled is left out.
     *
     * @param  list<int>  $itemIds
     * @return array<int, stdClass>
     */
    public static function pendingPrices(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $rows = DB::select(sprintf(<<<'SQL'
            select distinct on (item_id) id, item_id, effective_from, price_vnd, yearly_months, tax_code, vat_rate_bp, apply_to
            from billing_item_prices
            where item_id in (%s) and cancelled_at is null and effective_from > clock_timestamp()
            order by item_id, effective_from, id
            SQL, implode(',', array_fill(0, count($itemIds), '?'))), $itemIds);

        $pending = [];
        foreach ($rows as $row) {
            if ($row instanceof stdClass) {
                $pending[Cast::int($row->item_id)] = $row;
            }
        }

        return $pending;
    }

    /** Customers on the item now («Khách đang dùng», billing_item_counters). */
    public static function activeCount(int $itemId): int
    {
        return Cast::int(DB::table('billing_item_counters')->where('item_id', $itemId)->value('active_count'));
    }

    /**
     * Whether anyone is on the item now, for the notice rule: its counter, and for a ready plan also a live
     * website of a live customer on it, as ItemCounters counts one (the plan it carries, its own else its
     * customer's, or a plan subscription of it still running; each an indexed EXISTS: a
     * ready plan's counter is corrected only nightly, billing:reconcile-counters, as the plan changes do not
     * write it, and a price rise must never skip its notice because a customer joined since). A feature, a service and the custom plan item
     * are counted in the transaction that changes what a subscription holds (ItemCounters), which holds the
     * item FOR KEY SHARE until it commits; the notice rule reads this under the item's FOR UPDATE
     * (SchedulePrice), so it waits for that writer and then reads its count.
     */
    public static function hasCustomers(stdClass $item): bool
    {
        return self::withCustomers([Cast::int($item->id)]) !== [];
    }

    /**
     * Which of $itemIds have someone on them now (hasCustomers), in one query whatever their number.
     *
     * @param  list<int>  $itemIds
     * @return list<int> sorted
     */
    public static function withCustomers(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return array_values(array_map(static fn (mixed $id): int => Cast::int($id), DB::table('billing_items as b')
            ->leftJoin('billing_item_counters as c', 'c.item_id', '=', 'b.id')
            ->whereIn('b.id', $itemIds)
            ->where(fn (Builder $q): Builder => $q->where('c.active_count', '>', 0)
                ->orWhere(fn (Builder $plan): Builder => $plan->where('b.kind', 'plan')->where('b.is_composition', false)
                    ->where(fn (Builder $on): Builder => $on
                        // a website carrying the plan as its own (sites_plan_id_index)…
                        ->whereExists(fn (Builder $e): Builder => $e->from('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
                            ->whereColumn('s.plan_id', 'b.plan_id')->whereNull('t.deleted_at')->whereNull('s.deleted_at'))
                        // …or carrying none, its customer on it (tenants_plan_id_index)…
                        ->orWhereExists(fn (Builder $e): Builder => $e->from('tenants as t')->join('sites as s', 's.tenant_id', '=', 't.id')
                            ->whereColumn('t.plan_id', 'b.plan_id')->whereNull('s.plan_id')->whereNull('t.deleted_at')->whereNull('s.deleted_at'))
                        // …or with a plan subscription on it still running (subscriptions_item_index)
                        ->orWhereExists(fn (Builder $e): Builder => $e->from('subscriptions as sub')
                            ->join('sites as s', 's.id', '=', 'sub.site_id')->join('tenants as t', 't.id', '=', 's.tenant_id')
                            ->whereColumn('sub.item_id', 'b.id')->where('sub.kind', 'plan')->whereIn('sub.status', ['pending', 'active', 'past_due'])
                            ->whereNull('t.deleted_at')->whereNull('s.deleted_at')))))
            ->orderBy('b.id')->pluck('b.id')->all()));
    }

    /**
     * One line of the trail, in the caller's transaction: a catalog write without its line is rolled back.
     * $actor null: the platform did it on its own (a scheduled run), named `system`.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function audit(?User $actor, string $action, array $meta): void
    {
        Audit::recordOrFail($action, [
            'site_id' => null,
            'actor_id' => $actor === null ? null : Cast::int($actor->getKey()),
            'actor_label' => $actor === null ? 'system' : $actor->email,
            'meta' => $meta,
        ]);
    }

    /** The newest of $prices not cancelled with effective_from ≤ clock_timestamp(). */
    private static function newestInForce(Builder $prices): ?stdClass
    {
        $row = $prices->whereNull('cancelled_at')
            ->whereRaw('effective_from <= clock_timestamp()')
            ->orderByDesc('effective_from')->orderByDesc('id')->first();

        return $row instanceof stdClass ? $row : null;
    }
}
