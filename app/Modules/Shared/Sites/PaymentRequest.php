<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

use Carbon\CarbonImmutable;

/**
 * What the printed payment request of an order says besides the order itself (PaidWebsiteOrder): who sells, the day
 * the order was made (UTC) and what it is made of, all as stored with the order. The amounts are whole đồng: those
 * of the lines, less what a promotion took off, plus the order's tax are its amount. The buyer alone is not the
 * order's: an order stores none until it is paid, when its e-invoice copies the customer's invoice details, so those
 * of now are told, as that e-invoice would.
 */
final readonly class PaymentRequest
{
    /**
     * @param  list<array{label: string, amount: int}>  $lines  before tax and before the promotion
     * @param  int  $promotionVnd  what a promotion took off, 0 when none did
     * @param  int|null  $vatRateBp  the one VAT rate of all lines, in basis points; null when they have several
     * @param  array{name: string, tax_code: string|null, address: string|null}|null  $buyer  null when the customer has given no invoice details, or they cannot be read
     */
    public function __construct(
        public string $sellerName,
        public string $sellerTaxCode,
        public string $sellerAddress,
        public CarbonImmutable $madeAt,
        public array $lines,
        public int $promotionVnd,
        public ?int $vatRateBp,
        public ?array $buyer = null,
    ) {}
}
