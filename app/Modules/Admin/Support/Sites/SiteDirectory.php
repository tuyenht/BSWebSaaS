<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Reads the platform's website list (design 04 "Website nền tảng"). `sites`, `domains`, `tenants`,
 * `plans` and `site_types` are platform-wide tables (D6, no RLS): the console reads across every
 * customer by design, behind its own permission, and never enters a tenant context.
 *
 * Built for 10,000+ websites:
 * - pages move by the last row seen, never by counting or skipping rows, in the order chosen (SORTS,
 *   board 04 «Sắp xếp»): newest first on the identity key alone (`sites.id`, which is creation order and
 *   unique, so two websites created in the same instant never tie; the primary key); the name A → Z in
 *   the Vietnamese alphabet (name COLLATE "vi-VN-x-icu", id; sites_name_vi_order_index); or by customer
 *   A → Z, a customer's websites by name (the customers walked on tenants_name_vi_order_index, each one's
 *   websites reached on sites_tenant_id_live_index and sorted among themselves). The URL carries that
 *   row's ulid, never its id, and the row's values are read again from the database;
 * - a page reads only the columns its rows show, then its customers, types and domains in one query
 *   each (eager loads), whatever the page size;
 * - the status groups and the counts of the type, plan and domain filters come from one GROUP BY over the
 *   websites matching the search (statuses x types x plans x domain states: a few dozen groups), summed
 *   here. The domain states come from one pass over `domains` joined to it: asked website by website the same
 *   answer took five times as long or more at 30,000 websites;
 * - the domain filter is the row badge's own rule (domainState) as EXISTS tests on the website's
 *   domains, each served by the (site_id, hostname) index.
 *
 * Search ignores diacritics and case (VietnameseFold) over the website's name (the trigram index on
 * sites.name) and its customer's name (the trigram index on tenants.name); a six-character text is
 * also tried as the website's code (unique), and a text with a dot as part of its addresses (the
 * trigram index on lower(domains.hostname), 2135_01_01_000000).
 */
final class SiteDirectory
{
    public const array STATUSES = ['active', 'provisioning', 'suspended', 'paused', 'archived'];

    /** @var list<int> */
    public const array PER_PAGE = [10, 20, 50];

    public const int SEARCH_MAX = 100;

    public const string SORT_NEW = 'new';

    public const string SORT_AZ = 'az';

    public const string SORT_CUSTOMER = 'kh';

    /** @var list<string> the orders the list offers; the first is the default (newest first) */
    public const array SORTS = [self::SORT_NEW, self::SORT_AZ, self::SORT_CUSTOMER];

    /** A name in the Vietnamese alphabet: word for word the indexes' collation, after the column. */
    private const string VI = ' collate "vi-VN-x-icu"';

    /**
     * The domain filter's options, in the board's order: the four states a row's badge says
     * (domainState), and `sub`, a website with no customer name of its own (only its platform address).
     */
    public const array DOMAIN_STATES = ['ip', 'wait', 'broken', 'stopped', 'sub'];

    /** A customer name of the website that serves it (not a spelling that only redirects): what domainState() reads. */
    private const string OWN_NAME = "domains.site_id = sites.id and domains.kind = 'custom' and not domains.is_redirect";

    /**
     * A website's own names, grouped, as the one option of the domain filter they fall in, by the rule of
     * domainState() and domainTest(): a DOMAIN_STATES key, or `ok` (every name fine, no option's). A website with
     * no name of its own has no group: `sub`.
     */
    private const string DOMAIN_STATE_SQL = 'case when bool_or(domains.verified_at is null and domains.failing_since is not null) then \'stopped\''
        ." when bool_or(domains.failing_since is not null) then 'broken'"
        ." when bool_or(domains.verified_at is null) then 'wait'"
        ." when bool_or(domains.pointing_method = 'a_record') then 'ip'"
        ." else 'ok' end";

    /** How many letters or digits in a row a trigram index can look up. */
    private const int TRIGRAM = 3;

