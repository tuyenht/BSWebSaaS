<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Billing\CheckoutLine;

/**
 * One line of a quote: the bill line as the gateway and invoice see it, with the catalog rows it was
 * priced from (the item, and the price row in force), which a checkout records and never shows, and the
 * part of the line's discount its price row's tiers take off (PriceTiers: unit × quantity less the
 * tiered amount), which the checkout and the subscription record beside it. That part is no discount
 * given: a report of discounts reads discount − tier saving. The part a promotion gave (PromotionPricing) is
 * kept beside it on the checkout only: what a subscription holds never carries it. A plan change to the custom plan is billed on
 * one line with no price row (priceId null): its features' rows are held by the set it waits as.
 */
final readonly class QuoteLine
{
    public function __construct(
        public CheckoutLine $line,
        public int $itemId,
        public ?int $priceId,
        public int $tierSavingVnd = 0,
        public int $promotionDiscountVnd = 0,
    ) {}
}
