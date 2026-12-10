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
 *    issued invoice of the same checkout (replaces_id). `ulid` is how staff screens and the issuer name
 *    a row (no bigint id leaves the app). The provider is Bkav (a CHECK: phase 1 issues by hand, phase 2
 *    by API, the same provider); its own reference comes later (NULL until the provider gives one, then
 *    unique per provider). The status moves requested → issued or failed, and failed → requested (asked
 *    again) or issued; issued is final. An issued invoice has its series (ký hiệu), number and issue time;
 *    who issued it is written with that time (NULL when the API issued it). The series is upper-case
 *    printable ASCII (its full format is not checked until ND 254/2026, which replaced ND 123/2020, is
 *    read: spec §12.5), the number 1..99 999 999, and a typed (provider, series, number) is never entered
 *    twice; the provider's reference and the lookup code are printable ASCII, the lookup link https. The
 *    buyer's invoice data at the time of purchase (name, tax code, address, e-mail: only what an invoice
 *    needs) is a JSON object of at most 4 KB, frozen. An adjustment carries its signed amounts before tax
 *    and of tax; an original or a replacement carries neither (it bills the checkout's totals).
 *    No site_id (the checkout's): platform-wide (D6), like billing_checkout_lines, so no row-level
 *    security and nothing to except in tests/Feature/Tenancy/RlsCoverageTest.php. Only the Billing
 *    module names this table (tests/Arch/BillingMoneyTablesChokepointTest.php).
 *
 * The guard holds, for every writer, what a column CHECK cannot see (spec §13.3, COUNCIL item 9 on #1312):
 *  - billing_einvoice_guard (BEFORE INSERT OR UPDATE): an invoice is born requested, for a paid checkout
 *    (paid is final, 2122, so it stays paid). The checkout row is locked (FOR NO KEY UPDATE), so the
 *    invoices of one checkout are added one after the other, the checkout before the invoice (the order
 *    every writer takes them). A replacement or an adjustment points to an issued invoice of the same
 *    checkout; an invoice that has been replaced is adjusted no more (its replacement is), and is
 *    replaced only once (a partial UNIQUE). What an invoice is never changes: id, ulid, checkout, kind,
 *    what it replaces, provider, buyer data, adjustment amounts and created_at. The provider's reference
 *    and the stored XML are set once. Status moves only as above; an issued invoice is final except its
 *    XML key (set once) and who issued it, cleared only once that account is gone (the foreign key's
 *    SET NULL, the 2110 rule), so a number can never be typed again over an issued one (spec §13.3).
 *
 * Rules for the Billing Actions that will write this table:
 *  - lock the checkout (FOR UPDATE or FOR NO KEY UPDATE) before any invoice of it, never an invoice
 *    first: the guard takes the checkout before the invoice a new row points to, so the other order
 *    deadlocks (40P01);
 *  - request the original invoice in the transaction that applies the payment (ApplyPaidCheckout), so
 *    every paid checkout has one; the database holds at most one, not at least one;
 *  - copy the buyer data from billing_accounts at that moment, only what an invoice needs;
 *  - retry a failed request on the same row (failed → requested or issued), never with a new row: a
 *    checkout has one original, and an invoice one replacement;
 *  - normalize what staff type before writing it (series upper case, no space; reference and lookup
 *    code trimmed, printable ASCII) and turn the refusals (23505 on a number already entered, 23514 with
 *    the guard's message) into plain reasons for staff;
 *  - have staff check the series, number and lookup code before marking an invoice issued: the database
 *    refuses any change once it is issued; a wrong one is corrected by a replacement or an adjustment
 *    invoice, as the law has it;
 *  - write the Audit log when staff type a number or a lookup code (spec §13.3), and e-mail the
 *    customer only after the transaction commits;
 *  - an adjustment's amounts are signed (a reduction is negative); keeping the checkout's invoiced total
 *    at or above zero across its adjustments is the Action's check, not the schema's.
 *
 * Departures from the step plan, each reported on the PR: the adjustment CHECK checks each amount on
 * its own (the plan's form lets an original carry one adjustment amount); one replacement per invoice
 * and no adjustment of a replaced invoice; the guard locks the checkout; the provider's reference set
 * once; printable ASCII on the reference, series and lookup code, and an upper-case series; who issued
 * an invoice only on an issued one; the id frozen and UPDATE granted per column, not on the table.
 *
 * Keys and indexes: the checkout key is served by (checkout_id, id) (the partial UNIQUE of originals
 * does not serve a key: its predicate leaves rows out), the self key by (replaces_id) for the rows that
 * have one. issued_by has none: staff accounts are never deleted (listed in
 * tests/Feature/Infrastructure/ForeignKeyIndexCoverageTest.php). The other index is the staff queue of
 * invoices to issue (requested, then failed, oldest first).
 *
 * app_user: SELECT and INSERT; UPDATE only on the provider's reference, series, number, status, issue
 * time, who issued it, lookup code and link, XML key and updated_at; no DELETE (accounting records are
 * kept, spec §13.8 item 4).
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
                -- issued exactly when it has an issue time, with its series and number; who issued it
                -- only with that time
                CONSTRAINT einvoices_issued_check CHECK (status <> 'issued' OR (series IS NOT NULL AND number IS NOT NULL)),
                CONSTRAINT einvoices_issued_at_check CHECK ((status = 'issued') = (issued_at IS NOT NULL) AND (issued_by IS NULL OR issued_at IS NOT NULL)),
                -- each amount on its own: an original or a replacement carries neither
                CONSTRAINT einvoices_adjust_check CHECK (
                    (kind = 'adjustment') = (adjust_net_vnd IS NOT NULL)
                    AND (kind = 'adjustment') = (adjust_vat_vnd IS NOT NULL)
                )
            );
            CREATE UNIQUE INDEX einvoices_one_original ON public.einvoices (checkout_id) WHERE kind = 'original';
            CREATE UNIQUE INDEX einvoices_one_replacement ON public.einvoices (replaces_id) WHERE kind = 'replacement';
            CREATE INDEX einvoices_checkout_index ON public.einvoices (checkout_id, id);
            CREATE INDEX einvoices_replaces_index ON public.einvoices (replaces_id) WHERE replaces_id IS NOT NULL;
            CREATE INDEX einvoices_queue_index ON public.einvoices (status, created_at, id) WHERE status IN ('requested', 'failed');

            -- An invoice is born requested, for a paid checkout (locked, so the invoices of one checkout
            -- are added one after the other); a replacement or an adjustment points to an issued invoice of
            -- that checkout, not one already replaced; what it is never changes; its reference and XML are
            -- set once; it moves only forward, and once issued changes only its XML key and who issued it.
            CREATE FUNCTION public.billing_einvoice_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'xml_key', 'issued_by'];
                checkout_status text;
                replaced_checkout bigint;
                replaced_status text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- the CHECKs then keep a requested invoice without an issue time or who issued it
                    IF NEW.status <> 'requested' THEN
                        RAISE EXCEPTION 'billing: an invoice is born requested, not %', NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    -- the checkout before the invoice: two invoices of one checkout are added one after the
                    -- other, and the second sees the first (a replacement it must not adjust past)
                    SELECT c.status INTO checkout_status FROM public.billing_checkouts c WHERE c.id = NEW.checkout_id FOR NO KEY UPDATE;
                    IF checkout_status IS DISTINCT FROM 'paid' THEN
                        RAISE EXCEPTION 'billing: checkout % is not paid, it has no invoice', NEW.checkout_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.replaces_id IS NOT NULL THEN
                        SELECT e.checkout_id, e.status INTO replaced_checkout, replaced_status FROM public.einvoices e WHERE e.id = NEW.replaces_id;
                        IF replaced_checkout IS DISTINCT FROM NEW.checkout_id THEN
                            RAISE EXCEPTION 'billing: invoice % is not an invoice of checkout %', NEW.replaces_id, NEW.checkout_id USING ERRCODE = 'check_violation';
                        END IF;
                        IF replaced_status <> 'issued' THEN
                            RAISE EXCEPTION 'billing: invoice % is %, only an issued invoice is replaced or adjusted', NEW.replaces_id, replaced_status
                                USING ERRCODE = 'check_violation';
                        END IF;
                        -- a second replacement is the partial UNIQUE's; an adjustment goes to the replacement
                        IF NEW.kind = 'adjustment' AND EXISTS (
                            SELECT 1 FROM public.einvoices e WHERE e.replaces_id = NEW.replaces_id AND e.kind = 'replacement'
                        ) THEN
                            RAISE EXCEPTION 'billing: invoice % has been replaced, adjust its replacement', NEW.replaces_id USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.id, NEW.ulid, NEW.checkout_id, NEW.kind, NEW.replaces_id, NEW.provider, NEW.buyer_snapshot,
                    NEW.adjust_net_vnd, NEW.adjust_vat_vnd, NEW.created_at)
                    IS DISTINCT FROM (OLD.id, OLD.ulid, OLD.checkout_id, OLD.kind, OLD.replaces_id, OLD.provider, OLD.buyer_snapshot,
                    OLD.adjust_net_vnd, OLD.adjust_vat_vnd, OLD.created_at) THEN
                    RAISE EXCEPTION 'billing: invoice % keeps what it is for, its buyer and its amounts', OLD.id USING ERRCODE = 'check_violation';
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
                -- a number, series, lookup code or issue time is never typed again over an issued invoice
                IF OLD.status = 'issued' AND (to_jsonb(NEW) - kept) IS DISTINCT FROM (to_jsonb(OLD) - kept) THEN
                    RAISE EXCEPTION 'billing: invoice % is issued for good, only its XML can be added', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                -- who issued it is written when it is issued, and cleared only once that account is gone
                IF OLD.status = 'issued' AND NEW.issued_by IS DISTINCT FROM OLD.issued_by
                    AND (NEW.issued_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.issued_by)) THEN
                    RAISE EXCEPTION 'billing: invoice % keeps who issued it', OLD.id USING ERRCODE = 'check_violation';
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
                    GRANT UPDATE (provider_ref, series, number, status, issued_at, issued_by, lookup_code, lookup_url, xml_key, updated_at)
                        ON public.einvoices TO app_user;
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
