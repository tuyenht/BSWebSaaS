<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The lookup that removing an account makes on consent_notices.published_by (2151_000000): the key's
 * ON DELETE SET NULL finds the notices it published with `WHERE published_by = $1`, with no site_id
 * and no RLS, so a site_id-led index cannot serve it (the foreign-key exception,
 * .claude/rules/migrations.md; ForeignKeyIndexCoverageTest checks it). Led by the column and partial
 * on `IS NOT NULL`: the lookup's `=` implies the predicate, and the platform's own versions (no
 * author) stay out of the index.
 *
 * Only CREATE INDEX CONCURRENTLY, no column change. CONCURRENTLY forbids a transaction, so a mid-run
 * failure must be safely re-runnable: an index an interrupted build left INVALID is dropped and built
 * again (IF NOT EXISTS alone would keep it). Expand-only; down() drops what up() added.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'consent_notices_published_by_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON consent_notices (published_by) WHERE published_by IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
