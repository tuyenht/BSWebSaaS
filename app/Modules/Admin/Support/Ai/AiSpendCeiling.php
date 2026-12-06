<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use InvalidArgumentException;

/**
 * The one margin rule (owner 06/12/2026, issue #1260): a plan's margin = price − non-AI cost − AI cost,
 * and it must stay ≥ price × floor. Hence the most the AI of one subscription may cost in a month:
 * price × (1 − floor) − non-AI cost. There is no «x% of the plan price for AI».
 *
 * Integer arithmetic only (D5): VND and basis points in, micro-USD out, every rounding against
 * spending (the ceiling rounds down). Pure: the economics row and the rate come from the caller
 * (AiPlanEconomics::inForce, AiFxRate::inForce).
 */
final class AiSpendCeiling
{
    /** The AI budget of a month in VND (never below 0). */
    public static function budgetVnd(int $priceVnd, int $otherCostVnd, int $floorBp): int
    {
        if ($priceVnd < 0 || $otherCostVnd < 0 || $floorBp < 0 || $floorBp > 9999) {
            throw new InvalidArgumentException('price and cost are ≥ 0, the floor is 0–9999 basis points.');
        }
        if ($priceVnd > intdiv(PHP_INT_MAX, 10_000)) {
            throw new InvalidArgumentException('price too large.');
        }

        return max(0, intdiv($priceVnd * (10_000 - $floorBp), 10_000) - $otherCostVnd);
    }

    /** The AI budget of a month in micro-USD at $vndPerUsd dong per dollar (rounded down). */
    public static function ceilingMicroUsd(int $priceVnd, int $otherCostVnd, int $floorBp, int $vndPerUsd): int
    {
        if ($vndPerUsd <= 0) {
            throw new InvalidArgumentException('the exchange rate is > 0.');
        }
        $budget = self::budgetVnd($priceVnd, $otherCostVnd, $floorBp);
        if ($budget > intdiv(PHP_INT_MAX, 1_000_000)) {
            throw new InvalidArgumentException('budget too large.');
        }

        return intdiv($budget * 1_000_000, $vndPerUsd);
    }

    /** A cost in micro-USD in VND at $vndPerUsd (rounded up: a cost is never understated). */
    public static function microUsdToVnd(int $microUsd, int $vndPerUsd): int
    {
        if ($microUsd < 0 || $vndPerUsd <= 0 || $microUsd > intdiv(PHP_INT_MAX, $vndPerUsd)) {
            throw new InvalidArgumentException('cost ≥ 0 and rate > 0 within range.');
        }

        return intdiv($microUsd * $vndPerUsd + 999_999, 1_000_000);
    }

    /** Whether price − other cost − AI cost ≥ price × floor (all VND). */
    public static function marginHolds(int $priceVnd, int $otherCostVnd, int $aiCostVnd, int $floorBp): bool
    {
        return ($priceVnd - $otherCostVnd - $aiCostVnd) * 10_000 >= $priceVnd * $floorBp;
    }
}
