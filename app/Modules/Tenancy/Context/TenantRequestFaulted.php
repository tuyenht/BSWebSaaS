<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use RuntimeException;

/**
 * @internal Thrown and caught only by Tenancy::enter.
 *
 * Carries the error page of a faulted request out of its transaction closure, so Laravel takes its own
 * rollback path (after-rollback callbacks run, after-commit ones are dropped, at the right savepoint when
 * enter() is nested) and the page is still answered. The fault itself was already reported when it was
 * turned into the page: it is named here for the log line only, never chained, so nothing reports it
 * again or mistakes this for a database error to retry.
 */
final class TenantRequestFaulted extends RuntimeException
{
    /** @param  class-string  $fault */
    public function __construct(public readonly mixed $result, public readonly string $fault)
    {
        parent::__construct('The request ended in a fault; the site transaction is rolled back.');
    }
}
