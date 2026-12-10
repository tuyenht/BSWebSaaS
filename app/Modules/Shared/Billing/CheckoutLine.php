<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use InvalidArgumentException;

/**
 * One line of a bill (billing_checkout_lines), as a gateway or an invoice is told it: the sales item by
 * its code (never an id), its name in the buyer's language at the time, quantity × unit price less a
 * discount (an upgrade's credit included) = the amount before tax, and the tax code and rate of its price.
 * Integer VND. The constructor refuses what the database's line columns refuse: money below zero, a net
 * that is not unit × quantity − discount, a rate the tax code does not carry, a quantity above what the
 * `integer` column holds (2 147 483 647; the rate's `smallint` is held by the 0..2000 rule).
 */
final readonly class CheckoutLine
{
    public function __construct(
        public string $itemCode,
        public string $label,
        public int $quantity,
        public int $unitPriceVnd,
        public int $discountVnd,
        public int $netVnd,
        public TaxCode $taxCode,
        public int $vatRateBp,
    ) {
        Checks::text($itemCode, 'The item code', 255);
        Checks::text($label, 'The line text', 200);
        if ($quantity < 1 || $quantity > Checks::INT4_MAX) {
            throw new InvalidArgumentException("A line has a quantity of at least 1 and at most 2 147 483 647, got {$quantity}.");
        }
        Checks::money($unitPriceVnd, 'The unit price');
        Checks::money($discountVnd, 'The discount');
        Checks::money($netVnd, 'The amount before tax');
        if ($unitPriceVnd > intdiv(PHP_INT_MAX, $quantity)) {
            throw new InvalidArgumentException('The unit price times the quantity is too large.');
        }
        if ($netVnd !== $unitPriceVnd * $quantity - $discountVnd) {
            throw new InvalidArgumentException(
                "The amount before tax {$netVnd} is not the unit price {$unitPriceVnd} × {$quantity} less the discount {$discountVnd}."
            );
        }
        if (! $taxCode->admits($vatRateBp)) {
            throw new InvalidArgumentException("A line taxed '{$taxCode->value}' cannot carry a rate of {$vatRateBp} basis points.");
        }
    }
}
