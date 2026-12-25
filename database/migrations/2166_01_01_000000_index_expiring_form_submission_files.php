<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of 2165_01_01_000000 (form_submission_files.keep_months, delete_after). No column
 * change here.
 *
 *  1. VALIDATE CONSTRAINT form_submission_files_keep_check: reads the table once under SHARE UPDATE
 *     EXCLUSIVE, which lets reads and writes through. Validating a validated constraint does nothing.
 *  2. form_submission_files_expiry_idx (site_id, delete_after, id), only the files that have a period and
 *     still belong to a lead: the hourly `forms:sweep-files` asks each website for the ones whose period
 *     has ended, oldest first. A website with none costs one empty index read, and a file leaves the
 *     index the moment the sweeper takes it off its lead.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 * down() drops the index; the CHECK goes with 2165_01_01_000000's down().
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'form_submission_files_expiry_idx';

    public function up(): void
    {
        DB::statement('ALTER TABLE form_submission_files VALIDATE CONSTRAINT form_submission_files_keep_check');

        $invalid = DB::selectOne(
            'SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid',
            [self::INDEX],
        );
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON form_submission_files (site_id, delete_after, id) WHERE delete_after IS NOT NULL AND form_submission_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
