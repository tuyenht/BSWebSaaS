<?php

namespace App\Modules\Rbac\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Platform-scope authorization. Platform roles live at the sentinel team (site_id 0),
 * so checking them requires switching the team context regardless of the active
 * tenant — done here with a snapshot/restore on the shared TeamContext that is
 * leak-safe under Octane.
 *
 * isSuperAdmin() is memoized per user-id because Gate::before fires on EVERY
 * authorization check (including AdminNav per-section).  The memo is stored on this
 * singleton and is reset by FlushRbacTeamContext at RequestTerminated / TaskTerminated /
 * TickTerminated / WorkerErrorOccurred, so it never leaks a stale verdict across requests under Octane.
 */
final class PlatformAccess
{
    /** The right only a super admin holds (holds(), holderIds()): the role itself, no permission stands for it. */
    public const string SUPER_ADMIN = 'super_admin';

    /** @var array<int, bool> */
    private array $superAdminMemo = [];

    /** @var array<int, bool> */
    private array $operatorMemo = [];

    /** @var list<int>|null */
    private ?array $operatorIdsMemo = null;

    public function __construct(private readonly TeamContext $context) {}

    public function isSuperAdmin(User $user): bool
    {
        $id = $user->getKey();

        if (! is_int($id)) {
            // Unsaved / non-integer PK: skip memo, query directly.
            return $this->hasAnyPlatformRole($user, ['super_admin']);
        }

        if (! array_key_exists($id, $this->superAdminMemo)) {
            $this->superAdminMemo[$id] = $this->hasAnyPlatformRole($user, ['super_admin']);
        }

        return $this->superAdminMemo[$id];
    }

    /**
     * Reset the per-request memo. Called by FlushRbacTeamContext on every Octane
     * operation termination so a role change in one request is never hidden from
     * subsequent requests served by the same worker.
     */
    public function forgetMemo(): void
    {
        $this->superAdminMemo = [];
        $this->operatorMemo = [];
        $this->operatorIdsMemo = null;
    }

    /**
     * Does the user hold any of these roles at platform scope? Uses a fresh
     * relationship query (not $user->hasRole, which would reuse a roles relation
     * already eager-loaded at a tenant team by spatie's own gate check).
     *
     * @param  list<string>  $roles
     */
    public function hasAnyPlatformRole(User $user, array $roles): bool
    {
        return $this->onPlatform(static fn (): bool => $user->roles()->whereIn('name', $roles)->exists());
    }

    /**
     * Is the user a Bảo Sơn operator — does it hold ANY platform role? The single predicate
     * that gates access to the platform plane, shared by the login gate and EnsurePlatformAccess
     * so authentication and the middleware apply the exact same rule. Memoized per user-id like
     * isSuperAdmin(): MembershipLock asks it on every member change (once per member of a bulk one).
     */
    public function isOperator(User $user): bool
    {
        $id = $user->getKey();

        if (! is_int($id)) {
            return $this->hasAnyPlatformRole($user, PermissionRegistry::platformRoleNames());
        }

        if (! array_key_exists($id, $this->operatorMemo)) {
            $this->operatorMemo[$id] = $this->hasAnyPlatformRole($user, PermissionRegistry::platformRoleNames());
        }

        return $this->operatorMemo[$id];
    }

    /**
     * The ids of every operator, by isOperator()'s own rule: the platform's staff are few. Read once
     * per request (the memo above).
     *
     * @return list<int>
     */
    public function operatorIds(): array
    {
        return $this->operatorIdsMemo ??= $this->idsOf($this->staffRoles());
    }

    /**
     * Does this member of staff hold $right now: a platform permission, or SUPER_ADMIN? A super admin
     * holds every platform permission; a right that does not exist is held by nobody, a super admin
     * included. holderIds() answers the same for everyone at once.
     */
    public function holds(User $user, string $right): bool
    {
        if (! self::isRight($right)) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        if ($right === self::SUPER_ADMIN || ! $this->isOperator($user)) {
            return false;
        }

        try {
            return $this->can($user, $right);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    /**
     * The ids of every member of staff who holds $right (see holds()), read afresh.
     *
     * @return list<int>
     */
    public function holderIds(string $right): array
    {
        if (! self::isRight($right)) {
            return [];
        }

        return $this->idsOf($this->staffRoles()->where(static function (Builder $role) use ($right): void {
            $role->where('roles.name', self::SUPER_ADMIN);
            if ($right !== self::SUPER_ADMIN) {
                $role->orWhereExists(static fn (Builder $grant) => $grant->from('role_has_permissions')
                    ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                    ->whereColumn('role_has_permissions.role_id', 'roles.id')
                    ->where('permissions.name', $right)->selectRaw('1'));
            }
        }));
    }

    private static function isRight(string $right): bool
    {
        return $right === self::SUPER_ADMIN || in_array($right, PermissionRegistry::PLATFORM_PERMISSIONS, true);
    }

    /** Every platform role a member of staff holds: one row per person and role. */
    private function staffRoles(): Builder
    {
        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->whereNull('roles.deleted_at')
            ->where('model_has_roles.site_id', PermissionRegistry::PLATFORM_TEAM_ID)
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->whereIn('roles.name', PermissionRegistry::platformRoleNames());
    }

    /** @return list<int> */
    private function idsOf(Builder $roles): array
    {
        return array_values(array_map(Cast::int(...), $roles->distinct()->pluck('model_has_roles.model_id')->all()));
    }

    /**
     * Does the user hold this permission at PLATFORM scope (team 0), regardless of the active
     * tenant? For platform-only gates whose permission never lives in a tenant team.
     */
    public function can(User $user, string $permission): bool
    {
        return $this->onPlatform(static fn (): bool => $user->hasPermissionTo($permission));
    }

    /**
     * Run a callback with the team context forced to platform scope, then restore.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function onPlatform(Closure $callback): mixed
    {
        $snapshot = $this->context->snapshot();
        $this->context->force(PermissionRegistry::PLATFORM_TEAM_ID);

        try {
            return $callback();
        } finally {
            $this->context->restore($snapshot);
        }
    }
}
