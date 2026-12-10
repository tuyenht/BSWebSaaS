<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A website's own value for a feature (`site_features`) keeps why it was given and who gave it, shown
 * beside it on the console's «Tính năng» tab («Lý do: … (người, lúc)»):
 *
 *   reason — varchar(500), the length staff may type (the dialog and OverrideSiteFeature both stop at 500
 *       characters; Postgres counts characters too). NULL on every row written before this change; from
 *       now on OverrideSiteFeature refuses a value written without one. It lives as long as the row: a
 *       value taken away takes its reason with it, while the customer's history (tenant_history.reason)
 *       and the audit entry keep theirs.
 *   set_by — the account that wrote the value, ON DELETE SET NULL (a soft reference to an account, D4).
 *       NULL: written by the platform itself (a release step, an operator command) or by an account
 *       that is gone. Accounts are never hard-deleted, so the key has no index of its own
 *       (ForeignKeyIndexCoverageTest lists it with the other account references).
 *   When — the row's existing updated_at.
 *
 * `site_features` is a tenant table: its RLS policy and FORCE stay as they are, and the new columns
 * carry the table's grants.
 *
 * Locks: Entitlement reads site_features on many requests. Both columns are nullable with no default
 * (metadata only on PG17, no rewrite) and every row's set_by is NULL, so validating the key reads the
 * small table once (one row per website per own value). Everything runs in the migration's one
 * transaction, which waits at most 5 s for each lock and rolls back whole if a wait runs out
 * (re-runnable). `users` is locked first, in the mode the key takes on it anyway, so a wait for an
 * account being written happens before site_features is held, never while its readers queue behind it.
 *
 * Expand only. down() drops the key and both columns: the reasons kept on the rows are lost (the
 * history and the audit keep theirs). Dropping the key takes ACCESS EXCLUSIVE on users as well, for the
 * same few milliseconds and the same 5 s wait.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
        }

        Schema::table('site_features', function (Blueprint $table): void {
            $table->string('reason', 500)->nullable();
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            // dropping the key drops its triggers on users too; users first, the order requests read them in
            DB::statement('LOCK TABLE users IN ACCESS EXCLUSIVE MODE');
        }

        Schema::table('site_features', function (Blueprint $table): void {
            $table->dropForeign(['set_by']);
            $table->dropColumn(['reason', 'set_by']);
        });
    }
};
