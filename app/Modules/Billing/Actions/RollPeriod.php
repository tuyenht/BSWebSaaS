<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Notifications\PlanEnding;
use App\Modules\Billing\Notifications\PlanPastDue;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\OwedRenewal;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Billing\Support\RenewalNotice;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use LogicException;
use stdClass;
use Throwable;

/**
 * The end of a website's plan period (billing:roll): what a running plan subscription (active, or past due)
 * whose current_period_end has come becomes, in one transaction opened after that moment (so the database
 * clock agrees the period is over) and as the website's tenancy, along the billing lock order: the items it
 * is on, moves to and its renewal orders name (ascending), the subscription, its checkouts, its sets, the
 * counters, then the website.
 *
 *  - Set to stop at its period end (cancel_at_period_end): it is cancelled. Its checkouts still waiting are
 *    cancelled (the gateway told after the commit), its custom plan's sets retired, and the website goes
 *    back to its customer's plan (SetSitePlan::backToCustomer: what every website of a customer that pays
 *    for none of its own carries, the trial for a customer on it), its data kept: what the plan gave it is
 *    taken away (SiteComposition). Back on the trial, the website is held to its limits (TrialRules): no
 *    new page, post or product past the caps, no upload past its room, hidden from search engines;
 *    what it already holds beyond them is kept, not hidden. It is a trial again only as
 *    TrialSiteGuard::fallBack() allows (the customer's other open trial websites under `sites.max`, the
 *    owner's trial claim free or the customer's), paused otherwise, in the same transaction; what was
 *    judged goes in the audit line (trial, claim). When the customer's websites are then past its limit,
 *    the website goes on the free plan whatever plan the customer has, and is held to the same rule.
 *  - Its next period paid (a renewal order paid for the period from this current_period_end, on the item,
 *    cycle and set the subscription still waits for): the period moves on by its cycle, kept on the day of
 *    the month it started on (nextEnd()); a change waiting for the next period (next_item_id, next_cycle,
 *    the next set) takes effect and is cleared; the price is the paid line's row (the held one, or a newer
 *    row for renewals in force when the period ended), a custom plan's set in force is replaced by a
 *    renewal set holding the paid lines; a past due plan is active again. The website is put on the
 *    plan (SetSitePlan) and given what it gives (SiteComposition): a feature the next period drops stops,
 *    and what the website made with it is kept, hidden. A commitment is kept as it is.
 *  - Not paid: an active plan becomes past due and keeps everything it gives (the website stays on its
 *    plan); the renewal order for the period it owes stays payable (billing:renew opens it when none
 *    waits), and once paid late the next pass rolls it from the old end, the day of the month kept: a
 *    plan paid more than a period late is over again at once, so the next pass moves it past due for the
 *    next period it owes, one period at a time.
 *  - Past due and still unpaid: it ends only after a day its customer was told. The day is promised
 *    (ends_unpaid_at) once the customer can pay the renewal and be told (OwedRenewal), at the move to past
 *    due or on a later pass: billing.past_due_days after the period's end, and NOTICE_DAYS after the promise
 *    at the least. It is told by mail (PlanPastDue) and reminded NOTICE_DAYS before (PlanEnding), or as soon
 *    after that as a pass can: a late reminder moves the day to NOTICE_DAYS from then, and names the new one.
 *    ending_reminded_at says that the mail giving that notice was put on the queue: the reminder, or the
 *    first mail when it goes too close to the day for another. While it is NULL the plan is reminded, never
 *    ended, so no plan ends unpaid without a mail that named its day NOTICE_DAYS ahead.
 *    From the day told on, staff have STAFF_DAYS to confirm a transfer made in time (they do it by hand, and
 *    the mails do not mention these days): the plan keeps running and a payment confirmed meanwhile renews
 *    it. Then it ends as one set to stop does, but `expired`, its Audit line naming the day told. When, from
 *    that day on, its customer cannot pay (OwedRenewal), or paid a renewal that no longer fits, the plan is
 *    not ended: the promise is taken back (withdraw()) and the result says why, once (KEPT, or STUCK with
 *    $why). Once the renewal can be paid again a new day is promised by the same rule, with a new mail. A
 *    plan with no day promised never ends unpaid. Staff may set a past due plan to stop at any time
 *    (CancelSubscription): the next pass ends it.
 *
 * A payment that commits before the end wins, whichever started first: the payment (ConfirmPayment) and the
 * roll both take the subscription FOR UPDATE, and the roll reads the paid renewal again once it holds it.
 * One that comes after finds the plan ended and waits for staff. The mails are queued after the commit, and
 * ending_reminded_at written after that, naming the day that was told. A mail that cannot be queued is
 * reported, and a pass that dies before it wrote that down leaves it NULL: a later pass reminds. A customer
 * may so be told twice, never not at all.
 *
 * Re-run safe: everything is read again under the locks, and a row that changed meanwhile, or no longer
 * names the items locked, is left for the next pass.
 */
