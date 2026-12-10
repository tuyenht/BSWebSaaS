<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a customer pays for, month after month (docs/notes/billing-pricing-spec.md §2.2, §12.7, §12.8,
 * §13.4; issue #1312). Nothing writes these tables yet: the writers are Billing Actions running on the
 * platform host, as app_user, with no website context.
 *
 *  - billing_accounts — a customer's account at a payment gateway and the buyer data its invoices carry.
 *    One per customer and gateway; the gateway's own client reference is unique too. A company buyer
 *    has a tax code (10 digits, 10-3 for a branch, or 12) and an address. Platform-wide (D6: no site_id).
 *    The app may change the buyer fields only: who the account belongs to and where never changes.
 *  - subscriptions — one recurring obligation: a website's plan, an account's monthly AI pack or a
 *    monthly service (per website or per account), with the price held for the current period. A
 *    website has one plan subscription at a time across pending, active and past due (partial UNIQUE);
 *    a cancelled or expired one does not block the next. Yearly billing is a plan's only, on a price
 *    that has a yearly figure. A plan's add-on features are its subscription_items, never
 *    subscriptions of their own, so a website has one renewal and one payment per period and a
 *    feature is never billed twice.
 *    It has site_id but NO row-level security: the exception the owner signed 08/12/2026 16:11
 *    (the audit_logs pattern, spec §12.7 c). Only the Billing module names this table
 *    (tests/Arch/BillingMoneyTablesChokepointTest.php); the website-side reader filters site_id itself.
 *  - subscription_items — the composition of a plan subscription: feature items × quantity (1–20).
 *    No site_id (the website is the parent's): platform-wide (D6). Removed with its subscription.
 *
 * The guards hold what a column CHECK cannot see, for every writer (spec §13.8, COUNCIL item 1 on #1312):
 * a subscription's item is a monthly item of its own kind, for a website exactly when the item is sold
 * per website, its price is a live price of that item (with a yearly figure when billed yearly), the
 * item it moves to next period is of the same kind and scope, and its website belongs to its customer;
 * it runs (active or past due) only on a price already in force: one born running, moving into active,
 * or changing its price while running is checked, and only a pending one may hold a scheduled price;
 * id, reference, customer, website, kind and start never change, and a period once set is never
 * cleared; cancelled and expired are final; status moves only forward (pending → active, cancelled or
 * expired; active ↔ past due; either → cancelled or expired). An item of a subscription is a monthly
 * website feature, under a plan subscription that has not ended, and stays under that subscription and
 * that feature; the items of an ended plan are neither changed nor removed (only with the subscription).
 * A price a running subscription (pending, active or past due) holds is never cancelled: a new trigger
 * on billing_item_prices, beside the catalog's own guard of 2110. Each guard locks the rows it relies
 * on, so a cancellation, a status change and a write that depends on them run one after the other: a
 * subscription's write locks its item (FOR KEY SHARE) and then its price (FOR SHARE), the order the
 * catalog's writers take them (CancelScheduledPrice: the item FOR UPDATE, then the price), so the two
 * never wait on each other in a circle; an item of a subscription locks its subscription (FOR SHARE).
 * Items keep their kind, scope and recurrence for good (2110's identity guard) and the app never
 * changes a website's customer, so the checks on them need no other lock.
 *
 * Rules for the Billing Actions that will write these tables:
 *  - lock the subscription FOR UPDATE before writing its items: the item guard takes it FOR SHARE, and
 *    two transactions that each share-lock it and then update it deadlock (40P01);
 *  - lock an item before its prices, like the catalog's Actions and this guard;
 *  - expire pending subscriptions that were never paid: a pending one holds its price, and a held
 *    price cannot be cancelled;
 *  - turn the refusal to cancel a held price (SQLSTATE 23514 from billing_item_prices_held_guard) into
 *    a plain reason for the person cancelling, never a raw database error;
 *  - never set the next period's price ahead: renewal reads the price in force at current_period_end.
 *
 * Keys and indexes: the tenant, site, item and next-item foreign keys are each served by an index led by
 * the column (items are hard-deleted when a plan copy is undone; RESTRICT then finds the subscriptions).
 * price_id has none: prices are append-only, app_user may not delete one, and RESTRICT from the item keeps
 * them (listed in tests/Feature/Infrastructure/ForeignKeyIndexCoverageTest.php). Tenants and websites are
 * never hard-deleted, so RESTRICT never fires for them in production.
 *
 * app_user: SELECT and INSERT on all three; UPDATE only on the columns the Billing Actions change (an
 * account's buyer fields; a subscription's item, quantity, cycle, price, status, period, end of
 * period, next item and cycle, commitment; an item's qty), each with updated_at; DELETE only on
 * subscription_items (a removed task takes effect at the next period; it holds composition, not money).
 * A subscription ends by its status, and the money history stays.
 *
 * New, empty tables: their indexes are built inside this migration's transaction (CONCURRENTLY is for
 * existing tables). The foreign keys and the new trigger take a brief SHARE ROW EXCLUSIVE lock on
 * tenants, sites, billing_items and billing_item_prices (their writers wait, never their readers);
 * lock_timeout 5 s, in down() too (dropping takes ACCESS EXCLUSIVE on the same tables). No column of
 * an existing table changes. down() drops the price trigger, the three tables and the three guard
 * functions.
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
            CREATE TABLE public.billing_accounts (
                id                 bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                tenant_id          bigint NOT NULL REFERENCES public.tenants (id) ON DELETE RESTRICT,
                gateway            varchar(16) NOT NULL,
                gateway_client_ref varchar(64) NOT NULL,
                buyer_kind         varchar(8) NOT NULL,
                buyer_name         varchar(255) NOT NULL,
                tax_code           varchar(14) NULL,
                address            varchar(400) NULL,
                invoice_email      citext NOT NULL,
                created_at         timestamptz NOT NULL DEFAULT now(),
                updated_at         timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_accounts_tenant_gateway_unique UNIQUE (tenant_id, gateway),
                CONSTRAINT billing_accounts_client_ref_unique UNIQUE (gateway, gateway_client_ref),
                CONSTRAINT billing_accounts_gateway_check CHECK (gateway IN ('whmcs', 'self')),
                CONSTRAINT billing_accounts_buyer_kind_check CHECK (buyer_kind IN ('person', 'company')),
                CONSTRAINT billing_accounts_tax_code_check CHECK (tax_code ~ '^[0-9]{10}(-[0-9]{3})?$' OR tax_code ~ '^[0-9]{12}$'),
                CONSTRAINT billing_accounts_invoice_email_check CHECK (char_length(invoice_email) <= 254),
                CONSTRAINT billing_accounts_company_check CHECK (buyer_kind = 'person' OR (tax_code IS NOT NULL AND address IS NOT NULL))
            );

            CREATE TABLE public.subscriptions (
                id                   bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                ulid                 char(26) NOT NULL,
                tenant_id            bigint NOT NULL REFERENCES public.tenants (id) ON DELETE RESTRICT,
                site_id              bigint NULL REFERENCES public.sites (id) ON DELETE RESTRICT,
                item_id              bigint NOT NULL REFERENCES public.billing_items (id) ON DELETE RESTRICT,
                kind                 varchar(12) NOT NULL,
                quantity             integer NOT NULL,
                cycle                varchar(8) NOT NULL,
                price_id             bigint NOT NULL REFERENCES public.billing_item_prices (id) ON DELETE RESTRICT,
                status               varchar(10) NOT NULL,
                current_period_start timestamptz NULL,
                current_period_end   timestamptz NULL,
                cancel_at_period_end boolean NOT NULL DEFAULT false,
                next_item_id         bigint NULL REFERENCES public.billing_items (id) ON DELETE RESTRICT,
                next_cycle           varchar(8) NULL,
                commitment_months    smallint NULL,
                commitment_ends_at   timestamptz NULL,
                created_at           timestamptz NOT NULL DEFAULT now(),
                updated_at           timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT subscriptions_ulid_unique UNIQUE (ulid),
                CONSTRAINT subscriptions_kind_check CHECK (kind IN ('plan', 'ai_pack', 'service')),
                -- a plan is a website's, an AI pack the account's; a service may be either
                CONSTRAINT subscriptions_scope_check CHECK (kind = 'service' OR (kind = 'plan') = (site_id IS NOT NULL)),
                CONSTRAINT subscriptions_quantity_check CHECK (quantity > 0),
                CONSTRAINT subscriptions_plan_quantity_check CHECK (kind <> 'plan' OR quantity = 1),
                CONSTRAINT subscriptions_cycle_check CHECK (cycle IN ('monthly', 'yearly')),
                CONSTRAINT subscriptions_yearly_check CHECK (cycle = 'monthly' OR kind = 'plan'),
                CONSTRAINT subscriptions_next_cycle_check CHECK (next_cycle IN ('monthly', 'yearly')),
                CONSTRAINT subscriptions_next_yearly_check CHECK (next_cycle IS NULL OR next_cycle = 'monthly' OR kind = 'plan'),
                CONSTRAINT subscriptions_status_check CHECK (status IN ('pending', 'active', 'past_due', 'cancelled', 'expired')),
                -- a period ends after it starts; a running subscription has one, and one cancelled or
                -- expired before it ever started (from pending) keeps none
                CONSTRAINT subscriptions_period_check CHECK ((status NOT IN ('active', 'past_due') OR current_period_start IS NOT NULL) AND current_period_end > current_period_start),
                CONSTRAINT subscriptions_period_pair_check CHECK ((current_period_start IS NULL) = (current_period_end IS NULL)),
                CONSTRAINT subscriptions_commitment_check CHECK (commitment_months BETWEEN 1 AND 36),
                CONSTRAINT subscriptions_commitment_ends_check CHECK (commitment_ends_at IS NULL OR commitment_months IS NOT NULL)
            );
            CREATE UNIQUE INDEX subscriptions_one_plan_per_site ON public.subscriptions (site_id)
                WHERE kind = 'plan' AND status IN ('pending', 'active', 'past_due');
            CREATE INDEX subscriptions_tenant_index ON public.subscriptions (tenant_id, status, id);
            CREATE INDEX subscriptions_site_index ON public.subscriptions (site_id, status, id) WHERE site_id IS NOT NULL;
            CREATE INDEX subscriptions_renewal_index ON public.subscriptions (current_period_end, id)
                WHERE status IN ('active', 'past_due');
            CREATE INDEX subscriptions_item_index ON public.subscriptions (item_id, status, id);
            CREATE INDEX subscriptions_next_item_index ON public.subscriptions (next_item_id) WHERE next_item_id IS NOT NULL;

            CREATE TABLE public.subscription_items (
                id              bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                subscription_id bigint NOT NULL REFERENCES public.subscriptions (id) ON DELETE CASCADE,
                feature_item_id bigint NOT NULL REFERENCES public.billing_items (id) ON DELETE RESTRICT,
                qty             smallint NOT NULL,
                created_at      timestamptz NOT NULL DEFAULT now(),
                updated_at      timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT subscription_items_unique UNIQUE (subscription_id, feature_item_id),
                CONSTRAINT subscription_items_qty_check CHECK (qty BETWEEN 1 AND 20)
            );
            CREATE INDEX subscription_items_feature_index ON public.subscription_items (feature_item_id);

            -- A subscription's item, price and next item agree with each other and with its website and
            -- customer; what it is never changes; a period once set stays set; it ends for good; its
            -- status moves only forward; it runs (active or past due) only on a price already in force.
            CREATE FUNCTION public.billing_subscription_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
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

                -- a running subscription bills on a price already in force: it is born running, moves
                -- into active, or changes its price while active or past due. Only a pending one may wait
                -- on a scheduled price; the next period's price is read when the period ends, never set ahead.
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
                    IF price_in_force AND price_from > now() THEN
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
            CREATE TRIGGER subscriptions_guard BEFORE INSERT OR UPDATE ON public.subscriptions
                FOR EACH ROW EXECUTE FUNCTION public.billing_subscription_guard();

            -- An item of a subscription is a monthly website feature, under a plan subscription that has
            -- not ended; it stays under that subscription and that feature (a change is a new row); the
            -- items of an ended plan stay as they were. The subscription row is locked: a status change
            -- waits for this write, or this write sees it. When the subscription itself is deleted (its
            -- CASCADE), it is gone already and its items go with it.
            CREATE FUNCTION public.billing_subscription_item_guard() RETURNS trigger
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
            CREATE TRIGGER subscription_items_guard BEFORE INSERT OR UPDATE OR DELETE ON public.subscription_items
                FOR EACH ROW EXECUTE FUNCTION public.billing_subscription_item_guard();

            -- A price a running subscription holds is never cancelled (2110's guard lets the app cancel any
            -- price not yet in force). Looked up through the subscriptions' item index: a price is its
            -- item's, and the subscription guard keeps the two together.
            CREATE FUNCTION public.billing_held_price_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM public.subscriptions s
                    WHERE s.item_id = OLD.item_id AND s.price_id = OLD.id AND s.status IN ('pending', 'active', 'past_due')
                ) THEN
                    RAISE EXCEPTION 'billing: price % is held by a running subscription', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_item_prices_held_guard BEFORE UPDATE OF cancelled_at ON public.billing_item_prices
                FOR EACH ROW WHEN (OLD.cancelled_at IS NULL AND NEW.cancelled_at IS NOT NULL)
                EXECUTE FUNCTION public.billing_held_price_guard();

            REVOKE ALL ON public.billing_accounts, public.subscriptions, public.subscription_items FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.billing_accounts, public.subscriptions, public.subscription_items FROM app_user;
                    GRANT SELECT, INSERT ON public.billing_accounts TO app_user;
                    GRANT UPDATE (buyer_kind, buyer_name, tax_code, address, invoice_email, updated_at) ON public.billing_accounts TO app_user;
                    GRANT SELECT, INSERT ON public.subscriptions TO app_user;
                    GRANT UPDATE (item_id, quantity, cycle, price_id, status, current_period_start, current_period_end, cancel_at_period_end,
                        next_item_id, next_cycle, commitment_months, commitment_ends_at, updated_at) ON public.subscriptions TO app_user;
                    GRANT SELECT, INSERT, DELETE ON public.subscription_items TO app_user;
                    GRANT UPDATE (qty, updated_at) ON public.subscription_items TO app_user;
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
            DROP TRIGGER IF EXISTS billing_item_prices_held_guard ON public.billing_item_prices;
            DROP TABLE IF EXISTS public.subscription_items, public.subscriptions, public.billing_accounts;
            DROP FUNCTION IF EXISTS public.billing_held_price_guard(), public.billing_subscription_item_guard(), public.billing_subscription_guard();
            SQL);
    }
};
