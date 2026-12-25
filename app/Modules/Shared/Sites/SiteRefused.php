<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

use RuntimeException;

/**
 * A website SiteProvisioner would not make, for a reason the person can act on: the customer already has
 * every website its plan allows (LIMIT, with $count and $limit); the address is not one the platform
 * hands out, is waiting on another website or belongs to another customer (ADDRESS); a customer with the
 * new customer's name appeared meanwhile (NAME); the new customer's plan is no longer sold (PLAN); or the
 * owner's email belongs to the platform's own staff (OWNER). Any other failure is thrown as it is.
 */
final class SiteRefused extends RuntimeException
{
    public const string LIMIT = 'limit';

    public const string ADDRESS = 'address';

    public const string NAME = 'name';

    public const string PLAN = 'plan';

    public const string OWNER = 'owner';

    public function __construct(
        public readonly string $reason,
        public readonly int $count = 0,
        public readonly int $limit = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct("Website refused: {$reason}.", 0, $previous);
    }
}
