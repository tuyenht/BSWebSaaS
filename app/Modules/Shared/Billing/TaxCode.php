<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

/**
 * How a price is taxed (billing_item_prices.tax_code, billing_checkout_lines.tax_code): value added tax at
 * the line's rate, exempt from it, or outside it. Only `vat` carries a rate; the other two carry 0.
 */
enum TaxCode: string
{
    case Vat = 'vat';
    case Exempt = 'exempt';
    case None = 'none';

    /** The highest rate a line may carry, in basis points (20 %), as the database's CHECK has it. */
    public const int MAX_RATE_BP = 2000;

    /** Whether a line taxed so may carry $vatRateBp (basis points: 1000 = 10 %). */
    public function admits(int $vatRateBp): bool
    {
        return $vatRateBp >= 0 && $vatRateBp <= self::MAX_RATE_BP && ($this === self::Vat || $vatRateBp === 0);
    }
}
