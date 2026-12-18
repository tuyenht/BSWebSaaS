<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who published each banner text: consent_notices.published_by, the account that pressed «Xuất bản
 * bản mới» (ConsentNotices::publishAll()), for the admin's version list. NULL for the platform's own
 * versions, for texts published before this column existed, and once that account is removed.
 *
 *  - bigint NULL → users (id) ON DELETE SET NULL (D4: a soft reference). The text a visitor saw is
 *    proof and stays when its author's account goes. The SET NULL is a referential action: PostgreSQL
 *    runs it as the table's owner and row security does not apply to it, so the RESTRICTIVE
 *    no-update policy of this append-only table does not stop it (tested), while the app itself
 *    still may not UPDATE anything here.
 *  - Not inside `text`: that jsonb is exactly what the visitor saw (publish()'s same-text check), and
 *    it must hold no staff data.
 *  - The app's role gains INSERT on the column only (the table has column-level INSERT grants: it
 *    may still not write id or created_at, and has no UPDATE at all).
 *  - No index on the key: accounts are never hard-deleted, so its SET NULL lookup never runs. The
 *    key is listed with the other staff keys in ForeignKeyIndexCoverageTest; an account-erasure
 *    flow must index it first.
 *
 * Locks: the column add (nullable, no default: metadata only on PG17, no rewrite) and its key take
 * consent_notices' ACCESS EXCLUSIVE lock and a SHARE ROW EXCLUSIVE lock on users, in this
 * migration's one short transaction. The key is checked at once: every row's new column is NULL,
 * so that check is one pass over a small table (a handful of rows per website). The wait for a lock
 * gives up after 5 s (SET LOCAL: this transaction only) rather than queue storefront requests
 * behind it; a run that gives up changed nothing and is re-runnable (IF NOT EXISTS).
 *
 * A column is added: PgBouncer must be restarted after this file (cached `select *` plans).
 *
 * down() drops the column with its key and grant: only the authors' names go. Running 2112's
 * up() again (its tests rebuild the tables) re-grants the old column list without published_by:
 * run this file after it, as ConsentSchemaTest does.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            ALTER TABLE consent_notices
                ADD COLUMN IF NOT EXISTS published_by bigint NULL
                    CONSTRAINT consent_notices_published_by_fk REFERENCES users (id) ON DELETE SET NULL
            SQL);

        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    GRANT INSERT (published_by) ON consent_notices TO app_user;
                END IF;
            END $$
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE consent_notices DROP COLUMN IF EXISTS published_by');
    }
};
