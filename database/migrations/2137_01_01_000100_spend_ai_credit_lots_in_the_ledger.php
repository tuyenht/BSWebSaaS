<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The AI ledger spends credit lots (table of 2137_01_01_000000) after the month's allowance, and a paid
 * top-up gives its lot. Same arguments as before for every existing function; with no lot rows the
 * hold counts exactly as before.
 *
 * Per customer (tenant), month and book: U = used (+ the legacy held counter, 0), F = from_lots, L =
 * p_limit (the month's allowance, from Entitlement, read by the caller when it calls: the settle of a
 * hold passes the larger of its hold's limit and the limit valid then; lots never enter it;
 * at most 2^62, so no sum overflows), H = live holds, Lots(t) = Σ units_left of the customer's lots of
 * the book with expires_at > t.
 *   room             = max(0, L − (U − F)) + Lots − H
 *   lot take of x    = min(Lots, max(0, U + x − L − F), x), soonest expiry first, then lowest id
 *
 *  - ai_credit_grant(checkout_ulid) → the lot's ulid. One argument: it reads the checkout itself and
 *    requires status 'paid' and purpose 'topup', exactly one line, of a one-off AI pack; the customer,
 *    book, units × quantity and expiry (applied_at, the time the payment was confirmed, + valid_months,
 *    in UTC) come from the checkout and the item (whose identity the catalog freezes), so no caller
 *    chooses them. A second call (a replayed confirmation, however late) gives the lot already there;
 *    two at once give one lot (ON CONFLICT (checkout_id) DO NOTHING). A first call after the pack's
 *    validity ended (applied_at + valid_months ≤ now) is refused (22023): the lot would be born
 *    expired. Needs no website context.
 *  - ai_usage_hold: counts only lots that outlive the hold (expires_at > clock + p_seconds), so a lot
 *    a hold counted is still there when its settle runs (the settle needs the hold alive for 60 s more).
 *  - ai_usage_settle: every charge of a customer's month, and every settle of a hold, locks the month's
 *    row first (the no-hold charge after the pool's advisory lock), so two charges of one month never
 *    read the same U and F; then the lots that would pay, FOR UPDATE in spending order, each compared
 *    with one instant (read once the month's row is locked). Lots are shared across months: a charge of
 *    another month (at the month boundary) waits on the lot's row and, at READ COMMITTED, re-reads it
 *    and skips it once spent; the atomic `units_left − d` and CHECK ≥ 0 are the last wall (D15). A lot
 *    that no longer pays what was planned (spent by another month, or expired) is never an error: the
 *    charge takes what the lots still pay, the rest is flagged over_limit and answered `clamped` (the
 *    provider billed the call, so its event and cost are always written). The same holds when a hold
 *    path's charge passes p_limit with no lot to pay for it. The caller passes the larger of the hold's
 *    limit and the limit valid at the settle (AiQuotaBook), so a part started inside the allowance is
 *    charged in full as before, and a raised allowance pays before any lot; a p_limit lower than that
 *    would wrongly send units to the lots (or, with none, charge less). The month's UPDATE has no limit
 *    predicate any more (the numbers were computed under its row lock): AIQTA is gone.
 *    Returns (outcome, used, held, from_lots, lots_left); callers that read outcome, used, held by
 *    name are unchanged.
 *  - ai_usage_pool(period, book) → (used, held, from_lots, lots_left).
 * Lock order of every call (hold, release, settle, grant): pool advisory lock (holds and no-hold
 * charges) → month row → lots by (expires_at, id) → hold row, each step only where the call needs it. A
 * hold never locks the month's row or a lot. One transaction that settles in two months takes two month
 * rows; this order does not cover that.
 * Accepted: a hold of the old month and one of the new month may both count the same lot units for
 * up to an hour; their settles clamp, never overspend.
 *
 * Every writer runs at READ COMMITTED (the default); REPEATABLE READ would make a charge that waited
 * on a lot fail (40001) instead of re-reading it.
 *
 * Functions replaced in one transaction (callers see the old or the new); run as pgsql_admin
 * (function ownership). down() puts the 2108_01_01_000200 functions back.
 */
return new class extends Migration
{
    private const string SETTLE_ARGS = 'text, text, smallint, smallint, text, bigint, bigint, text, text, integer, integer, '
        .'integer, integer, smallint, smallint, bigint, text, integer, text, bigint, date, integer, bigint';

    private const string GRANT_FN = <<<'SQL'
        CREATE FUNCTION public.ai_credit_grant(p_checkout_ulid text) RETURNS text
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
        AS $fn$
        DECLARE
            c record;
            x record;
            v_lines bigint;
            v_expires timestamptz;
        BEGIN
            IF p_checkout_ulid IS NULL THEN
                RAISE EXCEPTION 'AI credit grant: no checkout' USING ERRCODE = '22023';
            END IF;
            SELECT k.id, k.ulid, k.tenant_id, k.purpose, k.status, k.applied_at INTO c
            FROM public.billing_checkouts k WHERE k.ulid = p_checkout_ulid::bpchar;
            IF NOT FOUND OR c.status <> 'paid' OR c.purpose <> 'topup' OR c.applied_at IS NULL THEN
                RAISE EXCEPTION 'AI credit grant: % is not a paid AI top-up', p_checkout_ulid USING ERRCODE = '22023';
            END IF;

            -- a replayed confirmation gets the lot already given, whenever it comes (even after expiry)
            IF EXISTS (SELECT 1 FROM public.ai_credit_lots l WHERE l.checkout_id = c.id) THEN
                RETURN c.ulid::text;
            END IF;

            SELECT count(*) INTO v_lines FROM public.billing_checkout_lines l WHERE l.checkout_id = c.id;
            SELECT i.kind, i.book, i.units, i.recurrence, i.valid_months, i.scope, l.quantity INTO x
            FROM public.billing_checkout_lines l JOIN public.billing_items i ON i.id = l.item_id
            WHERE l.checkout_id = c.id;
            IF v_lines <> 1 OR x.kind <> 'ai_pack' OR x.recurrence <> 'once' OR x.scope <> 'account'
               OR x.book IS NULL OR x.units IS NULL OR x.valid_months IS NULL OR x.quantity IS NULL OR x.quantity <= 0
               OR x.units::bigint * x.quantity > 2147483647 THEN
                RAISE EXCEPTION 'AI credit grant: checkout % is not one line of a one-off AI pack', p_checkout_ulid USING ERRCODE = '22023';
            END IF;
            -- a first grant that comes after the pack's validity ended gives nothing: the lot would be
            -- born expired (and the table's CHECK expires_at > created_at would refuse it)
            v_expires := c.applied_at + make_interval(months => x.valid_months);
            IF v_expires <= now() THEN
                RAISE EXCEPTION 'AI credit grant: the pack of checkout % (valid % months from its payment) ran out on %; no lot is given',
                    p_checkout_ulid, x.valid_months, v_expires USING ERRCODE = '22023';
            END IF;

            -- ON CONFLICT: a grant of the same checkout committing meanwhile gives the same lot
            INSERT INTO public.ai_credit_lots (ulid, tenant_id, checkout_id, book, units_total, units_left, expires_at)
            VALUES (c.ulid, c.tenant_id, c.id, x.book, x.units * x.quantity, x.units * x.quantity, v_expires)
            ON CONFLICT (checkout_id) DO NOTHING;

            RETURN c.ulid::text;
        END
        $fn$;
        SQL;

    private const string LOTS_LEFT_FN = <<<'SQL'
        -- What the customer's unexpired lots of a book still hold, counting only lots alive after $after.
        CREATE FUNCTION public.ai_credit_lots_left(p_tenant bigint, p_book text, p_after timestamptz) RETURNS bigint
            LANGUAGE sql VOLATILE
            SET search_path = pg_catalog, pg_temp
        AS $fn$
            SELECT COALESCE(SUM(l.units_left), 0)::bigint
            FROM public.ai_credit_lots l
            WHERE l.tenant_id = p_tenant AND l.book = p_book AND l.units_left > 0 AND l.expires_at > p_after
        $fn$;
        SQL;

    private const string POOL = <<<'SQL'
        CREATE FUNCTION public.ai_usage_pool(p_period date, p_book text,
            OUT used bigint, OUT held bigint, OUT from_lots bigint, OUT lots_left bigint)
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
                   CASE WHEN p_book = 'words' THEN m.words_held ELSE m.images_held END,
                   CASE WHEN p_book = 'words' THEN m.words_from_lots ELSE m.images_from_lots END
            INTO used, held, from_lots
            FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
            used := COALESCE(used, 0);
            held := COALESCE(held, 0) + public.ai_usage_live_held(ctx.tenant_id, p_period, p_book, NULL);
            from_lots := COALESCE(from_lots, 0);
            lots_left := public.ai_credit_lots_left(ctx.tenant_id, p_book, clock_timestamp());
        END
        $fn$;
        SQL;

    private const string HOLD = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.ai_usage_hold(p_hold_ulid text, p_period date, p_book text, p_units bigint, p_limit bigint, p_seconds integer)
            RETURNS bigint
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
        AS $fn$
        DECLARE
            ctx record;
            v_used bigint;
            v_from bigint;
            v_held bigint;
            v_lots bigint;
            v_room bigint;
        BEGIN
            ctx := public.ai_usage_context();
            PERFORM public.ai_usage_check_period(p_period);
            IF p_hold_ulid IS NULL OR p_hold_ulid !~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'
               OR p_book IS NULL OR p_book NOT IN ('words', 'images')
               OR p_units IS NULL OR p_units <= 0 OR p_units > 2147483647
               OR p_limit IS NULL OR p_limit < 0 OR p_limit > 4611686018427387904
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

            -- live holds first, the month second, the lots last: a settle (it does not take this lock)
            -- committing between two of the reads is then counted twice, never nowhere
            v_held := public.ai_usage_live_held(ctx.tenant_id, p_period, p_book, p_hold_ulid);
            SELECT CASE WHEN p_book = 'words' THEN m.words_used + m.words_held ELSE m.images_used + m.images_held END,
                   CASE WHEN p_book = 'words' THEN m.words_from_lots ELSE m.images_from_lots END
            INTO v_used, v_from
            FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
            v_used := COALESCE(v_used, 0);
            v_from := COALESCE(v_from, 0);
            -- only lots that outlive the hold: what it counts is still there when its settle runs
            v_lots := public.ai_credit_lots_left(ctx.tenant_id, p_book, clock_timestamp() + make_interval(secs => p_seconds));
            v_room := GREATEST(p_limit - (v_used - v_from), 0) + v_lots - v_held;
            IF p_units > v_room THEN
                RETURN NULL;
            END IF;

            INSERT INTO public.ai_usage_holds AS h (ulid, site_id, period, book, units, expires_at)
            VALUES (p_hold_ulid, ctx.site_id, p_period, p_book, p_units, clock_timestamp() + make_interval(secs => p_seconds))
            ON CONFLICT (site_id, ulid) DO UPDATE SET
                period = EXCLUDED.period, book = EXCLUDED.book, units = EXCLUDED.units, expires_at = EXCLUDED.expires_at;

            RETURN v_room - p_units;
        END
        $fn$;
        SQL;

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
        ) RETURNS TABLE (outcome text, used bigint, held bigint, from_lots bigint, lots_left bigint)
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
            v_from bigint;
            v_hold record;
            v_found boolean := false;
            v_units integer := p_units;
            v_u bigint;
            v_f bigint;
            v_room bigint;
            v_live bigint;
            v_need bigint := 0;
            v_take bigint := 0;
            v_part integer;
            v_lot_ids bigint[] := '{}';
            v_lot_parts integer[] := '{}';
            v_lot record;
            v_clamped boolean := false;
            v_now timestamptz := clock_timestamp();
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
               OR (p_units > 0 AND (p_limit IS NULL OR p_limit < 0 OR p_limit > 4611686018427387904)) THEN
                RAISE EXCEPTION 'AI usage settle: bad book, units, hold, limit or cost' USING ERRCODE = '22023';
            END IF;

            -- A charge without a hold queues with the holds of the subscription.
            IF p_units > 0 AND p_hold_ulid IS NULL THEN
                PERFORM public.ai_usage_pool_lock(ctx.tenant_id, p_period, p_book);
            END IF;
            -- Every charge of the month queues on its row, so none reads U and F another is changing; a
            -- settle of a hold takes the row before the hold's row even when it charges nothing, so every
            -- settle locks in the same order. v_now: the one instant every lot's expiry is compared with,
            -- read once the row is ours.
            IF p_units > 0 OR p_hold_ulid IS NOT NULL THEN
                INSERT INTO public.ai_usage_monthly (tenant_id, period) VALUES (ctx.tenant_id, p_period)
                ON CONFLICT (tenant_id, period) DO NOTHING;
                SELECT CASE WHEN p_book = 'words' THEN m.words_used + m.words_held ELSE m.images_used + m.images_held END,
                       CASE WHEN p_book = 'words' THEN m.words_from_lots ELSE m.images_from_lots END
                INTO v_u, v_f
                FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period
                FOR UPDATE;
                v_now := clock_timestamp();
            END IF;

            IF p_units > 0 THEN
                -- Without a hold, past the room it is charged only what is left (never below 0) and
                -- flagged over_limit: the provider billed the call already, so its cost and tokens are
                -- always recorded and the customer never passes the room.
                IF p_hold_ulid IS NULL THEN
                    v_live := public.ai_usage_live_held(ctx.tenant_id, p_period, p_book, NULL);
                    v_room := GREATEST(p_limit - (v_u - v_f), 0)
                        + public.ai_credit_lots_left(ctx.tenant_id, p_book, v_now) - v_live;
                    IF v_room < p_units THEN
                        v_units := GREATEST(v_room, 0)::integer;
                        v_clamped := true;
                    END IF;
                END IF;

                -- What the month's allowance cannot pay comes from the lots, the one expiring first first.
                -- Only locked here; spent once the attempt is known to be new.
                v_need := LEAST(v_units, GREATEST(0, v_u + v_units - p_limit - v_f));
                IF v_need > 0 THEN
                    FOR v_lot IN
                        SELECT l.id, l.units_left FROM public.ai_credit_lots l
                        WHERE l.tenant_id = ctx.tenant_id AND l.book = p_book AND l.units_left > 0
                          AND l.expires_at > v_now
                        ORDER BY l.expires_at, l.id
                        FOR UPDATE
                    LOOP
                        v_part := LEAST(v_lot.units_left, v_need - v_take)::integer;
                        v_lot_ids := v_lot_ids || v_lot.id;
                        v_lot_parts := v_lot_parts || v_part;
                        v_take := v_take + v_part;
                        EXIT WHEN v_take >= v_need;
                    END LOOP;
                    -- a lot expired or was spent by another month since the hold: never an error
                    IF v_take < v_need THEN
                        v_units := v_units - (v_need - v_take)::integer;
                        v_clamped := true;
                    END IF;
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
                       CASE WHEN p_book = 'images' THEN m.images_held ELSE m.words_held END,
                       CASE WHEN p_book = 'images' THEN m.images_from_lots ELSE m.words_from_lots END
                INTO v_used, v_held, v_from
                FROM public.ai_usage_monthly m WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period;
                RETURN QUERY SELECT 'duplicate'::text, COALESCE(v_used, 0),
                    COALESCE(v_held, 0) + public.ai_usage_live_held(ctx.tenant_id, p_period, COALESCE(p_book, 'words'), NULL),
                    COALESCE(v_from, 0), public.ai_credit_lots_left(ctx.tenant_id, COALESCE(p_book, 'words'), v_now);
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

            -- the planned lot units, each lot locked above (atomic decrement, CHECK units_left >= 0)
            UPDATE public.ai_credit_lots l SET units_left = l.units_left - p.part, updated_at = now()
            FROM unnest(v_lot_ids, v_lot_parts) AS p(id, part)
            WHERE l.id = p.id;

            INSERT INTO public.ai_usage_monthly (tenant_id, period) VALUES (ctx.tenant_id, p_period)
            ON CONFLICT (tenant_id, period) DO NOTHING;

            UPDATE public.ai_usage_monthly m SET
                cost_micro_usd = m.cost_micro_usd + p_cost_micro_usd,
                calls = m.calls + 1,
                words_used  = m.words_used  + CASE WHEN p_book = 'words'  THEN v_units ELSE 0 END,
                images_used = m.images_used + CASE WHEN p_book = 'images' THEN v_units ELSE 0 END,
                words_from_lots  = m.words_from_lots  + CASE WHEN p_book = 'words'  THEN v_take ELSE 0 END,
                images_from_lots = m.images_from_lots + CASE WHEN p_book = 'images' THEN v_take ELSE 0 END,
                updated_at = now()
            WHERE m.tenant_id = ctx.tenant_id AND m.period = p_period
            RETURNING CASE WHEN p_book = 'images' THEN m.images_used ELSE m.words_used END,
                      CASE WHEN p_book = 'images' THEN m.images_held ELSE m.words_held END,
                      CASE WHEN p_book = 'images' THEN m.images_from_lots ELSE m.words_from_lots END
            INTO v_used, v_held, v_from;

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
                v_held + public.ai_usage_live_held(ctx.tenant_id, p_period, COALESCE(p_book, 'words'), NULL),
                v_from, public.ai_credit_lots_left(ctx.tenant_id, COALESCE(p_book, 'words'), v_now);
        END
        $fn$;
        SQL;

    /** ai_usage_settle as 2108_01_01_000200 made it, for down(). */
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

    /** ai_usage_pool as 2108_01_01_000200 made it, for down(). */
    private const string OLD_POOL = <<<'SQL'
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
        SQL;

    /** ai_usage_hold as 2108_01_01_000200 made it, for down(). */
    private const string OLD_HOLD = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.ai_usage_hold(p_hold_ulid text, p_period date, p_book text, p_units bigint, p_limit bigint, p_seconds integer)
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
        SQL;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || DB::scalar("select to_regprocedure('public.ai_credit_grant(text)')") !== null) {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(self::LOTS_LEFT_FN);
        DB::unprepared(self::GRANT_FN);
        DB::unprepared(self::HOLD);
        DB::unprepared('DROP FUNCTION public.ai_usage_pool(date, text)');
        DB::unprepared(self::POOL);
        DB::unprepared('DROP FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.')');
        DB::unprepared(self::SETTLE);

        DB::unprepared(<<<'SQL'
            -- what ai_credit_grant reads of a checkout, its line and its item
            GRANT SELECT (id, ulid, tenant_id, purpose, status, applied_at) ON public.billing_checkouts TO ai_owner;
            GRANT SELECT (checkout_id, item_id, quantity) ON public.billing_checkout_lines TO ai_owner;
            GRANT SELECT (id, kind, book, units, recurrence, valid_months, scope) ON public.billing_items TO ai_owner;
            ALTER FUNCTION public.ai_credit_lots_left(bigint, text, timestamptz) OWNER TO ai_owner;
            ALTER FUNCTION public.ai_credit_grant(text) OWNER TO ai_owner;
            ALTER FUNCTION public.ai_usage_pool(date, text) OWNER TO ai_owner;
            REVOKE ALL ON FUNCTION public.ai_credit_lots_left(bigint, text, timestamptz) FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ai_credit_grant(text) FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ai_usage_pool(date, text) FROM PUBLIC;
            SQL);
        DB::unprepared('ALTER FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') OWNER TO ai_owner');
        DB::unprepared('REVOKE ALL ON FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') FROM PUBLIC');
        DB::unprepared('DO $do$ BEGIN IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = \'app_user\') THEN '
            .'GRANT EXECUTE ON FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') TO app_user; '
            .'GRANT EXECUTE ON FUNCTION public.ai_usage_pool(date, text) TO app_user; '
            .'GRANT EXECUTE ON FUNCTION public.ai_credit_grant(text) TO app_user; END IF; END $do$;');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        // a lot is credit a customer paid for: the old functions would count lot-paid units as the
        // allowance's, so nothing is undone while a lot exists (the table's own down() refuses too).
        DB::unprepared(<<<'SQL'
            DO $do$
            BEGIN
                LOCK TABLE public.ai_credit_lots IN ACCESS EXCLUSIVE MODE;
                IF EXISTS (SELECT 1 FROM public.ai_credit_lots) THEN
                    RAISE EXCEPTION 'ai_credit_lots holds paid AI credit: this migration is not undone while a lot exists'
                        USING ERRCODE = '55000';
                END IF;
            END
            $do$;
            SQL);
        DB::unprepared('DROP FUNCTION IF EXISTS public.ai_usage_settle('.self::SETTLE_ARGS.')');
        DB::unprepared(self::OLD_SETTLE);
        DB::unprepared('DROP FUNCTION IF EXISTS public.ai_usage_pool(date, text)');
        DB::unprepared(self::OLD_POOL);
        DB::unprepared(self::OLD_HOLD);
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS public.ai_credit_grant(text);
            DROP FUNCTION IF EXISTS public.ai_credit_lots_left(bigint, text, timestamptz);
            REVOKE SELECT (id, ulid, tenant_id, purpose, status, applied_at) ON public.billing_checkouts FROM ai_owner;
            REVOKE SELECT (checkout_id, item_id, quantity) ON public.billing_checkout_lines FROM ai_owner;
            REVOKE SELECT (id, kind, book, units, recurrence, valid_months, scope) ON public.billing_items FROM ai_owner;
            ALTER FUNCTION public.ai_usage_pool(date, text) OWNER TO ai_owner;
            REVOKE ALL ON FUNCTION public.ai_usage_pool(date, text) FROM PUBLIC;
            SQL);
        DB::unprepared('ALTER FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') OWNER TO ai_owner');
        DB::unprepared('REVOKE ALL ON FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') FROM PUBLIC');
        DB::unprepared('DO $do$ BEGIN IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = \'app_user\') THEN '
            .'GRANT EXECUTE ON FUNCTION public.ai_usage_settle('.self::SETTLE_ARGS.') TO app_user; '
            .'GRANT EXECUTE ON FUNCTION public.ai_usage_pool(date, text) TO app_user; END IF; END $do$;');
    }
};
