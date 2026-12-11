<?php

declare(strict_types=1);

namespace App\Modules\Billing\Gateways;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Contracts\BillingGateway;

/**
 * Phase 1's gateway (billing-pricing-spec §6, §12.7): the customer pays by bank transfer (VietQR) to the
 * account set with `billing:transfer-account`, writing the checkout's order code in the content, and staff
 * confirm the money in the app. Nothing is sent anywhere, so no call can be unavailable:
 *
 *  - the client reference of a customer is the customer's own ulid;
 *  - opening a checkout answers the transfer to make (the account, the amount due, the order code with
 *    the optional prefix) and no reference or pay link: billing_checkouts.gateway_ref is the bank's
 *    reference of the money, written when staff confirm it, never a session's. The same checkout opened
 *    again gets the same answer while the account set is the same; a checkout of 0 ₫ has no transfer;
 *  - cancelling is a no-op: a cancelled checkout's later transfer is caught when staff confirm it.
 *
 * Holds no state: the account is read at each opening.
 */
final readonly class SelfGateway implements BillingGateway
{
    public const string KEY = 'self';

    #[\Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[\Override]
    public function ensureCustomer(BillingCustomer $customer): string
    {
        return $customer->tenantUlid;
    }

    /** @throws CheckoutRefused transfer_account_missing when no receiving account is set */
    #[\Override]
    public function openCheckout(CheckoutRequest $request): CheckoutSession
    {
        if ($request->amountVnd === 0) {
            return new CheckoutSession(null, null, null, $request->expiresAt);
        }

        $account = TransferAccount::current() ?? throw new CheckoutRefused(CheckoutRefused::TRANSFER_ACCOUNT_MISSING);

        return new CheckoutSession(null, null, new TransferInstructions(
            $account->bankBin,
            $account->accountNumber,
            $account->accountName,
            $request->amountVnd,
            $account->contentFor($request->code),
        ), $request->expiresAt);
    }

    #[\Override]
    public function cancelCheckout(string $checkoutUlid): void {}
}
