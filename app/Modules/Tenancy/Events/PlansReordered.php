<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Events;

/**
 * The plans were put in a new order (ReorderPlans): `plans.sort_order` of the plan at index i is now
 * i + 1. Dispatched INSIDE the reordering transaction, so a listener keeping something in step with
 * the order writes in it, and one that throws undoes the whole reorder.
 */
final readonly class PlansReordered
{
    /** @param  list<int>  $planIds  every plan id, first to last */
    public function __construct(public array $planIds) {}
}
