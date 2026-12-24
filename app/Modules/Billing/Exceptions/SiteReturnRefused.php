<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A website that staff cannot put back on its customer's plan now (ReturnSiteToCustomerPlan), for a reason
 * they should read in plain words. Nothing was written. The message IS the reason key; text() is the reason
 * in the current language. ReturnableSites gives the same keys for a list of websites.
 */
final class SiteReturnRefused extends RuntimeException
{
    public const string SITE_NOT_FOUND = 'site_not_found';

    /** No reason given, or one longer than 500 characters. */
    public const string REASON_REQUIRED = 'reason_required';

    public const string IN_TRASH = 'in_trash';

    /** It pays for a plan of its own, past due included. */
    public const string OWN_PLAN = 'own_plan';

    /** The customer is on the free plan or on none: there is no paid plan to go back to. */
    public const string CUSTOMER_PLAN_FREE = 'customer_plan_free';

    /** It is not on the free plan apart from its customer: it follows the customer's plan already. */
    public const string ALREADY_BACK = 'already_back';

    /** Staff suspended or archived it. */
    public const string STOPPED = 'stopped';

    /** Its setup is still running. */
    public const string BEING_MADE = 'being_made';

    /** Nobody owns it: its setup ended before it was given its owner and its content. */
    public const string NO_OWNER = 'no_owner';

    /** Its first plan is ordered and waits for the payment. */
    public const string ORDER_WAITING = 'order_waiting';

    /** Money came for a plan of its own and waits for staff: nothing is applied yet. */
    public const string PAYMENT_WAITING = 'payment_waiting';

    /** The customer's other websites take every place of its plan. */
    public const string NO_ROOM = 'no_room';

    /** The transaction was rolled back: nothing was written, try again. */
    public const string NOT_APPLIED = 'not_applied';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    public function text(): string
    {
        return __('billing.site_return.refusal.'.$this->reason);
    }
}
