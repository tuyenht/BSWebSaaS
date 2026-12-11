<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Billing\CheckoutSession;
use Carbon\CarbonImmutable;

/**
 * A checkout OpenCheckout opened and committed: its reference and order code (what the customer writes in
 * the transfer), the amount due, until when it can be paid, and how to pay it as the gateway answered.
 * $session is null when the gateway did not answer (GatewayUnavailable): the checkout stays open and its
 * lines stay as they are; asking the gateway again is safe (idempotent by the checkout's reference).
 * $pendingPrices are the prices scheduled for the items bought, one per item that has one (code, monthly
 * price, the months a year ahead costs, whom it reaches: `renewal` or `new_only`, and when it starts),
 * for the buyer to be told before paying (billing-pricing-spec §5).
 */
final readonly class OpenedCheckout
{
    public function __construct(
        public string $ulid,
        public string $code,
        public int $amountVnd,
        public CarbonImmutable $expiresAt,
        public ?CheckoutSession $session,
        /** @var list<array{code: string, price_vnd: int, yearly_months: int|null, apply_to: string, effective_from: string}> */
        public array $pendingPrices = [],
    ) {}
}
