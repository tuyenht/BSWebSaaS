<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The scheduled posts and pages of each website by their publish time, for entries:publish-due: which
 * websites have one whose time has come, and the rows themselves. Partial on the scheduled rows out of
 * the Trash, so it holds only what waits for its time; an item leaves it as it goes live. The end-time
 * sweeps have theirs already (entries_expiry_due_idx, products_expiry_due_idx).
 *
 * 176 kB for 5,000 scheduled posts among 1.6 million (PostgreSQL 17).
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'entries_scheduled_due_idx';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]) !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX." ON entries (site_id, published_at) WHERE status = 'scheduled' AND deleted_at IS NULL");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
