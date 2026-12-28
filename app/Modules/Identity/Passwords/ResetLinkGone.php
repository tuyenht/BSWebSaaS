<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passwords;

use RuntimeException;

/** The set-password link that was just checked is no longer there: used, replaced or dropped meanwhile. */
final class ResetLinkGone extends RuntimeException {}
