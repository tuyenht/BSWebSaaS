<?php

use App\Modules\Billing\Support\PromotionRefund;

/*
 * What a refund of an order that used a promotion comes to: the unused share of what was paid, and the same
 * share of the discount taken back, however many refunds it takes.
 */

it('refunds the unused share of what was paid, never of the price before the discount, and takes back the same share of the discount', function (): void {
    // 100 000 less 10 000; five months of twelve unused
    $refund = PromotionRefund::of(90_000, 10_000, 0, 5, 12);

    expect([$refund->refundedVnd, $refund->takenBackVnd, $refund->partVnd])->toBe([37_500, 4_167, 4_167]);
});

it('rounds half up, once', function (int $discount, int $unused, int $parts, int $expected): void {
    expect(PromotionRefund::of($discount, $discount, 0, $unused, $parts))->partVnd->toBe($expected)->refundedVnd->toBe($expected);
})->with([[5, 1, 2, 3], [5, 1, 3, 2], [1, 1, 3, 0], [4, 1, 3, 1], [7, 7, 7, 7]]);

it('takes back exactly the discount once the whole order is refunded, and never more on the way, whatever the refunds before', function (): void {
    mt_srand(20261224);
    for ($i = 0; $i < 3_000; $i++) {
        $discount = mt_rand(1, $i % 2 === 0 ? 50 : 50_000_000);
        $paid = mt_rand(0, 90_000_000);
        $taken = 0;
        foreach (range(1, mt_rand(1, 6)) as $ignored) {
            $parts = [3, 7, 12, 30, 365][mt_rand(0, 4)];
            $refund = PromotionRefund::of($paid, $discount, $taken, mt_rand(1, $parts), $parts);
            $taken += $refund->partVnd;
            if ($refund->partVnd < 0 || $taken !== $refund->takenBackVnd || $taken > $discount || $refund->refundedVnd > $paid) {
                $this->fail("{$discount} off {$paid}: {$taken} taken back");
            }
        }
        $last = PromotionRefund::of($paid, $discount, $taken, 12, 12);
        expect($taken + $last->partVnd)->toBe($discount)->and($last->refundedVnd)->toBe($paid);
    }
});

it('takes nothing back for a share the refunds before already covered', function (): void {
    expect(PromotionRefund::of(90_000, 10_000, 4_167, 5, 12)->partVnd)->toBe(0)
        ->and(PromotionRefund::of(90_000, 10_000, 4_167, 1, 12)->partVnd)->toBe(0)
        ->and(PromotionRefund::of(90_000, 10_000, 4_167, 1, 12)->takenBackVnd)->toBe(4_167);
});

it('refuses a share that is not part of an order, and more taken back than was given', function (int $already, int $unused, int $parts): void {
    expect(fn () => PromotionRefund::of(90_000, 10_000, $already, $unused, $parts))->toThrow(InvalidArgumentException::class);
})->with([[0, 0, 12], [0, 13, 12], [0, -1, 12], [0, 1, 0], [0, 1, PromotionRefund::MAX_PARTS + 1], [10_001, 1, 12], [-1, 1, 12]]);
