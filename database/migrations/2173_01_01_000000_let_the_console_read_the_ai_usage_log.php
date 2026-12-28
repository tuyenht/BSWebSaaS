<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The platform's reading of the AI usage log: every website's calls in one list, which the row-level
 * policy of `ai_usage_events` (one website at a time) rightly refuses to app_user. Four read-only
 * functions, SECURITY DEFINER, owned by `ai_owner` (NOLOGIN, no superuser, no BYPASSRLS), are the one way:
 *
 *  - ai_usage_log_page: one page, newest first, by keyset on (created_at, id). The page starts from the
 *    ulid of a row the caller has already read; the database id never leaves the function. An anchor
 *    that is not in the range gives no row. At most 1000 rows. No money.
 *  - ai_usage_log_costs: what the calls of one page cost (micro-USD), at most 1000. Apart, so that a reader
 *    who may not see costs is never sent one.
 *  - ai_usage_log_counts: how many calls ended in each way.
 *  - ai_usage_log_waits: the calls of a day, how they ended, and the time half and 95% of them waited.
 *
 * Every one requires a range of time, 31 days at most (22023 otherwise), so a read touches two months'
 * tables, three at most. They return no token count, key, error code, customer or member id: only what the
 * console's list shows. Whether the reader may see it is asked by the application before each call
 * (Admin\Support\Ai\Console\AiCallLog): the database knows one application role, not the platform's staff.
 *
 * p_site_ids: NULL for every website, an empty array for none. The website of the transaction, if one is
 * set, changes nothing: the policy below is for ai_owner alone and is added (OR) to the website one. Only a
 * read is opened: what ai_owner writes (ai_usage_settle) still has to be of the current website.
 *
 * plan_cache_mode: the best index depends on how many websites are asked for, so each call is planned with
 * its own values instead of the generic plan a session would settle on.
 */
