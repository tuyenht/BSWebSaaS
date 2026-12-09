<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of adding sites.plan_id (2115_01_01_000000), run outside any transaction:
 *
 *   sites_plan_id_index — deleting a plan makes Postgres look for the websites still on it
 *       (`WHERE plan_id = $1`, the RESTRICT check), and PlatformPlans::discardCopy asks the same
 *       question first. Partial on IS NOT NULL: the lookup's `=` implies the predicate, so the
 *       planner still uses it, and websites on no plan stay out of it. Built CONCURRENTLY: writes to
 *       sites go on meanwhile.
 *   VALIDATE CONSTRAINT sites_plan_id_foreign — checks the rows written before the key existed. It
 *       holds a lock that blocks neither reads nor writes of sites or plans while it scans.
 *
 * Size (estimated, not measured): about 10,000 websites, about 20 bytes an index entry ≈ 0.2 MB; the
 * validation reads the table once (seconds at most). `sites` is a platform-wide table (D6: no site_id,
 * no RLS).
 *
 * Only an index build and a validation, no column change, so a `select *` on sites never sees a
 * changed result type during this file. CONCURRENTLY forbids a transaction, so a mid-run failure must
 * be safely re-runnable: an index an interrupted build left INVALID is dropped and built again (IF NOT
 * EXISTS alone would keep it), and validating a validated key does nothing. Expand-only; down() drops
 * the index (the key itself goes with 2115_01_01_000000's down()).
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'sites_plan_id_index';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON sites (plan_id) WHERE plan_id IS NOT NULL');
        DB::statement('ALTER TABLE sites VALIDATE CONSTRAINT sites_plan_id_foreign');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
