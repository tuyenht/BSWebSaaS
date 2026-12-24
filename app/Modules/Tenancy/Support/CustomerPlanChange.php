<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

/**
 * What ChangeCustomerPlan did: the plan the customer was on, and the websites it left where they are (their
 * references, ascending by website): on the plan they pay for, or on the free plan because nobody pays for
 * them (Shared\Contracts\SitePlanHolder::sitesApart()).
 */
final readonly class CustomerPlanChange
{
    /**
     * @param  list<string>  $keptSites  the ulids of the customer's websites left on their paid plan
     * @param  list<string>  $freeSites  the ulids of those left on the free plan until they are paid for
     */
    public function __construct(
        public ?int $was,
        public array $keptSites = [],
        public array $freeSites = [],
    ) {}
}
