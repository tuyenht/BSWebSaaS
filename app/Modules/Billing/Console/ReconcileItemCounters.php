<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\ItemCounters;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Re-count «Khách đang dùng» of every item of the sales catalog that has customers to count
 * (billing_item_counters, billing-pricing-spec §2.2 d, §13.10 item 7) and correct a drifted one, logging
 * each (item, old → new). Scheduled nightly; safe to re-run: only rows that differ are written, so a second
 * run reports 0.
 *
 *  - A ready plan: the live websites of live customers on it, counted as when the counters were first filled.
 *  - A feature, a service and the custom plan item: the subscriptions still running that hold them, counted
 *    as the writers count them (ItemCounters::heldSql: once per feature in a set not retired, the custom
 *    plan item with it, the service of a service subscription).
 * AI packs have no source yet and are left as they are. A counter row missing for a counted item is created.
 *
 * The counter rows are locked FOR UPDATE in item id order before anything is counted, and nothing else is
 * locked: a writer moving a counter holds the row until it commits, so the count read after the lock sees
 * its subscriptions, and one that moves it after this commits adds to the corrected value.
 *
 * Not the per-website `counters:reconcile` (Shared\Contracts\CounterReconciler): those totals live in
 * each website's tenant context, while these are platform-wide.
 */
final class ReconcileItemCounters extends Command
{
    #[\Override]
    protected $signature = 'billing:reconcile-counters {--dry-run : Report the drift without correcting it}';

    #[\Override]
    protected $description = 'Re-count the customers on every plan, feature and service of the sales catalog and correct the stored totals (safe to re-run)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $drifted = DB::transaction(function () use ($dry): array {
            if (! $dry) {
                DB::select('select item_id from billing_item_counters order by item_id for update');
            }

            /** @var list<object{id: int|string, code: string, stored: int|string|null, counted: int|string}> $rows */
            $rows = DB::select(
                'with live as (
                    select t.plan_id, count(*)::int as n
                    from sites s join tenants t on t.id = s.tenant_id
                    where t.deleted_at is null and s.deleted_at is null and t.plan_id is not null
                    group by t.plan_id
                ), held as (
                    select h.item_id, count(*)::int as n from ('.ItemCounters::heldSql(false).") h group by h.item_id
                ), counted as (
                    select b.id, b.code::text as code,
                        case when b.kind = 'plan' and not b.is_composition then coalesce(l.n, 0) else coalesce(h.n, 0) end as n
                    from billing_items b
                    left join live l on l.plan_id = b.plan_id
                    left join held h on h.item_id = b.id
                    where b.kind in ('plan', 'feature', 'service')
                )
                select k.id, k.code, c.active_count as stored, k.n as counted
                from counted k
                left join billing_item_counters c on c.item_id = k.id
                where c.active_count is distinct from k.n
                order by k.id",
            );

            $drifted = [];
            foreach ($rows as $row) {
                $drifted[] = ['id' => Cast::int($row->id), 'code' => Cast::string($row->code),
                    'stored' => $row->stored === null ? null : Cast::int($row->stored), 'counted' => Cast::int($row->counted)];
            }
            if ($dry || $drifted === []) {
                return $drifted;
            }

            DB::table('billing_item_counters')->upsert(
                array_map(static fn (array $d): array => ['item_id' => $d['id'], 'active_count' => $d['counted'], 'updated_at' => now()], $drifted),
                ['item_id'],
                ['active_count', 'updated_at'],
            );

            return $drifted;
        });

        foreach ($drifted as $d) {
            $was = $d['stored'] ?? 'missing';
            if (! $dry) {
                Log::warning('Billing item counter drifted', ['item' => $d['code'], 'stored' => $d['stored'], 'counted' => $d['counted']]);
            }
            $this->line("{$d['code']}: {$was} → {$d['counted']}");
        }

        $count = count($drifted);
        $this->info($dry ? "{$count} item counter(s) drifted (dry run: nothing corrected)." : "Corrected {$count} item counter(s).");

        return self::SUCCESS;
    }
}
