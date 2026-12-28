<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\RenewalCheckouts;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use stdClass;
use Throwable;

/**
 * A website's running plan set to stop when its paid period ends («Huỷ gia hạn»), or set to go on again:
 * the customer (who may pay for the website: CustomerBilling `pay`) or staff (platform.billing.manage),
 * never in a support session. The customer: an active plan only, and not set to stop while its commitment
 * runs past this period (committed), as SchedulePlanChange refuses a smaller plan: the commitment holds
 * whatever the plan pays now, a move up at full price included. Staff: whatever the commitment, and a past due plan too (its period
 * over and unpaid), set to stop only, which the next period roll ends (RollPeriod) without waiting for the
 * day the plan would end unpaid: a day promised is taken back in the same UPDATE. Setting a past due plan to
 * go on is refused (plan_past_due): it goes on only once the renewal for the period it owes is paid.
 *
 * Stopping cancels, in the same transaction, the plan's renewal orders still waiting (open, or expired and
 * payable late): they price a period that will not come, and only cancelling releases the prices they
 * hold. Refused once the next period is paid (renewal_paid). Nothing else moves now: the website keeps its
 * plan and what it gives until the period ends, and a plan change paid now still applies. The period roll
 * that ends it (RollPeriod) puts the website back on its customer's plan, a trial only as TrialSiteGuard
 * allows. Going on again
 * opens nothing: the next renewal pass does. One Audit line per change; asking for what is set already
 * writes nothing.
 *
 * Locks: the website's plan subscription, then its checkouts (BillingLocks' order).
 */
final readonly class CancelSubscription
{
    public function __construct(
        private BillingAccess $access,
        private SupportSession $support,
        private Tenancy $tenancy,
        private BillingGateway $gateway,
    ) {}

    /**
     * @param  bool  $stop  true: stop at the period end; false: go on renewing
     * @return bool whether this call changed it
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused site_not_found · plan_not_running · plan_past_due · committed · renewal_paid
     */
    public function atPeriodEnd(User $actor, string $siteUlid, bool $stop = true): bool
    {
        [$siteId, $staff] = $this->authorizedSite($actor, $siteUlid);

        /** @var list<string>|null $dropped */
        $dropped = BillingLocks::run(static function (BillingLocks $locks) use ($actor, $siteId, $stop, $staff): ?array {
            $sub = $locks->sitePlanSubscription($siteId);
            if ($sub === null || ! ($sub->status === 'active' || ($staff && $sub->status === 'past_due'))) {
                throw new CheckoutRefused(CheckoutRefused::PLAN_NOT_RUNNING);
            }
            if ($sub->status === 'past_due' && ! $stop) {
                throw new CheckoutRefused(CheckoutRefused::PLAN_PAST_DUE);
            }
            $id = Cast::int($sub->id);
            $row = DB::table('subscriptions')->where('id', $id)
                ->selectRaw('cancel_at_period_end, coalesce(commitment_ends_at > current_period_end, false) as committed')->first();
            if (! $row instanceof stdClass) {
                throw new LogicException('A subscription held for update is read again.');
            }
            if (Cast::bool($row->cancel_at_period_end) === $stop) {
                return null;
            }
            if ($stop && ! $staff && Cast::bool($row->committed)) {
                throw new CheckoutRefused(CheckoutRefused::COMMITTED);
            }
            $locks->counted($id);
            $dropped = $stop ? RenewalCheckouts::drop($locks, $actor, $id, 'billing.checkout.cancelled') : [];
            // a day promised to a past due plan goes with it: the next roll ends it as stopped, not as unpaid
            DB::update('update subscriptions set cancel_at_period_end = ?, ends_unpaid_at = null, ending_reminded_at = null, updated_at = now() where id = ?', [$stop, $id]);
            Catalog::audit($actor, 'billing.subscription.cancel_at_period_end', [
                'subscription' => Cast::string($sub->ulid), 'site' => $siteId, 'stop' => $stop, 'checkouts_cancelled' => $dropped,
            ]);
            // the sets checked now, not at the commit
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

            return $dropped;
        });
        foreach ($dropped ?? [] as $ulid) {
            try {
                $this->gateway->cancelCheckout($ulid);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $dropped !== null;
    }

    /**
     * The website's id, once $actor may change its plan: staff, or someone who may pay for it; and whether
     * $actor acts as staff.
     *
     * @return array{0: int, 1: bool}
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused site_not_found (staff only: a customer is told nothing of another website)
     */
    private function authorizedSite(User $actor, string $siteUlid): array
    {
        $this->support->forbid();
        $staff = $this->access->allows($actor);
        $row = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('s.ulid', $siteUlid)->whereNull('s.deleted_at')->whereNull('t.deleted_at')->first(['s.id']);
        if (! $row instanceof stdClass) {
            throw $staff ? new CheckoutRefused(CheckoutRefused::SITE_NOT_FOUND) : new AuthorizationException;
        }
        $siteId = Cast::int($row->id);
        if (! $staff && ! $this->tenancy->enter($siteId, static fn (): bool => Gate::forUser($actor)->allows('pay', CustomerBilling::class))) {
            throw new AuthorizationException;
        }

        return [$siteId, $staff];
    }
}
