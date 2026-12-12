<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Opens again a website paused as an idle free trial once it is no longer on the free plan: only a free
 * trial is ever paused, so a website that now carries a paid plan (a payment applied, a staff change of
 * its customer's plan) must not stay shut. Called by Tenancy's plan writers (SetSitePlan,
 * ChangeCustomerPlan) right after they write the plan, in their transaction and under their locks, so the
 * plan and the status never disagree; each reopening is audited in that transaction.
 *
 * In Shared\Contracts because the audit trail belongs to a module that depends on Tenancy: Tenancy asks
 * through this seam.
 */
interface PausedSiteReopener
{
    /** Opens website $siteId again if it is paused and no longer on the free plan; whether it did. */
    public function reopenSite(int $siteId): bool;

    /** Opens again every paused website of customer $customerId no longer on the free plan; how many. */
    public function reopenCustomerSites(int $customerId): int;
}
