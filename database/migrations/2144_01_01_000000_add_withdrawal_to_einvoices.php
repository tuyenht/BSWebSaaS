<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who withdrew a request for a replacement or an adjustment invoice, when and why (einvoices, 2123), for the
 * staff list of withdrawn requests. Until now only the Audit log said so, and a withdrawn request could not be
 * told from one the issuer failed: both are `failed`.
 *
 *  - withdrawn_at, withdrawn_by (the staff account, SET NULL once it is gone) and withdrawn_reason (1 to 500
 *    characters, not blank). The time and the reason are set together, the person only with them, and an
 *    original has none of them (CHECKs).
 *  - billing_einvoice_guard (2123's, replaced; the rest of its body is unchanged): an invoice is born not
 *    withdrawn. The three are written only by the update that moves a requested replacement or adjustment to
 *    failed, which then names the person and the reason; the guard sets withdrawn_at itself (the database's
 *    clock at the row), as it sets corrected_at, so no writer chooses it. After that they never change, also
 *    once the invoice is recorded as issued; withdrawn_by is cleared only once that account is gone, on an
 *    issued invoice too. A withdrawn request is never asked for again (failed to requested is refused). An
 *    issuer's own failure sets none of the three.
 *  - app_user may UPDATE withdrawn_by and withdrawn_reason, not withdrawn_at.
 *
 * withdrawn_by has no index, as issued_by: staff accounts are never deleted (listed in
 * tests/Feature/Infrastructure/ForeignKeyIndexCoverageTest.php).
 *
 * Locks and release. Three nullable columns without a default (no row is rewritten), and constraints added
 * NOT VALID, which read no row: ACCESS EXCLUSIVE on einvoices and SHARE ROW EXCLUSIVE on users for a moment
 * (lock_timeout 5 s, in down() too). 2144_01_01_000100 validates them and builds the indexes. The table has no
 * row on production, so nothing is filled in for requests withdrawn before. The columns change what
 * `select *` on einvoices returns: PgBouncer is restarted after it.
 *
 * down() puts 2123's guard back word for word and drops the columns, and with them who withdrew what and why
 * (the Audit log keeps it).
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
            ALTER TABLE public.einvoices
                ADD COLUMN withdrawn_at timestamptz NULL,
                ADD COLUMN withdrawn_by bigint NULL,
                ADD COLUMN withdrawn_reason varchar(500) NULL;
            ALTER TABLE public.einvoices
                ADD CONSTRAINT einvoices_withdrawn_by_fkey FOREIGN KEY (withdrawn_by) REFERENCES public.users (id) ON DELETE SET NULL NOT VALID,
                ADD CONSTRAINT einvoices_withdrawn_check CHECK (
                    (withdrawn_at IS NULL) = (withdrawn_reason IS NULL) AND (withdrawn_by IS NULL OR withdrawn_at IS NOT NULL)
                ) NOT VALID,
                ADD CONSTRAINT einvoices_withdrawn_original_check CHECK (kind <> 'original' OR withdrawn_at IS NULL) NOT VALID,
                ADD CONSTRAINT einvoices_withdrawn_reason_check CHECK (withdrawn_reason ~ '[^[:space:]]') NOT VALID;

            -- 2123's guard, with the withdrawal of a request.
            CREATE OR REPLACE FUNCTION public.billing_einvoice_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                kept text[] := ARRAY['updated_at', 'xml_key', 'issued_by', 'corrected_by', 'withdrawn_by'];
                correcting boolean := false;
                withdrawing boolean := false;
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
                    IF NEW.withdrawn_at IS NOT NULL OR NEW.withdrawn_by IS NOT NULL OR NEW.withdrawn_reason IS NOT NULL THEN
                        RAISE EXCEPTION 'billing: an invoice is born not withdrawn' USING ERRCODE = 'check_violation';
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
                    -- staff withdraw a requested replacement or adjustment: it moves to failed with the reason and
                    -- who gave it, and the guard itself records when. A failure with neither is the issuer's.
                    withdrawing := OLD.status = 'requested' AND NEW.status = 'failed' AND OLD.kind <> 'original'
                        AND (NEW.withdrawn_by IS NOT NULL OR NEW.withdrawn_reason IS NOT NULL);
                    IF withdrawing THEN
                        IF NEW.withdrawn_by IS NULL THEN
                            RAISE EXCEPTION 'billing: the withdrawal of invoice % names who made it', OLD.id USING ERRCODE = 'check_violation';
                        END IF;
                        NEW.withdrawn_at := clock_timestamp();
                    ELSIF (NEW.withdrawn_at, NEW.withdrawn_reason) IS DISTINCT FROM (OLD.withdrawn_at, OLD.withdrawn_reason) THEN
                        RAISE EXCEPTION 'billing: invoice % records a withdrawal only when one is made', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    -- cleared only once that account is gone, on an invoice issued since then too
                    IF NOT withdrawing AND NEW.withdrawn_by IS DISTINCT FROM OLD.withdrawn_by
                        AND (NEW.withdrawn_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.withdrawn_by)) THEN
                        RAISE EXCEPTION 'billing: invoice % keeps who withdrew it', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    -- it may still be recorded as issued (the provider may have issued it), never asked for again
                    IF OLD.withdrawn_at IS NOT NULL AND NEW.status = 'requested' THEN
                        RAISE EXCEPTION 'billing: invoice % was withdrawn, it is not asked for again', OLD.id USING ERRCODE = 'check_violation';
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

            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    GRANT UPDATE (withdrawn_by, withdrawn_reason) ON public.einvoices TO app_user;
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
            -- 2123's guard, word for word.
            CREATE OR REPLACE FUNCTION public.billing_einvoice_guard() RETURNS trigger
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

            ALTER TABLE public.einvoices
                DROP COLUMN withdrawn_at,
                DROP COLUMN withdrawn_by,
                DROP COLUMN withdrawn_reason;
            SQL);
    }
};
