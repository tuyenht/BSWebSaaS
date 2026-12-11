<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * A billing transaction that ended without committing although nothing was thrown out of it: a statement
 * failed inside it, the failure was caught and swallowed, and the opener (Tenancy::enter) rolled the whole
 * transaction back and returned the work's result. Nothing was written; the caller says so in plain words
 * and the person may try again.
 */
final class BillingRolledBack extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The billing transaction was rolled back: nothing was written.');
    }
}
