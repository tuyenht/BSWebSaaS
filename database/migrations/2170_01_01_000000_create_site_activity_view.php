<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `site_activity`: the audit log as one website may read it, a read-only view over `audit_logs`.
 *
 * Why the table itself has no row-level security: `audit_logs` is a platform-wide table. The console
 * reads it across websites, rows with no website belong to the platform, and a row is written
 * before a website is known (a sign-in) or for another website than the request's. A policy on it
 * would break those reads and writes; a website's screens read this view instead.
 *
 * Why the view is safe although it reads with its owner's rights:
 *   - Its owner is `audit_owner`, the NOLOGIN role that owns the log: no superuser, no BYPASSRLS, and
 *     nothing more than the log itself is reachable through it.
 *   - Its one condition is the website of the transaction (`app.current_site_id`), the setting every
 *     row-level policy reads. Unset or empty gives NULL, and so no row at all.
 *   - Every query of the app names the website a second time (BelongsToSite on SiteActivity, and the
 *     query AuditLogFilter::rows() builds), so neither the setting nor the code decides alone.
 *   - `app_user` may only SELECT from it: the default privileges give it every right on a new relation,
 *     and a plain view can be written through, so all of them are taken back first.
 *
 * Why it is not a `security_barrier` view: a barrier keeps a function in the caller's own WHERE from
 * seeing a row the view leaves out. The only caller is `app_user`, which may read `audit_logs` itself (the
 * console's log does), so the barrier would hold back nothing that role cannot already read. Its price
 * is the order: PostgreSQL then plans the view apart from the ORDER BY … LIMIT around it, so each page, each
 * chunk of the file and the list of people read and sorted every row of the website (about a second
 * for a million rows, against about a millisecond from the index on site_id, created_at).
 *
 * The columns are listed one by one: request_id and the audited record's class and database id stay
 * out, and a column added to the log later is not shown until it is added here. The view reads the
 * partitioned parent, so the months created later are in it without a change.
 *
 * Re-runnable. down() drops the view; it must go before the log is rebuilt by an older migration's
 * down(), as the migrator's own order (newest first) does.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP VIEW IF EXISTS public.site_activity;
            CREATE VIEW public.site_activity AS
                SELECT id, ulid, created_at, action, site_id, actor_id, actor_label, impersonator_id, impersonator_label,
                       support_session_ulid, ip_address, user_agent, meta
                FROM public.audit_logs
                WHERE site_id = NULLIF(current_setting('app.current_site_id', true), '')::bigint;
            ALTER VIEW public.site_activity OWNER TO audit_owner;
            REVOKE ALL ON TABLE public.site_activity FROM PUBLIC, app_user;
            GRANT SELECT ON TABLE public.site_activity TO app_user;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP VIEW IF EXISTS public.site_activity');
        }
    }
};
