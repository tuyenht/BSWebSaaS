<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Events;

/**
 * A plan was created, renamed, or put on or taken off sale (SavePlan). Dispatched INSIDE the saving
 * transaction, before it commits: a listener that keeps something in step with the plan (its sales
 * item) writes in the same transaction, and one that throws refuses the save, which then leaves
 * nothing behind.
 */
final readonly class PlanSaved
{
    public function __construct(
        public int $planId,
        public string $key,
        public string $name,
        public bool $isActive,
        public int $sortOrder,
        public bool $created,
    ) {}
}
