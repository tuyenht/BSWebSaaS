<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Members;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The members of the current site, read page by page for the members screen. `users` is global
 * identity (D6, no RLS), so every read here is held to the site's own membership — a role in its
 * team (model_has_roles.site_id) — and never reaches another tenant's accounts.
 *
 * Sorted by the chosen order (SORTS): the highest role level first, or the name A → Z / Z → A in the
 * Vietnamese alphabet (ICU "vi-VN-x-icu"). A name sorts by its given name (the last word), then the full
 * name, always ending on id. Paging is a keyset cursor on the order's columns addressed by the boundary
 * member's ulid (compared with the same collation), so the page never counts rows it skips. The search ignores accents and case in
 * the name (the needle and the column are folded by the same letter table) and matches the email
 * as typed, case-insensitively; `%` and `_` only match themselves. A site's membership is small next
 * to the users table, so the membership test leads and the fold runs on those rows alone.
 */
final class MemberDirectory
{
    /** @var list<int> */
    public const array PER_PAGE = [10, 20, 50];

    public const int SEARCH_MAX = 100;

    public const string SORT_LEVEL = 'lvl';

    public const string SORT_AZ = 'az';

    public const string SORT_ZA = 'za';

    /** @var list<string> the orders the screen offers; the first is the screen's default */
    public const array SORTS = [self::SORT_LEVEL, self::SORT_AZ, self::SORT_ZA];

    private const string NAME_COLLATION = '"vi-VN-x-icu"';

    /** The given name, as the board reads it: the last word of the trimmed name (the whole name when it is one word). */
    private const string GIVEN_SQL = "regexp_replace(btrim(users.name), '^.*\\s', '')";

    public function __construct(private readonly CurrentSite $site) {}

    /**
     * One page of members, with the cursors of the pages either side (null: no page that way).
     *
     * @param  list<string>  $roles  role names to keep (any of them); [] keeps every member
     * @param  bool  $withRoles  whether each row carries its roles (the members screen shows them; a reader
     *                           that shows only the name and email skips that query)
     * @return array{rows: Collection<int, User>, older: ?string, newer: ?string}
     */
    public function page(string $search, array $roles, int $per, string $after, string $before, bool $withRoles = true, string $sort = self::SORT_LEVEL): array
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : self::SORT_LEVEL;
        $byLevel = $sort === self::SORT_LEVEL;
        $descending = $sort === self::SORT_ZA;
        [$levelSql, $levelBindings] = $this->levelKey();
        // the name key: the given name (the last word), then the full name, then id — same expressions in ORDER BY and the cursor
        $givenSql = self::GIVEN_SQL.' collate '.self::NAME_COLLATION;
        $nameSql = 'users.name collate '.self::NAME_COLLATION;
        $query = $this->filtered($search, $roles)
            ->select(['users.id', 'users.ulid', 'users.name', 'users.email']);
        if ($byLevel) {
            $query->selectRaw($levelSql.' as rank_key', $levelBindings);
        }
        if ($withRoles) {
            $query->with('roles');
        }

        $cursor = $after !== '' ? $this->cursorOf($after, $byLevel) : ($before !== '' ? $this->cursorOf($before, $byLevel) : null);
        $backwards = $after === '' && $before !== '' && $cursor !== null;

        if ($cursor !== null) {
            $op = $descending !== $backwards ? '<' : '>';
            if ($byLevel) {
                $query->whereRaw('('.$levelSql.', '.$givenSql.', '.$nameSql.', users.id) '.$op.' (?, ?, ?, ?)', [...$levelBindings, $cursor['rank'], $cursor['given'], $cursor['name'], $cursor['id']]);
            } else {
                $query->whereRaw('('.$givenSql.', '.$nameSql.', users.id) '.$op.' (?, ?, ?)', [$cursor['given'], $cursor['name'], $cursor['id']]);
            }
        }
        $direction = $descending !== $backwards ? 'desc' : 'asc';
        if ($byLevel) {
            // the level is negated, so «highest level first» is ascending like the name and id after it
            $query->orderByRaw('rank_key '.$direction);
        }
        $rows = $query->orderByRaw($givenSql.' '.$direction)->orderByRaw($nameSql.' '.$direction)->orderBy('users.id', $direction)->limit($per + 1)->get();

        $more = $rows->count() > $per;
        $rows = $rows->take($per);
        if ($backwards) {
            $rows = $rows->reverse();
        }
        $rows = $rows->values();

        $first = $rows->first();
        $last = $rows->last();
        $hasNext = $backwards ? true : $more;
        $hasPrev = $backwards ? $more : $cursor !== null;

