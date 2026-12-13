<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Entitlement;

use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Eloquent\Builder;

/**
 * The customer-wide website limit (`sites.max`, the customer's plan) and what counts toward it: every
 * website not in the trash, whatever its status, except one holding a plan subscription that has not
 * ended (pending, active or past due, SitePlanHolder::unsubscribedSiteCount()). A website that pays for its
 * own plan, or waits for its first payment, is not one of the trial websites the limit is about; once
 * that subscription ends unpaid or stops, the website counts again (and Billing decides whether it
 * may stay open as a trial). The one rule for ProvisionSite (which holds it under the customer's row
 * lock) and for every screen that shows the usage.
 *
 * Without Billing (SitePlanHolder unbound) every website not in the trash counts.
 */
final readonly class SiteLimit
{
    public const string KEY = 'sites.max';

    public function __construct(private Entitlement $entitlement) {}

    /**
     * How many of the customer's websites count toward its limit; one query. $exceptSiteId: that website
     * left out; $openOnly: the paused ones left out too (the customer's trial websites open now, as
     * Billing's trial guard counts them).
     */
    public function counted(int $customerId, ?int $exceptSiteId = null, bool $openOnly = false): int
    {
        if (app()->bound(SitePlanHolder::class)) {
            return app(SitePlanHolder::class)->unsubscribedSiteCount($customerId, $exceptSiteId, $openOnly);
        }

        return Site::query()->where('tenant_id', $customerId)
            ->when($exceptSiteId !== null, static fn (Builder $q): Builder => $q->whereKeyNot($exceptSiteId))
            ->when($openOnly, static fn (Builder $q): Builder => $q->where('status', '<>', 'paused'))
            ->count();
    }

    /** The customer's limit, as its plan grants it. */
    public function max(int $customerId): int
    {
        return (int) $this->entitlement->tenantFeatureValue($customerId, self::KEY);
    }
}
