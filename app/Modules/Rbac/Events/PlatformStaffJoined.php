<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Events;

use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** $person held no platform role and has just got one, by an invitation or on the server itself (committed): whoever keeps their sessions ends the others. */
final readonly class PlatformStaffJoined implements ShouldDispatchAfterCommit
{
    public function __construct(public User $person) {}
}
