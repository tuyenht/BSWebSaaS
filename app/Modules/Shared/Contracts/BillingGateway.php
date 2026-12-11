<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\GatewayUnavailable;

/**
 * Where money is collected (billing-pricing-spec §6, §12.7, §13.2; design.md §27, ADR-24). The sales
 * catalog and its prices live in the app: a gateway only collects what a checkout says, line by line, in
 * integer VND, and never learns a price list. Phase 1 is `self` (bank transfer / VietQR, confirmed by
 * staff in the app); a later automatic gateway implements the same contract with no change to the tables.
 *
 * Every call is safe to repeat. Open a checkout only after its transaction has committed (its lines and
 * totals are then frozen), and never inside a database transaction.
 */
interface BillingGateway
{
    /** 'self' or 'whmcs': the value stored in billing_accounts.gateway and billing_checkouts.gateway. */
    public function key(): string;

    /**
     * The gateway's client reference for the customer (at most 64 characters), the same for the same
     * customer ulid every time. A new or changed customer is built with BillingCustomer::forEntry(), so
     * the gateway never holds a client that billing_accounts then refuses to keep.
     *
     * @throws GatewayUnavailable when the gateway cannot be reached (an automatic gateway asks its API): try again later
     */
    public function ensureCustomer(BillingCustomer $customer): string;

    /**
     * Opens the checkout for payment. The same checkout ulid opened again gets the same session reference
     * and pay link back (an automatic gateway's session is never opened twice). Transfer instructions are
     * not frozen: they name the receiving account set at the time of each opening, so after staff change
     * that account a checkout opened again shows the new one (a transfer to either is real money that
     * staff confirm by its order code).
     *
     * @throws GatewayUnavailable when the gateway cannot be reached: the checkout stays open, try again later
     */
    public function openCheckout(CheckoutRequest $request): CheckoutSession;

    /**
     * Stops the gateway taking money for the checkout with this ulid. Safe to repeat; a checkout the
     * gateway never saw is a no-op.
     *
     * @throws GatewayUnavailable when the gateway cannot be reached
     */
    public function cancelCheckout(string $checkoutUlid): void;
}
