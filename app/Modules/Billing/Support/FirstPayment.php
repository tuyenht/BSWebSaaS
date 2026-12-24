<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use stdClass;

/**
 * Where the payment of the current website's first plan stands, read from its newest order of a first plan
 * (billing_checkouts, purpose `new`; renewals, plan changes and services are not looked at):
 *
 *  - state() is for any member of the website, so it carries no figure: no amount, order code, date or
 *    count. Once the money is received it also gives the order's ulid, for the caller to remember on the
 *    server whom it told; an ulid holds the time it was made, so it is never printed to a page;
 *  - figures() adds the order itself, for a member holding `billing.manage` (CustomerBillingPolicy). It
 *    answers the state too, so a page asks one of the two.
 *
 * Both run one query, made for every admin page: the website by its key, then its orders newest first along
 * billing_checkouts_site_index, stopping at the first one of a first plan. The tables have no row-level
 * security: the order is held to the current website AND to that website's customer, neither of them named by
 * the caller. It runs in a savepoint: a failure is reported, answers None and leaves the page's transaction
 * usable. With no current website the answer is None.
 *
 * An unpaid order is Late, not over, while its subscription waits: ExpireBilling gives a late transfer its
 * days, then ends the subscription and leaves the website on the free plan, or paused (TrialSiteGuard).
 */
final readonly class FirstPayment
{
    /**
     * @return array{state: FirstPaymentState, received: string|null} received: the paid order's ulid, only
     *                                                                while the state is Received
     */
    public function state(): array
    {
        return self::told($this->newest());
    }

    /**
     * The state with the order it speaks of; no order when there is nothing to pay and nothing paid. period_end
     * is until when the plan is paid, once the money is received. Times are UTC, as CustomerBilling's.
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
            'expires_at' => CarbonImmutable::parse(Cast::string($row->expires_at)),
            'period_end' => $told['state'] === FirstPaymentState::Received ? CarbonImmutable::parse(Cast::string($row->period_end)) : null,
        ] : null];
    }

    private function newest(): ?stdClass
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            return null;
        }
        $siteId = $current->id();

        try {
            $row = DB::transaction(static fn (): mixed => DB::selectOne(
                'select c.ulid, c.code, c.amount_vnd, c.status, c.expires_at, sub.status as plan_status, sub.current_period_end as period_end,'
                .' coalesce(sub.current_period_start <= c.applied_at, false) as first_period, s.status as site_status, '.TrialRules::ON_FREE_PLAN.' as free'
                .' from sites s'
                .' join billing_checkouts c on c.site_id = s.id and c.tenant_id = s.tenant_id'
                .' join subscriptions sub on sub.id = c.subscription_id and sub.site_id = c.site_id and sub.tenant_id = c.tenant_id'
                ." where s.id = ? and c.site_id = ? and s.deleted_at is null and c.purpose = 'new'"
                .' order by c.created_at desc, c.id desc limit 1',
                [$siteId, $siteId],
            ));
        } catch (QueryException $e) {
            report($e);

            return null;
        }

        return $row instanceof stdClass ? $row : null;
    }

    /** @return array{state: FirstPaymentState, received: string|null} */
    private static function told(?stdClass $row): array
    {
        $state = $row === null ? FirstPaymentState::None : self::of($row);

        return ['state' => $state, 'received' => $row !== null && $state === FirstPaymentState::Received ? Cast::string($row->ulid) : null];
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
        $deadline = CarbonImmutable::parse(Cast::string($row->expires_at))->setTimezone(SiteTime::DEFAULT_ZONE);

        return match (true) {
            $row->status === 'expired', $deadline->lessThanOrEqualTo($now) => FirstPaymentState::Late,
            $deadline->toDateString() === $now->toDateString() => FirstPaymentState::DueToday,
            $deadline->toDateString() === $now->addDay()->toDateString() => FirstPaymentState::DueTomorrow,
            default => FirstPaymentState::Waiting,
        };
    }
}
