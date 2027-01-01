<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Which categories a member may write in on the current site (member_category_scopes). The single
 * read side of category-scoped write rights: policies, workflow checks and lists ask here.
 *
 *  - Two axes, each limited on its own: posts (`post_cat`) and products (`product_cat`). A row's axis
 *    is the vocabulary of the category it names — its OWN category, never the ones it reaches: on a
 *    mixed tree (product categories filed under a post category) a post row on the parent never
 *    covers products. A category's vocabulary never changes (a database trigger refuses it), so a
 *    row never changes axis. Every method takes the axis, posts by default.
 *  - No row of an axis for the member = every category of that axis (not limited there).
 *  - A row covers its category and every category below it (ltree `<@`, with the parent chain as
 *    the fallback for a category whose path is not written yet).
 *  - Exempt, whatever rows exist: a platform super_admin and anyone holding a role of level
 *    EXEMPT_LEVEL or more on the site (owner 90, admin 70). Rows left on a member later promoted
 *    are ignored, never trusted.
 *  - Enforced whether or not the site's `rbac.category_scopes` feature is on: the feature only
 *    gates changing the limits (fail-closed when a plan lapses).
 *  - "No primary category" (a page, a post not yet filed) is NOT covered for a limited member.
 *
 * One indexed query per member and axis per request reads the rows with every category they reach;
 * the exemption is looked up only for a member who has rows. Memoized per "site:user:axis"; registered
 * scoped (CmsServiceProvider) so nothing outlives an Octane request. Runs inside the tenant context.
 */
final class CategoryScopes
{
    /** Members holding a role at or above this level on the site are never limited. */
    public const int EXEMPT_LEVEL = 70;

    /** The column selectHasLimits() adds to a list's rows. */
    public const string HAS_LIMITS = 'viewer_has_limits';

    /** The posts axis: limits named by post categories. */
    public const string POSTS = 'post_cat';

    /** The products axis: limits named by product categories. */
    public const string PRODUCTS = 'product_cat';

    /** Every vocabulary a member can be limited on. */
    public const array AXES = [self::POSTS, self::PRODUCTS];

    /** @var array<string, array{roots: list<int>, reach: array<int, true>}> per "site:user:axis" */
    private array $rows = [];

    /** @var array<string, bool> */
    private array $exempt = [];

    /** @var array<int, array<int, true>> per site: category id => true for each category without a path */
    private array $pathless = [];

    public function __construct(
        private readonly CurrentSite $site,
        private readonly RoleHierarchyGuard $levels,
        private readonly PlatformAccess $platform,
        private readonly SiteLocale $locales,
    ) {}

    /** Is the member never limited on this site, rows or not (super_admin, or level ≥ EXEMPT_LEVEL)? */
    public function isExempt(User $user): bool
    {
        return $this->exempt[$this->key($user)] ??= $this->platform->isSuperAdmin($user)
            || $this->levels->maxLevel($user) >= self::EXEMPT_LEVEL;
    }

    /** Whether $vocabulary is one members can be limited on (an axis); facet terms and the like are not. */
    public static function isAxis(string $vocabulary): bool
    {
        return in_array($vocabulary, self::AXES, true);
    }

    /** Is the member limited to some categories of $axis on this site? */
    public function isLimited(User $user, string $axis = self::POSTS): bool
    {
        return $this->read($user, $axis)['roots'] !== [] && ! $this->isExempt($user);
    }

