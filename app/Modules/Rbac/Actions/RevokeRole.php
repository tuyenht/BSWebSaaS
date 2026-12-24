<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Events\SiteMembershipChanged;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The single user-facing path to revoke a role on a website — the mirror of AssignRole. Enforces the
 * same hierarchy guard (you may only revoke a role you could grant: strictly below your own level,
 * within the permissions you hold, same team), so revocation can't strip a peer/superior or be
 * used to escalate. A platform role is refused: someone leaves the platform's staff only through
 * ManagePlatformStaff, which keeps the last administrator.
 *
 * Announces SiteMembershipChanged in the same transaction, so per-member settings of the site
 * follow (e.g. the member's last role going takes their category limits with it).
 *
 * Locks in the order of PlatformStaffRoster::lockPerson: the person, their role row, then (a listener
 * of the event) their category limits. Two people changing one member's roles at the same moment take
 * turns instead of each waiting on what the other holds.
 */
final readonly class RevokeRole
{
    public function __construct(
        private RoleHierarchyGuard $guard,
        private PlatformStaffRoster $roster,
    ) {}

    /** @throws AuthorizationException a platform role, or a role $actor may not take */
    public function handle(User $actor, User $target, Role $role): void
    {
        $siteId = Cast::int($role->site_id);
        if ($siteId === PermissionRegistry::PLATFORM_TEAM_ID) {
            throw new AuthorizationException;
        }
        app(MembershipLock::class)->authorize($actor, $siteId, 'users.manage');   // never on someone's behalf, from outside the site, or without users.manage there
        $this->guard->assertCanGrant($actor, $role);

        DB::transaction(function () use ($target, $role, $siteId): void {
            $this->roster->lockPerson($target);   // before the role row, as AssignRole does
            $target->removeRole($role);

            Audit::record('rbac.role.revoked', [
                'auditable_type' => $target::class,
                'auditable_id' => $target->getKey(),
                'meta' => ['role' => $role->name, 'role_id' => $role->getKey()],
            ]);

            event(new SiteMembershipChanged($target, $siteId));
        });
    }
}
