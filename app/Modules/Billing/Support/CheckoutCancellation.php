<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * Cancels a checkout that is open, or expired and not paid: its subscription first, then the checkout,
 * both FOR UPDATE (BillingLocks' order), then one Audit line. Cancelling is what releases the prices its
 * lines hold: the held-price guard counts only checkouts open, expired or paid. A transfer that arrives for
 * a cancelled checkout later is never applied to it (the database refuses cancelled → paid): it waits for
 * staff in the attention queue. Callers authorize first (CancelCheckout: staff) or cancel what they opened
 * themselves (OpenCheckout: a checkout the gateway did not take, or the expired ones a new checkout of the
 * same subscription replaces).
 *
 * A website's first plan is bought by its checkout alone: when the checkout of a `new` subscription is
 * cancelled and no other checkout of that subscription waits for payment, the pending subscription is
 * cancelled with it, so it holds no price and does not count as the website's plan.
 */
final class CheckoutCancellation
{
    /**
     * In its own transaction.
     *
     * @return array{ulid: string, cancelled: bool} false when it was cancelled already (nothing written)
     *
     * @throws CheckoutRefused not_cancellable (paid)
     */
    public static function run(User $actor, string $checkoutUlid, string $auditAction): array
    {
        return BillingLocks::run(static function (BillingLocks $locks) use ($actor, $checkoutUlid, $auditAction): array {
            $subscriptionId = DB::table('billing_checkouts')->where('ulid', $checkoutUlid)->value('subscription_id');
            $subscription = is_numeric($subscriptionId) ? $locks->subscription((int) $subscriptionId) : null;
            $checkout = $locks->checkout($checkoutUlid) ?? throw new LogicException('The checkout to cancel does not exist.');

            if ($checkout->status === 'cancelled') {
                return ['ulid' => $checkoutUlid, 'cancelled' => false];
            }

            self::cancel($actor, $checkout, $subscription, $auditAction);

            return ['ulid' => $checkoutUlid, 'cancelled' => true];
        });
    }

    /**
     * Inside a BillingLocks transaction that holds the checkout's subscription (when it has one: $subscription)
     * and the checkout ($checkout: id, ulid, code, purpose, status, amount_vnd) FOR UPDATE. $subscription null
     * keeps the subscription as it is (a new checkout of it is being opened).
     *
     * @throws CheckoutRefused not_cancellable (neither open nor expired)
     */
    public static function cancel(User $actor, stdClass $checkout, ?stdClass $subscription, string $auditAction): void
    {
        if ($checkout->status !== 'open' && $checkout->status !== 'expired') {
            throw new CheckoutRefused(CheckoutRefused::NOT_CANCELLABLE);
        }
        $checkoutId = Cast::int($checkout->id);
        DB::update("update billing_checkouts set status = 'cancelled', updated_at = now() where id = ?", [$checkoutId]);

        $endsSubscription = $subscription !== null && $checkout->purpose === 'new' && $subscription->status === 'pending'
            && ! DB::table('billing_checkouts')->where('subscription_id', Cast::int($subscription->id))
                ->whereIn('status', ['open', 'expired'])->exists();
        if ($endsSubscription) {
            DB::update("update subscriptions set status = 'cancelled', updated_at = now() where id = ?", [Cast::int($subscription->id)]);
        }

        Catalog::audit($actor, $auditAction, [
            'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'amount_vnd' => Cast::int($checkout->amount_vnd),
            'was' => Cast::string($checkout->status), 'subscription_cancelled' => $endsSubscription,
        ]);
    }
}
