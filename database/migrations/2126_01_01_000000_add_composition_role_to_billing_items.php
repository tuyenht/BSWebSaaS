<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two changes the server-side quote of a custom plan relies on (billing-pricing-spec §12.8, §13.4; the
 * decisions on issue #1312, comments 7609948702 and 7610894304):
 *
 *  - billing_items.composition_role: the part a feature plays in a custom plan (the canvas's feature
 *    groups, ai-quota.js:184-196 and :373):
 *      - 'base': a website base (lp, intro; «Nền website · chọn một»): a custom plan holds exactly one;
 *      - 'task': one unit counts as one «việc» for the discount steps of a custom plan by task count
 *        (`task_count` rules of the `custom_pack` group): every feature a customer picks, except the base
 *        and the capacity add-ons (extra pages, domains, storage, accounts); each extra language counts;
 *      - 'other': the rest (capacity add-ons, features included in every plan), and every item that is
 *        not a feature.
 *    varchar + CHECK (D13), one column so a feature is never both a base and a task. The values come from
 *    database/seeders/data/billing-catalog.json: the seeder writes them on a new install, and the one-off
 *    command billing:fill-catalog-defaults sets them on an install seeded before (only from 'other').
 *    NOT NULL DEFAULT 'other': a constant default, so adding it rewrites no row (PostgreSQL 11+); the two
 *    CHECKs read the few dozen rows once, under the ACCESS EXCLUSIVE lock the column already takes.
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
 * restarts (the release's PgBouncer step). down() drops the column (its CHECKs with it) and puts back 2114's
 * body word for word.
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
            ALTER TABLE public.billing_items
                ADD COLUMN composition_role varchar(16) NOT NULL DEFAULT 'other',
                ADD CONSTRAINT billing_items_composition_role_check CHECK (composition_role IN ('base', 'task', 'other')),
                ADD CONSTRAINT billing_items_composition_role_kind_check CHECK (composition_role = 'other' OR kind = 'feature');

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
            ALTER TABLE public.billing_items DROP COLUMN IF EXISTS composition_role;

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
