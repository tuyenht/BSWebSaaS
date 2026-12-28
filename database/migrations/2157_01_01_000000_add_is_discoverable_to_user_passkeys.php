<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Whether a passkey keeps the account's name itself, so the sign-in page can offer it with no email typed.
 *
 *   is_discoverable — what the browser said when the passkey was made (WebAuthn credProps.rk): true, false,
 *       or null when the browser did not say; true from then on once the passkey answered a sign-in prompt
 *       that listed no passkeys, which only a discoverable one can. It only chooses words on the account
 *       page; no sign-in is allowed or refused by it.
 *
 * Expand-only: nullable with no default, so Postgres changes the catalog and rewrites no row, and the code
 * running before this deploy keeps working (it never names the column). Passkeys made before it start at null.
 * No index: the column is read on passkeys already found by their member. app_user's rights are on the
 * whole table, so nothing is granted here.
 *
 * The ALTER takes the table lock for an instant and gives up after 5s rather than queue sign-ins behind
 * it. A new column leaves PgBouncer holding plans of `select *`: restart it after this runs
 * (docs/runbooks/prod-deploy.md).
 *
 * down() drops the column. Put the code of the release before back first: this one names the column when a
 * passkey is added, when one signs in and on the account page's security tab, and each would fail without
 * it. No passkey is lost, and after another up() every passkey reads null.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE user_passkeys ADD COLUMN IF NOT EXISTS is_discoverable boolean');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE user_passkeys DROP COLUMN IF EXISTS is_discoverable');
    }
};
