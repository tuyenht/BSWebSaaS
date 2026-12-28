<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The platform's own promotions on what it sells (docs/notes/billing-pricing-spec.md §13.12): programmes
 * with a code, what each takes off, the customers it is for, and the record of its uses. Platform-wide
 * (D6): no site_id, no row-level security; only the Billing module names these tables
 * (tests/Arch/BillingMoneyTablesChokepointTest.php). Apart from a shop's own `coupons`.
 *
 *  - billing_promotions — a programme: its terms (name, audience, start, end, limits, budget), its state,
 *    who created it, last set its terms, submitted, decided and stopped it, and two counters (uses, money given). The end is the
 *    first instant it no longer runs; no end means until it is stopped; no budget and no limit mean none.
 *    The CHECKs hold both limits whatever the writer does: used_count ≤ max_uses, used_vnd ≤ budget_vnd.
 *    «Running», «ended», «used up» are worked out from the dates and counters, never stored.
 *  - billing_promotion_codes — the code a customer types: 4–20 characters A–Z and 0–9, stored in upper case,
 *    unique for good (a stopped programme keeps its code) and whatever the case (citext). The shape is
 *    checked on code::text: a pattern on citext ignores case.
 *  - billing_promotion_benefits — what it takes off: a percent in basis points or an amount in VND before
 *    tax, on one item (a plan or a service; the custom plan is a plan) or, with no item, on every plan. One
 *    benefit per item, and one with no item.
 *  - billing_promotion_accounts — the customers a programme of audience `accounts` is for.
 *  - billing_promotion_redemptions — one use: which checkout, whose, how much it took off, and the offer as
 *    it was then (`offer`: a JSON object of at most 8 KB). One per checkout. Added, never changed.
 *  - billing_promotion_reversals — a use given back: `released` (its checkout was cancelled: once, the whole
 *    amount) or `taken_back` (part of a paid checkout was refunded: several, together at most the amount
 *    given). Added, never changed.
 *
 * The guards hold, for every writer, what a column CHECK cannot see:
 *  - billing_promotion_guard: a programme is born a draft, with its creator, who set its terms. It moves draft → pending or
 *    approved, pending → approved, rejected or draft, rejected → draft, approved → stopped, and nowhere
 *    else. Its terms change only in a draft (or in the update that puts it back to one). It leaves the draft
 *    with a submitter, a start, at least one benefit, exactly one code, for `accounts` at least one customer,
 *    and no plan that is not on sale (the custom plan aside). One that needs approval is decided by a super
 *    admin of the platform who neither created nor submitted it nor last set its terms. Who did what is
 *    cleared only once that account is gone (the foreign key's SET NULL); the rest of the record stays as
 *    written.
 *  - billing_promotion_code_guard, billing_promotion_benefit_guard: a code and a benefit are written only
 *    while the programme is a draft. A benefit never names an AI pack or a feature.
 *  - billing_promotion_account_guard: a customer is added only to a draft or an approved programme, never to an
 *    approved one with neither a number of uses nor a budget (its list is the only limit it has), and removed
 *    only from one of these while no use of theirs stands (one not released). The removal locks the programme
 *    FOR UPDATE and a use being written holds it FOR KEY SHARE, so the two run one after the other.
 *  - billing_promotion_redemption_guard: a use is of an approved programme, by its own code, for an open
 *    checkout of that customer that buys a first plan or a service, and for `accounts` by a customer listed.
 *  - billing_promotion_reversal_guard: the rules of `released` and `taken_back` above. It locks the checkout
 *    (FOR NO KEY UPDATE), so two reversals of one use are added one after the other: app_user may not lock a
 *    row of the redemptions or the reversals (PostgreSQL asks an UPDATE privilege for it).
 *
 * The child guards hold the programme FOR KEY SHARE, as the foreign key does: it waits for a FOR UPDATE (every
 * Action below takes one) and not for a counter UPDATE. FOR SHARE would deadlock two orders that each record a
 * use and then count it.
 *
 * Rules for the Billing Actions that write these tables: lock the programme's row FOR UPDATE before
 * reading what is decided on; take a use by one conditional UPDATE of the programme's counters that repeats
 * its state, dates and limits; lock no item, subscription or checkout after an approved programme
 * (BillingLocks holds the whole order).
 *
 * app_user: SELECT and INSERT on all six; on programmes UPDATE of the terms, the state, its record and the
 * counters; on codes UPDATE of the code; on benefits and accounts DELETE; nothing else.
 *
 * Every foreign key restricts, except the staff accounts' (SET NULL; staff are never deleted, so those have
 * no index: listed in tests/Feature/Infrastructure/ForeignKeyIndexCoverageTest.php). Every other key has an
 * index led by it.
 *
 * New, empty tables, indexed inside this migration's transaction. The foreign keys take a brief SHARE ROW
 * EXCLUSIVE lock on users, tenants, billing_items and billing_checkouts (their writers wait, their readers
 * do not); lock_timeout 5 s, in down() too. No existing table, function or path changes. down() drops these
 * tables and functions only, and refuses, dropping nothing, once a promotion was approved or used: what a
 * customer was promised or given is not thrown away.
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
            CREATE TABLE public.billing_promotions (
                id                bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                ulid              char(26) NOT NULL,
                name              varchar(120) NOT NULL,
                status            varchar(10) NOT NULL DEFAULT 'draft',
                audience          varchar(10) NOT NULL DEFAULT 'everyone',
                starts_at         timestamptz NULL,
                ends_at           timestamptz NULL,
                max_uses          integer NULL,
                per_account_limit integer NOT NULL DEFAULT 1,
                budget_vnd        bigint NULL,
                used_count        integer NOT NULL DEFAULT 0,
                used_vnd          bigint NOT NULL DEFAULT 0,
                needs_approval    boolean NOT NULL DEFAULT false,
                over_ceiling      boolean NOT NULL DEFAULT false,
                legal_basis       varchar(1000) NULL,
                decision_note     varchar(500) NULL,
                created_by        bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                terms_by          bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                submitted_by      bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                submitted_at      timestamptz NULL,
                decided_by        bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                decided_at        timestamptz NULL,
                stopped_by        bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                stopped_at        timestamptz NULL,
                created_at        timestamptz NOT NULL DEFAULT now(),
                updated_at        timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_promotions_ulid_unique UNIQUE (ulid),
                CONSTRAINT billing_promotions_name_check CHECK (name ~ '[^[:space:]]'),
                CONSTRAINT billing_promotions_status_check CHECK (status IN ('draft', 'pending', 'approved', 'rejected', 'stopped')),
                CONSTRAINT billing_promotions_audience_check CHECK (audience IN ('everyone', 'accounts')),
                CONSTRAINT billing_promotions_dates_check CHECK (ends_at > starts_at),
                CONSTRAINT billing_promotions_start_check CHECK (status = 'draft' OR starts_at IS NOT NULL),
                CONSTRAINT billing_promotions_limits_check CHECK (max_uses >= 1 AND per_account_limit >= 1),
                CONSTRAINT billing_promotions_budget_check CHECK (budget_vnd >= 1),
                -- both limits, whatever the writer checked before (no limit: only never below zero)
                CONSTRAINT billing_promotions_uses_check CHECK (used_count >= 0 AND used_count <= max_uses),
                CONSTRAINT billing_promotions_spent_check CHECK (used_vnd >= 0 AND used_vnd <= budget_vnd),
                CONSTRAINT billing_promotions_unused_check CHECK (status IN ('approved', 'stopped') OR (used_count = 0 AND used_vnd = 0)),
                -- a draft carries no record of an earlier submission or decision
                CONSTRAINT billing_promotions_draft_check CHECK (status <> 'draft' OR (
                    num_nonnulls(submitted_by, submitted_at, decided_by, decided_at, stopped_by, stopped_at, legal_basis, decision_note) = 0
                    AND NOT needs_approval AND NOT over_ceiling
                )),
                CONSTRAINT billing_promotions_submitted_check CHECK ((status = 'draft') = (submitted_at IS NULL)),
                CONSTRAINT billing_promotions_decided_check CHECK ((status IN ('draft', 'pending')) = (decided_at IS NULL)),
                CONSTRAINT billing_promotions_stopped_check CHECK ((status = 'stopped') = (stopped_at IS NOT NULL)),
                -- waiting for a decision, or turned down: only a programme that needs one; with no budget, or
                -- over the ceiling, every programme does
                CONSTRAINT billing_promotions_approval_check CHECK (
                    (status NOT IN ('pending', 'rejected') OR needs_approval)
                    AND (status = 'draft' OR budget_vnd IS NOT NULL OR needs_approval)
                    AND (NOT over_ceiling OR needs_approval)
                ),
                CONSTRAINT billing_promotions_legal_basis_check CHECK (
                    (legal_basis IS NULL OR (status IN ('approved', 'stopped') AND legal_basis ~ '[^[:space:]]'))
                    AND (NOT over_ceiling OR status NOT IN ('approved', 'stopped') OR legal_basis IS NOT NULL)
                ),
                CONSTRAINT billing_promotions_note_check CHECK (
                    (decision_note IS NULL OR decision_note ~ '[^[:space:]]') AND (status <> 'rejected' OR decision_note IS NOT NULL)
                )
            );
            CREATE INDEX billing_promotions_status_index ON public.billing_promotions (status, created_at DESC, id DESC);

            CREATE TABLE public.billing_promotion_codes (
                id           bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                promotion_id bigint NOT NULL REFERENCES public.billing_promotions (id) ON DELETE RESTRICT,
                code         public.citext NOT NULL,
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_promotion_codes_code_unique UNIQUE (code),
                CONSTRAINT billing_promotion_codes_code_check CHECK (code::text ~ '^[A-Z0-9]{4,20}$')
            );
            CREATE INDEX billing_promotion_codes_promotion_index ON public.billing_promotion_codes (promotion_id);

            CREATE TABLE public.billing_promotion_benefits (
                id           bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                promotion_id bigint NOT NULL REFERENCES public.billing_promotions (id) ON DELETE RESTRICT,
                item_id      bigint NULL REFERENCES public.billing_items (id) ON DELETE RESTRICT,
                kind         varchar(8) NOT NULL,
                percent_bp   smallint NULL,
                amount_vnd   bigint NULL,
                created_at   timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_promotion_benefits_item_unique UNIQUE NULLS NOT DISTINCT (promotion_id, item_id),
                CONSTRAINT billing_promotion_benefits_kind_check CHECK (kind IN ('percent', 'amount')),
                CONSTRAINT billing_promotion_benefits_value_check CHECK (
                    (kind = 'percent') = (percent_bp IS NOT NULL) AND (kind = 'amount') = (amount_vnd IS NOT NULL)
                ),
                CONSTRAINT billing_promotion_benefits_percent_check CHECK (percent_bp BETWEEN 1 AND 10000),
                CONSTRAINT billing_promotion_benefits_amount_check CHECK (amount_vnd >= 1)
            );
            CREATE INDEX billing_promotion_benefits_item_index ON public.billing_promotion_benefits (item_id) WHERE item_id IS NOT NULL;

            CREATE TABLE public.billing_promotion_accounts (
                id           bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                promotion_id bigint NOT NULL REFERENCES public.billing_promotions (id) ON DELETE RESTRICT,
                tenant_id    bigint NOT NULL REFERENCES public.tenants (id) ON DELETE RESTRICT,
                added_by     bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                created_at   timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_promotion_accounts_tenant_unique UNIQUE (promotion_id, tenant_id)
            );
            CREATE INDEX billing_promotion_accounts_tenant_index ON public.billing_promotion_accounts (tenant_id);

            CREATE TABLE public.billing_promotion_redemptions (
                id           bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                ulid         char(26) NOT NULL,
                promotion_id bigint NOT NULL REFERENCES public.billing_promotions (id) ON DELETE RESTRICT,
                code_id      bigint NOT NULL REFERENCES public.billing_promotion_codes (id) ON DELETE RESTRICT,
                tenant_id    bigint NOT NULL REFERENCES public.tenants (id) ON DELETE RESTRICT,
                checkout_id  bigint NOT NULL REFERENCES public.billing_checkouts (id) ON DELETE RESTRICT,
                discount_vnd bigint NOT NULL,
                offer        jsonb NOT NULL,
                created_at   timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_promotion_redemptions_ulid_unique UNIQUE (ulid),
                CONSTRAINT billing_promotion_redemptions_checkout_unique UNIQUE (checkout_id),
                CONSTRAINT billing_promotion_redemptions_discount_check CHECK (discount_vnd >= 1),
                CONSTRAINT billing_promotion_redemptions_offer_check CHECK (jsonb_typeof(offer) = 'object' AND octet_length(offer::text) <= 8192)
            );
            CREATE INDEX billing_promotion_redemptions_account_index ON public.billing_promotion_redemptions (promotion_id, tenant_id);
            CREATE INDEX billing_promotion_redemptions_promotion_index ON public.billing_promotion_redemptions (promotion_id, id DESC);
            CREATE INDEX billing_promotion_redemptions_tenant_index ON public.billing_promotion_redemptions (tenant_id);
            CREATE INDEX billing_promotion_redemptions_code_index ON public.billing_promotion_redemptions (code_id);

            CREATE TABLE public.billing_promotion_reversals (
                id            bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                redemption_id bigint NOT NULL REFERENCES public.billing_promotion_redemptions (id) ON DELETE RESTRICT,
                kind          varchar(12) NOT NULL,
                discount_vnd  bigint NOT NULL,
                reason        varchar(500) NOT NULL,
                created_by    bigint NULL REFERENCES public.users (id) ON DELETE SET NULL,
                created_at    timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT billing_promotion_reversals_kind_check CHECK (kind IN ('released', 'taken_back')),
                CONSTRAINT billing_promotion_reversals_discount_check CHECK (discount_vnd >= 1),
                CONSTRAINT billing_promotion_reversals_reason_check CHECK (reason ~ '[^[:space:]]')
            );
            CREATE INDEX billing_promotion_reversals_redemption_index ON public.billing_promotion_reversals (redemption_id, id);
            CREATE UNIQUE INDEX billing_promotion_reversals_released_once ON public.billing_promotion_reversals (redemption_id) WHERE kind = 'released';

            CREATE FUNCTION public.billing_promotion_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- the CHECKs then keep a draft without a submission, a decision or a use
                    IF NEW.status <> 'draft' OR NEW.created_by IS NULL OR NEW.terms_by IS NULL THEN
                        RAISE EXCEPTION 'billing: a promotion is born a draft, by someone' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.id, NEW.ulid, NEW.created_at) IS DISTINCT FROM (OLD.id, OLD.ulid, OLD.created_at) THEN
                    RAISE EXCEPTION 'billing: promotion % keeps what identifies it', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                -- only for an account that is gone: the app cannot hide who did what
                IF NEW.created_by IS DISTINCT FROM OLD.created_by
                    AND (NEW.created_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.created_by)) THEN
                    RAISE EXCEPTION 'billing: promotion % keeps who created it', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                -- who set the terms last: a new person only with a save, which leaves a draft
                IF NEW.terms_by IS DISTINCT FROM OLD.terms_by AND ((NEW.terms_by IS NOT NULL AND NEW.status <> 'draft')
                    OR (NEW.terms_by IS NULL AND EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.terms_by))) THEN
                    RAISE EXCEPTION 'billing: promotion % keeps who set its terms', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status <> 'draft' AND (NEW.name, NEW.audience, NEW.starts_at, NEW.ends_at, NEW.max_uses, NEW.per_account_limit, NEW.budget_vnd)
                    IS DISTINCT FROM (OLD.name, OLD.audience, OLD.starts_at, OLD.ends_at, OLD.max_uses, OLD.per_account_limit, OLD.budget_vnd) THEN
                    RAISE EXCEPTION 'billing: promotion % changes its terms only as a draft', OLD.id USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.status = OLD.status THEN
                    IF (NEW.needs_approval, NEW.over_ceiling, NEW.legal_basis, NEW.decision_note, NEW.submitted_at, NEW.decided_at, NEW.stopped_at)
                        IS DISTINCT FROM (OLD.needs_approval, OLD.over_ceiling, OLD.legal_basis, OLD.decision_note, OLD.submitted_at, OLD.decided_at, OLD.stopped_at)
                        OR (NEW.submitted_by IS DISTINCT FROM OLD.submitted_by
                            AND (NEW.submitted_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.submitted_by)))
                        OR (NEW.decided_by IS DISTINCT FROM OLD.decided_by
                            AND (NEW.decided_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.decided_by)))
                        OR (NEW.stopped_by IS DISTINCT FROM OLD.stopped_by
                            AND (NEW.stopped_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.stopped_by))) THEN
                        RAISE EXCEPTION 'billing: promotion % keeps the record of its submission and decision', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF NOT ((OLD.status = 'draft' AND NEW.status IN ('pending', 'approved'))
                    OR (OLD.status = 'pending' AND NEW.status IN ('approved', 'rejected', 'draft'))
                    OR (OLD.status = 'rejected' AND NEW.status = 'draft')
                    OR (OLD.status = 'approved' AND NEW.status = 'stopped')) THEN
                    RAISE EXCEPTION 'billing: promotion % cannot move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status = 'draft' THEN
                    RETURN NEW;
                END IF;

                IF OLD.status = 'draft' THEN
                    IF NEW.submitted_by IS NULL OR num_nonnulls(NEW.decided_by, NEW.legal_basis, NEW.decision_note) > 0 THEN
                        RAISE EXCEPTION 'billing: promotion % is submitted by someone, and not decided by the same step', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.needs_approval <> (NEW.status = 'pending') THEN
                        RAISE EXCEPTION 'billing: promotion % waits for approval exactly when it needs one', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NOT EXISTS (SELECT 1 FROM public.billing_promotion_benefits b WHERE b.promotion_id = OLD.id)
                        OR (SELECT count(*) FROM public.billing_promotion_codes c WHERE c.promotion_id = OLD.id) <> 1
                        OR (NEW.audience = 'accounts' AND NOT EXISTS (SELECT 1 FROM public.billing_promotion_accounts a WHERE a.promotion_id = OLD.id)) THEN
                        RAISE EXCEPTION 'billing: promotion % has no benefit, not one code, or nobody it is for', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF EXISTS (
                        SELECT 1 FROM public.billing_promotion_benefits b JOIN public.billing_items i ON i.id = b.item_id
                        WHERE b.promotion_id = OLD.id AND NOT (i.kind = 'service' OR (i.kind = 'plan' AND (i.is_sold OR i.is_composition)))
                    ) THEN
                        RAISE EXCEPTION 'billing: promotion % names an item it cannot be for', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.submitted_by, NEW.submitted_at, NEW.needs_approval, NEW.over_ceiling)
                    IS DISTINCT FROM (OLD.submitted_by, OLD.submitted_at, OLD.needs_approval, OLD.over_ceiling) THEN
                    RAISE EXCEPTION 'billing: promotion % keeps the record of its submission', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status = 'pending' THEN
                    IF NEW.decided_by IS NULL OR NEW.decided_by IS NOT DISTINCT FROM OLD.created_by OR NEW.decided_by IS NOT DISTINCT FROM OLD.submitted_by
                        OR NEW.decided_by IS NOT DISTINCT FROM OLD.terms_by THEN
                        RAISE EXCEPTION 'billing: promotion % is decided by someone who neither created nor submitted it, nor set its terms', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NOT EXISTS (
                        SELECT 1 FROM public.model_has_roles m JOIN public.roles r ON r.id = m.role_id
                        WHERE m.site_id = 0 AND m.model_type = 'App\Modules\Identity\Models\User' AND m.model_id = NEW.decided_by
                            AND r.name = 'super_admin' AND r.deleted_at IS NULL
                    ) THEN
                        RAISE EXCEPTION 'billing: promotion % is decided by a super admin of the platform', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF NEW.stopped_by IS NULL OR (NEW.decided_by, NEW.decided_at, NEW.legal_basis, NEW.decision_note)
                    IS DISTINCT FROM (OLD.decided_by, OLD.decided_at, OLD.legal_basis, OLD.decision_note) THEN
                    RAISE EXCEPTION 'billing: promotion % is stopped by someone and keeps the record of its decision', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_promotions_guard BEFORE INSERT OR UPDATE ON public.billing_promotions
                FOR EACH ROW EXECUTE FUNCTION public.billing_promotion_guard();

            CREATE FUNCTION public.billing_promotion_code_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'billing: promotion code % is kept for good', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.id, NEW.promotion_id, NEW.created_at) IS DISTINCT FROM (OLD.id, OLD.promotion_id, OLD.created_at) THEN
                        RAISE EXCEPTION 'billing: promotion code % stays with its promotion', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                PERFORM 1 FROM public.billing_promotions p WHERE p.id = NEW.promotion_id AND p.status = 'draft' FOR KEY SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: promotion % is not a draft, its code is fixed', NEW.promotion_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_promotion_codes_guard BEFORE INSERT OR UPDATE OR DELETE ON public.billing_promotion_codes
                FOR EACH ROW EXECUTE FUNCTION public.billing_promotion_code_guard();

            CREATE FUNCTION public.billing_promotion_benefit_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                promotion bigint;
                item_kind text;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'billing: benefit % is never changed, a new one replaces it', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    promotion := OLD.promotion_id;
                ELSE
                    promotion := NEW.promotion_id;
                END IF;
                PERFORM 1 FROM public.billing_promotions p WHERE p.id = promotion AND p.status = 'draft' FOR KEY SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: promotion % is not a draft, its benefits are fixed', promotion USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                IF NEW.item_id IS NOT NULL THEN
                    -- an item keeps its kind for good (its own guard); an unknown one fails the foreign key
                    SELECT i.kind INTO item_kind FROM public.billing_items i WHERE i.id = NEW.item_id;
                    IF item_kind IS NOT NULL AND item_kind NOT IN ('plan', 'service') THEN
                        RAISE EXCEPTION 'billing: a promotion is for plans and services, not item % (%)', NEW.item_id, item_kind USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_promotion_benefits_guard BEFORE INSERT OR UPDATE OR DELETE ON public.billing_promotion_benefits
                FOR EACH ROW EXECUTE FUNCTION public.billing_promotion_benefit_guard();

            CREATE FUNCTION public.billing_promotion_account_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.id, NEW.promotion_id, NEW.tenant_id, NEW.created_at) IS DISTINCT FROM (OLD.id, OLD.promotion_id, OLD.tenant_id, OLD.created_at)
                        OR (NEW.added_by IS DISTINCT FROM OLD.added_by
                            AND (NEW.added_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.added_by))) THEN
                        RAISE EXCEPTION 'billing: customer % of promotion % is added or removed, never changed', OLD.tenant_id, OLD.promotion_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'INSERT' THEN
                    PERFORM 1 FROM public.billing_promotions p WHERE p.id = NEW.promotion_id AND p.status IN ('draft', 'approved') FOR KEY SHARE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'billing: promotion % takes customers only as a draft or once approved', NEW.promotion_id USING ERRCODE = 'check_violation';
                    END IF;
                    IF EXISTS (
                        SELECT 1 FROM public.billing_promotions p
                        WHERE p.id = NEW.promotion_id AND p.status = 'approved' AND p.max_uses IS NULL AND p.budget_vnd IS NULL
                    ) THEN
                        RAISE EXCEPTION 'billing: promotion % has no limit but its list, it takes no more customers', NEW.promotion_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                -- a use being written holds the programme: this waits for it, then sees it
                PERFORM 1 FROM public.billing_promotions p WHERE p.id = OLD.promotion_id AND p.status IN ('draft', 'approved') FOR UPDATE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: promotion % loses customers only as a draft or once approved', OLD.promotion_id USING ERRCODE = 'check_violation';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM public.billing_promotion_redemptions r
                    WHERE r.promotion_id = OLD.promotion_id AND r.tenant_id = OLD.tenant_id
                        AND NOT EXISTS (SELECT 1 FROM public.billing_promotion_reversals v WHERE v.redemption_id = r.id AND v.kind = 'released')
                ) THEN
                    RAISE EXCEPTION 'billing: customer % has used promotion %, they stay on its list', OLD.tenant_id, OLD.promotion_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN OLD;
            END
            $fn$;
            CREATE TRIGGER billing_promotion_accounts_guard BEFORE INSERT OR UPDATE OR DELETE ON public.billing_promotion_accounts
                FOR EACH ROW EXECUTE FUNCTION public.billing_promotion_account_guard();

            CREATE FUNCTION public.billing_promotion_redemption_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                who_for text;
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'billing: use % of a promotion is never changed or removed', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                PERFORM 1 FROM public.billing_checkouts c
                WHERE c.id = NEW.checkout_id AND c.tenant_id = NEW.tenant_id AND c.status = 'open' AND c.purpose IN ('new', 'service')
                FOR SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: checkout % is not an open one of customer % that takes a promotion', NEW.checkout_id, NEW.tenant_id USING ERRCODE = 'check_violation';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM public.billing_promotion_codes c WHERE c.id = NEW.code_id AND c.promotion_id = NEW.promotion_id) THEN
                    RAISE EXCEPTION 'billing: code % is not one of promotion %', NEW.code_id, NEW.promotion_id USING ERRCODE = 'check_violation';
                END IF;
                -- held before the list is read: a removal from it, or a stop, runs before this or waits for it
                -- (each takes the row FOR UPDATE); KEY SHARE, so that two orders counting their uses do not deadlock
                SELECT p.audience INTO who_for FROM public.billing_promotions p
                WHERE p.id = NEW.promotion_id AND p.status = 'approved' FOR KEY SHARE;
                IF NOT FOUND OR (who_for = 'accounts' AND NOT EXISTS (
                    SELECT 1 FROM public.billing_promotion_accounts a WHERE a.promotion_id = NEW.promotion_id AND a.tenant_id = NEW.tenant_id
                )) THEN
                    RAISE EXCEPTION 'billing: promotion % is not running for customer %', NEW.promotion_id, NEW.tenant_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_promotion_redemptions_guard BEFORE INSERT OR UPDATE OR DELETE ON public.billing_promotion_redemptions
                FOR EACH ROW EXECUTE FUNCTION public.billing_promotion_redemption_guard();

            CREATE FUNCTION public.billing_promotion_reversal_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                given bigint;
                checkout_status text;
                back numeric;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'billing: reversal % of a promotion is never removed', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.id, NEW.redemption_id, NEW.kind, NEW.discount_vnd, NEW.reason, NEW.created_at)
                        IS DISTINCT FROM (OLD.id, OLD.redemption_id, OLD.kind, OLD.discount_vnd, OLD.reason, OLD.created_at)
                        OR (NEW.created_by IS DISTINCT FROM OLD.created_by
                            AND (NEW.created_by IS NOT NULL OR EXISTS (SELECT 1 FROM public.users u WHERE u.id = OLD.created_by))) THEN
                        RAISE EXCEPTION 'billing: reversal % of a promotion is never changed', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                -- the checkout is what two reversals of one use wait on; the sum below is read once it is held
                SELECT r.discount_vnd, c.status INTO given, checkout_status
                FROM public.billing_promotion_redemptions r JOIN public.billing_checkouts c ON c.id = r.checkout_id
                WHERE r.id = NEW.redemption_id
                FOR NO KEY UPDATE OF c;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'billing: use % of a promotion does not exist', NEW.redemption_id USING ERRCODE = 'foreign_key_violation';
                END IF;
                IF NEW.kind = 'released' THEN
                    IF checkout_status <> 'cancelled' OR NEW.discount_vnd <> given THEN
                        RAISE EXCEPTION 'billing: use % is released whole, once its checkout is cancelled', NEW.redemption_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                SELECT coalesce(sum(v.discount_vnd), 0) INTO back
                FROM public.billing_promotion_reversals v WHERE v.redemption_id = NEW.redemption_id;
                IF checkout_status <> 'paid' OR back + NEW.discount_vnd > given THEN
                    RAISE EXCEPTION 'billing: use % is taken back only from a paid checkout, at most what it gave', NEW.redemption_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER billing_promotion_reversals_guard BEFORE INSERT OR UPDATE OR DELETE ON public.billing_promotion_reversals
                FOR EACH ROW EXECUTE FUNCTION public.billing_promotion_reversal_guard();

            REVOKE ALL ON public.billing_promotions, public.billing_promotion_codes, public.billing_promotion_benefits,
                public.billing_promotion_accounts, public.billing_promotion_redemptions, public.billing_promotion_reversals FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON public.billing_promotions, public.billing_promotion_codes, public.billing_promotion_benefits,
                        public.billing_promotion_accounts, public.billing_promotion_redemptions, public.billing_promotion_reversals FROM app_user;
                    GRANT SELECT, INSERT ON public.billing_promotions, public.billing_promotion_codes, public.billing_promotion_benefits,
                        public.billing_promotion_accounts, public.billing_promotion_redemptions, public.billing_promotion_reversals TO app_user;
                    GRANT UPDATE (name, status, audience, starts_at, ends_at, max_uses, per_account_limit, budget_vnd, used_count, used_vnd,
                        needs_approval, over_ceiling, legal_basis, decision_note, terms_by, submitted_by, submitted_at, decided_by, decided_at,
                        stopped_by, stopped_at, updated_at) ON public.billing_promotions TO app_user;
                    GRANT UPDATE (code, updated_at) ON public.billing_promotion_codes TO app_user;
                    GRANT DELETE ON public.billing_promotion_benefits, public.billing_promotion_accounts TO app_user;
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
            -- held first: nothing is approved or used between the check and the drop (a use locks its programme)
            LOCK TABLE public.billing_promotions IN ACCESS EXCLUSIVE MODE;

            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM public.billing_promotions WHERE status IN ('approved', 'stopped'))
                    OR EXISTS (SELECT 1 FROM public.billing_promotion_redemptions) THEN
                    RAISE EXCEPTION 'billing: a promotion was approved or used, the promotions are not rolled back' USING ERRCODE = 'check_violation';
                END IF;
            END
            $do$;

            DROP TABLE IF EXISTS public.billing_promotion_reversals, public.billing_promotion_redemptions, public.billing_promotion_accounts,
                public.billing_promotion_benefits, public.billing_promotion_codes, public.billing_promotions;
            DROP FUNCTION IF EXISTS public.billing_promotion_reversal_guard(), public.billing_promotion_redemption_guard(),
                public.billing_promotion_account_guard(), public.billing_promotion_benefit_guard(), public.billing_promotion_code_guard(),
                public.billing_promotion_guard();
            SQL);
    }
};
