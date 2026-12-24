<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * The uses of promotions: recorded with the order that took the code, given back whole when that order is
 * cancelled, their money taken back in part when it is refunded once paid, and counted on the promotion (how
 * many, how much) at the `promotions` stage of BillingLocks, which alone calls count(). Uses and what is given
 * back are only ever added.
 */
final class PromotionUses
{
    /**
     * Records that checkout $checkoutId, just written by this transaction, took $price's promotion, and names
     * it to be counted. Before the checks at the end of the opening: a checkout's lines and its use agree.
     */
    public static function record(BillingLocks $locks, PromotionPrice $price, int $tenantId, int $checkoutId): void
    {
        DB::insert(<<<'SQL'
            insert into billing_promotion_redemptions (ulid, promotion_id, code_id, tenant_id, checkout_id, discount_vnd, offer)
            values (?, ?, ?, ?, ?, ?, ?::jsonb)
            SQL, [(string) Str::ulid(), $price->offer->promotionId, $price->offer->codeId, $tenantId, $checkoutId, $price->discountVnd, $price->snapshot()]);
        $locks->promotionUsed($price->offer->promotionId, $tenantId, $checkoutId, $price->discountVnd);
    }

    /**
     * Gives back the use of a checkout this transaction has just cancelled, if it had one, and names it to be
     * counted: one statement either way. A checkout is cancelled once, and its use given back once (the
     * database holds both).
     *
     * @return int|null the đồng given back, null when the checkout used no promotion
     */
    public static function release(BillingLocks $locks, ?User $actor, int $checkoutId, string $reason): ?int
    {
        $row = DB::selectOne(<<<'SQL'
            with given as (
                select id, promotion_id, discount_vnd from billing_promotion_redemptions where checkout_id = ?
            ), back as (
                insert into billing_promotion_reversals (redemption_id, kind, discount_vnd, reason, created_by)
                select id, 'released', discount_vnd, ?::varchar, ?::bigint from given returning redemption_id
            )
            select g.promotion_id, g.discount_vnd from given g join back b on b.redemption_id = g.id
            SQL, [$checkoutId, $reason, $actor === null ? null : Promotions::id($actor)]);
        if (! $row instanceof stdClass) {
            return null;
        }
        $locks->promotionReleased(Cast::int($row->promotion_id), Cast::int($row->discount_vnd));

        return Cast::int($row->discount_vnd);
    }

