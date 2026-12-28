<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PDOException;
use stdClass;

/**
 * Where the payment of the current website's plan stands, read from its newest order of a first plan
 * (billing_checkouts, purpose `new`) or paid change of plan (`upgrade`, `addon`: one is told only once its
 * money is received). Renewals and services are not looked at, nor a change of plan still to be paid: what is
 * said of a waiting first plan (the plan starts with the money, the website is on trial until then) is not
 * true of them. In three ways:
 *
 *  - state() is for any member of the website, so it carries no figure and no hint of one: no amount, order
 *    code, ulid, date or count. An order due today or tomorrow is Waiting there, as on any day before. Once
 *    the money is received, or the order has run out and the website is on trial again, it also gives a mark of
 *    the order, for the caller to remember whom it told: a keyed hash, always the same for one order, that says
 *    nothing about it;
 *  - figures() tells the days and adds the order itself, for a member holding `billing.manage`
 *    (CustomerBillingPolicy). It answers the state and the same mark too, so a page asks one of the two;
 *  - forPage() is what an admin page asks: figures() for a member holding the right, state() for any other
 *    and in a support session. It reads first and asks for the right only when there is something to tell.
 *
 * Each runs one query, made for every admin page: the website by its key, then its orders newest first along
 * billing_checkouts_site_index, stopping at the first one of a first plan. The tables have no row-level
 * security: the order is held to the current website AND to that website's customer, neither of them named by
 * the caller. It runs in a savepoint: a failure, a deadlock included, is reported, answers None and leaves the
 * page's transaction usable; one that took that transaction down with it (the connection lost) is thrown on.
 * With no current website the answer is None.
 *
 * An unpaid order is Late, not over, while a transfer sent now still starts its plan (lateUntil()). Nothing is
 * told after that, while staff confirm what came in time: ExpireBilling gives them their days, then ends the
 * subscription and leaves the website on the free plan, or paused (TrialSiteGuard). The time to pay told here
 * and in CustomerBilling (payment(), orders(), order()) is deadline(). Today and tomorrow are days of the
 * clock an order's time to pay is counted on, Vietnam's, as on the order's own page (OrderStanding).
 */
