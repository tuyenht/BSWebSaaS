<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\SiteReturnRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\ReturnableSites;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetSitePlan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Staff put a website that stands apart on the free plan (made to be paid for by itself, or left there when its
 * own plan ended) back on its customer's paid plan. Only a person does this, never a job. Staff only
 * (platform.billing.manage), never in a support session, with a reason (at most 500 characters) that the
 * customer's history row and the Audit line keep with the person.
 *
 * Which websites may go back, and the room the customer's plan must have, is ReturnableSites' to say, read
 * again under the locks; what it refuses is thrown (SiteReturnRefused). Pressing again changes nothing and says
 * so (already_back).
 *
 * One transaction, which takes and writes no billing row. Locks, in the order every plan writer takes them: the
 * customer's row (FOR NO KEY UPDATE, as TrialSiteGuard), then the website's (FOR UPDATE, as SetSitePlan). It
 * therefore runs one after the other with a change of the customer's plan (ChangeCustomerPlan: the customer FOR
 * UPDATE, then its websites), with another website put back, made or falling back (RollPeriod, ExpireBilling:
 * their billing rows first, then these two), and the last place is given once. An order being opened for the
 * website holds that website's row through its foreign key, so this waits for it and then sees it.
 *
 * SetSitePlan writes the plan and the history row, and opens a paused website again in the same transaction
 * (PausedSiteReopener, audited). One Audit line here, `billing.site.back_to_customer_plan`.
 */
final readonly class ReturnSiteToCustomerPlan
{
    public const string AUDIT = 'billing.site.back_to_customer_plan';

    public function __construct(
        private SupportSession $support,
        private BillingAccess $access,
        private ReturnableSites $sites,
        private SetSitePlan $plans,
    ) {}

    /**
     * @return bool whether the website was paused and is open again
     *
     * @throws AuthorizationException
     * @throws SiteReturnRefused
     */
    public function handle(User $actor, string $siteUlid, string $reason): bool
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        try {
            $reason = ConfirmPayment::note($reason);
        } catch (InvalidArgumentException) {
            $reason = null;
        }
        $reason ??= throw new SiteReturnRefused(SiteReturnRefused::REASON_REQUIRED);

        $site = DB::table('sites')->where('ulid', $siteUlid)->first(['id', 'tenant_id']);
        if (! $site instanceof stdClass) {
            throw new SiteReturnRefused(SiteReturnRefused::SITE_NOT_FOUND);
        }
        [$siteId, $customerId] = [Cast::int($site->id), Cast::int($site->tenant_id)];

        try {
            return BillingLocks::run(fn (BillingLocks $locks): bool => $this->putBack($locks, $actor, $siteId, $customerId, $reason));
        } catch (BillingRolledBack $e) {
            report($e);

            throw new SiteReturnRefused(SiteReturnRefused::NOT_APPLIED, $e);
        }
    }

    private function putBack(BillingLocks $locks, User $actor, int $siteId, int $customerId, string $reason): bool
    {
        $locks->site($siteId);
        $customer = DB::selectOne('select plan_id from tenants where id = ? and deleted_at is null for no key update', [$customerId]);
        $held = DB::selectOne('select id from sites where id = ? and tenant_id = ? for update', [$siteId, $customerId]);
        // judged by a statement of its own, so on what those who held the two rows before have committed
        $site = $customer instanceof stdClass && $held !== null ? $this->sites->one($customerId, $siteId) : null;
        if (! $customer instanceof stdClass || $site === null) {
            throw new SiteReturnRefused(SiteReturnRefused::SITE_NOT_FOUND);
        }
        if ($site['refused'] !== null) {
            throw new SiteReturnRefused($site['refused']);
        }

        $was = $this->plans->backToCustomer($siteId, $reason, Cast::int($actor->getKey()));
        $reopened = $site['status'] === 'paused';
        Catalog::audit($actor, self::AUDIT, [
            'site' => $siteId, 'reason' => $reason, 'from_plan' => $was, 'to_plan' => Cast::int($customer->plan_id), 'reopened' => $reopened,
        ]);

        return $reopened;
    }
}
