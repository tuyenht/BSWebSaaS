<?php

declare(strict_types=1);

namespace App\Modules\Import\Exceptions;

use RuntimeException;

/** Thrown at the end of a trial's transaction to roll it back; never leaves ImportContext. */
final class TrialFinished extends RuntimeException {}
