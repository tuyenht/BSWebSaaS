<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Staff cancel a checkout that waits for payment (open, or expired and not paid), for example so the
 * customer can open a new one: one checkout per subscription waits at a time. Its subscription is locked
 * first, then the checkout (BillingLocks), so this and an opening or a payment of the same subscription
 * run one after the other. Cancelling releases the prices its lines held: a scheduled price only it held
 * can then be cancelled. The gateway is told after the transaction commits; a gateway that does not answer
 * leaves the cancellation as it is (the checkout can no longer be paid here) and is told again next time.
 *
 * A checkout already cancelled is left as it is (cancelled: false); a paid one is refused (not_cancellable).
 * Cancelling the checkout of a website's first plan cancels that pending plan too (CheckoutCancellation).
 * Never in a support session: staff signed in as a customer do not change the customer's orders.
 */
final readonly class CancelCheckout
{
    public function __construct(private BillingAccess $access, private BillingGateway $gateway, private SupportSession $support) {}

    /**
     * @return bool whether this call cancelled it
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws CheckoutRefused checkout_not_found · not_cancellable
     */
    public function handle(User $actor, string $checkoutUlid): bool
    {
        $this->support->forbid();
        $this->access->authorize($actor);

        if (! DB::table('billing_checkouts')->where('ulid', $checkoutUlid)->exists()) {
            throw new CheckoutRefused(CheckoutRefused::CHECKOUT_NOT_FOUND);
        }

        $done = CheckoutCancellation::run($actor, $checkoutUlid, 'billing.checkout.cancelled');

        try {
            $this->gateway->cancelCheckout($checkoutUlid);
        } catch (GatewayUnavailable $e) {
            report($e);
        }

        return $done['cancelled'];
    }
}