return new class extends Migration
{
    private const string FUNCTIONS = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.ai_usage_log_range(p_from timestamptz, p_until timestamptz) RETURNS void
            LANGUAGE plpgsql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
        AS $fn$
        BEGIN
            IF p_from IS NULL OR p_until IS NULL OR NOT isfinite(p_from) OR NOT isfinite(p_until)
                OR p_until < p_from OR extract(epoch FROM p_until) - extract(epoch FROM p_from) > 31 * 86400 THEN
                RAISE EXCEPTION 'the AI usage log is read over a range of 31 days at most' USING ERRCODE = '22023';
            END IF;
        END
        $fn$;

        CREATE OR REPLACE FUNCTION public.ai_usage_log_page(
            p_from timestamptz, p_until timestamptz, p_site_ids bigint[], p_statuses text[], p_anchor text, p_newer boolean, p_limit integer
        ) RETURNS TABLE (ulid text, created_at timestamptz, site_id bigint, task text, channel_id bigint, status text, book text, units_charged integer)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
            SET plan_cache_mode = 'force_custom_plan'
        AS $fn$
        #variable_conflict use_column
        DECLARE
            v_from timestamptz := p_from;
            v_until timestamptz := p_until;
            v_at timestamptz;
            v_id bigint;
        BEGIN
            PERFORM public.ai_usage_log_range(p_from, p_until);
            IF p_limit IS NULL OR p_limit < 1 OR p_limit > 1000 THEN
                RAISE EXCEPTION 'a page of the AI usage log holds 1 to 1000 calls' USING ERRCODE = '22023';
            END IF;

            IF p_anchor IS NOT NULL THEN
                SELECT a.created_at, a.id INTO v_at, v_id FROM public.ai_usage_events a
                WHERE a.ulid = p_anchor::bpchar AND a.created_at >= p_from AND a.created_at <= p_until;
                IF NOT FOUND THEN
                    RETURN;
                END IF;
                IF p_newer THEN
                    v_from := v_at;
                ELSE
                    v_until := v_at;
                END IF;
            END IF;

            IF p_anchor IS NOT NULL AND p_newer THEN
                RETURN QUERY
                    SELECT n.ulid::text, n.created_at, n.site_id, n.task::text, n.channel_id, n.status::text, n.book::text, n.units_charged
                    FROM (
                        SELECT e.* FROM public.ai_usage_events e
                        WHERE e.created_at >= v_from AND e.created_at <= v_until AND (e.created_at, e.id) > (v_at, v_id)
                          AND (p_site_ids IS NULL OR e.site_id = ANY (p_site_ids))
                          AND (p_statuses IS NULL OR e.status = ANY (p_statuses))
                        ORDER BY e.created_at, e.id LIMIT p_limit
                    ) n
                    ORDER BY n.created_at DESC, n.id DESC;
            ELSE
                RETURN QUERY
                    SELECT e.ulid::text, e.created_at, e.site_id, e.task::text, e.channel_id, e.status::text, e.book::text, e.units_charged
                    FROM public.ai_usage_events e
                    WHERE e.created_at >= v_from AND e.created_at <= v_until AND (v_id IS NULL OR (e.created_at, e.id) < (v_at, v_id))
                      AND (p_site_ids IS NULL OR e.site_id = ANY (p_site_ids))
                      AND (p_statuses IS NULL OR e.status = ANY (p_statuses))
                    ORDER BY e.created_at DESC, e.id DESC LIMIT p_limit;
            END IF;
        END
        $fn$;

        CREATE OR REPLACE FUNCTION public.ai_usage_log_costs(p_from timestamptz, p_until timestamptz, p_ulids text[])
            RETURNS TABLE (ulid text, cost_micro_usd bigint)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
            SET plan_cache_mode = 'force_custom_plan'
        AS $fn$
        #variable_conflict use_column
        BEGIN
            PERFORM public.ai_usage_log_range(p_from, p_until);
            IF p_ulids IS NULL OR cardinality(p_ulids) > 1000 THEN
                RAISE EXCEPTION 'the costs of the AI usage log are read for 1000 calls at most' USING ERRCODE = '22023';
            END IF;

            RETURN QUERY
                SELECT e.ulid::text, e.cost_micro_usd FROM public.ai_usage_events e
                WHERE e.ulid = ANY (p_ulids::bpchar[]) AND e.created_at >= p_from AND e.created_at <= p_until;
        END
        $fn$;

        CREATE OR REPLACE FUNCTION public.ai_usage_log_counts(p_from timestamptz, p_until timestamptz, p_site_ids bigint[])
            RETURNS TABLE (status text, calls bigint)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
            SET plan_cache_mode = 'force_custom_plan'
        AS $fn$
        #variable_conflict use_column
        BEGIN
            PERFORM public.ai_usage_log_range(p_from, p_until);

            RETURN QUERY
                SELECT e.status::text, count(*) FROM public.ai_usage_events e
                WHERE e.created_at >= p_from AND e.created_at <= p_until AND (p_site_ids IS NULL OR e.site_id = ANY (p_site_ids))
                GROUP BY e.status;
        END
        $fn$;

        CREATE OR REPLACE FUNCTION public.ai_usage_log_waits(p_from timestamptz, p_until timestamptz)
            RETURNS TABLE (calls bigint, ok bigint, fallback bigint, refused bigint, half_ms integer, most_ms integer)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
            SET plan_cache_mode = 'force_custom_plan'
        AS $fn$
        #variable_conflict use_column
        BEGIN
            PERFORM public.ai_usage_log_range(p_from, p_until);

            RETURN QUERY
                SELECT count(*), count(*) FILTER (WHERE e.status = 'ok'), count(*) FILTER (WHERE e.status = 'fallback'),
                       count(*) FILTER (WHERE e.status = 'refused'),
                       percentile_disc(0.5) WITHIN GROUP (ORDER BY e.latency_ms), percentile_disc(0.95) WITHIN GROUP (ORDER BY e.latency_ms)
                FROM public.ai_usage_events e
                WHERE e.created_at >= p_from AND e.created_at <= p_until;
        END
        $fn$;
        SQL;

    /** @var list<string> the functions the application calls */
    private const array READERS = [
        'ai_usage_log_page(timestamptz, timestamptz, bigint[], text[], text, boolean, integer)',
        'ai_usage_log_costs(timestamptz, timestamptz, text[])',
        'ai_usage_log_counts(timestamptz, timestamptz, bigint[])',
        'ai_usage_log_waits(timestamptz, timestamptz)',
    ];

    private const string RANGE_CHECK = 'ai_usage_log_range(timestamptz, timestamptz)';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(self::FUNCTIONS);
        foreach ([self::RANGE_CHECK, ...self::READERS] as $function) {
            DB::statement("ALTER FUNCTION public.{$function} OWNER TO ai_owner");
            DB::statement("REVOKE ALL ON FUNCTION public.{$function} FROM PUBLIC");
        }
        if (DB::scalar("SELECT 1 FROM pg_roles WHERE rolname = 'app_user'") !== null) {
            DB::statement('REVOKE ALL ON FUNCTION public.'.self::RANGE_CHECK.' FROM app_user');
            foreach (self::READERS as $function) {
                DB::statement("GRANT EXECUTE ON FUNCTION public.{$function} TO app_user");
            }
        }
        DB::statement('DROP POLICY IF EXISTS ai_usage_events_log_read ON public.ai_usage_events');
        DB::statement('CREATE POLICY ai_usage_events_log_read ON public.ai_usage_events FOR SELECT TO ai_owner USING (true)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('DROP POLICY IF EXISTS ai_usage_events_log_read ON public.ai_usage_events');
        foreach ([...self::READERS, self::RANGE_CHECK] as $function) {
            DB::statement("DROP FUNCTION IF EXISTS public.{$function}");
        }
    }
};
