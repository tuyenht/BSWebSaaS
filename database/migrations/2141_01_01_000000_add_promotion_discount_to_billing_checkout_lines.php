<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a promotion took off a checkout, line by line (docs/notes/billing-pricing-spec.md §13.12).
 * billing_checkout_lines is platform-wide (D6, no site_id and no RLS), as it was before.
 *
 *  - billing_checkout_lines.promotion_discount_vnd (new, 0 by default): the part of the line's discount a
 *    promotion gave. discount_vnd still holds the whole discount, so net = unit × quantity − discount is
 *    unchanged; CHECK: never below zero, and with the tiers' part (tier_saving_vnd) at most the discount.
 *  - billing_promotion_discount_guard (CONSTRAINT TRIGGER, DEFERRABLE INITIALLY DEFERRED, AFTER INSERT on the
 *    lines that carry such a discount and on billing_promotion_redemptions): at commit, or at the opener's SET
 *    CONSTRAINTS ALL IMMEDIATE, the promotion discounts of a checkout's lines add up to what its use of a
 *    promotion records, and to nothing when it has none. So no order is discounted without a use, and no use
 *    is recorded without its discount. Lines and uses are never changed (their own guards), so adding is all
 *    there is to check; a line without such a discount moves no sum and costs nothing here.
 *
 * Locks, in this order (one transaction, lock_timeout 5 s in up() and down()): billing_checkout_lines ACCESS
 * EXCLUSIVE for the column, whose constant default rewrites no row, and for its CHECK, added NOT VALID so no
 * line is read under that lock (every line written from here on is held to it; 2141_01_01_000100 validates the
 * older ones); then billing_promotion_redemptions SHARE ROW EXCLUSIVE.
 *
 * The new code names the column in every checkout it writes, renewals too: this runs first, then PgBouncer is
 * restarted (its sessions plan again), then the workers reload. The old code writes its lines as before.
 *
 * down() refuses, changing nothing, once a line carries a promotion's discount: the bill of a customer would no
 * longer say why it is lower. app_user inserts lines by the table's own grant; nothing more is granted.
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
            ALTER TABLE public.billing_checkout_lines ADD COLUMN promotion_discount_vnd bigint NOT NULL DEFAULT 0,
                ADD CONSTRAINT billing_checkout_lines_promotion_discount_check
                    CHECK (promotion_discount_vnd >= 0 AND tier_saving_vnd + promotion_discount_vnd <= discount_vnd) NOT VALID;

            CREATE FUNCTION public.billing_promotion_discount_guard() RETURNS trigger
                LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $fn$
            DECLARE
                on_lines numeric;
                on_use bigint;
            BEGIN
                SELECT coalesce(sum(l.promotion_discount_vnd), 0) INTO on_lines
                FROM public.billing_checkout_lines l WHERE l.checkout_id = NEW.checkout_id;
                SELECT r.discount_vnd INTO on_use
                FROM public.billing_promotion_redemptions r WHERE r.checkout_id = NEW.checkout_id;
                IF on_lines <> coalesce(on_use, 0) THEN
                    RAISE EXCEPTION 'billing: the lines of checkout % take % off for a promotion, its use records %', NEW.checkout_id, on_lines, coalesce(on_use, 0)
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $fn$;
            CREATE CONSTRAINT TRIGGER billing_checkout_lines_promotion_guard AFTER INSERT ON public.billing_checkout_lines
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.promotion_discount_vnd <> 0)
                EXECUTE FUNCTION public.billing_promotion_discount_guard();
            CREATE CONSTRAINT TRIGGER billing_promotion_redemptions_discount_guard AFTER INSERT ON public.billing_promotion_redemptions
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.billing_promotion_discount_guard();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            -- held first: no line is written between the check and the drop
            LOCK TABLE public.billing_checkout_lines IN ACCESS EXCLUSIVE MODE;

            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM public.billing_checkout_lines WHERE promotion_discount_vnd <> 0) THEN
                    RAISE EXCEPTION 'billing: an order was discounted by a promotion, its lines are not rolled back' USING ERRCODE = 'check_violation';
                END IF;
            END
            $do$;

            DROP TRIGGER IF EXISTS billing_promotion_redemptions_discount_guard ON public.billing_promotion_redemptions;
            DROP TRIGGER IF EXISTS billing_checkout_lines_promotion_guard ON public.billing_checkout_lines;
            DROP FUNCTION IF EXISTS public.billing_promotion_discount_guard();
            ALTER TABLE public.billing_checkout_lines DROP CONSTRAINT IF EXISTS billing_checkout_lines_promotion_discount_check,
                DROP COLUMN IF EXISTS promotion_discount_vnd;
            SQL);
    }
};
