<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Events\CheckoutPaid;
use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Support\AttentionQueue;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\FirstPayment;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Staff confirm that a bank transfer came in for a checkout («Đã nhận tiền»): the amount received, the
 * transfer's bank reference and when the bank credited it («Thời điểm nhận tiền», as the statement shows it).
 * Staff only (platform.billing.manage), never in a support session: staff signed in as a customer do not move
 * the customer's money. The reference is stored in one spelling (every space and invisible mark dropped,
 * upper case) and must then be printable ASCII of at most 80 characters. The received time is the checkout's
 * paid_at (2122's payment time; applied_at is when the payment was applied, the confirm clock): it may not be
 * after now (received_in_future) nor before the minute the order was opened (received_before_order; for a
 * payment that moves a transfer waiting on another order, the earlier of the two orders: the money was sent
 * for that one). Every "paid in time" rule reads it, never the confirm clock, so a transfer that came in time
 * and was confirmed after a weekend still applies.
 *
 * One transaction, opened as the checkout's website's tenancy when it has a website (Tenancy::enter is the
 * outermost transaction, so a statement that fails anywhere rolls back everything, the payment with it),
 * locks in BillingLocks' order: the plan's item (with a plan change's, the item it moves to), the subscription, the checkout (and, in id order with it, the
 * checkout a transfer waiting with this reference sits on: the move may settle that one's attention; for a
 * plan change, then its subscription's checkouts still waiting, which a change paid in time may replace), the
 * reference lock, the transfer items with that reference. Then, under those locks:
 *  - the reference already on a checkout: this one (paid) → «đã áp dụng», nothing new; another →
 *    refused (reference_used, naming its order code);
 *  - a transfer item with that reference refunded or moved → refused (reference_settled); one waiting for
 *    staff → on this checkout already, nothing new; else this payment is its move when this checkout is the
 *    same customer's, payable and the amounts match (the item is resolved `moved` in the same transaction,
 *    and the cancelled checkout it waited on has its «paid_cancelled» settled when it was its last open
 *    transfer: AttentionQueue), refused otherwise (reference_waiting); one only dismissed (recorded by
 *    mistake) → a staff note is needed to use the reference again (reference_dismissed);
 *  - the checkout open or expired: its subscription ended, or a plan change's subscription is no longer
 *    what it was priced from (another plan, price, set in force or period, or the period over) or has its
 *    next period paid already (a renewal opened beside a change in its days of grace and paid first), or the
 *    money came in after the change's time to pay (received after its expires_at, whatever its status says:
 *    its days were counted from then), or a first plan's subscription runs already, or the money for an
 *    order of services or a first plan came in after its late days (PaymentDesk::lateUntil(),
 *    FirstPayment::lateUntil(): its price does not stand for ever) → the money waits for staff (a transfer item);
 *    less than the amount due → refused (underpaid); else the conditional update marks it paid (overpaid
 *    when more came in) and ApplyPaidCheckout applies what it pays for (a plan change cancels the renewal
 *    orders still waiting, the gateway told after the commit) and requests the original invoice;
 *  - the checkout paid with another transfer, or cancelled (its «paid_cancelled» set the first time): the
 *    money waits for staff as a transfer item.
 * Each outcome writes one Audit line naming the person; a website value given by hand that hides what the
 * plan gives gets one more (`billing.site.values_kept`, the staff list of such keys).
 *
 * The work counts as done only once the transaction has committed: when it rolled back (a failed statement
 * swallowed inside it), or a feature write was refused, staff get a plain reason and the checkout is still
 * unpaid (applied_at NULL), so the click can be repeated. After the commit: CheckoutPaid (where the issuing
 * of the invoice hangs on) and the «đã nhận tiền» mail to the customer; neither can undo the payment, and
 * neither is lost when other work hung on the commit fails (the edge purge with the queue down, say):
 * BillingLocks reports that failure and staff read the payment as applied.
 */
