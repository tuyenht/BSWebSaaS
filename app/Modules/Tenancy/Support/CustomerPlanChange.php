<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

/**
 * What ChangeCustomerPlan did: the plan the customer was on, and the websites it left on the plan they
 * pay for (their references, ascending by website), which a staff change never overwrites.
 */
final readonly class CustomerPlanChange
{
    /**
     * @param  list<string>  $keptSites  the ulids of the customer's websites left on their paid plan
     */
    public function __construct(
        public ?int $was,
        public array $keptSites = [],
    ) {}
}
