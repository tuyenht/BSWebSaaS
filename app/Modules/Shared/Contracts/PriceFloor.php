<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Carbon\CarbonImmutable;

/**
 * The lowest price, before tax, an item of the sales catalog may be sold at (billing-pricing-spec §4,
 * §12.2, §12.11): per month for a monthly item, per purchase for a one-off. Integer VND (D5), never
 * below what the item costs the platform. Billing\Actions\SchedulePrice refuses a price under it, so the
 * screen, the command line and any later API are held alike.
 *
 * In Shared\Contracts because the costs it reads belong to the AI coordination side of the console
 * (Admin), while the catalog's writers live in Billing, which Admin uses: Billing calling Admin back
 * would close a cycle.
 */
interface PriceFloor
{
    /** The floor of the item with $itemCode at $at, or null when no floor applies («Không áp dụng»). */
    public function floorFor(string $itemCode, CarbonImmutable $at): ?int;
}
