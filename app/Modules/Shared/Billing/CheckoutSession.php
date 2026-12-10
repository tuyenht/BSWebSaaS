<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use Carbon\CarbonImmutable;

/**
 * What a gateway answers when a checkout is opened: its own reference (null for `self` until the
 * transfer is confirmed), a pay link (null for `self`), how to pay by transfer (for `self`) and until
 * when. A reference and a link are refused unless they can be stored as they are
 * (billing_checkouts.gateway_ref: printable ASCII in capitals, at most 80; pay_url: https, at most 500).
 */
final readonly class CheckoutSession
{
    public function __construct(
        public ?string $gatewayRef,
        public ?string $payUrl,
        public ?TransferInstructions $transfer,
        public CarbonImmutable $expiresAt,
    ) {
        if ($gatewayRef !== null) {
            Checks::ascii($gatewayRef, 'The gateway reference', 80, upper: true);
        }
        if ($payUrl !== null) {
            Checks::https($payUrl, 'The pay link', 500);
        }
    }
}