    /**
     * The use of a paid checkout, with what of its discount was taken back so far; null when it used no
     * promotion. The caller holds the checkout, so nothing is taken back between this and what it writes.
     *
     * @return stdClass|null id, promotion_id, promotion (its ulid), name, discount_vnd, taken_back_vnd
     */
    public static function ofPaid(int $checkoutId): ?stdClass
    {
        $row = DB::selectOne(<<<'SQL'
            select r.id, r.promotion_id, p.ulid as promotion, p.name, r.discount_vnd,
                (select coalesce(sum(v.discount_vnd), 0)::bigint from billing_promotion_reversals v where v.redemption_id = r.id) as taken_back_vnd
            from billing_promotion_redemptions r
            join billing_promotions p on p.id = r.promotion_id
            where r.checkout_id = ?
            SQL, [$checkoutId]);

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * The lines of a checkout by their number on the bill, from 1: the item's code, what the line came to before
     * tax and what the promotion took off it. The numbers never move: a checkout's lines are written with it and
     * never changed. An item's code would not do for a line, as one item may be billed on several.
     *
     * @return array<int, array{item: string, net_vnd: int, discount_vnd: int}>
     */
    public static function lines(int $checkoutId): array
    {
        $lines = [];
        foreach (DB::select(<<<'SQL'
            select i.code::text as item, l.net_vnd, l.promotion_discount_vnd
            from billing_checkout_lines l join billing_items i on i.id = l.item_id
            where l.checkout_id = ? order by l.id
            SQL, [$checkoutId]) as $row) {
            if ($row instanceof stdClass) {
                $lines[count($lines) + 1] = ['item' => Cast::string($row->item), 'net_vnd' => Cast::int($row->net_vnd), 'discount_vnd' => Cast::int($row->promotion_discount_vnd)];
            }
        }

        return $lines;
    }

    /**
     * Records that $vnd of the discount of use $redemptionId was taken back, its order refunded in part or
     * whole, and names it to be counted: the money goes back to the budget, the use stays used.
     */
    public static function takeBack(BillingLocks $locks, User $actor, int $redemptionId, int $promotionId, int $vnd, string $reason): void
    {
        DB::insert(
            "insert into billing_promotion_reversals (redemption_id, kind, discount_vnd, reason, created_by) values (?, 'taken_back', ?, ?, ?)",
            [$redemptionId, $vnd, $reason, Promotions::id($actor)],
        );
        $locks->promotionTakenBack($promotionId, $vnd);
    }

    /**
     * Moves the counters of one promotion by the net change of this transaction, in one UPDATE that holds its
     * row to the commit. With a use among it, the UPDATE asks again, on the row as it is once held, that the
     * promotion runs and that both limits hold; then each customer's own uses are counted, all of them
     * committed or this transaction's. Nothing is granted in part: a refusal undoes the whole order.
     *
     * updated_at stays: it says when the terms or the list of customers last changed.
     *
     * @param  list<array{tenant: int, checkout: int}>  $uses  the uses this transaction recorded
     *
     * @throws CheckoutRefused promotion_invalid · promotion_ended · promotion_used_up · promotion_already_used
     */
    public static function count(int $promotionId, int $count, int $vnd, array $uses): void
    {
        $row = DB::selectOne('update billing_promotions set used_count = used_count + ?, used_vnd = used_vnd + ? where id = ?'
            .($uses === [] ? '' : <<<'SQL'
                 and status = 'approved' and starts_at <= clock_timestamp() and (ends_at is null or ends_at > clock_timestamp())
                and (max_uses is null or used_count + ? <= max_uses) and (budget_vnd is null or used_vnd + ? <= budget_vnd)
                SQL)
            .' returning per_account_limit', [$count, $vnd, $promotionId, ...($uses === [] ? [] : [$count, $vnd])]);
        if ($uses === []) {
            return;
        }
        if (! $row instanceof stdClass) {
            throw new CheckoutRefused(self::whyNot($promotionId, $uses[0]['tenant']) ?? CheckoutRefused::PROMOTION_USED_UP);
        }
        foreach ($uses as $use) {
            if (self::ownUses($promotionId, $use['tenant'], $use['checkout']) >= Cast::int($row->per_account_limit)) {
                throw new CheckoutRefused(CheckoutRefused::PROMOTION_ALREADY_USED);
            }
        }
    }

    /** Why a promotion takes no order of this customer now (its state, dates or list), or null when these allow one. */
    public static function whyNot(int $promotionId, int $tenantId): ?string
    {
        $row = DB::selectOne('select '.PromotionCodes::STANDING.' from billing_promotions p where p.id = ?', [$tenantId, $promotionId]);

        return $row instanceof stdClass ? PromotionCodes::standing($row) : CheckoutRefused::PROMOTION_INVALID;
    }

    /**
     * Refuses, as the order itself would, an order of $discountVnd more for customer $tenantId: for showing a
     * price, so nothing is held. $replacesPlanOf: the website whose expired, unpaid first-plan orders the new
     * one would cancel; what those hold counts as given back.
     *
     * @throws CheckoutRefused promotion_used_up · promotion_already_used
     */
    public static function mayTake(PromotionPrice $price, int $tenantId, ?int $replacesPlanOf): void
    {
        $row = DB::selectOne(<<<'SQL'
            select p.max_uses is null or p.used_count - back.n + 1 <= p.max_uses as use_left,
                p.budget_vnd is null or p.used_vnd - back.vnd + ? <= p.budget_vnd as money_left,
                (select count(*) from billing_promotion_redemptions r where r.promotion_id = p.id and r.tenant_id = ?
                    and not exists (select 1 from billing_promotion_reversals v where v.redemption_id = r.id and v.kind = 'released')
                ) - back.n < p.per_account_limit as own_left
            from billing_promotions p cross join lateral (
                select count(*) as n, coalesce(sum(r.discount_vnd), 0) as vnd
                from billing_promotion_redemptions r join billing_checkouts c on c.id = r.checkout_id
                where r.promotion_id = p.id and r.tenant_id = ? and c.site_id = ? and c.purpose = 'new' and c.status = 'expired'
            ) back
            where p.id = ?
            SQL, [$price->discountVnd, $tenantId, $tenantId, $replacesPlanOf, $price->offer->promotionId]);
        if (! $row instanceof stdClass || $row->use_left !== true || $row->money_left !== true) {
            throw new CheckoutRefused(CheckoutRefused::PROMOTION_USED_UP);
        }
        if ($row->own_left !== true) {
            throw new CheckoutRefused(CheckoutRefused::PROMOTION_ALREADY_USED);
        }
    }

    /** How many uses of the promotion stand for the customer (not given back), the one of $exceptCheckout left out. */
    private static function ownUses(int $promotionId, int $tenantId, int $exceptCheckout): int
    {
        return Cast::int(DB::scalar(<<<'SQL'
            select count(*) from billing_promotion_redemptions r
            where r.promotion_id = ? and r.tenant_id = ? and r.checkout_id <> ?
                and not exists (select 1 from billing_promotion_reversals v where v.redemption_id = r.id and v.kind = 'released')
            SQL, [$promotionId, $tenantId, $exceptCheckout]));
    }
}
