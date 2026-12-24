<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Events;

use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** $person holds no platform role any more (committed): whoever keeps their sessions ends them. */
final readonly class PlatformStaffRemoved implements ShouldDispatchAfterCommit
{
    public function __construct(public User $person) {}
}
