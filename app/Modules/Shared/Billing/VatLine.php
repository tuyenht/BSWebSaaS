<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use InvalidArgumentException;

/**
 * The tax of one (tax code, rate) group of a bill: the group's amount before tax and its tax, worked out
 * once for the group (VatMath). The constructor refuses a tax that is not VatMath's for that amount and
 * rate, and a rate the tax code does not carry.
 */
final readonly class VatLine
{
    public function __construct(
        public TaxCode $taxCode,
        public int $vatRateBp,
        public int $netVnd,
        public int $vatVnd,
    ) {
        if (! $taxCode->admits($vatRateBp)) {
            throw new InvalidArgumentException("Tax '{$taxCode->value}' cannot carry a rate of {$vatRateBp} basis points.");
        }
        Checks::money($netVnd, 'The amount before tax');
        Checks::money($vatVnd, 'The tax');
        if ($vatVnd !== VatMath::vatFor($netVnd, $vatRateBp)) {
            throw new InvalidArgumentException("The tax on {$netVnd} at {$vatRateBp} basis points is not {$vatVnd}.");
        }
    }
}
