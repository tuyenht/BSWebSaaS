<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tighter billing guards (docs/notes/billing-pricing-spec.md §13.8; issue #1312), before the Billing
 * Actions start writing: no table is added, one column is (billing_checkouts.opened_xact).
 *
 *  - billing_accounts: the buyer's name and invoice e-mail, and a company's address, are never blank
 *    (empty, or only spaces, tabs or line breaks), the rule einvoices_buyer_snapshot_keys_check (2123)
 *    already holds for what an invoice keeps. A person may still leave the address out. Three CHECKs,
 *    added NOT VALID and then validated: a row already there that breaks one stops this migration.
 *  - billing_subscription_guard (2121's, replaced): a price is «in force» by the database clock at the
 *    row, clock_timestamp(), as the catalog decides it (2110 refuses to cancel a price once
 *    clock_timestamp() has reached its start), instead of the start of the transaction, now(). A
 *    transaction that began before a price started and writes after it no longer sees a price the
 *    catalog already holds in force as scheduled.
 *  - billing_checkouts.opened_xact (new, xid8): the transaction that opened the checkout. The checkout
 *    guard (2122's, replaced) sets it on insert to pg_current_xact_id(), and created_at to now(), the
 *    start of that transaction, whatever the writer sent, and keeps both after that.
 *  - billing_checkout_line_guard (2122's, replaced): a line is added only in the transaction that opened
 *    its checkout, at any amount. Before, a line added later was refused only by the totals at commit,
 *    so a 0 ₫ line slipped through and held the price it named against cancellation.
 *
 * How a line knows its checkout's transaction. The line guard takes it only when the checkout's
 * opened_xact is pg_current_xact_id() and its created_at is now(). pg_current_xact_id() is the id of
 * the top-level transaction, the same in each of its savepoints (Laravel's nested transactions); it is
 * 64 bits wide, so within one cluster no later transaction gets it again. now() alone is not enough: it
 * is the time the client message that began the transaction arrived, so two transactions sent in one
 * message (BEGIN … COMMIT; BEGIN … COMMIT, as a script run through DB::unprepared or psql -c sends)
 * share it however long the first one runs, and the second could add a 0 ₫ line to the checkout the
 * first committed. The id alone is not enough either: after a dump is restored into a new cluster, the
 * transaction counter starts again and a new transaction can get the id an old checkout keeps. Together
 * they hold: a later transaction never starts at the same moment as one restored from the past. A writer
 * cannot set either: both are set on insert for every writer, app_user may update neither (no grant),
 * and the guard refuses a change from any role. Rejected: the checkout row's xmin (a savepoint has its
 * own transaction id, and any UPDATE gives the row a new xmin); a transaction-local setting listing the
 * new checkouts (any session can set it).
 *
 * The line guard no longer locks the checkout (2122 took it FOR SHARE). A line goes in only while the
 * transaction that opened the checkout is still running, and until it commits no other transaction sees
 * the checkout, so none can change its status in between; once it has committed, no line goes in. The
 * lock guarded nothing left, and it cost a row lock on every line.
 *
 * What this changes in the headers of 2121–2123. Those files stay as they are (a migration already on
 * main or in a release is never edited); each point below replaces the line it names:
 *  - 2121, lines 34–35 («it runs (active or past due) only on a price already in force: one born
 *    running, moving into active, or changing its price while running is checked»): a subscription born
 *    in any state but pending (active, past due, cancelled or expired) is on a price in force, as is one
 *    moving into active or changing its price while active or past due; in force by clock_timestamp().
 *  - 2122, lines 61–63 (the line guard locks the checkout «so that a change of status … and a line
 *    being added run one after the other»): a line is added only in its checkout's opening transaction,
 *    where no other transaction sees the checkout yet, so the line guard takes no lock on it.
 *  - 2122, lines 78–79 («so a line added in a later transaction breaks the sum and is refused»): a line
 *    added after the opening transaction is refused by the line guard, whatever its amount, a 0 ₫ line
 *    included.
 *  - 2122, lines 113–114 («lock a checkout FOR UPDATE before adding a line to one that already
 *    exists»): no line is added to a checkout that already exists; that rule has nothing left to cover.
 *  - 2123, line 77 («write the Audit log when staff type a number or a lookup code, and when they
 *    correct one»): a number, a lookup code or a lookup link, typed, filled in or corrected, each with
 *    who did it.
 *
 * Rules for the Billing Actions that will write these tables:
 *  - open a checkout and add all its lines in one transaction (savepoints inside it are fine); never
 *    count on a created_at or an opened_xact of your own: the database sets both, so read the row back
 *    (an Eloquent model keeps the value it sent until refresh());
 *  - tidy and check the buyer data before writing billing_accounts (BillingCustomer::forEntry()), and
 *    turn a refusal by these CHECKs (23514) into a plain reason.
 *
 * Locks and release. Adding the CHECKs takes ACCESS EXCLUSIVE on billing_accounts, and validating them
 * in the same transaction scans the table while that lock is still held: NOT VALID then VALIDATE buys
 * nothing here over a plain ADD (same lock, same scan). That is safe because nothing writes
 * billing_accounts before the Billing Actions (empty on production); on a table with rows, add the
 * CHECKs NOT VALID in one migration and validate them in the next. Adding opened_xact takes ACCESS
 * EXCLUSIVE on billing_checkouts for a moment: a constant default, dropped at once, so no row is
 * rewritten; a checkout already there keeps 0, an id no transaction has, so it takes no line.
 * Replacing a function takes no table lock. lock_timeout 5 s, in down() too. Release file: the
 * release_check counts the billing_accounts rows that would break a CHECK and expects 0; the new column
 * changes what select * on billing_checkouts returns, so PGB_SKIP stays empty (PgBouncer restart).
 * down() drops the three CHECKs and opened_xact, and puts back, word for word, the bodies 2121 and 2122
 * wrote.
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
            ALTER TABLE public.billing_accounts
                ADD CONSTRAINT billing_accounts_buyer_name_not_blank_check CHECK (buyer_name ~ '[^[:space:]]') NOT VALID,
                ADD CONSTRAINT billing_accounts_invoice_email_not_blank_check CHECK (invoice_email ~ '[^[:space:]]') NOT VALID,
                ADD CONSTRAINT billing_accounts_company_address_not_blank_check CHECK (buyer_kind <> 'company' OR address ~ '[^[:space:]]') NOT VALID;
            ALTER TABLE public.billing_accounts VALIDATE CONSTRAINT billing_accounts_buyer_name_not_blank_check;
            ALTER TABLE public.billing_accounts VALIDATE CONSTRAINT billing_accounts_invoice_email_not_blank_check;
            ALTER TABLE public.billing_accounts VALIDATE CONSTRAINT billing_accounts_company_address_not_blank_check;

            -- the transaction that opened the checkout, set by the checkout guard; 0 (no transaction has
            -- it) only for a checkout written before this column, which then takes no line
            ALTER TABLE public.billing_checkouts ADD COLUMN opened_xact xid8 NOT NULL DEFAULT '0';
            ALTER TABLE public.billing_checkouts ALTER COLUMN opened_xact DROP DEFAULT;

            -- 2121's guard, with «in force» read from the database clock at the row.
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

            -- 2122's guard, with created_at and opened_xact set by the opening transaction.
            CREATE OR REPLACE FUNCTION public.billing_checkout_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'attention', 'attention_resolved_at', 'attention_resolved_by', 'created_by'];
                subscription_status text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- opened by this transaction, at its start, whatever the writer sent: the line guard
                    -- takes a line only in this transaction (both then frozen, below)
                    NEW.created_at := now();
                    NEW.opened_xact := pg_current_xact_id();
                    -- the CHECKs then keep an open checkout unpaid, unapplied and out of the queue
                    IF NEW.status <> 'open' THEN
                        RAISE EXCEPTION 'billing: a checkout is born open, not %', NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.site_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM public.sites s WHERE s.id = NEW.site_id AND s.tenant_id = NEW.tenant_id
                    ) THEN
                        RAISE EXCEPTION 'billing: website % does not belong to customer %', NEW.site_id, NEW.tenant_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.subscription_id IS NOT NULL THEN
                        -- locked, so that ending the subscription and opening this checkout run one after
                        -- the other: an ended subscription is never offered a checkout
                        SELECT s.status INTO subscription_status FROM public.subscriptions s
                        WHERE s.id = NEW.subscription_id AND s.tenant_id = NEW.tenant_id AND s.site_id IS NOT DISTINCT FROM NEW.site_id
                        FOR SHARE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'billing: subscription % is not one of customer % for website %', NEW.subscription_id, NEW.tenant_id, NEW.site_id USING ERRCODE = 'check_violation';
                        END IF;
                        IF subscription_status NOT IN ('pending', 'active', 'past_due') THEN
                            RAISE EXCEPTION 'billing: subscription % is %, no checkout opens for it', NEW.subscription_id, subscription_status USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.id, NEW.ulid, NEW.code, NEW.tenant_id, NEW.site_id, NEW.subscription_id, NEW.purpose, NEW.cycle,
                    NEW.net_vnd, NEW.vat_vnd, NEW.amount_vnd, NEW.pricing_version, NEW.composition, NEW.gateway,
                    NEW.expires_at, NEW.created_at, NEW.opened_xact)
                    IS DISTINCT FROM (OLD.id, OLD.ulid, OLD.code, OLD.tenant_id, OLD.site_id, OLD.subscription_id, OLD.purpose, OLD.cycle,
                    OLD.net_vnd, OLD.vat_vnd, OLD.amount_vnd, OLD.pricing_version, OLD.composition, OLD.gateway,
                    OLD.expires_at, OLD.created_at, OLD.opened_xact) THEN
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
                -- the queue of money to handle by hand is a record: a checkout enters it unresolved (its
                -- resolution is written only in a later update, once the attention is there); what needs
                -- handling and when it was handled are set once; who handled it is set with that time, and
                -- cleared only once that account is gone (the foreign key's SET NULL: never on a checkout
                -- without attention, whose resolver the CHECK keeps NULL)
                IF OLD.attention IS NULL AND (NEW.attention_resolved_at IS DISTINCT FROM OLD.attention_resolved_at
                    OR NEW.attention_resolved_by IS DISTINCT FROM OLD.attention_resolved_by) THEN
                    RAISE EXCEPTION 'billing: checkout % is resolved only once it is in the queue', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF (OLD.attention IS NOT NULL AND NEW.attention IS DISTINCT FROM OLD.attention)
                    OR (OLD.attention_resolved_at IS NOT NULL AND NEW.attention_resolved_at IS DISTINCT FROM OLD.attention_resolved_at) THEN
                    RAISE EXCEPTION 'billing: checkout % keeps its attention and when it was resolved once set', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.attention_resolved_by IS DISTINCT FROM OLD.attention_resolved_by AND OLD.attention_resolved_at IS NOT NULL
                    AND (NEW.attention_resolved_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.attention_resolved_by)) THEN
                    RAISE EXCEPTION 'billing: checkout % keeps who resolved its attention', OLD.id USING ERRCODE = 'check_violation';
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

            -- 2122's guard, with lines only in the transaction that opened the checkout.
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
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.billing_accounts
                DROP CONSTRAINT IF EXISTS billing_accounts_buyer_name_not_blank_check,
                DROP CONSTRAINT IF EXISTS billing_accounts_invoice_email_not_blank_check,
                DROP CONSTRAINT IF EXISTS billing_accounts_company_address_not_blank_check;

            -- the bodies 2121 (subscriptions) and 2122 (checkouts and their lines) wrote
            CREATE OR REPLACE FUNCTION public.billing_subscription_guard() RETURNS trigger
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

            CREATE OR REPLACE FUNCTION public.billing_checkout_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'attention', 'attention_resolved_at', 'attention_resolved_by', 'created_by'];
                subscription_status text;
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
                    IF NEW.subscription_id IS NOT NULL THEN
                        -- locked, so that ending the subscription and opening this checkout run one after
                        -- the other: an ended subscription is never offered a checkout
                        SELECT s.status INTO subscription_status FROM public.subscriptions s
                        WHERE s.id = NEW.subscription_id AND s.tenant_id = NEW.tenant_id AND s.site_id IS NOT DISTINCT FROM NEW.site_id
                        FOR SHARE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'billing: subscription % is not one of customer % for website %', NEW.subscription_id, NEW.tenant_id, NEW.site_id USING ERRCODE = 'check_violation';
                        END IF;
                        IF subscription_status NOT IN ('pending', 'active', 'past_due') THEN
                            RAISE EXCEPTION 'billing: subscription % is %, no checkout opens for it', NEW.subscription_id, subscription_status USING ERRCODE = 'check_violation';
                        END IF;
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
                -- the queue of money to handle by hand is a record: a checkout enters it unresolved (its
                -- resolution is written only in a later update, once the attention is there); what needs
                -- handling and when it was handled are set once; who handled it is set with that time, and
                -- cleared only once that account is gone (the foreign key's SET NULL: never on a checkout
                -- without attention, whose resolver the CHECK keeps NULL)
                IF OLD.attention IS NULL AND (NEW.attention_resolved_at IS DISTINCT FROM OLD.attention_resolved_at
                    OR NEW.attention_resolved_by IS DISTINCT FROM OLD.attention_resolved_by) THEN
                    RAISE EXCEPTION 'billing: checkout % is resolved only once it is in the queue', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF (OLD.attention IS NOT NULL AND NEW.attention IS DISTINCT FROM OLD.attention)
                    OR (OLD.attention_resolved_at IS NOT NULL AND NEW.attention_resolved_at IS DISTINCT FROM OLD.attention_resolved_at) THEN
                    RAISE EXCEPTION 'billing: checkout % keeps its attention and when it was resolved once set', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.attention_resolved_by IS DISTINCT FROM OLD.attention_resolved_by AND OLD.attention_resolved_at IS NOT NULL
                    AND (NEW.attention_resolved_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.attention_resolved_by)) THEN
                    RAISE EXCEPTION 'billing: checkout % keeps who resolved its attention', OLD.id USING ERRCODE = 'check_violation';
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

            CREATE OR REPLACE FUNCTION public.billing_checkout_line_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                price_item bigint;
                price_cancelled timestamptz;
                price_tax text;
                price_rate smallint;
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

            -- read by no guard any more
            ALTER TABLE public.billing_checkouts DROP COLUMN IF EXISTS opened_xact;
            SQL);
    }
};
