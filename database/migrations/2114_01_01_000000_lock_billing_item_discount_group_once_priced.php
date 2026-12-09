<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A sales item's discount group is fixed once the item has a price in force (#1312, owner's answer to
 * question 2): the group decides the discount of the next renewal, so moving a priced item to another
 * group would change what customers pay without a dated price row. «In force» = a billing_item_prices
 * row with effective_from ≤ now() that is not cancelled; an item with no price yet, or only a scheduled
 * one, may still change group.
 *
 * The item identity guard gains that rule beside the columns it already keeps fixed (code, kind, plan,
 * book, units, recurrence, term, scope, parent). It still runs with search_path = pg_catalog, pg_temp,
 * so the citext columns are compared as text (their operators live outside pg_catalog); the group, a
 * citext key, is compared without case, as its foreign key does. Billing's
 * SaveItem refuses the same change first, in words staff understand; this is the floor under it.
 *
 * Only the trigger's function is replaced (CREATE OR REPLACE: no table rewrite, the trigger keeps
 * pointing at it); lock_timeout 5 s like the catalog's migration. down() puts back the previous body.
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

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.billing_item_identity_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF (NEW.code::text, NEW.kind, NEW.plan_id, NEW.book, NEW.units, NEW.recurrence, NEW.valid_months, NEW.scope, NEW.parent_item_id)
                    IS DISTINCT FROM (OLD.code::text, OLD.kind, OLD.plan_id, OLD.book, OLD.units, OLD.recurrence, OLD.valid_months, OLD.scope, OLD.parent_item_id) THEN
                    RAISE EXCEPTION 'billing: item % keeps its code, kind, plan, book, units, recurrence, term, scope and parent', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            SQL);
    }
};
