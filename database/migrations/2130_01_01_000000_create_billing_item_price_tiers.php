<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Unit prices by tier (billing-pricing-spec §13.11–13.12; the decision on issue #1312): a price row may
 * carry tiers, each the unit price from a unit on, so one row says «199 000 ₫ the first language, 149 000 ₫
 * each one after it» or «0 ₫ to 100 items, 3 000 ₫ from 101, 2 000 ₫ from 1 001, by quote from 5 001».
 *
 *  - billing_item_price_tiers (new; platform-wide like the rest of the catalog: no site_id, no RLS):
 *    (price_id, from_unit ≥ 2, unit_price_vnd ≥ 0, NULL = quoted by hand from that unit on). A tier is in
 *    force exactly when its price row is: it has no date, no cancel and no change of its own. Its guard
 *    lets one in only in the transaction that wrote its price row, while that row is neither cancelled nor
 *    notified; only on a feature or a service (a plan, an AI pack and the custom plan have no tiers); a
 *    tier quoted by hand only on a service, and only as the last one; a feature's tier never above its
 *    row's unit price (a feature line is billed at the row's unit price, less what the tiers take off);
 *    at most 8 tiers a row. No order is forced on the prices: a schedule may get dearer from a unit on.
 *    app_user may read and add tiers, never change or remove one; the guard refuses that to every role.
 *  - billing_item_prices.created_xact (new, NULL on every older row, so no rewrite): the transaction that
 *    wrote the row, set by its own trigger whatever the writer sent (the 2124 pattern of
 *    billing_checkouts.opened_xact). The row's xmin is no such mark: a savepoint writes its own id there,
 *    and cancelling or notifying the row rewrites it. The tier guard compares it and the row's created_at
 *    (the id alone repeats after a cluster is restored from a dump).
 *  - billing_tier_amount(price row, quantity): what that many units cost at the row's tiers, each unit at
 *    the price of its own band (the row's unit price below the first tier). Refused (check_violation) when
 *    the quantity reaches a tier quoted by hand. Its twin in PHP is Billing\Support\PriceTiers.
 *  - tier_saving_vnd (new, 0 by default) on subscription_items and billing_checkout_lines: the part of the
 *    line's discount the tiers take off, unit × quantity less the tiered amount. discount_vnd still holds
 *    it, so net = unit × quantity − discount is unchanged; CHECK 0 ≤ tier_saving_vnd ≤ discount_vnd.
 *  - billing_subscription_item_guard (2127's body, replaced): a line's tier saving is its price row's,
 *    worked out from its quantity. A renewal line keeps the discount other than the tiers' of the line it
 *    replaces, capped at its new tiered amount, and adds the tiers' part of its own price row: a price
 *    change of the first unit or of a tier then reaches the next period exactly.
 *  - billing_checkout_line_guard (2124's body, replaced): a line with a tier saving is at its price row's
 *    unit price and saves exactly what the tiers take off; a line billed at one band's price has none.
 *
 * Every billing writer runs at READ COMMITTED (the default; 2127's header): the guards read the rows they
 * check as they are when the statement runs.
 *
 * Locks, in this order (one transaction, lock_timeout 5 s in up() and down()): billing_item_prices ACCESS
 * EXCLUSIVE (the column and its trigger), billing_checkout_lines ACCESS EXCLUSIVE (the column), then
 * subscription_items ACCESS EXCLUSIVE (the column), the order of 2127 and of the writers (a checkout's
 * lines, then its set's lines). Taken at the top by LOCK TABLE. Replacing a function takes no table lock.
 * The new CHECKs read every row of the two line tables once, under that lock (each holds a few rows a
 * customer). Columns are added to three existing tables: PgBouncer keeps plans that no longer fit
 * `select *` on them until it restarts (the release's PgBouncer step, no PGB_SKIP). The new table's only
 * index is its primary key, which leads with price_id and so serves the foreign key.
 *
 * down() puts back, word for word, the bodies 2127 (the subscription line guard) and 2124 (the checkout
 * line guard) wrote, then drops the table, the function, the columns and the trigger. It fails while a
 * line has a tier saving, so it is for a release that sold nothing at a tier.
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
            LOCK TABLE public.billing_item_prices IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.billing_checkout_lines IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.subscription_items IN ACCESS EXCLUSIVE MODE;

            ALTER TABLE public.billing_item_prices ADD COLUMN created_xact xid8;

            -- the transaction that writes a price row, whatever the writer sent
            CREATE FUNCTION public.billing_item_price_xact() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                NEW.created_xact := pg_current_xact_id();
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_item_prices_xact BEFORE INSERT ON public.billing_item_prices
                FOR EACH ROW EXECUTE FUNCTION public.billing_item_price_xact();

            CREATE TABLE public.billing_item_price_tiers (
                price_id bigint NOT NULL REFERENCES public.billing_item_prices (id) ON DELETE RESTRICT,
                from_unit integer NOT NULL,
                unit_price_vnd bigint,
                CONSTRAINT billing_item_price_tiers_pkey PRIMARY KEY (price_id, from_unit),
                CONSTRAINT billing_item_price_tiers_from_check CHECK (from_unit >= 2),
                CONSTRAINT billing_item_price_tiers_price_check CHECK (unit_price_vnd >= 0)
            );

            -- A tier goes in with its price row, in the transaction that wrote it, and stays as it is.
            CREATE FUNCTION public.billing_item_price_tier_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                price_item bigint;
                price_unit bigint;
                price_xact xid8;
                price_created timestamptz;
                price_cancelled timestamptz;
                price_notified timestamptz;
                item_kind text;
                tier_count integer;
                top_from integer;
                quote_from integer;
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'billing: a tier of price % is never changed or removed, a new price row carries new tiers', OLD.price_id
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT p.item_id, p.price_vnd, p.created_xact, p.created_at, p.cancelled_at, p.notified_at
                INTO price_item, price_unit, price_xact, price_created, price_cancelled, price_notified
                FROM public.billing_item_prices p WHERE p.id = NEW.price_id;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: price % does not exist', NEW.price_id USING ERRCODE = 'foreign_key_violation';
                END IF;
                -- only in the transaction that wrote the row, savepoints included (no other one sees it yet)
                IF price_xact IS DISTINCT FROM pg_current_xact_id() OR price_created <> now() THEN
                    RAISE EXCEPTION 'billing: price % was written by an earlier transaction, its tiers are fixed', NEW.price_id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF price_cancelled IS NOT NULL OR price_notified IS NOT NULL THEN
                    RAISE EXCEPTION 'billing: price % is cancelled or its customers told already, its tiers are fixed', NEW.price_id
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT i.kind INTO item_kind FROM public.billing_items i WHERE i.id = price_item;
                IF item_kind IS DISTINCT FROM 'feature' AND item_kind IS DISTINCT FROM 'service' THEN
                    RAISE EXCEPTION 'billing: only a feature or a service is priced by tier, not item % (%)', price_item, item_kind
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.unit_price_vnd IS NULL AND item_kind <> 'service' THEN
                    RAISE EXCEPTION 'billing: only a service is quoted by hand from a unit on, not item %', price_item USING ERRCODE = 'check_violation';
                END IF;
                IF item_kind = 'feature' AND NEW.unit_price_vnd > price_unit THEN
                    RAISE EXCEPTION 'billing: a tier of feature % costs at most its price row''s unit, %, not %', price_item, price_unit, NEW.unit_price_vnd
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT count(*), max(t.from_unit), min(t.from_unit) FILTER (WHERE t.unit_price_vnd IS NULL)
                INTO tier_count, top_from, quote_from
                FROM public.billing_item_price_tiers t WHERE t.price_id = NEW.price_id;
                IF tier_count >= 8 THEN
                    RAISE EXCEPTION 'billing: price % has 8 tiers, the most a price has', NEW.price_id USING ERRCODE = 'check_violation';
                END IF;
                IF quote_from IS NOT NULL AND NEW.from_unit > quote_from THEN
                    RAISE EXCEPTION 'billing: price % is quoted by hand from unit %, no tier comes after it', NEW.price_id, quote_from
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.unit_price_vnd IS NULL AND top_from > NEW.from_unit THEN
                    RAISE EXCEPTION 'billing: a tier quoted by hand is the last of price %, after unit %', NEW.price_id, top_from
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_item_price_tiers_guard BEFORE INSERT OR UPDATE OR DELETE ON public.billing_item_price_tiers
                FOR EACH ROW EXECUTE FUNCTION public.billing_item_price_tier_guard();

            REVOKE ALL ON public.billing_item_price_tiers FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.billing_item_price_tiers FROM app_user;
                    GRANT SELECT, INSERT ON public.billing_item_price_tiers TO app_user;
                END IF;
            END
            $do$;

            -- What $2 units cost at price row $1: each unit at the price of its band, the row's unit price
            -- below the first tier. Refused when the quantity reaches a tier quoted by hand.
            CREATE FUNCTION public.billing_tier_amount(price_row bigint, qty integer) RETURNS bigint
                LANGUAGE plpgsql STABLE SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                band_price bigint;
                band_from integer := 1;
                total bigint := 0;
                tier record;
            BEGIN
                IF qty IS NULL OR qty < 0 THEN
                    RAISE EXCEPTION 'billing: % units are not a quantity', qty USING ERRCODE = 'check_violation';
                END IF;
                SELECT p.price_vnd INTO band_price FROM public.billing_item_prices p WHERE p.id = price_row;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: price % does not exist', price_row USING ERRCODE = 'check_violation';
                END IF;
                FOR tier IN
                    SELECT t.from_unit, t.unit_price_vnd FROM public.billing_item_price_tiers t
                    WHERE t.price_id = price_row AND t.from_unit <= qty ORDER BY t.from_unit
                LOOP
                    total := total + band_price * (tier.from_unit - band_from);
                    IF tier.unit_price_vnd IS NULL THEN
                        RAISE EXCEPTION 'billing: price % is quoted by hand from unit %', price_row, tier.from_unit USING ERRCODE = 'check_violation';
                    END IF;
                    band_price := tier.unit_price_vnd;
                    band_from := tier.from_unit;
                END LOOP;
                RETURN total + band_price * (qty - band_from + 1);
            END
            $fn$;

            ALTER TABLE public.subscription_items ADD COLUMN tier_saving_vnd bigint NOT NULL DEFAULT 0,
                ADD CONSTRAINT subscription_items_tier_saving_check CHECK (tier_saving_vnd >= 0 AND tier_saving_vnd <= discount_vnd);
            ALTER TABLE public.billing_checkout_lines ADD COLUMN tier_saving_vnd bigint NOT NULL DEFAULT 0,
                ADD CONSTRAINT billing_checkout_lines_tier_saving_check CHECK (tier_saving_vnd >= 0 AND tier_saving_vnd <= discount_vnd);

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
                held_tier_saving bigint;
                tiered bigint;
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
                -- of the discount, what the price row's tiers take off: unit × quantity less the tiered amount
                -- (0 for a price with no tiers, or a quantity below its first tier)
                tiered := public.billing_tier_amount(NEW.price_id, NEW.qty);
                IF NEW.tier_saving_vnd <> NEW.unit_price_vnd * NEW.qty - tiered THEN
                    RAISE EXCEPTION 'billing: the tiers of price % take % off % units, not %', NEW.price_id, NEW.unit_price_vnd * NEW.qty - tiered, NEW.qty, NEW.tier_saving_vnd
                        USING ERRCODE = 'check_violation';
                END IF;

                -- a renewal priced again keeps the feature, the quantity and the discount other than the tiers'
                -- (capped at the new tiered amount) of the set it replaces, the tiers' part worked out again from
                -- the price row it is held at; and its price row unless a newer row of the feature meant for
                -- renewals is in force: no rise without the notice a renewal row goes through
                IF set_reason = 'renewal' THEN
                    SELECT l.price_id, p.effective_from, l.qty, l.discount_vnd, l.tier_saving_vnd INTO held_price, held_from, held_qty, held_discount, held_tier_saving
                    FROM public.subscription_items l JOIN public.billing_item_prices p ON p.id = l.price_id
                    WHERE l.set_id = set_replaces AND l.feature_item_id = NEW.feature_item_id;
                    IF NOT FOUND OR held_qty <> NEW.qty THEN
                        RAISE EXCEPTION 'billing: a renewal keeps item % at the quantity set % holds', NEW.feature_item_id, set_replaces USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.discount_vnd <> least(held_discount - held_tier_saving, tiered) + NEW.tier_saving_vnd THEN
                        RAISE EXCEPTION 'billing: a renewal keeps the discount % of item %, capped at its amount', held_discount - held_tier_saving, NEW.feature_item_id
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

            -- 2124's guard, with the tiers' part of a line's discount.
            CREATE OR REPLACE FUNCTION public.billing_checkout_line_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                price_item bigint;
                price_cancelled timestamptz;
                price_unit bigint;
                price_tax text;
                price_rate smallint;
                checkout_opened timestamptz;
                checkout_xact xid8;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'billing: checkout line % is never changed', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    IF EXISTS (SELECT 1 FROM public.billing_checkouts c WHERE c.id = OLD.checkout_id) THEN
                        RAISE EXCEPTION 'billing: checkout line % stays with checkout %', OLD.id, OLD.checkout_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                -- no lock: only the opening transaction, which no other one sees yet, gets past the check below
                SELECT c.created_at, c.opened_xact INTO checkout_opened, checkout_xact FROM public.billing_checkouts c
                WHERE c.id = NEW.checkout_id AND c.status = 'open';
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: checkout % is not open, its lines are fixed', NEW.checkout_id USING ERRCODE = 'check_violation';
                END IF;
                -- only in the transaction that opened the checkout, savepoints included: the checkout
                -- guard set its opened_xact to that transaction's id and its created_at to its start, and
                -- keeps both (the id, as a second transaction sent in the same message shares now(); the
                -- start, as a cluster restored from a dump can give an old id to a new transaction).
                -- Whatever the amount: a 0 ₫ line leaves the totals as they are, yet holds the price it names.
                IF checkout_xact <> pg_current_xact_id() OR checkout_opened <> now() THEN
                    RAISE EXCEPTION 'billing: checkout % was opened by an earlier transaction, its lines are fixed', NEW.checkout_id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.price_id IS NOT NULL THEN
                    -- the item row, then the price row, are locked in the order the catalog's writers take
                    -- them (CancelScheduledPrice: the item, then the price), so a cancellation of the price
                    -- and this line wait for each other one after the other, never in a circle; this line
                    -- then sees the outcome, and the cancellation sees this line (the held-price guard)
                    PERFORM 1 FROM public.billing_items i WHERE i.id = NEW.item_id FOR KEY SHARE;
                    SELECT p.item_id, p.cancelled_at, p.tax_code, p.vat_rate_bp, p.price_vnd INTO price_item, price_cancelled, price_tax, price_rate, price_unit
                    FROM public.billing_item_prices p WHERE p.id = NEW.price_id
                    FOR SHARE;
                    IF NOT FOUND OR price_item <> NEW.item_id THEN
                        RAISE EXCEPTION 'billing: price % is not a price of item %', NEW.price_id, NEW.item_id USING ERRCODE = 'check_violation';
                    END IF;
                    -- a scheduled price (not yet in force) is allowed: a renewal paid early is quoted on it
                    IF price_cancelled IS NOT NULL THEN
                        RAISE EXCEPTION 'billing: price % is cancelled', NEW.price_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF (NEW.tax_code, NEW.vat_rate_bp) IS DISTINCT FROM (price_tax, price_rate) THEN
                        RAISE EXCEPTION 'billing: a line of price % is taxed as that price (%, % bp), not (%, % bp)',
                            NEW.price_id, price_tax, price_rate, NEW.tax_code, NEW.vat_rate_bp USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                -- of the discount, what the price row's tiers take off (unit × quantity less the tiered amount),
                -- only on a line at its price row's unit price: a line with no price row, or billed at the price
                -- of one band of a schedule, has none
                IF NEW.tier_saving_vnd <> 0 AND (NEW.price_id IS NULL OR NEW.unit_price_vnd <> price_unit
                    OR NEW.tier_saving_vnd <> NEW.unit_price_vnd * NEW.quantity - public.billing_tier_amount(NEW.price_id, NEW.quantity)) THEN
                    RAISE EXCEPTION 'billing: a line takes off only what the tiers of its price row take off, not %', NEW.tier_saving_vnd
                        USING ERRCODE = 'check_violation';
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
            LOCK TABLE public.billing_item_prices IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.billing_checkout_lines IN ACCESS EXCLUSIVE MODE;
            LOCK TABLE public.subscription_items IN ACCESS EXCLUSIVE MODE;

            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM public.subscription_items WHERE tier_saving_vnd <> 0)
                    OR EXISTS (SELECT 1 FROM public.billing_checkout_lines WHERE tier_saving_vnd <> 0) THEN
                    RAISE EXCEPTION 'billing: a line was sold at a tier, the tiers are not rolled back' USING ERRCODE = 'check_violation';
                END IF;
            END
            $do$;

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

            CREATE OR REPLACE FUNCTION public.billing_checkout_line_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                price_item bigint;
                price_cancelled timestamptz;
                price_tax text;
                price_rate smallint;
                checkout_opened timestamptz;
                checkout_xact xid8;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'billing: checkout line % is never changed', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    IF EXISTS (SELECT 1 FROM public.billing_checkouts c WHERE c.id = OLD.checkout_id) THEN
                        RAISE EXCEPTION 'billing: checkout line % stays with checkout %', OLD.id, OLD.checkout_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                -- no lock: only the opening transaction, which no other one sees yet, gets past the check below
                SELECT c.created_at, c.opened_xact INTO checkout_opened, checkout_xact FROM public.billing_checkouts c
                WHERE c.id = NEW.checkout_id AND c.status = 'open';
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: checkout % is not open, its lines are fixed', NEW.checkout_id USING ERRCODE = 'check_violation';
                END IF;
                -- only in the transaction that opened the checkout, savepoints included: the checkout
                -- guard set its opened_xact to that transaction's id and its created_at to its start, and
                -- keeps both (the id, as a second transaction sent in the same message shares now(); the
                -- start, as a cluster restored from a dump can give an old id to a new transaction).
                -- Whatever the amount: a 0 ₫ line leaves the totals as they are, yet holds the price it names.
                IF checkout_xact <> pg_current_xact_id() OR checkout_opened <> now() THEN
                    RAISE EXCEPTION 'billing: checkout % was opened by an earlier transaction, its lines are fixed', NEW.checkout_id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.price_id IS NOT NULL THEN
                    -- the item row, then the price row, are locked in the order the catalog's writers take
                    -- them (CancelScheduledPrice: the item, then the price), so a cancellation of the price
                    -- and this line wait for each other one after the other, never in a circle; this line
                    -- then sees the outcome, and the cancellation sees this line (the held-price guard)
                    PERFORM 1 FROM public.billing_items i WHERE i.id = NEW.item_id FOR KEY SHARE;
                    SELECT p.item_id, p.cancelled_at, p.tax_code, p.vat_rate_bp INTO price_item, price_cancelled, price_tax, price_rate
                    FROM public.billing_item_prices p WHERE p.id = NEW.price_id
                    FOR SHARE;
                    IF NOT FOUND OR price_item <> NEW.item_id THEN
                        RAISE EXCEPTION 'billing: price % is not a price of item %', NEW.price_id, NEW.item_id USING ERRCODE = 'check_violation';
                    END IF;
                    -- a scheduled price (not yet in force) is allowed: a renewal paid early is quoted on it
                    IF price_cancelled IS NOT NULL THEN
                        RAISE EXCEPTION 'billing: price % is cancelled', NEW.price_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF (NEW.tax_code, NEW.vat_rate_bp) IS DISTINCT FROM (price_tax, price_rate) THEN
                        RAISE EXCEPTION 'billing: a line of price % is taxed as that price (%, % bp), not (%, % bp)',
                            NEW.price_id, price_tax, price_rate, NEW.tax_code, NEW.vat_rate_bp USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END
            $fn$;

            ALTER TABLE public.subscription_items DROP COLUMN tier_saving_vnd;
            ALTER TABLE public.billing_checkout_lines DROP COLUMN tier_saving_vnd;
            DROP FUNCTION public.billing_tier_amount(bigint, integer);
            DROP TABLE public.billing_item_price_tiers;
            DROP FUNCTION public.billing_item_price_tier_guard();
            DROP TRIGGER billing_item_prices_xact ON public.billing_item_prices;
            DROP FUNCTION public.billing_item_price_xact();
            ALTER TABLE public.billing_item_prices DROP COLUMN created_xact;
            SQL);
    }
};
