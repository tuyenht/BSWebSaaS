<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The console's website search and the websites list (Admin\Support\Sites\SiteDirectory) look up a
 * text with a dot in the websites' addresses, anywhere in the name, with `lower(hostname::text) LIKE
 * '%…%'`. No btree serves a match inside a name, so each such search read the whole `domains` table.
 * A trigram GIN index (pg_trgm) on exactly that expression serves it with no change to the SQL.
 * Measured with 100,000 websites and 200,000 addresses (median of five, rows and count of the
 * console search): an address of one website went from 55 + 65 ms to 5 + 6 ms ("minhshop4242-1.vn"),
 * for a 10 MB index this migration builds (CONCURRENTLY) in 2.1 s. A text found in most addresses
 * (".com.vn", "baoson.net") is bounded by the search's own query shape, not by this index. `domains` is read before any website
 * context (no RLS, design D6's known exceptions), so the index leads with the searched expression,
 * the exception the migration rules allow for platform-wide tables backed by measurements;
 * AuditLogIndexesTest pins the definition and plans the search's own lookup on it.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 * Expand-only, no column change; down() drops what up() added.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'domains_hostname_lower_trgm_index';

    public function up(): void
    {
        $invalid = DB::selectOne(
            'SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid',
            [self::INDEX],
        );
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON domains USING gin ((lower(hostname::text)) gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
