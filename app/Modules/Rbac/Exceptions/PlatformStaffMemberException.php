<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

/** A website role refused because the person is on the platform's staff: they never hold both. */
final class PlatformStaffMemberException extends AuthorizationException {}
