<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One row per AI attempt of a website (`ai_usage_events`, docs/notes/ai-platform.md §2.2, issue #1260):
 * every try at a channel, failed ones and fallbacks included. Counts only — never the prompt, the
 * answer or a customer's name.
 *
 *  - Split into one table per calendar month (UTC) FROM BIRTH, `ai_usage_events_yYYYYmMM` — the signed
 *    exception to ADR-18's «partition only when measured» (owner approved 06/12/2026, issue #1260;
 *    recorded in docs/design.md Appendix A, ADR-18). Kept 13 months: ai_usage_month_drop(m) refuses
 *    the running month and the 12 before it whatever it is asked; ai_usage_months_ensure() creates the
 *    running month and the three after it. Same shape as mail_logs (2100_01_01_000000): the NOLOGIN
 *    role ai_owner owns the parent, every month and the functions; a month is created empty, then
 *    ATTACHed under a 2 s lock_timeout.
 *  - Written only by ai_usage_settle() (2108_01_01_000100), which takes site_id from the tenant
 *    context. app_user may only SELECT through the parent: no INSERT, UPDATE, DELETE; a month named
 *    directly is refused.
 *  - PRIMARY KEY (id, created_at) and UNIQUE (ulid, created_at): PostgreSQL needs the partition key in
 *    every unique index. `ulid` is the attempt's id, made by the gateway when the attempt starts;
 *    created_at is that ULID's own time (set by settle), so a replayed settle of the same attempt hits
 *    the same month and the unique index makes it a no-op (idempotent).
 *  - No foreign key (site, tenant, channel, key, user): attaching or dropping a month would lock the
 *    parents every request reads (the mail_logs reason); channels and keys are never hard-deleted.
 *  - RLS ENABLE + FORCE on the parent and every month, fail closed.
 *  - Index (site_id, created_at DESC, id DESC): a website's AI log, keyset-paged. No BRIN: month
 *    pruning already does that work.
 *
 * Needs the superuser migration role (pgsql_admin) and the ai_owner role (2107_01_01_000000). Runs
 * outside the migrator's transaction, its work in one explicit transaction (also when a test calls
 * up() directly) — a new table, no column change. Re-runnable: nothing is done when the table exists.
 * down() drops the table and its functions.
 */