final readonly class RollPeriod
{
    public const string RENEWED = 'renewed';

    public const string PAST_DUE = 'past_due';

    public const string ENDED = 'ended';

    /**
     * Past due already, and a paid renewal for it does not fit (staff settle it). Nothing written, but a promise
     * whose day has come is taken back ($why).
     */
    public const string STUCK = 'stuck';

    /** Past due already, and only now promised the day it ends unpaid. */
    public const string PROMISED = 'promised';

    /** Reminded of the day it ends unpaid. */
    public const string REMINDED = 'reminded';

    /** Ended, its renewal unpaid STAFF_DAYS after the day promised. */
    public const string EXPIRED = 'expired';

    /** The day promised has come, but its customer cannot pay or be told ($why): not ended, the promise taken back. */
    public const string KEPT = 'kept';

    /** The days a customer is told ahead at the least, and how long before the promised day it is reminded. */
    public const int NOTICE_DAYS = 3;

    /**
     * How many days after the day promised an unpaid plan still runs: the time staff have to confirm a transfer
     * the customer made in time, the same as for every other order.
     */
    public const int STAFF_DAYS = ExpireBilling::LATE_DAYS;

    /**
     * The SQL condition that running plan `s`, its period over, has something for the roll to do: active, set
     * to stop, its renewal paid, the day it was promised come (it ends STAFF_DAYS later, or the promise is taken
     * back) or to be reminded of, or no day promised and a renewal order waiting (it may be promised one). A
     * past due plan with nothing due is left out.
     */
    public const string DUE = "(s.status = 'active' or s.cancel_at_period_end or s.ends_unpaid_at <= now()"
        .' or (s.ending_reminded_at is null and s.ends_unpaid_at <= now() + make_interval(days => '.self::NOTICE_DAYS.')) or '.<<<'SQL'
            exists (
                select 1 from billing_checkouts c
                where c.subscription_id = s.id and c.purpose = 'renew'
                    and (c.status = 'paid' or (s.ends_unpaid_at is null and c.status in ('open', 'expired')))
                    and (c.composition->'renewal'->>'from')::timestamptz = s.current_period_end))
        SQL;

    /** Why the website's plan changed when its period renews, in the customer's history. */
    public const string RENEW_REASON = 'Gói website sang kỳ mới';

    /** Why the website's plan changed when its plan stops at its period end, in the customer's history. */
    public const string END_REASON = 'Gói website dừng ở cuối kỳ';

    /** Why the website's plan changed when its plan ends unpaid, in the customer's history. */
    public const string EXPIRE_REASON = 'Gói website kết thúc vì đơn gia hạn chưa được thanh toán';

    public function __construct(
        private SetSitePlan $plans,
        private SiteComposition $composition,
        private Tenancy $tenancy,
        private BillingGateway $gateway,
        private TrialSiteGuard $guard,
    ) {}

    /**
     * What this pass did to the plan, or null when nothing was due. hold: why OpenRenewal holds its renewal
     * back for staff; why: why else its customer cannot pay (OwedRenewal), or, for KEPT and STUCK, why the
     * promise was taken back on this pass; untold: its customer's mail could not be queued.
     *
     * @return array{outcome: string, hold: string|null, unfit: bool, why: string|null, untold: bool}|null
     */
    public function handle(int $subscriptionId): ?array
    {
        $seen = DB::selectOne(sprintf(<<<'SQL'
            select s.site_id, s.item_id, s.next_item_id, s.status, s.cancel_at_period_end, coalesce(s.ends_unpaid_at <= now(), false) as day_come,
                (s.ending_reminded_at is not null and s.ends_unpaid_at + make_interval(days => ?) > now()) as staff_time
            from subscriptions s
            where s.id = ? and s.kind = 'plan' and s.status in ('active', 'past_due') and s.site_id is not null
                and s.current_period_end <= now() and %s
            SQL, self::DUE), [self::STAFF_DAYS, $subscriptionId]);
        if (! $seen instanceof stdClass) {
            return null;
        }
        // nothing locked for an unpaid plan that can be neither promised nor reminded now, with no promise to take
        // back, nor for one told whose day has come while staff may still confirm its payment
        if ($seen->status === 'past_due' && ! Cast::bool($seen->cancel_at_period_end) && ! RenewalCheckouts::nextPaid($subscriptionId)) {
            $payable = OwedRenewal::of($subscriptionId)->why === null;
            if (Cast::bool($seen->day_come) ? $payable && Cast::bool($seen->staff_time) : ! $payable) {
                return null;
            }
        }
        $siteId = Cast::int($seen->site_id);
        // what a renewal for this period could pay with, whatever its state: a payment between this read and the
        // locks brings no item that is not locked
        $named = array_map(static fn (mixed $id): int => Cast::int($id), DB::table('billing_checkout_lines as l')
            ->join('billing_checkouts as c', 'c.id', '=', 'l.checkout_id')->join('subscriptions as s', 's.id', '=', 'c.subscription_id')
            ->where('c.subscription_id', $subscriptionId)->where('c.purpose', 'renew')->whereIn('c.status', ['open', 'expired', 'paid'])
            ->whereRaw("(c.composition->'renewal'->>'from')::timestamptz = s.current_period_end")
            ->pluck('l.item_id')->all());
        $items = array_values(array_unique([Cast::int($seen->item_id), ...($seen->next_item_id === null ? [] : [Cast::int($seen->next_item_id)]), ...$named]));
        sort($items);

        /** @var array{result: array{outcome: string, hold: string|null, unfit: bool, why: string|null}|null, dropped: list<string>, told: array{mail: PlanPastDue|PlanEnding, to: string, id: int, day: string, notice: bool}|null} $done */
        $done = BillingLocks::run(
            fn (BillingLocks $locks): array => $this->roll($locks, $subscriptionId, $items),
            open: function (Closure $body) use ($siteId): mixed {
                /** @var Closure(): mixed $body */
                return $this->tenancy->enter($siteId, $body);
            },
        );
        foreach ($done['dropped'] as $ulid) {
            try {
                $this->gateway->cancelCheckout($ulid);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $untold = $done['told'] !== null && ! $this->tell($done['told']);

        return $done['result'] === null ? null : [...$done['result'], 'untold' => $untold];
    }

    /**
     * The end of a period $months long that ran from $start to $end: $months later than $end, on the day of
     * the month the period is anchored to (the later of the days $start and $end fall on, so a period clamped
     * to a short month's last day comes back to its own day: 31 Jan → 28/29 Feb → 31 Mar), or the month's last
     * day when it is shorter; the time of day kept. In UTC, as the first period was counted
     * (ApplyPaidCheckout: now() + 1 month, by a database session in UTC).
     */
    public static function nextEnd(CarbonImmutable $start, CarbonImmutable $end, int $months): CarbonImmutable
    {
        $start = $start->utc();
        $end = $end->utc();
        $anchor = max($start->day, $end->day);
        $month = $end->setDate($end->year, $end->month, 1)->addMonths($months);

        return $month->setDate($month->year, $month->month, min($anchor, $month->daysInMonth));
    }

    /**
     * Inside the transaction.
     *
     * @param  list<int>  $items  ascending
     * @return array{result: array{outcome: string, hold: string|null, unfit: bool, why: string|null}|null, dropped: list<string>, told: array{mail: PlanPastDue|PlanEnding, to: string, id: int, day: string, notice: bool}|null}
     */
    private function roll(BillingLocks $locks, int $subscriptionId, array $items): array
    {
        $locks->items($items);
        $subscription = $locks->subscription($subscriptionId);
        // now() is this transaction's start: the period is over by the clock the database guards read
        $row = DB::selectOne(<<<'SQL'
            select item_id, next_item_id, next_cycle, cycle, status, cancel_at_period_end, current_period_start, current_period_end,
                (current_period_end <= now()) as over, ends_unpaid_at, ending_reminded_at, coalesce(ends_unpaid_at <= now(), false) as day_come,
                coalesce(ends_unpaid_at + make_interval(days => ?) <= now(), false) as staff_time_over
            from subscriptions where id = ? and kind = 'plan' and site_id is not null
            SQL, [self::STAFF_DAYS, $subscriptionId]);
        if ($subscription === null || ! $row instanceof stdClass || ! Cast::bool($row->over) || ! in_array($row->status, ['active', 'past_due'], true)
            || ! in_array(Cast::int($row->item_id), $items, true)
            || ($row->next_item_id !== null && ! in_array(Cast::int($row->next_item_id), $items, true))) {
            return self::done(null);
        }

        if (Cast::bool($row->cancel_at_period_end)) {
            return self::done(self::ENDED, dropped: $this->end($locks, $subscription));
        }

        $paid = false;
        $renewal = RenewalCheckouts::paidFitting($subscriptionId, $paid);
        if ($renewal !== null) {
            $lines = array_values(array_filter(DB::select(<<<'SQL'
                select item_id, price_id, quantity, unit_price_vnd, discount_vnd, tier_saving_vnd, net_vnd, tax_code, vat_rate_bp
                from billing_checkout_lines where checkout_id = ? order by item_id
                SQL, [Cast::int($renewal->id)]), static fn (mixed $l): bool => $l instanceof stdClass));
            foreach ($lines as $line) {
                if (! in_array(Cast::int($line->item_id), $items, true)) {
                    return self::done(null);
                }
            }
            $this->renew($locks, $subscription, $row, $renewal, $lines);

            return self::done(self::RENEWED);
        }

        if ($row->status === 'active') {
            // a paid renewal that no longer fits waits for staff: no day is promised meanwhile
            $owed = $paid ? null : OwedRenewal::of($subscriptionId);
            $this->fallPastDue($subscription, $row, $owed, $paid);
            $held = $owed !== null && $owed->heldBack;
            $told = $owed === null ? null : $this->promise($subscription, $owed);

            return self::done(self::PAST_DUE, hold: $held ? $owed->why : null, unfit: $paid, why: $held ? null : $owed?->why, told: $told);
        }
        $dayCome = Cast::bool($row->day_come);
        if ($paid) {
            if ($dayCome) {
                $this->withdraw($subscription, $row, OwedRenewal::PAID_UNFIT);
            }

            return self::done(self::STUCK, unfit: true, why: $dayCome ? OwedRenewal::PAID_UNFIT : null);
        }
        $owed = OwedRenewal::of($subscriptionId);
        if ($owed->why !== null) {
            if (! $dayCome) {
                return self::done(null);
            }
            $this->withdraw($subscription, $row, $owed->why);

            return self::done(self::KEPT, why: $owed->why);
        }
        if ($row->ends_unpaid_at === null) {
            $told = $this->promise($subscription, $owed);

            return self::done($told === null ? null : self::PROMISED, told: $told);
        }
        if ($row->ending_reminded_at === null) {
            $told = $this->remind($subscription, $owed);

            return self::done($told === null ? null : self::REMINDED, told: $told);
        }

        return Cast::bool($row->staff_time_over)
            ? self::done(self::EXPIRED, dropped: $this->end($locks, $subscription, Cast::string($row->ends_unpaid_at), Cast::string($row->ending_reminded_at)))
            : self::done(null);
    }

    /**
     * What roll() hands back; $told: the mail its customer is sent after the commit, the day it names, and
     * whether it gives the notice of that day (ending_reminded_at).
     *
     * @param  list<string>  $dropped
     * @param  array{mail: PlanPastDue|PlanEnding, to: string, id: int, day: string, notice: bool}|null  $told
     * @return array{result: array{outcome: string, hold: string|null, unfit: bool, why: string|null}|null, dropped: list<string>, told: array{mail: PlanPastDue|PlanEnding, to: string, id: int, day: string, notice: bool}|null}
     */
    private static function done(?string $outcome, ?string $hold = null, bool $unfit = false, ?string $why = null, array $dropped = [], ?array $told = null): array
    {
        return [
            'result' => $outcome === null ? null : ['outcome' => $outcome, 'hold' => $hold, 'unfit' => $unfit, 'why' => $why],
            'dropped' => $dropped, 'told' => $told,
        ];
    }

    /**
     * The day promised has come and the plan is not ended, for $why: the promise is taken back, so that the
     * next one (promise(), once the renewal can be paid) gives its customer a new day and NOTICE_DAYS to pay.
     */
    private function withdraw(stdClass $subscription, stdClass $row, string $why): void
    {
        $withdrawn = DB::update(<<<'SQL'
            update subscriptions set ends_unpaid_at = null, ending_reminded_at = null, updated_at = now()
            where id = ? and status = 'past_due' and ends_unpaid_at <= now()
            SQL, [Cast::int($subscription->id)]);
        if ($withdrawn !== 1) {
            throw new LogicException('A promise whose day has come, held for update, is taken back by this update.');
        }
        Catalog::audit(null, 'billing.subscription.end_withdrawn', [
            'subscription' => Cast::string($subscription->ulid), 'site' => Cast::int($subscription->site_id),
            'promised' => Cast::string($row->ends_unpaid_at), 'reason' => $why,
        ]);
    }

    /** The period over and unpaid: the active plan becomes past due. */
    private function fallPastDue(stdClass $subscription, stdClass $row, ?OwedRenewal $owed, bool $paid): void
    {
        $moved = DB::update("update subscriptions set status = 'past_due', updated_at = now() where id = ? and status = 'active'", [Cast::int($subscription->id)]);
        if ($moved !== 1) {
            throw new LogicException('An active plan held for update moves to past due by this update.');
        }
        Catalog::audit(null, 'billing.subscription.past_due', [
            'subscription' => Cast::string($subscription->ulid), 'site' => Cast::int($subscription->site_id),
            'period_end' => Cast::string($row->current_period_end), 'renewal_held_back' => $owed?->heldBack === true ? $owed->why : null, 'paid_renewal_unfit' => $paid,
        ]);
    }

    /**
     * The day the past due plan is promised to end unless its renewal is paid, written once; the mail that tells
     * it, which stands for the reminder ($notice) when it goes under NOTICE_DAYS before one would. Null, nothing
     * written, while the renewal cannot be paid or its customer told.
     *
     * @return array{mail: PlanPastDue|PlanEnding, to: string, id: int, day: string, notice: bool}|null
     */
    private function promise(stdClass $subscription, OwedRenewal $owed): ?array
    {
        if ($owed->order === null || $owed->account === null || $owed->email === null) {
            return null;
        }
        $promised = DB::selectOne(<<<'SQL'
            update subscriptions s
            set ends_unpaid_at = d.day, updated_at = now()
            from (select id, greatest(current_period_end + make_interval(days => ?), now() + make_interval(days => ?)) as day from subscriptions where id = ?) d
            where s.id = d.id and s.status = 'past_due' and s.ends_unpaid_at is null
            returning s.ends_unpaid_at, (s.ends_unpaid_at - make_interval(days => ?) < now() + make_interval(days => ?)) as stands
            SQL, [Cast::int(config('billing.past_due_days')), self::NOTICE_DAYS, Cast::int($subscription->id), self::NOTICE_DAYS, self::NOTICE_DAYS]);
        if (! $promised instanceof stdClass) {
            return null;
        }
        $day = Cast::string($promised->ends_unpaid_at);
        Catalog::audit(null, 'billing.subscription.end_promised', [
            'subscription' => Cast::string($subscription->ulid), 'site' => Cast::int($subscription->site_id), 'promised' => $day, 'code' => Cast::string($owed->order->code),
        ]);

        return ['mail' => new PlanPastDue($this->notice($subscription, $owed->order, $owed->account, $day)), 'to' => $owed->email,
            'id' => Cast::int($subscription->id), 'day' => $day, 'notice' => Cast::bool($promised->stands)];
    }

    /**
     * The reminder of the promised day, once it is NOTICE_DAYS away or less, or past: the day is moved to
     * NOTICE_DAYS from now when it is nearer, and the mail names it. Null when the day is further away, its
     * reminder was given, or the renewal cannot be paid or its customer told.
     *
     * @return array{mail: PlanPastDue|PlanEnding, to: string, id: int, day: string, notice: bool}|null
     */
    private function remind(stdClass $subscription, OwedRenewal $owed): ?array
    {
        if ($owed->order === null || $owed->account === null || $owed->email === null) {
            return null;
        }
        $reminded = DB::selectOne(<<<'SQL'
            update subscriptions set ends_unpaid_at = greatest(ends_unpaid_at, now() + make_interval(days => ?)), updated_at = now()
            where id = ? and status = 'past_due' and ending_reminded_at is null and ends_unpaid_at <= now() + make_interval(days => ?)
            returning ends_unpaid_at
            SQL, [self::NOTICE_DAYS, Cast::int($subscription->id), self::NOTICE_DAYS]);
        if (! $reminded instanceof stdClass) {
            return null;
        }
        $day = Cast::string($reminded->ends_unpaid_at);

        return ['mail' => new PlanEnding($this->notice($subscription, $owed->order, $owed->account, $day)), 'to' => $owed->email,
            'id' => Cast::int($subscription->id), 'day' => $day, 'notice' => true];
    }

    /** In the website's tenancy: what the mail says, the day on the website's own clock. */
    private function notice(stdClass $subscription, stdClass $order, TransferAccount $account, string $day): RenewalNotice
    {
        $siteId = Cast::int($subscription->site_id);
        $host = DB::table('domains')->where('site_id', $siteId)->where('is_primary', true)->value('hostname');
        $code = Cast::string($order->code);

        return new RenewalNotice(
            site: Cast::string(DB::table('sites')->where('id', $siteId)->value('name')),
            host: is_string($host) ? $host : null,
            code: $code,
            amountVnd: Cast::int($order->amount_vnd),
            bankBin: $account->bankBin,
            accountNumber: $account->accountNumber,
            accountName: $account->accountName,
            transferContent: $account->contentFor($code),
            endsAt: RenewalNotice::moment(CarbonImmutable::parse($day), app(SiteTime::class)->zone()),
        );
    }

    /**
     * After the commit: the mail queued, then, when it gives the notice of the day it names, that written down
     * for that very day (a promise changed meanwhile is left alone). Either failing is reported and leaves
     * ending_reminded_at NULL, so a later pass tells the customer again. Whether the mail was queued.
     *
     * @param  array{mail: PlanPastDue|PlanEnding, to: string, id: int, day: string, notice: bool}  $told
     */
    private function tell(array $told): bool
    {
        $queued = false;
        try {
            Notification::route('mail', $told['to'])->notify($told['mail']);
            $queued = true;
            if ($told['notice']) {
                DB::update(<<<'SQL'
                    update subscriptions set ending_reminded_at = now(), updated_at = now()
                    where id = ? and status = 'past_due' and ending_reminded_at is null and ends_unpaid_at = ?::timestamptz
                    SQL, [$told['id'], $told['day']]);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $queued;
    }

    /**
     * The next period paid: the subscription moves on, what waited for it takes effect, the website follows.
     *
     * @param  list<stdClass>  $lines  the paid renewal's lines (item_id, price_id, quantity, unit_price_vnd,
     *                                 discount_vnd, tier_saving_vnd, net_vnd, tax_code, vat_rate_bp), ascending item
     */
    private function renew(BillingLocks $locks, stdClass $subscription, stdClass $row, stdClass $renewal, array $lines): void
    {
        $subscriptionId = Cast::int($subscription->id);
        $siteId = Cast::int($subscription->site_id);
        $checkout = $locks->checkout(Cast::int($renewal->id)) ?? throw new LogicException('The paid renewal exists.');
        $locks->counted($subscriptionId);

        $itemId = Cast::int($row->next_item_id ?? $row->item_id);
        $cycle = Cast::string($row->next_cycle ?? $row->cycle);
        $item = DB::selectOne('select is_composition, plan_id from billing_items where id = ?', [$itemId]);
        if (! $item instanceof stdClass || ! is_numeric($item->plan_id)) {
            throw new LogicException('A plan subscription\'s item names the plan it puts the website on.');
        }
        $custom = Cast::bool($item->is_composition);
        if (! $custom && (count($lines) !== 1 || Cast::int($lines[0]->item_id) !== $itemId)) {
            throw new LogicException('A ready plan renews on one line, the plan itself.');
        }
        $priceId = $custom ? null : Cast::int($lines[0]->price_id);
        $start = CarbonImmutable::parse(Cast::string($row->current_period_start));
        $end = CarbonImmutable::parse(Cast::string($row->current_period_end));
        $nextEnd = self::nextEnd($start, $end, $cycle === 'yearly' ? 12 : 1);

        $moved = DB::update(<<<'SQL'
            update subscriptions
            set item_id = ?, price_id = ?, cycle = ?, next_item_id = null, next_cycle = null, status = 'active',
                ends_unpaid_at = null, ending_reminded_at = null, current_period_start = current_period_end, current_period_end = ?::timestamptz, updated_at = now()
            where id = ? and current_period_end = ?::timestamptz and status in ('active', 'past_due')
            SQL, [$itemId, $priceId, $cycle, $nextEnd->format('Y-m-d H:i:s.uP'), $subscriptionId, Cast::string($row->current_period_end)]);
        if ($moved !== 1) {
            throw new LogicException('A running plan held for update moves to its next period by this update.');
        }

        // the set that held this period and the one waiting for the next give way; on the custom plan a
        // renewal set takes over from the one due (the next set when there was one), holding what was paid
        $locks->sets();
        $retired = DB::select("select id, state from subscription_item_sets where subscription_id = ? and state in ('next', 'current') order by id", [$subscriptionId]);
        DB::update("update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state in ('next', 'current')", [$subscriptionId]);
        $due = null;
        foreach ($retired as $set) {
            if ($set instanceof stdClass && ($due === null || $set->state === 'next')) {
                $due = $set;
            }
        }
        $setId = null;
        if ($custom) {
            if ($due === null) {
                throw new LogicException('A custom plan renews over the set that held it.');
            }
            $ai = json_decode(Cast::string(DB::scalar("select coalesce(composition->'ai', '{}')::text from billing_checkouts where id = ?", [Cast::int($checkout->id)])), true);
            $ai = is_array($ai) ? $ai : [];
            $set = DB::selectOne(<<<'SQL'
                insert into subscription_item_sets (subscription_id, state, reason, replaces_set_id, ai_words, ai_images, current_from)
                values (?, 'current', 'renewal', ?, ?, ?, now())
                returning id
                SQL, [$subscriptionId, Cast::int($due->id), Cast::int($ai['words'] ?? 0), Cast::int($ai['images'] ?? 0)]);
            $setId = Cast::int(is_object($set) ? ($set->id ?? null) : null);
            DB::table('subscription_items')->insert(array_map(static fn (stdClass $l): array => [
                'subscription_id' => $subscriptionId, 'set_id' => $setId, 'feature_item_id' => Cast::int($l->item_id), 'qty' => Cast::int($l->quantity),
                'price_id' => Cast::int($l->price_id), 'unit_price_vnd' => Cast::int($l->unit_price_vnd), 'discount_vnd' => Cast::int($l->discount_vnd),
                'tier_saving_vnd' => Cast::int($l->tier_saving_vnd), 'net_vnd' => Cast::int($l->net_vnd), 'tax_code' => Cast::string($l->tax_code),
                'vat_rate_bp' => Cast::int($l->vat_rate_bp),
            ], $lines));
        }
        // the sets checked now, not at the commit
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $locks->site($siteId);
        $this->plans->handle($siteId, (int) $item->plan_id, self::RENEW_REASON);
        $running = clone $subscription;
        $running->item_id = $itemId;
        $running->price_id = $priceId;
        $running->status = 'active';
        $kept = $this->composition->applyInTenancy($locks, $running)['kept'];

        Catalog::audit(null, 'billing.subscription.renewed', [
            'subscription' => Cast::string($subscription->ulid), 'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code),
            'was' => Cast::string($row->status), 'from' => Cast::string($row->current_period_end), 'to' => $nextEnd->toIso8601ZuluString('microsecond'),
            'from_item' => Cast::int($row->item_id), 'to_item' => $itemId, 'to_price' => $priceId, 'cycle' => $cycle,
            'sets_retired' => array_map(static fn (mixed $s): int => Cast::int(is_object($s) ? ($s->id ?? null) : null), $retired), 'set' => $setId,
            'values_kept' => $kept,
        ]);
    }

    /**
     * Stopped at its period end, or (with $promised, the day it was promised, and $toldAt, when the mail that
     * gave the notice of that day was queued) ended unpaid after that day: the subscription cancelled, or expired, with what still waits on it, the website back on its customer's
     * plan. The references of the checkouts cancelled, for the gateway after the commit.
     *
     * @return list<string>
     */
    private function end(BillingLocks $locks, stdClass $subscription, ?string $promised = null, ?string $toldAt = null): array
    {
        $subscriptionId = Cast::int($subscription->id);
        $siteId = Cast::int($subscription->site_id);
        $status = $promised === null ? 'cancelled' : 'expired';
        $locks->counted($subscriptionId);
        $dropped = [];
        foreach ($locks->waitingCheckoutsOf($subscriptionId) as $checkout) {
            CheckoutCancellation::cancel($locks, null, $checkout, null, 'billing.checkout.cancelled');
            $dropped[] = Cast::string($checkout->ulid);
        }
        $ended = DB::update(<<<'SQL'
            update subscriptions set status = ?, ends_unpaid_at = null, ending_reminded_at = null, updated_at = now()
            where id = ? and status in ('active', 'past_due')
            SQL, [$status, $subscriptionId]);
        if ($ended !== 1) {
            throw new LogicException('A running plan held for update ends by this update.');
        }
        $locks->sets();
        $retired = DB::update("update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state <> 'retired'", [$subscriptionId]);
        // the sets checked now, not at the commit
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $stopped = clone $subscription;
        $stopped->status = $status;
        // back on the customer's plan (past its limit: on the free one) without what the plan gave; on the free
        // trial only as TrialSiteGuard allows, paused otherwise: one paid period never buys a second trial,
        // nor a place past the limit
        $trial = $this->guard->fallBack($locks, $siteId, ['subscription' => Cast::string($subscription->ulid)], function (bool $pastLimit) use ($locks, $siteId, $stopped, $promised): void {
            $reason = $promised === null ? self::END_REASON : self::EXPIRE_REASON;
            $pastLimit ? $this->plans->toFreePlan($siteId, $reason) : $this->plans->backToCustomer($siteId, $reason);
            $this->composition->applyInTenancy($locks, $stopped);
        });

        Catalog::audit(null, $promised === null ? 'billing.subscription.ended' : 'billing.subscription.expired_unpaid', [
            'subscription' => Cast::string($subscription->ulid), 'site' => $siteId, 'checkouts_cancelled' => $dropped, 'sets_retired' => $retired,
            'trial' => $trial['trial'] ?? null, 'claim' => $trial['claim'] ?? null,
            ...($promised === null ? [] : ['promised' => $promised, 'told_at' => $toldAt]),
        ]);

        return $dropped;
    }
}
