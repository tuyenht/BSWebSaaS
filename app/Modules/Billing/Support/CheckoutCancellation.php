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
 * cancelled with it, so it holds no price and does not count as the website's plan; the custom plan's set
 * it held is retired with it. The website, no longer waiting for a payment, counts toward its customer's
 * limit again and is a free trial again only as TrialSiteGuard::fallBack() allows (paused otherwise), in
 * the same transaction; what was judged goes in the audit line (trial, claim). The website's stage is then
 * taken: nothing billing is locked after such a cancellation.
 *
 * A custom plan's upgrade or add-on waits on its checkout as a staged set: cancelling that checkout retires
 * the set in the same transaction, so it never takes effect and holds nobody on its features (the database
 * refuses, at commit, a staged set whose checkout can no longer be paid).
 *
 * A checkout that used a promotion gives its use back in the same transaction, whole: every cancellation passes
 * here, so none forgets it (PromotionUses::release(); an order that expires keeps its use, a late transfer may
 * still pay it).
 *
 * What the subscription stops holding leaves its counters in the same transaction (ItemCounters, moved
 * when the BillingLocks work returns).
 */
final class CheckoutCancellation
{
    /**
     * $actor null: the platform cancels it on its own (a scheduled run). In its own transaction; the sets are checked before it ends (SET CONSTRAINTS ALL IMMEDIATE), so a set
     * the cancellation leaves wrong fails inside this call, never at the commit.
     *
     * @return array{ulid: string, cancelled: bool} false when it was cancelled already (nothing written)
     *
     * @throws CheckoutRefused not_cancellable (paid)
     */
    public static function run(?User $actor, string $checkoutUlid, string $auditAction): array
    {
        return BillingLocks::run(static function (BillingLocks $locks) use ($actor, $checkoutUlid, $auditAction): array {
            $subscriptionId = DB::table('billing_checkouts')->where('ulid', $checkoutUlid)->value('subscription_id');
            $subscription = is_numeric($subscriptionId) ? $locks->subscription((int) $subscriptionId) : null;
            $checkout = $locks->checkout($checkoutUlid) ?? throw new LogicException('The checkout to cancel does not exist.');

            if ($checkout->status === 'cancelled') {
                return ['ulid' => $checkoutUlid, 'cancelled' => false];
            }

            self::cancel($locks, $actor, $checkout, $subscription, $auditAction);
            // the sets checked now, not at the commit: a set the cancellation leaves wrong fails inside this call
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

            return ['ulid' => $checkoutUlid, 'cancelled' => true];
        });
    }

    /**
     * Inside a BillingLocks transaction ($locks) that holds the checkout's subscription (when it has one:
     * $subscription) and the checkout ($checkout: id, ulid, code, purpose, status, amount_vnd) FOR UPDATE; it
     * enters the sets stage before it retires a set, so nothing is locked after it. $subscription null keeps
     * the subscription as it is (a new checkout of it is being opened); the caller has then named that
     * subscription for its counters (BillingLocks::counted()) before this.
     *
     * @throws CheckoutRefused not_cancellable (neither open nor expired)
     */
    public static function cancel(BillingLocks $locks, ?User $actor, stdClass $checkout, ?stdClass $subscription, string $auditAction): void
    {
        if ($checkout->status !== 'open' && $checkout->status !== 'expired') {
            throw new CheckoutRefused(CheckoutRefused::NOT_CANCELLABLE);
        }
        if ($subscription !== null) {
            $locks->counted(Cast::int($subscription->id));
        }
        $checkoutId = Cast::int($checkout->id);
        DB::update("update billing_checkouts set status = 'cancelled', updated_at = now() where id = ?", [$checkoutId]);
        // only a first plan or an order of services takes a promotion (the database refuses any other)
        $given = $checkout->purpose === 'new' || $checkout->purpose === 'service' ? PromotionUses::release($locks, $actor, $checkoutId, $auditAction) : null;
        // what the checkout was to pay for never takes effect (the set guard stamps when and by whom)
        $locks->sets();
        $retired = DB::update(
            "update subscription_item_sets set state = 'retired', updated_at = now() where checkout_id = ? and state = 'staged'",
            [$checkoutId],
        );

        $endsSubscription = $subscription !== null && $checkout->purpose === 'new' && $subscription->status === 'pending'
            && ! DB::table('billing_checkouts')->where('subscription_id', Cast::int($subscription->id))
                ->whereIn('status', ['open', 'expired'])->exists();
        $trial = null;
        if ($endsSubscription) {
            DB::update("update subscriptions set status = 'cancelled', updated_at = now() where id = ?", [Cast::int($subscription->id)]);
            $retired += DB::update(
                "update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state <> 'retired'",
                [Cast::int($subscription->id)],
            );
            // the website keeps the plan it had: back on the free trial only as TrialSiteGuard allows
            if (($subscription->kind ?? 'plan') === 'plan' && $subscription->site_id !== null) {
                $trial = app(TrialSiteGuard::class)->fallBack($locks, Cast::int($subscription->site_id), ['subscription' => Cast::string($subscription->ulid)]);
            }
        }

        Catalog::audit($actor, $auditAction, [
            'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'amount_vnd' => Cast::int($checkout->amount_vnd),
            'was' => Cast::string($checkout->status), 'subscription_cancelled' => $endsSubscription, 'sets_retired' => $retired,
            ...($given === null ? [] : ['promotion_released_vnd' => $given]),
            ...($endsSubscription ? ['trial' => $trial['trial'] ?? null, 'claim' => $trial['claim'] ?? null] : []),
        ]);
    }
}
