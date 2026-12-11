<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The staff queue of payments to handle by hand, one row per thing to handle (docs/notes/billing-pricing-spec.md
 * §2.2 e, §13.2; COUNCIL item 3 on issue #1312). Nothing writes this table yet: the writers are Billing
 * Actions running on the platform host, as app_user, with no website context.
 *
 *  - billing_attention_items — one thing staff must handle for a checkout, with who recorded it and
 *    when, and once handled, how, by whom and when. Two kinds:
 *     - transfer: money that came in and was not applied to its checkout: a second transfer for a paid
 *       checkout, a transfer for a cancelled one, or a transfer that cannot pay its open or expired
 *       checkout (less than the amount due: 2122 refuses an under-payment). It carries the gateway (its
 *       checkout's), the amount received (> 0) and the bank reference, stored normalized as 2122 stores a
 *       checkout's (upper case, printable ASCII, no space of any kind), so one transfer is recorded once
 *       (UNIQUE gateway, bank reference, among the items not dismissed). A transfer is refunded, moved (the
 *       whole transfer paid a checkout of the same customer: that checkout's reference is this transfer's
 *       and the amount it received is this transfer's) or dismissed (with a note: recorded by mistake; the
 *       transfer may then be recorded again, rightly). A reference that already pays a checkout is that
 *       checkout's money, not a new item; a transfer whose reference pays a checkout is resolved only as
 *       moved, and one is moved only once its reference pays a checkout of the same customer.
 *     - buyer_details: a paid checkout whose customer's billing account cannot be read into an invoice,
 *       so no original invoice was requested when the payment was applied. Only on a paid checkout with
 *       no original invoice, one open item per checkout; it is fixed (the only resolution) once the
 *       original invoice has been requested.
 *    A reference pays a checkout when a paid checkout carries it (gateway, gateway_ref). Paid is final and
 *    the reference is set once, so a reference that pays a checkout always will. A checkout that is open,
 *    expired or cancelled may carry a reference too (set before payment, kept after cancellation): it
 *    pays nothing, and a transfer with it is recorded, refunded or dismissed like any other.
 *    A checkout's own `attention` column (2122) keeps «overpaid» and «paid_cancelled»: one per checkout,
 *    set when the payment is applied. This table holds what that column cannot: a transfer with its
 *    amount and reference, and the missing buyer data. Money for a cancelled checkout has both: the
 *    checkout's «paid_cancelled» says it came; the transfer item says how much and with which reference,
 *    and is what staff refund or move.
 *    No site_id (the checkout's): platform-wide (D6), like billing_checkout_lines and einvoices, so no
 *    row-level security and nothing to except in tests/Feature/Tenancy/RlsCoverageTest.php. Only the
 *    Billing module names this table (tests/Arch/BillingMoneyTablesChokepointTest.php).
 *
 * The guards hold, for every writer, what a column CHECK cannot see. A transfer's reference is one truth
 * read from both tables: each guard takes the reference lock,
 * pg_advisory_xact_lock(hashtextextended('billing_reference:' || gateway || ':' || reference, 0)),
 * before it reads the other table, and then reads afresh, so a payment and an item with the same
 * reference run one after the other and the second sees what the first committed.
 *  - billing_attention_item_guard (BEFORE INSERT OR UPDATE): an item is born unresolved, recorded at the
 *    start of its transaction (created_at := now(), whatever the writer sent). A transfer is recorded
 *    through its checkout's gateway (the checkout locked FOR KEY SHARE, then the reference lock), and is
 *    refused when its reference already pays a checkout. A buyer_details item locks its checkout (FOR
 *    SHARE, against the FOR NO KEY UPDATE the invoice guard takes when an invoice is added) and is
 *    refused unless the checkout is paid and has no original invoice. What an item records never
 *    changes: only its resolution is written, once: the resolution, who resolved it (required then), a
 *    note, and the time, which the guard sets (resolved_at := clock_timestamp(), whatever the writer
 *    sent). A moved transfer's reference pays a checkout of the same customer that received the
 *    transfer's amount; a refunded or dismissed one's pays none (both checked under the reference lock);
 *    a fixed item's checkout has its original invoice. Once resolved an item never changes, except that
 *    who recorded it and who resolved it are cleared once that account is gone (the foreign key's SET
 *    NULL, the 2110 rule).
 *  - billing_checkout_guard (2124's, replaced here with one rule added; its trigger is 2122's): when a
 *    reference comes to pay a checkout (the update that makes it paid), a transfer item with that
 *    reference that is not dismissed lets it only while the item is unresolved, and only for a checkout
 *    of the item's customer that records the item's amount as received: that payment is the move, and
 *    the Action resolves the item as moved in the same transaction. A transfer refunded or moved pays no
 *    checkout. So the same money is never counted twice, and no transfer item is left with no
 *    resolution: an unresolved one can be refunded or dismissed while its reference pays nothing, and
 *    moved once it pays a checkout, which then can only be one of its customer's, for its amount.
 *
 * Lock order, in the guards and in the Actions: the checkout rows, then the reference lock, then the
 * attention item. The checkout guard runs on a checkout row already locked by its update and locks no
 * item; the item guard takes its checkout before the reference lock and no checkout row after it.
 *
 * Rules for the Billing Actions that will write this table:
 *  - lock the subscription and the checkout(s) FOR UPDATE (2122's order), then take the reference lock
 *    (the expression above, through DB::select), then lock the item FOR UPDATE, then write. The guards
 *    take the reference lock too, but an UPDATE of an item locks the item's row before its guard runs:
 *    resolving a transfer item without taking the reference lock first can deadlock (40P01) with a
 *    payment that moves it;
 *  - lock the checkout FOR UPDATE before recording an item for it (the guard takes it FOR SHARE for
 *    missing buyer data, FOR KEY SHARE for a transfer; two transactions that each share-lock it and then
 *    update it deadlock, 40P01), as ConfirmPayment does anyway (subscription, then checkout);
 *  - a second click on «Đã nhận tiền» with the reference that already paid the checkout is that payment
 *    again, not a new transfer: the guard refuses the item (23514), so read the checkout and answer
 *    «đã áp dụng»; a different reference is a second transfer and gets its item;
 *  - a payment with a reference recorded as an unresolved transfer item is the move of that item: offer
 *    it only for a checkout of the item's customer and its amount (the checkout guard refuses any other,
 *    23514), and resolve the item as moved in the same transaction;
 *  - money for a cancelled checkout: set its «paid_cancelled» (the first time) and record the transfer
 *    item in one transaction; resolving the checkout's last open transfer item resolves its attention in
 *    the same transaction;
 *  - normalize the bank reference as for a checkout before writing it (a CHECK refuses one that is not),
 *    and turn 23505 on billing_attention_items_transfer_unique («this transfer is already recorded»)
 *    and the guards' 23514 into plain reasons for staff;
 *  - request the original invoice and resolve the buyer_details item as fixed in one transaction, after
 *    the account is put right;
 *  - write the Audit log on every item recorded and every resolution, naming the person.
 *
 * Departures from the step plan, each reported on the PR: a transfer may be recorded on a checkout in
 * any status (open and expired too: an under-payment cannot pay it, and no real transfer may be
 * impossible to record), and only through its checkout's gateway; resolutions are matched to the kind (a
 * transfer: refunded, moved or dismissed; buyer data: fixed); dismissed needs a note, and a dismissed
 * transfer no longer counts as recorded; moved, refunded and dismissed are checked against the paid
 * checkouts that the reference pays, moved for the same customer and amount, and a transfer item is
 * refused for a reference that already pays one; the checkout guard is replaced so that a payment
 * respects the items; fixed needs the original invoice; who resolved it is required; resolved_at and
 * created_at are set by the guard; updated_at is a column (the grant names it, as on 2121–2123); notes
 * are never blank. No moved_to_checkout_id: the checkout a transfer moved to is the one its reference
 * pays (UNIQUE gateway, gateway_ref on billing_checkouts), and the owner's answer on moving (refund only,
 * or moving too) is still open.
 *
 * Keys and indexes: the checkout key is served by (checkout_id, id) (the partial UNIQUE of open
 * buyer_details items does not serve a key: its predicate leaves rows out). created_by and resolved_by
 * have none: staff accounts are never deleted (listed in
 * tests/Feature/Infrastructure/ForeignKeyIndexCoverageTest.php). The other indexes: one transfer
 * recorded once among the items not dismissed (it also serves the checkout guard's read), one open
 * buyer_details item per checkout, and the staff queue (unresolved, oldest first, read in index order).
 *
 * app_user: SELECT and INSERT; UPDATE only on the resolution columns and updated_at; no DELETE (money
 * records are kept, spec §13.8 item 4).
 *
 * A new, empty table: its indexes are built inside this migration's transaction (CONCURRENTLY is for
 * existing tables). The foreign keys take a brief SHARE ROW EXCLUSIVE lock on billing_checkouts and
 * users (their writers wait, never their readers); replacing the checkout guard takes no table lock;
 * lock_timeout 5 s, in down() too (dropping takes ACCESS EXCLUSIVE on the same tables). No column of an
 * existing table changes. down() puts back, word for word, the checkout guard 2124 wrote, then drops the
 * table and its guard function. Once the Billing Actions write items, down() drops money records: it is
 * for a release that never wrote one.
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
            CREATE TABLE public.billing_attention_items (
                id              bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                ulid            char(26) NOT NULL,
                checkout_id     bigint NOT NULL REFERENCES public.billing_checkouts (id) ON DELETE RESTRICT,
                kind            varchar(16) NOT NULL,
                gateway         varchar(16) NULL,
                received_vnd    bigint NULL,
                bank_ref        varchar(80) NULL,
                note            varchar(500) NULL,
                created_by      bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                created_at      timestamptz NOT NULL DEFAULT now(),
                updated_at      timestamptz NOT NULL DEFAULT now(),
                resolved_at     timestamptz NULL,
                resolved_by     bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                resolution      varchar(16) NULL,
                resolution_note varchar(500) NULL,
                CONSTRAINT billing_attention_items_ulid_unique UNIQUE (ulid),
                CONSTRAINT billing_attention_items_kind_check CHECK (kind IN ('transfer', 'buyer_details')),
                CONSTRAINT billing_attention_items_gateway_check CHECK (gateway IN ('whmcs', 'self')),
                CONSTRAINT billing_attention_items_received_check CHECK (received_vnd > 0),
                -- printable ASCII only (no space of any kind, no full-width letter), as a checkout's reference
                CONSTRAINT billing_attention_items_bank_ref_check CHECK (bank_ref = upper(bank_ref) AND bank_ref ~ '^[!-~]+$'),
                -- a transfer carries its gateway, amount and reference; missing buyer data carries none
                CONSTRAINT billing_attention_items_transfer_check CHECK (
                    (kind = 'transfer') = (gateway IS NOT NULL)
                    AND (kind = 'transfer') = (received_vnd IS NOT NULL)
                    AND (kind = 'transfer') = (bank_ref IS NOT NULL)
                ),
                CONSTRAINT billing_attention_items_note_check CHECK (note ~ '[^[:space:]]'),
                CONSTRAINT billing_attention_items_resolution_kind_check CHECK (resolution IN ('refunded', 'moved', 'fixed', 'dismissed')),
                -- resolved exactly when it has a resolution; who resolved it and a note only with it
                CONSTRAINT billing_attention_items_resolved_check CHECK (
                    (resolved_at IS NULL) = (resolution IS NULL)
                    AND (resolved_by IS NULL OR resolved_at IS NOT NULL)
                    AND (resolution_note IS NULL OR resolved_at IS NOT NULL)
                ),
                -- a transfer is refunded, moved or dismissed; missing buyer data is fixed. Dismissed says why.
                CONSTRAINT billing_attention_items_resolution_check CHECK (
                    (resolution IS NULL OR (kind = 'transfer' AND resolution IN ('refunded', 'moved', 'dismissed'))
                        OR (kind = 'buyer_details' AND resolution = 'fixed'))
                    AND (resolution IS DISTINCT FROM 'dismissed' OR coalesce(resolution_note ~ '[^[:space:]]', false))
                ),
                CONSTRAINT billing_attention_items_resolution_note_check CHECK (resolution_note ~ '[^[:space:]]')
            );
            -- one transfer is recorded once, unless dismissed (recorded by mistake): it may then be recorded
            -- again, rightly
            CREATE UNIQUE INDEX billing_attention_items_transfer_unique ON public.billing_attention_items (gateway, bank_ref)
                WHERE kind = 'transfer' AND resolution IS DISTINCT FROM 'dismissed';
            CREATE UNIQUE INDEX billing_attention_items_one_open_buyer_details ON public.billing_attention_items (checkout_id)
                WHERE kind = 'buyer_details' AND resolved_at IS NULL;
            CREATE INDEX billing_attention_items_checkout_index ON public.billing_attention_items (checkout_id, id);
            -- the staff queue: unresolved, oldest first, read in index order
            CREATE INDEX billing_attention_items_queue_index ON public.billing_attention_items (created_at, id)
                WHERE resolved_at IS NULL;

            -- An item is born unresolved at the start of its transaction; a transfer comes through its
            -- checkout's gateway and is not one that already pays a checkout; missing buyer data is recorded
            -- only for a paid checkout with no original invoice (the checkout locked against an invoice being
            -- added); what it records never changes; it is resolved once, by someone, at the database's time,
            -- in a way that matches what happened to the money or the invoice; then it never changes, except
            -- who recorded or resolved it once that account is gone. A transfer's reference is read under the
            -- reference lock the checkout guard takes too (the checkout first, then that lock).
            CREATE FUNCTION public.billing_attention_item_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'resolved_at', 'resolved_by', 'resolution', 'resolution_note', 'created_by'];
                accounts text[] := ARRAY['created_by', 'resolved_by'];
                checkout_status text;
                checkout_gateway text;
                checkout_tenant bigint;
                paying_tenant bigint;
                paying_received bigint;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.resolved_at IS NOT NULL OR NEW.resolved_by IS NOT NULL OR NEW.resolution IS NOT NULL OR NEW.resolution_note IS NOT NULL THEN
                        RAISE EXCEPTION 'billing: an attention item is born unresolved' USING ERRCODE = 'check_violation';
                    END IF;
                    NEW.created_at := now();
                    IF NEW.kind = 'transfer' THEN
                        -- the checkout before the reference lock (its foreign key takes the same lock after)
                        SELECT c.gateway INTO checkout_gateway FROM public.billing_checkouts c WHERE c.id = NEW.checkout_id FOR KEY SHARE;
                        IF FOUND AND checkout_gateway <> NEW.gateway THEN
                            RAISE EXCEPTION 'billing: transfer % came through %, checkout % takes payment through %', NEW.bank_ref, NEW.gateway,
                                NEW.checkout_id, checkout_gateway USING ERRCODE = 'check_violation';
                        END IF;
                        PERFORM pg_advisory_xact_lock(hashtextextended('billing_reference:' || NEW.gateway || ':' || NEW.bank_ref, 0));
                        IF EXISTS (
                            SELECT 1 FROM public.billing_checkouts c
                            WHERE c.gateway = NEW.gateway AND c.gateway_ref = NEW.bank_ref AND c.status = 'paid'
                        ) THEN
                            RAISE EXCEPTION 'billing: transfer % already pays a checkout, it is that checkout''s money', NEW.bank_ref
                                USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    IF NEW.kind = 'buyer_details' THEN
                        -- against the invoice guard's FOR NO KEY UPDATE: an original requested meanwhile is seen
                        SELECT c.status INTO checkout_status FROM public.billing_checkouts c WHERE c.id = NEW.checkout_id FOR SHARE;
                        IF checkout_status IS DISTINCT FROM 'paid' THEN
                            RAISE EXCEPTION 'billing: checkout % is not paid, it has no invoice to wait for', NEW.checkout_id USING ERRCODE = 'check_violation';
                        END IF;
                        IF EXISTS (SELECT 1 FROM public.einvoices e WHERE e.checkout_id = NEW.checkout_id AND e.kind = 'original') THEN
                            RAISE EXCEPTION 'billing: checkout % has its original invoice requested already', NEW.checkout_id USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    RETURN NEW;
                END IF;

                IF OLD.resolved_at IS NOT NULL THEN
                    IF (to_jsonb(NEW) - accounts) IS DISTINCT FROM (to_jsonb(OLD) - accounts) THEN
                        RAISE EXCEPTION 'billing: attention item % is resolved for good', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                ELSE
                    IF (to_jsonb(NEW) - kept) IS DISTINCT FROM (to_jsonb(OLD) - kept) THEN
                        RAISE EXCEPTION 'billing: attention item % keeps what it records, only its resolution is written', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.resolution IS NULL THEN
                        IF NEW.resolved_at IS NOT NULL OR NEW.resolved_by IS NOT NULL OR NEW.resolution_note IS NOT NULL THEN
                            RAISE EXCEPTION 'billing: attention item % is resolved with its resolution, all at once', OLD.id USING ERRCODE = 'check_violation';
                        END IF;
                    ELSE
                        IF NEW.resolved_by IS NULL THEN
                            RAISE EXCEPTION 'billing: the resolution of attention item % names who made it', OLD.id USING ERRCODE = 'check_violation';
                        END IF;
                        NEW.resolved_at := clock_timestamp();
                        IF NEW.kind = 'transfer' THEN
                            -- the paid checkout this transfer's reference pays, read under the reference lock
                            PERFORM pg_advisory_xact_lock(hashtextextended('billing_reference:' || NEW.gateway || ':' || NEW.bank_ref, 0));
                            SELECT c.tenant_id, c.received_vnd INTO paying_tenant, paying_received FROM public.billing_checkouts c
                                WHERE c.gateway = NEW.gateway AND c.gateway_ref = NEW.bank_ref AND c.status = 'paid';
                            IF NEW.resolution = 'moved' THEN
                                SELECT c.tenant_id INTO checkout_tenant FROM public.billing_checkouts c WHERE c.id = NEW.checkout_id;
                                IF paying_tenant IS DISTINCT FROM checkout_tenant OR paying_received IS DISTINCT FROM NEW.received_vnd THEN
                                    RAISE EXCEPTION 'billing: transfer % pays no checkout of the same customer for its amount, it has not been moved', NEW.bank_ref
                                        USING ERRCODE = 'check_violation';
                                END IF;
                            ELSIF paying_tenant IS NOT NULL THEN
                                RAISE EXCEPTION 'billing: transfer % pays a checkout, it was moved, not %', NEW.bank_ref, NEW.resolution
                                    USING ERRCODE = 'check_violation';
                            END IF;
                        ELSIF NOT EXISTS (SELECT 1 FROM public.einvoices e WHERE e.checkout_id = NEW.checkout_id AND e.kind = 'original') THEN
                            RAISE EXCEPTION 'billing: checkout % has no original invoice yet, its buyer data is not fixed', NEW.checkout_id
                                USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                END IF;

                -- who recorded an item and who resolved it are cleared only once that account is gone
                IF NEW.created_by IS DISTINCT FROM OLD.created_by
                    AND (NEW.created_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.created_by)) THEN
                    RAISE EXCEPTION 'billing: attention item % keeps who recorded it', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.resolved_at IS NOT NULL AND NEW.resolved_by IS DISTINCT FROM OLD.resolved_by
                    AND (NEW.resolved_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.resolved_by)) THEN
                    RAISE EXCEPTION 'billing: attention item % keeps who resolved it', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_attention_items_guard BEFORE INSERT OR UPDATE ON public.billing_attention_items
                FOR EACH ROW EXECUTE FUNCTION public.billing_attention_item_guard();

            -- 2124's guard, with a payment checked against the transfer items of its reference.
            CREATE OR REPLACE FUNCTION public.billing_checkout_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'attention', 'attention_resolved_at', 'attention_resolved_by', 'created_by'];
                subscription_status text;
                item_checkout bigint;
                item_resolution text;
                item_received bigint;
                item_tenant bigint;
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
                -- a reference that comes to pay a checkout (a checkout is born open, so only an update does):
                -- under the reference lock the attention-item guard takes too, then read afresh, a transfer
                -- recorded as an item (not dismissed) pays it only while unresolved, and only a checkout of the
                -- item's customer for the amount the item records; the Action then resolves the item as moved
                IF NEW.status = 'paid' AND NEW.gateway_ref IS NOT NULL
                    AND (OLD.status, OLD.gateway_ref) IS DISTINCT FROM (NEW.status, NEW.gateway_ref) THEN
                    PERFORM pg_advisory_xact_lock(hashtextextended('billing_reference:' || NEW.gateway || ':' || NEW.gateway_ref, 0));
                    SELECT i.checkout_id, i.resolution, i.received_vnd, c.tenant_id INTO item_checkout, item_resolution, item_received, item_tenant
                    FROM public.billing_attention_items i JOIN public.billing_checkouts c ON c.id = i.checkout_id
                    WHERE i.kind = 'transfer' AND i.gateway = NEW.gateway AND i.bank_ref = NEW.gateway_ref
                        AND i.resolution IS DISTINCT FROM 'dismissed';
                    IF FOUND AND item_resolution IS NOT NULL THEN
                        RAISE EXCEPTION 'billing: transfer % was %, it pays no checkout', NEW.gateway_ref, item_resolution
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF FOUND AND (item_tenant <> NEW.tenant_id OR item_received <> NEW.received_vnd) THEN
                        RAISE EXCEPTION 'billing: transfer % waits as money of checkout %, it pays only a checkout of the same customer for the same amount',
                            NEW.gateway_ref, item_checkout USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END
            $fn$;

            REVOKE ALL ON public.billing_attention_items FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.billing_attention_items FROM app_user;
                    GRANT SELECT, INSERT ON public.billing_attention_items TO app_user;
                    GRANT UPDATE (resolved_at, resolved_by, resolution, resolution_note, updated_at) ON public.billing_attention_items TO app_user;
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
            -- the body 2124 wrote, before the table it reads goes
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

            DROP TABLE IF EXISTS public.billing_attention_items;
            DROP FUNCTION IF EXISTS public.billing_attention_item_guard();
            SQL);
    }
};
