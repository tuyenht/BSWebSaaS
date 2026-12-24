<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Which websites of a customer pay for a plan of their own now: a plan subscription active or past due
 * (one waiting for its first payment does not count, paidSiteIds()); and how many count toward the
 * customer's `sites.max` (unsubscribedSiteCount(), Tenancy\Entitlement\SiteLimit: one paid up or waiting
 * for its first payment is left out, one past due counts). Such a website carries the plan it pays for in
 * `sites.plan_id`, written by Tenancy\Actions\SetSitePlan, and a staff change of the customer's plan
 * (Tenancy\Actions\ChangeCustomerPlan) leaves it there; so it does the plan of a website that waits for its
 * first payment (waitingSiteIds()), which gets no paid plan before it is paid for.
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
     * The ids of the customer's websites that wait for the first payment of a plan and carry a plan
     * meanwhile (one that carries none is left out: it takes its customer's), ascending; one query.
     *
     * @return list<int>
     */
    public function waitingSiteIds(int $customerId): array;

    /**
     * waitingSiteIds() of the websites, whoever their customer, with an id from $fromSiteId to $toSiteId.
     *
     * @return list<int>
     */
    public function waitingSiteIdsBetween(int $fromSiteId, int $toSiteId): array;

    /**
     * How many of the customer's websites not in the trash count toward its limit; one query. A website
     * paid up, or waiting for its first payment, is left out; one past due counts. $exceptSiteId: that
     * website left out; $openOnly: the trial guard's count, so the paused websites are left out too and
     * only a website paid up is, of those holding a plan (one waiting for a payment counts there).
     */
    public function unsubscribedSiteCount(int $customerId, ?int $exceptSiteId = null, bool $openOnly = false): int;

    /**
     * Whether a website of the customer waits for its first payment, one in the trash included (restored, it
     * would wait again); one query.
     */
    public function hasAwaitingSite(int $customerId): bool;
}
