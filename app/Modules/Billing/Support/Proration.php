<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use InvalidArgumentException;

/**
 * What a plan change paid mid-period costs (billing-pricing-spec §8.9, §12.8, §12.11): the difference of
 * the two plans' amounts for one period, before tax, times the share of the period still to run, in whole
 * days. Integer VND, rounded down (the customer never pays a part of a đồng). The tax is added on the bill
 * (VatMath), at the new plan's rate.
 *
 * The bill line shows it as the new plan for the days left (its unit price) less what is left of the plan
 * being replaced (its discount: the credit, never a line below zero), so unit − credit = the difference.
 *
 * Days: the day under way counts as left (a change on the last day pays for that day); the period's length
 * is its whole days, rounded (28 to 31 for a month, 365 or 366 for a year).
 */
final class Proration
{
    public const int DAY_SECONDS = 86_400;

    /**
     * The days left and the days of the period, from the seconds left until it ends and the seconds it
     * lasts; null when nothing is left.
     *
     * @return array{left: int, total: int}|null
     */
    public static function days(int $secondsLeft, int $periodSeconds): ?array
    {
        if ($periodSeconds <= 0) {
            throw new InvalidArgumentException('A period lasts some time.');
        }
        if ($secondsLeft <= 0) {
            return null;
        }
        $total = max(1, intdiv($periodSeconds + intdiv(self::DAY_SECONDS, 2), self::DAY_SECONDS));

        return ['left' => min($total, intdiv($secondsLeft + self::DAY_SECONDS - 1, self::DAY_SECONDS)), 'total' => $total];
    }

    /**
     * The bill of a change from a plan worth $heldNet a period to one worth $newNet, with $left of $total
     * days to run: unit (the new plan for those days), credit (what is left of the old one), net = unit −
     * credit, each rounded down from its exact share.
     *
     * @return array{unit: int, credit: int, net: int}
     */
    public static function of(int $newNet, int $heldNet, int $left, int $total): array
    {
        if ($newNet < 0 || $heldNet < 0 || $newNet < $heldNet) {
            throw new InvalidArgumentException('A change paid now costs at least what the plan it replaces costs.');
        }
        if ($total < 1 || $left < 1 || $left > $total) {
            throw new InvalidArgumentException('A change is paid for some of the days of its period.');
        }
        $net = intdiv(($newNet - $heldNet) * $left, $total);
        $unit = intdiv($newNet * $left, $total);

        // floor is monotone: the new plan's share is never below the difference's, so the credit is never negative
        return ['unit' => $unit, 'credit' => $unit - $net, 'net' => $net];
    }
}
