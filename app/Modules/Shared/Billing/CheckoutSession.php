<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use Carbon\CarbonImmutable;

/**
 * What a gateway answers when a checkout is opened: its own reference (null for `self`), a pay link (null
 * for `self`), how to pay by transfer (for `self`) and until when. A reference and a link are refused unless
 * they can be stored as they are (printable ASCII in capitals, at most 80; pay_url: https, at most 500).
 *
 * billing_checkouts.gateway_ref is the payment's reference, set once, by the update that applies the
 * payment (2122): a session's reference is not written there when the checkout is opened, or the payment
 * that comes with another reference is refused. Where an automatic gateway's session reference is kept
 * is settled with that gateway (phase 2); `self` has none.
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
