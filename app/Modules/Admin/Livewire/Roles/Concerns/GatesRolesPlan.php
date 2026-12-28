<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Roles\Concerns;

use App\Modules\Admin\Support\SiteOwner;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\ModuleNotEnabled;

/**
 * The plan's say over the roles screen (the `roles` module), as GatesMembersPlan has it over the members
 * screen: opening it on a website without the module draws the locked card (render()), and every later
 * request is refused here, in the one hook Livewire runs before it applies a value or calls a method, so a
 * public method added later is covered too. The permission is asked first, as on opening: a member who may
 * not manage roles is told that, and nothing about the plan.
 *
 * One person keeps two things to do: the website's owner still takes permissions away from a role of the
 * site's own and deletes it (CleansUpRoles). Their requests pass this hook, and each method then asks
 * again through ensureOpen(), which refuses everything that does not say it is part of that.
 *
 * Only managing roles stops. The roles members hold keep working.
 */
trait GatesRolesPlan
{
    public function hydrateGatesRolesPlan(): void
    {
        if (! $this->inPlan('roles')) {
            $this->ensureOpen(cleanUp: true);
        }
    }

    /**
     * Every public method: the member may manage roles, and the website's plan has the screen — or the
     * request belongs to what its owner may still tidy up without it ($cleanUp).
     */
    private function ensureOpen(bool $cleanUp = false): void
    {
        abort_unless($this->open(), 403);
        if (! $this->inPlan('roles') && ! ($cleanUp && $this->mayCleanUp())) {
            throw new ModuleNotEnabled('roles');
        }
    }

    /** The website's owner, acting for themselves: never support staff signed in as them, nor platform staff without a role here. */
    private function mayCleanUp(): bool
    {
        return $this->actor()->hasRole(SiteOwner::ROLE) && $this->writeLock() === null;
    }

    /** Does the website's plan have $module? Entitlement remembers its answer for the request. */
    private function inPlan(string $module): bool
    {
        return in_array($module, app(Entitlement::class)->entitledModuleKeys(), true);
    }
}
