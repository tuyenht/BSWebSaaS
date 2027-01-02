<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Which websites stand apart from their customer's plan, and how many count toward the customer's
 * `sites.max` (unsubscribedSiteCount(), Tenancy\Entitlement\SiteLimit: one paid up or waiting for its
 * first payment is left out, one past due counts).
 *
 * A website carries its customer's plan in `sites.plan_id`, but for one that stands apart (sitesApart()):
 *  - `paid`: it pays for a plan of its own now, a plan subscription active or past due, and carries that one;
 *  - `free`: it carries the free plan, and either it was made as a website to be paid for by itself and was
 *    not put back on its customer's paid plan since it last had a plan of its own, or its customer's plan is not a free one (no plan is not a
 *    free one), which is where the end of its own paid plan past the customer's limit left it.
 * A change of the customer's plan (Tenancy\Actions\ChangeCustomerPlan) and `tenancy:backfill-site-plans
 * --resync` leave both where they are: a website gets no paid plan nobody pays for. Every other website
 * follows its customer's plan, one with an order still to be paid included. Only
 * Tenancy\Actions\SetSitePlan moves a website that stands apart.
 *
 * In Shared\Contracts because the subscriptions belong to Billing, which depends on Tenancy: Tenancy asks
 * through this seam and never names a Billing table.
 */
interface SitePlanHolder
{
    /**
     * The ids of the customer's websites that stand apart from its plan as it is stored now (a change of that
     * plan asks before it writes it), those in the trash included, ascending, each once; one query.
     *
     * @return array{paid: list<int>, free: list<int>}
     */
    public function sitesApart(int $customerId): array;

    /**
     * sitesApart() of the websites, whoever their customer, with an id from $fromSiteId to $toSiteId.
     *
     * @return array{paid: list<int>, free: list<int>}
     */
    public function sitesApartBetween(int $fromSiteId, int $toSiteId): array;

    /**
     * How many of the customer's websites not in the trash count toward its limit; one query. A website
     * paid up, or waiting for its first payment, is left out; one past due counts. $exceptSiteId: that
     * website left out; $openOnly: the trial guard's count, so the paused websites are left out too, the
     * suspended ones that open only by the trial's rules with them, and only a website paid up is, of those
     * holding a plan (one waiting for a payment counts there).
     */
    public function unsubscribedSiteCount(int $customerId, ?int $exceptSiteId = null, bool $openOnly = false): int;

    /**
     * Whether a website of the customer waits for its first payment, one in the trash included (restored, it
     * would wait again); one query.
     */
    public function hasAwaitingSite(int $customerId): bool;
}
