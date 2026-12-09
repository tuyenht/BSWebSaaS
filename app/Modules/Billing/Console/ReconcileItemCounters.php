<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Re-count «Khách đang dùng» of every plan's sales item (billing_item_counters, billing-pricing-spec
 * §2.2 d, §13.10 item 7) and correct a drifted one, logging each (item, old → new). A plan's customers
 * are the live websites of live customers on it, counted as when the counters were first filled.
 * Scheduled nightly; safe to re-run: only rows that differ are written, so a second run reports 0.
 *
 * Only plan items: the other items are bought through subscriptions, which do not exist yet, and a
 * recount that knew no source for them would zero their counters once they do. A counter row missing
 * for a plan item is created.
 *
 * Not the per-website `counters:reconcile` (Shared\Contracts\CounterReconciler): those totals live in
 * each website's tenant context, while these are platform-wide.
 */
final class ReconcileItemCounters extends Command
{
    #[\Override]
    protected $signature = 'billing:reconcile-counters {--dry-run : Report the drift without correcting it}';

    #[\Override]
    protected $description = 'Re-count the customers on every plan of the sales catalog and correct the stored totals (safe to re-run)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $drifted = DB::transaction(function () use ($dry): array {
            /** @var list<object{id: int|string, code: string, stored: int|string|null, counted: int|string}> $rows */
            $rows = DB::select(
                "with live as (
                    select t.plan_id, count(*)::int as n
                    from sites s join tenants t on t.id = s.tenant_id
                    where t.deleted_at is null and s.deleted_at is null and t.plan_id is not null
                    group by t.plan_id
                )
                select b.id, b.code::text as code, c.active_count as stored, coalesce(l.n, 0) as counted
                from billing_items b
                left join billing_item_counters c on c.item_id = b.id
                left join live l on l.plan_id = b.plan_id
                where b.kind = 'plan' and c.active_count is distinct from coalesce(l.n, 0)
                order by b.id",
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
        $this->info($dry ? "{$count} plan counter(s) drifted (dry run: nothing corrected)." : "Corrected {$count} plan counter(s).");

        return self::SUCCESS;
    }
}
