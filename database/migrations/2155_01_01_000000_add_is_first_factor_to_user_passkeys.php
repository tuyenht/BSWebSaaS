<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Whether a passkey may replace the password at sign-in.
 *
 *   is_first_factor — true once the passkey passed step two under the account's current password, or was
 *       made by a member who had just proved who they are; false again for every passkey of an account
 *       that gets a new password. A passkey works at step two either way.
 *
 * Expand-only: a constant default, so Postgres changes the catalog and rewrites no row, and the code
 * running before this deploy keeps working (it never names the column). Passkeys made before it start at
 * false: each passes step two once first. No index: the column is read on a passkey already found by its
 * id, and written on one member's passkeys. app_user's rights are on the whole table, so nothing is
 * granted here.
 *
 * The ALTER takes the table lock for an instant and gives up after 5s rather than queue sign-ins behind
 * it. A new column leaves PgBouncer holding plans of `select *`: restart it after this runs
 * (docs/runbooks/prod-deploy.md).
 *
 * down() drops the column: no passkey is lost, and after another up() each passes step two once again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE user_passkeys ADD COLUMN IF NOT EXISTS is_first_factor boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE user_passkeys DROP COLUMN IF EXISTS is_first_factor');
    }
};
