<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What an e-invoice issuer is asked to issue (billing-pricing-spec §13.3; einvoices, migration 2123): one
 * invoice by its ulid (the issuer's idempotency key) for the checkout with this order code; what it is
 * (an original, or a replacement or adjustment of the issued invoice with this series and number); the
 * buyer as frozen on the invoice (buyer_snapshot); the checkout's lines, tax per (tax code, rate) and
 * amount (frozen when it was opened); when it was paid. An adjustment also carries its own signed amounts
 * before tax and of tax — both 0 for an adjustment of information only (the buyer's tax code or
 * address, a description). Integer VND.
 *
 * The constructor refuses what the database refuses: a replacement or adjustment that names no issued
 * invoice, an original that names one, adjustment amounts on anything but an adjustment, an adjustment
 * that alone takes the checkout's amount before tax or its tax below zero (the database also counts the
 * checkout's other adjustments), and a bill VatMath does not agree with.
 */
final readonly class EInvoiceRequest
{
    /**
     * @param  list<CheckoutLine>  $lines  never empty
     * @param  list<VatLine>  $vat  one per (tax code, rate) of the lines, never empty
     */
    public function __construct(
        public string $einvoiceUlid,
        public string $checkoutCode,
        public EInvoiceKind $kind,
        public ?string $replacesSeries,
        public ?int $replacesNumber,
        public BillingCustomer $buyer,
        public array $lines,
        public array $vat,
        public int $amountVnd,
        public CarbonImmutable $paidAt,
        public ?int $adjustNetVnd = null,
        public ?int $adjustVatVnd = null,
    ) {
        Checks::ulid($einvoiceUlid, 'The e-invoice ulid');
        Checks::orderCode($checkoutCode, 'The order code');

        if ($kind === EInvoiceKind::Original) {
            if ($replacesSeries !== null || $replacesNumber !== null) {
                throw new InvalidArgumentException('An original invoice replaces or adjusts no other.');
            }
        } else {
            if ($replacesSeries === null || $replacesNumber === null) {
                throw new InvalidArgumentException("A {$kind->value} names the series and number of the issued invoice it is for.");
            }
            Checks::series($replacesSeries, 'The series of the invoice it is for');
            Checks::invoiceNumber($replacesNumber, 'The number of the invoice it is for');
        }

        $totals = Checks::billed($lines, $vat);
        if ($amountVnd !== $totals['amount']) {
            throw new InvalidArgumentException("The amount {$amountVnd} is not that of the lines, {$totals['amount']}.");
        }

        if ($kind === EInvoiceKind::Adjustment) {
            if ($adjustNetVnd === null || $adjustVatVnd === null) {
                throw new InvalidArgumentException('An adjustment carries its amount before tax and its tax (both 0 for information only).');
            }
            if ($adjustNetVnd < -$totals['net'] || $adjustVatVnd < -$totals['vat']) {
                throw new InvalidArgumentException('An adjustment cannot take the checkout\'s amount before tax or its tax below zero.');
            }
        } elseif ($adjustNetVnd !== null || $adjustVatVnd !== null) {
            throw new InvalidArgumentException("This {$kind->value} invoice bills the checkout's totals and carries no adjustment amounts.");
        }
    }
}
