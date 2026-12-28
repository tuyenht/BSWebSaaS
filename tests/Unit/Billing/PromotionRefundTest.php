<?php

use App\Modules\Billing\Support\PromotionRefund;

/*
 * What a refund of an order that used a promotion comes to: line by line, the refunded share of what was paid,
 * and the same share of that line's discount taken back, however many refunds it takes.
 */

/** @return array{net_vnd: int, discount_vnd: int} */
function prfLine(int $net, int $discount): array
{
    return ['net_vnd' => $net, 'discount_vnd' => $discount];
}

/** @return array{refunded: int, parts: int} */
function prfShare(int $refunded, int $parts): array
{
    return ['refunded' => $refunded, 'parts' => $parts];
}

it('refunds the share of what was paid, never of the price before the discount, and takes back the same share of the discount', function (): void {
    // 100 000 less 10 000; five months of twelve refunded
    $refund = PromotionRefund::of([1 => prfLine(90_000, 10_000)], 0, [1 => prfShare(5, 12)]);

    expect([$refund->refundedVnd, $refund->takenBackVnd, $refund->partVnd])->toBe([37_500, 4_167, 4_167]);
});

it('takes back the discount of the lines refunded only: a line the promotion did not reach gives back what was paid for it', function (array $shares, int $refunded, int $takenBack): void {
    // two services of 100 000, the first with 10 000 off
    $refund = PromotionRefund::of([1 => prfLine(90_000, 10_000), 2 => prfLine(100_000, 0)], 0, $shares);

    expect([$refund->refundedVnd, $refund->takenBackVnd])->toBe([$refunded, $takenBack]);
})->with([
    'only the one without discount' => [[1 => ['refunded' => 0, 'parts' => 1], 2 => ['refunded' => 1, 'parts' => 1]], 100_000, 0],
    'only the one with it' => [[1 => ['refunded' => 1, 'parts' => 1], 2 => ['refunded' => 0, 'parts' => 12]], 90_000, 10_000],
    'neither' => [[1 => ['refunded' => 0, 'parts' => 1], 2 => ['refunded' => 0, 'parts' => 1]], 0, 0],
    'both' => [[1 => ['refunded' => 1, 'parts' => 1], 2 => ['refunded' => 1, 'parts' => 1]], 190_000, 10_000],
    'a share of each' => [[2 => ['refunded' => 3, 'parts' => 4], 1 => ['refunded' => 1, 'parts' => 2]], 120_000, 5_000],
]);

it('rounds each line half up, once', function (int $discount, int $refunded, int $parts, int $expected): void {
    $one = PromotionRefund::of([1 => prfLine($discount, $discount)], 0, [1 => prfShare($refunded, $parts)]);
    $two = PromotionRefund::of([1 => prfLine($discount, $discount), 2 => prfLine($discount, $discount)], 0, [1 => prfShare($refunded, $parts), 2 => prfShare($refunded, $parts)]);

    expect([$one->partVnd, $one->refundedVnd, $two->partVnd, $two->refundedVnd])->toBe([$expected, $expected, 2 * $expected, 2 * $expected]);
})->with([[5, 1, 2, 3], [5, 1, 3, 2], [1, 1, 3, 0], [4, 1, 3, 1], [7, 7, 7, 7]]);