    /** Is the member limited on any axis (posts or products)? */
    public function isLimitedOnAnyAxis(User $user): bool
    {
        foreach (self::AXES as $axis) {
            if ($this->isLimited($user, $axis)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The categories of $axis the member's rows name (without their descendants), or null when not
     * limited there.
     *
     * @return list<int>|null
     */
    public function rootIds(User $user, string $axis = self::POSTS): ?array
    {
        return $this->isLimited($user, $axis) ? $this->read($user, $axis)['roots'] : null;
    }

    /**
     * The categories of $axis each of $userIds is limited to (without their descendants), by user id,
     * in one read for a whole page of members. A member never limited there, or holding a role at or
     * above EXEMPT_LEVEL (the caller leaves those out), has no entry.
     *
     * @param  list<int>  $userIds
     * @return array<int, list<int>>
     */
    public function rootIdsOf(array $userIds, string $axis = self::POSTS): array
    {
        $axis = self::axis($axis);

        return $this->rootIdsOfEachAxis($userIds)[$axis] ?? [];
    }

    /**
     * rootIdsOf() for both axes in one read: by axis, then by user id. Each row's axis is the
     * vocabulary of the very category it names.
     *
     * @param  list<int>  $userIds
     * @return array<string, array<int, list<int>>>
     */
    public function rootIdsOfEachAxis(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $roots = [];
        $rows = DB::table('member_category_scopes as s')
            ->join('taxonomies as t', fn (JoinClause $join) => $join->on('t.id', '=', 's.taxonomy_id')->on('t.site_id', '=', 's.site_id'))
            ->where('s.site_id', $this->site->id())->whereIn('s.user_id', $userIds)->whereIn('t.vocabulary', self::AXES)
            ->orderBy('s.user_id')->orderBy('s.taxonomy_id')->limit(1000)->get(['s.user_id', 's.taxonomy_id', 't.vocabulary']);
        foreach ($rows as $row) {
            $roots[Cast::string($row->vocabulary)][Cast::int($row->user_id)][] = Cast::int($row->taxonomy_id);
        }

        return $roots;
    }

    /**
     * Every category the member may write in — the scoped ones and all below them — or null when
     * not limited (every category).
     *
     * @return list<int>|null
     */
    public function allowedTaxonomyIds(User $user, string $axis = self::POSTS): ?array
    {
        return $this->isLimited($user, $axis) ? array_keys($this->read($user, $axis)['reach']) : null;
    }

    /** May the member write content of $axis whose primary category is $primary? */
    public function covers(User $user, ?Taxonomy $primary, string $axis = self::POSTS): bool
    {
        return $this->coversId($user, $primary?->id, $axis);
    }

    /**
     * May the member write this entry? A post: when its primary category is covered. A page (no
     * category at all): only a member who is not limited.
     */
    public function coversEntry(User $user, Entry $entry): bool
    {
        if (! $this->isLimited($user)) {
            return true;
        }

        return $entry->type === 'post' && $this->covers($user, $entry->primaryCategory());
    }

    /**
     * The sentence a limited member sees when a write falls outside their limits of $axis, naming
     * the categories they may write in (in the site's default language).
     */
    public function refusal(User $user, string $axis = self::POSTS): string
    {
        $roots = $this->rootIds($user, $axis) ?? [];
        $locale = $this->locales->default();
        $names = [];
        foreach (TaxonomyTranslation::query()->whereIn('taxonomy_id', $roots)->orderBy('taxonomy_id')->get(['taxonomy_id', 'locale', 'name']) as $translation) {
            if (! isset($names[$translation->taxonomy_id]) || $translation->locale === $locale) {
                $names[$translation->taxonomy_id] = $translation->name;
            }
        }

        return __($axis === self::PRODUCTS ? 'catalog.category_scope_only' : 'entries.category_scope_only', ['categories' => implode(', ', $names)]);
    }

    /**
     * Narrow a query of users (`users`) to those who may write in every one of the post categories
     * $categoryIds on this site — the SQL form of coversId() for lists of people (approvers, who hears
     * of a post): no post limits here, a role at or above EXEMPT_LEVEL, or post limits reaching each
     * category (a null id — content without a category — reaches no limited member). Limits on
     * products play no part. A platform super_admin is matched only as far as their roles here reach,
     * like every other member list.
     *
     * @param  Builder<User>  $members
     */
    public function whereMayWriteIn(Builder $members, ?int ...$categoryIds): void
    {
        $site = $this->site->id();
        $userKey = $members->getModel()->getQualifiedKeyName();
        $reachable = ! in_array(null, $categoryIds, true);

        $members->where(function (Builder $who) use ($site, $userKey, $categoryIds, $reachable): void {
            $who->whereNotExists(fn (QueryBuilder $limit) => $limit->selectRaw('1')
                ->from('member_category_scopes')
                ->join('taxonomies as own', fn (JoinClause $join) => $join
                    ->on('own.id', '=', 'member_category_scopes.taxonomy_id')->on('own.site_id', '=', 'member_category_scopes.site_id'))
                ->where('member_category_scopes.site_id', $site)
                ->whereColumn('member_category_scopes.user_id', $userKey)
                ->where('own.vocabulary', self::POSTS))
                ->orWhereHas('roles', fn (Builder $role) => $role->where('level', '>=', self::EXEMPT_LEVEL));

            if ($reachable && $categoryIds !== []) {
                $who->orWhere(function (Builder $limited) use ($site, $userKey, $categoryIds): void {
                    foreach ($categoryIds as $categoryId) {
                        $limited->whereExists(fn (QueryBuilder $limit) => $limit->selectRaw('1')
                            ->from('member_category_scopes as mcs')
                            ->join('taxonomies as root', fn (JoinClause $join) => $join
                                ->on('root.id', '=', 'mcs.taxonomy_id')->on('root.site_id', '=', 'mcs.site_id'))
                            ->join('taxonomies as cat', 'cat.site_id', '=', 'mcs.site_id')
                            ->where('mcs.site_id', $site)
                            ->whereColumn('mcs.user_id', $userKey)
                            ->where('root.vocabulary', self::POSTS)
                            ->where('cat.id', $categoryId)
                            ->where(fn (QueryBuilder $reach) => $reach->whereColumn('cat.id', 'root.id')->orWhereRaw('cat.path <@ root.path')));
                    }
                });
            }
        });
    }

    /**
     * Narrow a query of entries (`entries`) to those the member may write — the SQL form of
     * coversEntry() for queues of work. Nothing changes for a member who is not limited.
     *
     * @param  Builder<Entry>  $entries
     */
    public function whereCovered(Builder $entries, User $user): void
    {
        $allowed = $this->allowedTaxonomyIds($user);
        if ($allowed === null) {
            return;
        }

        $site = $this->site->id();
        $entryKey = $entries->getModel()->getQualifiedKeyName();
        $entries->where($entries->getModel()->qualifyColumn('type'), 'post')
            ->whereExists(fn (QueryBuilder $primary) => $primary->selectRaw('1')
                ->from('entry_taxonomies')
                ->where('entry_taxonomies.site_id', $site)
                ->whereColumn('entry_taxonomies.entry_id', $entryKey)
                ->where('entry_taxonomies.position', 0)
                ->whereIn('entry_taxonomies.taxonomy_id', $allowed));
    }

    /** covers() for a category known only by id (a picked category, a pending change's target). */
    public function coversId(User $user, ?int $primaryId, string $axis = self::POSTS): bool
    {
        if (! $this->isLimited($user, $axis)) {
            return true;
        }
        if ($primaryId === null) {
            return false;
        }

        $read = $this->read($user, $axis);
        if (isset($read['reach'][$primaryId])) {
            return true;
        }

        // A category whose ltree path is missing is not reached above: walk its parents instead.
        // Only such a category is walked — any other miss is a real "no", answered without a query.
        if (! isset($this->pathless()[$primaryId])) {
            return false;
        }

        return array_intersect(TaxonomyTree::ancestorsOf($primaryId), $read['roots']) !== [];
    }

    /**
     * The members limited to one of $taxonomyIds on this site, with the highest role level each
     * holds here (0 for none), by name. Rows on the named categories, whatever their axis: each row
     * is typed by the very category it names.
     *
     * @param  list<int>  $taxonomyIds
     * @return list<array{id: int, name: string, level: int}>
     */
    public function membersLimitedTo(array $taxonomyIds): array
    {
        $site = $this->site->id();

        return $this->membersWithLevels(fn (Builder $members) => $members->whereExists(fn (QueryBuilder $limit) => $limit->selectRaw('1')
            ->from('member_category_scopes')
            ->where('member_category_scopes.site_id', $site)
            ->whereColumn('member_category_scopes.user_id', 'users.id')
            ->whereIn('member_category_scopes.taxonomy_id', $taxonomyIds)), $taxonomyIds !== []);
    }

    /**
     * The categories each of $invitationIds limits its new member to (without their descendants), by
     * invitation id, in one read for a whole page of invitations. An invitation without limits has no
     * entry.
     *
     * @param  list<int>  $invitationIds
     * @return array<int, list<int>>
     */
    public function invitationRootIdsOf(array $invitationIds): array
    {
        if ($invitationIds === []) {
            return [];
        }
        $roots = [];
        $rows = DB::table('invitation_category_scopes')->where('site_id', $this->site->id())->whereIn('invitation_id', $invitationIds)
            ->orderBy('invitation_id')->orderBy('taxonomy_id')->limit(1000)->get(['invitation_id', 'taxonomy_id']);
        foreach ($rows as $row) {
            $roots[Cast::int($row->invitation_id)][] = Cast::int($row->taxonomy_id);
        }

        return $roots;
    }

    /**
     * The invitations still open (neither accepted nor withdrawn; an expired one can be sent again)
     * that limit their new member to one of $taxonomyIds, with the highest level among the roles each
     * grants (0 for none), by address: who a category delete would have to move limits for.
     *
     * @param  list<int>  $taxonomyIds
     * @return list<array{id: int, name: string, level: int}>
     */
    public function openInvitationsLimitedTo(array $taxonomyIds): array
    {
        if ($taxonomyIds === []) {
            return [];
        }

        $site = $this->site->id();
        $rows = DB::table('invitations')
            ->where('invitations.site_id', $site)
            ->whereNull('invitations.accepted_at')
            ->whereNull('invitations.revoked_at')
            ->whereExists(fn (QueryBuilder $limit) => $limit->selectRaw('1')
                ->from('invitation_category_scopes')
                ->where('invitation_category_scopes.site_id', $site)
                ->whereColumn('invitation_category_scopes.invitation_id', 'invitations.id')
                ->whereIn('invitation_category_scopes.taxonomy_id', $taxonomyIds))
            ->selectRaw('invitations.id, invitations.email::text as email, (select coalesce(max(r.level), 0) from invitation_roles ir join roles r on r.id = ir.role_id and r.deleted_at is null where ir.site_id = invitations.site_id and ir.invitation_id = invitations.id) as level')
            ->orderBy('email')->orderBy('invitations.id')
            ->get();

        $found = [];
        foreach ($rows as $row) {
            $found[] = ['id' => Cast::int($row->id), 'name' => Cast::string($row->email), 'level' => Cast::int($row->level)];
        }

        return $found;
    }

    /**
     * Users picked by $where, by name, with the highest role level each holds on this site.
     *
     * @param  Closure(Builder<User>): mixed  $where
     * @return list<array{id: int, name: string, level: int}>
     */
    private function membersWithLevels(Closure $where, bool $any): array
    {
        if (! $any) {
            return [];
        }

        $members = User::query();
        $where($members);

        $found = [];
        foreach ($members->withMax('roles', 'level')->orderBy('name')->orderBy('id')->get(['id', 'name']) as $member) {
            $found[] = [
                'id' => $member->id,
                'name' => $member->name,
                'level' => Cast::int($member->getAttribute('roles_max_level')),
            ];
        }

        return $found;
    }

    /**
     * Serialise every change to the member's limits on this site (setting them, clearing them on a
     * role change) until the surrounding transaction ends. Call it inside a transaction, before
     * reading what the change depends on.
     */
    public function lockMember(User $user): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['category_scopes:'.$this->key($user)]);
    }

    /**
     * Add to a list's own query whether $user has limit rows of $axis on this site (column
     * HAS_LIMITS), so the list learns it without a query of its own; hand the value to
     * learnHasLimits().
     *
     * @param  Builder<Entry>  $rows
     * @param  list<string>  $columns  the row columns the list reads (all of them by default)
     */
    public function selectHasLimits(Builder $rows, User $user, array $columns = ['*'], string $axis = self::POSTS): void
    {
        $rows->select(array_map(fn (string $column): string => $rows->getModel()->qualifyColumn($column), $columns));
        [$sql, $bindings] = $this->hasLimitsColumn($user, $axis);
        $rows->selectRaw($sql, $bindings);
    }

    /**
     * The HAS_LIMITS column as SQL, for a list that builds its own select.
     *
     * @return array{0: literal-string, 1: list<mixed>}
     */
    public function hasLimitsColumn(User $user, string $axis = self::POSTS): array
    {
        return [
            'exists(select 1 from member_category_scopes join taxonomies as own on own.site_id = member_category_scopes.site_id and own.id = member_category_scopes.taxonomy_id'
                .' where member_category_scopes.site_id = ? and member_category_scopes.user_id = ? and own.vocabulary = ?) as '.self::HAS_LIMITS,
            [$this->site->id(), $user->getKey(), self::axis($axis)],
        ];
    }

    /**
     * Take the HAS_LIMITS value a list read (for the same $axis): a member without rows there is
     * remembered as not limited on it for this request (no query of the reader's own). Returns
     * whether rows exist.
     */
    public function learnHasLimits(User $user, mixed $hasLimits, string $axis = self::POSTS): bool
    {
        $has = $hasLimits === true || $hasLimits === 1 || $hasLimits === '1' || $hasLimits === 't' || $hasLimits === 'true';
        if (! $has) {
            $this->rows[$this->key($user).':'.self::axis($axis)] ??= ['roots' => [], 'reach' => []];
        }

        return $has;
    }

    /**
     * The members limited on this site whose reach a category move changes: their limits cover the
     * moved branch before ($before: the ids above it now) but not after ($after: the new parent and
     * the ids above it), or the other way round. Members whose limits sit inside the branch move
     * with it and are not concerned. Rows of every axis count: on a mixed tree a post row above a
     * product category changes reach too, and counting it more only asks more of the mover.
     *
     * @param  list<int>  $before
     * @param  list<int>  $after
     * @return list<array{id: int, name: string, level: int}>
     */
    public function membersReachChangedBy(array $before, array $after): array
    {
        $ids = array_values(array_unique([...$before, ...$after]));
        if ($ids === []) {
            return [];
        }

        $reach = [];
        foreach (DB::table('member_category_scopes')->where('site_id', $this->site->id())->whereIn('taxonomy_id', $ids)->get(['user_id', 'taxonomy_id']) as $row) {
            $user = Cast::int($row->user_id);
            $taxonomy = Cast::int($row->taxonomy_id);
            $reach[$user] ??= [false, false];
            $reach[$user][0] = $reach[$user][0] || in_array($taxonomy, $before, true);
            $reach[$user][1] = $reach[$user][1] || in_array($taxonomy, $after, true);
        }

        $changed = array_keys(array_filter($reach, static fn (array $sides): bool => $sides[0] !== $sides[1]));

        return $this->membersWithLevels(fn (Builder $members) => $members->whereKey($changed), $changed !== []);
    }

    /**
     * Every member limited on this site, with the categories their limits name and the highest
     * role level each holds here: for a screen that weighs many moves at once (the "Chuyển tới"
     * targets), which then applies membersReachChangedBy()'s rule to each candidate itself. Two
     * queries, whatever the number of candidates. Rows of every axis, as membersReachChangedBy().
     *
     * @return list<array{id: int, name: string, level: int, roots: list<int>}>
     */
    public function siteLimits(): array
    {
        $roots = [];
        foreach (DB::table('member_category_scopes')->where('site_id', $this->site->id())->orderBy('user_id')->orderBy('taxonomy_id')->get(['user_id', 'taxonomy_id']) as $row) {
            $roots[Cast::int($row->user_id)][] = Cast::int($row->taxonomy_id);
        }

        $limits = [];
        foreach ($this->membersWithLevels(fn (Builder $members) => $members->whereKey(array_keys($roots)), $roots !== []) as $member) {
            $limits[] = [...$member, 'roots' => $roots[$member['id']] ?? []];
        }

        return $limits;
    }

    /**
     * Serialise every change to these members' limits (see lockMember()), in id order so two
     * callers never wait on each other in a circle.
     *
     * @param  list<int>  $userIds
     */
    public function lockMembers(array $userIds): void
    {
        $userIds = array_values(array_unique($userIds));
        sort($userIds);
        foreach ($userIds as $id) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['category_scopes:'.$this->site->id().':'.$id]);
        }
    }

    /** Forget what was read, so a change written in this request is seen by the next check. */
    public function forget(): void
    {
        $this->rows = [];
        $this->exempt = [];
        $this->pathless = [];
    }

    /**
     * Forget which categories the limited members reach, once a write holds the post it waited for: a category may
     * have moved in or out of somebody's limits meanwhile, and the next check reads them anew. The next check of a
     * member with limits on record here (an owner's from before count too) is one more query, after each call: for
     * each post of a bulk run. A member who had none when this request asked costs none, and is still not limited.
     */
    public function forgetReach(): void
    {
        $this->rows = array_filter($this->rows, static fn (array $read): bool => $read['roots'] === []);
        $this->pathless = [];
    }

    /**
     * The site's categories whose ltree path is not written yet (normally none), read once per
     * request and only when a limited member's check misses.
     *
     * @return array<int, true>
     */
    private function pathless(): array
    {
        $site = $this->site->id();
        if (! isset($this->pathless[$site])) {
            $this->pathless[$site] = [];
            foreach (Taxonomy::query()->whereNull('path')->pluck('id') as $id) {
                $this->pathless[$site][Cast::int($id)] = true;
            }
        }

        return $this->pathless[$site];
    }

    /**
     * The member's scoped categories of $axis and every category they reach. The axis is read off
     * the row's own category (`t`), never off the reached ones (`d`): a post row on a post category
     * reaches its product children in the tree, and must not cover them as products. A LEFT JOIN on
     * the reached side: a row whose category has no path still counts (the member stays limited);
     * it reaches only itself.
     *
     * @return array{roots: list<int>, reach: array<int, true>}
     */
    private function read(User $user, string $axis): array
    {
        $axis = self::axis($axis);
        $key = $this->key($user).':'.$axis;
        if (isset($this->rows[$key])) {
            return $this->rows[$key];
        }

        $site = $this->site->id();
        $found = DB::select(<<<'SQL'
            SELECT s.taxonomy_id AS root_id, d.id AS reached_id
            FROM member_category_scopes AS s
            JOIN taxonomies AS t ON t.site_id = s.site_id AND t.id = s.taxonomy_id
            LEFT JOIN taxonomies AS d ON d.site_id = s.site_id AND d.path <@ t.path
            WHERE s.site_id = ? AND s.user_id = ? AND t.vocabulary = ?
            SQL, [$site, $user->getKey(), $axis]);

        $roots = [];
        $reach = [];
        foreach ($found as $row) {
            $row = (array) $row;
            $root = Cast::int($row['root_id'] ?? null);
            $roots[$root] = true;
            $reach[$root] = true;
            if (($row['reached_id'] ?? null) !== null) {
                $reach[Cast::int($row['reached_id'])] = true;
            }
        }

        return $this->rows[$key] = ['roots' => array_keys($roots), 'reach' => $reach];
    }

    /** $axis when it is one; anything else is a caller's bug, refused rather than read as "not limited". */
    private static function axis(string $axis): string
    {
        if (! self::isAxis($axis)) {
            throw new InvalidArgumentException("Members are not limited on the vocabulary [{$axis}].");
        }

        return $axis;
    }

    private function key(User $user): string
    {
        return $this->site->id().':'.Cast::int($user->getKey());
    }
}
