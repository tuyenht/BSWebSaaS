<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Domains\DomainInService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The websites one person may go to from the admin's website switcher: those they hold a role on, whose admin
 * their sign-in opens, at an address that is in service.
 *
 * `sites`, `domains`, `roles` and `model_has_roles` are platform-wide (no row security), so every query here is
 * bound to the person's own role rows, and nothing is read of a website they hold no role on: not its name, not
 * that there is one. The customer the websites belong to plays no part. Platform staff hold their platform roles at
 * no website: they see only the websites they are a member of as well.
 *
 * An active website is open to every member. One paused as idle is reopened by the sign-in of its owner or an
 * admin and refuses anyone else (ResumePausedSite), so it is listed for those two only, save on that website
 * itself: whoever stands there, before a page that refuses them, may leave for another. One being set up,
 * suspended, archived or deleted opens for nobody.
 *
 * The other website's own sign-in decides who gets in there: this only builds its address.
 */
final class MemberWebsites
{
    /** The most rows the panel lists, the current website first. */
    public const int MAX = 100;

    /** The marks' colours: .site-mark[data-tone] in admin-site-switcher.css holds as many. */
    private const int TONES = 6;

    /**
     * What every page of a website's admin asks about its reader, in one statement: whether they hold a passkey
     * for $host (the account menu's reminder), and what the switcher's button shows. `switch` is null when there is
     * nothing to switch to: the current website is not one of theirs, or it is the only one.
     *
     * @return array{passkey: bool, switch: array{name: string, domain: string, tone: int}|null}
     */
    public static function frame(User $user, int $current, string $host): array
    {
        $passkeys = PasskeyService::heldAt($user, $host)->toBase()->selectRaw('1')->limit(1);
        $button = self::of($user, $current)->where('s.id', $current)
            ->whereExists(self::of($user, $current)->where('s.id', '<>', $current)
                ->whereExists(self::address()->selectRaw('1'))->selectRaw('1'))
            ->select(['s.name', 's.ulid'])->selectSub(self::address()->select('d.hostname')->limit(1), 'host');
        $row = DB::query()->fromRaw('(select 1) as reader')->leftJoinLateral($button, 'site')
            ->select(['site.name', 'site.ulid', 'site.host'])->selectSub($passkeys, 'passkey')->first();

        return [
            'passkey' => (bool) $row?->passkey,
            'switch' => $row?->ulid === null ? null : [
                'name' => Cast::string($row->name),
                'domain' => is_string($row->host) ? $row->host : $host,
                'tone' => self::tone(Cast::string($row->ulid)),
            ],
        ];
    }

    /**
     * The panel's rows: the current website first, then by name. $host is the address the page is open at: the
     * current website keeps it while none of its own is in service.
     *
     * @return list<array{name: string, domain: string, role: string, tone: int, current: bool}>
     */
    public static function rows(User $user, int $current, string $host): array
    {
        return array_values(self::of($user, $current)
            ->joinLateral(self::roles($user)->whereColumn('m.site_id', 's.id')
                ->orderByDesc('r.level')->orderBy('r.id')->limit(1)->select(['r.name as role', 'r.is_system']), 'top')
            ->leftJoinLateral(self::address()->select('d.hostname')->limit(1), 'home')
            ->where(static fn (Builder $query): Builder => $query->whereNotNull('home.hostname')->orWhere('s.id', $current))
            ->orderByRaw('(s.id = ?) desc', [$current])->orderBy('s.name')->orderBy('s.id')->limit(self::MAX)
            ->select(['s.name', 's.ulid', 'home.hostname', 'top.role', 'top.is_system'])
            ->selectRaw('(s.id = ?) as is_current', [$current])
            ->get()
            ->map(static fn (stdClass $row): array => [
                'name' => Cast::string($row->name),
                'domain' => is_string($row->hostname) ? $row->hostname : $host,
                'role' => RoleLabel::forName(Cast::string($row->role), (bool) $row->is_system),
                'tone' => self::tone(Cast::string($row->ulid)),
                'current' => (bool) $row->is_current,
            ])->all());
    }

    /** The websites whose admin opens for the person, from their own role rows, and the one they are on ($current) while it is paused. */
    private static function of(User $user, int $current): Builder
    {
        return DB::table('sites as s')
            ->whereIn('s.id', self::roles($user)->select('m.site_id'))
            ->whereNull('s.deleted_at')
            ->where(static fn (Builder $query): Builder => $query->where('s.status', 'active')
                ->orWhere(static fn (Builder $paused): Builder => $paused->where('s.status', 'paused')
                    ->where(static fn (Builder $open): Builder => $open->where('s.id', $current)
                        ->orWhereIn('s.id', self::roles($user)->where('r.is_system', true)
                            ->whereIn('r.name', ResumePausedSite::ROLES)->select('m.site_id')))));
    }

    /**
     * The person's own role rows, a role in the trash left out. A role counts where it is the website's own or belongs
     * to no website, as when an admin page asks for the member's roles.
     */
    private static function roles(User $user): Builder
    {
        return DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->whereNull('r.deleted_at')
            ->where(static fn (Builder $own): Builder => $own->whereNull('r.site_id')->orWhereColumn('r.site_id', 'm.site_id'))
            ->where('m.model_type', $user->getMorphClass())
            ->where('m.model_id', $user->getKey());
    }

    /**
     * The address website `s` answers at: its primary one, or its platform subdomain while the primary is not in
     * service (DomainInService).
     */
    private static function address(): Builder
    {
        return DB::table('domains as d')->whereColumn('d.site_id', 's.id')
            ->whereNotNull('d.verified_at')->where('d.is_redirect', false)
            ->tap(static fn (Builder $query): Builder => DomainInService::reachable($query, 'd'))
            ->orderByDesc('d.is_primary')->orderByRaw("(d.kind = 'subdomain') desc")->orderBy('d.id');
    }

    private static function tone(string $ulid): int
    {
        return crc32($ulid) % self::TONES + 1;
    }
}
