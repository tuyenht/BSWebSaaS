<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Each collection of money and what it was for (docs/notes/billing-pricing-spec.md §2.2 e, §13.1, §13.2,
 * §13.4.9; issue #1312). Nothing writes these tables yet: the writers are Billing Actions running on the
 * platform host, as app_user, with no website context.
 *
 *  - billing_checkouts — one collection of money: who pays (customer, website, subscription), why
 *    (purpose), the totals before tax, the tax and the amount due, frozen when it opens with the
 *    catalog version it was priced on and, for a custom plan, the composition quoted (a JSON object of
 *    at most 16 KB, never filtered on). `ulid` is the reference sent to the gateway; `code` is the short
 *    order code («mã đơn») a customer types in a bank transfer: 6–16 upper-case letters and digits,
 *    random, unique, with no brand in the database (a prefix, if any, comes from config). The status
 *    moves open → paid, expired or cancelled, and expired → paid (a late transfer is still applied) or
 *    cancelled; paid and cancelled are final. A paid checkout has a bank or gateway reference, a payment
 *    time, the time it was applied and the amount received, at least the amount due (the database
 *    refuses an under-payment, spec §13.2); a checkout that is not paid has none of the last three.
 *    One reference pays one checkout (UNIQUE gateway, gateway_ref), and the reference is stored
 *    already normalized (upper case, no white space, not empty), so a second spelling of the same
 *    transfer cannot sit beside the first. A subscription has at most one open checkout (a double
 *    click cannot open two payable ones; staff cancel the open one to start another), and a checkout
 *    names its subscription exactly when it is for one (new, renew, upgrade, add-on; not a top-up or a
 *    one-off service). The staff queue of money to handle by hand (paid more than due; paid to a
 *    cancelled checkout) is `attention` with when and by whom it was resolved: «overpaid» only on a
 *    paid checkout that received more than due, «paid_cancelled» only on a cancelled one.
 *    It has site_id but NO row-level security: the exception the owner signed 08/12/2026 16:11 (the
 *    audit_logs pattern, spec §12.7 c), as for subscriptions. Only the Billing module names this table
 *    (tests/Arch/BillingMoneyTablesChokepointTest.php); the website-side reader filters site_id itself.
 *  - billing_checkout_lines — what a checkout is for: item, price (NULL for a quote-only or prorated
 *    line), the label the buyer saw in their language, quantity × unit price − discount = net (an
 *    upgrade's credit is the new plan line's discount, so no line is negative), and the line's tax
 *    code and rate. No tax per line: tax is worked out once per rate on the checkout. No site_id (the
 *    checkout's): platform-wide (D6). Added with their checkout, never changed or removed.
 *
 * The guards hold, for every writer, what a column CHECK cannot see (spec §13.8, COUNCIL items 1–2 on
 * #1312):
 *  - billing_checkout_guard (BEFORE INSERT OR UPDATE on billing_checkouts): a checkout is born open; its
 *    website belongs to its customer and its subscription is that customer's and that website's
 *    (subscriptions keep their customer and website for good, and the app never changes a website's
 *    customer, so these checks need no lock). What it is never changes: id, ulid, code, customer,
 *    website, subscription, purpose, cycle, the three totals, the catalog version, the composition,
 *    the gateway, the deadline and created_at. Who opened it is cleared only once that account is gone
 *    (the foreign key's SET NULL), the 2110 rule. The gateway reference, amount received, payment time,
 *    time applied and pay link are set once. Status moves only as above, and an open checkout expires
 *    only once its deadline has passed, by the database clock (clock_timestamp(), as the catalog
 *    decides what is in force): the expiry command reads its rows with now() ≤ clock_timestamp(), so it
 *    never trips on this. A paid or cancelled checkout changes only its attention columns.
 *  - billing_checkout_line_guard (BEFORE INSERT OR UPDATE OR DELETE on billing_checkout_lines): a line
 *    is added only to an open checkout, which it locks (FOR SHARE) so that a change of status (paid,
 *    expired, cancelled) and a line being added run one after the other; its price, when it has one,
 *    is a price of its item (a price keeps its item for good: prices are append-only, 2110). A line is
 *    never changed, and is removed only with its checkout (that checkout's CASCADE: it is gone already).
 *  - billing_checkout_totals_guard (CONSTRAINT TRIGGER, DEFERRABLE INITIALLY DEFERRED, AFTER INSERT on
 *    both tables): at commit, a checkout has at least one line, its net is the sum of its lines' net,
 *    and its tax is, per (tax code, rate), (Σ net × rate_bp + 5000) div 10000 (half up, spec §13.1,
 *    §13.4.9) summed over the rates; amount = net + tax is a CHECK. The totals are frozen and lines are
 *    never changed, so a line added in a later transaction breaks the sum and is refused.
 *
 * Rules for the Billing Actions that will write these tables:
 *  - open the checkout and add all its lines in one transaction;
 *  - apply a payment only by the conditional update (spec §2.2 e, §13.2):
 *    UPDATE … SET status = 'paid', gateway_ref = ?, received_vnd = ?, paid_at = …, applied_at = … WHERE
 *    id = ? AND status IN ('open', 'expired') AND applied_at IS NULL; 0 rows = already applied (read
 *    the row again) or cancelled (the queue), never an error;
 *  - normalize the bank reference before writing it (a CHECK refuses one that is not), and turn the
 *    refusals (23505 on the reference, 23514 on an under-payment) into plain reasons for staff;
 *  - lock a checkout FOR UPDATE before adding a line to one that already exists (the line guard takes
 *    it FOR SHARE; two transactions that each share-lock it and then update it deadlock, 40P01).
 *
 * Departures from the step plan, each reported on the PR: the line guard (lines frozen for every
 * writer, only under an open checkout, price of its item); expiry only after the deadline; received
 * amount and payment time only on a paid checkout; attention matched to the status and a resolver only
 * with a resolution time; a non-empty reference; the expiry index without its constant status column.
 *
 * Keys and indexes: the customer, website, subscription, checkout and item foreign keys are each served
 * by an index led by the column (items are hard-deleted when a plan copy is undone; RESTRICT then finds
 * the lines). price_id, created_by and attention_resolved_by have none: prices are append-only and staff
 * accounts are never deleted (listed in tests/Feature/Infrastructure/ForeignKeyIndexCoverageTest.php).
 * A line's item key is declared before its price key, so its foreign-key checks take the item before
 * the price, the order the catalog's writers lock them. The other indexes: the history of a customer
 * and of a website (keyset, newest first), the payments of a subscription, the open checkouts by
 * deadline for the expiry command, and the queue of money to handle by hand.
 *
 * app_user: SELECT and INSERT on both; UPDATE only on a checkout's status, reference, amount received,
 * payment and applied times, pay link, attention columns and updated_at; no DELETE (money records are
 * kept, spec §13.8 item 4).
 *
 * New, empty tables: their indexes are built inside this migration's transaction (CONCURRENTLY is for
 * existing tables). The foreign keys take a brief SHARE ROW EXCLUSIVE lock on tenants, sites,
 * subscriptions, users, billing_items and billing_item_prices (their writers wait, never their
 * readers); lock_timeout 5 s, in down() too (dropping takes ACCESS EXCLUSIVE on the same tables). No
 * column of an existing table changes. down() drops the two tables and the three guard functions.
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
            CREATE TABLE public.billing_checkouts (
                id                    bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                ulid                  char(26) NOT NULL,
                code                  varchar(16) NOT NULL,
                tenant_id             bigint NOT NULL REFERENCES public.tenants (id) ON DELETE RESTRICT,
                site_id               bigint NULL REFERENCES public.sites (id) ON DELETE RESTRICT,
                subscription_id       bigint NULL REFERENCES public.subscriptions (id) ON DELETE RESTRICT,
                purpose               varchar(8) NOT NULL,
                cycle                 varchar(8) NULL,
                net_vnd               bigint NOT NULL,
                vat_vnd               bigint NOT NULL,
                amount_vnd            bigint NOT NULL,
                received_vnd          bigint NULL,
                pricing_version       bigint NOT NULL,
                composition           jsonb NULL,
                status                varchar(10) NOT NULL,
                gateway               varchar(16) NOT NULL,
                gateway_ref           varchar(80) NULL,
                pay_url               varchar(500) NULL,
                expires_at            timestamptz NOT NULL,
                paid_at               timestamptz NULL,
                applied_at            timestamptz NULL,
                attention             varchar(16) NULL,
                attention_resolved_at timestamptz NULL,
                attention_resolved_by bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                created_by            bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                created_at            timestamptz NOT NULL DEFAULT now(),
                updated_at            timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_checkouts_ulid_unique UNIQUE (ulid),
                CONSTRAINT billing_checkouts_code_unique UNIQUE (code),
                -- one transfer pays one checkout; NULLs are distinct (open checkouts have none yet)
                CONSTRAINT billing_checkouts_gateway_ref_unique UNIQUE (gateway, gateway_ref),
                CONSTRAINT billing_checkouts_code_check CHECK (code ~ '^[A-Z0-9]{6,16}$'),
                CONSTRAINT billing_checkouts_purpose_check CHECK (purpose IN ('new', 'renew', 'upgrade', 'addon', 'topup', 'service')),
                CONSTRAINT billing_checkouts_subscription_check CHECK ((purpose IN ('new', 'renew', 'upgrade', 'addon')) = (subscription_id IS NOT NULL)),
                CONSTRAINT billing_checkouts_cycle_check CHECK (cycle IN ('monthly', 'yearly')),
                CONSTRAINT billing_checkouts_money_check CHECK (net_vnd >= 0 AND vat_vnd >= 0 AND amount_vnd >= 0),
                CONSTRAINT billing_checkouts_amount_check CHECK (net_vnd + vat_vnd = amount_vnd),
                CONSTRAINT billing_checkouts_received_check CHECK (received_vnd >= 0),
                CONSTRAINT billing_checkouts_pricing_version_check CHECK (pricing_version >= 0),
                CONSTRAINT billing_checkouts_composition_check CHECK (jsonb_typeof(composition) = 'object' AND octet_length(composition::text) <= 16384),
                CONSTRAINT billing_checkouts_status_check CHECK (status IN ('open', 'paid', 'expired', 'cancelled')),
                CONSTRAINT billing_checkouts_gateway_check CHECK (gateway IN ('whmcs', 'self')),
                CONSTRAINT billing_checkouts_gateway_ref_check CHECK (gateway_ref = upper(gateway_ref) AND gateway_ref ~ '^\S+$'),
                CONSTRAINT billing_checkouts_pay_url_check CHECK (pay_url LIKE 'https://%'),
                -- paid exactly when applied, paid at a time and for an amount received; the amount
                -- received covers the amount due and comes with the transfer's reference
                CONSTRAINT billing_checkouts_paid_check CHECK (
                    (status = 'paid') = (applied_at IS NOT NULL)
                    AND (status = 'paid') = (paid_at IS NOT NULL)
                    AND (status = 'paid') = (received_vnd IS NOT NULL)
                    AND (status <> 'paid' OR (gateway_ref IS NOT NULL AND received_vnd >= amount_vnd))
                ),
                CONSTRAINT billing_checkouts_attention_kind_check CHECK (attention IN ('overpaid', 'paid_cancelled')),
                -- overpaid: a paid checkout that received more than due; paid_cancelled: a cancelled one.
                -- A resolution needs something to resolve, and a resolver needs a resolution.
                CONSTRAINT billing_checkouts_attention_check CHECK (
                    (attention IS DISTINCT FROM 'overpaid' OR (status = 'paid' AND received_vnd > amount_vnd))
                    AND (attention IS DISTINCT FROM 'paid_cancelled' OR status = 'cancelled')
                    AND (attention_resolved_at IS NULL OR attention IS NOT NULL)
                    AND (attention_resolved_by IS NULL OR attention_resolved_at IS NOT NULL)
                )
            );
            CREATE INDEX billing_checkouts_tenant_index ON public.billing_checkouts (tenant_id, created_at DESC, id DESC);
            CREATE INDEX billing_checkouts_site_index ON public.billing_checkouts (site_id, created_at DESC, id DESC) WHERE site_id IS NOT NULL;
            CREATE INDEX billing_checkouts_subscription_index ON public.billing_checkouts (subscription_id, created_at DESC, id DESC)
                WHERE subscription_id IS NOT NULL;
            CREATE UNIQUE INDEX billing_checkouts_one_open_per_subscription ON public.billing_checkouts (subscription_id)
                WHERE status = 'open';
            CREATE INDEX billing_checkouts_expiry_index ON public.billing_checkouts (expires_at, id) WHERE status = 'open';
            CREATE INDEX billing_checkouts_attention_index ON public.billing_checkouts (created_at, id)
                WHERE attention IS NOT NULL AND attention_resolved_at IS NULL;

            CREATE TABLE public.billing_checkout_lines (
                id             bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                checkout_id    bigint NOT NULL REFERENCES public.billing_checkouts (id) ON DELETE CASCADE,
                item_id        bigint NOT NULL REFERENCES public.billing_items (id) ON DELETE RESTRICT,
                price_id       bigint NULL REFERENCES public.billing_item_prices (id) ON DELETE RESTRICT,
                label          varchar(200) NOT NULL,
                quantity       integer NOT NULL,
                unit_price_vnd bigint NOT NULL,
                discount_vnd   bigint NOT NULL DEFAULT 0,
                net_vnd        bigint NOT NULL,
                tax_code       varchar(8) NOT NULL,
                vat_rate_bp    smallint NOT NULL,
                created_at     timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_checkout_lines_quantity_check CHECK (quantity > 0),
                CONSTRAINT billing_checkout_lines_unit_price_check CHECK (unit_price_vnd >= 0),
                CONSTRAINT billing_checkout_lines_discount_check CHECK (discount_vnd >= 0),
                CONSTRAINT billing_checkout_lines_net_check CHECK (net_vnd = unit_price_vnd * quantity - discount_vnd AND net_vnd >= 0),
                CONSTRAINT billing_checkout_lines_tax_code_check CHECK (tax_code IN ('vat', 'exempt', 'none')),
                CONSTRAINT billing_checkout_lines_vat_rate_check CHECK (vat_rate_bp BETWEEN 0 AND 2000),
                CONSTRAINT billing_checkout_lines_tax_rate_check CHECK (tax_code = 'vat' OR vat_rate_bp = 0)
            );
            CREATE INDEX billing_checkout_lines_checkout_index ON public.billing_checkout_lines (checkout_id, id);
            CREATE INDEX billing_checkout_lines_item_index ON public.billing_checkout_lines (item_id);

            -- A checkout is born open, for a website of its customer and a subscription of that customer
            -- and website; what it is never changes; its reference, amount received, times and pay link
            -- are set once; it moves only forward, expires only after its deadline, and once paid or
            -- cancelled changes only its attention columns.
            CREATE FUNCTION public.billing_checkout_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'attention', 'attention_resolved_at', 'attention_resolved_by', 'created_by'];
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- the CHECKs then keep an open checkout unpaid, unapplied and out of the queue
                    IF NEW.status <> 'open' THEN
                        RAISE EXCEPTION 'billing: a checkout is born open, not %', NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.site_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM public.sites s WHERE s.id = NEW.site_id AND s.tenant_id = NEW.tenant_id
                    ) THEN
                        RAISE EXCEPTION 'billing: website % does not belong to customer %', NEW.site_id, NEW.tenant_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.subscription_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM public.subscriptions s
                        WHERE s.id = NEW.subscription_id AND s.tenant_id = NEW.tenant_id AND s.site_id IS NOT DISTINCT FROM NEW.site_id
                    ) THEN
                        RAISE EXCEPTION 'billing: subscription % is not one of customer % for website %', NEW.subscription_id, NEW.tenant_id, NEW.site_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.id, NEW.ulid, NEW.code, NEW.tenant_id, NEW.site_id, NEW.subscription_id, NEW.purpose, NEW.cycle,
                    NEW.net_vnd, NEW.vat_vnd, NEW.amount_vnd, NEW.pricing_version, NEW.composition, NEW.gateway,
                    NEW.expires_at, NEW.created_at)
                    IS DISTINCT FROM (OLD.id, OLD.ulid, OLD.code, OLD.tenant_id, OLD.site_id, OLD.subscription_id, OLD.purpose, OLD.cycle,
                    OLD.net_vnd, OLD.vat_vnd, OLD.amount_vnd, OLD.pricing_version, OLD.composition, OLD.gateway,
                    OLD.expires_at, OLD.created_at) THEN
                    RAISE EXCEPTION 'billing: checkout % keeps what it is for, its totals and its deadline', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                -- only for an account that is gone: the app cannot hide who opened a checkout
                IF NEW.created_by IS DISTINCT FROM OLD.created_by
                    AND (NEW.created_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.created_by)) THEN
                    RAISE EXCEPTION 'billing: checkout % keeps who opened it', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF (OLD.gateway_ref IS NOT NULL AND NEW.gateway_ref IS DISTINCT FROM OLD.gateway_ref)
                    OR (OLD.received_vnd IS NOT NULL AND NEW.received_vnd IS DISTINCT FROM OLD.received_vnd)
                    OR (OLD.paid_at IS NOT NULL AND NEW.paid_at IS DISTINCT FROM OLD.paid_at)
                    OR (OLD.applied_at IS NOT NULL AND NEW.applied_at IS DISTINCT FROM OLD.applied_at)
                    OR (OLD.pay_url IS NOT NULL AND NEW.pay_url IS DISTINCT FROM OLD.pay_url) THEN
                    RAISE EXCEPTION 'billing: checkout % keeps its reference, amount received, times and pay link once set', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'open' AND NEW.status IN ('paid', 'expired', 'cancelled'))
                    OR (OLD.status = 'expired' AND NEW.status IN ('paid', 'cancelled'))
                ) THEN
                    RAISE EXCEPTION 'billing: checkout % cannot move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status = 'open' AND NEW.status = 'expired' AND OLD.expires_at > clock_timestamp() THEN
                    RAISE EXCEPTION 'billing: checkout % is open until %', OLD.id, OLD.expires_at USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status IN ('paid', 'cancelled') AND (to_jsonb(NEW) - kept) IS DISTINCT FROM (to_jsonb(OLD) - kept) THEN
                    RAISE EXCEPTION 'billing: checkout % is % for good, only its attention can change', OLD.id, OLD.status USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_checkouts_guard BEFORE INSERT OR UPDATE ON public.billing_checkouts
                FOR EACH ROW EXECUTE FUNCTION public.billing_checkout_guard();

            -- A line is added only to an open checkout (locked, so a change of its status and this line
            -- run one after the other), with a price of its own item; it is never changed, and goes only
            -- with its checkout (that CASCADE: the checkout is gone already).
            CREATE FUNCTION public.billing_checkout_line_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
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
                PERFORM 1 FROM public.billing_checkouts c WHERE c.id = NEW.checkout_id AND c.status = 'open' FOR SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: checkout % is not open, its lines are fixed', NEW.checkout_id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.price_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM public.billing_item_prices p WHERE p.id = NEW.price_id AND p.item_id = NEW.item_id
                ) THEN
                    RAISE EXCEPTION 'billing: price % is not a price of item %', NEW.price_id, NEW.item_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_checkout_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON public.billing_checkout_lines
                FOR EACH ROW EXECUTE FUNCTION public.billing_checkout_line_guard();

            -- At commit: a checkout has lines, its net is theirs, and its tax is worked out once per rate,
            -- half up. Fired by the checkout and by each line added; reads the lines of that checkout.
            CREATE FUNCTION public.billing_checkout_totals_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                checkout bigint;
                head_net bigint;
                head_vat bigint;
                rates bigint;
                lines_net numeric;
                lines_vat numeric;
            BEGIN
                IF TG_TABLE_NAME = 'billing_checkouts' THEN
                    checkout := NEW.id;
                ELSE
                    checkout := NEW.checkout_id;
                END IF;
                SELECT c.net_vnd, c.vat_vnd INTO head_net, head_vat FROM public.billing_checkouts c WHERE c.id = checkout;
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;
                SELECT count(*), coalesce(sum(g.net), 0), coalesce(sum(div(g.net * g.rate + 5000, 10000)), 0)
                INTO rates, lines_net, lines_vat
                FROM (
                    SELECT sum(l.net_vnd) AS net, l.vat_rate_bp AS rate
                    FROM public.billing_checkout_lines l WHERE l.checkout_id = checkout
                    GROUP BY l.tax_code, l.vat_rate_bp
                ) g;
                IF rates = 0 THEN
                    RAISE EXCEPTION 'billing: checkout % has no lines', checkout USING ERRCODE = 'check_violation';
                END IF;
                IF head_net <> lines_net OR head_vat <> lines_vat THEN
                    RAISE EXCEPTION 'billing: checkout % totals (net %, tax %) are not its lines'' (net %, tax %)', checkout, head_net, head_vat, lines_net, lines_vat
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $fn$;
            CREATE CONSTRAINT TRIGGER billing_checkouts_totals_guard AFTER INSERT ON public.billing_checkouts
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.billing_checkout_totals_guard();
            CREATE CONSTRAINT TRIGGER billing_checkout_lines_totals_guard AFTER INSERT ON public.billing_checkout_lines
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.billing_checkout_totals_guard();

            REVOKE ALL ON public.billing_checkouts, public.billing_checkout_lines FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.billing_checkouts, public.billing_checkout_lines FROM app_user;
                    GRANT SELECT, INSERT ON public.billing_checkouts, public.billing_checkout_lines TO app_user;
                    GRANT UPDATE (status, gateway_ref, received_vnd, paid_at, applied_at, pay_url,
                        attention, attention_resolved_at, attention_resolved_by, updated_at) ON public.billing_checkouts TO app_user;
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
            DROP TABLE IF EXISTS public.billing_checkout_lines, public.billing_checkouts;
            DROP FUNCTION IF EXISTS public.billing_checkout_totals_guard(), public.billing_checkout_line_guard(), public.billing_checkout_guard();
            SQL);
    }
};