it('takes back exactly the discount once every line is refunded, and never more on the way, whatever the refunds before', function (): void {
    mt_srand(20261224);
    for ($i = 0; $i < 3_000; $i++) {
        // one to four lines the promotion reached and, but for every third order, one it did not
        $lines = [];
        foreach (range(1, mt_rand(1, 4)) as $number) {
            $lines[$number] = prfLine(mt_rand(0, 90_000_000), mt_rand(1, $i % 2 === 0 ? 50 : 50_000_000));
        }
        if ($i % 3 !== 0) {
            $lines[count($lines) + 1] = prfLine(mt_rand(1, 90_000_000), 0);
        }
        $paid = array_sum(array_column($lines, 'net_vnd'));
        $discount = array_sum(array_column($lines, 'discount_vnd'));

        $taken = 0;
        foreach (range(1, mt_rand(1, 6)) as $ignored) {
            $shares = array_map(static fn (): array => prfShare(0, 12), $lines);
            foreach ((array) array_rand($lines, mt_rand(1, count($lines))) as $number) {
                $parts = [3, 7, 12, 30, 365][mt_rand(0, 4)];
                $shares[$number] = prfShare(mt_rand(1, $parts), $parts);
            }
            $refund = PromotionRefund::of($lines, $taken, $shares);
            $taken += $refund->partVnd;
            if ($refund->partVnd < 0 || $taken !== $refund->takenBackVnd || $taken > $discount || $refund->refundedVnd > $paid) {
                $this->fail("{$discount} off {$paid}: {$taken} taken back");
            }
        }
        $last = PromotionRefund::of($lines, $taken, array_map(static fn (): array => prfShare(12, 12), $lines));
        expect($taken + $last->partVnd)->toBe($discount)->and($last->refundedVnd)->toBe($paid);
    }
});

it('takes nothing back for shares the refunds before already covered', function (): void {
    $lines = [1 => prfLine(90_000, 10_000)];

    expect(PromotionRefund::of($lines, 4_167, [1 => prfShare(5, 12)])->partVnd)->toBe(0)
        ->and(PromotionRefund::of($lines, 4_167, [1 => prfShare(1, 12)])->partVnd)->toBe(0)
        ->and(PromotionRefund::of($lines, 4_167, [1 => prfShare(1, 12)])->takenBackVnd)->toBe(4_167);
});

it('adds a line refunded later to what the lines before took back', function (int $refunded, int $part, int $inAll): void {
    // 100 000 off the first line, refunded whole and recorded; 300 000 off the second
    $refund = PromotionRefund::of([1 => prfLine(900_000, 100_000), 2 => prfLine(2_700_000, 300_000)], 100_000, [1 => prfShare(12, 12), 2 => prfShare($refunded, 12)]);

    expect([$refund->partVnd, $refund->takenBackVnd])->toBe([$part, $inAll]);
})->with([[0, 0, 100_000], [6, 150_000, 250_000], [12, 300_000, 400_000]]);

it('refuses a refund that leaves out a line of the order', function (array $shares): void {
    expect(fn () => PromotionRefund::of([1 => prfLine(900_000, 100_000), 2 => prfLine(2_700_000, 300_000)], 100_000, $shares))->toThrow(InvalidArgumentException::class);
})->with([
    'the one refunded before' => [[2 => ['refunded' => 6, 'parts' => 12]]],
    'the other' => [[1 => ['refunded' => 12, 'parts' => 12]]],
    'both' => [[]],
]);

it('refuses a share that is not part of a line, a line the order has not, no line, and more taken back than was given', function (int $already, array $shares): void {
    expect(fn () => PromotionRefund::of([1 => prfLine(90_000, 10_000)], $already, $shares))->toThrow(InvalidArgumentException::class);
})->with([
    'more than the parts' => [0, [1 => ['refunded' => 13, 'parts' => 12]]],
    'below zero' => [0, [1 => ['refunded' => -1, 'parts' => 12]]],
    'of no parts' => [0, [1 => ['refunded' => 1, 'parts' => 0]]],
    'none of no parts' => [0, [1 => ['refunded' => 0, 'parts' => 0]]],
    'of too many parts' => [0, [1 => ['refunded' => 1, 'parts' => PromotionRefund::MAX_PARTS + 1]]],
    'another line' => [0, [1 => ['refunded' => 1, 'parts' => 1], 2 => ['refunded' => 1, 'parts' => 1]]],
    'no line' => [0, []],
    'more taken back than given' => [10_001, [1 => ['refunded' => 1, 'parts' => 12]]],
    'less than nothing taken back' => [-1, [1 => ['refunded' => 1, 'parts' => 12]]],
]);
