<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\AttentionQueue;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * Staff resolve a transfer waiting for them in the attention queue (billing_attention_items, kind transfer):
 * money that came in and was not applied to its checkout. Staff only (platform.billing.manage), never in a
 * support session. Three ways, each written once with who and when (the database sets the time) and one
 * Audit line naming the person:
 *  - refund(): the money went back to the customer (a note optional);
 *  - dismiss(): it was recorded by mistake (a note required: why); the reference may then be recorded or
 *    paid again, with a staff note (ConfirmPayment);
 *  - move(): the whole transfer pays another order of the same customer for its amount: ConfirmPayment's
 *    move, the payment and the item's resolution in one transaction.
 * Resolving the last open transfer of a cancelled checkout settles that checkout's «paid_cancelled» in the
 * same transaction (AttentionQueue).
 *
 * One transaction, the locks in BillingLocks' order: the item's checkout's subscription, the checkout, the
 * reference lock, then the item FOR UPDATE, then the write. The reference lock comes before the item: a
 * payment that moves the transfer takes it before the item too, so the two run one after the other (the
 * other way round they deadlock, 40P01). Under those locks an item already resolved is refused
 * (already_resolved): a second click, or a payment that moved it meanwhile, never writes twice.
 * Missing invoice details (kind buyer_details) are not resolved here: requesting the invoice fixes them.
 */
final readonly class ResolveAttentionItem
{
    public function __construct(private BillingAccess $access, private SupportSession $support, private ConfirmPayment $confirm) {}

    /**
     * @return bool whether its cancelled checkout's «paid_cancelled» was settled with it
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws CheckoutRefused item_not_found · not_a_transfer · already_resolved · not_applied
     */
    public function refund(User $actor, string $itemUlid, ?string $note = null): bool
    {
        return $this->resolve($actor, $itemUlid, 'refunded', $note);
    }

    /**
     * @return bool whether its cancelled checkout's «paid_cancelled» was settled with it
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws CheckoutRefused note_required · item_not_found · not_a_transfer · already_resolved · not_applied
     */
    public function dismiss(User $actor, string $itemUlid, string $note): bool
    {
        return $this->resolve($actor, $itemUlid, 'dismissed', $note);
    }

    /**
     * Moves the transfer $itemUlid to checkout $checkoutUlid of the same customer (ConfirmPayment::move), with
     * $receivedAt, when the bank credited it, as staff read it on the statement.
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws CheckoutRefused item_not_found · not_a_transfer · already_resolved · move_same_order · and ConfirmPayment's
     */
    public function move(User $actor, string $itemUlid, string $checkoutUlid, DateTimeInterface $receivedAt, ?string $note = null): ConfirmedPayment
    {
        $this->support->forbid();

        return $this->confirm->move($actor, $itemUlid, $checkoutUlid, $receivedAt, $note);
    }

    /**
     * @throws AuthorizationException
     * @throws CheckoutRefused
     */
    private function resolve(User $actor, string $itemUlid, string $resolution, ?string $note): bool
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $note = ConfirmPayment::note($note);
        if ($resolution === 'dismissed' && $note === null) {
            throw new CheckoutRefused(CheckoutRefused::NOTE_REQUIRED);
        }

        $row = DB::selectOne(<<<'SQL'
            select i.id, i.kind, i.checkout_id, i.gateway, i.bank_ref, c.subscription_id
            from billing_attention_items i join billing_checkouts c on c.id = i.checkout_id
            where i.ulid = ?
            SQL, [$itemUlid]);
        if (! $row instanceof stdClass) {
            throw new CheckoutRefused(CheckoutRefused::ITEM_NOT_FOUND);
        }
        if ($row->kind !== 'transfer') {
            throw new CheckoutRefused(CheckoutRefused::NOT_A_TRANSFER);
        }

        try {
            return BillingLocks::run(fn (BillingLocks $locks): bool => $this->work($locks, $actor, $row, $resolution, $note));
        } catch (BillingRolledBack|QueryException $e) {
            report($e);

            throw new CheckoutRefused(CheckoutRefused::NOT_APPLIED, $e);
        }
    }

    /** Inside the transaction. */
    private function work(BillingLocks $locks, User $actor, stdClass $row, string $resolution, ?string $note): bool
    {
        if ($row->subscription_id !== null) {
            $locks->subscription(Cast::int($row->subscription_id));
        }
        $checkout = $locks->checkout(Cast::int($row->checkout_id)) ?? throw new LogicException('An attention item keeps its checkout.');
        // what an item records never changes: its gateway and reference read before the transaction are its own
        $locks->reference(Cast::string($row->gateway), Cast::string($row->bank_ref));
        $item = DB::selectOne(
            'select ulid, received_vnd, bank_ref, resolution from billing_attention_items where id = ? for update',
            [Cast::int($row->id)],
        );
        if (! $item instanceof stdClass) {
            throw new LogicException('An attention item is never deleted.');
        }
        if ($item->resolution !== null) {
            throw new CheckoutRefused(CheckoutRefused::ALREADY_RESOLVED);
        }

        DB::update(
            'update billing_attention_items set resolution = ?, resolved_by = ?, resolution_note = ?, updated_at = now() where id = ?',
            [$resolution, Cast::int($actor->getKey()), $note, Cast::int($row->id)],
        );
        Catalog::audit($actor, 'billing.attention_item.resolved', [
            'item' => Cast::string($item->ulid), 'code' => Cast::string($checkout->code), 'resolution' => $resolution,
            'received_vnd' => Cast::int($item->received_vnd), 'reference' => Cast::string($item->bank_ref), 'note' => $note,
        ]);

        return AttentionQueue::settleCancelled($actor, Cast::int($checkout->id), Cast::string($item->ulid));
    }
}
