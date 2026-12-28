<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;

/**
 * Where a customer's order stands at this moment, for every place that tells it: the list of orders and the
 * order's own page never say two things of one order. Its days are Vietnam's, the clock its time to pay is
 * counted on.
 */
enum OrderStanding: string
{
    case Waiting = 'waiting';

    /** Waiting, and its time to pay ends today. */
    case Today = 'today';

    /** A first plan or an order of services in its late days: a transfer already sent still counts, a new one is not asked for. */
    case Late = 'late';

    /** The same order once its late days are over, while staff still confirm what the bank received in them: no transfer is asked for. */
    case Checking = 'checking';

    /** A renewal past its time to pay: a transfer sent now still pays it, as long as its plan waits. */
    case LateOpen = 'late_open';

    case Paid = 'paid';

    /** Paid, with more than was due, until staff have settled it. */
    case Overpaid = 'overpaid';

    /** Not paid, and a transfer sent now would pay nothing. */
    case Expired = 'expired';

    case Cancelled = 'cancelled';

    /**
     * @param  bool  $payable  a transfer sent now would be applied to it (CustomerBilling)
     * @param  CarbonImmutable  $until  the end of its time to pay
     * @param  CarbonImmutable|null  $lateUntil  until when it takes money; null for a renewal, which has no such day
     * @param  bool  $checking  its late days are over, and staff still confirm what came in them (CustomerBilling)
     */
    public static function of(string $status, bool $overpaid, bool $payable, CarbonImmutable $until, ?CarbonImmutable $lateUntil, bool $checking = false): self
    {
        $now = CarbonImmutable::now(SiteTime::DEFAULT_ZONE);

        return match (true) {
            $status === 'paid' => $overpaid ? self::Overpaid : self::Paid,
            $status === 'cancelled' => self::Cancelled,
            ! $payable => $checking ? self::Checking : self::Expired,
            $until->greaterThan($now) => $until->setTimezone(SiteTime::DEFAULT_ZONE)->isSameDay($now) ? self::Today : self::Waiting,
            $lateUntil === null => self::LateOpen,
            default => $lateUntil->greaterThanOrEqualTo($now) ? self::Late : self::Expired,
        };
    }

    /** Whether the customer is asked for a transfer, and shown where to send it. */
    public function asksTransfer(): bool
    {
        return in_array($this, [self::Waiting, self::Today, self::LateOpen], true);
    }
}
