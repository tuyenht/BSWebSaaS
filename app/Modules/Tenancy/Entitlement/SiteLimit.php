<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Entitlement;

use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Tenancy\Models\Site;

/**
 * The customer-wide website limit (`sites.max`, the customer's plan) and what counts toward it: every
 * website not in the trash, whatever its status, except one holding a plan subscription that has not
 * ended (pending, active or past due, SitePlanHolder::subscribedSiteIds()). A website that pays for its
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

    /** How many of the customer's websites count toward its limit; two queries. */
    public function counted(int $customerId): int
    {
        $subscribed = app()->bound(SitePlanHolder::class) ? app(SitePlanHolder::class)->subscribedSiteIds($customerId) : [];

        return Site::query()->where('tenant_id', $customerId)->whereNotIn('id', $subscribed)->count();
    }

    /** The customer's limit, as its plan grants it. */
    public function max(int $customerId): int
    {
        return (int) $this->entitlement->tenantFeatureValue($customerId, self::KEY);
    }
}
