<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Events\PlatformStaffRemoved;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Move one of the platform's staff to another role, or take them off the staff. Nobody does either
 * to themselves, nor to someone whose role is above their own, nor gives a role above it
 * (PlatformStaffRoster::reaches), and at least one super_admin who can really sign in always stays
 * (PlatformStaffRoster::adminRemainsWithout). All of it is asked inside the staff lock.
 *
 * A removal also replaces the person's remember token and announces PlatformStaffRemoved once it is
 * committed: the sessions they have open end then.
 */
final readonly class ManagePlatformStaff
{
    public function __construct(private PlatformStaffRoster $roster) {}

    /**
     * $from is the role $actor saw the person in: when someone else changed it meanwhile, nothing is
     * changed over them.
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException unknown_role · self · not_staff · changed_meanwhile · same_role · last_admin
     */
    public function changeRole(User $actor, User $person, string $from, string $role): void
    {
        $this->roster->change($actor, function () use ($actor, $person, $from, $role): void {
            if (! in_array($role, PermissionRegistry::platformRoleNames(), true)) {
                throw new PlatformStaffRejectedException('unknown_role');
            }
            if ($this->currentRole($actor, $person) !== $from) {
                throw new PlatformStaffRejectedException('changed_meanwhile');
            }
            $this->roster->authorizeRole($actor, $role);
            if ($from === $role) {
                throw new PlatformStaffRejectedException('same_role');
            }
            $this->assertAdminRemains($person, $from);

            $this->roster->setRole($person, $role);
            $this->record($actor, $person, 'platform.staff.role_changed', ['from' => $from, 'role' => $role]);
        });
    }

    /**
     * $from as in changeRole(): someone just given another role is not taken off by whoever has not seen it.
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException self · not_staff · changed_meanwhile · last_admin
     */
    public function remove(User $actor, User $person, string $from): void
    {
        $this->roster->change($actor, function () use ($actor, $person, $from): void {
            if ($this->currentRole($actor, $person) !== $from) {
                throw new PlatformStaffRejectedException('changed_meanwhile');
            }
            $this->assertAdminRemains($person, $from);

            $this->roster->setRole($person, null);
            $person->setRememberToken(Str::random(60));
            $person->save();
            $this->record($actor, $person, 'platform.staff.removed', ['role' => $from]);
            event(new PlatformStaffRemoved($person));   // delivered after the commit
        });
    }

    /**
     * The role the person has, once $actor may change it.
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException self · not_staff
     */
    private function currentRole(User $actor, User $person): string
    {
        if ($actor->is($person)) {
            throw new PlatformStaffRejectedException('self');
        }

        $role = $this->roster->roleOf($person) ?? throw new PlatformStaffRejectedException('not_staff');
        $this->roster->authorizeRole($actor, $role);

        return $role;
    }

    private function assertAdminRemains(User $person, string $from): void
    {
        if ($from === 'super_admin' && ! $this->roster->adminRemainsWithout($person)) {
            throw new PlatformStaffRejectedException('last_admin');
        }
    }

    /** @param  array<string, string>  $meta */
    private function record(User $actor, User $person, string $action, array $meta): void
    {
        Audit::recordInTransaction($action, [
            'site_id' => null,   // never a website's row
            'actor_id' => $actor->getKey(),
            'actor_label' => $actor->email,
            'auditable_type' => User::class,
            'auditable_id' => $person->getKey(),
            'meta' => ['email' => $person->email, ...$meta],
        ]);
    }
}
