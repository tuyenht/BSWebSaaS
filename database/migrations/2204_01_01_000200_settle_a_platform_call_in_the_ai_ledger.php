<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ai_usage_settle_platform(…): records one AI attempt of the platform itself, the only writer of rows with no
 * website. SECURITY DEFINER, owned by ai_owner like ai_usage_settle(), which is not changed.
 *
 *  - It takes no website, customer, plan, book, units, hold or limit: the call is on the platform, and counts
 *    against nobody's allowance or bought credit.
 *  - It refuses (AIPLT) while a website's context is set, so nothing done for a website can be recorded as
 *    the platform's (which would hide its cost from the customer's month and its words from the allowance).
 *  - All or nothing: the event (created_at = the attempt ULID's time, within the last 2 days), the platform's
 *    month (cost and calls) and the day's rollup (plan NULL, stripe 0). The same attempt again changes
 *    nothing and answers 'duplicate'.
 *
 * Who may make such a call is asked by the application before it (platform.billing.manage): the database
 * knows one application role, not the platform's staff.
 */
return new class extends Migration
{
    private const string ARGS = 'text, text, smallint, text, bigint, bigint, text, text, integer, integer, integer, integer, bigint, date, integer, bigint';

    private const string SETTLE = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.ai_usage_settle_platform(
            p_ulid text,
            p_request_ulid text,
            p_attempt smallint,
            p_task text,
            p_channel_id bigint,
            p_key_id bigint,
            p_status text,
            p_error_code text,
            p_input_tokens integer,
            p_output_tokens integer,
            p_cache_read_tokens integer,
            p_cache_write_tokens integer,
            p_cost_micro_usd bigint,
            p_period date,
            p_latency_ms integer,
            p_user_id bigint
        ) RETURNS text
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
        AS $fn$
        DECLARE
            v_created timestamptz;
            v_event bigint;
        BEGIN
            IF NULLIF(current_setting('app.current_site_id', true), '') IS NOT NULL THEN
                RAISE EXCEPTION 'AI usage of the platform is never written inside a website context' USING ERRCODE = 'AIPLT';
            END IF;
            PERFORM public.ai_usage_check_period(p_period);
            IF p_ulid IS NULL OR p_cost_micro_usd IS NULL THEN
                RAISE EXCEPTION 'AI usage settle: bad attempt or cost' USING ERRCODE = '22023';
            END IF;
            v_created := public.ai_ulid_time(p_ulid);
            IF v_created < now() - interval '2 days' OR v_created > now() + interval '5 minutes' THEN
                RAISE EXCEPTION 'AI usage: attempt % is not from the last 2 days', p_ulid USING ERRCODE = '22023';
            END IF;

            INSERT INTO public.ai_usage_events (
                ulid, site_id, tenant_id, plan_id, request_ulid, attempt, task, channel_id, key_id, status, error_code,
                input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, cost_micro_usd, book, units_charged,
                latency_ms, user_id, created_at)
            VALUES (
                p_ulid, NULL, NULL, NULL, p_request_ulid, p_attempt, p_task, p_channel_id, p_key_id, p_status, p_error_code,
                COALESCE(p_input_tokens, 0), COALESCE(p_output_tokens, 0), COALESCE(p_cache_read_tokens, 0),
                COALESCE(p_cache_write_tokens, 0), p_cost_micro_usd, NULL, 0, p_latency_ms, p_user_id, v_created)
            ON CONFLICT (ulid, created_at) DO NOTHING
            RETURNING id INTO v_event;
            IF v_event IS NULL THEN
                RETURN 'duplicate';
            END IF;

            INSERT INTO public.ai_usage_monthly AS m (tenant_id, period, cost_micro_usd, calls)
            VALUES (NULL, p_period, p_cost_micro_usd, 1)
            ON CONFLICT (period) WHERE tenant_id IS NULL DO UPDATE SET
                cost_micro_usd = m.cost_micro_usd + EXCLUDED.cost_micro_usd,
                calls = m.calls + 1,
                updated_at = now();

            INSERT INTO public.ai_usage_daily AS d (
                day, channel_id, key_id, task, plan_id, stripe, calls, failed, input_tokens, output_tokens, cost_micro_usd)
            VALUES (
                (v_created AT TIME ZONE 'UTC')::date, p_channel_id, p_key_id, p_task, NULL, 0, 1,
                CASE WHEN p_status = 'ok' THEN 0 ELSE 1 END, COALESCE(p_input_tokens, 0), COALESCE(p_output_tokens, 0), p_cost_micro_usd)
            ON CONFLICT ON CONSTRAINT ai_usage_daily_key DO UPDATE SET
                calls = d.calls + 1,
                failed = d.failed + EXCLUDED.failed,
                input_tokens = d.input_tokens + EXCLUDED.input_tokens,
                output_tokens = d.output_tokens + EXCLUDED.output_tokens,
                cost_micro_usd = d.cost_micro_usd + EXCLUDED.cost_micro_usd;

            RETURN 'settled';
        END
        $fn$;
        SQL;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(self::SETTLE);
        DB::statement('ALTER FUNCTION public.ai_usage_settle_platform('.self::ARGS.') OWNER TO ai_owner');
        DB::statement('REVOKE ALL ON FUNCTION public.ai_usage_settle_platform('.self::ARGS.') FROM PUBLIC');
        if (DB::scalar("SELECT 1 FROM pg_roles WHERE rolname = 'app_user'") !== null) {
            DB::statement('GRANT EXECUTE ON FUNCTION public.ai_usage_settle_platform('.self::ARGS.') TO app_user');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('DROP FUNCTION IF EXISTS public.ai_usage_settle_platform('.self::ARGS.')');
        }
    }
};
