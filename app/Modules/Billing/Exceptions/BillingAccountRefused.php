<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * A customer's invoice details (billing_accounts) that could not be saved for a reason staff, or later the
 * customer, should read in plain words: a condition of the running system, never a programming error.
 * Nothing was written. The message IS the reason key; text() is the reason in the current language.
 *
 * Reasons: gateway_unavailable (the payment gateway did not answer: try again later) · customer_not_found
 * (no customer has that reference, or it is in the trash) · gateway_conflict (the gateway answered a client
 * reference another customer's account already holds: someone must look at the gateway) · invalid (the
 * database refused a value the checks let through).
 */
final class BillingAccountRefused extends RuntimeException
{
    public const string GATEWAY_UNAVAILABLE = 'gateway_unavailable';

    public const string CUSTOMER_NOT_FOUND = 'customer_not_found';

    public const string GATEWAY_CONFLICT = 'gateway_conflict';

    public const string INVALID = 'invalid';

    public function __construct(public readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    public function text(): string
    {
        return __('billing.account.refusal.'.$this->reason);
    }

    /**
     * The reason as the customer reads it on their own invoice-details form: a gateway conflict is the
     * platform's to fix, so the customer is asked to contact support rather than «the technical team».
     */
    public function textForCustomer(): string
    {
        return $this->reason === self::GATEWAY_CONFLICT ? __('billing.account.refusal.gateway_conflict_customer') : $this->text();
    }
}
