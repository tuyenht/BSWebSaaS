<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\SiteReturnRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Which of a customer's websites staff may put back on the customer's plan (ReturnSiteToCustomerPlan), and why
 * not for the others (a SiteReturnRefused reason, the first that holds in the order of refusal()). One that may
 * stands apart on the free plan while its customer's plan is a paid one (SitePlanHolder), has an owner (its
 * setup gives it one last, in the transaction of its content: without one it is not finished and must not
 * open), has no plan of its own, no order and no money waiting, and there is room.
 *
 * Room is counted as for a website whose own plan ends (TrialSiteGuard::fallBack()): the customer's other
 * websites still open and not paid up (SiteLimit::counted(), the open ones only; one waiting for a payment or
 * past due takes a place, a paused one none) against `sites.max` of the customer's plan.
 *
 * Two queries, however many websites. The tables have no row-level security: each query names the customer. The
 * list holds the trash too, and no index finds a customer's trashed websites, so of() reads through `sites`
 * once: rare (staff open one customer), and what is asked of each website is asked of that customer's only.
 */
final readonly class ReturnableSites
{
    public function __construct(private BillingAccess $access, private SiteLimit $limit, private Entitlement $entitlement) {}

    /**
     * Every website of customer $tenantUlid, the trash included, in the order they were made; `refused` is null
     * for one that may go back now. Each is judged by itself: with one place left, putting one back refuses
     * the rest. None for a customer in the trash, as for one that does not exist.
     *
     * @return list<array{site: string, name: string, status: string, refused: string|null}>
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function of(User $actor, string $tenantUlid): array
    {
        $this->access->authorizeView($actor);

        return $this->judged('t.ulid = ?', [$tenantUlid]);
    }

    /**
     * The one website $siteId of customer $customerId; null when the customer has no such website. For the
     * writer, which holds the customer's row and the website's.
     *
     * @return array{site: string, name: string, status: string, refused: string|null}|null
     */
    public function one(int $customerId, int $siteId): ?array
    {
        return $this->judged('t.id = ? and s.id = ?', [$customerId, $siteId])[0] ?? null;
    }

    /**
     * @param  literal-string  $which  the websites `s` of one customer `t`
     * @param  list<int|string>  $bindings
     * @return list<array{site: string, name: string, status: string, refused: string|null}>
     */
    private function judged(string $which, array $bindings): array
    {
        $paid = PaidSitePlans::held('s', PaidSitePlans::PAID);
        $ordered = PaidSitePlans::held('s', ['pending']);
        $rows = DB::select(<<<SQL
            select s.tenant_id, s.ulid, s.name, s.status, s.deleted_at is not null as trashed, {$paid} as paid, {$ordered} as ordered,
                exists (
                    select 1 from billing_checkouts c join billing_attention_items i on i.checkout_id = c.id
                    where c.site_id = s.id and c.purpose in ('new', 'renew', 'upgrade', 'addon') and i.kind = 'transfer' and i.resolved_at is null
                ) as received,
                exists (
                    select 1 from model_has_roles m join roles r on r.id = m.role_id
                    where m.site_id = s.id and m.model_type = ? and r.site_id = s.id and r.name = 'owner' and r.deleted_at is null
                ) as owned,
                coalesce(own.is_free, false) as on_free, coalesce(not theirs.is_free, false) as customer_pays,
                (select f.value from plan_features f where f.plan_id = t.plan_id and f.feature_key = ?) as places
            from sites s
            join tenants t on t.id = s.tenant_id
            left join plans own on own.id = s.plan_id
            left join plans theirs on theirs.id = t.plan_id
            where {$which} and t.deleted_at is null
            order by s.id
            SQL, [User::class, SiteLimit::KEY, ...$bindings]);
        if (! ($rows[0] ?? null) instanceof stdClass) {
            return [];
        }
        $open = $this->limit->counted(Cast::int($rows[0]->tenant_id), openOnly: true);

        $judged = [];
        foreach ($rows as $row) {
            if ($row instanceof stdClass) {
                $judged[] = ['site' => Cast::string($row->ulid), 'name' => Cast::string($row->name), 'status' => Cast::string($row->status),
                    'refused' => $this->refusal($row, $open)];
            }
        }

        return $judged;
    }

    /** @param  int  $open  how many websites of the customer take a place now, the one judged included when it does */
    private function refusal(stdClass $row, int $open): ?string
    {
        $refused = match (true) {
            Cast::bool($row->trashed) => SiteReturnRefused::IN_TRASH,
            Cast::bool($row->paid) => SiteReturnRefused::OWN_PLAN,
            ! Cast::bool($row->customer_pays) => SiteReturnRefused::CUSTOMER_PLAN_FREE,
            ! Cast::bool($row->on_free) => SiteReturnRefused::ALREADY_BACK,
            $row->status === 'provisioning' => SiteReturnRefused::BEING_MADE,
            ! in_array($row->status, ['active', 'paused'], true) => SiteReturnRefused::STOPPED,
            ! Cast::bool($row->owned) => SiteReturnRefused::NO_OWNER,
            Cast::bool($row->ordered) => SiteReturnRefused::ORDER_WAITING,
            Cast::bool($row->received) => SiteReturnRefused::PAYMENT_WAITING,
            default => null,
        };
        if ($refused !== null) {
            return $refused;
        }
        // open and paying for nothing, it is one of those counted; paused, it is not
        $others = $open - ($row->status === 'active' ? 1 : 0);

        return $others < Cast::int($this->entitlement->valueFrom($row->places, SiteLimit::KEY)) ? null : SiteReturnRefused::NO_ROOM;
    }
}
