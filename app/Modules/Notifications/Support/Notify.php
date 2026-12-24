<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Messages\SiteNotice;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Sends in-app notices on the current site — the one way content modules notify people. Never
 * notifies the person who caused the event. Recipients by permission are resolved in the site's
 * team (spatie teams = site_id), so only members of THIS site are reached. Facts given as a closure
 * are read only once there is somebody to tell.
 */
final class Notify
{
    /**
     * Everyone on the current site who holds $permission (through any of their roles) — narrowed
     * further by $among when only some holders may act on this subject.
     *
     * @param  array<string, mixed>|(Closure(): array<string, mixed>)  $data
     * @param  (Closure(Builder<User>): void)|null  $among
     */
    public static function holdersOf(string $permission, string $kind, array|Closure $data, ?User $except = null, ?Closure $among = null): void
    {
        // A permission a site has not been synced with yet has no holders: nobody to tell.
        $holders = User::query()->holdingPermission($permission)
            ->when($except instanceof User, fn ($query) => $query->whereKeyNot($except?->getKey()));
        if ($among !== null) {
            $among($holders);
        }
        $users = $holders->get();
        if ($users->isEmpty()) {
            return;
        }

        Notification::send($users, new SiteNotice($kind, self::facts($data)));
    }

    /**
     * Everyone on the current site who holds one of the roles $roleIds (this site's roles), but
     * $except; returns how many were told — those who turned this kind off in the bell are neither
     * told nor counted, so a caller can turn to someone else.
     *
     * @param  list<int>  $roleIds
     * @param  array<string, mixed>  $data
     */
    public static function membersOf(array $roleIds, string $kind, array $data, ?User $except = null): int
    {
        if ($roleIds === []) {
            return 0;
        }
        $users = User::query()
            ->whereHas('roles', fn (Builder $role) => $role->whereIn($role->qualifyColumn('id'), $roleIds))
            ->when($except instanceof User, fn ($query) => $query->whereKeyNot($except?->getKey()))
            ->get()
            ->filter(fn (User $user): bool => NotificationPreferences::wants($user, $kind, 'in_app'));

        Notification::send($users, new SiteNotice($kind, $data));

        return $users->count();
    }

    /**
     * One person, by id — skipped when they caused the event or no longer exist.
     *
     * @param  array<string, mixed>|(Closure(): array<string, mixed>)  $data
     */
    public static function user(?int $userId, string $kind, array|Closure $data, ?User $except = null): void
    {
        if ($userId === null || ($except instanceof User && $except->getKey() === $userId)) {
            return;
        }

        $user = User::query()->find($userId);
        if ($user instanceof User) {
            $user->notify(new SiteNotice($kind, self::facts($data)));
        }
    }

    /**
     * @param  array<string, mixed>|(Closure(): array<string, mixed>)  $data
     * @return array<string, mixed>
     */
    private static function facts(array|Closure $data): array
    {
        return $data instanceof Closure ? $data() : $data;
    }
}
