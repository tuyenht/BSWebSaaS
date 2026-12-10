<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What a gateway is asked to collect (billing-pricing-spec §6, §13.1): one checkout by its ulid (the
 * gateway's idempotency key) and its order code (what the customer writes in the transfer), the
 * customer's client reference at the gateway, the lines, their tax per (tax code, rate), the totals, the
 * deadline, where to send the customer back and the customer's language. Integer VND.
 *
 * The constructor refuses a bill that the database would refuse at commit: no line, tax lines that are
 * not VatMath's for the lines, a net that is not the sum of the lines, a tax that is not the sum of the
 * tax lines, an amount that is not net + tax.
 */
final readonly class CheckoutRequest
{
    /**
     * @param  list<CheckoutLine>  $lines  never empty
     * @param  list<VatLine>  $vat  one per (tax code, rate) of the lines, never empty
     */
    public function __construct(
        public string $checkoutUlid,
        public string $code,
        public string $clientRef,
        public array $lines,
        public array $vat,
        public int $netVnd,
        public int $vatVnd,
        public int $amountVnd,
        public CarbonImmutable $expiresAt,
        public string $returnUrl,
        public string $locale,
    ) {
        Checks::ulid($checkoutUlid, 'The checkout ulid');
        Checks::orderCode($code, 'The order code');
        Checks::text($clientRef, 'The client reference', 64);
        Checks::text($returnUrl, 'The return link', 2048);
        Checks::text($locale, 'The language', 16);
        Checks::money($netVnd, 'The amount before tax');
        Checks::money($vatVnd, 'The tax');
        Checks::money($amountVnd, 'The amount due');

        $totals = Checks::billed($lines, $vat);
        if ([$netVnd, $vatVnd, $amountVnd] !== [$totals['net'], $totals['vat'], $totals['amount']]) {
            throw new InvalidArgumentException(sprintf(
                'The totals (net %d, tax %d, amount %d) are not those of the lines (net %d, tax %d, amount %d).',
                $netVnd, $vatVnd, $amountVnd, $totals['net'], $totals['vat'], $totals['amount'],
            ));
        }
    }
}
