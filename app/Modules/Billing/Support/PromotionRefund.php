<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use InvalidArgumentException;

/**
 * What a refund of a paid order that used a promotion comes to, before tax: the customer gets back the unused
 * share of what they paid, never of the price before the discount, and the same share of the discount is taken
 * back from them.
 *
 * The share is always the one refunded in ALL so far (5 months of 12, then 7 of 12 once two more are refunded),
 * and what this refund takes back is that share of the discount less what was taken back before. So however an
 * order is refunded, what is taken back in all is the discount's share rounded once: the whole order refunded
 * takes back the whole discount, to the đồng, and nothing ever takes back more. A share of each refund alone,
 * rounded each time, would drift (three thirds of 100 ₫ are 99).
 *
 * Integer VND, rounded half up (Proration::halfUp()).
 */
final readonly class PromotionRefund
{
    /** The most parts an order is split in for a share: the days of over a hundred years. */
    public const int MAX_PARTS = 40_000;

    private function __construct(
        /** What the customer gets back in all, before tax, refunds made earlier included. */
        public int $refundedVnd,
        /** What of the discount is taken back in all, earlier refunds included. */
        public int $takenBackVnd,
        /** What this refund takes back; 0 when the share says nothing more than the earlier refunds did. */
        public int $partVnd,
    ) {}

    /**
     * @param  int  $paidNetVnd  what the order came to before tax, the discount already off
     * @param  int  $discountVnd  what the promotion took off it
     * @param  int  $alreadyVnd  what of the discount was taken back before
     * @param  int  $unused  the parts refunded in all, this refund included…
     * @param  int  $parts  …of the parts the order paid for
     */
    public static function of(int $paidNetVnd, int $discountVnd, int $alreadyVnd, int $unused, int $parts): self
    {
        if ($paidNetVnd < 0 || $discountVnd < 0 || $alreadyVnd < 0 || $alreadyVnd > $discountVnd) {
            throw new InvalidArgumentException('What was paid and discounted is known, and no more was taken back than was given.');
        }
        if (! self::isShare($unused, $parts)) {
            throw new InvalidArgumentException('A refund is of some of the parts an order paid for, at most all of them.');
        }
        $takenBack = max($alreadyVnd, Proration::halfUp($discountVnd * $unused, $parts));

        return new self(Proration::halfUp($paidNetVnd * $unused, $parts), $takenBack, $takenBack - $alreadyVnd);
    }

    /** Whether $unused of $parts is a share of an order: some of it, at most all of it. */
    public static function isShare(int $unused, int $parts): bool
    {
        return $unused >= 1 && $unused <= $parts && $parts <= self::MAX_PARTS;
    }
}
