<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * public.sites_with_due_content(what, at): the ids of the websites that have something for one of the
 * three every-minute sweeps to do at the moment `at`, so a sweep opens a transaction only for those:
 *
 *   - 'entries_publish'     a scheduled post or page whose publish time has come (entries:publish-due)
 *   - 'entries_unpublish'   a live post or page whose end time has come (entries:unpublish-due)
 *   - 'products_unpublish'  a live product whose end time has come (products:unpublish-due)
 *
 * It reads across websites, which the application role cannot: it runs as its owner, returns website
 * ids and nothing else, takes no table or column name from its caller, and only app_user may call it.
 * The work inside each website stays under that website's own row policies, as before.
 *
 * `row_security = off` makes a run fail loudly if its owner were ever subject to the policies. Without
 * it such an owner would see no row, and scheduled posts would stop going live with no error at all.
 *
 * Measured on PostgreSQL 17 as app_user, 10,000 websites and 1.6 million posts, 5,000 of them
 * scheduled: one call takes 1 to 5 ms, against 0.34 ms of
 * database time for each website visited (3.4 s for all of them, for each sweep).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (DB::scalar('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user') !== true) {
            throw new RuntimeException('sites_with_due_content() reads every website: create it on the privileged migration connection (--database=pgsql_admin).');
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.sites_with_due_content(what text, at timestamptz) RETURNS SETOF bigint
                LANGUAGE plpgsql STABLE STRICT SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                SET row_security = off
            AS $fn$
            BEGIN
                CASE what
                    WHEN 'entries_publish' THEN
                        RETURN QUERY SELECT s.id FROM public.sites s
                            WHERE EXISTS (SELECT 1 FROM public.entries e
                                WHERE e.site_id = s.id AND e.status = 'scheduled' AND e.published_at <= at AND e.deleted_at IS NULL)
                            ORDER BY s.id;
                    WHEN 'entries_unpublish' THEN
                        RETURN QUERY SELECT s.id FROM public.sites s
                            WHERE EXISTS (SELECT 1 FROM public.entries e
                                WHERE e.site_id = s.id AND e.status = 'published' AND e.expires_at <= at AND e.deleted_at IS NULL)
                            ORDER BY s.id;
                    WHEN 'products_unpublish' THEN
                        RETURN QUERY SELECT s.id FROM public.sites s
                            WHERE EXISTS (SELECT 1 FROM public.products p
                                WHERE p.site_id = s.id AND p.status = 'published' AND p.expires_at <= at AND p.deleted_at IS NULL)
                            ORDER BY s.id;
                    ELSE
                        RAISE EXCEPTION 'unknown kind of due content: %', what USING ERRCODE = '22023';
                END CASE;
            END
            $fn$;

            REVOKE ALL ON FUNCTION public.sites_with_due_content(text, timestamptz) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.sites_with_due_content(text, timestamptz) TO app_user;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP FUNCTION IF EXISTS public.sites_with_due_content(text, timestamptz)');
    }
};
