<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Events;

use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** $person has just got a platform role by an invitation (committed): whoever keeps their sessions ends the others. */
final readonly class PlatformStaffJoined implements ShouldDispatchAfterCommit
{
    public function __construct(public User $person) {}
}