final readonly class FirstPayment
{
    public function __construct(private SupportSession $support) {}

    /**
     * @return array{state: FirstPaymentState, mark: string|null} state: never DueToday or DueTomorrow;
     *                                                            mark: the order's, only while the
     *                                                            state is Received or BackOnTrial
     */
    public function state(): array
    {
        return self::plain($this->newest());
    }

    /**
     * What a page tells $actor: figures() when they hold billing.manage and no support session runs, else
     * state() with no order. $seen is the mark of the order they have put away: nothing
     * more is told of it.
     *
     * @return array{state: FirstPaymentState, mark: string|null, order: array{ulid: string, code: string, amount_vnd: int, expires_at: CarbonImmutable, late_until: CarbonImmutable, period_end: CarbonImmutable|null, received_vnd: int|null, overpaid_vnd: int|null, plan: string|null, content: string|null, invoiced: bool, on_trial: bool, again_after: CarbonImmutable|null, ordering: bool}|null}
     */
    public function forPage(User $actor, ?string $seen = null): array
    {
        $row = $this->newest();
        $told = self::plain($row);
        if ($told['state'] === FirstPaymentState::None || ($seen !== null && $told['mark'] === $seen)) {
            return ['state' => FirstPaymentState::None, 'mark' => null, 'order' => null];
        }

        return $this->support->active() || ! Gate::forUser($actor)->allows('view', CustomerBilling::class)
            ? [...$told, 'order' => null]
            : self::withOrder($row);
    }

    /**
     * The state, its days included, with the order it speaks of; no order when there is nothing to say (None)
     * or the website is paused. In the order:
     *  - expires_at is deadline(), late_until lateUntil();
     *  - period_end (until when the plan is paid), received_vnd and plan (its name in the reader's language,
     *    null for a plan put together from features) once the money is received; overpaid_vnd is how much of
     *    it is over what was due, until staff have settled it;
     *  - content is what the transfer must say, null while no transfer can be told of (no receiving account
     *    set, or an order of another gateway);
     *  - invoiced: its e-invoice is asked for or made (none while staff wait for the buyer's details);
     *  - on_trial: the website is open on the free plan now;
     *  - again_after is orderAgainAfter(), null once the plan waits no more;
     *  - ordering: customers may place an order themselves now (CheckoutSwitch).
     * Times are UTC, as CustomerBilling's.
     *
     * @return array{state: FirstPaymentState, mark: string|null, order: array{ulid: string, code: string, amount_vnd: int, expires_at: CarbonImmutable, late_until: CarbonImmutable, period_end: CarbonImmutable|null, received_vnd: int|null, overpaid_vnd: int|null, plan: string|null, content: string|null, invoiced: bool, on_trial: bool, again_after: CarbonImmutable|null, ordering: bool}|null}
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function figures(User $actor): array
    {
        if (! app(CurrentSite::class)->hasId()) {
            throw new AuthorizationException;
        }
        Gate::forUser($actor)->authorize('view', CustomerBilling::class);

        return self::withOrder($this->newest());
    }

    /**
     * What figures() answers for $row; the caller has authorized its reader.
     *
     * @return array{state: FirstPaymentState, mark: string|null, order: array{ulid: string, code: string, amount_vnd: int, expires_at: CarbonImmutable, late_until: CarbonImmutable, period_end: CarbonImmutable|null, received_vnd: int|null, overpaid_vnd: int|null, plan: string|null, content: string|null, invoiced: bool, on_trial: bool, again_after: CarbonImmutable|null, ordering: bool}|null}
     */
    private static function withOrder(?stdClass $row): array
    {
        $told = self::told($row);
        if ($row === null || in_array($told['state'], [FirstPaymentState::None, FirstPaymentState::Paused], true)) {
            return [...$told, 'order' => null];
        }
        $paid = $told['state'] === FirstPaymentState::Received;
        $code = Cast::string($row->code);

        return [...$told, 'order' => [
            'ulid' => Cast::string($row->ulid),
            'code' => $code,
            'amount_vnd' => Cast::int($row->amount_vnd),
            'expires_at' => self::deadline($row->expires_at, $row->plan_made),
            'late_until' => self::lateUntil($row->expires_at, $row->plan_made),
            'period_end' => $paid ? CarbonImmutable::parse(Cast::string($row->period_end)) : null,
            'received_vnd' => $paid ? Cast::int($row->received_vnd) : null,
            'overpaid_vnd' => (bool) $row->overpaid ? Cast::int($row->received_vnd) - Cast::int($row->amount_vnd) : null,
            'plan' => $paid && ! (bool) $row->is_composition && is_string($row->plan_name) ? $row->plan_name : null,
            'content' => $row->gateway === SelfGateway::KEY ? TransferAccount::read($row->account)?->contentFor($code) : null,
            'invoiced' => (bool) $row->invoiced,
            'on_trial' => (bool) $row->free && $row->site_status === 'active',
            'again_after' => $row->plan_status === 'pending' ? self::orderAgainAfter($row->plan_made) : null,
            'ordering' => (bool) $row->ordering,
        ]];
    }

    /**
     * Until when a first plan's order is to be paid: its own time to pay ($expiresAt), and never past
     * takenUntil(), however late the plan was ordered again. Both as the database writes them.
     */
    public static function deadline(mixed $expiresAt, mixed $planMade): CarbonImmutable
    {
        return CarbonImmutable::parse(Cast::string($expiresAt))->min(self::takenUntil($planMade));
    }

    /** Until when, by the bank's time, a late transfer still pays a first plan's order: its late days, and never past that same moment. */
    public static function lateUntil(mixed $expiresAt, mixed $planMade): CarbonImmutable
    {
        return PaymentDesk::lateUntil($expiresAt)->min(self::takenUntil($planMade));
    }

    /**
     * The last moment, by the bank's time, a first plan made at $planMade takes money, whatever its orders say:
     * staff keep their ExpireBilling::CONFIRM_DAYS to confirm it before the plan is given up.
     */
    public static function takenUntil(mixed $planMade): CarbonImmutable
    {
        return self::givenUp($planMade)->subDays(ExpireBilling::CONFIRM_DAYS);
    }

    /** When ExpireBilling gives up a first plan never paid, made at $planMade, and cancels its orders with it. */
    public static function givenUp(mixed $planMade): CarbonImmutable
    {
        return CarbonImmutable::parse(Cast::string($planMade))->addDays(ExpireBilling::PENDING_MAX_DAYS);
    }

    /**
     * Null while a new order is taken for a first plan made at $planMade, as the database writes it:
     * ExpireBilling::ORDER_HOURS or more are left to pay it before takenUntil(). Else the moment by which that plan is
     * surely given up, so that one is taken again, at the latest: a plan whose orders all ran out early is given up
     * before. ExpireBilling runs every hour, so an hour after givenUp(), or after now when the pass is late. A person is
     * told «after» its day in Vietnam. Nothing of an order open already: that one is paid until its deadline().
     */
    public static function orderAgainAfter(mixed $planMade): ?CarbonImmutable
    {
        $now = CarbonImmutable::now();
        if ($now->lessThanOrEqualTo(self::takenUntil($planMade)->subHours(ExpireBilling::ORDER_HOURS))) {
            return null;
        }
        $after = self::givenUp($planMade)->addHour();

        return $after->greaterThan($now) ? $after : $now->addHour();
    }

    /** Whether a first plan's order, $status, still waits within its time to pay: it is to be paid, whatever orderAgainAfter() says. */
    public static function stillToPay(string $status, mixed $expiresAt, mixed $planMade): bool
    {
        return $status === 'open' && self::deadline($expiresAt, $planMade)->greaterThan(CarbonImmutable::now());
    }

    private function newest(): ?stdClass
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            return null;
        }
        $siteId = $current->id();

        $ordering = CheckoutSwitch::on();
        $level = DB::transactionLevel();
        try {
            $row = DB::transaction(static fn (): mixed => DB::selectOne(
                'select c.ulid, c.code, c.amount_vnd, c.received_vnd, c.status, c.gateway, c.expires_at, sub.status as plan_status, sub.created_at as plan_made, sub.current_period_end as period_end,'
                .' coalesce(sub.current_period_start <= c.applied_at, false) as first_period, s.status as site_status, '.TrialRules::ON_FREE_PLAN.' as free,'
                ." coalesce(c.attention = 'overpaid' and c.attention_resolved_at is null, false) as overpaid,"
                // money that came for a cancelled order, whatever staff did with it, unless it was another order's
                ." c.status = 'cancelled' and exists (select 1 from billing_attention_items a where a.checkout_id = c.id"
                ." and a.kind = 'transfer' and coalesce(a.resolution, '') not in ('moved', 'dismissed')) as money_came,"
                ." c.status = 'paid' and exists (select 1 from einvoices e where e.checkout_id = c.id) as invoiced,"
                ." i.is_composition, case when c.status = 'paid' then ".QuoteCatalog::LABEL_SQL.' end as plan_name,'
                .' exists ('.$ordering->toSql().') as ordering,'
                .' (select p.value from platform_settings p where p.group_name = ? and p.key = ?) as account'
                .' from sites s'
                .' join billing_checkouts c on c.site_id = s.id and c.tenant_id = s.tenant_id'
                .' join subscriptions sub on sub.id = c.subscription_id and sub.site_id = c.site_id and sub.tenant_id = c.tenant_id'
                .' left join billing_items i on i.id = sub.item_id'
                ." where s.id = ? and c.site_id = ? and s.deleted_at is null and (c.purpose = 'new' or (c.purpose in ('upgrade', 'addon') and c.status = 'paid'))"
                .' order by c.created_at desc, c.id desc limit 1',
                [app()->getLocale(), ...$ordering->getBindings(), CatalogSettings::GROUP, TransferAccount::KEY, $siteId, $siteId],
            ));
        } catch (PDOException $e) {   // QueryException and DeadlockException are PDOExceptions
            if (DB::transactionLevel() < $level) {
                throw $e;
            }
            report($e);

            return null;
        }

        return $row instanceof stdClass ? $row : null;
    }

    /** @return array{state: FirstPaymentState, mark: string|null} */
    private static function told(?stdClass $row): array
    {
        $state = $row === null ? FirstPaymentState::None : self::of($row);

        return ['state' => $state, 'mark' => $row !== null && in_array($state, [FirstPaymentState::Received, FirstPaymentState::BackOnTrial], true) ? self::mark(Cast::string($row->ulid)) : null];
    }

    /** @return array{state: FirstPaymentState, mark: string|null} what state() answers for $row */
    private static function plain(?stdClass $row): array
    {
        $told = self::told($row);
        if (in_array($told['state'], [FirstPaymentState::DueToday, FirstPaymentState::DueTomorrow], true)) {
            $told['state'] = FirstPaymentState::Waiting;
        }

        return $told;
    }

    /** What stands for the order $ulid where the order itself is not told. */
    private static function mark(string $ulid): string
    {
        return substr(hash_hmac('sha256', 'first-payment|'.$ulid, Cast::string(config('app.key'))), 0, 32);
    }

    private static function of(stdClass $row): FirstPaymentState
    {
        return match ($row->status) {
            'open', 'expired' => $row->plan_status === 'pending' ? self::due($row) : FirstPaymentState::None,
            // what is to be given back is told until it is settled, a later period included
            'paid' => $row->plan_status === 'active' && ((bool) $row->first_period || (bool) $row->overpaid) ? FirstPaymentState::Received : FirstPaymentState::None,
            // its subscription ran out of time (a subscription staff cancelled is `cancelled`); a website given
            // another plan since then has nothing left to be told, nor one whose money came after all
            'cancelled' => match ($row->plan_status === 'expired' && (bool) $row->free ? $row->site_status : null) {
                'active' => (bool) $row->money_came ? FirstPaymentState::None : FirstPaymentState::BackOnTrial,
                'paused' => FirstPaymentState::Paused,
                default => FirstPaymentState::None,
            },
            default => FirstPaymentState::None,
        };
    }

    private static function due(stdClass $row): FirstPaymentState
    {
        $now = CarbonImmutable::now(SiteTime::DEFAULT_ZONE);
        $deadline = self::deadline($row->expires_at, $row->plan_made)->setTimezone(SiteTime::DEFAULT_ZONE);

        return match (true) {
            $now->greaterThan(self::lateUntil($row->expires_at, $row->plan_made)) => FirstPaymentState::None,
            $row->status === 'expired', $deadline->lessThanOrEqualTo($now) => FirstPaymentState::Late,
            $deadline->toDateString() === $now->toDateString() => FirstPaymentState::DueToday,
            $deadline->toDateString() === $now->addDay()->toDateString() => FirstPaymentState::DueTomorrow,
            default => FirstPaymentState::Waiting,
        };
    }
}
