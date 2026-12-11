<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * Staff resolve a checkout's own attention (2122's `attention` column): who and when, set once, and one Audit
 * line naming the person. Staff only (platform.billing.manage), never in a support session.
 *  - overpaid: the checkout received more than was due. The excess went back to the customer: resolved as
 *    refunded (the Audit line keeps the excess and the note). The excess cannot be moved to another order:
 *    its bank reference pays this checkout, and one reference pays one checkout.
 *  - paid_cancelled: money came for a cancelled checkout. Each transfer is a transfer item, refunded, moved
 *    or dismissed by ResolveAttentionItem, and the last of them settles this attention in its transaction.
 *    Refused here while one still waits (transfers_waiting); settled here only when none is left open (a
 *    transfer resolved before the attention followed its transfers).
 * One transaction: the checkout's subscription, then the checkout, FOR UPDATE (BillingLocks' order), then
 * the write; under those locks an attention already resolved is refused (already_resolved).
 */
final readonly class ResolveAttention
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @return string what was resolved: overpaid or paid_cancelled
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws CheckoutRefused checkout_not_found · nothing_to_resolve · already_resolved · transfers_waiting · not_applied
     */
    public function handle(User $actor, string $checkoutUlid, ?string $note = null): string
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $note = ConfirmPayment::note($note);

        $found = DB::table('billing_checkouts')->where('ulid', $checkoutUlid)->first(['subscription_id']);
        if ($found === null) {
            throw new CheckoutRefused(CheckoutRefused::CHECKOUT_NOT_FOUND);
        }
        $subscriptionId = $found->subscription_id === null ? null : Cast::int($found->subscription_id);

        try {
            return BillingLocks::run(fn (BillingLocks $locks): string => $this->work($locks, $actor, $checkoutUlid, $subscriptionId, $note));
        } catch (BillingRolledBack|QueryException $e) {
            report($e);

            throw new CheckoutRefused(CheckoutRefused::NOT_APPLIED, $e);
        }
    }

    /** Inside the transaction. */
    private function work(BillingLocks $locks, User $actor, string $checkoutUlid, ?int $subscriptionId, ?string $note): string
    {
        if ($subscriptionId !== null) {
            $locks->subscription($subscriptionId);
        }
        $locked = $locks->checkout($checkoutUlid) ?? throw new LogicException('A checkout is never deleted.');
        $checkout = DB::selectOne(
            'select id, ulid, code, attention, attention_resolved_at, amount_vnd, received_vnd from billing_checkouts where id = ?',
            [Cast::int($locked->id)],
        );
        if (! $checkout instanceof stdClass) {
            throw new LogicException('A checkout locked is there.');
        }
        if ($checkout->attention === null) {
            throw new CheckoutRefused(CheckoutRefused::NOTHING_TO_RESOLVE);
        }
        if ($checkout->attention_resolved_at !== null) {
            throw new CheckoutRefused(CheckoutRefused::ALREADY_RESOLVED);
        }
        $attention = Cast::string($checkout->attention);
        if ($attention === 'paid_cancelled' && DB::table('billing_attention_items')
            ->where('checkout_id', Cast::int($checkout->id))->where('kind', 'transfer')->whereNull('resolved_at')->exists()) {
            throw new CheckoutRefused(CheckoutRefused::TRANSFERS_WAITING);
        }

        DB::update(
            'update billing_checkouts set attention_resolved_at = now(), attention_resolved_by = ?, updated_at = now() where id = ?',
            [Cast::int($actor->getKey()), Cast::int($checkout->id)],
        );
        Catalog::audit($actor, 'billing.checkout.attention_resolved', [
            'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'attention' => $attention,
            'resolution' => $attention === 'overpaid' ? 'refunded' : 'settled',
            'excess_vnd' => $attention === 'overpaid' ? Cast::int($checkout->received_vnd) - Cast::int($checkout->amount_vnd) : null,
            'note' => $note,
        ]);

        return $attention;
    }
}
