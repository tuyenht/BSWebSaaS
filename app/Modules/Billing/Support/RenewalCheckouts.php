<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * A running plan's renewal orders (purpose `renew`, opened by OpenRenewal): each records in its
 * composition the next period it pays for (`renewal.from`, the subscription's current_period_end when it
 * was opened), the item, cycle and set it was priced from. None can be paid yet (ConfirmPayment refuses it:
 * not_payable_here) until the period roll that applies what it pays for exists; this is what the writers
 * that change the next period read.
 */
final class RenewalCheckouts
{
    /** Whether subscription $subscriptionId's next period (from its current_period_end) is paid already. */
    public static function nextPaid(int $subscriptionId): bool
    {
        return DB::table('billing_checkouts as c')->join('subscriptions as s', 's.id', '=', 'c.subscription_id')
            ->where('c.subscription_id', $subscriptionId)->where('c.purpose', 'renew')->where('c.status', 'paid')
            ->whereRaw("(c.composition->'renewal'->>'from')::timestamptz = s.current_period_end")
            ->exists();
    }

    /**
     * Inside a BillingLocks transaction that holds subscription $subscriptionId FOR UPDATE and has named it
     * for its counters (BillingLocks::counted()): its renewal orders still waiting (open, or expired and
     * payable late) are cancelled, as the next period they priced is changing; nothing else is locked after
     * the checkouts. Refused when the next period is paid already.
     *
     * @return list<string> the references of the checkouts cancelled, for the gateway after the commit
     *
     * @throws CheckoutRefused renewal_paid
     */
    public static function drop(BillingLocks $locks, ?User $actor, int $subscriptionId, string $auditAction): array
    {
        if (self::nextPaid($subscriptionId)) {
            throw new CheckoutRefused(CheckoutRefused::RENEWAL_PAID);
        }
        $dropped = [];
        foreach ($locks->waitingCheckoutsOf($subscriptionId) as $checkout) {
            if ($checkout->purpose === 'renew') {
                CheckoutCancellation::cancel($locks, $actor, $checkout, null, $auditAction);
                $dropped[] = Cast::string($checkout->ulid);
            }
        }

        return $dropped;
    }
}
