<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use InvalidArgumentException;

/**
 * What a plan change paid mid-period costs (billing-pricing-spec §8.9, §12.8, §12.11): the difference of
 * the two plans' amounts for one period, before tax, times the share of the period still to run, in whole
 * days. Integer VND, rounded half up (spec l.450). The tax is added on the bill (VatMath), at the new
 * plan's rate.
 *
 * The bill line shows it as the new plan for the days left (its unit price) less what is left of the plan
 * being replaced (its discount: the credit, never a line below zero), so unit − credit = the difference.
 *
 * Days: counted from the last moment the change can be paid (its checkout's expiry) to the period's end,
 * whole days rounded DOWN, so a payment made in time never pays for a day the old plan ran; the period's
 * length is its whole days, rounded (28 to 31 for a month, 365 or 366 for a year).
 */
final class Proration
{
    public const int DAY_SECONDS = 86_400;

    /**
     * The days left and the days of the period, from the seconds between the checkout's expiry and the
     * period's end and the seconds the period lasts; null when not one whole day is left.
     *
     * @return array{left: int, total: int}|null
     */
    public static function days(int $secondsLeft, int $periodSeconds): ?array
    {
        if ($periodSeconds <= 0) {
            throw new InvalidArgumentException('A period lasts some time.');
        }
        $total = max(1, intdiv($periodSeconds + intdiv(self::DAY_SECONDS, 2), self::DAY_SECONDS));
        $left = $secondsLeft <= 0 ? 0 : min($total, intdiv($secondsLeft, self::DAY_SECONDS));

        return $left < 1 ? null : ['left' => $left, 'total' => $total];
    }

    /**
     * The bill of a change from a plan worth $heldNet a period to one worth $newNet, with $left of $total
     * days to run: unit (the new plan for those days), credit (what is left of the old one), net = unit −
     * credit; unit and net each rounded half up from their exact share.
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
        $net = self::halfUp(($newNet - $heldNet) * $left, $total);
        $unit = self::halfUp($newNet * $left, $total);

        // rounding half up never decreases: the new plan's share is never below the difference's, so the
        // credit is never negative
        return ['unit' => $unit, 'credit' => $unit - $net, 'net' => $net];
    }

    /** $numerator / $denominator rounded half up, for $numerator ≥ 0 and $denominator > 0. */
    private static function halfUp(int $numerator, int $denominator): int
    {
        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }
}
