<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a custom website plan holds and what it pays (billing-pricing-spec §12.8; the decision on issue
 * #1312): a plan put together from features, sold at the sum of its features' prices, held from period
 * to period without being priced again from today's catalog.
 *
 *  - billing_items.is_composition: the one catalog item that stands for every custom plan (`plan.custom`,
 *    a `plan` item; at most one, a partial UNIQUE). It has no price of its own: a new trigger on
 *    billing_item_prices refuses one, and the identity guard (2126's body, replaced) keeps the flag for
 *    good. A constant default, so adding the column rewrites no row.
 *  - subscriptions.price_id may be NULL, exactly when the subscription's item is the custom plan (the
 *    subscription guard, 2124's body, replaced): its money is the set in force, not a catalog price. A
 *    custom plan runs monthly only, and a move to it at the next period too.
 *  - subscription_item_sets (new): one version of what a custom plan holds, with its AI allowance.
 *    A set is born «staged» (an upgrade or add-on waiting for its checkout to be paid), «next» (what the
 *    next period holds after a downgrade) or «current» (a new sale, a renewal priced again, a change by
 *    staff); it moves only forward (staged or next → current or retired; current → retired) and stays
 *    for good once retired. At most one current and one next set per subscription. Only an upgrade is
 *    staged, a downgrade is born next and a renewal current. The database marks the transaction that
 *    retires a set (retired_xact, retired_at), as it marks the one that writes it: a renewal replaces
 *    only the set in force or the next set, retired in its own transaction, and holds every feature of it.
 *    It waits while a next set is still waiting, and names the set due to hold the period it opens: among
 *    the sets its transaction retired (an upgrade never paid aside), the one that was next if there is
 *    one, else the one that came into force last.
 *  - subscription_items (2121's table, widened): each row is a line of one set, with the price row it is
 *    held at, the unit price, the discount, the net amount and the tax, as a checkout line keeps them
 *    (2122). A line is added only in the transaction that wrote its set, is never changed and is removed
 *    only with its set. Its unit price is its price row's, a live row already in force by the database
 *    clock at the row (clock_timestamp()), taxed as that row. A line of a renewal set keeps the feature,
 *    the quantity and the discount (capped at the new amount) of the set it replaces, and the price row
 *    too unless a newer row of that feature meant for renewals (apply_to = 'renewal') is in force: a
 *    renewal never costs more unless a price change that went through the notice rule says so. At
 *    commit, a renewal set holds every feature the set it replaces holds.
 *  - billing_subscription_sets_complete (new, checked at commit): every set not retired holds at least one
 *    line; a running subscription (pending, active, past due) on the custom plan has exactly one current
 *    set, one on a ready plan none; it has a next set exactly when its next item is the custom plan; a
 *    staged set waits only on a checkout that can still be paid (open or expired).
 *  - billing_held_price_guard (2122's body, replaced): a price a line of a set not retired names, under a
 *    running subscription, is never cancelled either; the same message, so the plain reason the Actions
 *    give stays the same.
 *
 * What this changes in the header of 2121 (that file stays as it is): its lines 68–70 («DELETE only on
 * subscription_items (a removed task takes effect at the next period; it holds composition, not money)»)
 * no longer hold. subscription_items now holds money, app_user may neither update nor delete a line, and
 * a removed feature takes effect through a next set.
 *
 * Rules for the Billing Actions that will write these tables:
 *  - lock in this order: catalog items in ascending id (FOR KEY SHARE; FOR UPDATE where the catalog
 *    writes), the subscription FOR UPDATE, the checkout FOR UPDATE, then write the sets and their lines,
 *    then billing_item_counters rows in ascending item_id, then the e-invoice. The guards take the same
 *    order (the subscription FOR SHARE, then the feature FOR KEY SHARE, then the price FOR SHARE);
 *  - write a set and all its lines in one transaction, and run SET CONSTRAINTS ALL IMMEDIATE before
 *    returning, so a refusal of the checks at commit reaches the Action, not the commit;
 *  - never count on created_at or created_xact of a set you sent: the database sets both;
 *  - every billing writer runs at READ COMMITTED (the default): the guards read the rows they check as
 *    they are when the statement runs, and under REPEATABLE READ a check could pass on a stale row.
 *
 * Locks, in this order (one transaction, lock_timeout 5 s in up() and down()): billing_items ACCESS
 * EXCLUSIVE (the column), billing_item_prices SHARE ROW EXCLUSIVE (the new trigger), subscriptions ACCESS
 * EXCLUSIVE (DROP NOT NULL, the commit-time trigger), billing_checkouts SHARE ROW EXCLUSIVE (the commit-time
 * trigger and the new table's foreign key), subscription_items ACCESS EXCLUSIVE (the columns), then the new
 * table. Taken at the top by LOCK TABLE, so the order holds whatever the statements below do. down() then
 * takes tenants, plan_features, ai_plan_economics and ai_task_routes SHARE ROW EXCLUSIVE, in that order,
 * before it checks that none of them names the custom plan: none can name it between the check and the
 * delete of its plans row, which would empty or remove that row silently. Every lock is held to commit. Replacing a function takes no table lock.
 *
 * The NOT NULL columns added to subscription_items fail on any row: production has none (nothing deployed
 * writes the table), and the release_check proves it before migrating. The new table's indexes are built
 * here (a new, empty table); subscription_items gets its new indexes CONCURRENTLY in the next migration
 * (2128), and its new UNIQUE replaces the old one in 2129. Columns are added to billing_items and
 * subscription_items: PgBouncer keeps plans that no longer fit `select *` on them until it restarts (the
 * release's PgBouncer step, no PGB_SKIP).
 *
 * down() puts back, word for word, the bodies 2121 (the line guard), 2122 (the held-price guard), 2124 (the
 * subscription guard) and 2126 (the identity guard) wrote, and the 2121 grants; it drops the new triggers,
 * functions, columns and table, and sets subscriptions.price_id NOT NULL again. It removes the custom plan
 * (its item, names, counter and plans row). up() inserts nothing: only CustomPlan::addIfMissing adds it,
 * run by the seeder and by billing:fill-catalog-defaults. down() stops instead when a customer, a website,
 * an AI setting or a feature table names that plan. It fails once a subscription on
 * the custom plan exists, so it is for a release that wrote none. It deletes a plans row after locking
 * billing_items, the reverse of the catalog writers' order: a writer holding the custom plan's plans row
 * then makes it fail on its lock_timeout or a deadlock, and it is run again.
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
            LOCK TABLE public.billing_items IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.billing_item_prices IN SHARE ROW EXCLUSIVE MODE;
            LOCK TABLE public.subscriptions IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.billing_checkouts IN SHARE ROW EXCLUSIVE MODE;
            LOCK TABLE public.subscription_items IN ACCESS EXCLUSIVE MODE;

            ALTER TABLE public.billing_items
                ADD COLUMN is_composition boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT billing_items_composition_kind_check CHECK (NOT is_composition OR kind = 'plan');
            CREATE UNIQUE INDEX billing_items_one_composition ON public.billing_items (is_composition) WHERE is_composition;

            -- the custom plan has no price of its own: its money is the set a subscription holds
            CREATE FUNCTION public.billing_item_price_composition_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF EXISTS (SELECT 1 FROM public.billing_items i WHERE i.id = NEW.item_id AND i.is_composition) THEN
                    RAISE EXCEPTION 'billing: item % is the custom plan, its price is the sum of its features', NEW.item_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_item_prices_composition_guard BEFORE INSERT ON public.billing_item_prices
                FOR EACH ROW EXECUTE FUNCTION public.billing_item_price_composition_guard();

            ALTER TABLE public.subscriptions ALTER COLUMN price_id DROP NOT NULL;

            CREATE TABLE public.subscription_item_sets (
                id              bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                subscription_id bigint NOT NULL REFERENCES public.subscriptions (id) ON DELETE CASCADE,
                state           varchar(8) NOT NULL,
                reason          varchar(10) NOT NULL,
                checkout_id     bigint NULL REFERENCES public.billing_checkouts (id) ON DELETE RESTRICT,
                replaces_set_id bigint NULL REFERENCES public.subscription_item_sets (id) ON DELETE RESTRICT,
                ai_words        integer NOT NULL,
                ai_images       integer NOT NULL,
                created_xact    xid8 NOT NULL,
                created_at      timestamptz NOT NULL DEFAULT now(),
                current_from    timestamptz NULL,
                retired_xact    xid8 NULL,
                retired_at      timestamptz NULL,
                updated_at      timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT subscription_item_sets_state_check CHECK (state IN ('staged', 'next', 'current', 'retired')),
                CONSTRAINT subscription_item_sets_reason_check CHECK (reason IN ('new', 'upgrade', 'downgrade', 'renewal', 'manual')),
                -- a new sale and an upgrade are paid by a checkout; the other changes are not
                CONSTRAINT subscription_item_sets_checkout_check CHECK ((reason IN ('new', 'upgrade')) = (checkout_id IS NOT NULL)),
                CONSTRAINT subscription_item_sets_renewal_check CHECK (reason <> 'renewal' OR replaces_set_id IS NOT NULL),
                CONSTRAINT subscription_item_sets_ai_check CHECK (ai_words >= 0 AND ai_images >= 0),
                CONSTRAINT subscription_item_sets_retired_check CHECK ((state = 'retired') = (retired_at IS NOT NULL) AND (state = 'retired') = (retired_xact IS NOT NULL)),
                CONSTRAINT subscription_item_sets_current_check CHECK (state <> 'current' OR current_from IS NOT NULL)
            );
            CREATE UNIQUE INDEX subscription_item_sets_one_current ON public.subscription_item_sets (subscription_id) WHERE state = 'current';
            CREATE UNIQUE INDEX subscription_item_sets_one_next ON public.subscription_item_sets (subscription_id) WHERE state = 'next';
            CREATE UNIQUE INDEX subscription_item_sets_checkout_unique ON public.subscription_item_sets (checkout_id);
            CREATE INDEX subscription_item_sets_subscription_index ON public.subscription_item_sets (subscription_id, id);
            CREATE INDEX subscription_item_sets_replaces_index ON public.subscription_item_sets (replaces_set_id) WHERE replaces_set_id IS NOT NULL;

            -- every line belongs to a set and is held at a price row, with its amounts and tax as a
            -- checkout line keeps them; NOT NULL on an empty table (proven by the release_check)
            ALTER TABLE public.subscription_items
                ADD COLUMN set_id bigint NOT NULL REFERENCES public.subscription_item_sets (id) ON DELETE CASCADE,
                ADD COLUMN price_id bigint NOT NULL REFERENCES public.billing_item_prices (id) ON DELETE RESTRICT,
                ADD COLUMN unit_price_vnd bigint NOT NULL,
                ADD COLUMN discount_vnd bigint NOT NULL,
                ADD COLUMN net_vnd bigint NOT NULL,
                ADD COLUMN tax_code varchar(8) NOT NULL,
                ADD COLUMN vat_rate_bp smallint NOT NULL,
                ADD CONSTRAINT subscription_items_unit_price_check CHECK (unit_price_vnd >= 0),
                ADD CONSTRAINT subscription_items_discount_check CHECK (discount_vnd >= 0),
                ADD CONSTRAINT subscription_items_net_check CHECK (net_vnd = unit_price_vnd * qty - discount_vnd AND net_vnd >= 0),
                ADD CONSTRAINT subscription_items_tax_code_check CHECK (tax_code IN ('vat', 'exempt', 'none')),
                ADD CONSTRAINT subscription_items_vat_rate_check CHECK (vat_rate_bp BETWEEN 0 AND 2000),
                ADD CONSTRAINT subscription_items_tax_rate_check CHECK (tax_code = 'vat' OR vat_rate_bp = 0);

            -- 2124's guard, with the custom plan: no price exactly on the custom plan, which runs monthly only
            CREATE OR REPLACE FUNCTION public.billing_subscription_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                item_kind text;
                item_scope text;
                item_recurrence text;
                item_composition boolean;
                price_item bigint;
                price_from timestamptz;
                price_cancelled timestamptz;
                price_yearly smallint;
                price_in_force boolean;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.id, NEW.ulid, NEW.tenant_id, NEW.site_id, NEW.kind, NEW.created_at)
                        IS DISTINCT FROM (OLD.id, OLD.ulid, OLD.tenant_id, OLD.site_id, OLD.kind, OLD.created_at) THEN
                        RAISE EXCEPTION 'billing: subscription % keeps its id, reference, customer, website, kind and start', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.status IN ('cancelled', 'expired') AND (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
                        RAISE EXCEPTION 'billing: subscription % is % for good', OLD.id, OLD.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'pending' AND NEW.status IN ('active', 'cancelled', 'expired'))
                        OR (OLD.status = 'active' AND NEW.status IN ('past_due', 'cancelled', 'expired'))
                        OR (OLD.status = 'past_due' AND NEW.status IN ('active', 'cancelled', 'expired'))
                    ) THEN
                        RAISE EXCEPTION 'billing: subscription % cannot move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.current_period_start IS NOT NULL AND (NEW.current_period_start IS NULL OR NEW.current_period_end IS NULL) THEN
                        RAISE EXCEPTION 'billing: subscription % keeps the period it has', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                IF TG_OP = 'INSERT' OR (NEW.item_id, NEW.next_item_id) IS DISTINCT FROM (OLD.item_id, OLD.next_item_id) THEN
                    SELECT i.kind, i.scope, i.recurrence INTO item_kind, item_scope, item_recurrence
                    FROM public.billing_items i WHERE i.id = NEW.item_id;
                    IF NOT FOUND OR item_recurrence <> 'monthly' OR item_kind <> NEW.kind THEN
                        RAISE EXCEPTION 'billing: subscription item % is not a monthly % item', NEW.item_id, NEW.kind USING ERRCODE = 'check_violation';
                    END IF;
                    IF (item_scope = 'account') <> (NEW.site_id IS NULL) THEN
                        RAISE EXCEPTION 'billing: item % is sold per %, the subscription must name a website exactly then', NEW.item_id, item_scope USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.next_item_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM public.billing_items n
                        WHERE n.id = NEW.next_item_id AND n.kind = NEW.kind AND n.scope = item_scope AND n.recurrence = 'monthly'
                    ) THEN
                        RAISE EXCEPTION 'billing: next item % is not a monthly % item sold per %', NEW.next_item_id, NEW.kind, item_scope USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                -- the custom plan has no price: its money is the set in force (subscription_item_sets).
                -- Every other item is held at a price. The custom plan runs monthly, and so does a move
                -- to it at the next period. Whether an item is the custom plan never changes (the
                -- identity guard), so this read needs no lock.
                IF TG_OP = 'INSERT' OR (NEW.item_id, NEW.price_id, NEW.cycle, NEW.next_item_id, NEW.next_cycle)
                    IS DISTINCT FROM (OLD.item_id, OLD.price_id, OLD.cycle, OLD.next_item_id, OLD.next_cycle) THEN
                    SELECT i.is_composition INTO item_composition FROM public.billing_items i WHERE i.id = NEW.item_id;
                    IF item_composition IS DISTINCT FROM (NEW.price_id IS NULL) THEN
                        RAISE EXCEPTION 'billing: subscription % names a price exactly when its item % is not the custom plan', NEW.id, NEW.item_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF item_composition AND NEW.cycle <> 'monthly' THEN
                        RAISE EXCEPTION 'billing: subscription % on the custom plan runs monthly, not %', NEW.id, NEW.cycle USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.next_item_id IS NOT NULL AND coalesce(NEW.next_cycle, NEW.cycle) <> 'monthly' AND EXISTS (
                        SELECT 1 FROM public.billing_items n WHERE n.id = NEW.next_item_id AND n.is_composition
                    ) THEN
                        RAISE EXCEPTION 'billing: subscription % moves to the custom plan monthly, not %', NEW.id, coalesce(NEW.next_cycle, NEW.cycle)
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                -- a subscription is on a price already in force when it is born in any state but pending
                -- (running, cancelled or expired alike), moves into active, or changes its price while
                -- active or past due. Only a pending one may wait on a scheduled price; the next period's
                -- price is read when the period ends, never set ahead.
                IF TG_OP = 'INSERT' THEN
                    price_in_force := NEW.status <> 'pending';
                ELSE
                    price_in_force := (NEW.status = 'active' AND OLD.status <> 'active')
                        OR (NEW.status IN ('active', 'past_due') AND NEW.price_id IS DISTINCT FROM OLD.price_id);
                END IF;

                -- the item row, then the price row, are locked in the order the catalog's writers take
                -- them (an item first, then its prices), so a cancellation of the price and this write wait
                -- for each other one after the other, never in a circle; this write then sees the outcome.
                -- The custom plan has no price row to check: the lines of its sets are checked instead.
                IF TG_OP = 'INSERT' OR (NEW.item_id, NEW.price_id, NEW.cycle) IS DISTINCT FROM (OLD.item_id, OLD.price_id, OLD.cycle)
                    OR price_in_force THEN
                    PERFORM 1 FROM public.billing_items i WHERE i.id = NEW.item_id FOR KEY SHARE;
                    IF NEW.price_id IS NOT NULL THEN
                        SELECT p.item_id, p.effective_from, p.cancelled_at, p.yearly_months
                        INTO price_item, price_from, price_cancelled, price_yearly
                        FROM public.billing_item_prices p WHERE p.id = NEW.price_id
                        FOR SHARE;
                        IF NOT FOUND OR price_item <> NEW.item_id OR price_cancelled IS NOT NULL THEN
                            RAISE EXCEPTION 'billing: price % is not a live price of item %', NEW.price_id, NEW.item_id USING ERRCODE = 'check_violation';
                        END IF;
                        IF NEW.cycle = 'yearly' AND price_yearly IS NULL THEN
                            RAISE EXCEPTION 'billing: price % has no yearly figure', NEW.price_id USING ERRCODE = 'check_violation';
                        END IF;
                        -- in force by the database clock at this row, as the catalog decides it (2110: a
                        -- price is cancelled only while clock_timestamp() is before its start), not by the
                        -- start of this transaction: one that began before the price started and writes
                        -- after it agrees
                        IF price_in_force AND price_from > clock_timestamp() THEN
                            RAISE EXCEPTION 'billing: price % is not in force before %', NEW.price_id, price_from USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                END IF;

                IF TG_OP = 'INSERT' AND NEW.site_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM public.sites s WHERE s.id = NEW.site_id AND s.tenant_id = NEW.tenant_id
                ) THEN
                    RAISE EXCEPTION 'billing: website % does not belong to customer %', NEW.site_id, NEW.tenant_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;

            -- A set belongs to a plan subscription that is still running when it is born, and is born
            -- staged, next or current; the database records the transaction that wrote it (its lines go
            -- in only in that one). A staged set is an upgrade or add-on waiting on a checkout of the same
            -- subscription opened in the same transaction, and takes effect only once that checkout is
            -- paid. What a set holds never changes; its state moves only forward; it is never deleted
            -- (only with its subscription).
            CREATE FUNCTION public.billing_subscription_item_set_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                parent_kind text;
                parent_status text;
                checkout_subscription bigint;
                checkout_purpose text;
                checkout_status text;
                checkout_opened timestamptz;
                checkout_xact xid8;
                replaced_subscription bigint;
                replaced_state text;
                replaced_reason text;
                replaced_from timestamptz;
                replaced_xact xid8;
                replaced_at timestamptz;
                waiting_set bigint;
                due_set bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF EXISTS (SELECT 1 FROM public.subscriptions s WHERE s.id = OLD.subscription_id) THEN
                        RAISE EXCEPTION 'billing: set % stays with subscription %', OLD.id, OLD.subscription_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                -- the writer holds the subscription FOR UPDATE already; a status change waits for this
                -- write, or this write sees it
                SELECT s.kind, s.status INTO parent_kind, parent_status FROM public.subscriptions s
                WHERE s.id = NEW.subscription_id
                FOR SHARE;

                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.id, NEW.subscription_id, NEW.reason, NEW.checkout_id, NEW.replaces_set_id, NEW.ai_words, NEW.ai_images,
                        NEW.created_xact, NEW.created_at)
                        IS DISTINCT FROM (OLD.id, OLD.subscription_id, OLD.reason, OLD.checkout_id, OLD.replaces_set_id, OLD.ai_words, OLD.ai_images,
                        OLD.created_xact, OLD.created_at) THEN
                        RAISE EXCEPTION 'billing: set % keeps what it holds, why and when it was written', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.state = 'retired' AND (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
                        RAISE EXCEPTION 'billing: set % is retired for good', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.state IS DISTINCT FROM OLD.state AND NOT (
                        (OLD.state IN ('staged', 'next') AND NEW.state IN ('current', 'retired'))
                        OR (OLD.state = 'current' AND NEW.state = 'retired')
                    ) THEN
                        RAISE EXCEPTION 'billing: set % cannot move from % to %', OLD.id, OLD.state, NEW.state USING ERRCODE = 'check_violation';
                    END IF;
                    -- retired by this transaction, at its start, whatever the writer sent: a renewal names
                    -- only the set that leaves force in its own transaction (the INSERT branch below)
                    IF NEW.state = 'retired' AND OLD.state <> 'retired' THEN
                        NEW.retired_xact := pg_current_xact_id();
                        NEW.retired_at := now();
                    END IF;
                    -- the date a set came into force is written once, when it does
                    IF NEW.current_from IS DISTINCT FROM OLD.current_from AND NOT (OLD.state <> 'current' AND NEW.state = 'current') THEN
                        RAISE EXCEPTION 'billing: set % keeps the date it came into force', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.state = 'current' AND OLD.state <> 'current' THEN
                        IF parent_status NOT IN ('pending', 'active', 'past_due') THEN
                            RAISE EXCEPTION 'billing: subscription % has ended, set % does not come into force', NEW.subscription_id, OLD.id
                                USING ERRCODE = 'check_violation';
                        END IF;
                        IF OLD.state = 'staged' AND NOT EXISTS (
                            SELECT 1 FROM public.billing_checkouts c WHERE c.id = OLD.checkout_id AND c.status = 'paid'
                        ) THEN
                            RAISE EXCEPTION 'billing: set % comes into force only once checkout % is paid', OLD.id, OLD.checkout_id
                                USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    RETURN NEW;
                END IF;

                IF parent_kind IS DISTINCT FROM 'plan' OR parent_status NOT IN ('pending', 'active', 'past_due') THEN
                    RAISE EXCEPTION 'billing: subscription % is not a plan subscription that is still running', NEW.subscription_id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.state NOT IN ('staged', 'next', 'current') THEN
                    RAISE EXCEPTION 'billing: a set is born staged, next or current, not %', NEW.state USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.state <> 'current' AND NEW.current_from IS NOT NULL THEN
                    RAISE EXCEPTION 'billing: a % set is not in force yet', NEW.state USING ERRCODE = 'check_violation';
                END IF;
                -- written by this transaction, at its start, whatever the writer sent: a line goes in only
                -- in this transaction (the 2124 pattern of billing_checkouts.opened_xact: the id alone
                -- repeats after a restore, the start alone is shared by two transactions sent in one message)
                NEW.created_xact := pg_current_xact_id();
                NEW.created_at := now();
                -- an upgrade or an add-on waits for its payment; nothing else does
                IF (NEW.state = 'staged') <> (NEW.reason = 'upgrade') THEN
                    RAISE EXCEPTION 'billing: a set waits for a payment exactly when it is an upgrade (a % set is born %)', NEW.reason, NEW.state
                        USING ERRCODE = 'check_violation';
                END IF;
                -- a downgrade holds the next period, a renewal the period it opens
                IF (NEW.reason = 'downgrade' AND NEW.state <> 'next') OR (NEW.reason = 'renewal' AND NEW.state <> 'current') THEN
                    RAISE EXCEPTION 'billing: a % set is born %, not %', NEW.reason, CASE NEW.reason WHEN 'downgrade' THEN 'next' ELSE 'current' END, NEW.state
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.reason = 'new' AND parent_status <> 'pending' THEN
                    RAISE EXCEPTION 'billing: a new sale is for a subscription not yet paid, % is %', NEW.subscription_id, parent_status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.checkout_id IS NOT NULL THEN
                    SELECT c.subscription_id, c.purpose, c.status, c.created_at, c.opened_xact
                    INTO checkout_subscription, checkout_purpose, checkout_status, checkout_opened, checkout_xact
                    FROM public.billing_checkouts c WHERE c.id = NEW.checkout_id;
                    IF NOT FOUND OR checkout_subscription IS DISTINCT FROM NEW.subscription_id OR checkout_status <> 'open'
                        OR checkout_xact <> pg_current_xact_id() OR checkout_opened <> now() THEN
                        RAISE EXCEPTION 'billing: checkout % is not a checkout of subscription % opened in this transaction', NEW.checkout_id, NEW.subscription_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF (NEW.reason = 'new' AND checkout_purpose <> 'new')
                        OR (NEW.reason = 'upgrade' AND checkout_purpose NOT IN ('upgrade', 'addon')) THEN
                        RAISE EXCEPTION 'billing: a % set is not paid by a % checkout', NEW.reason, checkout_purpose USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF NEW.replaces_set_id IS NOT NULL THEN
                    SELECT r.subscription_id, r.state, r.reason, r.current_from, r.retired_xact, r.retired_at
                    INTO replaced_subscription, replaced_state, replaced_reason, replaced_from, replaced_xact, replaced_at
                    FROM public.subscription_item_sets r WHERE r.id = NEW.replaces_set_id;
                    IF NOT FOUND OR replaced_subscription <> NEW.subscription_id THEN
                        RAISE EXCEPTION 'billing: set % is not a set of subscription %', NEW.replaces_set_id, NEW.subscription_id USING ERRCODE = 'check_violation';
                    END IF;
                    -- a renewal takes over from the set that leaves force in this same transaction: the one
                    -- in force, or the next one, retired here (the UPDATE branch pins both marks). Never an
                    -- older set, which would undo a renewal since, nor an upgrade that was never paid, which
                    -- would bill what the customer did not buy. This transaction retired that row, so it
                    -- holds its lock already.
                    IF NEW.reason = 'renewal' AND (replaced_state <> 'retired' OR replaced_xact <> pg_current_xact_id() OR replaced_at <> now()
                        OR (replaced_reason = 'upgrade' AND replaced_from IS NULL)) THEN
                        RAISE EXCEPTION 'billing: a renewal replaces the set in force or the next set, retired in its own transaction, not set %', NEW.replaces_set_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                -- and it takes over from the one due to hold the period it opens: a downgrade still
                -- waiting is retired and named first; then, among the sets this transaction retired (an
                -- upgrade never paid aside), the one that was next if there is one, else the one that
                -- came into force last (a paid upgrade over the set it replaced). Naming an earlier one
                -- would bill again what a downgrade removed, or drop what an upgrade added.
                IF NEW.reason = 'renewal' THEN
                    SELECT n.id INTO waiting_set FROM public.subscription_item_sets n
                    WHERE n.subscription_id = NEW.subscription_id AND n.state = 'next';
                    IF FOUND THEN
                        RAISE EXCEPTION 'billing: a renewal of subscription % waits until its next set % is retired and named', NEW.subscription_id, waiting_set
                            USING ERRCODE = 'check_violation';
                    END IF;
                    SELECT r.id INTO due_set FROM public.subscription_item_sets r
                    WHERE r.subscription_id = NEW.subscription_id AND r.state = 'retired'
                        AND r.retired_xact = pg_current_xact_id() AND r.retired_at = now()
                        AND NOT (r.reason = 'upgrade' AND r.current_from IS NULL)
                    ORDER BY (r.current_from IS NULL) DESC, r.current_from DESC NULLS LAST, r.id DESC
                    LIMIT 1;
                    IF due_set IS DISTINCT FROM NEW.replaces_set_id THEN
                        RAISE EXCEPTION 'billing: a renewal replaces set %, the one due to hold the period it opens, not set %', due_set, NEW.replaces_set_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER subscription_item_sets_guard BEFORE INSERT OR UPDATE OR DELETE ON public.subscription_item_sets
                FOR EACH ROW EXECUTE FUNCTION public.billing_subscription_item_set_guard();

            -- A line of a set: a monthly website feature, under a plan subscription still running, added
            -- in the transaction that wrote its set, at its price row's unit price and tax; never changed,
            -- removed only with its set. Locks, in the writers' order: the subscription FOR SHARE, the
            -- feature FOR KEY SHARE, the price FOR SHARE (CancelScheduledPrice: the item FOR UPDATE, then
            -- the price), so a cancellation and this line run one after the other.
            CREATE OR REPLACE FUNCTION public.billing_subscription_item_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                parent_kind text;
                parent_status text;
                parent_item bigint;
                parent_next bigint;
                set_subscription bigint;
                set_state text;
                set_reason text;
                set_replaces bigint;
                set_created timestamptz;
                set_xact xid8;
                price_item bigint;
                price_from timestamptz;
                price_cancelled timestamptz;
                price_unit bigint;
                price_tax text;
                price_rate smallint;
                price_apply text;
                held_price bigint;
                held_from timestamptz;
                held_qty smallint;
                held_discount bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'billing: item % of a subscription is never changed, a change is a new set', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    -- only with its set: the set's CASCADE, or the subscription's (then gone already)
                    IF EXISTS (
                        SELECT 1 FROM public.subscription_item_sets st
                        JOIN public.subscriptions s ON s.id = st.subscription_id
                        WHERE st.id = OLD.set_id
                    ) THEN
                        RAISE EXCEPTION 'billing: item % stays with set %', OLD.id, OLD.set_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                SELECT s.kind, s.status, s.item_id, s.next_item_id INTO parent_kind, parent_status, parent_item, parent_next
                FROM public.subscriptions s WHERE s.id = NEW.subscription_id
                FOR SHARE;
                IF parent_kind IS DISTINCT FROM 'plan' OR parent_status IN ('cancelled', 'expired') THEN
                    RAISE EXCEPTION 'billing: subscription % is not a plan subscription that is still running', NEW.subscription_id USING ERRCODE = 'check_violation';
                END IF;

                -- no lock: only the transaction that wrote the set, which no other one sees yet, gets past
                -- the check below (the set guard set created_xact and created_at, and keeps both)
                SELECT st.subscription_id, st.state, st.reason, st.replaces_set_id, st.created_at, st.created_xact
                INTO set_subscription, set_state, set_reason, set_replaces, set_created, set_xact
                FROM public.subscription_item_sets st WHERE st.id = NEW.set_id;
                IF NOT FOUND OR set_subscription <> NEW.subscription_id THEN
                    RAISE EXCEPTION 'billing: set % is not a set of subscription %', NEW.set_id, NEW.subscription_id USING ERRCODE = 'check_violation';
                END IF;
                IF set_xact <> pg_current_xact_id() OR set_created <> now() THEN
                    RAISE EXCEPTION 'billing: set % was written by an earlier transaction, its items are fixed', NEW.set_id USING ERRCODE = 'check_violation';
                END IF;
                IF set_state = 'retired' THEN
                    RAISE EXCEPTION 'billing: set % is retired, its items are fixed', NEW.set_id USING ERRCODE = 'check_violation';
                END IF;
                -- a set in force is the custom plan's, a next set the custom plan's at the next period; a
                -- staged set may wait under a ready plan (the upgrade moves the subscription to the custom plan)
                IF set_state = 'current' AND NOT EXISTS (
                    SELECT 1 FROM public.billing_items i WHERE i.id = parent_item AND i.is_composition
                ) THEN
                    RAISE EXCEPTION 'billing: subscription % is not on the custom plan, set % holds nothing in force', NEW.subscription_id, NEW.set_id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF set_state = 'next' AND NOT EXISTS (
                    SELECT 1 FROM public.billing_items i WHERE i.id = parent_next AND i.is_composition
                ) THEN
                    RAISE EXCEPTION 'billing: subscription % does not move to the custom plan, set % holds nothing next', NEW.subscription_id, NEW.set_id
                        USING ERRCODE = 'check_violation';
                END IF;

                PERFORM 1 FROM public.billing_items i
                WHERE i.id = NEW.feature_item_id AND i.kind = 'feature' AND i.scope = 'site' AND i.recurrence = 'monthly'
                FOR KEY SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: item % is not a monthly website feature', NEW.feature_item_id USING ERRCODE = 'check_violation';
                END IF;
                SELECT p.item_id, p.effective_from, p.cancelled_at, p.price_vnd, p.tax_code, p.vat_rate_bp, p.apply_to
                INTO price_item, price_from, price_cancelled, price_unit, price_tax, price_rate, price_apply
                FROM public.billing_item_prices p WHERE p.id = NEW.price_id
                FOR SHARE;
                IF NOT FOUND OR price_item <> NEW.feature_item_id OR price_cancelled IS NOT NULL THEN
                    RAISE EXCEPTION 'billing: price % is not a live price of item %', NEW.price_id, NEW.feature_item_id USING ERRCODE = 'check_violation';
                END IF;
                -- in force by the database clock at this row, as the catalog decides it
                IF price_from > clock_timestamp() THEN
                    RAISE EXCEPTION 'billing: price % is not in force before %', NEW.price_id, price_from USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.unit_price_vnd <> price_unit THEN
                    RAISE EXCEPTION 'billing: a unit of price % costs %, not %', NEW.price_id, price_unit, NEW.unit_price_vnd USING ERRCODE = 'check_violation';
                END IF;
                IF (NEW.tax_code, NEW.vat_rate_bp) IS DISTINCT FROM (price_tax, price_rate) THEN
                    RAISE EXCEPTION 'billing: an item of price % is taxed as that price (%, % bp), not (%, % bp)',
                        NEW.price_id, price_tax, price_rate, NEW.tax_code, NEW.vat_rate_bp USING ERRCODE = 'check_violation';
                END IF;

                -- a renewal priced again keeps the feature, the quantity and the discount (capped at the new
                -- amount) of the set it replaces, and its price row unless a newer row of the feature meant
                -- for renewals is in force: no rise without the notice a renewal row goes through
                IF set_reason = 'renewal' THEN
                    SELECT l.price_id, p.effective_from, l.qty, l.discount_vnd INTO held_price, held_from, held_qty, held_discount
                    FROM public.subscription_items l JOIN public.billing_item_prices p ON p.id = l.price_id
                    WHERE l.set_id = set_replaces AND l.feature_item_id = NEW.feature_item_id;
                    IF NOT FOUND OR held_qty <> NEW.qty THEN
                        RAISE EXCEPTION 'billing: a renewal keeps item % at the quantity set % holds', NEW.feature_item_id, set_replaces USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.discount_vnd <> least(held_discount, NEW.unit_price_vnd * NEW.qty) THEN
                        RAISE EXCEPTION 'billing: a renewal keeps the discount % of item %, capped at its amount', held_discount, NEW.feature_item_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.price_id <> held_price AND NOT (price_apply = 'renewal' AND (price_from, NEW.price_id) > (held_from, held_price)) THEN
                        RAISE EXCEPTION 'billing: a renewal keeps price % or moves to a newer price for renewals, not %', held_price, NEW.price_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END
            $fn$;

            -- Checked at commit (and at SET CONSTRAINTS … IMMEDIATE), for the subscription a row belongs to.
            CREATE FUNCTION public.billing_subscription_sets_complete() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                target bigint;
                parent_status text;
                parent_item bigint;
                parent_next bigint;
                bad_set bigint;
                on_composition boolean;
                next_composition boolean;
            BEGIN
                IF TG_TABLE_NAME = 'subscriptions' THEN
                    target := NEW.id;
                ELSIF TG_TABLE_NAME = 'billing_checkouts' THEN
                    SELECT st.subscription_id INTO target FROM public.subscription_item_sets st WHERE st.checkout_id = NEW.id;
                    IF NOT FOUND THEN
                        RETURN NULL;
                    END IF;
                ELSE
                    target := NEW.subscription_id;
                END IF;

                SELECT s.status, s.item_id, s.next_item_id INTO parent_status, parent_item, parent_next
                FROM public.subscriptions s WHERE s.id = target;
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;

                SELECT st.id INTO bad_set FROM public.subscription_item_sets st
                WHERE st.subscription_id = target AND st.state <> 'retired'
                    AND NOT EXISTS (SELECT 1 FROM public.subscription_items l WHERE l.set_id = st.id)
                LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'billing: set % of subscription % holds no feature', bad_set, target USING ERRCODE = 'check_violation';
                END IF;
                SELECT st.id INTO bad_set FROM public.subscription_item_sets st
                JOIN public.billing_checkouts c ON c.id = st.checkout_id
                WHERE st.subscription_id = target AND st.state = 'staged' AND c.status NOT IN ('open', 'expired')
                LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'billing: set % waits on a checkout that is no longer to be paid, it takes effect or is retired', bad_set
                        USING ERRCODE = 'check_violation';
                END IF;
                -- a renewal holds every feature of the set it replaces (each line of it keeps one of them,
                -- the line guard): a feature is dropped by a downgrade, never on the way through a renewal.
                -- Lines go in only in the transaction that wrote their set, so only its sets are read.
                SELECT st.id INTO bad_set FROM public.subscription_item_sets st
                WHERE st.subscription_id = target AND st.reason = 'renewal' AND st.created_xact = pg_current_xact_id()
                    AND EXISTS (
                        SELECT 1 FROM public.subscription_items o
                        WHERE o.set_id = st.replaces_set_id
                            AND NOT EXISTS (SELECT 1 FROM public.subscription_items l WHERE l.set_id = st.id AND l.feature_item_id = o.feature_item_id)
                    )
                LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'billing: renewal set % drops a feature the set it replaces holds', bad_set USING ERRCODE = 'check_violation';
                END IF;

                IF parent_status NOT IN ('pending', 'active', 'past_due') THEN
                    RETURN NULL;
                END IF;
                SELECT i.is_composition INTO on_composition FROM public.billing_items i WHERE i.id = parent_item;
                IF on_composition <> EXISTS (
                    SELECT 1 FROM public.subscription_item_sets st WHERE st.subscription_id = target AND st.state = 'current'
                ) THEN
                    RAISE EXCEPTION 'billing: subscription % holds a set in force exactly when it is on the custom plan', target USING ERRCODE = 'check_violation';
                END IF;
                next_composition := parent_next IS NOT NULL AND EXISTS (
                    SELECT 1 FROM public.billing_items i WHERE i.id = parent_next AND i.is_composition
                );
                IF next_composition <> EXISTS (
                    SELECT 1 FROM public.subscription_item_sets st WHERE st.subscription_id = target AND st.state = 'next'
                ) THEN
                    RAISE EXCEPTION 'billing: subscription % holds a next set exactly when it moves to the custom plan', target USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $fn$;
            CREATE CONSTRAINT TRIGGER subscription_item_sets_complete AFTER INSERT OR UPDATE ON public.subscription_item_sets
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.billing_subscription_sets_complete();
            CREATE CONSTRAINT TRIGGER subscription_items_complete AFTER INSERT ON public.subscription_items
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.billing_subscription_sets_complete();
            CREATE CONSTRAINT TRIGGER subscriptions_sets_complete AFTER INSERT OR UPDATE OF status, item_id, next_item_id ON public.subscriptions
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.kind = 'plan')
                EXECUTE FUNCTION public.billing_subscription_sets_complete();
            CREATE CONSTRAINT TRIGGER billing_checkouts_sets_complete AFTER UPDATE OF status ON public.billing_checkouts
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.purpose IN ('new', 'upgrade', 'addon') AND NEW.status IS DISTINCT FROM OLD.status)
                EXECUTE FUNCTION public.billing_subscription_sets_complete();

            -- 2122's guard, with the lines of the sets a running subscription holds: the same message
            CREATE OR REPLACE FUNCTION public.billing_held_price_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM public.subscriptions s
                    WHERE s.item_id = OLD.item_id AND s.price_id = OLD.id AND s.status IN ('pending', 'active', 'past_due')
                ) OR EXISTS (
                    SELECT 1 FROM public.subscription_items l
                    JOIN public.subscription_item_sets st ON st.id = l.set_id
                    JOIN public.subscriptions s ON s.id = st.subscription_id
                    WHERE l.price_id = OLD.id AND st.state <> 'retired' AND s.status IN ('pending', 'active', 'past_due')
                ) THEN
                    RAISE EXCEPTION 'billing: price % is held by a running subscription', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM public.billing_checkout_lines l
                    JOIN public.billing_checkouts c ON c.id = l.checkout_id
                    WHERE l.price_id = OLD.id AND c.status IN ('open', 'expired', 'paid')
                ) THEN
                    RAISE EXCEPTION 'billing: price % is held by a checkout', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;

            -- 2126's guard, with whether an item is the custom plan kept for good
            CREATE OR REPLACE FUNCTION public.billing_item_identity_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF (NEW.code::text, NEW.kind, NEW.plan_id, NEW.book, NEW.units, NEW.recurrence, NEW.valid_months, NEW.scope, NEW.parent_item_id)
                    IS DISTINCT FROM (OLD.code::text, OLD.kind, OLD.plan_id, OLD.book, OLD.units, OLD.recurrence, OLD.valid_months, OLD.scope, OLD.parent_item_id) THEN
                    RAISE EXCEPTION 'billing: item % keeps its code, kind, plan, book, units, recurrence, term, scope and parent', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.is_composition IS DISTINCT FROM OLD.is_composition THEN
                    RAISE EXCEPTION 'billing: item % keeps whether it is the custom plan', OLD.id USING ERRCODE = 'check_violation';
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

            REVOKE ALL ON public.subscription_item_sets FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.subscription_item_sets FROM app_user;
                    GRANT SELECT, INSERT ON public.subscription_item_sets TO app_user;
                    GRANT UPDATE (state, current_from, retired_at, updated_at) ON public.subscription_item_sets TO app_user;
                    -- a line is never changed and goes only with its set
                    REVOKE UPDATE (qty, updated_at), DELETE ON public.subscription_items FROM app_user;
                END IF;
            END
            $do$;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            LOCK TABLE public.billing_items IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.billing_item_prices IN SHARE ROW EXCLUSIVE MODE;
            LOCK TABLE public.subscriptions IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.billing_checkouts IN SHARE ROW EXCLUSIVE MODE;
            LOCK TABLE public.subscription_items IN ACCESS EXCLUSIVE MODE;
            -- what the custom plan's check below reads: nothing names that plan between the check and the delete
            LOCK TABLE public.tenants IN SHARE ROW EXCLUSIVE MODE;
            LOCK TABLE public.plan_features IN SHARE ROW EXCLUSIVE MODE;
            LOCK TABLE public.ai_plan_economics IN SHARE ROW EXCLUSIVE MODE;
            LOCK TABLE public.ai_task_routes IN SHARE ROW EXCLUSIVE MODE;

            DROP TRIGGER IF EXISTS billing_checkouts_sets_complete ON public.billing_checkouts;
            DROP TRIGGER IF EXISTS subscriptions_sets_complete ON public.subscriptions;
            DROP TRIGGER IF EXISTS subscription_items_complete ON public.subscription_items;
            DROP TRIGGER IF EXISTS billing_item_prices_composition_guard ON public.billing_item_prices;

            -- the bodies 2124 (subscriptions), 2121 (their items), 2122 (held prices) and 2126 (catalog
            -- items) wrote
            CREATE OR REPLACE FUNCTION public.billing_subscription_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                item_kind text;
                item_scope text;
                item_recurrence text;
                price_item bigint;
                price_from timestamptz;
                price_cancelled timestamptz;
                price_yearly smallint;
                price_in_force boolean;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.id, NEW.ulid, NEW.tenant_id, NEW.site_id, NEW.kind, NEW.created_at)
                        IS DISTINCT FROM (OLD.id, OLD.ulid, OLD.tenant_id, OLD.site_id, OLD.kind, OLD.created_at) THEN
                        RAISE EXCEPTION 'billing: subscription % keeps its id, reference, customer, website, kind and start', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.status IN ('cancelled', 'expired') AND (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
                        RAISE EXCEPTION 'billing: subscription % is % for good', OLD.id, OLD.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'pending' AND NEW.status IN ('active', 'cancelled', 'expired'))
                        OR (OLD.status = 'active' AND NEW.status IN ('past_due', 'cancelled', 'expired'))
                        OR (OLD.status = 'past_due' AND NEW.status IN ('active', 'cancelled', 'expired'))
                    ) THEN
                        RAISE EXCEPTION 'billing: subscription % cannot move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.current_period_start IS NOT NULL AND (NEW.current_period_start IS NULL OR NEW.current_period_end IS NULL) THEN
                        RAISE EXCEPTION 'billing: subscription % keeps the period it has', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                IF TG_OP = 'INSERT' OR (NEW.item_id, NEW.next_item_id) IS DISTINCT FROM (OLD.item_id, OLD.next_item_id) THEN
                    SELECT i.kind, i.scope, i.recurrence INTO item_kind, item_scope, item_recurrence
                    FROM public.billing_items i WHERE i.id = NEW.item_id;
                    IF NOT FOUND OR item_recurrence <> 'monthly' OR item_kind <> NEW.kind THEN
                        RAISE EXCEPTION 'billing: subscription item % is not a monthly % item', NEW.item_id, NEW.kind USING ERRCODE = 'check_violation';
                    END IF;
                    IF (item_scope = 'account') <> (NEW.site_id IS NULL) THEN
                        RAISE EXCEPTION 'billing: item % is sold per %, the subscription must name a website exactly then', NEW.item_id, item_scope USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.next_item_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM public.billing_items n
                        WHERE n.id = NEW.next_item_id AND n.kind = NEW.kind AND n.scope = item_scope AND n.recurrence = 'monthly'
                    ) THEN
                        RAISE EXCEPTION 'billing: next item % is not a monthly % item sold per %', NEW.next_item_id, NEW.kind, item_scope USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                -- a subscription is on a price already in force when it is born in any state but pending
                -- (running, cancelled or expired alike), moves into active, or changes its price while
                -- active or past due. Only a pending one may wait on a scheduled price; the next period's
                -- price is read when the period ends, never set ahead.
                IF TG_OP = 'INSERT' THEN
                    price_in_force := NEW.status <> 'pending';
                ELSE
                    price_in_force := (NEW.status = 'active' AND OLD.status <> 'active')
                        OR (NEW.status IN ('active', 'past_due') AND NEW.price_id IS DISTINCT FROM OLD.price_id);
                END IF;

                -- the item row, then the price row, are locked in the order the catalog's writers take
                -- them (an item first, then its prices), so a cancellation of the price and this write wait
                -- for each other one after the other, never in a circle; this write then sees the outcome
                IF TG_OP = 'INSERT' OR (NEW.item_id, NEW.price_id, NEW.cycle) IS DISTINCT FROM (OLD.item_id, OLD.price_id, OLD.cycle)
                    OR price_in_force THEN
                    PERFORM 1 FROM public.billing_items i WHERE i.id = NEW.item_id FOR KEY SHARE;
                    SELECT p.item_id, p.effective_from, p.cancelled_at, p.yearly_months
                    INTO price_item, price_from, price_cancelled, price_yearly
                    FROM public.billing_item_prices p WHERE p.id = NEW.price_id
                    FOR SHARE;
                    IF NOT FOUND OR price_item <> NEW.item_id OR price_cancelled IS NOT NULL THEN
                        RAISE EXCEPTION 'billing: price % is not a live price of item %', NEW.price_id, NEW.item_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.cycle = 'yearly' AND price_yearly IS NULL THEN
                        RAISE EXCEPTION 'billing: price % has no yearly figure', NEW.price_id USING ERRCODE = 'check_violation';
                    END IF;
                    -- in force by the database clock at this row, as the catalog decides it (2110: a price
                    -- is cancelled only while clock_timestamp() is before its start), not by the start of
                    -- this transaction: one that began before the price started and writes after it agrees
                    IF price_in_force AND price_from > clock_timestamp() THEN
                        RAISE EXCEPTION 'billing: price % is not in force before %', NEW.price_id, price_from USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                IF TG_OP = 'INSERT' AND NEW.site_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM public.sites s WHERE s.id = NEW.site_id AND s.tenant_id = NEW.tenant_id
                ) THEN
                    RAISE EXCEPTION 'billing: website % does not belong to customer %', NEW.site_id, NEW.tenant_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;

            CREATE OR REPLACE FUNCTION public.billing_subscription_item_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                parent_kind text;
                parent_status text;
            BEGIN
                IF TG_OP = 'UPDATE' AND (NEW.id, NEW.subscription_id, NEW.feature_item_id, NEW.created_at)
                    IS DISTINCT FROM (OLD.id, OLD.subscription_id, OLD.feature_item_id, OLD.created_at) THEN
                    RAISE EXCEPTION 'billing: item % keeps its subscription and feature', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                SELECT s.kind, s.status INTO parent_kind, parent_status FROM public.subscriptions s
                WHERE s.id = CASE WHEN TG_OP = 'DELETE' THEN OLD.subscription_id ELSE NEW.subscription_id END
                FOR SHARE;
                IF TG_OP = 'DELETE' THEN
                    IF parent_status IN ('cancelled', 'expired') THEN
                        RAISE EXCEPTION 'billing: subscription % has ended, its items stay as they were', OLD.subscription_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF parent_kind IS DISTINCT FROM 'plan' OR parent_status IN ('cancelled', 'expired') THEN
                    RAISE EXCEPTION 'billing: subscription % is not a plan subscription that is still running', NEW.subscription_id USING ERRCODE = 'check_violation';
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM public.billing_items i
                    WHERE i.id = NEW.feature_item_id AND i.kind = 'feature' AND i.scope = 'site' AND i.recurrence = 'monthly'
                ) THEN
                    RAISE EXCEPTION 'billing: item % is not a monthly website feature', NEW.feature_item_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;

            CREATE OR REPLACE FUNCTION public.billing_held_price_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM public.subscriptions s
                    WHERE s.item_id = OLD.item_id AND s.price_id = OLD.id AND s.status IN ('pending', 'active', 'past_due')
                ) THEN
                    RAISE EXCEPTION 'billing: price % is held by a running subscription', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM public.billing_checkout_lines l
                    JOIN public.billing_checkouts c ON c.id = l.checkout_id
                    WHERE l.price_id = OLD.id AND c.status IN ('open', 'expired', 'paid')
                ) THEN
                    RAISE EXCEPTION 'billing: price % is held by a checkout', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;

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

            -- the next migrations' indexes and UNIQUE, if they ran without their down()
            DROP INDEX IF EXISTS public.subscription_items_subscription_index;
            ALTER TABLE public.subscription_items
                DROP COLUMN IF EXISTS set_id,
                DROP COLUMN IF EXISTS price_id,
                DROP COLUMN IF EXISTS unit_price_vnd,
                DROP COLUMN IF EXISTS discount_vnd,
                DROP COLUMN IF EXISTS net_vnd,
                DROP COLUMN IF EXISTS tax_code,
                DROP COLUMN IF EXISTS vat_rate_bp;
            DO $do$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_constraint WHERE conrelid = 'public.subscription_items'::regclass AND conname = 'subscription_items_unique'
                ) THEN
                    ALTER TABLE public.subscription_items ADD CONSTRAINT subscription_items_unique UNIQUE (subscription_id, feature_item_id);
                END IF;
            END
            $do$;

            DROP TABLE IF EXISTS public.subscription_item_sets;
            DROP FUNCTION IF EXISTS public.billing_subscription_sets_complete(), public.billing_subscription_item_set_guard(),
                public.billing_item_price_composition_guard();

            ALTER TABLE public.subscriptions ALTER COLUMN price_id SET NOT NULL;

            -- the custom plan goes with the flag that makes it one: left behind, it would be a plain plan
            -- holding the key and code addIfMissing (the seeder, the one-off) adds it under. Its names and counter go
            -- with it (CASCADE); anything else that names it stops the rollback: a website (RESTRICT), or a
            -- customer or AI setting that would be emptied or removed silently (checked here)
            DO $do$
            DECLARE
                marker_item bigint;
                marker_plan bigint;
            BEGIN
                SELECT i.id, i.plan_id INTO marker_item, marker_plan FROM public.billing_items i WHERE i.is_composition;
                IF NOT FOUND THEN
                    RETURN;
                END IF;
                IF EXISTS (SELECT 1 FROM public.tenants t WHERE t.plan_id = marker_plan)
                    OR EXISTS (SELECT 1 FROM public.ai_plan_economics e WHERE e.plan_id = marker_plan)
                    OR EXISTS (SELECT 1 FROM public.ai_task_routes r WHERE r.plan_id = marker_plan)
                    OR EXISTS (SELECT 1 FROM public.plan_features f WHERE f.plan_id = marker_plan) THEN
                    RAISE EXCEPTION 'billing: plan % (the custom plan) is in use, it is not rolled back', marker_plan USING ERRCODE = 'check_violation';
                END IF;
                DELETE FROM public.billing_items WHERE id = marker_item;
                DELETE FROM public.plans WHERE id = marker_plan;
            END
            $do$;

            DROP INDEX IF EXISTS public.billing_items_one_composition;
            ALTER TABLE public.billing_items DROP COLUMN IF EXISTS is_composition;

            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    GRANT DELETE ON public.subscription_items TO app_user;
                    GRANT UPDATE (qty, updated_at) ON public.subscription_items TO app_user;
                END IF;
            END
            $do$;
            SQL);
    }
};
