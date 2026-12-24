<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Identity\Models\User;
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
 * Where the payment of the current website's first plan stands, read from its newest order of a first plan
 * (billing_checkouts, purpose `new`; renewals, plan changes and services are not looked at):
 *
 *  - state() is for any member of the website, so it carries no figure and no hint of one: no amount, order
 *    code, ulid, date or count. An order due today or tomorrow is Waiting there, as on any day before. Once
 *    the money is received it also gives a mark of the order, for the caller to remember whom it told: a
 *    keyed hash, always the same for one order, that says nothing about it;
 *  - figures() tells the days and adds the order itself, for a member holding `billing.manage`
 *    (CustomerBillingPolicy). It answers the state and the same mark too, so a page asks one of the two.
 *
 * Both run one query, made for every admin page: the website by its key, then its orders newest first along
 * billing_checkouts_site_index, stopping at the first one of a first plan. The tables have no row-level
 * security: the order is held to the current website AND to that website's customer, neither of them named by
 * the caller. It runs in a savepoint: a failure, a deadlock included, is reported, answers None and leaves the
 * page's transaction usable; one that took that transaction down with it (the connection lost) is thrown on.
 * With no current website the answer is None.
 *
 * An unpaid order is Late, not over, while a transfer sent now still starts its plan (lateUntil()). Nothing is
 * told after that, while staff confirm what came in time: ExpireBilling gives them their days, then ends the subscription and leaves the website on the free plan, or paused (TrialSiteGuard). The
 * time to pay told here and in CustomerBilling (payment(), orders(), order()) is deadline().
 */
final readonly class FirstPayment
{
    /**
     * @return array{state: FirstPaymentState, received: string|null} state: never DueToday or DueTomorrow;
     *                                                                received: the paid order's mark, only
     *                                                                while the state is Received
     */
    public function state(): array
    {
        $told = self::told($this->newest());
        if (in_array($told['state'], [FirstPaymentState::DueToday, FirstPaymentState::DueTomorrow], true)) {
            $told['state'] = FirstPaymentState::Waiting;
        }

        return $told;
    }

    /**
     * The state, its days included, with the order it speaks of; no order when there is nothing to pay and
     * nothing paid. expires_at is deadline(); period_end is until when the plan is paid, once the money is
     * received. Times are UTC, as CustomerBilling's.
     *
     * @return array{state: FirstPaymentState, received: string|null, order: array{ulid: string, code: string, amount_vnd: int, expires_at: CarbonImmutable, period_end: CarbonImmutable|null}|null}
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function figures(User $actor): array
    {
        if (! app(CurrentSite::class)->hasId()) {
            throw new AuthorizationException;
        }
        Gate::forUser($actor)->authorize('view', CustomerBilling::class);

        $row = $this->newest();
        $told = self::told($row);
        $shown = $row !== null && ! in_array($told['state'], [FirstPaymentState::None, FirstPaymentState::BackOnTrial, FirstPaymentState::Paused], true);

        return [...$told, 'order' => $shown ? [
            'ulid' => Cast::string($row->ulid),
            'code' => Cast::string($row->code),
            'amount_vnd' => Cast::int($row->amount_vnd),
            'expires_at' => self::deadline($row->expires_at, $row->plan_made),
            'period_end' => $told['state'] === FirstPaymentState::Received ? CarbonImmutable::parse(Cast::string($row->period_end)) : null,
        ] : null];
    }

    /**
     * Until when a first plan's order is to be paid: its own time to pay ($expiresAt), and never past the
     * moment ExpireBilling may end its subscription ($planMade, when that was made) and cancel the order with
     * it, however late the plan was ordered again. Both as the database writes them.
     */
    public static function deadline(mixed $expiresAt, mixed $planMade): CarbonImmutable
    {
        return CarbonImmutable::parse(Cast::string($expiresAt))->min(self::givenUp($planMade));
    }

    /** Until when, by the bank's time, a late transfer still pays a first plan's order: its late days, and never past that same moment. */
    public static function lateUntil(mixed $expiresAt, mixed $planMade): CarbonImmutable
    {
        return PaymentDesk::lateUntil($expiresAt)->min(self::givenUp($planMade));
    }

    private static function givenUp(mixed $planMade): CarbonImmutable
    {
        return CarbonImmutable::parse(Cast::string($planMade))->addDays(ExpireBilling::PENDING_MAX_DAYS);
    }

    private function newest(): ?stdClass
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            return null;
        }
        $siteId = $current->id();

        $level = DB::transactionLevel();
        try {
            $row = DB::transaction(static fn (): mixed => DB::selectOne(
                'select c.ulid, c.code, c.amount_vnd, c.status, c.expires_at, sub.status as plan_status, sub.created_at as plan_made, sub.current_period_end as period_end,'
                .' coalesce(sub.current_period_start <= c.applied_at, false) as first_period, s.status as site_status, '.TrialRules::ON_FREE_PLAN.' as free'
                .' from sites s'
                .' join billing_checkouts c on c.site_id = s.id and c.tenant_id = s.tenant_id'
                .' join subscriptions sub on sub.id = c.subscription_id and sub.site_id = c.site_id and sub.tenant_id = c.tenant_id'
                ." where s.id = ? and c.site_id = ? and s.deleted_at is null and c.purpose = 'new'"
                .' order by c.created_at desc, c.id desc limit 1',
                [$siteId, $siteId],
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

    /** @return array{state: FirstPaymentState, received: string|null} */
    private static function told(?stdClass $row): array
    {
        $state = $row === null ? FirstPaymentState::None : self::of($row);

        return ['state' => $state, 'received' => $row !== null && $state === FirstPaymentState::Received ? self::mark(Cast::string($row->ulid)) : null];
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
            'paid' => $row->plan_status === 'active' && (bool) $row->first_period ? FirstPaymentState::Received : FirstPaymentState::None,
            // its subscription ran out of time (a subscription staff cancelled is `cancelled`); a website given
            // another plan since then has nothing left to be told
            'cancelled' => match ($row->plan_status === 'expired' && (bool) $row->free ? $row->site_status : null) {
                'active' => FirstPaymentState::BackOnTrial,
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
