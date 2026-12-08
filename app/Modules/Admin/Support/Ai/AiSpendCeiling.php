<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use InvalidArgumentException;

/**
 * The one margin rule (owner 06/12/2026, issue #1260):
 *
 *   margin = net revenue − non-AI cost − AI cost × (1 + surcharge) ≥ net revenue × floor
 *   net revenue = price ÷ (1 + VAT)
 *
 * VAT (sale_vat_bp) is inside the sale price and is not ours; the surcharge (ai_cost_surcharge_bp)
 * loads provider list prices with what really comes on top (foreign-contractor VAT/CIT, card fees, FX
 * spread). There is no «x% of the plan price for AI». Hence the most the AI of one subscription may
 * cost in a month at provider list prices: (net × (1 − floor) − non-AI cost) ÷ (1 + surcharge).
 *
 * Integer arithmetic only (D5): VND and basis points in, VND or micro-USD out. Every rounding goes
 * against spending: revenue rounds down, costs round up, the ceiling rounds down. Pure: the economics
 * row and the rate come from the caller (AiPlanEconomics::inForce, AiFxRate::inForce).
 */
final class AiSpendCeiling
{
    private const int BP = 10_000;

    /** The price without the VAT it includes (rounded down). */
    public static function netRevenueVnd(int $priceVnd, int $vatBp): int
    {
        self::check($priceVnd >= 0 && $priceVnd <= intdiv(PHP_INT_MAX, self::BP), 'price is ≥ 0 and in range.');
        self::check($vatBp >= 0 && $vatBp <= 2000, 'VAT is 0–2000 basis points.');

        return intdiv($priceVnd * self::BP, self::BP + $vatBp);
    }

    /** An AI cost at provider list prices, loaded with the surcharge (rounded up). */
    public static function loadedCostVnd(int $listCostVnd, int $surchargeBp): int
    {
        self::check($listCostVnd >= 0 && $listCostVnd <= intdiv(PHP_INT_MAX, 2 * self::BP), 'cost is ≥ 0 and in range.');
        self::check($surchargeBp >= 0 && $surchargeBp <= 5000, 'the surcharge is 0–5000 basis points.');

        return intdiv($listCostVnd * (self::BP + $surchargeBp) + self::BP - 1, self::BP);
    }

    /** The month's AI budget in VND at provider list prices (rounded down, never below 0). */
    public static function budgetVnd(int $priceVnd, int $otherCostVnd, int $floorBp, int $vatBp = 0, int $surchargeBp = 0): int
    {
        self::check($otherCostVnd >= 0, 'the non-AI cost is ≥ 0.');
        self::check($floorBp >= 0 && $floorBp <= 9999, 'the floor is 0–9999 basis points.');
        self::check($surchargeBp >= 0 && $surchargeBp <= 5000, 'the surcharge is 0–5000 basis points.');

        $net = self::netRevenueVnd($priceVnd, $vatBp);
        $loaded = max(0, intdiv($net * (self::BP - $floorBp), self::BP) - $otherCostVnd);

        return intdiv($loaded * self::BP, self::BP + $surchargeBp);
    }

    /** The month's AI budget in micro-USD at provider list prices, at $vndPerUsd dong per dollar (rounded down). */
    public static function ceilingMicroUsd(int $priceVnd, int $otherCostVnd, int $floorBp, int $vndPerUsd, int $vatBp = 0, int $surchargeBp = 0): int
    {
        self::check($vndPerUsd > 0, 'the exchange rate is > 0.');
        $budget = self::budgetVnd($priceVnd, $otherCostVnd, $floorBp, $vatBp, $surchargeBp);
        self::check($budget <= intdiv(PHP_INT_MAX, 1_000_000), 'budget too large.');

        return intdiv($budget * 1_000_000, $vndPerUsd);
    }

    /** A cost in micro-USD in VND at $vndPerUsd (rounded up: a cost is never understated). */
    public static function microUsdToVnd(int $microUsd, int $vndPerUsd): int
    {
        self::check($microUsd >= 0 && $vndPerUsd > 0 && $microUsd <= intdiv(PHP_INT_MAX, $vndPerUsd), 'cost ≥ 0 and rate > 0 within range.');

        return intdiv($microUsd * $vndPerUsd + 999_999, 1_000_000);
    }

    /** Whether net − other cost − AI list cost × (1 + surcharge) ≥ net × floor (all VND). */
    public static function marginHolds(int $priceVnd, int $otherCostVnd, int $aiListCostVnd, int $floorBp, int $vatBp = 0, int $surchargeBp = 0): bool
    {
        self::check($otherCostVnd >= 0, 'the non-AI cost is ≥ 0.');
        self::check($floorBp >= 0 && $floorBp <= 9999, 'the floor is 0–9999 basis points.');
        $net = self::netRevenueVnd($priceVnd, $vatBp);

        return ($net - $otherCostVnd - self::loadedCostVnd($aiListCostVnd, $surchargeBp)) * self::BP >= $net * $floorBp;
    }

    private static function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new InvalidArgumentException($message);
        }
    }
}
