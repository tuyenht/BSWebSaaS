<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use InvalidArgumentException;

/**
 * What a refund of a paid order that used a promotion comes to, before tax: line by line, the customer gets back
 * the refunded share of what they paid for the line, never of its price before the discount, and the same share
 * of what the promotion took off that line is taken back. A line the promotion did not reach is refunded on what
 * was paid for it and takes nothing back.
 *
 * A line's share is what was refunded of it so far, this refund included (5 months of 12, then 7 of 12 once two
 * more are refunded), and every line refunded so far is named each time: one that is not named counts as not
 * refunded. What is taken back in all is the sum of the lines' shares of the discount, each rounded once, and
 * this refund takes back that sum less what was taken back before. So however an order is refunded, all its lines
 * refunded take back the whole discount, to the đồng, and nothing ever takes back more. A share of each refund
 * alone, rounded each time, would drift (three thirds of 100 ₫ are 99).
 *
 * refundedVnd is what was paid times the share, nothing else: a set-up fee waived because a yearly period was
 * bought with it (billing-pricing-spec §13.12, §13.13) is not taken off it here. Whoever pays the refund does that.
 *
 * Integer VND, rounded half up (Proration::halfUp()).
 */
final readonly class PromotionRefund
{
    /** The most parts a line is split in for a share: the days of over a hundred years. */
    public const int MAX_PARTS = 40_000;

    private function __construct(
        /** What the customer gets back in all, before tax, refunds made earlier included; a waived set-up fee is not taken off. */
        public int $refundedVnd,
        /** What of the discount is taken back in all, earlier refunds included. */
        public int $takenBackVnd,
        /** What this refund takes back; 0 when the shares say nothing more than the earlier refunds did. */
        public int $partVnd,
    ) {}

    /**
     * @param  array<int, array{net_vnd: int, discount_vnd: int}>  $lines  the order's lines by their number on the bill: what each came to before tax, its discount already off, and what the promotion took off it
     * @param  int  $alreadyVnd  what of the order's discount was taken back before
     * @param  array<int, array{refunded: int, parts: int}>  $shares  by line number, the parts of it refunded so far, this refund included, of the parts it paid for
     */
    public static function of(array $lines, int $alreadyVnd, array $shares): self
    {
        $discountVnd = 0;
        foreach ($lines as $line) {
            if ($line['net_vnd'] < 0 || $line['discount_vnd'] < 0) {
                throw new InvalidArgumentException('What was paid and discounted on each line is known.');
            }
            $discountVnd += $line['discount_vnd'];
        }
        if ($alreadyVnd < 0 || $alreadyVnd > $discountVnd) {
            throw new InvalidArgumentException('No more was taken back than was given.');
        }
        if ($shares === []) {
            throw new InvalidArgumentException('A refund is of at least one line.');
        }

        $refunded = 0;
        $takenBack = 0;
        foreach ($shares as $number => ['refunded' => $parts, 'parts' => $of]) {
            $line = $lines[$number] ?? throw new InvalidArgumentException('A refund is of the lines of its order.');
            if (! self::isShare($parts, $of)) {
                throw new InvalidArgumentException('A refund is of some of the parts a line paid for, at most all of them.');
            }
            $refunded += Proration::halfUp($line['net_vnd'] * $parts, $of);
            $takenBack += Proration::halfUp($line['discount_vnd'] * $parts, $of);
        }
        $takenBack = max($alreadyVnd, $takenBack);

        return new self($refunded, $takenBack, $takenBack - $alreadyVnd);
    }

    /** Whether $refunded of $parts is a share of a line: some of it, at most all of it. */
    public static function isShare(int $refunded, int $parts): bool
    {
        return $refunded >= 1 && $refunded <= $parts && $parts <= self::MAX_PARTS;
    }
}
