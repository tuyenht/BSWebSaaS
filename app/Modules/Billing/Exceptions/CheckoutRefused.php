<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use DomainException;

/**
 * A checkout that cannot be opened for a reason the customer or staff should read in plain words. Its own
 * type so no broad `catch (RuntimeException)` swallows it. The message IS the reason key; text() is the
 * reason in the current language.
 *
 * Reasons: transfer_account_missing (no bank account to receive the money is set: `billing:transfer-account`).
 */
final class CheckoutRefused extends DomainException
{
    public const string TRANSFER_ACCOUNT_MISSING = 'transfer_account_missing';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function text(): string
    {
        return __('billing.refusal.'.$this->reason);
    }
}
