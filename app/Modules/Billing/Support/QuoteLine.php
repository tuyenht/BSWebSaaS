<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Billing\CheckoutLine;

/**
 * One line of a quote: the bill line as the gateway and invoice see it, with the catalog rows it was
 * priced from (the item, and the price row in force), which a checkout records and never shows.
 */
final readonly class QuoteLine
{
    public function __construct(
        public CheckoutLine $line,
        public int $itemId,
        public int $priceId,
    ) {}
}
