<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The e-invoices of paid checkouts, and in phase 1 the staff queue of invoices to issue by hand on Bkav
 * (docs/notes/billing-pricing-spec.md §2.2 e, §13.3; issue #1312). Nothing writes this table yet: the
 * writers are Billing Actions running on the platform host, as app_user, with no website context.
 *
 *  - einvoices — one e-invoice of a paid checkout: an original, or a replacement or adjustment of an
 *    issued original or replacement of the same checkout (replaces_id; an adjustment is never replaced
 *    or adjusted itself). `ulid` is how staff screens and the issuer name a row (no bigint id leaves the
 *    app). The provider is Bkav (a CHECK: phase 1 issues by hand, phase 2 by API, the same provider); its
 *    own reference comes later (NULL until the provider gives one, then unique per provider). The status
 *    moves requested → issued or failed, and failed → requested (asked again) or issued; issued is final.
 *    An issued invoice has its series (ký hiệu), number and issue time (at most 5 minutes ahead of the
 *    database's clock, for a provider's clock that runs fast); who issued it is written with that time (NULL when the API issued it). The series is upper-case printable ASCII
 *    (its full format is not checked until ND 254/2026, which replaced ND 123/2020, is read: spec §12.5),
 *    the number 1..99 999 999, and a typed (provider, series, number) is never entered twice; the
 *    provider's reference and the lookup code are printable ASCII, the lookup link https. The buyer's
 *    invoice data (a JSON object of at most 4 KB, with the keys of billing_accounts: buyer_kind person or
 *    company, buyer_name and invoice_email not blank, and for a company tax_code and address) can be put
 *    right while the invoice is requested or failed, and is frozen once it is issued. An adjustment
 *    carries its signed amounts before tax and of tax, both zero when it puts right information only
 *    (the buyer's tax code or address, a description); an original or a replacement carries neither (it
 *    bills the checkout's totals).
 *    No site_id (the checkout's): platform-wide (D6), like billing_checkout_lines, so no row-level
 *    security and nothing to except in tests/Feature/Tenancy/RlsCoverageTest.php. Only the Billing
 *    module names this table (tests/Arch/BillingMoneyTablesChokepointTest.php).
 *
 * The guard holds, for every writer, what a column CHECK cannot see (spec §13.3, COUNCIL item 9 on #1312):
 *  - billing_einvoice_guard (BEFORE INSERT OR UPDATE): an invoice is born requested and uncorrected, for a
 *    paid checkout (paid is final, 2122, so it stays paid). The checkout row is locked (FOR NO KEY UPDATE)
 *    when an invoice is added, and when a replacement or an adjustment moves to requested or issued, so
 *    the invoices of one checkout are weighed one after the other, the checkout before the invoice. One
 *    invoice is never replaced and adjusted at once: a replacement and an adjustment of the same invoice
 *    are refused while the other is requested or issued (a failed one counts for nothing), checked
 *    whenever either is added or asked again; so an adjustment is never issued once its invoice is
 *    replaced. The adjustments of a checkout never take its invoiced amount, before tax or of tax, below
 *    zero: counting those requested or issued when one is added or asked again, and those issued when one
 *    is issued. What an invoice is never changes: id, ulid, checkout, kind, what it replaces, provider,
 *    adjustment amounts and created_at. The provider's reference and the stored XML are set once. Status
 *    moves only as above. An issued invoice is final except its XML key (set once), who issued it and who
 *    corrected it (each cleared only once that account is gone: the foreign key's SET NULL, the 2110
 *    rule), a lookup code or link left out at issue (filled in once each, not a correction; once given,
 *    never cleared), and one correction: its series, number, lookup code and lookup link can be typed
 *    again once, naming who did it; the guard itself records the values it replaced (corrected_from) and
 *    when (corrected_at), so neither can be written by hand, and a second correction is refused.
 *
 * Rules for the Billing Actions that will write this table:
 *  - lock the checkout (FOR UPDATE or FOR NO KEY UPDATE) before any invoice of it, never an invoice
 *    first: the guard takes the checkout when an invoice is added or a replacement or an adjustment moves
 *    to requested or issued, after the invoice row an UPDATE has already locked, so an Action that took
 *    the invoice first deadlocks (40P01) against one that took the checkout first. One shared helper
 *    locks the checkout, then the invoice, and every invoice UPDATE goes through it, one invoice per
 *    statement; a bulk «ask again» locks all its checkouts first, in id order; a 40P01 is retried;
 *  - run at READ COMMITTED (never REPEATABLE READ or SERIALIZABLE): the guard's checks after the lock
 *    wait must see what the other writer committed;
 *  - request the original invoice in the transaction that applies the payment (ApplyPaidCheckout), so
 *    every paid checkout has one; the database holds at most one, not at least one;
 *  - copy the buyer data from billing_accounts at that moment, only what an invoice needs, under the
 *    same keys (buyer_kind, buyer_name, tax_code, address, invoice_email);
 *  - retry a failed request on the same row (failed → requested or issued), never with a new original: a
 *    checkout has one original; a failed replacement or adjustment may be left failed and another asked;
 *  - normalize what staff type before writing it (series upper case, no space; reference and lookup
 *    code trimmed, printable ASCII) and turn the refusals (23505 on a number already entered, 23514 with
 *    the guard's message) into plain reasons for staff;
 *  - have staff check the series, number, lookup code and link against Bkav before marking an invoice
 *    issued: once issued they can be put right only once (the correction), and a wrong legal invoice is
 *    corrected by a replacement or an adjustment invoice (an adjustment of zero amounts for information
 *    only), as the law has it. Two invoices typed with each other's numbers cannot be swapped by the
 *    correction (the UNIQUE is checked per row, and a stop-gap number would use the one correction up):
 *    that case goes to the admin runbook;
 *  - write the Audit log when staff type a number or a lookup code, and when they correct one (spec
 *    §13.3), and e-mail the customer only after the transaction commits;
 *  - read invoices on the website side («Thanh toán & hóa đơn») only through billing_checkouts, filtered
 *    by its tenant_id and, for a website's checkouts, its site_id (account-wide checkouts have none): this
 *    table has no site_id, no row-level security and holds the buyer's personal data; look a client ulid
 *    up only inside that filter.
 *
 * Departures from the step plan, each reported on the PR: the adjustment CHECK checks each amount on
 * its own (the plan's form lets an original carry one adjustment amount), and an adjustment may be zero
 * (information only);
 * replacements and adjustments only of an original or a replacement; one live replacement per invoice
 * (a failed one does not count) and never a live replacement and a live adjustment of one invoice; the
 * adjustments never take the checkout's invoiced amount below zero; the guard locks the checkout; the
 * provider's reference set once; printable ASCII on the reference, series and lookup code, and an
 * upper-case series; who issued an invoice only on an issued one; no issue time more than 5 minutes
 * ahead; the buyer's data keyed as in billing_accounts and editable until issued; one recorded
 * correction of an issued invoice's series, number, lookup code and link, and a lookup code or link
 * left out at issue filled in once (the spec says an issued number is never typed again); the id frozen
 * and UPDATE granted per column, not on the table.
 *
 * Keys and indexes: the checkout key is served by (checkout_id, id) (the partial UNIQUE of originals
 * does not serve a key: its predicate leaves rows out), the self key by (replaces_id) for the rows that
 * have one. issued_by and corrected_by have none: staff accounts are never deleted (listed in
 * tests/Feature/Infrastructure/ForeignKeyIndexCoverageTest.php). The other index is the staff queue of
 * invoices to issue: WHERE status IN ('requested', 'failed') ORDER BY status DESC, created_at, id
 * (requested, then failed, oldest first) is read in index order.
 *
 * app_user: SELECT and INSERT; UPDATE only on the provider's reference, series, number, status, issue
 * time, who issued it, lookup code and link, XML key, buyer data, who corrected it and updated_at (the
 * guard writes corrected_at and corrected_from, never the app); no DELETE (accounting records are kept,
 * spec §13.8 item 4).
 *
 * A new, empty table: its indexes are built inside this migration's transaction (CONCURRENTLY is for
 * existing tables). The foreign keys take a brief SHARE ROW EXCLUSIVE lock on billing_checkouts and
 * users (their writers wait, never their readers); lock_timeout 5 s, in down() too (dropping takes
 * ACCESS EXCLUSIVE on the same tables). No column of an existing table changes. down() drops the table
 * and its guard function. Once the Billing Actions write invoices, down() drops accounting records: it
 * is for a release that never wrote one.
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
            CREATE TABLE public.einvoices (
                id             bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                ulid           char(26) NOT NULL,
                checkout_id    bigint NOT NULL REFERENCES public.billing_checkouts (id) ON DELETE RESTRICT,
                kind           varchar(12) NOT NULL,
                replaces_id    bigint NULL REFERENCES public.einvoices (id) ON DELETE RESTRICT,
                provider       varchar(16) NOT NULL,
                provider_ref   varchar(80) NULL,
                series         varchar(12) NULL,
                number         integer NULL,
                status         varchar(10) NOT NULL,
                issued_at      timestamptz NULL,
                issued_by      bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                lookup_code    varchar(40) NULL,
                lookup_url     varchar(500) NULL,
                xml_key        varchar(255) NULL,
                buyer_snapshot jsonb NOT NULL,
                adjust_net_vnd bigint NULL,
                adjust_vat_vnd bigint NULL,
                corrected_at   timestamptz NULL,
                corrected_by   bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                corrected_from jsonb NULL,
                created_at     timestamptz NOT NULL DEFAULT now(),
                updated_at     timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT einvoices_ulid_unique UNIQUE (ulid),
                -- a typed number is never entered twice; NULLs are distinct (requested invoices have none)
                CONSTRAINT einvoices_number_unique UNIQUE (provider, series, number),
                CONSTRAINT einvoices_provider_ref_unique UNIQUE (provider, provider_ref),
                CONSTRAINT einvoices_kind_check CHECK (kind IN ('original', 'replacement', 'adjustment')),
                CONSTRAINT einvoices_replaces_check CHECK ((kind = 'original') = (replaces_id IS NULL)),
                CONSTRAINT einvoices_provider_check CHECK (provider IN ('bkav')),
                -- printable ASCII only (no space of any kind, no full-width letter): one spelling per value
                CONSTRAINT einvoices_provider_ref_check CHECK (provider_ref ~ '^[!-~]+$'),
                CONSTRAINT einvoices_series_check CHECK (series = upper(series) AND series ~ '^[!-~]+$'),
                CONSTRAINT einvoices_number_check CHECK (number BETWEEN 1 AND 99999999),
                CONSTRAINT einvoices_status_check CHECK (status IN ('requested', 'issued', 'failed')),
                CONSTRAINT einvoices_lookup_code_check CHECK (lookup_code ~ '^[!-~]+$'),
                CONSTRAINT einvoices_lookup_url_check CHECK (lookup_url LIKE 'https://%'),
                CONSTRAINT einvoices_buyer_snapshot_check CHECK (jsonb_typeof(buyer_snapshot) = 'object' AND octet_length(buyer_snapshot::text) <= 4096),
                -- the keys of billing_accounts (2121): who the buyer is, by name, and where the invoice goes;
                -- a company with its tax code and address. coalesce: a missing key is a refusal, not NULL.
                CONSTRAINT einvoices_buyer_snapshot_keys_check CHECK (coalesce(
                    buyer_snapshot ->> 'buyer_kind' IN ('person', 'company')
                    AND jsonb_typeof(buyer_snapshot -> 'buyer_name') = 'string' AND buyer_snapshot ->> 'buyer_name' ~ '[^[:space:]]'
                    AND jsonb_typeof(buyer_snapshot -> 'invoice_email') = 'string' AND buyer_snapshot ->> 'invoice_email' ~ '[^[:space:]]'
                    AND (buyer_snapshot ->> 'buyer_kind' = 'person' OR (
                        jsonb_typeof(buyer_snapshot -> 'tax_code') = 'string' AND buyer_snapshot ->> 'tax_code' ~ '[^[:space:]]'
                        AND jsonb_typeof(buyer_snapshot -> 'address') = 'string' AND buyer_snapshot ->> 'address' ~ '[^[:space:]]'
                    )),
                    false
                )),
                -- issued exactly when it has an issue time, with its series and number; who issued it
                -- only with that time
                CONSTRAINT einvoices_issued_check CHECK (status <> 'issued' OR (series IS NOT NULL AND number IS NOT NULL)),
                CONSTRAINT einvoices_issued_at_check CHECK ((status = 'issued') = (issued_at IS NOT NULL) AND (issued_by IS NULL OR issued_at IS NOT NULL)),
                -- each amount on its own: an original or a replacement carries neither
                -- (both zero: an adjustment of information only, the way left once an invoice is adjusted)
                CONSTRAINT einvoices_adjust_check CHECK (
                    (kind = 'adjustment') = (adjust_net_vnd IS NOT NULL)
                    AND (kind = 'adjustment') = (adjust_vat_vnd IS NOT NULL)
                )
            );
            CREATE UNIQUE INDEX einvoices_one_original ON public.einvoices (checkout_id) WHERE kind = 'original';
            -- a failed replacement does not stand in the way of another (asking it again then hits this)
            CREATE UNIQUE INDEX einvoices_one_replacement ON public.einvoices (replaces_id) WHERE kind = 'replacement' AND status <> 'failed';
            CREATE INDEX einvoices_checkout_index ON public.einvoices (checkout_id, id);
            CREATE INDEX einvoices_replaces_index ON public.einvoices (replaces_id) WHERE replaces_id IS NOT NULL;
            -- the staff queue: requested, then failed, oldest first, read in index order
            CREATE INDEX einvoices_queue_index ON public.einvoices (status DESC, created_at, id) WHERE status IN ('requested', 'failed');

            -- An invoice is born requested and uncorrected, for a paid checkout; a replacement or an
            -- adjustment points to an issued original or replacement of that checkout; the checkout is locked
            -- while one is added or a replacement or an adjustment moves to requested or issued, and then one
            -- invoice is never replaced and adjusted at once and the adjustments never take the checkout's
            -- invoiced amount below zero; what it is never changes; its reference and XML are set once; it
            -- moves only forward, never issued more than 5 minutes ahead, and once issued changes only its
            -- XML key, who issued or corrected it, a lookup code or link left out (filled in once), and once
            -- its series, number, lookup code and link (the correction).
            CREATE FUNCTION public.billing_einvoice_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'xml_key', 'issued_by', 'corrected_by'];
                correcting boolean := false;
                -- moves to requested or issued from nothing (added) or from failed (asked again)
                goes_live boolean := NEW.status <> 'failed' AND (TG_OP = 'INSERT' OR OLD.status = 'failed');
                goes_issued boolean := TG_OP = 'UPDATE' AND NEW.status = 'issued' AND OLD.status <> 'issued';
                checkout_status text;
                checkout_net bigint;
                checkout_vat bigint;
                replaced_checkout bigint;
                replaced_status text;
                replaced_kind text;
                adjusted_net numeric;
                adjusted_vat numeric;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- the CHECKs then keep a requested invoice without an issue time or who issued it
                    IF NEW.status <> 'requested' THEN
                        RAISE EXCEPTION 'billing: an invoice is born requested, not %', NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.corrected_at IS NOT NULL OR NEW.corrected_by IS NOT NULL OR NEW.corrected_from IS NOT NULL THEN
                        RAISE EXCEPTION 'billing: an invoice is born uncorrected' USING ERRCODE = 'check_violation';
                    END IF;
                ELSE
                    IF (NEW.id, NEW.ulid, NEW.checkout_id, NEW.kind, NEW.replaces_id, NEW.provider, NEW.adjust_net_vnd,
                        NEW.adjust_vat_vnd, NEW.created_at)
                        IS DISTINCT FROM (OLD.id, OLD.ulid, OLD.checkout_id, OLD.kind, OLD.replaces_id, OLD.provider, OLD.adjust_net_vnd,
                        OLD.adjust_vat_vnd, OLD.created_at) THEN
                        RAISE EXCEPTION 'billing: invoice % keeps what it is for and its amounts', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF (OLD.provider_ref IS NOT NULL AND NEW.provider_ref IS DISTINCT FROM OLD.provider_ref)
                        OR (OLD.xml_key IS NOT NULL AND NEW.xml_key IS DISTINCT FROM OLD.xml_key) THEN
                        RAISE EXCEPTION 'billing: invoice % keeps its provider reference and its XML once set', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'requested' AND NEW.status IN ('issued', 'failed'))
                        OR (OLD.status = 'failed' AND NEW.status IN ('requested', 'issued'))
                    ) THEN
                        RAISE EXCEPTION 'billing: invoice % cannot move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.status = 'issued' THEN
                        -- a lookup code or link left out at issue is filled in once, which is no correction;
                        -- once given it is never cleared (so filled in once only)
                        IF (OLD.lookup_code IS NOT NULL AND NEW.lookup_code IS NULL) OR (OLD.lookup_url IS NOT NULL AND NEW.lookup_url IS NULL) THEN
                            RAISE EXCEPTION 'billing: invoice % keeps its lookup code and link once given', OLD.id USING ERRCODE = 'check_violation';
                        END IF;
                        IF OLD.lookup_code IS NULL THEN
                            kept := kept || ARRAY['lookup_code'];
                        END IF;
                        IF OLD.lookup_url IS NULL THEN
                            kept := kept || ARRAY['lookup_url'];
                        END IF;
                        -- one correction of what staff typed, recorded by the guard (never by the writer)
                        correcting := (NEW.series, NEW.number) IS DISTINCT FROM (OLD.series, OLD.number)
                            OR (OLD.lookup_code IS NOT NULL AND NEW.lookup_code IS DISTINCT FROM OLD.lookup_code)
                            OR (OLD.lookup_url IS NOT NULL AND NEW.lookup_url IS DISTINCT FROM OLD.lookup_url);
                        IF correcting THEN
                            IF OLD.corrected_at IS NOT NULL THEN
                                RAISE EXCEPTION 'billing: invoice % has been corrected once, it is not corrected again', OLD.id USING ERRCODE = 'check_violation';
                            END IF;
                            IF NEW.corrected_by IS NULL THEN
                                RAISE EXCEPTION 'billing: the correction of invoice % names who made it', OLD.id USING ERRCODE = 'check_violation';
                            END IF;
                            NEW.corrected_from := jsonb_build_object('series', OLD.series, 'number', OLD.number, 'lookup_code', OLD.lookup_code,
                                'lookup_url', OLD.lookup_url);
                            NEW.corrected_at := clock_timestamp();
                            kept := kept || ARRAY['series', 'number', 'lookup_code', 'lookup_url', 'corrected_at', 'corrected_from'];
                        END IF;
                        -- the issue time, buyer data and the rest are never typed again
                        IF (to_jsonb(NEW) - kept) IS DISTINCT FROM (to_jsonb(OLD) - kept) THEN
                            RAISE EXCEPTION 'billing: invoice % is issued for good, only its XML can be added', OLD.id USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    IF NOT correcting AND (NEW.corrected_at, NEW.corrected_from) IS DISTINCT FROM (OLD.corrected_at, OLD.corrected_from) THEN
                        RAISE EXCEPTION 'billing: invoice % records a correction only when one is made', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    -- who issued it is written when it is issued, who corrected it with the correction; each is
                    -- cleared only once that account is gone
                    IF OLD.status = 'issued' AND NEW.issued_by IS DISTINCT FROM OLD.issued_by
                        AND (NEW.issued_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.issued_by)) THEN
                        RAISE EXCEPTION 'billing: invoice % keeps who issued it', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NOT correcting AND NEW.corrected_by IS DISTINCT FROM OLD.corrected_by
                        AND (NEW.corrected_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.corrected_by)) THEN
                        RAISE EXCEPTION 'billing: invoice % keeps who corrected it', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    -- 5 minutes for a provider's clock that runs fast; a wrong day or time zone is still refused
                    IF goes_issued AND NEW.issued_at > clock_timestamp() + interval '5 minutes' THEN
                        RAISE EXCEPTION 'billing: invoice % cannot be issued in the future', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                -- the checkout before the invoice: the invoices of one checkout are weighed one after the
                -- other, and each sees what the one before it committed
                IF TG_OP = 'INSERT' OR (NEW.kind <> 'original' AND (goes_live OR goes_issued)) THEN
                    SELECT c.status, c.net_vnd, c.vat_vnd INTO checkout_status, checkout_net, checkout_vat
                        FROM public.billing_checkouts c WHERE c.id = NEW.checkout_id FOR NO KEY UPDATE;
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF checkout_status IS DISTINCT FROM 'paid' THEN
                        RAISE EXCEPTION 'billing: checkout % is not paid, it has no invoice', NEW.checkout_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.replaces_id IS NOT NULL THEN
                        SELECT e.checkout_id, e.status, e.kind INTO replaced_checkout, replaced_status, replaced_kind
                            FROM public.einvoices e WHERE e.id = NEW.replaces_id;
                        IF replaced_checkout IS DISTINCT FROM NEW.checkout_id THEN
                            RAISE EXCEPTION 'billing: invoice % is not an invoice of checkout %', NEW.replaces_id, NEW.checkout_id USING ERRCODE = 'check_violation';
                        END IF;
                        IF replaced_status <> 'issued' THEN
                            RAISE EXCEPTION 'billing: invoice % is %, only an issued invoice is replaced or adjusted', NEW.replaces_id, replaced_status
                                USING ERRCODE = 'check_violation';
                        END IF;
                        -- an adjustment bills no totals of its own: a wrong one is put right by another adjustment
                        IF replaced_kind = 'adjustment' THEN
                            RAISE EXCEPTION 'billing: invoice % is an adjustment, adjust the invoice it adjusts', NEW.replaces_id USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                END IF;
                -- never a replacement and an adjustment of one invoice at once (a failed one counts for
                -- nothing; a second live replacement is the partial UNIQUE's), checked whenever either goes
                -- live, so an adjustment is never issued past its invoice's replacement
                IF goes_live AND NEW.kind = 'adjustment' AND EXISTS (
                    SELECT 1 FROM public.einvoices e WHERE e.replaces_id = NEW.replaces_id AND e.kind = 'replacement' AND e.status <> 'failed'
                ) THEN
                    RAISE EXCEPTION 'billing: invoice % has been replaced, adjust its replacement', NEW.replaces_id USING ERRCODE = 'check_violation';
                END IF;
                IF goes_live AND NEW.kind = 'replacement' AND EXISTS (
                    SELECT 1 FROM public.einvoices e WHERE e.replaces_id = NEW.replaces_id AND e.kind = 'adjustment' AND e.status <> 'failed'
                ) THEN
                    RAISE EXCEPTION 'billing: invoice % has an adjustment, adjust it again instead of replacing it', NEW.replaces_id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- the adjustments never take the checkout's invoiced amount below zero: those that may still be
                -- issued when one goes live, those issued when one is issued (this row is not counted yet)
                IF goes_live AND NEW.kind = 'adjustment' THEN
                    SELECT coalesce(sum(e.adjust_net_vnd), 0), coalesce(sum(e.adjust_vat_vnd), 0) INTO adjusted_net, adjusted_vat
                        FROM public.einvoices e WHERE e.checkout_id = NEW.checkout_id AND e.kind = 'adjustment' AND e.status <> 'failed';
                    IF checkout_net + adjusted_net + NEW.adjust_net_vnd < 0 OR checkout_vat + adjusted_vat + NEW.adjust_vat_vnd < 0 THEN
                        RAISE EXCEPTION 'billing: the adjustments of checkout % would take its invoiced amount below zero', NEW.checkout_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF goes_issued AND NEW.kind = 'adjustment' THEN
                    SELECT coalesce(sum(e.adjust_net_vnd), 0), coalesce(sum(e.adjust_vat_vnd), 0) INTO adjusted_net, adjusted_vat
                        FROM public.einvoices e WHERE e.checkout_id = NEW.checkout_id AND e.kind = 'adjustment' AND e.status = 'issued';
                    IF checkout_net + adjusted_net + NEW.adjust_net_vnd < 0 OR checkout_vat + adjusted_vat + NEW.adjust_vat_vnd < 0 THEN
                        RAISE EXCEPTION 'billing: the issued adjustments of checkout % would take its invoiced amount below zero', NEW.checkout_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER einvoices_guard BEFORE INSERT OR UPDATE ON public.einvoices
                FOR EACH ROW EXECUTE FUNCTION public.billing_einvoice_guard();

            REVOKE ALL ON public.einvoices FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.einvoices FROM app_user;
                    GRANT SELECT, INSERT ON public.einvoices TO app_user;
                    GRANT UPDATE (provider_ref, series, number, status, issued_at, issued_by, lookup_code, lookup_url, xml_key,
                        buyer_snapshot, corrected_by, updated_at) ON public.einvoices TO app_user;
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
            DROP TABLE IF EXISTS public.einvoices;
            DROP FUNCTION IF EXISTS public.billing_einvoice_guard();
            SQL);
    }
};
