<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Users\Concerns;

use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\ModuleNotEnabled;

/**
 * The plan's say over the members screen (the `users` module), before any member, role or invitation
 * is read. Opening the screen on a website without it draws the locked card (render()); every later
 * request of the screen is refused here, in the one hook Livewire runs before it applies a value or
 * calls a method, so a public method added later is covered too. (A lazy or deferred component skips
 * that hook on its first load: if the screen ever becomes one, the methods must ask for themselves.)
 * The permission is asked first, as on opening: a member who may not manage members is told that, and
 * nothing about the plan.
 *
 * Only managing members stops. Membership itself does not ask for the module: signing in, working on
 * the website and accepting an invitation already sent go on as before.
 */
trait GatesMembersPlan
{
    public function hydrateGatesMembersPlan(): void
    {
        if (! $this->membersInPlan()) {
            $this->ensureOpen();

            throw new ModuleNotEnabled('users');
        }
    }

    /** May this website manage members at all? Entitlement remembers its answer for the request. */
    private function membersInPlan(): bool
    {
        return in_array('users', app(Entitlement::class)->entitledModuleKeys(), true);
    }
}
