<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PromotionRefund;
use App\Modules\Billing\Support\Promotions;
use App\Modules\Billing\Support\PromotionUses;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use stdClass;

/**
 * Staff record that a paid order which used a promotion was refunded, wholly or in part: the discount's share
 * of what was refunded goes back to the promotion's budget. The use does not: the customer has had it, and it
 * still counts against the promotion's and their own number of uses.
 *
 * It moves no money and tells no gateway: the refund itself is made by hand, and what is returned says how much
 * it comes to before tax, a waived set-up fee not taken off (PromotionRefund). Nor does it change the order,
 * which stays paid.
 *
 * $shares names every line of the order refunded so far by its number on the bill (1 for the first), with the
 * parts of it refunded so far, earlier refunds included: 5 months of 12, then 7 of 12 once two more are
 * refunded. A line not named counts as not refunded. The same shares sent twice therefore take nothing back the
 * second time and are refused.
 *
 * $shownVnd is what of the discount the person was shown as taken back already. When it is not what is on
 * record any more (a second click, somebody else's refund), nothing is written: what is recorded is never
 * changed or removed, so it is written only by someone who saw where it starts from.
 *
 * One transaction: the order FOR UPDATE, then the promotion's row by its UPDATE (BillingLocks' order). What was
 * taken back before is read once the order is held, so two of them run one after the other.
 */
final readonly class TakeBackPromotion
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @param  array<int, array{refunded: int, parts: int}>  $shares  by line number
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws PromotionRefused take_back_reason_required · text_too_long · share_invalid · order_not_found ·
     *                          order_not_paid · order_without_promotion · line_not_found · taken_back_since ·
     *                          nothing_to_take_back · counter_too_low · not_recorded
     */
    public function handle(User $actor, string $checkoutUlid, array $shares, int $shownVnd, string $reason): PromotionRefund
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $reason = Promotions::text($reason, 500) ?? throw new PromotionRefused(PromotionRefused::TAKE_BACK_REASON_REQUIRED);
        if ($shares === [] || array_any($shares, static fn (array $share): bool => ! PromotionRefund::isShare($share['refunded'], $share['parts']))) {
            throw new PromotionRefused(PromotionRefused::SHARE_INVALID);
        }

        try {
            return BillingLocks::run(static fn (BillingLocks $locks): PromotionRefund => self::work($locks, $actor, $checkoutUlid, $shares, $shownVnd, $reason));
        } catch (BillingRolledBack|QueryException $e) {
            report($e);

            // the only limit a take-back can pass is zero: the money counted on the promotion is less than its uses gave
            throw new PromotionRefused(BillingRefusal::constraint($e) === 'billing_promotions_spent_check'
                ? PromotionRefused::COUNTER_TOO_LOW : PromotionRefused::NOT_RECORDED, $e);
        }
    }

    /**
     * Inside the transaction.
     *
     * @param  array<int, array{refunded: int, parts: int}>  $shares
     */
    private static function work(BillingLocks $locks, User $actor, string $checkoutUlid, array $shares, int $shownVnd, string $reason): PromotionRefund
    {
        $checkout = $locks->checkout($checkoutUlid) ?? throw new PromotionRefused(PromotionRefused::ORDER_NOT_FOUND);
        if ($checkout->status !== 'paid') {
            throw new PromotionRefused(PromotionRefused::ORDER_NOT_PAID);
        }
        $use = PromotionUses::ofPaid(Cast::int($checkout->id));
        if (! $use instanceof stdClass) {
            throw new PromotionRefused(PromotionRefused::ORDER_WITHOUT_PROMOTION);
        }
        $lines = PromotionUses::lines(Cast::int($checkout->id));
        if (array_diff_key($shares, $lines) !== []) {
            throw new PromotionRefused(PromotionRefused::LINE_NOT_FOUND);
        }
        $already = Cast::int($use->taken_back_vnd);
        if ($already !== $shownVnd) {
            throw new PromotionRefused(PromotionRefused::TAKEN_BACK_SINCE);
        }
        $refund = PromotionRefund::of($lines, $already, $shares);
        if ($refund->partVnd === 0) {
            throw new PromotionRefused(PromotionRefused::NOTHING_TO_TAKE_BACK);
        }

        PromotionUses::takeBack($locks, $actor, Cast::int($use->id), Cast::int($use->promotion_id), $refund->partVnd, $reason);
        ksort($shares);
        Catalog::audit($actor, 'billing.promotion.taken_back', [
            'promotion' => Cast::string($use->promotion), 'name' => Cast::string($use->name), 'checkout' => Cast::string($checkout->ulid),
            'code' => Cast::string($checkout->code), 'reason' => $reason,
            'lines' => array_map(static fn (int $number, array $share): array => [
                'line' => $number, 'item' => $lines[$number]['item'], 'refunded' => $share['refunded'], 'parts' => $share['parts'],
            ], array_keys($shares), $shares),
            'taken_back_vnd' => $refund->partVnd, 'taken_back_in_all_vnd' => $refund->takenBackVnd,
            'refunded_in_all_vnd' => $refund->refundedVnd, 'discount_vnd' => Cast::int($use->discount_vnd),
        ]);

        return $refund;
    }
}
