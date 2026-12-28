<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The imported items of a website in the order they were first imported, a page at a time from the id of the
 * last one read (ImportedItems::page): `WHERE site_id = ? AND id > ? ORDER BY id LIMIT 51`, also with a kind,
 * an outcome or a language, which are checked row by row on the way. Without it the page walks the primary key
 * past the rows of every other website, or sorts all of its own.
 *
 * Measured on PostgreSQL as app_user under RLS, 1,000,000 rows, a website of 100,000 of them: the first page
 * 307 ms → 0.1 ms (24,417 pages read → 8), only the failed ones 495 ms → 3.6 ms.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'import_items_site_id_id_index';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]) !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON import_items (site_id, id)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
