<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Events\SiteMembershipChanged;
use App\Modules\Rbac\Exceptions\PlatformStaffMemberException;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The single user-facing path to grant a role on a website (design.md §15.3). Enforces the hierarchy
 * guard (grant ≤ self, within own permissions + team) then records an audit trail. The system caller
 * that gives a website its first owner (provisioning) assigns it directly and intentionally bypasses this.
 *
 * A platform role is refused: the platform's staff change only through PlatformStaffRoster (one lock,
 * the last administrator kept, their own audit rows). So is a website role for one of that staff.
 *
 * Announces SiteMembershipChanged in the same transaction, so per-member settings of the site
 * follow the new role (e.g. a member promoted to a level never limited loses their limits).
 *
 * Locks in the order of PlatformStaffRoster::lockPerson: the person, the role given, their role row,
 * then (a listener of the event) their category limits. RevokeRole takes the person first too.
 */
final readonly class AssignRole
{
    public function __construct(
        private RoleHierarchyGuard $guard,
        private PlatformStaffRoster $roster,
    ) {}

    /**
     * @throws PlatformStaffMemberException $target is on the platform's staff
     * @throws AuthorizationException a platform role, or a grant $actor may not make
     */
    public function handle(User $actor, User $target, Role $role): void
    {
        $siteId = Cast::int($role->site_id);
        if ($siteId === PermissionRegistry::PLATFORM_TEAM_ID) {
            throw new AuthorizationException;
        }
        app(MembershipLock::class)->authorize($actor, $siteId, 'users.manage');   // never on someone's behalf, from outside the site, or without users.manage there
        $this->guard->assertCanGrant($actor, $role);

        DB::transaction(function () use ($target, $role, $siteId): void {
            $this->roster->lockPerson($target);
            if ($this->roster->roleOf($target) !== null) {
                throw new PlatformStaffMemberException;   // staff of the platform or a website's member, never both
            }
            $this->guard->lockLive([$role]);   // not moved to the trash since it was read
            $target->assignRole($role);

            Audit::record('rbac.role.assigned', [
                'auditable_type' => $target::class,
                'auditable_id' => $target->getKey(),
                'meta' => ['role' => $role->name, 'role_id' => $role->getKey()],
            ]);

            event(new SiteMembershipChanged($target, $siteId));
        });
    }
}
