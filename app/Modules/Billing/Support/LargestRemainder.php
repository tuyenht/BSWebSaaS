<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * Shares whole đồng over parts in proportion to their weights, adding up exactly: each part its whole share
 * rounded down, the đồng left over one each to the parts with the largest remainders (the lower key on a
 * tie). A total of at most the weights' sum never gives a part more than its weight.
 */
final class LargestRemainder
{
    /**
     * @param  array<int, int>  $weights  part => weight, 0 or more; total × weight stays within 64 bits
     * @return array<int, int> part => its share, in the order given; all 0 when the weights are
     */
    public static function share(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $shares = [];
        $remainders = [];
        foreach ($weights as $part => $weight) {
            $shares[$part] = $sum === 0 ? 0 : intdiv($total * $weight, $sum);
            $remainders[$part] = $sum === 0 ? 0 : ($total * $weight) % $sum;
        }
        if ($sum === 0) {
            return $shares;
        }
        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice($order, 0, $total - array_sum($shares)) as $part) {
            $shares[$part]++;
        }

        return $shares;
    }
}
