<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Events\PlatformStaffJoined;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * What every change to the platform's staff shares: who may make one and up to which role, the one
 * lock they all take, and the one place a platform role is written (AssignRole and RevokeRole, which
 * change a website's members, refuse a platform role).
 *
 * Every change (an invitation, its answer, a role change, a removal) runs one after the other under
 * a transaction-scoped advisory lock, and asks again inside it whether the actor may: two
 * administrators removing each other at the same moment cannot both succeed. Roles are always read
 * from the database here, never from a relation or memo read before the lock.
 */
final readonly class PlatformStaffRoster
{
    public const string PERMISSION = 'platform.users.manage';

    public const string LOCK = 'platform-staff';

    public function __construct(
        private PlatformAccess $platform,
        private SupportSession $support,
    ) {}

    /** May $user manage the platform's staff now? A fresh read. */
    public function mayManage(User $user): bool
    {
        $fresh = User::query()->find($user->getKey());
        if (! $fresh instanceof User) {
            return false;
        }
        $this->platform->forgetMemo();

        try {
            return $this->platform->isSuperAdmin($fresh) || $this->platform->can($fresh, self::PERMISSION);
        } catch (PermissionDoesNotExist) {
            return false;   // not synced yet: nobody but a super_admin
        }
    }

    /** @throws AuthorizationException */
    public function authorize(User $actor): void
    {
        $this->support->forbid();   // never on someone's behalf

        if (! $this->mayManage($actor)) {
            throw new AuthorizationException;
        }
    }

    /**
     * Does $role stand no higher than the highest platform role $person holds now? The permission to
     * manage the staff alone never reaches above its holder: they neither give such a role nor touch
     * whoever has it. A role the platform does not know is above everyone.
     */
    public function reaches(User $person, string $role): bool
    {
        $roles = PermissionRegistry::platformRoles();
        $own = $this->roleOf($person);

        return $own !== null && isset($roles[$role]) && $roles[$own]['level'] >= $roles[$role]['level'];
    }

    /**
     * Call inside change(), with the role given and with the one the person has.
     *
     * @throws AuthorizationException
     */
    public function authorizeRole(User $actor, string $role): void
    {
        if (! $this->reaches($actor, $role)) {
            throw new AuthorizationException;
        }
    }

    /**
     * Run a change $actor makes to the staff: allowed, alone, and allowed still once it is alone.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException whatever $change refuses with
     * @throws PasswordReplaced from $change too
     */
    public function change(User $actor, Closure $change): mixed
    {
        $this->authorize($actor);

        return $this->alone(function () use ($actor, $change): mixed {
            $this->authorize($actor);

            return $change();
        });
    }

    /**
     * Run $change in a transaction no other change to the staff runs beside. What this request
     * remembered of anyone's platform roles is forgotten, however it ends.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws PlatformStaffRejectedException whatever $change refuses with
     * @throws PasswordReplaced from $change too
     */
    public function alone(Closure $change): mixed
    {
        try {
            return DB::transaction(static function () use ($change): mixed {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK]);

                return $change();
            });
        } finally {
            $this->platform->forgetMemo();
        }
    }

    /**
     * One person belongs to the platform's staff or to websites, never to both. Whoever is about to
     * give $person a role of either kind takes this lock first, then reads the other kind again: the
     * second of two grants made at the same moment waits for the first and sees it. Whoever takes a
     * website's role away takes it too, before the role row. Held to the end of the open transaction.
     *
     * So that two roads never wait on each other in a circle, each takes the person after its wider
     * locks (the staff lock; or a website's: its first owner, its category tree, its invitations) and
     * before that person's role rows, then their category limits, which the change of roles may clear.
     * A change to several members takes them by id, as the locks on several members' category limits are.
     */
    public function lockPerson(User $person): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The lock on a person is held by a transaction; none is open.');
        }

        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['person-roles:'.Cast::int($person->getKey())]);
    }

    /** The person's platform role (the highest, should they hold several); null when they are not staff. */
    public function roleOf(User $person): ?string
    {
        $role = $this->holders()->where('m.model_id', $person->getKey())->orderByDesc('r.level')->value('r.name');

        return is_string($role) ? $role : null;
    }

    /** Give $person this one platform role, or none. Call inside alone() or change(). */
    public function setRole(User $person, ?string $role): void
    {
        $person->unsetRelation('roles')->unsetRelation('permissions');

        try {
            $this->platform->onPlatform(static fn (): User => $person->syncRoles($role === null ? [] : [$role]));
        } finally {
            // never leave roles read at platform scope on a model a website's check may use next
            $person->unsetRelation('roles')->unsetRelation('permissions');
            $this->platform->forgetMemo();
        }
    }

    /**
     * Make $person a super_admin from the server itself (the console command, the first seeding): nobody is
     * signed in, so the audit row names no actor. Someone who is one already stays as they are; an account
     * of a website or a customer is refused. Call inside alone().
     *
     * @return bool false = refused, nothing changed
     */
    public function makeAdministrator(User $person): bool
    {
        $this->lockPerson($person);
        $from = $this->roleOf($person);
        if ($from === 'super_admin') {
            return true;
        }
        if ($this->belongsToWebsite($person)) {
            return false;
        }

        $this->setRole($person, 'super_admin');
        Audit::recordInTransaction('platform.staff.role_changed', [
            'site_id' => null,
            'auditable_type' => User::class,
            'auditable_id' => $person->getKey(),
            'meta' => ['email' => $person->email, 'from' => $from, 'role' => 'super_admin', 'via' => 'console'],
        ]);
        if ($from === null) {
            event(new PlatformStaffJoined($person));   // delivered after the commit
        }

        return true;
    }

    /**
     * Would a super_admin who can really sign in remain without $person? Only one with a verified
     * address and a password counts: the console's sign-in asks for both, and the second step falls
     * back to a mailed code, so nothing else can be missing.
     */
    public function adminRemainsWithout(User $person): bool
    {
        return $this->administrators()->where('u.id', '<>', $person->getKey())->exists();
    }

    /** The ulid of the only super_admin who can really sign in; null while there are several. For what a screen shows. */
    public function soleAdministrator(): ?string
    {
        $two = $this->administrators()->limit(2)->pluck('u.ulid')->all();

        return count($two) === 1 ? trim(Cast::string($two[0])) : null;
    }

    private function administrators(): Builder
    {
        return $this->holders()
            ->join('users as u', 'u.id', '=', 'm.model_id')
            ->where('r.name', 'super_admin')
            ->whereNotNull('u.email_verified_at')
            ->where('u.password', '<>', '');
    }

    /**
     * Does the account hold a role on any website, or belong to a customer? Staff sign in on the
     * console only, so giving such an account a platform role would lock it out of its website.
     */
    public function belongsToWebsite(User $person): bool
    {
        return DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', Cast::int($person->getKey()))
            ->where('site_id', '<>', PermissionRegistry::PLATFORM_TEAM_ID)
            ->exists()
            || DB::table('tenant_users')->where('user_id', $person->getKey())->exists();
    }

    /** Whom mayManage() lets through, as rows of holders(): for a list that asks it of many people at once. */
    public function managers(): Builder
    {
        return $this->holders()->where(static fn (Builder $may): Builder => $may
            ->where('r.name', 'super_admin')
            ->orWhereExists(static fn (Builder $has): Builder => $has->selectRaw('1')
                ->from('role_has_permissions as rp')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('rp.role_id', 'r.id')
                ->where('p.name', self::PERMISSION)));
    }

    /** Who holds which platform role: m = model_has_roles, r = roles. */
    public function holders(): Builder
    {
        return DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->whereNull('r.deleted_at')
            ->where('m.model_type', User::class)
            ->where('m.site_id', PermissionRegistry::PLATFORM_TEAM_ID)
            ->whereIn('r.name', PermissionRegistry::platformRoleNames());
    }
}