    /**
     * How many candidate rows the console's search gathers from the indexes before it treats the search
     * as broad (matches()). Each costs a check of the folded name (15-20 µs), so at most about 20 ms.
     */
    private const int GATHER = 1000;

    /**
     * How many of the newest live websites a broad search walks, at most, for one page (matches()). A
     * search reaches the walk only after it overflowed GATHER, so at 100,000 websites about one in a
     * hundred matches and the window holds some twenty; when the matches all sit among old websites the
     * walk is wasted, at about 35 µs a website, before the full read (measured with 100,000 websites:
     * 72 ms for a window of 2,000, 165 ms for 5,000).
     */
    private const int WALK = 2000;

    /** Candidate rows per website counted, at most, before a count gives up on them (matchCountUpTo()). */
    private const int COUNT_SPREAD = 4;

    /** The address shown under a website's name (shownHost): its main name, else its first. */
    private const string SHOWN_HOST = '(select domains.hostname from domains where domains.site_id = sites.id order by domains.is_primary desc, domains.id asc limit 1)';

    /** What a page row needs from `sites`. */
    private const array PICKED = ['sites.id', 'sites.ulid', 'sites.tenant_id', 'sites.site_type_id', 'sites.name', 'sites.status', 'sites.created_at'];

    /** What a row reads of its domains: the address to show and open, and the state of the customer's own names. */
    public const array DOMAIN_COLUMNS = ['id', 'site_id', 'hostname', 'kind', 'is_primary', 'is_redirect', 'verified_at', 'failing_since', 'pointing_method'];

    /**
     * One page of websites in the order $sort (SORTS; anything else reads as the default), with the
     * list's counts under the same search.
     *
     * @param  list<int>  $types  site type ids
     * @param  list<int>  $plans  plan ids (the customer's plan)
     * @param  list<string>  $domains  DOMAIN_STATES keys: a website whose badge says one of them
     * @return array{rows: Collection<int, Site>, older: string|null, newer: string|null, groups: array<string, int>, types: array<int, int>, plans: array<int, int>, domains: array<string, int>}
     */
    public function page(string $search, string $status, array $types, array $plans, int $per, string $after, string $before, array $domains = [], string $sort = self::SORT_NEW): array
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : self::SORT_NEW;
        $anchorUlid = $before !== '' ? $before : $after;
        $newer = $before !== '';
        // the anchor's own values, read from the database (never from the URL); trashed or not: a row moved
        // to the trash after its page was shown still marks where it ended
        $anchor = $anchorUlid === '' ? null : DB::table('sites')->join('tenants', 'tenants.id', '=', 'sites.tenant_id')
            ->where('sites.ulid', $anchorUlid)->first(['sites.id', 'sites.name', 'sites.tenant_id', 'tenants.name as tenant_name']);
        if ($anchor === null) {
            $newer = false;
        }
        $domainTest = self::domainTest($domains);
        [$order, $seek, $seekBindings] = self::ordered($sort, $newer, $anchor);

        $rows = $this->filtered($search)
            ->when($status !== '', fn (Builder $w) => $w->where('sites.status', $status))
            ->when($types !== [], fn (Builder $w) => $w->whereIn('sites.site_type_id', $types))
            ->when($plans !== [], fn (Builder $w) => $w->whereIn('sites.tenant_id', Tenant::query()->withTrashed()->select('id')->whereIn('plan_id', $plans)))
            ->when($domainTest !== null, fn (Builder $w) => $w->whereRaw($domainTest ?? 'true'))
            // «Theo khách hàng» orders by the customer's name: its row comes in the page's statement
            ->when($sort === self::SORT_CUSTOMER, fn (Builder $w) => $w->join('tenants', 'tenants.id', '=', 'sites.tenant_id'))
            ->when($seek !== null, fn (Builder $w) => $w->whereRaw($seek ?? 'true', $seekBindings))
            ->select(self::PICKED)
            ->with([
                'tenant' => fn (BelongsTo $q) => $q->withTrashed()->select(['id', 'ulid', 'name', 'plan_id']),
                'siteType' => fn (BelongsTo $q) => $q->select(['id', 'key', 'label']),
                'domains' => fn (HasMany $q) => $q->select(self::DOMAIN_COLUMNS)->orderBy('id'),
            ])
            ->orderByRaw($order)
            ->limit($per + 1)
            ->get();

