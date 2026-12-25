<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passwords;

use RuntimeException;

/** The account no longer has the password a step was checked against (User::lockUnderSamePassword(), shareUnderSamePassword()): nothing was written. */
final class PasswordReplaced extends RuntimeException {}
