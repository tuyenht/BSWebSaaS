<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The posts of each website that stand at a stage of its approval workflow, for the number on the
 * «Hộp duyệt» menu (asked once a minute for every reviewer with the admin open) and the review lists.
 * Partial: a post outside a workflow, approved for later (scheduled_by) or in the Trash is not in it.
 * The same shape as entry_drafts_queue, the pending changes of live posts.
 *
 * Measured on PostgreSQL 17 as app_user under RLS, a website of 100,000 posts with 5 waiting: the count
 * reads 5 pages instead of 5,013.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'entries_review_idx';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]) !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON entries (site_id, workflow_state) WHERE workflow_state IS NOT NULL AND scheduled_by IS NULL AND deleted_at IS NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
