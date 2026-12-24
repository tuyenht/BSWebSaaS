<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The index of the platform's AI log, every website's calls newest first (ai_usage_log_page). The log is
 * read across websites, so it leads with the time and not with site_id; a page of one website keeps
 * using (site_id, created_at DESC, id DESC).
 *
 * Measured on 1M calls over 14 days (30% on one website, a long tail over 10,000), a range of 7 days:
 *   - a page of every website: 219 ms → 7 ms (first read), a deep page 101–256 ms → 2–3 ms;
 *   - the calls that ended one way, 1.4% of all: 111 ms → 1.4 ms; the rarest (1 in 2,000): 96 ms → 20 ms;
 *   - the largest website: 156 ms → 1 ms; a small one: 2 ms either way;
 *   - the figures of a day: 162 ms → 61 ms; the counts of 7 days: 138 ms either way (they read them all).
 * A further index led by the status was not needed.
 *
 * Ascending, though the list is newest first: calls are only ever appended, in rising time, and descending
 * keys would split the left-most page in half again and again. Measured after 1M inserts in the order calls
 * are written: 30 MB ascending, 54 MB descending. The list reads the ascending index backwards: 0.06 ms for
 * a deep page's own query. (The times above were taken with a freshly built descending index.)
 *
 * The table is split by month, and an index cannot be built CONCURRENTLY on a split table: the parent's is
 * declared empty (ON ONLY), each month's is built CONCURRENTLY and attached, and the parent's turns valid
 * with the last one. A month made afterwards gets its own when it is attached to the table. No transaction
 * around the whole (CONCURRENTLY forbids it), so a run that stopped half way is run again: a month already
 * attached is skipped, and an index an interrupted build left INVALID is dropped and built again.
 *
 * Every website writes to this log, inside the transaction of the request that called the AI. The steps that
 * lock out writes (the parent's index) or reads too (attaching a month's, and going back) wait 5 seconds at
 * most behind an open request, each in its own short transaction, and then give up and undo themselves:
 * nobody queues behind them for longer, and the run is started again.
 */
return new class extends Migration
{
    private const string INDEX = 'ai_usage_events_created_at_id_idx';

    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->briefly(fn () => DB::statement('CREATE INDEX IF NOT EXISTS '.self::INDEX.' ON ONLY public.ai_usage_events (created_at, id)'));

        $months = DB::scalar(<<<'SQL'
            SELECT string_agg(c.relname, ',' ORDER BY c.relname) FROM pg_inherits h JOIN pg_class c ON c.oid = h.inhrelid
            WHERE h.inhparent = 'public.ai_usage_events'::regclass
              AND NOT EXISTS (
                  SELECT 1 FROM pg_inherits ih JOIN pg_index i ON i.indexrelid = ih.inhrelid
                  WHERE ih.inhparent = to_regclass(?) AND i.indrelid = c.oid
              )
            SQL, ['public.'.self::INDEX]);
        foreach (is_string($months) ? explode(',', $months) : [] as $table) {
            $index = $table.'_created_at_id_idx';
            if (DB::scalar('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', ['public.'.$index]) !== null) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS public.{$index}");
            }
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$index} ON public.{$table} (created_at, id)");
            $this->briefly(fn () => DB::statement('ALTER INDEX public.'.self::INDEX." ATTACH PARTITION public.{$index}"));
        }
    }

    /** The parent's index takes the months' with it. */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->briefly(fn () => DB::statement('DROP INDEX IF EXISTS public.'.self::INDEX));
        }
    }

    /** One short transaction that gives up on a lock after 5s instead of making the websites' calls wait. */
    private function briefly(Closure $step): void
    {
        DB::transaction(function () use ($step): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            $step();
        });
    }
};
