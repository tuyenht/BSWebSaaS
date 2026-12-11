<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

/**
 * A checkout was marked paid and what it pays for applied (ConfirmPayment), told once the transaction has
 * committed. Where the issuing of its original invoice hangs on (the issuing job listens here once it
 * exists); $invoiceRequested is false when the customer's invoice details could not be read and the
 * invoice waits for staff (a `buyer_details` attention item).
 */
final readonly class CheckoutPaid
{
    public function __construct(
        public string $checkoutUlid,
        public string $code,
        public bool $invoiceRequested,
    ) {}
}
