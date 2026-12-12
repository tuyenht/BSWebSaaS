<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use LogicException;

/**
 * A ready plan's next period asked yearly at a price row with no yearly figure (yearly_months): the row in
 * force when the period ends sells it monthly only (HeldPeriod). A LogicException for the renewal run;
 * SchedulePlanChange tells the customer the yearly cycle is not offered.
 */
final class NoYearlyFigure extends LogicException
{
    public function __construct(public readonly int $priceId)
    {
        parent::__construct("Price {$priceId} has no yearly figure.");
    }
}
