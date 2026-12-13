<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Which websites of a customer pay for a plan of their own now: a plan subscription active or past due
 * (one waiting for its first payment does not count, paidSiteIds()); and which hold a plan subscription
 * that has not ended, waiting for its first payment included (subscribedSiteIds(): the websites the
 * customer's `sites.max` does not count, Tenancy\Entitlement\SiteLimit). Such a website carries the plan it pays for in
 * `sites.plan_id`, written by Tenancy\Actions\SetSitePlan, and a staff change of the customer's plan
 * (Tenancy\Actions\ChangeCustomerPlan) leaves it there.
 *
 * In Shared\Contracts because the subscriptions belong to Billing, which depends on Tenancy: Tenancy asks
 * through this seam and never names a Billing table.
 */
interface SitePlanHolder
{
    /**
     * The ids of the customer's websites paying for a plan now, ascending; one query.
     *
     * @return list<int>
     */
    public function paidSiteIds(int $customerId): array;

    /**
     * The ids of the websites, whoever their customer, with an id from $fromSiteId to $toSiteId paying for a
     * plan now, ascending; one query (a range of the subscriptions' website index).
     *
     * @return list<int>
     */
    public function paidSiteIdsBetween(int $fromSiteId, int $toSiteId): array;

    /**
     * The ids of the customer's websites holding a plan subscription that has not ended (pending, active
     * or past due), ascending; one query.
     *
     * @return list<int>
     */
    public function subscribedSiteIds(int $customerId): array;
}
