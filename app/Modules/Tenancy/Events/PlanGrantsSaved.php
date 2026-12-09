<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Events;

/**
 * A plan's feature table was written (SetPlanFeatures). Dispatched INSIDE the writing transaction,
 * after the rows are written and before it commits: a listener that finds the table breaks a rule of
 * its own (a plan whose grants are derived from its sales components, edited by hand) throws, and the
 * write is undone. PlanGrantsChanged announces the same change once it has committed.
 */
final readonly class PlanGrantsSaved
{
    public function __construct(public int $planId) {}
}
