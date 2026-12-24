<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Roles\Concerns;

use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\ModuleNotEnabled;

/**
 * The plan's say over the roles screen (the `roles` module), as GatesMembersPlan has it over the members
 * screen: opening it on a website without the module draws the locked card (render()), and every later
 * request is refused here, in the one hook Livewire runs before it applies a value or calls a method, so a
 * public method added later is covered too. The permission is asked first, as on opening: a member who may
 * not manage roles is told that, and nothing about the plan.
 *
 * Only managing roles stops. The roles members hold keep working.
 */
trait GatesRolesPlan
{
    public function hydrateGatesRolesPlan(): void
    {
        if (! $this->inPlan('roles')) {
            $this->ensureOpen();

            throw new ModuleNotEnabled('roles');
        }
    }

    /** Does the website's plan have $module? Entitlement remembers its answer for the request. */
    private function inPlan(string $module): bool
    {
        return in_array($module, app(Entitlement::class)->entitledModuleKeys(), true);
    }
}
