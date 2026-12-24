<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Users\Concerns;

use App\Modules\Admin\Support\SiteOwner;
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
 * One person keeps two things to do: the website's owner still removes a member and withdraws a waiting
 * invitation (CleansUpMembers). Their requests pass this hook, and each method then asks again through
 * ensureOpen(), which refuses everything that does not say it is part of that.
 *
 * Only managing members stops. Membership itself does not ask for the module: signing in, working on
 * the website and accepting an invitation already sent go on as before.
 */
trait GatesMembersPlan
{
    public function hydrateGatesMembersPlan(): void
    {
        if (! $this->membersInPlan()) {
            $this->ensureOpen(cleanUp: true);
        }
    }

    /**
     * Every public method: the member may manage members, and the website's plan has the screen — or
     * the request belongs to what its owner may still tidy up without it ($cleanUp).
     */
    private function ensureOpen(bool $cleanUp = false): void
    {
        abort_unless($this->open(), 403);
        if (! $this->membersInPlan() && ! ($cleanUp && $this->mayCleanUp())) {
            throw new ModuleNotEnabled('users');
        }
    }

    /** The website's owner, acting for themselves: never support staff signed in as them, nor platform staff without a role here. */
    private function mayCleanUp(): bool
    {
        return $this->actor()->hasRole(SiteOwner::ROLE) && $this->lockReason() === null;
    }

    /** May this website manage members at all? Entitlement remembers its answer for the request. */
    private function membersInPlan(): bool
    {
        return in_array('users', app(Entitlement::class)->entitledModuleKeys(), true);
    }
}
