<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * mcp_grants.code_traded_at — when the last one-time code of this connection was traded for tokens. Each
 * consent gives one code, and trading it ends every token the application held before, so this is where the
 * tokens in use now begin. A refresh token given out earlier belongs to an earlier consent: shown again, it is
 * refused and nothing else ends (Mcp\Actions\ExchangeToken).
 *
 * Kept here because nothing else lasts as long as such a token can be shown, 365 days: the daily clean-up
 * removes one-time codes a week after they end, and an access token, with the refresh token that names it, a
 * week after its hour once it was renewed. created_at is the first consent only, and oauth_clients.updated_at
 * moves with any change of the application. The connection's row is never deleted while its application exists.
 *
 * NULL: no code was traded since the column exists. Every refresh token then counts as one of the tokens in
 * use, as before this column. No index: it is read on the one row the application already names.
 *
 * Expand-only: a nullable column with no default, so Postgres changes the catalog and rewrites no row. The
 * ALTER takes an ACCESS EXCLUSIVE lock on this small table for a moment and gives up after 5 s rather than
 * queue others behind it (run it again then). app_user may UPDATE named columns of this table only, so this one is
 * granted here. A new column leaves PgBouncer holding plans of `select *`: restart it after this runs
 * (docs/runbooks/prod-deploy.md).
 *
 * down() drops the column and with it the grant. The code that writes it goes back first or with it: without
 * the column no code can be traded.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.mcp_grants ADD COLUMN IF NOT EXISTS code_traded_at timestamptz NULL;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    GRANT UPDATE (code_traded_at) ON public.mcp_grants TO app_user;
                END IF;
            END
            $do$;
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE IF EXISTS public.mcp_grants DROP COLUMN IF EXISTS code_traded_at');
    }
};
