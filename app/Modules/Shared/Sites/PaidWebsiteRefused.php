<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

use RuntimeException;
use Throwable;

/**
 * Why a further, paid website is not made: refused at the press (thrown by PaidWebsiteStarter::start()), or the
 * reason a run ended `failed` (PaidWebsiteRun::$reason). The message IS the reason key; text() is the reason
 * in the current language (`provisioning.paid_website.<reason>`). Nothing payable was made.
 */
final class PaidWebsiteRefused extends RuntimeException
{
    /** Staff signed in as a member never order in the customer's name. */
    public const string SUPPORT_SESSION = 'support_session';

    /** No `billing.manage` on the website asked from, or no website open. */
    public const string NOT_ALLOWED = 'not_allowed';

    /** The right is held, but by someone who is not the customer's account owner. */
    public const string OWNER_ONLY = 'owner_only';

    /** The customer has no account owner to give the website to. */
    public const string NO_OWNER = 'no_owner';

    public const string CHECKOUT_OFF = 'checkout_off';

    /** A website of the customer waits for its first payment already: one at a time. */
    public const string WAITING = 'waiting';

    /**
     * The first order of a website of the customer is past its time to pay, and its plan leaves too little time to pay a
     * new one: staff check its money until that plan is given up. text() names no day: a page adds the one
     * CustomerBilling::waitingEnds() gives (`provisioning.paid_website.last_days_date`).
     */
    public const string LAST_DAYS = 'last_days';

    /** The customer holds more websites that are not paid for than its plan allows. */
    public const string OVER_LIMIT = 'over_limit';

    /** Another run of the customer is under way. */
    public const string RUNNING = 'running';

    /** The website's name, its language or the website it should look like cannot be used. */
    public const string DETAILS = 'details';

    /** Not a name the platform hands out. */
    public const string ADDRESS_INVALID = 'address_invalid';

    /** The address has, or is kept for, a website. */
    public const string ADDRESS_TAKEN = 'address_taken';

    public const string PLAN_NOT_ON_SALE = 'plan_not_on_sale';

    /** The plan the customer put together cannot be sold as it is. */
    public const string COMPOSITION = 'composition';

    /** The price is no longer the one shown. */
    public const string TOTAL_CHANGED = 'total_changed';

    /** The invoice details cannot be used (at the press each field is refused with its own words). */
    public const string BUYER = 'buyer';

    /** Payments cannot be taken now: no account receives the money, the gateway takes no order. */
    public const string UNAVAILABLE = 'unavailable';

    /** A trial was asked for, and the customer or its owner has had one: one per person. */
    public const string TRIAL_USED = 'trial_used';

    /** A trial was asked for, and whether one was had already cannot be told now. */
    public const string TRIAL_UNCHECKED = 'trial_unchecked';

    /** Something unexpected, tried again already: pressing again finishes it. */
    public const string ERROR = 'error';

    /** @var list<string> */
    public const array REASONS = [
        self::SUPPORT_SESSION, self::NOT_ALLOWED, self::OWNER_ONLY, self::NO_OWNER, self::CHECKOUT_OFF, self::WAITING, self::LAST_DAYS, self::OVER_LIMIT,
        self::RUNNING, self::DETAILS, self::ADDRESS_INVALID, self::ADDRESS_TAKEN, self::PLAN_NOT_ON_SALE, self::COMPOSITION,
        self::TOTAL_CHANGED, self::BUYER, self::UNAVAILABLE, self::TRIAL_USED, self::TRIAL_UNCHECKED, self::ERROR,
    ];

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    public function text(): string
    {
        return __('provisioning.paid_website.'.$this->reason);
    }
}
