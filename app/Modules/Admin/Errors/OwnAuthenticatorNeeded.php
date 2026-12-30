<?php

declare(strict_types=1);

namespace App\Modules\Admin\Errors;

use RuntimeException;

/**
 * Whoever asks a website's members for the authenticator app (MemberAuthenticatorSwitch) has it on
 * themselves first. Nothing was changed.
 */
final class OwnAuthenticatorNeeded extends RuntimeException {}
