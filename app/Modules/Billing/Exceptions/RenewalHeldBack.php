<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A running plan's renewal order that the renewal run does not open, for a reason staff must settle by
 * hand; nothing was written. The run logs it and goes on with the next subscription, and looks again on
 * its next pass (it is held back every time until staff act). Reasons:
 *  - no_yearly_figure: a yearly ready plan whose price row in force when the period ends sells it
 *    monthly only (no yearly_months): staff give the row a yearly figure, or move the plan to monthly;
 *  - commitment_ended: a custom plan whose commitment ends by the end of this period and whose lines
 *    carry a discount beyond their tiers: part of it may be the commitment's, which the next period no
 *    longer earns, and what part cannot be told from the lines;
 *  - unreadable: the subscription holds what the renewal cannot be priced from (a missing set or item).
 */
final class RenewalHeldBack extends RuntimeException
{
    public const string NO_YEARLY_FIGURE = 'no_yearly_figure';

    public const string COMMITMENT_ENDED = 'commitment_ended';

    public const string UNREADABLE = 'unreadable';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    /** What staff read in the run's output and the log. */
    public function text(): string
    {
        return match ($this->reason) {
            self::NO_YEARLY_FIGURE => 'the yearly price in force when the period ends has no yearly figure: give it one, or move the plan to monthly',
            self::COMMITMENT_ENDED => 'the commitment ends with this period and the plan carries a discount the next period may no longer earn: staff price the next period by hand',
            default => 'the subscription holds what the renewal cannot be priced from',
        };
    }
}
