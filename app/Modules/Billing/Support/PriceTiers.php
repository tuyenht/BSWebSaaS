<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Unit prices by tier (billing_item_price_tiers; billing-pricing-spec §13.11–13.12): a price row's unit
 * price holds below its first tier, and each tier's price from its unit on, so 3 extra languages at
 * 199 000 ₫ with a tier (2, 149 000 ₫) cost 199 000 + 2 × 149 000 = 497 000 ₫. A tier with no price is
 * quoted by hand from its unit on. The twin of the database's billing_tier_amount(), which the line
 * guards use: the two must agree (a test compares them).
 *
 * @phpstan-type Tier array{from: int, vnd: int|null}
 */
final class PriceTiers
{
    /** The most tiers a price row has (the database refuses a ninth). */
    public const int MAX_TIERS = 8;

    /**
     * What $qty units cost: each unit at the price of its band, $unitVnd below the first tier; null when
     * $qty reaches a tier quoted by hand.
     *
     * @param  list<Tier>  $tiers  ascending from
     */
    public static function amount(int $unitVnd, array $tiers, int $qty): ?int
    {
        if ($qty < 0) {
            throw new InvalidArgumentException("{$qty} units are not a quantity");
        }
        $total = 0;
        $band = $unitVnd;
        $from = 1;
        foreach ($tiers as $tier) {
            if ($tier['from'] > $qty) {
                break;
            }
            $total += $band * ($tier['from'] - $from);
            if ($tier['vnd'] === null) {
                return null;
            }
            $band = $tier['vnd'];
            $from = $tier['from'];
        }

        return $total + $band * ($qty - $from + 1);
    }

    /**
     * The price of unit $n alone (the first unit is 1): the price of its band, null when it is quoted by hand.
     *
     * @param  list<Tier>  $tiers  ascending from
     */
    public static function unitAt(int $unitVnd, array $tiers, int $n): ?int
    {
        $price = $unitVnd;
        foreach ($tiers as $tier) {
            if ($tier['from'] > $n) {
                break;
            }
            $price = $tier['vnd'];
        }

        return $price;
    }

    /**
     * The tiers of each price row of $priceIds, ascending, in one query; a row with none is left out.
     *
     * @param  list<int>  $priceIds
     * @return array<int, list<Tier>>
     */
    public static function of(array $priceIds): array
    {
        if ($priceIds === []) {
            return [];
        }
        $tiers = [];
        foreach (DB::table('billing_item_price_tiers')->whereIn('price_id', array_values(array_unique($priceIds)))
            ->orderBy('price_id')->orderBy('from_unit')->get(['price_id', 'from_unit', 'unit_price_vnd']) as $row) {
            $r = (array) $row;
            $tiers[Cast::int($r['price_id'])][] = [
                'from' => Cast::int($r['from_unit']),
                'vnd' => $r['unit_price_vnd'] === null ? null : Cast::int($r['unit_price_vnd']),
            ];
        }

        return $tiers;
    }
}
