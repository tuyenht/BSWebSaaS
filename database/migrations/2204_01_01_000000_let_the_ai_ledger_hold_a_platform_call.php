<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The AI ledger can hold a call of the platform itself (a plan's name put in another language by staff):
 * a call of no website and no customer. This file only makes room for it; the one way to write such a call
 * is ai_usage_settle_platform() (2204_01_01_000200).
 *
 *  - ai_usage_events: site_id and tenant_id may be NULL, but only together, and such a row names no plan and
 *    charges no units (CHECK). Every website row keeps both, as before.
 *  - ai_usage_monthly: tenant_id may be NULL: the platform's own month, which never counts units (CHECK;
 *    ai_usage_monthly_from_lots_check then keeps its bought units at 0 too).
 *    The month's total cost is the sum of the table, so it holds the platform's calls too.
 *  - Row-level security: the policies of the websites are not touched. `site_id = <the current website>` is
 *    never true for a NULL site_id, so no website reads, changes or writes a platform row, with or without a
 *    context. One policy is added, for INSERT by ai_owner alone (NOLOGIN, owner of the ledger's functions),
 *    only for rows of no website and no customer, and only while no website's context is set.
 *
 * No default, no type change, nothing rewritten; the CHECKs are NOT VALID here and validated in the next
 * file. down() refuses while a platform call is recorded: its cost is money spent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.ai_usage_events ALTER COLUMN site_id DROP NOT NULL, ALTER COLUMN tenant_id DROP NOT NULL;
            ALTER TABLE public.ai_usage_events DROP CONSTRAINT IF EXISTS ai_usage_events_platform_check;
            ALTER TABLE public.ai_usage_events ADD CONSTRAINT ai_usage_events_platform_check CHECK (
                (site_id IS NOT NULL AND tenant_id IS NOT NULL)
                OR (site_id IS NULL AND tenant_id IS NULL AND plan_id IS NULL AND book IS NULL AND units_charged = 0)) NOT VALID;

            ALTER TABLE public.ai_usage_monthly ALTER COLUMN tenant_id DROP NOT NULL;
            ALTER TABLE public.ai_usage_monthly DROP CONSTRAINT IF EXISTS ai_usage_monthly_platform_check;
            ALTER TABLE public.ai_usage_monthly ADD CONSTRAINT ai_usage_monthly_platform_check CHECK (
                tenant_id IS NOT NULL
                OR (words_used = 0 AND words_held = 0 AND images_used = 0 AND images_held = 0)) NOT VALID;

            DROP POLICY IF EXISTS ai_usage_events_platform_write ON public.ai_usage_events;
            CREATE POLICY ai_usage_events_platform_write ON public.ai_usage_events FOR INSERT TO ai_owner
                WITH CHECK (site_id IS NULL AND tenant_id IS NULL
                    AND NULLIF(current_setting('app.current_site_id', true), '') IS NULL);
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            DO $do$
            BEGIN
                LOCK TABLE public.ai_usage_events, public.ai_usage_monthly IN ACCESS EXCLUSIVE MODE;
                IF EXISTS (SELECT 1 FROM public.ai_usage_events WHERE site_id IS NULL)
                   OR EXISTS (SELECT 1 FROM public.ai_usage_monthly WHERE tenant_id IS NULL) THEN
                    RAISE EXCEPTION 'the AI ledger holds calls of the platform: this migration is not undone while one exists'
                        USING ERRCODE = '55000';
                END IF;
            END
            $do$;
            DROP POLICY IF EXISTS ai_usage_events_platform_write ON public.ai_usage_events;
            ALTER TABLE public.ai_usage_events DROP CONSTRAINT IF EXISTS ai_usage_events_platform_check;
            ALTER TABLE public.ai_usage_events ALTER COLUMN site_id SET NOT NULL, ALTER COLUMN tenant_id SET NOT NULL;
            ALTER TABLE public.ai_usage_monthly DROP CONSTRAINT IF EXISTS ai_usage_monthly_platform_check;
            ALTER TABLE public.ai_usage_monthly ALTER COLUMN tenant_id SET NOT NULL;
            SQL);
    }
};
