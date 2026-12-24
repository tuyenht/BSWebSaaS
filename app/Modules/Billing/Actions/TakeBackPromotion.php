<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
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
 * it comes to before tax (PromotionRefund). Nor does it change the order, which stays paid.
 *
 * $unused of $parts is what was refunded of the order in ALL, earlier refunds included: 5 months of 12, then 7
 * of 12 once two more are refunded. The same share sent twice (a second click, two people at once) therefore
 * takes nothing back the second time and is refused.
 *
 * One transaction: the order FOR UPDATE, then the promotion's row by its UPDATE (BillingLocks' order). What was
 * taken back before is read once the order is held, so two of them run one after the other.
 */
final readonly class TakeBackPromotion
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws PromotionRefused take_back_reason_required · text_too_long · share_invalid · order_not_found ·
     *                          order_not_paid · order_without_promotion · nothing_to_take_back · not_recorded
     */
    public function handle(User $actor, string $checkoutUlid, int $unused, int $parts, string $reason): PromotionRefund
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $reason = Promotions::text($reason, 500) ?? throw new PromotionRefused(PromotionRefused::TAKE_BACK_REASON_REQUIRED);
        if (! PromotionRefund::isShare($unused, $parts)) {
            throw new PromotionRefused(PromotionRefused::SHARE_INVALID);
        }

        try {
            return BillingLocks::run(static fn (BillingLocks $locks): PromotionRefund => self::work($locks, $actor, $checkoutUlid, $unused, $parts, $reason));
        } catch (BillingRolledBack|QueryException $e) {
            report($e);

            throw new PromotionRefused(PromotionRefused::NOT_RECORDED, $e);
        }
    }

    /** Inside the transaction. */
    private static function work(BillingLocks $locks, User $actor, string $checkoutUlid, int $unused, int $parts, string $reason): PromotionRefund
    {
        $checkout = $locks->checkout($checkoutUlid) ?? throw new PromotionRefused(PromotionRefused::ORDER_NOT_FOUND);
        if ($checkout->status !== 'paid') {
            throw new PromotionRefused(PromotionRefused::ORDER_NOT_PAID);
        }
        $use = PromotionUses::ofPaid(Cast::int($checkout->id));
        if (! $use instanceof stdClass) {
            throw new PromotionRefused(PromotionRefused::ORDER_WITHOUT_PROMOTION);
        }
        $refund = PromotionRefund::of(Cast::int($use->net_vnd), Cast::int($use->discount_vnd), Cast::int($use->taken_back_vnd), $unused, $parts);
        if ($refund->partVnd === 0) {
            throw new PromotionRefused(PromotionRefused::NOTHING_TO_TAKE_BACK);
        }

        PromotionUses::takeBack($locks, $actor, Cast::int($use->id), Cast::int($use->promotion_id), $refund->partVnd, $reason);
        Catalog::audit($actor, 'billing.promotion.taken_back', [
            'promotion' => Cast::string($use->promotion), 'name' => Cast::string($use->name), 'checkout' => Cast::string($checkout->ulid),
            'code' => Cast::string($checkout->code), 'reason' => $reason, 'unused' => $unused, 'parts' => $parts, 'taken_back_vnd' => $refund->partVnd,
            'taken_back_in_all_vnd' => $refund->takenBackVnd, 'refunded_in_all_vnd' => $refund->refundedVnd, 'discount_vnd' => Cast::int($use->discount_vnd),
        ]);

        return $refund;
    }
}
