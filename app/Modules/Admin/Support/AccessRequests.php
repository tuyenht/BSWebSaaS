<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterGiveBack;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as Routes;
use Throwable;

/**
 * "Nhờ cấp quyền" on the admin's no-permission page (design board 25): a member of this website
 * asks for a screen their roles cannot open, and the member managers above them are told through
 * the bell (`member.access_requested`) — the roles holding `users.manage` at a higher level than
 * the member's own, else the site owner.
 *
 * The screen is named by its route (the notice stores it, and each reader sees the screen's name in
 * their own language); the permission is read again on the server from that route's own
 * `can:` gate (or, for a screen that draws its own no-permission card, from CARD_SCREENS), never taken
 * from the browser. At most PER_DAY requests per member and website in
 * 24 hours, and one per screen (so the page still reads "Đã gửi yêu cầu" after a reload). The
 * counts live in the cache (Valkey): an eviction can allow one more request, which is harmless.
 * Only the member's name and ulid, the screen and the permission are kept; nothing of their device.
 */
final readonly class AccessRequests
{
    public const int PER_DAY = 3;

    private const int WINDOW = 86400;

    /**
     * Screens whose route carries no `can:` gate because the screen itself draws the no-permission
     * card in place of a 403, with the permission that card stands for (the one its component checks).
     * A member refused one of them may still ask for it, as on the 403 page.
     *
     * @var array<string, string>
     */
    private const array CARD_SCREENS = [
        'admin.entries.index' => 'entries.view',
    ];

    public function __construct(
        private CurrentSite $site,
        private MembershipLock $lock,
        private RoleHierarchyGuard $hierarchy,
        private Entitlement $entitlement,
    ) {}

    /**
     * The permission a route's own `can:` gate asks for, when it names one plainly, else the one its
     * screen's no-permission card stands for (CARD_SCREENS).
     */
    public static function permissionOf(?Route $route): ?string
    {
        foreach ($route?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && preg_match('/^can:([a-z0-9_.]+)$/', $middleware, $m) === 1) {
                return $m[1];
            }
        }

        return self::CARD_SCREENS[(string) $route?->getName()] ?? null;
    }

    /**
     * The permission $user would ask for on the screen $screen (a route name), or null when there
     * is nothing to ask: not a page of this website's admin, a page with no plain permission or
     * one only the platform grants (no role of the website can hold it), one they can already open,
     * a support sign-in, platform staff without a role here, or a website whose plan has no members
     * screen, where nobody could give what is asked.
     */
    public function askable(User $user, string $screen): ?string
    {
        if (AdminPlane::isPlatform() || ! $this->site->hasId() || ! str_starts_with($screen, 'admin.')) {
            return null;
        }
        $route = Routes::getRoutes()->getByName($screen);
        $permission = $route !== null && in_array('GET', $route->methods(), true) ? self::permissionOf($route) : null;
        if ($permission === null
            || ! in_array($permission, PermissionRegistry::TENANT_PERMISSIONS, true)
            || $user->can($permission)
            || ! in_array('users', $this->entitlement->entitledModuleKeys(), true)
            || $this->lock->reason($user, $this->site->id()) !== null) {
            return null;
        }

        return $permission;
    }

    /** 'sent' (this screen asked within 24 hours), 'limited' (PER_DAY asked) or 'ready'. */
    public function state(User $user, string $screen): string
    {
        return match (true) {
            Cache::has($this->screenKey($user, $screen)) => 'sent',
            RateLimiter::tooManyAttempts($this->dayKey($user), self::PER_DAY) => 'limited',
            default => 'ready',
        };
    }

    /**
     * Who will be told, as people read their roles: the roles above $user that hold
     * `users.manage` and have a member other than $user, else the site owner.
     *
     * @return list<string>
     */
    public function recipients(User $user): array
    {
        $roles = $this->managerRoles($user);
        if ($roles === []) {
            $roles = $this->ownerRoles($user);
        }

        return array_map(fn (Role $role): string => RoleLabel::for($role), $roles);
    }

    /**
     * Ask once for $screen (a route name); returns the page's state afterwards. A
     * second press (or one from another tab) sends nothing more.
     */
    public function ask(User $user, string $screen, string $permission): string
    {
        // read once here: a rollback runs its callback when the website of the request is already cleared
        $dayKey = $this->dayKey($user);
        $screenKey = $this->screenKey($user, $screen);

        // the screen's key first, added atomically: two presses at once send one request
        if (RateLimiter::tooManyAttempts($dayKey, self::PER_DAY)) {
            return $this->state($user, $screen);
        }
        if (! Cache::add($screenKey, 1, self::WINDOW)) {
            return 'sent';
        }
        $asked = RateLimiter::hit($dayKey, self::WINDOW);
        $endsBy = LimiterGiveBack::endsBy(self::WINDOW);
        if ($asked > self::PER_DAY) {
            self::giveBack($dayKey, $screenKey, $endsBy); // lost the race for the last request: its count goes back too

            return 'limited';
        }

        $facts = [...SitePersonName::actorFacts($user, $this->site->id()), 'requester' => $user->ulid, 'screen_route' => $screen, 'permission' => $permission];
        try {
            $told = $this->tell($user, $this->managerRoles($user), $facts);
            if ($told === 0) {
                $told = $this->tell($user, $this->ownerRoles($user), $facts);
            }
        } catch (Throwable $e) {
            self::giveBack($dayKey, $screenKey, $endsBy);

            throw $e;
        }
        if ($told === 0) { // nobody left to tell since the page was drawn: nothing was sent
            self::giveBack($dayKey, $screenKey, $endsBy);

            return 'ready';
        }
        // the notices go with the request's transaction, so the mark that they were sent does too
        DB::afterRollBack(static fn () => rescue(static fn () => Cache::forget($screenKey)));
        LimiterGiveBack::onRollBack($dayKey, $endsBy);

        return 'sent';
    }

    /** Gives back the screen and the day's count when nothing went out (the insert failed, or nobody to tell). */
    private static function giveBack(string $dayKey, string $screenKey, int $endsBy): void
    {
        Cache::forget($screenKey);
        LimiterGiveBack::apply($dayKey, 1, $endsBy);
    }

    /**
     * @param  list<Role>  $roles
     * @param  array<string, mixed>  $facts
     */
    private function tell(User $user, array $roles, array $facts): int
    {
        return Notify::membersOf(array_map(fn (Role $role): int => Cast::int($role->getKey()), $roles), 'member.access_requested', $facts, $user);
    }

    /** @return list<Role> */
    private function managerRoles(User $user): array
    {
        $level = $this->hierarchy->maxLevel($user);

        return $this->rolesWithOthers($user, fn (Builder $role) => $role->where('level', '>', $level)
            ->whereHas('permissions', fn (Builder $permission) => $permission->where('name', 'users.manage')));
    }

    /** @return list<Role> */
    private function ownerRoles(User $user): array
    {
        return $this->rolesWithOthers($user, fn (Builder $role) => $role->where('name', 'owner'));
    }

    /**
     * This website's roles matching $match that someone other than $user holds, highest first.
     *
     * @param  callable(Builder<Role>): mixed  $match
     * @return list<Role>
     */
    private function rolesWithOthers(User $user, callable $match): array
    {
        $siteId = $this->site->id();
        $query = Role::query()->where('site_id', $siteId)
            ->whereExists(fn (QueryBuilder $held) => $held->from('model_has_roles')
                ->whereColumn('model_has_roles.role_id', 'roles.id')
                ->where('model_has_roles.site_id', $siteId)
                ->where('model_has_roles.model_type', User::class)
                ->where('model_has_roles.model_id', '<>', $user->id))
            ->select(['id', 'name', 'is_system', 'level'])->orderByDesc('level')->limit(20);
        $match($query);

        return array_values($query->get()->all());
    }

    private function dayKey(User $user): string
    {
        return 'access-request:'.$this->site->id().':'.$user->id;
    }

    private function screenKey(User $user, string $screen): string
    {
        return $this->dayKey($user).':'.$screen;
    }
}
