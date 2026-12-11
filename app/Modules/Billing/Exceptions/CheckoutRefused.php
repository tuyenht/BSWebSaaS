<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * A checkout that cannot be opened for a reason the customer or staff should read in plain words: a
 * condition of the running system (a setting not made yet), so a RuntimeException, never a LogicException,
 * which this code keeps for programming errors. Callers catch it by its own type. The message IS the reason
 * key; text() is the reason in the current language.
 *
 * Reasons: transfer_account_missing (no bank account to receive the money is set: `billing:transfer-account`).
 */
final class CheckoutRefused extends RuntimeException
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