        return [
            'rows' => $rows,
            'older' => $hasNext && $last instanceof User ? $last->ulid : null,
            'newer' => $hasPrev && $first instanceof User ? $first->ulid : null,
        ];
    }

    /**
     * How many members match the search and the roles (the "N trong M" line).
     *
     * @param  list<string>  $roles
     */
    public function matchCount(string $search, array $roles): int
    {
        return $this->filtered($search, $roles)->count();
    }

    /**
     * How many of the members holding $roles ([] = every member) stand before $ulid in the «highest level
     * first» order: where a page starts in the whole list («11–20 / 25»). 0 for a ulid that is not a member here.
     *
     * @param  list<string>  $roles
     */
    public function countBefore(string $ulid, array $roles): int
    {
        $cursor = $this->cursorOf($ulid, true);
        if ($cursor === null) {
            return 0;
        }
        [$levelSql, $levelBindings] = $this->levelKey();

        return $this->filtered('', $roles)
            ->whereRaw('('.$levelSql.', '.self::GIVEN_SQL.' collate '.self::NAME_COLLATION.', users.name collate '.self::NAME_COLLATION.', users.id) < (?, ?, ?, ?)',
                [...$levelBindings, $cursor['rank'], $cursor['given'], $cursor['name'], $cursor['id']])
            ->count();
    }

    /**
     * How many members match the search, counted up to $cap + 1 at most (the admin search's «100+»).
     *
     * @param  positive-int  $cap
     */
    public function matchCountUpTo(string $search, int $cap): int
    {
        $matches = $this->filtered($search, [])->select('users.id')->limit($cap + 1)->toBase();

        return Cast::int(DB::query()->fromSub($matches, 'm')->count());
    }

    /**
     * The site's member total and, per role name, how many members hold it — one statement.
     *
     * @return array{total: int, roles: array<string, int>}
     */
    public function counts(): array
    {
        $rows = DB::table('model_has_roles as mhr')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->whereNull('r.deleted_at')   // a role in the trash is never a filter chip
            ->where('mhr.site_id', $this->site->id())
            ->where('mhr.model_type', User::class)
            ->groupByRaw('grouping sets ((r.name), ())')
            ->get([DB::raw('r.name'), DB::raw('count(distinct mhr.model_id) as n')]);

        $total = 0;
        $byRole = [];
        foreach ($rows as $row) {
            $n = Cast::int($row->n);
            if ($row->name === null) {
                $total = $n;
            } else {
                $byRole[Cast::string($row->name)] = $n;
            }
        }

        return ['total' => $total, 'roles' => $byRole];
    }

    public static function searches(string $search): bool
    {
        return preg_match('/[\p{L}\p{Nd}@._-]/u', $search) === 1;
    }

    /** How many members other than $reader have no authenticator app on (User::hasAuthenticatorApp()). */
    public function othersWithoutAuthenticator(User $reader): int
    {
        return $this->filtered('', [])->whereKeyNot($reader->getKey())->whereNull('two_factor_confirmed_at')->count();
    }

    /** Whether a member has neither a password nor the authenticator app, so nothing to open a locked screen with (ScreenLock::canOpen()). */
    public function someCannotUnlock(): bool
    {
        return $this->filtered('', [])->whereNull('two_factor_confirmed_at')
            ->where(static fn (Builder $none): Builder => $none->whereNull('password')->orWhere('password', ''))->exists();
    }

    /**
     * @param  list<string>  $roles
     * @return Builder<User>
     */
    private function filtered(string $search, array $roles): Builder
    {
        $siteId = $this->site->id();
        $query = User::query()->whereExists(fn (QueryBuilder $m): QueryBuilder => $m->selectRaw('1')
            ->from('model_has_roles')
            ->whereColumn('model_has_roles.model_id', 'users.id')
            ->where('model_has_roles.model_type', User::class)
            ->where('model_has_roles.site_id', $siteId));

        if ($roles !== []) {
            $query->whereExists(fn (QueryBuilder $m): QueryBuilder => $m->selectRaw('1')
                ->from('model_has_roles as fr')
                ->join('roles as frr', 'frr.id', '=', 'fr.role_id')
                ->whereNull('frr.deleted_at')
                ->whereColumn('fr.model_id', 'users.id')
                ->where('fr.model_type', User::class)
                ->where('fr.site_id', $siteId)
                ->whereIn('frr.name', $roles));
        }

        $term = trim(mb_substr(trim($search), 0, self::SEARCH_MAX));
        if ($term !== '' && mb_check_encoding($term, 'UTF-8') && self::searches($term)) {
            $folded = VietnameseFold::like(VietnameseFold::text($term));
            $literal = '%'.addcslashes(mb_strtolower($term), '\\%_').'%';
            $query->where(fn (Builder $either): Builder => $either
                ->whereRaw(VietnameseFold::sql('users.name').' like ?', [$folded])
                ->orWhereRaw('lower(users.email) like ?', [$literal]));
        }

        return $query;
    }

    /**
     * The sort key of the «highest role level first» order: the member's top role level on this site,
     * negated so the whole key sorts ascending (a member whose roles are all in the trash ranks last).
     *
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function levelKey(): array
    {
        return ['-coalesce((select max(kr.level) from model_has_roles kmr join roles kr on kr.id = kmr.role_id'
            .' where kmr.model_id = users.id and kmr.model_type = ? and kmr.site_id = ? and kr.deleted_at is null), 0)',
            [User::class, $this->site->id()]];
    }

    /**
     * The (rank, given name, name, id) of a member of this site addressed by ulid: the page boundary, read
     * from the row itself and never from the address. Null when the ulid is not one of the site's members
     * (a stale or forged cursor reads the first page).
     *
     * @return array{rank: int, given: string, name: string, id: int}|null
     */
    private function cursorOf(string $ulid, bool $byLevel): ?array
    {
        $query = $this->filtered('', [])->where('users.ulid', $ulid)->select(['users.id', 'users.name'])->selectRaw(self::GIVEN_SQL.' as given_key');
        if ($byLevel) {
            [$levelSql, $levelBindings] = $this->levelKey();
            $query->selectRaw($levelSql.' as rank_key', $levelBindings);
        }
        $row = $query->first();

        return $row instanceof User
            ? ['rank' => Cast::int($row->getAttribute('rank_key') ?? 0), 'given' => Cast::string($row->getAttribute('given_key')), 'name' => $row->name, 'id' => (int) $row->id]
            : null;
    }
}