return new class extends Migration
{
    /** The work below runs in one explicit transaction, also when a test calls up() directly. */
    public $withinTransaction = false;

    private const string SITE_POLICY = "site_id = NULLIF(current_setting('app.current_site_id', true), '')::bigint";

    private const string FUNCTIONS = <<<'SQL'
        CREATE FUNCTION public.ai_usage_month_create(m date) RETURNS boolean
            LANGUAGE plpgsql VOLATILE STRICT SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
            SET lock_timeout = '2s'
        AS $fn$
        DECLARE
            part text;
            rel regclass;
        BEGIN
            IF NOT isfinite(m) OR m <> date_trunc('month', m::timestamp)::date THEN
                RAISE EXCEPTION 'AI usage month must be the first day of a month, got %', m USING ERRCODE = '22023';
            END IF;

            part := 'ai_usage_events_' || to_char(m, '"y"YYYY"m"MM');
            rel := to_regclass(format('public.%I', part));
            IF rel IS NOT NULL THEN
                IF EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = rel AND inhparent = 'public.ai_usage_events'::regclass) THEN
                    RETURN false;
                END IF;
                RAISE EXCEPTION 'table % exists but is not a month of the AI usage log', part USING ERRCODE = '42P07';
            END IF;

            EXECUTE format('CREATE TABLE public.%I (LIKE public.ai_usage_events INCLUDING DEFAULTS INCLUDING CONSTRAINTS)', part);
            EXECUTE format('REVOKE ALL ON TABLE public.%I FROM PUBLIC, app_user', part);
            EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', part);
            EXECUTE format('ALTER TABLE public.%I FORCE ROW LEVEL SECURITY', part);
            EXECUTE format(
                'CREATE POLICY %I ON public.%I FOR ALL USING (site_id = NULLIF(current_setting(%L, true), %L)::bigint) WITH CHECK (site_id = NULLIF(current_setting(%L, true), %L)::bigint)',
                part || '_site_isolation', part, 'app.current_site_id', '', 'app.current_site_id', ''
            );
            EXECUTE format(
                'ALTER TABLE public.ai_usage_events ATTACH PARTITION public.%I FOR VALUES FROM (%L) TO (%L)',
                part,
                to_char(m, 'YYYY-MM-DD') || ' 00:00:00+00',
                to_char((m + interval '1 month')::date, 'YYYY-MM-DD') || ' 00:00:00+00'
            );

            RETURN true;
        END
        $fn$;

        CREATE FUNCTION public.ai_usage_months_ensure() RETURNS integer
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
            SET lock_timeout = '2s'
        AS $fn$
        DECLARE
            running date := date_trunc('month', now() AT TIME ZONE 'UTC')::date;
            m date;
            made integer := 0;
        BEGIN
            FOR m IN SELECT g::date FROM generate_series(running, running + interval '3 months', interval '1 month') g LOOP
                BEGIN
                    IF public.ai_usage_month_create(m) THEN
                        made := made + 1;
                    END IF;
                EXCEPTION WHEN lock_not_available THEN
                    RAISE WARNING 'AI usage month % left for the next run: %', to_char(m, 'YYYY-MM'), SQLERRM;
                END;
            END LOOP;

            RETURN made;
        END
        $fn$;

        CREATE FUNCTION public.ai_usage_month_drop(m date) RETURNS boolean
            LANGUAGE plpgsql VOLATILE STRICT SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
            SET lock_timeout = '2s'
        AS $fn$
        DECLARE
            kept_from date := (date_trunc('month', now() AT TIME ZONE 'UTC') - interval '12 months')::date;
            part text;
            rel regclass;
        BEGIN
            IF NOT isfinite(m) OR m <> date_trunc('month', m::timestamp)::date THEN
                RAISE EXCEPTION 'AI usage month must be the first day of a month, got %', m USING ERRCODE = '22023';
            END IF;
            IF m >= kept_from THEN
                RAISE EXCEPTION 'AI usage month % is kept: the running month and the 12 before it are never removed', to_char(m, 'YYYY-MM')
                    USING ERRCODE = 'AIKPT';
            END IF;

            part := 'ai_usage_events_' || to_char(m, '"y"YYYY"m"MM');
            rel := to_regclass(format('public.%I', part));
            IF rel IS NULL THEN
                RETURN false;
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = rel AND inhparent = 'public.ai_usage_events'::regclass) THEN
                RAISE EXCEPTION 'table % is not a month of the AI usage log', part USING ERRCODE = '42809';
            END IF;

            EXECUTE format('ALTER TABLE public.ai_usage_events DETACH PARTITION public.%I', part);
            EXECUTE format('DROP TABLE public.%I', part);

            RETURN true;
        END
        $fn$;

        CREATE FUNCTION public.ai_usage_months() RETURNS TABLE (month date)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            SET TimeZone = 'UTC'
        AS $fn$
            SELECT to_date(substring(c.relname FROM '^ai_usage_events_y([0-9]{4})m[0-9]{2}$')
                        || substring(c.relname FROM '^ai_usage_events_y[0-9]{4}m([0-9]{2})$'), 'YYYYMM')
            FROM pg_inherits i
            JOIN pg_class c ON c.oid = i.inhrelid
            WHERE i.inhparent = 'public.ai_usage_events'::regclass
              AND c.relname ~ '^ai_usage_events_y[0-9]{4}m[0-9]{2}$'
            ORDER BY 1
        $fn$;

        REVOKE ALL ON FUNCTION public.ai_usage_month_create(date) FROM PUBLIC;
        REVOKE ALL ON FUNCTION public.ai_usage_months_ensure() FROM PUBLIC;
        REVOKE ALL ON FUNCTION public.ai_usage_month_drop(date) FROM PUBLIC;
        REVOKE ALL ON FUNCTION public.ai_usage_months() FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION public.ai_usage_months_ensure() TO app_user;
        GRANT EXECUTE ON FUNCTION public.ai_usage_month_drop(date) TO app_user;
        GRANT EXECUTE ON FUNCTION public.ai_usage_months() TO app_user;
        SQL;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || DB::scalar("select to_regclass('public.ai_usage_events')") !== null) {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            if (DB::scalar('SELECT rolsuper FROM pg_roles WHERE rolname = current_user') !== true) {
                throw new RuntimeException('The AI usage log switches to the ai_owner role: run it on the superuser migration connection (--database=pgsql_admin).');
            }

            DB::statement('GRANT CREATE ON SCHEMA public TO ai_owner');
            DB::statement('SET LOCAL ROLE ai_owner');
            DB::unprepared(<<<'SQL'
                CREATE TABLE public.ai_usage_events (
                    id                 bigint GENERATED BY DEFAULT AS IDENTITY,
                    ulid               char(26) NOT NULL,
                    site_id            bigint NOT NULL,
                    tenant_id          bigint NOT NULL,
                    plan_id            bigint NULL,
                    request_ulid       char(26) NOT NULL,
                    attempt            smallint NOT NULL,
                    part               smallint NULL,
                    task               varchar(20) NOT NULL,
                    channel_id         bigint NOT NULL,
                    key_id             bigint NULL,
                    status             varchar(10) NOT NULL,
                    error_code         varchar(40) NULL,
                    input_tokens       integer NOT NULL DEFAULT 0,
                    output_tokens      integer NOT NULL DEFAULT 0,
                    cache_read_tokens  integer NOT NULL DEFAULT 0,
                    cache_write_tokens integer NOT NULL DEFAULT 0,
                    images             smallint NOT NULL DEFAULT 0,
                    search_calls       smallint NOT NULL DEFAULT 0,
                    cost_micro_usd     bigint NOT NULL DEFAULT 0,
                    book               varchar(6) NULL,
                    units_charged      integer NOT NULL DEFAULT 0,
                    latency_ms         integer NULL,
                    user_id            bigint NULL,
                    created_at         timestamptz NOT NULL,
                    CONSTRAINT ai_usage_events_pkey PRIMARY KEY (id, created_at),
                    CONSTRAINT ai_usage_events_ulid_unique UNIQUE (ulid, created_at),
                    CONSTRAINT ai_usage_events_task_check CHECK (task IN (
                        'translate', 'seo_pair', 'label', 'rewrite', 'email_template', 'write_post', 'research', 'image_generate')),
                    CONSTRAINT ai_usage_events_status_check CHECK (status IN ('ok', 'failed', 'refused', 'fallback', 'skipped')),
                    CONSTRAINT ai_usage_events_error_code_check CHECK (error_code ~ '^[a-z0-9_.]{1,40}$'),
                    CONSTRAINT ai_usage_events_attempt_check CHECK (attempt BETWEEN 1 AND 50),
                    CONSTRAINT ai_usage_events_part_check CHECK (part >= 0),
                    CONSTRAINT ai_usage_events_counts_check CHECK (
                        input_tokens >= 0 AND output_tokens >= 0 AND cache_read_tokens >= 0 AND cache_write_tokens >= 0
                        AND images >= 0 AND search_calls >= 0 AND cost_micro_usd >= 0 AND units_charged >= 0
                        AND latency_ms >= 0),
                    CONSTRAINT ai_usage_events_book_check CHECK (book IN ('words', 'images')),
                    CONSTRAINT ai_usage_events_units_book_check CHECK (units_charged = 0 OR book IS NOT NULL)
                ) PARTITION BY RANGE (created_at);
                CREATE INDEX ai_usage_events_site_created_idx ON public.ai_usage_events (site_id, created_at DESC, id DESC);
                ALTER TABLE public.ai_usage_events ENABLE ROW LEVEL SECURITY;
                ALTER TABLE public.ai_usage_events FORCE ROW LEVEL SECURITY;
                SQL);
            DB::statement('CREATE POLICY ai_usage_events_site_isolation ON public.ai_usage_events FOR ALL USING ('.self::SITE_POLICY.') WITH CHECK ('.self::SITE_POLICY.')');
            DB::unprepared(self::FUNCTIONS);
            DB::statement('SELECT public.ai_usage_months_ensure()');
            DB::statement('RESET ROLE');

            DB::unprepared(<<<'SQL'
                REVOKE ALL ON TABLE public.ai_usage_events FROM PUBLIC;
                DO $do$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                        REVOKE ALL ON TABLE public.ai_usage_events FROM app_user;
                        GRANT SELECT ON TABLE public.ai_usage_events TO app_user;
                    END IF;
                END
                $do$;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::unprepared(<<<'SQL'
                DROP TABLE IF EXISTS public.ai_usage_events;
                DROP FUNCTION IF EXISTS public.ai_usage_months_ensure();
                DROP FUNCTION IF EXISTS public.ai_usage_month_drop(date);
                DROP FUNCTION IF EXISTS public.ai_usage_months();
                DROP FUNCTION IF EXISTS public.ai_usage_month_create(date);
                DO $do$
                BEGIN
                    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'ai_owner') THEN
                        REVOKE CREATE ON SCHEMA public FROM ai_owner;
                    END IF;
                END
                $do$;
                SQL);
        });
    }
};
