<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Console;

use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Re-count each customer's live websites (`tenants.live_site_count`: its websites not in the trash, the
 * customer list's «Nhiều website trước») and correct a drifted count, logging each (customer, old → new).
 * The database keeps the count (the trigger sites_live_site_count, 2070_01_01_000100); this nightly pass
 * heals a count written while the trigger could not see it. Only counts that differ are written, so a
 * second run reports «corrected 0».
 *
 * Every customer, trashed ones too (the trigger counts for them as well), --chunk at a time in id order,
 * each chunk in a transaction of its own:
 *  - the chunk's customer rows are locked FOR NO KEY UPDATE in id order first. This mode still waits on the
 *    trigger's UPDATE (both take the row's update lock), so the count stays exact, and it does not conflict
 *    with the key share an insert that references a customer takes (a website, a subscription…), so those
 *    inserts are not blocked by the chunk. The trigger updates the same rows
 *    (the lower id first when a website changes customer), so a website change either committed before
 *    the lock, and the count below sees it, or waits for this chunk to commit and adds itself to the
 *    corrected value. A change whose website row is written but whose count waits is not yet visible to
 *    the count: it adds its own one afterwards. Never counted twice, never lost;
 *  - then, in a new statement (READ COMMITTED: a snapshot taken after the locks), each customer's live
 *    websites are counted on sites_tenant_id_live_index and compared with the stored count; the ones that
 *    differ are written in one UPDATE. Nothing can move these counts in between: they are locked.
 * Locks are held for one chunk only (a few milliseconds), so a website write waits at most that long.
 */
final class ReconcileSiteCounts extends Command
{
    #[\Override]
    protected $signature = 'customers:reconcile-site-counts {--chunk=1000 : Customers checked per transaction}';

    #[\Override]
    protected $description = "Re-count every customer's live websites and correct the stored count (safe to re-run)";

    public function handle(): int
    {
        $chunk = max(1, Cast::int($this->option('chunk'), 1000));
        $last = 0;
        $checked = 0;
        $corrected = 0;

        do {
            [$ids, $drifted] = DB::transaction(function () use ($last, $chunk): array {
                /** @var list<int> $ids */
                $ids = array_map(static fn (mixed $id): int => Cast::int($id), DB::table('tenants')
                    ->where('id', '>', $last)->orderBy('id')->limit($chunk)->lock('for no key update')->pluck('id')->all());
                if ($ids === []) {
                    return [[], []];
                }
                $list = '{'.implode(',', $ids).'}';

                $rows = DB::select(
                    'select t.id, t.ulid, t.live_site_count as stored,
                        (select count(*)::int from sites s where s.tenant_id = t.id and s.deleted_at is null) as counted
                    from tenants t
                    where t.id = any(?::bigint[])
                    order by t.id',
                    [$list],
                );
                $drifted = [];
                foreach ($rows as $row) {
                    $row = (array) $row;
                    $stored = Cast::int($row['stored'] ?? null);
                    $counted = Cast::int($row['counted'] ?? null);
                    if ($stored !== $counted) {
                        $drifted[] = ['id' => Cast::int($row['id'] ?? null), 'ulid' => trim(Cast::string($row['ulid'] ?? null)), 'stored' => $stored, 'counted' => $counted];
                    }
                }
                if ($drifted !== []) {
                    DB::update(
                        'update tenants t set live_site_count = d.n from unnest(?::bigint[], ?::int[]) as d(id, n) where t.id = d.id',
                        ['{'.implode(',', array_column($drifted, 'id')).'}', '{'.implode(',', array_column($drifted, 'counted')).'}'],
                    );
                }

                return [$ids, $drifted];
            });

            $checked += count($ids);
            foreach ($drifted as $d) {
                Log::warning('Customer website count drifted', ['tenant' => $d['ulid'], 'stored' => $d['stored'], 'counted' => $d['counted']]);
                $this->line("{$d['ulid']}: {$d['stored']} → {$d['counted']}");
                $corrected++;
            }
            $last = $ids === [] ? $last : $ids[array_key_last($ids)];
        } while (count($ids) === $chunk);

        $this->info("Checked {$checked} customer(s); corrected {$corrected}.");

        return self::SUCCESS;
    }
}
