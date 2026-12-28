<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * What the platform ends on its own when its time is over (billing:expire). Re-run safe: each row is
 * read again under its locks and written only while it is still due; one transaction per row, so a row
 * that fails leaves the others done.
 *
 *  - checkouts(): an open checkout whose time to pay is over (expires_at) becomes `expired`. It keeps the
 *    prices its lines hold and can still be paid by a late transfer (ConfirmPayment): only cancelling
 *    releases its prices. The subscription is locked before it, as every writer takes them.
 *  - changeCheckouts(): a plan change's checkout (upgrade, add-on) whose time to pay ended LATE_DAYS days
 *    ago or more is cancelled, which releases the prices it held and retires the custom plan's set it
 *    staged. Money received after its time to pay could not pay it anyway (its days were counted from then:
 *    that transfer waits for staff); the days of grace are how long staff have to confirm a transfer the
 *    bank received in time (ConfirmPayment reads the bank's received time, not the confirm clock): it still
 *    applies while the plan is what the change was priced from. A renewal is opened beside it meanwhile
 *    (OpenRenewal leaves a change in its days of grace to this pass, inGrace()), so whichever is paid first
 *    wins: the change paid in time cancels the renewal still waiting (ApplyPaidCheckout; the next pass opens
 *    it again at the new plan's price), and once the renewal is paid the change's money waits for staff
 *    (ConfirmPayment). The customer's own new change replaces it at once (ChangeSitePlan). Confirmed after
 *    the cancellation, it waits for staff (a transfer item).
 *    An order of services that used a promotion is cancelled the same way, once its late days ended, in Vietnam,
 *    CONFIRM_DAYS days ago or more: a transfer the bank received on the last of them still pays it at its price
 *    while staff confirm it, and then its use and its money go back to the promotion. An order of services without one waits, as before, until it is paid or staff cancel it.
 *  - pendingSubscriptions(): a website's first plan never paid: a `pending` subscription made PENDING_DAYS
 *    days ago or more, all of whose checkouts (open or expired) had their late days end, in Vietnam, CONFIRM_DAYS
 *    days ago or more (PaymentDesk::lateUntil, the day everyone is told), becomes `expired`: a transfer the
 *    bank received on that last day and staff confirm within those days still starts the plan (one received
 *    later does not: ConfirmPayment). Whatever its checkouts, one made PENDING_MAX_DAYS days
 *    ago or more expires too: ordering again points the same subscription at a new checkout, and a website
 *    waiting for its first payment is not counted toward the customer's website limit (SiteLimit), so
 *    without this bound an order renewed every few days would keep it out of the limit for good. In the
 *    same transaction its checkouts still waiting (open, past their time or not, or expired) are
 *    cancelled, which releases the prices they held, and the custom plan's set it held is retired. The
 *    website stays on the plan it had, its data untouched. When that is the free plan it is a trial again
 *    only under TrialSiteGuard::fallBack() (in the same transaction, the customer's row locked after the
 *    subscription and the counters, as a payment's SetSitePlan takes them): while the customer's other open
 *    trial websites leave room under `sites.max` and its owner's trial claim is free (then recorded for it)
 *    or the customer's; otherwise it is paused (billing.site.paused_unpaid), never a second trial. What was
 *    judged goes in the expiry's audit line (trial, claim). A transfer that comes later still waits for
 *    staff (a transfer item), a transfer for a checkout cut short by the bound included.
 *
 * A row that fails is reported and named to the caller, and the pass goes on with the next one (each
 * method's $failed). Each change writes one Audit line naming `system`; the gateway is told of each
 * cancelled checkout after the commit.
 */
final readonly class ExpireBilling
{
    /** How many days a website's first plan waits to be paid before it expires. */
    public const int PENDING_DAYS = 7;

    /**
     * How many days a website's first plan may wait for its payment at most, however often it is ordered
     * again: twice one order's whole life (OpenCheckout::OPEN_DAYS to pay + LATE_DAYS for a late transfer),
     * so a customer may order again once, and no website stays out of the limit longer. The last CONFIRM_DAYS
     * of them take no money (FirstPayment::takenUntil): staff confirm what came before. The last new order is
     * taken ORDER_HOURS before those begin.
     */
    public const int PENDING_MAX_DAYS = 2 * (OpenCheckout::OPEN_DAYS + self::LATE_DAYS);

    /**
     * How many days after a checkout's time to pay ended the bank may still receive its money (an order of
     * services, a first plan's: which the platform cancels, with its subscription, CONFIRM_DAYS later), and
     * after how many a plan change's is cancelled. An unpaid renewal's plan is kept as long
     * after the day its customer was told (RollPeriod::STAFF_DAYS).
     */
    public const int LATE_DAYS = 7;

    /**
     * How many days more a first plan, or an order of services that holds a promotion's use, waits after its late
     * days (PaymentDesk::lateUntil), for staff to confirm a transfer that came on the last of them, a weekend
     * included. Within PENDING_MAX_DAYS.
     */
    public const int CONFIRM_DAYS = 3;

    /**
     * The least time to pay a new order of a first plan is opened with, in hours: with less left before its plan
     * takes no money any more, none is opened (FirstPayment::orderAgainAfter). One open already is not cut short.
     */
    public const int ORDER_HOURS = 24;

    /**
     * The checkouts changeCheckouts() ends, once their time to pay ended LATE_DAYS days ago: a plan change's, and
     * an order of services that holds a promotion's use, this one only when its late days ended, in Vietnam,
     * CONFIRM_DAYS days ago or more (PaymentDesk::lateUntil), as a first plan's.
     */
    private const string ENDS_UNPAID = "(purpose in ('upgrade', 'addon') or (purpose = 'service'
        and expires_at < (date_trunc('day', now() at time zone '".SiteTime::DEFAULT_ZONE."') - make_interval(days => "
        .(self::LATE_DAYS + self::CONFIRM_DAYS).")) at time zone '".SiteTime::DEFAULT_ZONE."'
        and exists (select 1 from billing_promotion_redemptions r where r.checkout_id = billing_checkouts.id)))";

    /** How many rows are read at a time. */
    public const int PAGE = 200;

    public function __construct(private BillingGateway $gateway, private TrialSiteGuard $guard) {}

    /**
     * @param  (Closure(string, int, Throwable): void)|null  $failed  told of a row that failed (what, id, why) once it is
     *                                                                reported, the pass going on with the next row; null: thrown
     * @return int how many checkouts became expired
     */
    public function checkouts(int $page = self::PAGE, ?Closure $failed = null): int
    {
        $after = ['1970-01-01 00:00:00+00', 0];
        $expired = 0;
        do {
            // along the open checkouts' expiry index (expires_at, id)
            $rows = DB::select(<<<'SQL'
                select id, subscription_id, expires_at from billing_checkouts
                where status = 'open' and expires_at <= now() and (expires_at, id) > (?::timestamptz, ?)
                order by expires_at, id
                limit ?
                SQL, [...$after, $page]);
            foreach ($rows as $row) {
                if (! $row instanceof stdClass) {
                    continue;
                }
                $after = [Cast::string($row->expires_at), Cast::int($row->id)];
                $expired += self::row($failed, 'checkout', Cast::int($row->id), static fn (): int => BillingLocks::run(static function (BillingLocks $locks) use ($row): int {
                    if ($row->subscription_id !== null) {
                        $locks->subscription(Cast::int($row->subscription_id));
                    }
                    $checkout = $locks->checkout(Cast::int($row->id));

                    return $checkout !== null && self::expire($checkout) ? 1 : 0;
                })) ?? 0;
            }
        } while (count($rows) === $page);

        return $expired;
    }

    /**
     * @param  (Closure(string, int, Throwable): void)|null  $failed  as checkouts()
     * @return int how many plan change checkouts, and orders of services that used a promotion, were cancelled
     */
    public function changeCheckouts(int $page = self::PAGE, ?Closure $failed = null): int
    {
        $after = ['1970-01-01 00:00:00+00', 0];
        $cancelled = 0;
        do {
            $rows = DB::select(sprintf(<<<'SQL'
                select id, subscription_id, expires_at from billing_checkouts
                where %s and status in ('open', 'expired')
                    and expires_at < now() - make_interval(days => ?) and (expires_at, id) > (?::timestamptz, ?)
                order by expires_at, id
                limit ?
                SQL, self::ENDS_UNPAID), [self::LATE_DAYS, ...$after, $page]);
            foreach ($rows as $row) {
                if (! $row instanceof stdClass) {
                    continue;
                }
                $after = [Cast::string($row->expires_at), Cast::int($row->id)];
                $ulid = self::row($failed, 'checkout', Cast::int($row->id), static fn (): ?string => BillingLocks::run(static function (BillingLocks $locks) use ($row): ?string {
                    $sub = $row->subscription_id === null ? null : $locks->subscription(Cast::int($row->subscription_id));
                    $checkout = $locks->checkout(Cast::int($row->id));
                    // read again under the locks: paid or cancelled meanwhile → nothing
                    $due = $checkout !== null && DB::table('billing_checkouts')->where('id', Cast::int($row->id))
                        ->whereRaw(self::ENDS_UNPAID)->whereIn('status', ['open', 'expired'])
                        ->whereRaw('expires_at < now() - make_interval(days => ?)', [self::LATE_DAYS])->exists();
                    if (! $due) {
                        return null;
                    }
                    CheckoutCancellation::cancel($locks, null, $checkout, $sub, 'billing.checkout.cancelled');
                    // the staged set checked now, not at the commit
                    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

                    return Cast::string($checkout->ulid);
                }));
                if ($ulid === null) {
                    continue;
                }
                $cancelled++;
                $this->tell([$ulid]);
            }
        } while (count($rows) === $page);

        return $cancelled;
    }

    /**
     * @param  (Closure(string, int, Throwable): void)|null  $failed  as checkouts()
     * @return int how many pending subscriptions became expired
     */
    public function pendingSubscriptions(int $page = self::PAGE, ?Closure $failed = null): int
    {
        $after = 0;
        $expired = 0;
        $guard = $this->guard;
        do {
            $ids = array_map(static fn (mixed $id): int => Cast::int($id), DB::table('subscriptions as s')
                ->where('s.id', '>', $after)->tap(self::stale(...))->orderBy('s.id')->limit($page)->pluck('s.id')->all());
            foreach ($ids as $id) {
                $after = $id;
                $cancelled = self::row($failed, 'subscription', $id, static fn (): ?array => BillingLocks::run(static function (BillingLocks $locks) use ($id, $guard): ?array {
                    $sub = $locks->subscription($id);
                    if ($sub === null || ! DB::table('subscriptions as s')->where('s.id', $id)->tap(self::stale(...))->exists()) {
                        return null;
                    }
                    $locks->counted($id);
                    $waiting = $locks->waitingCheckoutsOf($id);
                    $ulids = [];
                    foreach ($waiting as $checkout) {
                        CheckoutCancellation::cancel($locks, null, $checkout, null, 'billing.checkout.cancelled');
                        $ulids[] = Cast::string($checkout->ulid);
                    }
                    DB::update("update subscriptions set status = 'expired', updated_at = now() where id = ? and status = 'pending'", [$id]);
                    $locks->sets();
                    $retired = DB::update(
                        "update subscription_item_sets set state = 'retired', updated_at = now() where subscription_id = ? and state <> 'retired'",
                        [$id],
                    );
                    // the website falls back onto the plan it had: a trial only while the customer has room for
                    // one and its owner's trial is free or the customer's, else it is paused (TrialSiteGuard)
                    $trial = $sub->kind === 'plan' && $sub->site_id !== null
                        ? $guard->fallBack($locks, Cast::int($sub->site_id), ['subscription' => Cast::string($sub->ulid)])
                        : null;
                    Catalog::audit(null, 'billing.subscription.expired', [
                        'subscription' => Cast::string($sub->ulid), 'site' => $sub->site_id === null ? null : Cast::int($sub->site_id),
                        'checkouts_cancelled' => $ulids, 'sets_retired' => $retired,
                        'trial' => $trial['trial'] ?? null, 'claim' => $trial['claim'] ?? null,
                    ]);
                    // the sets checked now, not at the commit
                    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

                    return $ulids;
                }));
                if ($cancelled === null) {
                    continue;
                }
                $expired++;
                $this->tell($cancelled);
            }
        } while (count($ids) === $page);

        return $expired;
    }

    /**
     * One row's transaction: with $failed, a failure is reported and told to it, and the pass goes on (null);
     * without, it is thrown.
     *
     * @template T
     *
     * @param  (Closure(string, int, Throwable): void)|null  $failed
     * @param  Closure(): T  $work
     * @return T|null
     */
    private static function row(?Closure $failed, string $what, int $id, Closure $work): mixed
    {
        if ($failed === null) {
            return $work();
        }
        try {
            return $work();
        } catch (Throwable $e) {
            report($e);
            $failed($what, $id, $e);

            return null;
        }
    }

    /**
     * Tells the gateway, after the commit, of the checkouts cancelled; the cancellation stands whatever it answers.
     *
     * @param  list<string>  $ulids
     */
    private function tell(array $ulids): void
    {
        foreach ($ulids as $ulid) {
            try {
                $this->gateway->cancelCheckout($ulid);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Which of $waiting (BillingLocks::waitingCheckoutsOf, read under the locks) are plan changes whose time to
     * pay is over by LATE_DAYS days or less: changeCheckouts() has not cancelled them, and a transfer the bank
     * received in time may still apply them. A renewal opened beside one leaves it as it is (OpenRenewal).
     *
     * @param  list<stdClass>  $waiting
     * @return list<int>
     */
    public static function inGrace(array $waiting): array
    {
        if ($waiting === []) {
            return [];
        }

        return array_values(array_map(static fn (mixed $id): int => Cast::int($id), DB::table('billing_checkouts')
            ->whereIn('id', array_map(static fn (stdClass $c): int => Cast::int($c->id), $waiting))
            ->whereIn('purpose', ['upgrade', 'addon'])->whereIn('status', ['open', 'expired'])
            ->whereRaw('expires_at <= now() and expires_at >= now() - make_interval(days => ?)', [self::LATE_DAYS])
            ->pluck('id')->all()));
    }

    /**
     * Inside a BillingLocks transaction holding checkout $checkout (id, ulid, code, purpose, amount_vnd) FOR
     * UPDATE, and its subscription before it: open → expired once its time to pay is over by the clock (now()
     * is the transaction's start, never after the clock), with one Audit line naming `system`. Whether it moved.
     */
    public static function expire(stdClass $checkout): bool
    {
        $done = DB::update(
            "update billing_checkouts set status = 'expired', updated_at = now() where id = ? and status = 'open' and expires_at <= now()",
            [Cast::int($checkout->id)],
        );
        if ($done === 1) {
            Catalog::audit(null, 'billing.checkout.expired', [
                'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code),
                'purpose' => Cast::string($checkout->purpose), 'amount_vnd' => Cast::int($checkout->amount_vnd),
            ]);
        }

        return $done === 1;
    }

    /**
     * Pending for PENDING_DAYS days or more, with no checkout (open or expired) whose time to pay has not
     * ended, whose late days still run, to the end of the last one in Vietnam (PaymentDesk::lateUntil), or ended
     * less than CONFIRM_DAYS days ago; or pending for PENDING_MAX_DAYS days or more, whatever its
     * checkouts ($q reads `subscriptions as s`).
     */
    private static function stale(Builder $q): void
    {
        $q->where('s.status', 'pending')
            ->whereRaw('s.created_at <= now() - make_interval(days => ?)', [self::PENDING_DAYS])
            ->where(static fn (Builder $due) => $due
                ->whereRaw('s.created_at <= now() - make_interval(days => ?)', [self::PENDING_MAX_DAYS])
                ->orWhereNotExists(static fn (Builder $c) => $c->from('billing_checkouts as c')->whereColumn('c.subscription_id', 's.id')
                    ->whereIn('c.status', ['open', 'expired'])->whereRaw('c.expires_at >= (date_trunc(\'day\', now() at time zone ?) - make_interval(days => ?)) at time zone ?', [SiteTime::DEFAULT_ZONE, self::LATE_DAYS + self::CONFIRM_DAYS, SiteTime::DEFAULT_ZONE])));
    }
}
