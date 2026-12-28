<?php

declare(strict_types=1);

namespace App\Modules\Import\Exceptions;

use App\Modules\Import\Enums\WpReadProblem;
use DomainException;

/**
 * An old website that could not be read. The message is only the code of the problem, and what the connection
 * itself said is not kept as the previous exception: both would carry the old website's address into the log.
 * The caller makes the sentence for the person from the public data.
 */
final class WpReadRefused extends DomainException
{
    /**
     * @param  int|null  $status  the HTTP status, when there was an answer
     * @param  string|null  $host  where the old website went (Moved): a valid public host name, else null
     * @param  int|null  $retryAfter  seconds it asks to be left alone (Busy), when it says so
     */
    public function __construct(
        public readonly WpReadProblem $problem,
        public readonly ?int $status = null,
        public readonly ?string $host = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($problem->value);
    }
}
