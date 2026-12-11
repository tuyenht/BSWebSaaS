<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * «Khách đang dùng» of the items bought through subscriptions (billing_item_counters), kept in the
 * transaction that changes what a subscription holds. A subscription still running (pending, active or
 * past due) counts once on:
 *  - each feature it holds in a set of its custom plan that is not retired (staged and next ones
 *    included: whoever a price rise of the feature may reach is counted), and on the custom plan item
 *    itself (`plan.custom`) while it holds such a set;
 *  - the service item of a service subscription.
 * A ready plan is counted from its customers instead (the live websites of live customers on it,
 * billing:reconcile-counters), never here.
 *
 * A writer names each subscription it is about to change (BillingLocks::counted(), under the
 * subscription's FOR UPDATE, before the change) and, once its sets and lines are written, the counters
 * move by the difference (BillingLocks::counters(): the rows locked in ascending item id, after the sets,
 * before the e-invoice). The writer holds every item it adds a holder on FOR KEY SHARE until it commits,
 * so a price rise (SchedulePrice: the item FOR UPDATE, then the counter) waits for it and reads the new
 * count. billing:reconcile-counters counts the same way (held()) and corrects drift nightly.
 */
final class ItemCounters
{
    /** How many times heldSql(true) binds its subscription ids. */
    public const int FILTERS = 3;

    /** The subscription statuses that hold what they bought. */
    public const string RUNNING = "('pending', 'active', 'past_due')";

    /**
     * The SQL of what running subscriptions hold: one row (subscription_id, item_id) per subscription and
     * item it counts on, every subscription, or when $only those in a bigint[] bound three times (FILTERS).
     */
    public static function heldSql(bool $only): string
    {
        $running = self::RUNNING;
        $filter = $only ? 'and s.id = any(?::bigint[])' : '';

        return <<<SQL
            select st.subscription_id, l.feature_item_id as item_id
            from subscription_item_sets st
            join subscriptions s on s.id = st.subscription_id
            join subscription_items l on l.set_id = st.id
            where st.state <> 'retired' and s.status in {$running} {$filter}
            union
            select st.subscription_id, c.id
            from subscription_item_sets st
            join subscriptions s on s.id = st.subscription_id
            join billing_items c on c.is_composition
            where st.state <> 'retired' and s.status in {$running} {$filter}
            union
            select s.id, s.item_id
            from subscriptions s
            where s.kind = 'service' and s.status in {$running} {$filter}
            SQL;
    }

    /**
     * How many of the subscriptions $ids hold each item now (held()), in one query.
     *
     * @param  list<int>  $ids
     * @return array<int, int> item id => holders among $ids
     */
    public static function held(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::select('select h.item_id, count(*) as n from ('.self::heldSql(true).') h group by h.item_id',
            array_fill(0, self::FILTERS, self::pgArray($ids)));

        $held = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $held[Cast::int($row->item_id ?? null)] = Cast::int($row->n ?? null);
            }
        }

        return $held;
    }

    /**
     * Moves the counters by $delta (item id => change), the rows locked in ascending item id first; a count
     * never goes below 0 (a drift the nightly recount corrects, never a refusal of the customer's write), and
     * a row missing for an item gained is created.
     *
     * @param  array<int, int>  $delta
     */
    public static function apply(array $delta): void
    {
        $delta = array_filter($delta, static fn (int $d): bool => $d !== 0);
        if ($delta === []) {
            return;
        }
        ksort($delta);
        $ids = array_keys($delta);
        $locked = DB::select('select item_id from billing_item_counters where item_id = any(?::bigint[]) order by item_id for update', [self::pgArray($ids)]);
        $have = array_map(static fn (object $row): int => Cast::int($row->item_id ?? null), array_filter($locked, is_object(...)));

        DB::update(<<<'SQL'
            update billing_item_counters c set active_count = greatest(c.active_count + d.delta, 0), updated_at = now()
            from unnest(?::bigint[], ?::int[]) as d(item_id, delta)
            where c.item_id = d.item_id
            SQL, [self::pgArray($ids), self::pgArray(array_values($delta))]);

        $missing = array_filter($delta, static fn (int $d, int $id): bool => $d > 0 && ! in_array($id, $have, true), ARRAY_FILTER_USE_BOTH);
        foreach ($missing as $id => $d) {
            DB::insert(
                'insert into billing_item_counters (item_id, active_count, updated_at) values (?, ?, now())
                on conflict (item_id) do update set active_count = billing_item_counters.active_count + excluded.active_count, updated_at = now()',
                [$id, $d],
            );
        }
    }

    /** @param list<int> $values a Postgres array literal of them, bound as one parameter */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (int $v): string => (string) $v, $values)).'}';
    }
}
