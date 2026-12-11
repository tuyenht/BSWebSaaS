<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two changes the server-side quote of a custom plan relies on (billing-pricing-spec §12.8, §13.4; the
 * decision on issue #1312, comment 7609948702):
 *
 *  - billing_items.counts_as_task: whether one unit of a feature counts as one «việc» for the discount
 *    steps of a custom plan by task count (`task_count` rules of the `custom_pack` group). The canvas
 *    counts the features a customer picks, except the website base and the capacity add-ons (extra pages,
 *    domains, storage, accounts); each extra language counts. The values come from
 *    database/seeders/data/billing-catalog.json: the seeder writes them on a new install, and the one-off
 *    command billing:fill-catalog-defaults turns them on (false → true only) on an install seeded before.
 *    NOT NULL DEFAULT false: a constant default, so adding it rewrites no row (PostgreSQL 11+) and holds
 *    ACCESS EXCLUSIVE on billing_items (a few dozen rows) only for the catalog change itself.
 *
 *  - billing_item_identity_guard (2114's body, replaced): «a price in force» is read from the database's
 *    clock at the row, clock_timestamp(), not from the transaction's start, now(), as the catalog's own
 *    reads decide it (Catalog::priceInForce). With now(), a transaction that began before a price came into
 *    force could still move the item to another discount group after it had. 2114 itself is never edited.
 *
 * Locks, in this order: billing_items ACCESS EXCLUSIVE (the column; held to the end of the migration's
 * transaction), then the guard function's catalog row (CREATE OR REPLACE: no table lock, the trigger keeps
 * pointing at it). lock_timeout 5 s in up() and down(), so a busy catalog makes the migration fail rather
 * than queue the website's readers behind it. Every billing writer runs at READ COMMITTED (the default):
 * the guards read the rows they check as they are when the statement runs.
 *
 * A column is added: PgBouncer keeps plans that no longer fit `select *` on billing_items until it
 * restarts (the release's PgBouncer step). down() puts back 2114's body word for word, then drops the column.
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
            ALTER TABLE public.billing_items ADD COLUMN counts_as_task boolean NOT NULL DEFAULT false;

            CREATE OR REPLACE FUNCTION public.billing_item_identity_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF (NEW.code::text, NEW.kind, NEW.plan_id, NEW.book, NEW.units, NEW.recurrence, NEW.valid_months, NEW.scope, NEW.parent_item_id)
                    IS DISTINCT FROM (OLD.code::text, OLD.kind, OLD.plan_id, OLD.book, OLD.units, OLD.recurrence, OLD.valid_months, OLD.scope, OLD.parent_item_id) THEN
                    RAISE EXCEPTION 'billing: item % keeps its code, kind, plan, book, units, recurrence, term, scope and parent', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF lower(NEW.discount_group::text) IS DISTINCT FROM lower(OLD.discount_group::text) AND EXISTS (
                    SELECT 1 FROM public.billing_item_prices p
                    WHERE p.item_id = OLD.id AND p.effective_from <= clock_timestamp() AND p.cancelled_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'billing: item % keeps its discount group while it has a price in force', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.billing_items DROP COLUMN IF EXISTS counts_as_task;

            CREATE OR REPLACE FUNCTION public.billing_item_identity_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF (NEW.code::text, NEW.kind, NEW.plan_id, NEW.book, NEW.units, NEW.recurrence, NEW.valid_months, NEW.scope, NEW.parent_item_id)
                    IS DISTINCT FROM (OLD.code::text, OLD.kind, OLD.plan_id, OLD.book, OLD.units, OLD.recurrence, OLD.valid_months, OLD.scope, OLD.parent_item_id) THEN
                    RAISE EXCEPTION 'billing: item % keeps its code, kind, plan, book, units, recurrence, term, scope and parent', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF lower(NEW.discount_group::text) IS DISTINCT FROM lower(OLD.discount_group::text) AND EXISTS (
                    SELECT 1 FROM public.billing_item_prices p
                    WHERE p.item_id = OLD.id AND p.effective_from <= now() AND p.cancelled_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'billing: item % keeps its discount group while it has a price in force', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            SQL);
    }
};
