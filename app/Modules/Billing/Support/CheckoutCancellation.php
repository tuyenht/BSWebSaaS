<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Cancels a checkout that is open, or expired and not paid, in its own transaction: its subscription
 * first, then the checkout, both FOR UPDATE (BillingLocks' order), then one Audit line. Cancelling is
 * what releases the prices its lines hold: the held-price guard counts only checkouts open, expired or
 * paid. Callers authorize first (CancelCheckout: staff) or cancel what they just opened themselves
 * (OpenCheckout, when the gateway refused it).
 */
final class CheckoutCancellation
{
    /**
     * @return array{ulid: string, cancelled: bool} false when it was cancelled already (nothing written)
     *
     * @throws CheckoutRefused not_cancellable (paid)
     */
    public static function run(User $actor, string $checkoutUlid, string $auditAction): array
    {
        return BillingLocks::run(static function (BillingLocks $locks) use ($actor, $checkoutUlid, $auditAction): array {
            $subscriptionId = DB::table('billing_checkouts')->where('ulid', $checkoutUlid)->value('subscription_id');
            if (is_numeric($subscriptionId)) {
                $locks->subscription((int) $subscriptionId);
            }
            $checkout = $locks->checkout($checkoutUlid) ?? throw new LogicException('The checkout to cancel does not exist.');

            if ($checkout->status === 'cancelled') {
                return ['ulid' => $checkoutUlid, 'cancelled' => false];
            }
            if ($checkout->status !== 'open' && $checkout->status !== 'expired') {
                throw new CheckoutRefused(CheckoutRefused::NOT_CANCELLABLE);
            }

            DB::update("update billing_checkouts set status = 'cancelled', updated_at = now() where id = ?", [Cast::int($checkout->id)]);
            Catalog::audit($actor, $auditAction, [
                'checkout' => $checkoutUlid, 'code' => Cast::string($checkout->code), 'amount_vnd' => Cast::int($checkout->amount_vnd),
                'was' => Cast::string($checkout->status),
            ]);

            return ['ulid' => $checkoutUlid, 'cancelled' => true];
        });
    }
}
