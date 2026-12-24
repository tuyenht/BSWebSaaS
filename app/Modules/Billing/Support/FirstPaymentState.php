<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * Where the payment of a website's first plan stands (FirstPayment). The days are the website's own (SiteTime): an order due
 * at any hour of today is DueToday until that moment, then Late. DueTomorrow and DueToday hint at a date, so
 * only a member holding the billing right is told them (FirstPayment::figures()); any other reads Waiting.
 */
enum FirstPaymentState: string
{
    /** Nothing to say: no order, an order cancelled by staff or whose money came once it was over, a plan in a later period, or a read that failed. */
    case None = 'none';

    /** Waiting for the transfer; in figures(), due the day after tomorrow or later. */
    case Waiting = 'waiting';

    /** figures() only. */
    case DueTomorrow = 'due_tomorrow';

    /** figures() only. */
    case DueToday = 'due_today';

    /** The time to pay is over, and a transfer sent now still starts the plan. */
    case Late = 'late';

    /** Paid, and the plan is in the period that payment started or changed, or part of the money is still to be given back. */
    case Received = 'received';

    /** Never paid and given up: the website is open on the free plan. */
    case BackOnTrial = 'back_on_trial';

    /** Never paid and given up: the website is paused. */
    case Paused = 'paused';
}
