<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetSitePlan;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * What a checkout pays for, applied in the transaction that has just marked it paid (ConfirmPayment), by
 * its purpose:
 *  - new: the website's first plan. Its pending subscription becomes active, its first period starting now
 *    (a month, or a year for a yearly plan; a commitment runs from now too); the website is put on the plan
 *    it pays for (SetSitePlan: the plan of the subscription's item, the custom plan's own for a custom plan)
 *    and given what the plan's set in force gives it (SiteComposition, inside the website's tenancy that
 *    the transaction was opened as). Pending and active both count in the item counters, so nothing moves
 *    there;
 *  - upgrade, addon: a plan change paid mid-period (ChangeSitePlan). The subscription moves to the item and
 *    price of the checkout's line now, its period unchanged; the set staged on the checkout comes into
 *    force (the custom plan), the set in force it replaces is retired, and a change waiting for the next
 *    period (a downgrade, its next set, a cycle change) is dropped: the plan paid for now is what renews.
 *    A renewal order still waiting (open, or expired: opened beside the change while it was in its days of
 *    grace) priced the next period on the plan it moves from: it is cancelled as replaced, the next renewal
 *    pass opening it again at the new plan's price (the caller checks first that it is not paid).
 *    A commitment is never shortened nor cleared by a move up (commitment_ends_at stays, and with it
 *    commitment_months, which the database ties to it): it still holds a move down back until it ends
 *    (SchedulePlanChange: committed). Only its discount goes when the new plan's price takes none (a ready
 *    plan never does; a composition's quote records it only when it lowers the price): a ready plan's
 *    price, and what is quoted from one, ignore it. The website
 *    is put on the new plan (SetSitePlan) and given what it gives (SiteComposition). The caller checks
 *    first that the subscription is still what the checkout was priced from and that its money came
 *    in time (changeStillFits(): the bank's received time, not the confirm clock);
 *  - service: an order of services changes no subscription;
 *  - renew: the payment is recorded for the next period it pays for (an Audit line naming the period), the
 *    running period unchanged: the period roll (RollPeriod) applies it once the period ends, the paid
 *    renewal being what it finds then. The caller checks first that it still fits what the subscription
 *    waits for (RenewalCheckouts::stillFits());
 *  - anything else (an AI top-up, sold from a later step): refused (not_payable_here), nothing written.
 *
 * Then the original invoice is requested in the same transaction (an `einvoices` row, `requested`), made out
 * to the customer's invoice details as they are at this moment (BillingCustomer::toSnapshot()). When those
 * details cannot be read into an invoice (no account at the checkout's gateway, or values no invoice takes)
 * the payment still stands: no invoice, a `buyer_details` attention item for staff and an Audit line; the
 * original is requested when staff have put the details right.
 *
 * The caller authorizes and holds, FOR UPDATE, the subscription (when the checkout has one) and the checkout,
 * and for a plan change the subscription's checkouts still waiting (BillingLocks::waitingCheckoutsOf).
 * Locks after that: the website's stage (the customer row, the website row, each feature's lock), then the
 * invoice.
 */
final readonly class ApplyPaidCheckout
{
    /** Why the website's plan changed, in the customer's history. */
    public const string PLAN_REASON = 'Khách thanh toán gói website';

    /** Why the website's plan changed when a plan change is paid, in the customer's history. */
    public const string CHANGE_REASON = 'Khách nâng gói website';

    /** The purposes of an order that changes a running plan: paid only by money received in its time to pay (changeStillFits()). */
    public const array CHANGES = ['upgrade', 'addon'];

    /**
     * The SQL condition that plan change checkout `c` would be applied to subscription `s` now, its money received
     * at the one value bound (changeStillFits() says it in words).
     */
    private const string CHANGE_FITS = <<<'SQL'
        c.purpose in ('upgrade', 'addon') and c.composition->>'kind' = 'change'
        and s.status = 'active' and s.cycle = c.cycle
        and s.item_id = (c.composition->'from'->>'item')::bigint
        and s.price_id is not distinct from (c.composition->'from'->>'price')::bigint
        and s.current_period_end = (c.composition->'period'->>'end')::timestamptz
        and s.current_period_end > now()
        and ?::timestamptz <= c.expires_at
        and (c.composition->'from'->>'set')::bigint is not distinct from
            (select st.id from subscription_item_sets st where st.subscription_id = s.id and st.state = 'current')
        SQL;

    public function __construct(
        private SetSitePlan $plans,
        private SiteComposition $composition,
        private EInvoiceIssuer $issuer,
    ) {}

    /**
     * @param  stdClass  $checkout  id, ulid, code, tenant_id, site_id, purpose, gateway (paid by this transaction)
     * @param  stdClass|null  $subscription  id, site_id, item_id, price_id, kind, cycle, status (locked)
     * @return array{invoice: bool, email: string|null, kept: list<string>, replaced: list<string>} replaced: the renewal orders a plan change cancelled
     *
     * @throws CheckoutRefused not_payable_here
     */
    public function handle(BillingLocks $locks, User $actor, stdClass $checkout, ?stdClass $subscription): array
    {
        $kept = [];
        $replaced = [];
        switch ($checkout->purpose) {
            case 'new':
                $kept = $this->start($locks, $checkout, $subscription ?? throw new LogicException('A new plan is paid with its subscription.'));
                break;
            case 'upgrade':
            case 'addon':
                ['kept' => $kept, 'replaced' => $replaced] = $this->change($locks, $actor, $checkout, $subscription ?? throw new LogicException('A plan change is paid with its subscription.'));
                break;
            case 'service':
                break;
            case 'renew':
                $this->renewalPaid($actor, $checkout, $subscription ?? throw new LogicException('A renewal is paid with its subscription.'));
                break;
            default:
                throw new CheckoutRefused(CheckoutRefused::NOT_PAYABLE_HERE);
        }

        return [...$this->requestInvoice($locks, $actor, $checkout), 'kept' => $kept, 'replaced' => $replaced];
    }

    /**
     * The website's first plan: active from now, the website on it, what it gives written.
     *
     * @return list<string> the keys a value given by hand kept
     */
    private function start(BillingLocks $locks, stdClass $checkout, stdClass $subscription): array
    {
        if ($subscription->kind !== 'plan' || $subscription->status !== 'pending' || $subscription->site_id === null
            || Cast::int($subscription->site_id) !== Cast::int($checkout->site_id)) {
            throw new LogicException('A new plan starts a pending plan subscription of the checkout\'s website.');
        }
        $subscriptionId = Cast::int($subscription->id);
        $siteId = Cast::int($subscription->site_id);

        $started = DB::update(<<<'SQL'
            update subscriptions
            set status = 'active', current_period_start = now(),
                current_period_end = now() + case when cycle = 'yearly' then interval '1 year' else interval '1 month' end,
                commitment_ends_at = case when commitment_months is null then null else now() + make_interval(months => commitment_months) end,
                updated_at = now()
            where id = ? and status = 'pending'
            SQL, [$subscriptionId]);
        if ($started !== 1) {
            throw new LogicException('A pending plan held for update is started by this update.');
        }
        $planId = DB::table('billing_items')->where('id', Cast::int($subscription->item_id))->value('plan_id');
        if (! is_numeric($planId)) {
            throw new LogicException('A plan subscription\'s item names the plan it puts the website on.');
        }

        $locks->site($siteId);
        $this->plans->handle($siteId, (int) $planId, self::PLAN_REASON);
        $running = clone $subscription;
        $running->status = 'active';

        return $this->composition->applyInTenancy($locks, $running)['kept'];
    }

    /**
     * Whether the running subscription $subscriptionId is still what plan change checkout $checkoutId was
     * priced from: active, on the item, price, cycle and set in force the checkout names, in the period it
     * was priced for, which has not ended; and whether the money came in by the checkout's expiry, at
     * $receivedAt, the bank's time staff typed (its days were counted from its expiry: received later, it
     * would pay for days the old plan ran). A transfer received in time and confirmed later still fits, as long
     * as the subscription is still what it was priced from and its period runs. Under the subscription's and
     * the checkout's locks; otherwise the money is recorded for staff, never applied.
     */
    public static function changeStillFits(int $checkoutId, int $subscriptionId, DateTimeInterface $receivedAt): bool
    {
        return DB::selectOne(sprintf(<<<'SQL'
            select 1 as fits
            from subscriptions s join billing_checkouts c on c.subscription_id = s.id
            where s.id = ? and c.id = ? and %s
            SQL, self::CHANGE_FITS), [$subscriptionId, $checkoutId, ConfirmPayment::sql($receivedAt)]) instanceof stdClass;
    }

    /**
     * Those of the plan change checkouts $checkoutIds that changeStillFits() at $receivedAt, in one query and
     * without locks: what a page tells of many orders.
     *
     * @param  list<int>  $checkoutIds
     * @return list<int>
     */
    public static function changesStillFitting(array $checkoutIds, DateTimeInterface $receivedAt): array
    {
        if ($checkoutIds === []) {
            return [];
        }

        return array_map(Cast::int(...), array_column(DB::select(sprintf(
            'select c.id from subscriptions s join billing_checkouts c on c.subscription_id = s.id where c.id in (%s) and %s',
            implode(',', array_fill(0, count($checkoutIds), '?')), self::CHANGE_FITS,
        ), [...$checkoutIds, ConfirmPayment::sql($receivedAt)]), 'id'));
    }

    /**
     * A renewal paid: recorded for the period it pays for, nothing else written; the roll applies it.
     */
    private function renewalPaid(User $actor, stdClass $checkout, stdClass $subscription): void
    {
        if ($subscription->kind !== 'plan' || ! in_array($subscription->status, ['active', 'past_due'], true)
            || Cast::int($subscription->site_id) !== Cast::int($checkout->site_id)) {
            throw new LogicException('A renewal is paid for a running plan subscription of the checkout\'s website.');
        }
        $period = DB::selectOne(<<<'SQL'
            select composition->'renewal'->>'from' as period_from, composition->'renewal'->>'cycle' as cycle from billing_checkouts where id = ?
            SQL, [Cast::int($checkout->id)]);
        Catalog::audit($actor, 'billing.subscription.renewal_paid', [
            'subscription' => Cast::string($subscription->ulid), 'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code),
            'period_from' => $period instanceof stdClass ? $period->period_from : null, 'cycle' => $period instanceof stdClass ? $period->cycle : null,
        ]);
    }

    /**
     * A plan change paid: the renewal orders still waiting cancelled, the subscription on the line's item and
     * price, the staged set in force, what waited for the next period dropped, the website on the new plan.
     *
     * @return array{kept: list<string>, replaced: list<string>} the keys a value given by hand kept; the
     *                                                           references of the renewal orders cancelled
     */
    private function change(BillingLocks $locks, User $actor, stdClass $checkout, stdClass $subscription): array
    {
        if ($subscription->kind !== 'plan' || $subscription->status !== 'active' || $subscription->site_id === null
            || Cast::int($subscription->site_id) !== Cast::int($checkout->site_id)) {
            throw new LogicException('A plan change moves an active plan subscription of the checkout\'s website.');
        }
        $subscriptionId = Cast::int($subscription->id);
        $siteId = Cast::int($subscription->site_id);
        $checkoutId = Cast::int($checkout->id);
        $lines = DB::select('select item_id, price_id from billing_checkout_lines where checkout_id = ?', [$checkoutId]);
        $line = $lines[0] ?? null;
        if (count($lines) !== 1 || ! $line instanceof stdClass) {
            throw new LogicException('A plan change is billed on one line, the plan it moves to.');
        }
        $itemId = Cast::int($line->item_id);
        $priceId = $line->price_id === null ? null : Cast::int($line->price_id);
        $waiting = DB::selectOne('select next_item_id, next_cycle, commitment_months from subscriptions where id = ?', [$subscriptionId]);
        // the new composition's quote records the commitment only when it lowers its price (a ready plan's
        // checkout records no quote): its discount is then kept, else it goes; the commitment itself stays
        $binds = DB::selectOne(<<<'SQL'
            select ((composition->'quote'->>'commitment_months') is not null)::int as binds from billing_checkouts where id = ?
            SQL, [$checkoutId]);
        $keepsCommitment = $priceId === null && $binds instanceof stdClass && Cast::int($binds->binds) === 1;

        $locks->counted($subscriptionId);
        // a renewal waiting priced the next period on the plan this change moves from (ConfirmPayment locked
        // it with the checkout and checked the period is not paid); the next renewal pass opens it again
        $replaced = [];
        foreach (DB::select(<<<'SQL'
            select id, ulid, code, purpose, status, amount_vnd from billing_checkouts
            where subscription_id = ? and purpose = 'renew' and status in ('open', 'expired')
            order by id
            SQL, [$subscriptionId]) as $renewal) {
            if ($renewal instanceof stdClass) {
                CheckoutCancellation::cancel($locks, $actor, $renewal, null, 'billing.checkout.replaced');
                $replaced[] = Cast::string($renewal->ulid);
            }
        }
        $locks->sets();
        // what was to hold the next period gives way to what is paid for now, then the set in force to the
        // staged one (none moving to a ready plan)
        $retired = array_values(array_map(
            static fn (mixed $row): array => ['set' => Cast::int(is_object($row) ? ($row->id ?? null) : null), 'was' => Cast::string(is_object($row) ? ($row->state ?? null) : null)],
            DB::select("select id, state from subscription_item_sets where subscription_id = ? and state in ('next', 'current') order by id", [$subscriptionId]),
        ));
        DB::update(
            "update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state in ('next', 'current')",
            [$subscriptionId],
        );
        $promoted = DB::update(<<<'SQL'
            update subscription_item_sets set state = 'current', current_from = now(), updated_at = now()
            where subscription_id = ? and checkout_id = ? and state = 'staged'
            SQL, [$subscriptionId, $checkoutId]);
        if ($promoted !== ($priceId === null ? 1 : 0)) {
            throw new LogicException('A change to the custom plan brings its staged set into force; a change to a ready plan has none.');
        }
        $moved = DB::update(<<<'SQL'
            update subscriptions set item_id = ?, price_id = ?, next_item_id = null, next_cycle = null, updated_at = now()
            where id = ? and status = 'active'
            SQL, [$itemId, $priceId, $subscriptionId]);
        if ($moved !== 1) {
            throw new LogicException('An active plan held for update is moved by this update.');
        }
        $planId = DB::table('billing_items')->where('id', $itemId)->value('plan_id');
        if (! is_numeric($planId)) {
            throw new LogicException('A plan subscription\'s item names the plan it puts the website on.');
        }

        $locks->site($siteId);
        $this->plans->handle($siteId, (int) $planId, self::CHANGE_REASON);
        $running = clone $subscription;
        $running->item_id = $itemId;
        $running->price_id = $priceId;
        $kept = $this->composition->applyInTenancy($locks, $running)['kept'];

        Catalog::audit($actor, 'billing.subscription.changed', [
            'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'purpose' => Cast::string($checkout->purpose),
            'subscription' => Cast::string($subscription->ulid), 'from_item' => Cast::int($subscription->item_id), 'to_item' => $itemId,
            'to_price' => $priceId, 'sets_retired' => $retired,
            'dropped_next' => $waiting instanceof stdClass && ($waiting->next_item_id !== null || $waiting->next_cycle !== null)
                ? ['item' => $waiting->next_item_id === null ? null : Cast::int($waiting->next_item_id), 'cycle' => $waiting->next_cycle]
                : null,
            'commitment_discount_dropped' => ! $keepsCommitment && $waiting instanceof stdClass && $waiting->commitment_months !== null
                ? Cast::int($waiting->commitment_months)
                : null,
        ]);

        return ['kept' => $kept, 'replaced' => $replaced];
    }

    /**
     * The original invoice requested for the buyer as the account holds them now, or, when the account cannot
     * be read into an invoice, a `buyer_details` item for staff. The address the customer's invoices (and the
     * «đã nhận tiền» mail) go to, when there is a usable one.
     *
     * @return array{invoice: bool, email: string|null}
     */
    private function requestInvoice(BillingLocks $locks, User $actor, stdClass $checkout): array
    {
        $locks->invoice();
        $account = DB::selectOne(<<<'SQL'
            select t.ulid as tenant_ulid, a.buyer_kind, a.buyer_name, a.tax_code, a.address, a.invoice_email
            from tenants t left join billing_accounts a on a.tenant_id = t.id and a.gateway = ?
            where t.id = ?
            SQL, [Cast::string($checkout->gateway), Cast::int($checkout->tenant_id)]);
        $buyer = $account instanceof stdClass ? self::buyer($account) : null;
        $checkoutId = Cast::int($checkout->id);

        if ($buyer === null) {
            DB::table('billing_attention_items')->insert([
                'ulid' => (string) Str::ulid(), 'checkout_id' => $checkoutId, 'kind' => 'buyer_details', 'created_by' => Cast::int($actor->getKey()),
            ]);
            Catalog::audit($actor, 'billing.invoice.buyer_unreadable', [
                'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'has_account' => $account instanceof stdClass && $account->buyer_kind !== null,
            ]);
            $email = $account instanceof stdClass && is_string($account->invoice_email) ? trim($account->invoice_email) : '';

            return ['invoice' => false, 'email' => filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email];
        }

        DB::table('einvoices')->insert([
            'ulid' => (string) Str::ulid(), 'checkout_id' => $checkoutId, 'kind' => 'original', 'provider' => $this->issuer->provider(),
            'status' => 'requested', 'buyer_snapshot' => json_encode($buyer->toSnapshot(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        return ['invoice' => true, 'email' => filter_var($buyer->invoiceEmail, FILTER_VALIDATE_EMAIL) === false ? null : $buyer->invoiceEmail];
    }

    /** The buyer the account holds, or null when there is no account or its values make no invoice. */
    private static function buyer(stdClass $account): ?BillingCustomer
    {
        $kind = is_string($account->buyer_kind) ? BuyerKind::tryFrom($account->buyer_kind) : null;
        if ($kind === null) {
            return null;
        }
        try {
            return new BillingCustomer(
                trim(Cast::string($account->tenant_ulid)),
                $kind,
                Cast::string($account->buyer_name),
                is_string($account->tax_code) ? $account->tax_code : null,
                is_string($account->address) ? $account->address : null,
                Cast::string($account->invoice_email),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
