<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * How a website's own screens name a person, whoever reads them (who is editing, who just saved, the history
 * of a page or a post):
 *  - somebody with a role on this website: their name, or «(không tên)» while the account has none;
 *  - the platform's staff (a platform role, none here): «Nhân viên hỗ trợ», never a name or an e-mail;
 *  - anybody else: null, not named. Nothing says whether they left the website or the platform's staff, and a
 *    staff member's name stays hidden after they leave. The screen has its own words for it.
 *
 * The roles are read in the same statement as the person, so a list of people costs no query more.
 */
final class SitePersonName
{
    /** The column standing() is selected as beside a person. */
    public const string STANDING = 'standing';

    /**
     * The highest site_id among the person's roles on website $siteId and on the platform: the website's own
     * id for a member, the platform's 0 for its staff, null for neither.
     *
     * @param  string  $userId  the column of the outer query that holds the person's id
     */
    public static function standing(string $userId, int $siteId): Builder
    {
        return self::roles($siteId)->whereColumn('model_has_roles.model_id', $userId);
    }

    /** The same for one person known by id. */
    public static function standingOf(int $personId, int $siteId): Builder
    {
        return self::roles($siteId)->where('model_has_roles.model_id', $personId);
    }

    /** The roles that count on website $siteId, whoever holds them, as the highest site_id among them. */
    private static function roles(int $siteId): Builder
    {
        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereNull('roles.deleted_at')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->whereIn('model_has_roles.site_id', [PermissionRegistry::PLATFORM_TEAM_ID, $siteId])
            ->selectRaw('max(model_has_roles.site_id)');
    }

    /**
     * What an eager load of a person selects, for of() to name them.
     *
     * @param  string  ...$columns  the columns of `users` the screen needs besides the id and the name
     */
    public static function load(int $siteId, string ...$columns): Closure
    {
        return static fn (Relation $person) => $person
            ->select(['users.id', 'users.name', ...array_map(static fn (string $column): string => 'users.'.$column, array_values($columns))])
            ->selectSub(self::standing('users.id', $siteId), self::STANDING);
    }

    /**
     * People read by themselves, for of() to name them.
     *
     * @return EloquentBuilder<User>
     */
    public static function people(int $siteId): EloquentBuilder
    {
        return User::query()->select(['users.id', 'users.name'])->selectSub(self::standing('users.id', $siteId), self::STANDING);
    }

    /**
     * The names of these accounts by id, in one query (none without an id). Somebody who is not named, or
     * whose account is gone, is left out: the screen says its own words for them.
     *
     * @param  array<int|null>  $ids
     * @return array<int, string>
     */
    public static function named(array $ids, int $siteId): array
    {
        $ids = array_values(array_unique(array_filter($ids, is_int(...))));
        $names = [];
        foreach ($ids === [] ? [] : self::people($siteId)->whereIn('users.id', $ids)->get() as $person) {
            $name = self::of($person);
            if ($name !== null) {
                $names[$person->id] = $name;
            }
        }

        return $names;
    }

    /** The name of a person read with load(); null when they are not named, or were read without their roles. */
    public static function of(?User $person): ?string
    {
        return $person === null ? null : self::say($person->getAttribute(self::STANDING), Cast::string($person->getAttribute('name')));
    }

    /** The same for a screen with no words of its own: «Người đã rời website» for a person who is not named; null only without a person. */
    public static function orLeft(?User $person): ?string
    {
        return $person === null ? null : (self::of($person) ?? self::left());
    }

    /** In what capacity somebody acts for the website, given their standing now: a member (false), the platform's staff (true), or neither (null). */
    public static function byPlatform(mixed $standing): ?bool
    {
        return $standing === null ? null : Cast::int($standing) === PermissionRegistry::PLATFORM_TEAM_ID;
    }

    /**
     * What a notice or a mail about something $actor does now keeps of them, for whoever reads it later, in
     * their own language: the mark `by_platform`, and a member's name beside it (false). The platform's staff
     * (true) and somebody with no role here nor on the platform (null) are kept without a name. In a support
     * session the staff member is the one at the keyboard, as for a saved version (RecordEntryRevision).
     * ofFacts() reads it back.
     *
     * @return array{by_platform: bool|null, actor?: string}
     */
    public static function actorFacts(User $actor, int $siteId): array
    {
        $byPlatform = Auth::id() === $actor->id && app(SupportSession::class)->active()
            ? true
            : app(ActorCapacities::class)->of($actor, $siteId);

        return $byPlatform === false ? ['actor' => $actor->name, 'by_platform' => false] : ['by_platform' => $byPlatform];
    }

    /**
     * Who acted, in the current language, where actorFacts() kept no name to read: «Nhân viên hỗ trợ», «Người đã
     * rời website», or «(không tên)» for a member whose account had none. Null: `actor` reads as it was stored,
     * a member's name or that of a notice from before the mark.
     *
     * @param  array<array-key, mixed>  $facts
     */
    public static function ofFacts(array $facts): ?string
    {
        if (! array_key_exists('by_platform', $facts)) {
            return null;
        }

        return match ($facts['by_platform']) {
            true => self::staff(),
            null => self::left(),
            default => trim(Cast::string($facts['actor'] ?? '')) === '' ? self::member('') : null,
        };
    }

    /**
     * Who saved a version, by what they were when they saved it (`entry_revisions.by_platform`): the
     * platform's staff stay «Nhân viên hỗ trợ», a member keeps their name after they leave. Not recorded:
     * as of() reads them today.
     */
    public static function ofVersion(?User $person, ?bool $byPlatform): ?string
    {
        return match (true) {
            $person === null => null,
            $byPlatform === null => self::of($person),
            $byPlatform => self::staff(),
            default => self::member($person->name),
        };
    }

    /** What a screen with no words of its own says of a person who is not named. */
    public static function left(): string
    {
        return Cast::string(__('admin.members.inv_by_left'));
    }

    /** @param  mixed  $standing  what standing() answered */
    public static function say(mixed $standing, string $name): ?string
    {
        return match (self::byPlatform($standing)) {
            null => null,
            true => self::staff(),
            false => self::member($name),
        };
    }

    private static function staff(): string
    {
        return Cast::string(__('admin.support.staff'));
    }

    private static function member(string $name): string
    {
        return trim($name) !== '' ? trim($name) : Cast::string(__('entries.unnamed'));
    }
}