final readonly class ConfirmPayment
{
    /** The longest bank reference a checkout or a transfer item keeps (varchar(80)). */
    public const int REFERENCE_MAX = 80;

    /** The most đồng one transfer may carry: 13 digits, what a VietQR transfer carries. */
    public const int RECEIVED_MAX = 9_999_999_999_999;

    /** The longest staff note (varchar(500)). */
    public const int NOTE_MAX = 500;

    public function __construct(
        private BillingAccess $access,
        private SupportSession $support,
        private Tenancy $tenancy,
        private ApplyPaidCheckout $apply,
        private BillingGateway $gateway,
    ) {}

    /**
     * @param  DateTimeInterface  $receivedAt  when the bank credited the transfer, as staff read it on the statement
     * @param  string|null  $note  why, when the reference was once dismissed (kept with the transfer, or in the Audit line)
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws CheckoutRefused checkout_not_found · paid_through_gateway · amount_invalid · reference_invalid ·
     *                         received_in_future · received_before_order · reference_used · reference_waiting ·
     *                         reference_settled · reference_dismissed · underpaid · not_payable_here ·
     *                         bought_foreign · not_applied
     */
    public function handle(User $actor, string $checkoutUlid, int $receivedVnd, string $bankRef, DateTimeInterface $receivedAt, ?string $note = null): ConfirmedPayment
    {
        $this->support->forbid();
        $this->access->authorize($actor);

        if ($receivedVnd <= 0 || $receivedVnd > self::RECEIVED_MAX) {
            throw new CheckoutRefused(CheckoutRefused::AMOUNT_INVALID);
        }
        $reference = self::reference($bankRef) ?? throw new CheckoutRefused(CheckoutRefused::REFERENCE_INVALID);

        return $this->confirm($actor, $checkoutUlid, $receivedVnd, $reference, self::received($receivedAt), self::note($note), null);
    }

    /**
     * Staff move the transfer item $itemUlid, waiting for them, to checkout $checkoutUlid of the same customer:
     * the payment of that checkout with the transfer's amount and reference (handle()'s move), which resolves
     * the item `moved` in the same transaction. Refused when, under the locks, that item no longer waits
     * (already_resolved), or waits on that checkout itself (move_same_order). $receivedAt: when the bank
     * credited the transfer, as for handle() (a transfer item does not keep it).
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws CheckoutRefused item_not_found · not_a_transfer · paid_through_gateway · already_resolved · move_same_order · and those of handle()
     */
    public function move(User $actor, string $itemUlid, string $checkoutUlid, DateTimeInterface $receivedAt, ?string $note = null): ConfirmedPayment
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $note = self::note($note);
        $received = self::received($receivedAt);

        // whether it still waits is read under the locks (transferItem)
        $item = DB::selectOne('select kind, gateway, received_vnd, bank_ref from billing_attention_items where ulid = ?', [$itemUlid]);
        if (! $item instanceof stdClass) {
            throw new CheckoutRefused(CheckoutRefused::ITEM_NOT_FOUND);
        }
        if ($item->kind !== 'transfer') {
            throw new CheckoutRefused(CheckoutRefused::NOT_A_TRANSFER);
        }
        // money received through a gateway that records its payments itself pays only that gateway's orders,
        // which are not confirmed here; a self order would not find this transfer with its reference
        if ($item->gateway !== 'self') {
            throw new CheckoutRefused(CheckoutRefused::PAID_THROUGH_GATEWAY);
        }

        return $this->confirm($actor, $checkoutUlid, Cast::int($item->received_vnd), Cast::string($item->bank_ref), $received, $note, $itemUlid);
    }

    /**
     * When the bank credited the transfer, in UTC; refused when it is after now (a time read in the wrong zone
     * or on the wrong day). Its lower bound, the order's opening minute, is checked under the locks (work()).
     *
     * @throws CheckoutRefused received_in_future
     */
    public static function received(DateTimeInterface $typed): CarbonImmutable
    {
        $at = CarbonImmutable::instance($typed)->utc();
        if ($at->greaterThan(CarbonImmutable::now())) {
            throw new CheckoutRefused(CheckoutRefused::RECEIVED_IN_FUTURE);
        }

        return $at;
    }

    /** A staff note as kept: spaces folded, trimmed, null when empty; refused above 500 characters. */
    public static function note(?string $note): ?string
    {
        $note = $note === null ? '' : trim(preg_replace('/\s+/u', ' ', $note) ?? '');
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw new InvalidArgumentException('A note is at most '.self::NOTE_MAX.' characters.');
        }

        return $note === '' ? null : $note;
    }

    /**
     * $moving: the transfer item this payment must be the move of (move()), or null.
     *
     * @throws CheckoutRefused
     */
    private function confirm(User $actor, string $checkoutUlid, int $receivedVnd, string $reference, CarbonImmutable $receivedAt, ?string $note, ?string $moving): ConfirmedPayment
    {
        // the checkout a transfer with this reference waits on, read before the transaction so that it is
        // locked in the checkout stage; work() refuses to move a transfer from any other
        $row = DB::selectOne(<<<'SQL'
            select c.id, c.site_id, c.subscription_id, c.gateway, c.amount_vnd, c.purpose, c.expires_at, s.item_id, s.created_at as plan_made,
                (select i.checkout_id from billing_attention_items i
                 where i.kind = 'transfer' and i.gateway = c.gateway and i.bank_ref = ? and i.resolved_at is null
                 order by i.id limit 1) as source_id
            from billing_checkouts c left join subscriptions s on s.id = c.subscription_id
            where c.ulid = ?
            SQL, [$reference, $checkoutUlid]);
        if (! $row instanceof stdClass) {
            throw new CheckoutRefused(CheckoutRefused::CHECKOUT_NOT_FOUND);
        }
        if ($row->gateway !== 'self') {
            throw new CheckoutRefused(CheckoutRefused::PAID_THROUGH_GATEWAY);
        }
        $siteId = $row->site_id === null ? null : Cast::int($row->site_id);
        $open = $siteId === null ? null : function (Closure $body) use ($siteId): mixed {
            /** @var Closure(): mixed $body */
            return $this->tenancy->enter($siteId, $body);
        };

        try {
            /** @var array{outcome: ConfirmedPayment, email: string|null, replaced: list<string>} $done */
            $done = BillingLocks::run(
                fn (BillingLocks $locks): array => $this->work($locks, $actor, $checkoutUlid, $row, $receivedVnd, $reference, $receivedAt, $note, $moving),
                open: $open,
            );
        } catch (BillingRolledBack $e) {
            report($e);

            throw new CheckoutRefused(CheckoutRefused::NOT_APPLIED, $e);
        } catch (FeatureChangeRejectedException $e) {
            if ($e->reason !== 'bought_foreign') {
                throw $e;
            }

            throw new CheckoutRefused(CheckoutRefused::BOUGHT_FOREIGN, $e);
        } catch (QueryException $e) {
            $refusal = BillingRefusal::payment($e, $receivedVnd, Cast::int($row->amount_vnd));
            if ($refusal !== null) {
                throw $refusal;
            }
            report(new RuntimeException('A payment could not be recorded: '.BillingRefusal::kind($e)));

            throw new CheckoutRefused(CheckoutRefused::NOT_APPLIED);
        }

        $outcome = $done['outcome'];
        if ($outcome->result !== ConfirmedPayment::APPLIED) {
            return $outcome;
        }
        foreach ($done['replaced'] as $ulid) {
            try {
                $this->gateway->cancelCheckout($ulid);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $mailed = $this->tell($outcome, $receivedVnd, $done['email']);

        return new ConfirmedPayment($outcome->result, $outcome->checkoutUlid, $outcome->code, $outcome->invoiceRequested, $outcome->kept, $mailed);
    }

    /**
     * The bank reference in the one spelling a checkout and a transfer item keep it in: every space and
     * invisible mark dropped, upper case; null when what is left is empty, longer than 80 characters or
     * not printable ASCII.
     */
    public static function reference(string $typed): ?string
    {
        $reference = preg_replace('/[\s\p{Z}\p{Cf}]+/u', '', $typed);
        if ($reference === null) {
            return null;
        }
        $reference = strtoupper($reference);

        return $reference !== '' && strlen($reference) <= self::REFERENCE_MAX && preg_match('/\A[!-~]+\z/', $reference) === 1 ? $reference : null;
    }

    /**
     * Inside the transaction.
     *
     * @return array{outcome: ConfirmedPayment, email: string|null, replaced: list<string>}
     */
    private function work(BillingLocks $locks, User $actor, string $checkoutUlid, stdClass $row, int $receivedVnd, string $reference, CarbonImmutable $receivedAt, ?string $note, ?string $moving): array
    {
        $locked = [];
        if ($row->item_id !== null) {
            // the plan's item before its subscription: the subscription's guard takes it when the plan starts;
            // a plan change's line names the item it moves to, taken by the guard when it moves (a checkout's
            // lines never change, so the read before the transaction stands)
            $moveTo = in_array($row->purpose, ['upgrade', 'addon'], true)
                ? array_values(array_map(static fn (mixed $id): int => Cast::int($id), DB::table('billing_checkout_lines')->where('checkout_id', Cast::int($row->id))->pluck('item_id')->all()))
                : [];
            $locked = [Cast::int($row->item_id), ...$moveTo];
            $locks->items($locked);
        }
        $subscription = $row->subscription_id === null ? null : $locks->subscription(Cast::int($row->subscription_id));
        // the items locked were read before the transaction: the subscription, read again under its lock, still
        // names one of them (a plan change paid meanwhile moved it to the other), or nothing is written and
        // staff click again
        if ($subscription !== null && ! in_array(Cast::int($subscription->item_id), $locked, true)) {
            throw new CheckoutRefused(CheckoutRefused::NOT_APPLIED);
        }
        // this checkout and the one a transfer with this reference waits on (its attention may be settled by
        // the move), in ascending id
        $targetId = Cast::int($row->id);
        $sourceId = $row->source_id === null ? null : Cast::int($row->source_id);
        if ($sourceId !== null && $sourceId < $targetId) {
            $locks->checkout($sourceId);
        }
        $checkout = $locks->checkout($checkoutUlid) ?? throw new LogicException('The checkout to pay does not exist.');
        if ($sourceId !== null && $sourceId > $targetId) {
            $locks->checkout($sourceId);
        }
        // a plan change paid in time cancels the renewal orders of its subscription still waiting
        // (ApplyPaidCheckout): they are locked in this stage, after the subscription every writer of them takes first
        if ($subscription !== null && in_array($checkout->purpose, ['upgrade', 'addon'], true)) {
            $locks->waitingCheckoutsOf(Cast::int($subscription->id));
        }
        $locks->reference(Cast::string($checkout->gateway), $reference);

        $holder = DB::selectOne('select id, code, status from billing_checkouts where gateway = ? and gateway_ref = ?', [Cast::string($checkout->gateway), $reference]);
        if ($holder instanceof stdClass) {
            if (Cast::int($holder->id) !== Cast::int($checkout->id)) {
                throw new CheckoutRefused(CheckoutRefused::REFERENCE_USED, null, ['code' => Cast::string($holder->code)]);
            }
            if ($holder->status === 'paid') {
                return ['outcome' => new ConfirmedPayment(ConfirmedPayment::ALREADY_APPLIED, $checkoutUlid, Cast::string($checkout->code)), 'email' => null, 'replaced' => []];
            }
        }

        $move = $this->transferItem($checkout, $receivedVnd, $reference, $note, $moving);
        if ($move === 'here') {
            if ($moving !== null) {
                throw new CheckoutRefused(CheckoutRefused::MOVE_SAME_ORDER);
            }

            return ['outcome' => new ConfirmedPayment(ConfirmedPayment::ALREADY_RECORDED, $checkoutUlid, Cast::string($checkout->code)), 'email' => null, 'replaced' => []];
        }
        // staff moving an item pay with that item and no other: transferItem finds it by its reference, so none
        // or a different one here is a programming error, caught before anything is written
        if ($moving !== null && ($move === null || $move['ulid'] !== $moving)) {
            throw new LogicException('The transfer item moved is the one staff chose.');
        }
        // the transfer to move waits on a checkout not locked above (recorded after the first read): nothing is
        // written, and the next click locks it
        if ($move !== null && $move['checkout'] !== $sourceId) {
            throw new CheckoutRefused(CheckoutRefused::NOT_APPLIED);
        }
        // the money came in once the order it was sent for was opened (to the minute, as a statement shows
        // it): this one, or the one the transfer moved from waits on (opened earlier, perhaps); created_at
        // never changes, so reading it here is reading it under the locks
        $opened = DB::selectOne('select min(created_at) as at from billing_checkouts where id in (?, ?)', [Cast::int($checkout->id), $move['checkout'] ?? Cast::int($checkout->id)]);
        if (! $opened instanceof stdClass || $receivedAt->lessThan(CarbonImmutable::parse(Cast::string($opened->at))->startOfMinute())) {
            throw new CheckoutRefused(CheckoutRefused::RECEIVED_BEFORE_ORDER);
        }

        $payable = in_array($checkout->status, ['open', 'expired'], true);
        $ended = $subscription !== null && ! in_array($subscription->status, ['pending', 'active', 'past_due'], true);
        // a plan change priced from a plan, a period or a set the subscription no longer holds, or whose money
        // came in after the time its days were counted from (the bank's time, not this click's); a first plan whose subscription runs already; a renewal for a
        // period the subscription no longer waits for (rolled past it, changed since, stopping, or paid by
        // another order); a plan change whose subscription's next period is paid already (a renewal opened
        // beside it in its days of grace and paid first wins: it was priced on the plan the change moves from):
        // the money waits for staff, never lost and never applied to another period
        $moved = ! $ended && $payable && $subscription !== null && match ($checkout->purpose) {
            'upgrade', 'addon' => ! ApplyPaidCheckout::changeStillFits(Cast::int($checkout->id), Cast::int($subscription->id), $receivedAt)
                || RenewalCheckouts::nextPaid(Cast::int($subscription->id)),
            'new' => $subscription->status !== 'pending',
            'renew' => ! RenewalCheckouts::stillFits(Cast::int($checkout->id), Cast::int($subscription->id)),
            default => false,
        };
        // the late days of an order of services, on no subscription and cancelled for its age only while it holds a
        // promotion's use, and of a first plan, both by a later pass (ExpireBilling), end by the bank's time, whenever staff confirm it
        // (neither time ever changes, so the read before the transaction stands)
        $late = ! $ended && ! $moved && $payable && match (true) {
            $subscription === null => $receivedAt->greaterThan(PaymentDesk::lateUntil($row->expires_at)),
            $checkout->purpose === 'new' => $receivedAt->greaterThan(FirstPayment::lateUntil($row->expires_at, $row->plan_made)),
            default => false,
        };
        if (! $payable || $ended || $moved || $late) {
            if ($move !== null) {
                throw new CheckoutRefused(CheckoutRefused::REFERENCE_WAITING, null, ['code' => $move['code']]);
            }
            $why = match (true) {
                ! $payable => Cast::string($checkout->status),
                $ended => 'ended',
                // cut short by the last day its plan takes money, and not by its own late days
                $late && $receivedAt->lessThanOrEqualTo(PaymentDesk::lateUntil($row->expires_at)) => 'ended',
                $late => 'late',
                default => 'changed',
            };

            // a change of a running plan takes no late money: staff are told when that alone is reason enough
            $overdue = $moved && in_array($checkout->purpose, ApplyPaidCheckout::CHANGES, true) && $receivedAt->greaterThan(CarbonImmutable::parse(Cast::string($row->expires_at)));

            return ['outcome' => $this->record($actor, $checkout, $receivedVnd, $reference, $receivedAt, $note, $why, $overdue), 'email' => null, 'replaced' => []];
        }
        if ($receivedVnd < Cast::int($checkout->amount_vnd)) {
            throw new CheckoutRefused(CheckoutRefused::UNDERPAID);
        }
        // a transfer waiting elsewhere pays an order due exactly what came in: on a smaller one the rest would be
        // an excess, which goes to no other order
        if ($move !== null && $receivedVnd > Cast::int($checkout->amount_vnd)) {
            throw new CheckoutRefused(CheckoutRefused::REFERENCE_WAITING, null, ['code' => $move['code']]);
        }

        $paid = DB::update(<<<'SQL'
            update billing_checkouts
            set status = 'paid', gateway_ref = ?, received_vnd = ?, paid_at = ?::timestamptz, applied_at = now(), updated_at = now(),
                attention = case when ?::bigint > amount_vnd then 'overpaid' end
            where id = ? and status in ('open', 'expired') and applied_at is null
            SQL, [$reference, $receivedVnd, self::sql($receivedAt), $receivedVnd, Cast::int($checkout->id)]);
        if ($paid !== 1) {
            throw new LogicException('A checkout held for update and still payable is paid by this update.');
        }
        if ($move !== null) {
            DB::update("update billing_attention_items set resolution = 'moved', resolved_by = ?, resolution_note = ?, updated_at = now() where id = ?", [Cast::int($actor->getKey()), $note, $move['id']]);
            Catalog::audit($actor, 'billing.attention_item.resolved', [
                'item' => $move['ulid'], 'code' => $move['code'], 'resolution' => 'moved', 'to' => Cast::string($checkout->code),
                'received_vnd' => $receivedVnd, 'reference' => $reference, 'note' => $note,
            ]);
            AttentionQueue::settleCancelled($actor, $move['checkout'], $move['ulid']);
        }

        $applied = $this->apply->handle($locks, $actor, $checkout, $subscription);
        Catalog::audit($actor, 'billing.checkout.paid', [
            'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'purpose' => Cast::string($checkout->purpose),
            'amount_vnd' => Cast::int($checkout->amount_vnd), 'received_vnd' => $receivedVnd, 'reference' => $reference,
            'received_at' => self::sql($receivedAt), 'moved_from' => $move['code'] ?? null, 'invoice_requested' => $applied['invoice'], 'note' => $note,
        ]);
        if ($applied['kept'] !== []) {
            Catalog::audit($actor, 'billing.site.values_kept', [
                'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'keys' => $applied['kept'],
            ]);
        }
        // the custom plan's sets checked now, not at the commit
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        return [
            'outcome' => new ConfirmedPayment(ConfirmedPayment::APPLIED, $checkoutUlid, Cast::string($checkout->code), $applied['invoice'], $applied['kept']),
            'email' => $applied['email'],
            'replaced' => $applied['replaced'],
        ];
    }

    /**
     * The transfer items with $reference, locked after the reference lock: the one this payment would move
     * (id, reference, its checkout and that checkout's code), 'here' when the transfer waits on this checkout
     * already, null when none waits. Refuses a reference refunded or moved, one waiting that this payment
     * cannot move, and one only dismissed when no note says why it is used again. $moving (staff moving that
     * item): refused when it no longer waits.
     *
     * @return array{id: int, ulid: string, checkout: int, code: string}|'here'|null
     *
     * @throws CheckoutRefused already_resolved · reference_settled · reference_waiting · reference_dismissed
     */
    private function transferItem(stdClass $checkout, int $receivedVnd, string $reference, ?string $note, ?string $moving): array|string|null
    {
        $items = DB::select(<<<'SQL'
            select i.id, i.ulid, i.checkout_id, i.received_vnd, i.resolution, c.code, c.tenant_id
            from billing_attention_items i join billing_checkouts c on c.id = i.checkout_id
            where i.kind = 'transfer' and i.gateway = ? and i.bank_ref = ?
            order by i.id
            for update of i
            SQL, [Cast::string($checkout->gateway), $reference]);

        $dismissed = false;
        foreach ($items as $item) {
            if (! $item instanceof stdClass) {
                continue;
            }
            if ($moving !== null && $item->ulid === $moving && $item->resolution !== null) {
                throw new CheckoutRefused(CheckoutRefused::ALREADY_RESOLVED);
            }
            if ($item->resolution === 'dismissed') {
                $dismissed = true;

                continue;
            }
            if ($item->resolution !== null) {
                throw new CheckoutRefused(CheckoutRefused::REFERENCE_SETTLED, null, ['code' => Cast::string($item->code)]);
            }
            if (Cast::int($item->checkout_id) === Cast::int($checkout->id)) {
                return 'here';
            }
            if (Cast::int($item->tenant_id) !== Cast::int($checkout->tenant_id) || Cast::int($item->received_vnd) !== $receivedVnd) {
                throw new CheckoutRefused(CheckoutRefused::REFERENCE_WAITING, null, ['code' => Cast::string($item->code)]);
            }

            return ['id' => Cast::int($item->id), 'ulid' => Cast::string($item->ulid), 'checkout' => Cast::int($item->checkout_id), 'code' => Cast::string($item->code)];
        }
        if ($dismissed && $note === null) {
            throw new CheckoutRefused(CheckoutRefused::REFERENCE_DISMISSED);
        }

        return null;
    }

    /**
     * Money that cannot pay this checkout, recorded for staff: a transfer item with its amount and reference,
     * and on a cancelled checkout its «paid_cancelled» (the first time). $why: paid, cancelled, ended,
     * changed (a plan change whose subscription moved since it was priced, or whose money came in after its
     * expiry), or late (an order of services or a first plan whose money came in after its late days). The item has no column
     * for the received time: the Audit line keeps it, and staff moving the transfer later type it again.
     * $overdue: ConfirmedPayment's.
     */
    private function record(User $actor, stdClass $checkout, int $receivedVnd, string $reference, CarbonImmutable $receivedAt, ?string $note, string $why, bool $overdue): ConfirmedPayment
    {
        if ($checkout->status === 'cancelled') {
            DB::update("update billing_checkouts set attention = 'paid_cancelled', updated_at = now() where id = ? and attention is null", [Cast::int($checkout->id)]);
        }
        DB::table('billing_attention_items')->insert([
            'ulid' => (string) Str::ulid(), 'checkout_id' => Cast::int($checkout->id), 'kind' => 'transfer', 'gateway' => Cast::string($checkout->gateway),
            'received_vnd' => $receivedVnd, 'bank_ref' => $reference, 'note' => $note, 'created_by' => Cast::int($actor->getKey()),
        ]);
        Catalog::audit($actor, 'billing.checkout.transfer_recorded', [
            'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'why' => $why,
            'received_vnd' => $receivedVnd, 'reference' => $reference, 'received_at' => self::sql($receivedAt), 'note' => $note,
        ]);

        return new ConfirmedPayment(ConfirmedPayment::RECORDED, Cast::string($checkout->ulid), Cast::string($checkout->code), why: $why, overdue: $overdue);
    }

    /** $at as a timestamptz literal, to the microsecond, in UTC. */
    public static function sql(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.uP');
    }

    /** After the commit: the payment stands whatever happens here. Whether the customer's mail was handed over. */
    private function tell(ConfirmedPayment $outcome, int $receivedVnd, ?string $email): bool
    {
        try {
            event(new CheckoutPaid($outcome->checkoutUlid, $outcome->code, $outcome->invoiceRequested));
        } catch (Throwable $e) {
            report($e);
        }
        if ($email === null) {
            return false;
        }
        try {
            Notification::route('mail', $email)->notify(new PaymentReceived($outcome->code, $receivedVnd, $outcome->invoiceRequested));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }
}
