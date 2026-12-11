<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The staff queue of money to handle by hand, where a checkout's attention and its transfer items meet.
 * Money for a cancelled checkout is in the queue twice: the checkout's «paid_cancelled» says money came, and
 * each transfer item says how much and with which reference. Staff handle the transfers one by one (refunded,
 * moved to another order of the same customer, or dismissed as recorded by mistake); the checkout's attention
 * is settled in the transaction that resolves its last open transfer item, never left behind in the queue.
 */
final class AttentionQueue
{
    /**
     * Settles checkout $checkoutId's «paid_cancelled» once no transfer item of it is still open: who and
     * when, set once, and an Audit line. Inside a BillingLocks transaction that holds the checkout FOR UPDATE
     * since its checkout stage (a resolution of another of its transfers then commits before this reads the
     * items, or waits for this one), after the item's resolution was written. $by: the item whose resolution
     * settles it.
     *
     * @return bool whether this call settled it
     */
    public static function settleCancelled(User $actor, int $checkoutId, string $by): bool
    {
        $row = DB::selectOne(<<<'SQL'
            update billing_checkouts c
            set attention_resolved_at = now(), attention_resolved_by = ?, updated_at = now()
            where c.id = ? and c.attention = 'paid_cancelled' and c.attention_resolved_at is null
                and not exists (
                    select 1 from billing_attention_items i where i.checkout_id = c.id and i.kind = 'transfer' and i.resolved_at is null
                )
            returning c.ulid, c.code
            SQL, [Cast::int($actor->getKey()), $checkoutId]);
        if (! $row instanceof stdClass) {
            return false;
        }

        Catalog::audit($actor, 'billing.checkout.attention_resolved', [
            'checkout' => Cast::string($row->ulid), 'code' => Cast::string($row->code), 'attention' => 'paid_cancelled',
            'resolution' => 'settled', 'by_item' => $by, 'note' => null,
        ]);

        return true;
    }
}