        if ($anchor !== null && $rows->isEmpty()) {
            // a page link gone stale (nothing older or newer any more): the first page
            return $this->page($search, $status, $types, $plans, $per, '', '', $domains, $sort);
        }

        $more = $rows->count() > $per;
        $rows = $rows->take($per);
        if ($newer) {
            $rows = $rows->reverse();
        }
        $rows = $rows->values();

        $hasOlder = $newer ? $rows->isNotEmpty() : $more;
        $hasNewer = $newer ? $more : $anchor !== null;

        return [
            'rows' => $rows,
            'older' => $hasOlder && $rows->isNotEmpty() ? $rows->last()->ulid : null,
            'newer' => $hasNewer && $rows->isNotEmpty() ? $rows->first()->ulid : null,
            ...$this->tally($this->groups($search), $types, $plans, $domains),
        ];
    }

    /**
     * The order's ORDER BY (read backward for the page before the anchor: every key and the comparison
     * flipped together) and the rows after the anchor in it, with that test's bindings (null: no anchor).
     *  - SORT_NEW: sites.id alone.
     *  - SORT_AZ: (name, id) as one row comparison, on sites_name_vi_order_index.
     *  - SORT_CUSTOMER: (customer name, customer id, website name, website id), all ascending. The full row
     *    comparison spans two tables, so no index can take it; it comes with the customers' pair compared
     *    on its own (>= the anchor's customer), which tenants_name_vi_order_index takes as its range.
     *
     * @return array{0: literal-string, 1: literal-string|null, 2: list<mixed>}
     */
    private static function ordered(string $sort, bool $backward, ?object $anchor): array
    {
        $site = 'sites.name'.self::VI;
        $customer = 'tenants.name'.self::VI;
        [$keys, $descending] = match ($sort) {
            self::SORT_AZ => [[$site, 'sites.id'], false],
            self::SORT_CUSTOMER => [[$customer, 'tenants.id', $site, 'sites.id'], false],
            default => [['sites.id'], true],
        };
        $way = $descending !== $backward ? ' desc' : ' asc';
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = $key.$way;
        }
        $order = implode(', ', $parts);
        if ($anchor === null) {
            return [$order, null, []];
        }
        $op = $descending !== $backward ? '<' : '>';
        $id = Cast::int($anchor->id ?? null);
        $name = Cast::string($anchor->name ?? null);

        return match ($sort) {
            self::SORT_AZ => [$order, "({$site}, sites.id) {$op} (?, ?)", [$name, $id]],
            self::SORT_CUSTOMER => [$order, "({$customer}, tenants.id) {$op}= (?, ?) and ({$customer}, tenants.id, {$site}, sites.id) {$op} (?, ?, ?, ?)",
                [Cast::string($anchor->tenant_name ?? null), Cast::int($anchor->tenant_id ?? null),
                    Cast::string($anchor->tenant_name ?? null), Cast::int($anchor->tenant_id ?? null), $name, $id]],
            default => [$order, "sites.id {$op} ?", [$id]],
        };
    }

    /**
     * The websites matching $search for the console's search, in the list's order (newest first, on the
     * identity key), after the website $after (a ulid; one that is no website continues nothing), each
     * with the address shown under its name (shownHost: its main name, else its first). Only a search an
     * index serves (looksUp()); nothing else. The same websites as filtered() finds, read so the cost does
     * not grow with the number of matches:
     * - one statement gathers at most GATHER candidates from the indexes (candidates()) and, when that is
     *   all of them, cuts the page from those (the usual, narrow search);
     * - a broader one walks the newest websites on the primary key and stops at the page's end (walked());
     *   with that many matches the page is near the top;
     * - and only when the walk's window holds too few, the indexes are read in full (indexed()).
     *
     * Accepted trade-off, kept for simple code: one page can pay all three, when a broad search's matches all
     * sit among old websites. The worst case is the old full read plus at most about 100 ms (the gather and the
     * walk); 131 ms was one measured case (100,000 websites, "phat 1": 23 + 72 + 56 ms, where the old single
     * read took 48 ms). Only a user with platform.sites.view or a super_admin reaches this code, through
     * the console's throttled search route, so the walk's rows are not reused to shorten the full read.
     *
     * @param  positive-int  $per
     * @return array{rows: list<Site>, older: string|null}
     */
    public function matches(string $search, int $per, string $after = ''): array
    {
        if (! self::looksUp($search)) {
            return ['rows' => [], 'older' => null];
        }
        $anchor = null;
        if ($after !== '') {
            // trashed or not: a row moved to the trash after its page was shown still marks where it ended
            $anchor = Site::query()->withTrashed()->where('ulid', $after)->value('id');
            if ($anchor === null) {
                return ['rows' => [], 'older' => null];
            }
            $anchor = Cast::int($anchor);
        }
        $rows = $this->gathered($search, $anchor, $per) ?? $this->walked($search, $anchor, $per) ?? $this->indexed($search, $anchor, $per);
        $shown = array_slice($rows, 0, $per);
        $last = $shown === [] ? null : $shown[array_key_last($shown)];

        return ['rows' => $shown, 'older' => count($rows) > $per && $last !== null ? $last->ulid : null];
    }

    /**
     * How many websites match $search, counted up to $cap + 1 at most (the console search's «100+»); 0 for
     * a search no index serves (looksUp()). The candidates are gathered up to COUNT_SPREAD × ($cap + 1)
     * rows, a website once per lookup that finds it: when they are all, or already more than $cap websites,
     * the count is read from them; only a search finding the same few websites many times over counts on
     * filtered() in full.
     *
     * @param  positive-int  $cap
     */
    public function matchCountUpTo(string $search, int $cap): int
    {
        if (! self::looksUp($search)) {
            return 0;
        }
        $bound = self::COUNT_SPREAD * ($cap + 1);
        [$union, $bindings] = $this->candidates($search, null);
        $row = (array) DB::selectOne("with g as materialized (select id from ({$union}) u limit ?) select count(*) as gathered, count(distinct id) as n from g", [...$bindings, $bound + 1]);
        $n = Cast::int($row['n'] ?? 0);
        if (Cast::int($row['gathered'] ?? 0) <= $bound || $n > $cap) {
            return min($n, $cap + 1);
        }
        $matches = $this->filtered($search)->toBase()->select('sites.id')->limit($cap + 1);

        return Cast::int(DB::query()->fromSub($matches, 'm')->count());
    }

    /**
     * The page of the narrow search: at most GATHER candidate rows from the indexes, and the page cut
     * from them, in one statement; null when there are more (the page could lie beyond them).
     *
     * @param  positive-int  $per
     * @return list<Site>|null
     */
    private function gathered(string $search, ?int $anchor, int $per): ?array
    {
        [$union, $bindings] = $this->candidates($search, $anchor);
        $found = DB::select('with g as materialized (select id from ('.$union.') u limit ?) '
            .'select c.gathered, p.* from (select count(*) as gathered from g) c left join lateral ('
            .'select sites.id, sites.ulid, sites.name, sites.status, '.self::SHOWN_HOST.' as shown_host from sites '
            .'where sites.id in (select id from g) order by sites.id desc limit ?) p on c.gathered <= ?',
            [...$bindings, self::GATHER + 1, $per + 1, self::GATHER]);
        $rows = array_map(static fn (mixed $row): array => (array) $row, $found);
        if (Cast::int($rows[0]['gathered'] ?? 0) > self::GATHER) {
            return null;
        }

        return self::hydrated(array_filter($rows, static fn (array $row): bool => ($row['id'] ?? null) !== null));
    }

    /**
     * The page of a broad search: the newest WALK live websites after the anchor, on the primary key,
     * each checked against every lookup (the cheap ones first) until the page is full; null when the
     * window holds fewer matches than a page. The customer and address checks are scalar subqueries on
     * purpose: an EXISTS here lets the planner fold the whole tenants or domains table into a hash first
     * (measured: 1 s over 50,000 customers), where a per-website check stops with the page.
     *
     * @param  positive-int  $per
     * @return list<Site>|null
     */
    private function walked(string $search, ?int $anchor, int $per): ?array
    {
        $needle = self::needle($search);
        $like = VietnameseFold::like($needle);
        $tests = [];
        $bindings = $anchor === null ? [] : [$anchor];
        if (self::codeShaped($needle)) {
            $tests[] = 'w.code = ?';
            $bindings[] = $needle;
        }
        $tests[] = VietnameseFold::sql('w.name').' LIKE ?';
        $bindings[] = $like;
        if (str_contains($needle, '.')) {
            $tests[] = 'coalesce((select true from domains where domains.site_id = w.id and lower(domains.hostname::text) LIKE ? limit 1), false)';
            $bindings[] = $like;
        }
        $tests[] = 'coalesce((select '.VietnameseFold::sql('tenants.name').' LIKE ? from tenants where tenants.id = w.tenant_id), false)';
        $bindings[] = $like;

        $found = DB::select('select sites.id, sites.ulid, sites.name, sites.status, '.self::SHOWN_HOST.' as shown_host from ('
            .'select w.id, w.ulid, w.name, w.status from (select id, ulid, name, status, code, tenant_id from sites '
            .'where deleted_at is null'.($anchor === null ? '' : ' and id < ?').' order by id desc limit '.self::WALK.') w '
            .'where '.implode(' or ', $tests).' order by w.id desc limit ?) sites order by sites.id desc',
            [...$bindings, $per + 1]);

        return count($found) > $per ? self::hydrated(array_map(static fn (mixed $row): array => (array) $row, $found)) : null;
    }

    /**
     * The page read on the indexes in full (filtered()), for a search too broad to gather and too thin
     * for the walk's window.
     *
     * @param  positive-int  $per
     * @return list<Site>
     */
    private function indexed(string $search, ?int $anchor, int $per): array
    {
        return array_values($this->filtered($search)
            ->when($anchor !== null, fn (Builder $w) => $w->where('sites.id', '<', Cast::int($anchor)))
            ->select(['sites.id', 'sites.ulid', 'sites.name', 'sites.status'])
            ->addSelect(['shown_host' => DB::table('domains')->select('hostname')->whereColumn('domains.site_id', 'sites.id')
                ->orderByDesc('is_primary')->orderBy('id')->limit(1)])
            ->orderBy('sites.id', 'desc')
            ->limit($per + 1)
            ->get()->all());
    }

    /**
     * The live websites (after the anchor) each lookup of filtered() finds, as one UNION ALL whose parts
     * each read their own index and hand over rows as they find them, so a LIMIT on it stops the reading
     * (a website comes once per lookup that finds it). The customer's and the address's lookups join
     * their website as a LATERAL part kept apart (OFFSET 0), so Postgres never builds a hash of all
     * websites or all matched customers first.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private function candidates(string $search, ?int $anchor): array
    {
        $needle = self::needle($search);
        $like = VietnameseFold::like($needle);
        $after = $anchor === null ? '' : ' and sites.id < ?';
        $at = $anchor === null ? [] : [$anchor];

        $parts = ['select sites.id from sites where sites.deleted_at is null'.$after.' and '.VietnameseFold::sql('sites.name').' LIKE ?'];
        $bindings = [...$at, $like];
        $parts[] = 'select s.id from tenants cross join lateral (select sites.id from sites where sites.tenant_id = tenants.id'
            .' and sites.deleted_at is null'.$after.' offset 0) s where '.VietnameseFold::sql('tenants.name').' LIKE ?';
        $bindings = [...$bindings, ...$at, $like];
        if (self::codeShaped($needle)) {
            $parts[] = 'select sites.id from sites where sites.deleted_at is null'.$after.' and sites.code = ?';
            $bindings = [...$bindings, ...$at, $needle];
        }
        if (str_contains($needle, '.')) {
            $parts[] = 'select s.id from domains cross join lateral (select sites.id from sites where sites.id = domains.site_id'
                .' and sites.deleted_at is null'.$after.' offset 0) s where lower(domains.hostname::text) LIKE ?';
            $bindings = [...$bindings, ...$at, $like];
        }

        return [implode(' union all ', $parts), $bindings];
    }

    /** A folded search that may be a website's code: six letters or digits. */
    private static function codeShaped(string $needle): bool
    {
        return preg_match('/^[0-9a-z]{6}$/', $needle) === 1;
    }

    /**
     * The rows read as websites, with only the page's columns (never the gathering's count).
     *
     * @param  array<array-key, array<array-key, mixed>>  $rows  id, ulid, name, status, shown_host
     * @return list<Site>
     */
    private static function hydrated(array $rows): array
    {
        $columns = array_flip(['id', 'ulid', 'name', 'status', 'shown_host']);

        return array_values(Site::hydrate(array_map(static fn (array $row): array => array_intersect_key($row, $columns), array_values($rows)))->all());
    }

    /**
     * Whether the console's search looks for websites at all: the text holds TRIGRAM letters or digits in
     * a row, what the trigram indexes on the names can look up (a website's code has six). A shorter one
     * would fold the name of every website and customer (no word index serves `sites.name`), so the
     * search leaves websites out; the websites list itself still reads it.
     */
    public static function looksUp(string $search): bool
    {
        return preg_match('/[\p{L}\p{Nd}]{'.self::TRIGRAM.'}/u', self::needle($search)) === 1;
    }

    /**
     * Every plan, in the catalog's order (sold ones and those no longer sold).
     *
     * @return Collection<int, Plan>
     */
    public function plans(): Collection
    {
        return Plan::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'key', 'name', 'is_active']);
    }

    /**
     * Every website type.
     *
     * @return Collection<int, SiteType>
     */
    public function types(): Collection
    {
        return SiteType::query()->orderBy('id')->get(['id', 'key', 'label']);
    }

    /** A website type's name in the screen's language (Vietnamese, then its key, when that one is missing). */
    public static function typeName(?SiteType $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $label = Cast::arr($type->getAttribute('label'));
        $name = $label[app()->getLocale()] ?? $label['vi'] ?? null;

        return is_string($name) && trim($name) !== '' ? $name : $type->key;
    }

    /**
     * The address a website is reached at: its main name once it is served, else its platform address.
     * Reads the website's eager-loaded domains (DOMAIN_COLUMNS).
     */
    public static function servedHost(Site $site): ?string
    {
        $primary = null;
        $platform = null;
        foreach ($site->domains as $domain) {
            if ($domain->verified_at === null || $domain->is_redirect) {
                continue;
            }
            if ($domain->is_primary) {
                $primary = $domain->hostname;
            }
            if ($platform === null && $domain->kind !== 'custom') {
                $platform = $domain->hostname;
            }
        }

        return $primary ?? $platform;
    }

    /**
     * The address shown under a website's name: its main name, else its first one.
     */
    public static function shownHost(Site $site): ?string
    {
        $first = null;
        foreach ($site->domains as $domain) {
            if ($domain->is_primary) {
                return $domain->hostname;
            }
            $first ??= $domain->hostname;
        }

        return $first;
    }

    /**
     * What a row says about the customer's own domain names, the most urgent first: a name no longer
     * served (`stopped`), one failing its daily check (`broken`, with the days it has failed), one
     * waiting to be pointed (`wait`), one pointed by the server's number (`ip`); null when none needs
     * a word. Read from the columns the domain engine keeps (DomainGroups reads the same ones).
     *
     * @return array{state: string, days: int}|null
     */
    public static function domainState(Site $site): ?array
    {
        $found = [];
        foreach ($site->domains as $domain) {
            if ($domain->kind !== 'custom' || $domain->is_redirect) {
                continue;
            }
            if ($domain->verified_at === null) {
                $found[$domain->failing_since !== null ? 'stopped' : 'wait'] = 0;
            } elseif ($domain->failing_since !== null) {
                $days = max(0, (int) floor($domain->failing_since->diffInSeconds(now(), false) / 86400));
                $found['broken'] = max($found['broken'] ?? 0, $days);
            } elseif ($domain->pointing_method === 'a_record') {
                $found['ip'] = 0;
            }
        }
        foreach (['stopped', 'broken', 'wait', 'ip'] as $state) {
            if (array_key_exists($state, $found)) {
                return ['state' => $state, 'days' => $found[$state]];
            }
        }

        return null;
    }

    /**
     * The domain filter as one SQL test on `sites` (null for no filter): the states chosen, OR-ed, each the
     * same rule as domainState() — a website's badge is its most urgent name (stopped, broken, wait, ip), so
     * each state is "has a name in it and none in a more urgent one". Only fixed text: the keys are
     * matched against DOMAIN_STATES, never put in the SQL.
     *
     * @param  list<string>  $states
     * @return literal-string|null
     */
    private static function domainTest(array $states): ?string
    {
        $has = self::hasOwnName(...);
        $stopped = 'domains.verified_at is null and domains.failing_since is not null';
        $tests = [
            'stopped' => $has($stopped),
            'broken' => $has('domains.verified_at is not null and domains.failing_since is not null').' and not '.$has($stopped),
            // stopped or broken: any failing streak
            'wait' => $has('domains.verified_at is null and domains.failing_since is null').' and not '.$has('domains.failing_since is not null'),
            'ip' => $has("domains.verified_at is not null and domains.failing_since is null and domains.pointing_method = 'a_record'")
                .' and not '.$has('(domains.verified_at is null or domains.failing_since is not null)'),
            'sub' => 'not exists (select 1 from domains where '.self::OWN_NAME.')',
        ];
        $chosen = array_values(array_intersect_key($tests, array_flip($states)));

        return $chosen === [] ? null : '(('.implode(') or (', $chosen).'))';
    }

    /**
     * Whether the website has a name of its own (OWN_NAME) passing $test.
     *
     * @param  literal-string  $test
     * @return literal-string
     */
    private static function hasOwnName(string $test): string
    {
        return 'exists (select 1 from domains where '.self::OWN_NAME.' and '.$test.')';
    }

    /** Typed, but too long a text is cut to SEARCH_MAX. */
    public static function needle(string $search): string
    {
        if (! mb_check_encoding($search, 'UTF-8')) {
            return '';
        }

        return VietnameseFold::text(trim(mb_substr(trim($search), 0, self::SEARCH_MAX)));
    }

    /**
     * Websites matching the search (every website when there is none).
     *
     * @return Builder<Site>
     */
    private function filtered(string $search): Builder
    {
        $query = Site::query();
        $needle = self::needle($search);
        if ($needle === '') {
            return $query;
        }

        $like = VietnameseFold::like($needle);
        // each condition is its own lookup, joined by UNION, so each is served by its own index
        $matching = Site::query()->withTrashed()->select('id')->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like])
            ->union(Site::query()->withTrashed()->select('id')->whereIn('tenant_id',
                Tenant::query()->withTrashed()->select('id')->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like])));
        if (self::codeShaped($needle)) {
            $matching->union(Site::query()->withTrashed()->select('id')->where('code', $needle));
        }
        if (str_contains($needle, '.')) {
            // through the website's own relation: an operator's search of the list by part of an address,
            // never a hostname turned into a website for a request (that stays with SiteResolver)
            $matching->union(Site::query()->withTrashed()->select('id')
                ->whereHas('domains', fn (Builder $q) => $q->whereRaw('lower(hostname::text) LIKE ?', [$like])));
        }

        return $query->whereIn('sites.id', $matching);
    }

    /**
     * How many websites match $search in each (status, type, customer plan, domain state): one GROUP BY.
     *
     * @return list<array{status: string, type: int|null, plan: int|null, domain: string, n: int}>
     */
    private function groups(string $search): array
    {
        // the table, as OWN_NAME: states only, no hostname is looked up here (that is SiteResolver's)
        $names = fn (QueryBuilder $w) => $w->from('domains')->where('kind', 'custom')->where('is_redirect', false)
            ->groupBy('site_id')->selectRaw('domains.site_id, '.self::DOMAIN_STATE_SQL.' as state');
        $rows = $this->filtered($search)
            ->toBase()
            ->leftJoinSub($names, 'names', 'names.site_id', '=', 'sites.id')
            ->leftJoin('tenants', 'tenants.id', '=', 'sites.tenant_id')
            ->selectRaw('sites.status, sites.site_type_id, tenants.plan_id, coalesce(names.state, \'sub\') as domain_state, count(*) as n')
            ->groupBy('sites.status', 'sites.site_type_id', 'tenants.plan_id', 'names.state')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $out[] = [
                'status' => Cast::string($row['status'] ?? ''),
                'type' => is_numeric($row['site_type_id'] ?? null) ? (int) $row['site_type_id'] : null,
                'plan' => is_numeric($row['plan_id'] ?? null) ? (int) $row['plan_id'] : null,
                'domain' => Cast::string($row['domain_state'] ?? ''),
                'n' => Cast::int($row['n'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Sums the groups the way the board counts: each status group within all three filters; each option
     * of a filter within the other two, whatever the status group and whatever is chosen in its own
     * filter (a filter's own counts never shrink to the group shown).
     *
     * @param  list<array{status: string, type: int|null, plan: int|null, domain: string, n: int}>  $rows
     * @param  list<int>  $types
     * @param  list<int>  $plans
     * @param  list<string>  $domains
     * @return array{groups: array<string, int>, types: array<int, int>, plans: array<int, int>, domains: array<string, int>}
     */
    private function tally(array $rows, array $types, array $plans, array $domains): array
    {
        // as domainTest(): a key it does not know filters nothing
        $domains = array_intersect($domains, self::DOMAIN_STATES);
        $groups = ['all' => 0] + array_fill_keys(self::STATUSES, 0);
        $byType = [];
        $byPlan = [];
        $byDomain = array_fill_keys(self::DOMAIN_STATES, 0);

        foreach ($rows as $row) {
            $domainOk = $domains === [] || in_array($row['domain'], $domains, true);
            $typeOk = $types === [] || ($row['type'] !== null && in_array($row['type'], $types, true));
            $planOk = $plans === [] || ($row['plan'] !== null && in_array($row['plan'], $plans, true));
            if ($planOk && $domainOk && $row['type'] !== null) {
                $byType[$row['type']] = ($byType[$row['type']] ?? 0) + $row['n'];
            }
            if ($typeOk && $domainOk && $row['plan'] !== null) {
                $byPlan[$row['plan']] = ($byPlan[$row['plan']] ?? 0) + $row['n'];
            }
            if ($typeOk && $planOk && array_key_exists($row['domain'], $byDomain)) {
                $byDomain[$row['domain']] += $row['n'];
            }
            if (! $typeOk || ! $planOk || ! $domainOk) {
                continue;
            }
            if (array_key_exists($row['status'], $groups)) {
                $groups[$row['status']] += $row['n'];
            }
            $groups['all'] += $row['n'];
        }

        return ['groups' => $groups, 'types' => $byType, 'plans' => $byPlan, 'domains' => $byDomain];
    }
}
