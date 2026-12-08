<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AI holds become one row each, with an expiry (owner decision on PR #1263, coordinator comment
 * 7460623777: «a dead worker must never leave words held until month end»), and the translate
 * gateway (PR #1261) moves from the cache and `ai_word_usage` to the pooled ledger of
 * 2108_01_01_000100. Expand only: no merged migration is edited, no column is dropped.
 *
 *  - ai_usage_holds — a website table (RLS FORCE, fail-closed on `app.current_site_id`): one row per
 *    running part, `units` of a `book` held against the subscription's month `period` until
 *    `expires_at`. A hold counts only while `expires_at > clock_timestamp()`: a worker that dies
 *    mid-call leaves a row that stops counting by itself, with no sweep needed for correctness (the
 *    next hold of the same subscription deletes its rows dead for an hour, SKIP LOCKED). No foreign
 *    key (as ai_usage_events / ai_usage_monthly): the hold is written on its own connection while the
 *    request's transaction may hold its `sites` row, and a key check would make one wait on the
 *    other. UNIQUE (site_id, ulid) leads with site_id and serves every lookup; the pool sums the
 *    rows of the subscription's websites through it (a handful of live rows at any time).
 *    app_user may only SELECT its own website's rows; ai_owner (the functions) sees every row of the
 *    subscription through a policy of its own.
 *  - ai_usage_pool(period, book) → (used, held): the current website's subscription — what it used
 *    and what its live holds (plus the legacy `*_held` counter, 0 since nothing writes it) hold.
 *  - ai_usage_hold(hold_ulid, period, book, units, limit, seconds) → units left, or NULL when
 *    used + held + units would pass the limit (nothing held). Serialized per subscription, month
 *    and book on a transaction advisory lock, never on the month's row: the caller commits the hold
 *    on its own connection before the AI call, so the month's row stays free while the AI works
 *    (a part's settle locks it only between the settle and its request's commit). Asking again with
 *    the same ulid renews that hold.
 *  - ai_usage_release(hold_ulid) → units let go (0 when there was none).
 *  - ai_usage_settle(…) is replaced: `p_release_held` (a number taken off the aggregate counter)
 *    becomes `p_hold_ulid` (the part's hold row, deleted in the same statement). It is still the
 *    only write of the money (used units, cost, calls, the day's rollup) and still idempotent per
 *    attempt ulid. A settle that charges units through a hold needs the hold alive with at least
 *    60 s to run (clock time, not the request's start), so its request commits before the hold
 *    could stop counting; otherwise it raises AIEXP and writes nothing. Charging through a live hold
 *    turns held units into used ones and never raises used + held, so it needs no limit check and
 *    no lock beyond the month's row. A settle that charges with no hold (not the gateway's path)
 *    checks the limit against used + every live hold under the same advisory lock as a hold; past it,
 *    it is charged only what is left (never below 0), flagged `over_limit` and answered `clamped`,
 *    so the call's tokens and cost are always recorded (the provider billed it) and the customer
 *    never passes the limit. Nothing raises AIQTA any more.
 *  - The aggregate ai_usage_hold(date, text, bigint, bigint) / ai_usage_release(date, text, bigint)
 *    stay, but app_user may no longer run them: their holds never expire.
 *  - The current month of ai_word_usage (per website, P0) is copied into the pool once, so a
 *    customer does not start the month again when the gateway switches books (GREATEST: re-runnable).
 *    The quota month is the calendar month in Asia/Ho_Chi_Minh (owner decision 9), stored as a date.
 *
 * New, empty table and functions in one transaction; superuser migration role needed (function
 * ownership). down() puts the 2108_01_01_000100 functions and grants back and drops the table.
 */
return new class extends Migration
{
    private const string SITE_POLICY = "site_id = NULLIF(current_setting('app.current_site_id', true), '')::bigint";

    private const string SETTLE_ARGS = 'text, text, smallint, smallint, text, bigint, bigint, text, text, integer, integer, '
        .'integer, integer, smallint, smallint, bigint, text, integer, text, bigint, date, integer, bigint';

    private const string OLD_SETTLE_ARGS = 'text, text, smallint, smallint, text, bigint, bigint, text, text, integer, integer, '
        .'integer, integer, smallint, smallint, bigint, text, integer, integer, bigint, date, integer, bigint';

    /** ai_usage_settle with the part's hold row (p_hold_ulid) in place of the aggregate p_release_held. */
    private const string SETTLE = <<<'SQL'
        CREATE FUNCTION public.ai_usage_settle(
            p_ulid text,
            p_request_ulid text,
            p_attempt smallint,
            p_part smallint,
            p_task text,
            p_channel_id bigint,
            p_key_id bigint,
            p_status text,
            p_error_code text,
            p_input_tokens integer,
            p_output_tokens integer,
            p_cache_read_tokens integer,
            p_cache_write_tokens integer,
            p_images smallint,
            p_search_calls smallint,
            p_cost_micro_usd bigint,
            p_book text,
            p_units integer,
            p_hold_ulid text,
            p_limit bigint,
            p_period date,
            p_latency_ms integer,
            p_user_id bigint
        ) RETURNS TABLE (outcome text, used bigint, held bigint)
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
        AS $fn$
        DECLARE
            ctx record;
            v_created timestamptz;
            v_event bigint;
            v_used bigint;
            v_held bigint;
            v_hold record;
            v_found boolean := false;
            v_units integer := p_units;
            v_room bigint;
            v_live bigint;
            v_clamped boolean := false;
        BEGIN
            ctx := public.ai_usage_context();
            PERFORM public.ai_usage_check_period(p_period);
            v_created := public.ai_ulid_time(p_ulid);
            IF v_created < now() - interval '2 days' OR v_created > now() + interval '5 minutes' THEN
                RAISE EXCEPTION 'AI usage: attempt % is not from the last 2 days', p_ulid USING ERRCODE = '22023';
            END IF;
            IF p_units IS NULL OR p_units < 0 OR p_cost_micro_usd IS NULL
               OR (p_book IS NULL AND (p_units > 0 OR p_hold_ulid IS NOT NULL))
               OR (p_book IS NOT NULL AND p_book NOT IN ('words', 'images'))
               OR (p_units > 0 AND (p_limit IS NULL OR p_limit < 0)) THEN
                RAISE EXCEPTION 'AI usage settle: bad book, units, hold, limit or cost' USING ERRCODE = '22023';
            END IF;

            -- A charge without a hold queues with the holds of the subscription. The provider billed the
            -- call already: past the limit it is charged only what is left (never below 0) and flagged
            -- over_limit, so its cost and tokens are always recorded and the customer never passes the limit.
            IF p_hold_ulid IS NULL AND p_units > 0 THEN
                PERFORM public.ai_usage_pool_lock(ctx.tenant_id, p_period, p_book);
                -- live holds first, the used count second: a settle of another part (it does not take
                -- this lock) committing between the two reads is then counted twice, never nowhere
                v_live := public.ai_usage_live_held(ctx.tenant_id, p_period, p_book, NULL);
                SELECT CASE WHEN p_book = 'words' THEN m.words_used + m.words_held ELSE m.images_used + m.images_held END
                INTO v_room
                FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
                v_room := p_limit - COALESCE(v_room, 0) - v_live;
                IF v_room < p_units THEN
                    v_units := GREATEST(v_room, 0)::integer;
                    v_clamped := true;
                END IF;
            END IF;

            INSERT INTO public.ai_usage_events (
                ulid, site_id, tenant_id, plan_id, request_ulid, attempt, part, task, channel_id, key_id, status,
                error_code, input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, images, search_calls,
                cost_micro_usd, book, units_charged, latency_ms, user_id, created_at)
            VALUES (
                p_ulid, ctx.site_id, ctx.tenant_id, ctx.plan_id, p_request_ulid, p_attempt, p_part, p_task, p_channel_id,
                p_key_id, p_status, CASE WHEN v_clamped THEN 'over_limit' ELSE p_error_code END,
                COALESCE(p_input_tokens, 0), COALESCE(p_output_tokens, 0),
                COALESCE(p_cache_read_tokens, 0), COALESCE(p_cache_write_tokens, 0), COALESCE(p_images, 0),
                COALESCE(p_search_calls, 0), p_cost_micro_usd, p_book, v_units, p_latency_ms, p_user_id, v_created)
            ON CONFLICT (ulid, created_at) DO NOTHING
            RETURNING id INTO v_event;

            IF v_event IS NULL THEN
                SELECT CASE WHEN p_book = 'images' THEN m.images_used ELSE m.words_used END,
                       CASE WHEN p_book = 'images' THEN m.images_held ELSE m.words_held END
                INTO v_used, v_held
                FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
                RETURN QUERY SELECT 'duplicate'::text, COALESCE(v_used, 0),
                    COALESCE(v_held, 0) + public.ai_usage_live_held(ctx.tenant_id, p_period, COALESCE(p_book, 'words'), NULL);
                RETURN;
            END IF;

            IF p_hold_ulid IS NOT NULL THEN
                DELETE FROM public.ai_usage_holds h WHERE h.site_id = ctx.site_id AND h.ulid = p_hold_ulid
                RETURNING h.period, h.book, h.units, h.expires_at INTO v_hold;
                v_found := FOUND;
                IF p_units > 0 THEN
                    IF NOT v_found THEN
                        RAISE EXCEPTION 'AI usage settle: the hold is gone' USING ERRCODE = 'AIEXP';
                    END IF;
                    -- clock time: the request's own start can be long before its hold was taken
                    IF v_hold.expires_at <= clock_timestamp() + interval '60 seconds' THEN
                        RAISE EXCEPTION 'AI usage settle: the hold ran out' USING ERRCODE = 'AIEXP';
                    END IF;
                    IF v_hold.period <> p_period OR v_hold.book <> p_book OR p_units > v_hold.units THEN
                        RAISE EXCEPTION 'AI usage settle: units do not match the hold' USING ERRCODE = '22023';
                    END IF;
                END IF;
            END IF;

            INSERT INTO public.ai_usage_monthly (tenant_id, period) VALUES (ctx.tenant_id, p_period)
            ON CONFLICT (tenant_id, period) DO NOTHING;

            UPDATE public.ai_usage_monthly m SET
                cost_micro_usd = m.cost_micro_usd + p_cost_micro_usd,
                calls = m.calls + 1,
                words_used  = m.words_used  + CASE WHEN p_book = 'words'  THEN v_units ELSE 0 END,
                images_used = m.images_used + CASE WHEN p_book = 'images' THEN v_units ELSE 0 END,
                updated_at = now()
            WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period
              AND (v_units = 0 OR v_found
                   OR CASE WHEN p_book = 'words' THEN m.words_used + m.words_held ELSE m.images_used + m.images_held END
                      + public.ai_usage_live_held(ctx.tenant_id, p_period, p_book, NULL) + v_units <= p_limit)
            RETURNING CASE WHEN p_book = 'images' THEN m.images_used ELSE m.words_used END,
                      CASE WHEN p_book = 'images' THEN m.images_held ELSE m.words_held END
            INTO v_used, v_held;

            IF NOT FOUND THEN
                RAISE EXCEPTION 'AI usage settle would pass the limit' USING ERRCODE = 'AIQTA';
            END IF;

            INSERT INTO public.ai_usage_daily AS d (
                day, channel_id, key_id, task, plan_id, stripe, calls, failed, input_tokens, output_tokens, images,
                search_calls, cost_micro_usd, words_charged, images_charged)
            VALUES (
                (v_created AT TIME ZONE 'UTC')::date, p_channel_id, p_key_id, p_task, ctx.plan_id, (ctx.site_id % 16)::smallint,
                1, CASE WHEN p_status = 'ok' THEN 0 ELSE 1 END, COALESCE(p_input_tokens, 0), COALESCE(p_output_tokens, 0),
                COALESCE(p_images, 0), COALESCE(p_search_calls, 0), p_cost_micro_usd,
                CASE WHEN p_book = 'words' THEN v_units ELSE 0 END, CASE WHEN p_book = 'images' THEN v_units ELSE 0 END)
            ON CONFLICT ON CONSTRAINT ai_usage_daily_key DO UPDATE SET
                calls = d.calls + 1,
                failed = d.failed + EXCLUDED.failed,
                input_tokens = d.input_tokens + EXCLUDED.input_tokens,
                output_tokens = d.output_tokens + EXCLUDED.output_tokens,
                images = d.images + EXCLUDED.images,
                search_calls = d.search_calls + EXCLUDED.search_calls,
                cost_micro_usd = d.cost_micro_usd + EXCLUDED.cost_micro_usd,
                words_charged = d.words_charged + EXCLUDED.words_charged,
                images_charged = d.images_charged + EXCLUDED.images_charged;

            RETURN QUERY SELECT (CASE WHEN v_clamped THEN 'clamped' ELSE 'settled' END)::text, v_used,
                v_held + public.ai_usage_live_held(ctx.tenant_id, p_period, COALESCE(p_book, 'words'), NULL);
        END
        $fn$;
        SQL;

    /** ai_usage_settle as 2108_01_01_000100 made it, for down(). */
    private const string OLD_SETTLE = <<<'SQL'
        CREATE FUNCTION public.ai_usage_settle(
            p_ulid text,
            p_request_ulid text,
            p_attempt smallint,
            p_part smallint,
            p_task text,
            p_channel_id bigint,
            p_key_id bigint,
            p_status text,
            p_error_code text,
            p_input_tokens integer,
            p_output_tokens integer,
            p_cache_read_tokens integer,
            p_cache_write_tokens integer,
            p_images smallint,
            p_search_calls smallint,
            p_cost_micro_usd bigint,
            p_book text,
            p_units integer,
            p_release_held integer,
            p_limit bigint,
            p_period date,
            p_latency_ms integer,
            p_user_id bigint
        ) RETURNS TABLE (outcome text, used bigint, held bigint)
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
        AS $fn$
        DECLARE
            ctx record;
            v_created timestamptz;
            v_event bigint;
            v_used bigint;
            v_held bigint;
        BEGIN
            ctx := public.ai_usage_context();
            PERFORM public.ai_usage_check_period(p_period);
            v_created := public.ai_ulid_time(p_ulid);
            IF v_created < now() - interval '2 days' OR v_created > now() + interval '5 minutes' THEN
                RAISE EXCEPTION 'AI usage: attempt % is not from the last 2 days', p_ulid USING ERRCODE = '22023';
            END IF;
            IF p_units IS NULL OR p_units < 0 OR p_release_held IS NULL OR p_release_held < 0 OR p_cost_micro_usd IS NULL
               OR (p_book IS NULL AND (p_units > 0 OR p_release_held > 0))
               OR (p_book IS NOT NULL AND p_book NOT IN ('words', 'images'))
               OR (p_units > 0 AND (p_limit IS NULL OR p_limit < 0)) THEN
                RAISE EXCEPTION 'AI usage settle: bad book, units, release, limit or cost' USING ERRCODE = '22023';
            END IF;

            INSERT INTO public.ai_usage_events (
                ulid, site_id, tenant_id, plan_id, request_ulid, attempt, part, task, channel_id, key_id, status,
                error_code, input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, images, search_calls,
                cost_micro_usd, book, units_charged, latency_ms, user_id, created_at)
            VALUES (
                p_ulid, ctx.site_id, ctx.tenant_id, ctx.plan_id, p_request_ulid, p_attempt, p_part, p_task, p_channel_id,
                p_key_id, p_status, p_error_code, COALESCE(p_input_tokens, 0), COALESCE(p_output_tokens, 0),
                COALESCE(p_cache_read_tokens, 0), COALESCE(p_cache_write_tokens, 0), COALESCE(p_images, 0),
                COALESCE(p_search_calls, 0), p_cost_micro_usd, p_book, p_units, p_latency_ms, p_user_id, v_created)
            ON CONFLICT (ulid, created_at) DO NOTHING
            RETURNING id INTO v_event;

            IF v_event IS NULL THEN
                SELECT CASE WHEN p_book = 'images' THEN m.images_used ELSE m.words_used END,
                       CASE WHEN p_book = 'images' THEN m.images_held ELSE m.words_held END
                INTO v_used, v_held
                FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
                RETURN QUERY SELECT 'duplicate'::text, COALESCE(v_used, 0), COALESCE(v_held, 0);
                RETURN;
            END IF;

            INSERT INTO public.ai_usage_monthly (tenant_id, period) VALUES (ctx.tenant_id, p_period)
            ON CONFLICT (tenant_id, period) DO NOTHING;

            UPDATE public.ai_usage_monthly m SET
                cost_micro_usd = m.cost_micro_usd + p_cost_micro_usd,
                calls = m.calls + 1,
                words_used  = m.words_used  + CASE WHEN p_book = 'words'  THEN p_units ELSE 0 END,
                words_held  = m.words_held  - CASE WHEN p_book = 'words'  THEN p_release_held ELSE 0 END,
                images_used = m.images_used + CASE WHEN p_book = 'images' THEN p_units ELSE 0 END,
                images_held = m.images_held - CASE WHEN p_book = 'images' THEN p_release_held ELSE 0 END,
                updated_at = now()
            WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period
              AND (p_book IS NULL OR CASE WHEN p_book = 'words' THEN m.words_held ELSE m.images_held END >= p_release_held)
              AND (p_units = 0
                   OR CASE WHEN p_book = 'words' THEN m.words_used + m.words_held ELSE m.images_used + m.images_held END
                      + p_units - p_release_held <= p_limit)
            RETURNING CASE WHEN p_book = 'images' THEN m.images_used ELSE m.words_used END,
                      CASE WHEN p_book = 'images' THEN m.images_held ELSE m.words_held END
            INTO v_used, v_held;

            IF NOT FOUND THEN
                IF EXISTS (SELECT 1 FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period
                           AND CASE WHEN p_book = 'words' THEN m.words_held ELSE m.images_held END < p_release_held) THEN
                    RAISE EXCEPTION 'AI usage settle releases more than is held' USING ERRCODE = 'AIHLD';
                END IF;
                RAISE EXCEPTION 'AI usage settle would pass the limit' USING ERRCODE = 'AIQTA';
            END IF;

            INSERT INTO public.ai_usage_daily AS d (
                day, channel_id, key_id, task, plan_id, stripe, calls, failed, input_tokens, output_tokens, images,
                search_calls, cost_micro_usd, words_charged, images_charged)
            VALUES (
                (v_created AT TIME ZONE 'UTC')::date, p_channel_id, p_key_id, p_task, ctx.plan_id, (ctx.site_id % 16)::smallint,
                1, CASE WHEN p_status = 'ok' THEN 0 ELSE 1 END, COALESCE(p_input_tokens, 0), COALESCE(p_output_tokens, 0),
                COALESCE(p_images, 0), COALESCE(p_search_calls, 0), p_cost_micro_usd,
                CASE WHEN p_book = 'words' THEN p_units ELSE 0 END, CASE WHEN p_book = 'images' THEN p_units ELSE 0 END)
            ON CONFLICT ON CONSTRAINT ai_usage_daily_key DO UPDATE SET
                calls = d.calls + 1,
                failed = d.failed + EXCLUDED.failed,
                input_tokens = d.input_tokens + EXCLUDED.input_tokens,
                output_tokens = d.output_tokens + EXCLUDED.output_tokens,
                images = d.images + EXCLUDED.images,
                search_calls = d.search_calls + EXCLUDED.search_calls,
                cost_micro_usd = d.cost_micro_usd + EXCLUDED.cost_micro_usd,
                words_charged = d.words_charged + EXCLUDED.words_charged,
                images_charged = d.images_charged + EXCLUDED.images_charged;

            RETURN QUERY SELECT 'settled'::text, v_used, v_held;
        END
        $fn$;
        SQL;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || DB::scalar("select to_regclass('public.ai_usage_holds')") !== null) {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            CREATE TABLE public.ai_usage_holds (
                id         bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                ulid       char(26) NOT NULL,
                site_id    bigint NOT NULL,
                period     date NOT NULL,
                book       varchar(6) NOT NULL,
                units      integer NOT NULL,
                expires_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ai_usage_holds_site_ulid_unique UNIQUE (site_id, ulid),
                CONSTRAINT ai_usage_holds_book_check CHECK (book IN ('words', 'images')),
                CONSTRAINT ai_usage_holds_units_check CHECK (units > 0),
                CONSTRAINT ai_usage_holds_period_check CHECK (period = date_trunc('month', period)::date)
            );
            ALTER TABLE public.ai_usage_holds ENABLE ROW LEVEL SECURITY;
            ALTER TABLE public.ai_usage_holds FORCE ROW LEVEL SECURITY;
            SQL);
        DB::statement('CREATE POLICY ai_usage_holds_site_isolation ON public.ai_usage_holds FOR ALL USING ('.self::SITE_POLICY.') WITH CHECK ('.self::SITE_POLICY.')');
        // The functions (owned by ai_owner) sum the holds of every website of the subscription.
        DB::statement('CREATE POLICY ai_usage_holds_ledger ON public.ai_usage_holds FOR ALL TO ai_owner USING (true) WITH CHECK (true)');

        DB::unprepared(<<<'SQL'
            -- The live holds of a subscription's month and book, but $except.
            CREATE FUNCTION public.ai_usage_live_held(p_tenant bigint, p_period date, p_book text, p_except text) RETURNS bigint
                LANGUAGE sql VOLATILE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
            AS $fn$
                SELECT COALESCE(SUM(h.units), 0)::bigint
                FROM public.ai_usage_holds h
                WHERE h.site_id IN (SELECT s.id FROM public.sites s WHERE s.tenant_id = p_tenant AND s.deleted_at IS NULL)
                  AND h.period = p_period AND h.book = p_book AND h.expires_at > clock_timestamp()
                  AND (p_except IS NULL OR h.ulid <> p_except)
            $fn$;

            -- The one key every hold and every charge without a hold of a subscription's month and book queue on.
            CREATE FUNCTION public.ai_usage_pool_lock(p_tenant bigint, p_period date, p_book text) RETURNS void
                LANGUAGE sql VOLATILE
                SET search_path = pg_catalog, pg_temp
            AS $fn$
                SELECT pg_advisory_xact_lock(hashtextextended('ai_usage_pool:' || p_tenant || ':' || to_char(p_period, 'YYYY-MM-DD') || ':' || p_book, 0))
            $fn$;

            CREATE FUNCTION public.ai_usage_pool(p_period date, p_book text, OUT used bigint, OUT held bigint)
                LANGUAGE plpgsql VOLATILE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                SET TimeZone = 'UTC'
            AS $fn$
            DECLARE
                ctx record;
            BEGIN
                ctx := public.ai_usage_context();
                IF p_period IS NULL OR p_book IS NULL OR p_book NOT IN ('words', 'images') THEN
                    RAISE EXCEPTION 'AI usage pool: bad period or book' USING ERRCODE = '22023';
                END IF;
                SELECT CASE WHEN p_book = 'words' THEN m.words_used ELSE m.images_used END,
                       CASE WHEN p_book = 'words' THEN m.words_held ELSE m.images_held END
                INTO used, held
                FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
                used := COALESCE(used, 0);
                held := COALESCE(held, 0) + public.ai_usage_live_held(ctx.tenant_id, p_period, p_book, NULL);
            END
            $fn$;

            CREATE FUNCTION public.ai_usage_hold(p_hold_ulid text, p_period date, p_book text, p_units bigint, p_limit bigint, p_seconds integer)
                RETURNS bigint
                LANGUAGE plpgsql VOLATILE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                SET TimeZone = 'UTC'
            AS $fn$
            DECLARE
                ctx record;
                v_used bigint;
                v_held bigint;
            BEGIN
                ctx := public.ai_usage_context();
                PERFORM public.ai_usage_check_period(p_period);
                IF p_hold_ulid IS NULL OR p_hold_ulid !~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'
                   OR p_book IS NULL OR p_book NOT IN ('words', 'images')
                   OR p_units IS NULL OR p_units <= 0 OR p_units > 2147483647 OR p_limit IS NULL OR p_limit < 0
                   OR p_seconds IS NULL OR p_seconds < 1 OR p_seconds > 3600 THEN
                    RAISE EXCEPTION 'AI usage hold: bad hold, book, units, limit or seconds' USING ERRCODE = '22023';
                END IF;

                PERFORM public.ai_usage_pool_lock(ctx.tenant_id, p_period, p_book);

                -- rows of this subscription dead for an hour go (they count for nothing already)
                DELETE FROM public.ai_usage_holds d WHERE d.id IN (
                    SELECT h.id FROM public.ai_usage_holds h
                    WHERE h.site_id IN (SELECT s.id FROM public.sites s WHERE s.tenant_id = ctx.tenant_id AND s.deleted_at IS NULL)
                      AND h.expires_at < clock_timestamp() - interval '1 hour'
                    FOR UPDATE SKIP LOCKED);

                -- live holds first, the used count second: a settle (it does not take this lock) that
                -- turns a hold into used words between the two reads is then counted twice, never nowhere
                v_held := public.ai_usage_live_held(ctx.tenant_id, p_period, p_book, p_hold_ulid);
                SELECT CASE WHEN p_book = 'words' THEN m.words_used + m.words_held ELSE m.images_used + m.images_held END
                INTO v_used
                FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
                v_used := COALESCE(v_used, 0);
                IF v_used + v_held + p_units > p_limit THEN
                    RETURN NULL;
                END IF;

                INSERT INTO public.ai_usage_holds AS h (ulid, site_id, period, book, units, expires_at)
                VALUES (p_hold_ulid, ctx.site_id, p_period, p_book, p_units, clock_timestamp() + make_interval(secs => p_seconds))
                ON CONFLICT (site_id, ulid) DO UPDATE SET
                    period = EXCLUDED.period, book = EXCLUDED.book, units = EXCLUDED.units, expires_at = EXCLUDED.expires_at;

                RETURN p_limit - v_used - v_held - p_units;
            END
            $fn$;

            CREATE FUNCTION public.ai_usage_release(p_hold_ulid text) RETURNS integer
                LANGUAGE plpgsql VOLATILE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                SET TimeZone = 'UTC'
            AS $fn$
            DECLARE
                ctx record;
                v_units integer;
            BEGIN
                ctx := public.ai_usage_context();
                IF p_hold_ulid IS NULL THEN
                    RAISE EXCEPTION 'AI usage release: no hold' USING ERRCODE = '22023';
                END IF;
                DELETE FROM public.ai_usage_holds h WHERE h.site_id = ctx.site_id AND h.ulid = p_hold_ulid RETURNING h.units INTO v_units;

                RETURN COALESCE(v_units, 0);
            END
            $fn$;
            SQL);

        DB::unprepared('DROP FUNCTION public.ai_usage_settle('.self::OLD_SETTLE_ARGS.')');
        DB::unprepared(self::SETTLE);

        DB::unprepared(<<<'SQL'
            GRANT SELECT, INSERT, UPDATE, DELETE ON public.ai_usage_holds TO ai_owner;
            -- the holds of a subscription count only its live websites (sites_tenant_id_live_index)
            GRANT SELECT (deleted_at) ON public.sites TO ai_owner;
            ALTER FUNCTION public.ai_usage_live_held(bigint, date, text, text) OWNER TO ai_owner;
            ALTER FUNCTION public.ai_usage_pool_lock(bigint, date, text) OWNER TO ai_owner;
            ALTER FUNCTION public.ai_usage_pool(date, text) OWNER TO ai_owner;
            ALTER FUNCTION public.ai_usage_hold(text, date, text, bigint, bigint, integer) OWNER TO ai_owner;
            ALTER FUNCTION public.ai_usage_release(text) OWNER TO ai_owner;
            REVOKE ALL ON FUNCTION public.ai_usage_live_held(bigint, date, text, text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ai_usage_pool_lock(bigint, date, text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ai_usage_pool(date, text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ai_usage_hold(text, date, text, bigint, bigint, integer) FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ai_usage_release(text) FROM PUBLIC;
            REVOKE ALL ON public.ai_usage_holds FROM PUBLIC;
            SQL);
        DB::unprepared('ALTER FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') OWNER TO ai_owner');
        DB::unprepared('REVOKE ALL ON FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') FROM PUBLIC');
        DB::unprepared('DO $do$ BEGIN IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = \'app_user\') THEN '
            .'GRANT EXECUTE ON FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') TO app_user; END IF; END $do$;');
        DB::unprepared(<<<'SQL'
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.ai_usage_holds FROM app_user;
                    GRANT SELECT ON public.ai_usage_holds TO app_user;
                    GRANT EXECUTE ON FUNCTION public.ai_usage_pool(date, text) TO app_user;
                    GRANT EXECUTE ON FUNCTION public.ai_usage_hold(text, date, text, bigint, bigint, integer) TO app_user;
                    GRANT EXECUTE ON FUNCTION public.ai_usage_release(text) TO app_user;
                    -- aggregate holds never expire: the app takes holds by row only
                    REVOKE EXECUTE ON FUNCTION public.ai_usage_hold(date, text, bigint, bigint) FROM app_user;
                    REVOKE EXECUTE ON FUNCTION public.ai_usage_release(date, text, bigint) FROM app_user;
                END IF;
            END
            $do$;
            SQL);

        // P0 charged the website's own month (ai_word_usage); the pool starts from what this month
        // already used, per subscription (re-runnable: never lowers a count).
        if (DB::scalar("select to_regclass('public.ai_word_usage')") !== null) {
            DB::statement(<<<'SQL'
                INSERT INTO public.ai_usage_monthly AS m (tenant_id, period, words_used)
                SELECT s.tenant_id, w.period, SUM(w.words_used)
                FROM public.ai_word_usage w JOIN public.sites s ON s.id = w.site_id
                WHERE w.period = date_trunc('month', now() AT TIME ZONE 'Asia/Ho_Chi_Minh')::date
                GROUP BY s.tenant_id, w.period
                ON CONFLICT (tenant_id, period) DO UPDATE SET words_used = GREATEST(m.words_used, EXCLUDED.words_used), updated_at = now()
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared('DROP FUNCTION IF EXISTS public.ai_usage_settle('.self::SETTLE_ARGS.')');
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS public.ai_usage_hold(text, date, text, bigint, bigint, integer);
            DROP FUNCTION IF EXISTS public.ai_usage_release(text);
            DROP FUNCTION IF EXISTS public.ai_usage_pool(date, text);
            DROP FUNCTION IF EXISTS public.ai_usage_pool_lock(bigint, date, text);
            DROP FUNCTION IF EXISTS public.ai_usage_live_held(bigint, date, text, text);
            REVOKE SELECT (deleted_at) ON public.sites FROM ai_owner;
            DROP TABLE IF EXISTS public.ai_usage_holds;
            SQL);
        if (DB::scalar("select to_regprocedure('public.ai_usage_settle(".self::OLD_SETTLE_ARGS.")')") === null) {
            DB::unprepared(self::OLD_SETTLE);
            DB::unprepared('ALTER FUNCTION public.ai_usage_settle('.self::OLD_SETTLE_ARGS.') OWNER TO ai_owner');
            DB::unprepared('REVOKE ALL ON FUNCTION public.ai_usage_settle('.self::OLD_SETTLE_ARGS.') FROM PUBLIC');
        }
        DB::unprepared('DO $do$ BEGIN IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = \'app_user\') THEN '
            .'GRANT EXECUTE ON FUNCTION public.ai_usage_settle('.self::OLD_SETTLE_ARGS.') TO app_user; END IF; END $do$;');
        DB::unprepared(<<<'SQL'
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    GRANT EXECUTE ON FUNCTION public.ai_usage_hold(date, text, bigint, bigint) TO app_user;
                    GRANT EXECUTE ON FUNCTION public.ai_usage_release(date, text, bigint) TO app_user;
                END IF;
            END
            $do$;
            SQL);
    }
};
