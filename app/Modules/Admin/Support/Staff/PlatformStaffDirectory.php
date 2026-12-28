<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Staff;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The platform's staff and the open invitations to it, as one list. An invitation that was accepted
 * or withdrawn is not in it.
 *
 * People come before invitations, then the highest role, then the given name (as the member list
 * sorts), then the id, so a line never moves between two pages. The numbers come from one grouped
 * statement, the lines from another, the last sign-ins from a third: the page's size never changes
 * how many run. Pages are numbered: this list holds the platform's own staff, never customers.
 */
final readonly class PlatformStaffDirectory
{
    /** @var list<int> */
    public const array PER_PAGE = [10, 20, 50];

    public const int PER_PAGE_DEFAULT = 20;

    public const string TAB_ALL = 'all';

    public const string TAB_ACTIVE = 'active';

    public const string TAB_INVITED = 'invited';

    /** @var list<string> */
    public const array TABS = [self::TAB_ALL, self::TAB_ACTIVE, self::TAB_INVITED];

    public const int SEARCH_MAX = 100;

    /** How long the last sign-ins may take before the list is shown without them. */
    private const int SIGN_IN_MILLISECONDS = 1500;

    public function __construct(
        private PlatformStaffRoster $roster,
        private BoundedRead $bounded,
    ) {}

    /**
     * An unknown tab, role or page size reads as «all» or the default; a page past the end as the last one.
     *
     * @throws AuthorizationException $viewer may not manage the staff
     */
    public function page(User $viewer, string $tab = self::TAB_ALL, string $role = '', string $search = '', int $page = 1, int $per = self::PER_PAGE_DEFAULT): PlatformStaffPage
    {
        if (! $this->roster->mayManage($viewer)) {
            throw new AuthorizationException;
        }
        $names = PermissionRegistry::platformRoleNames();
        $tab = in_array($tab, self::TABS, true) ? $tab : self::TAB_ALL;
        $role = in_array($role, $names, true) ? $role : '';
        $per = in_array($per, self::PER_PAGE, true) ? $per : self::PER_PAGE_DEFAULT;

        $tabs = array_fill_keys(self::TABS, 0);
        $roles = $groups = array_fill_keys($names, 0);
        $anyRole = $matching = 0;
        [$matches, $bindings] = $this->matches($search);
        $counted = DB::query()->fromSub($this->everyone(), 's')
            ->selectRaw('s.role, s.is_person, ('.$matches.') as found, count(*) as n', $bindings)
            ->groupByRaw('1, 2, 3')->get();
        foreach ($counted as $row) {
            $n = Cast::int($row->n);
            $is = Cast::string($row->role);
            $its = $row->is_person === true ? self::TAB_ACTIVE : self::TAB_INVITED;
            $groups[$is] = ($groups[$is] ?? 0) + $n;
            if ($row->found !== true) {
                continue;
            }
            $inTab = $tab === self::TAB_ALL || $tab === $its;
            if ($role === '' || $role === $is) {
                $tabs[self::TAB_ALL] += $n;
                $tabs[$its] += $n;
                $matching += $inTab ? $n : 0;
            }
            if ($inTab) {
                $roles[$is] = ($roles[$is] ?? 0) + $n;
                $anyRole += $n;
            }
        }
        $pages = max(1, (int) ceil($matching / $per));
        $page = min(max(1, $page), $pages);

        $rows = DB::query()->fromSub($this->everyone(), 's')
            ->whereRaw('('.$matches.')', $bindings)
            ->when($tab !== self::TAB_ALL, fn (Builder $q): Builder => $q->where('s.is_person', $tab === self::TAB_ACTIVE))
            ->when($role !== '', fn (Builder $q): Builder => $q->where('s.role', $role))
            ->orderByRaw('s.is_person desc, s.level desc')
            ->orderByRaw("regexp_replace(btrim(s.name), '^.*\\s', '') collate \"vi-VN-x-icu\", s.name collate \"vi-VN-x-icu\", s.id")
            ->forPage($page, $per)
            ->get();

        $people = array_values(array_map(Cast::int(...), $rows->where('is_person', true)->pluck('id')->all()));
        $signIns = $this->lastSignIns($people);
        $now = now();
        $entries = [];
        foreach ($rows as $row) {
            $isPerson = $row->is_person === true;
            $expires = self::time($row->expires_at);
            $entries[] = new PlatformStaffEntry(
                ulid: Cast::string($row->ulid),
                name: Cast::string($row->name),
                email: Cast::string($row->email),
                role: Cast::string($row->role),
                status: match (true) {
                    $isPerson => PlatformStaffEntry::ACTIVE,
                    $expires === null || $expires->lessThanOrEqualTo($now) => PlatformStaffEntry::EXPIRED,
                    $row->sender_may !== true => PlatformStaffEntry::SENDER_LOST_RIGHT,
                    default => PlatformStaffEntry::PENDING,
                },
                isMe: $isPerson && Cast::int($row->id) === $viewer->id,
                hasApp: $row->has_app === true,
                sentAt: self::time($row->sent_at),
                expiresAt: $expires,
                lastSignInAt: $isPerson ? ($signIns[Cast::int($row->id)] ?? null) : null,
            );
        }

        return new PlatformStaffPage($entries, $tabs, $roles, $groups, $anyRole, $matching, array_sum($groups), $page, $pages, $signIns !== null);
    }

    /**
     * The people (holders of a platform role, never an invitation) whose name or address holds $search,
     * as page() matches them, each with their highest role, in the order their accounts were made, after
     * the person $after (their ulid; an unknown one reads from the start). One statement. It checks no
     * right: the caller has.
     *
     * @param  positive-int  $per
     * @return array{rows: list<array{name: string, email: string, role: string}>, next: string|null}
     */
    public function matchingPeople(string $search, int $per, string $after = ''): array
    {
        $people = $this->matching($search);
        if ($people === null) {
            return ['rows' => [], 'next' => null];
        }
        if (preg_match('/^[0-9A-Za-z]{26}$/', $after) === 1) {
            // the person's account still marks the place when they left the staff meanwhile
            $people->whereRaw('s.id > coalesce((select a.id from users a where a.ulid = ?), 0)', [$after]);
        }
        $rows = $people->select(['s.ulid', 's.name', 's.email', 'h.role'])->orderBy('s.id')->limit($per + 1)->get();
        $shown = $rows->take($per);
        $last = $shown->last();

        return [
            'rows' => array_values($shown->map(fn (object $row): array => [
                'name' => Cast::string($row->name),
                'email' => Cast::string($row->email),
                'role' => Cast::string($row->role),
            ])->all()),
            'next' => $rows->count() > $per && $last !== null ? Cast::string($last->ulid) : null,
        ];
    }

    /**
     * How many people matchingPeople() finds for $search, counted up to $cap + 1 at most.
     *
     * @param  positive-int  $cap
     */
    public function matchingPeopleCountUpTo(string $search, int $cap): int
    {
        $people = $this->matching($search);

        return $people === null ? 0 : DB::query()->fromSub($people->select('s.id')->limit($cap + 1), 'm')->count();
    }

    /** The people `s` (with their highest role in `h`) matching $search; null when nothing is typed, never everyone. */
    private function matching(string $search): ?Builder
    {
        [$matches, $bindings] = $this->matches($search);
        if ($bindings === []) {
            return null;
        }

        return DB::query()->fromSub($this->held(), 'h')->join('users as s', 's.id', '=', 'h.model_id')
            ->whereRaw('('.$matches.')', $bindings);
    }

    /** Each holder of a platform role once, with the highest role they hold. */
    private function held(): Builder
    {
        return $this->roster->holders()
            ->selectRaw('distinct on (m.model_id) m.model_id, r.name as role, r.level')
            ->orderBy('m.model_id')->orderByDesc('r.level');
    }

    /** Every person and open invitation, one row each, with the same columns. */
    private function everyone(): Builder
    {
        $people = DB::query()->fromSub($this->held(), 'h')->join('users as u', 'u.id', '=', 'h.model_id')
            ->selectRaw('true as is_person, u.id, u.ulid::text as ulid, u.name::text as name, u.email::text as email, h.role::text as role, h.level,'
                .' (u.two_factor_confirmed_at is not null) as has_app, null::timestamptz as sent_at, null::timestamptz as expires_at, null::boolean as sender_may');
        $invitations = DB::table('platform_invitations as i')
            ->leftJoin('roles as ir', fn (JoinClause $join): JoinClause => $join->on('ir.name', '=', 'i.role')->where('ir.site_id', PermissionRegistry::PLATFORM_TEAM_ID)->whereNull('ir.deleted_at'))
            ->whereNull('i.accepted_at')->whereNull('i.revoked_at')
            ->selectRaw("false, i.id, i.ulid::text, coalesce(i.name, split_part(i.email::text, '@', 1)), i.email::text, i.role::text, coalesce(ir.level, 0), false, i.sent_at, i.expires_at")
            ->selectSub($this->roster->managers()->selectRaw('count(*) > 0')->whereColumn('m.model_id', 'i.invited_by')->whereColumn('r.level', '>=', 'ir.level'), 'sender_may');

        return $people->unionAll($invitations);
    }

    /**
     * The condition on `s` for the words typed: in the name without diacritics, or in the address.
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    private function matches(string $search): array
    {
        $term = trim(mb_substr(trim(mb_scrub($search, 'UTF-8')), 0, self::SEARCH_MAX));
        if ($term === '') {
            return ['true', []];
        }

        return [VietnameseFold::sql('s.name').' like ? or lower(s.email) like ?', [
            VietnameseFold::like(VietnameseFold::text($term)),
            '%'.addcslashes(mb_strtolower($term), '\\%_').'%',
        ]];
    }

    /**
     * When each of these people last signed in, from the audit log; null when it took too long.
     *
     * @param  list<int>  $people
     * @return array<int, CarbonImmutable>|null
     */
    private function lastSignIns(array $people): ?array
    {
        if ($people === []) {
            return [];
        }

        try {
            $rows = $this->bounded->run(static fn () => DB::table('audit_logs')
                ->whereIn('actor_id', $people)
                ->where('action', 'auth.login.succeeded')
                ->groupBy('actor_id')
                ->selectRaw('actor_id, max(created_at) as at')
                ->get(), self::SIGN_IN_MILLISECONDS);
        } catch (QueryException $e) {
            if (BoundedRead::timedOut($e)) {
                return null;
            }

            throw $e;
        }

        $last = [];
        foreach ($rows as $row) {
            $at = self::time($row->at);
            if ($at !== null) {
                $last[Cast::int($row->actor_id)] = $at;
            }
        }

        return $last;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }
}
