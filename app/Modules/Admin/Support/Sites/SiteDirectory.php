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
use Illuminate\Support\Facades\DB;

/**
 * Reads the platform's website list (design 04 "Website nền tảng"). `sites`, `domains`, `tenants`,
 * `plans` and `site_types` are platform-wide tables (D6, no RLS): the console reads across every
 * customer by design, behind its own permission, and never enters a tenant context.
 *
 * Built for 10,000+ websites:
 * - pages move by the last row seen, newest first, on the identity key alone (`sites.id`, which is
 *   creation order and unique, so two websites created in the same instant never tie), served by the
 *   primary key; never by counting or skipping rows. The URL carries that row's ulid, never its id;
 * - a page reads only the columns its rows show, then its customers, types and domains in one query
 *   each (eager loads), whatever the page size;
 * - the status groups and the type and plan filters' counts come from one GROUP BY over the
 *   websites matching the search (statuses x types x plans: a handful of groups), summed here.
 *
 * Search ignores diacritics and case (VietnameseFold) over the website's name (the trigram index on
 * sites.name) and its customer's name (the trigram index on tenants.name); a six-character text is
 * also tried as the website's code (unique), and a text with a dot as part of its addresses (the
 * domains of a website are few, and no address index serves a search inside a name).
 */
final class SiteDirectory
{
    public const array STATUSES = ['active', 'provisioning', 'suspended', 'archived'];

    /** @var list<int> */
    public const array PER_PAGE = [10, 20, 50];

    public const int SEARCH_MAX = 100;

    /** How many letters or digits in a row a trigram index can look up. */
    private const int TRIGRAM = 3;

    /** What a page row needs from `sites`. */
    private const array PICKED = ['sites.id', 'sites.ulid', 'sites.tenant_id', 'sites.site_type_id', 'sites.name', 'sites.status', 'sites.created_at'];

    /** What a row reads of its domains: the address to show and open, and the state of the customer's own names. */
    public const array DOMAIN_COLUMNS = ['id', 'site_id', 'hostname', 'kind', 'is_primary', 'is_redirect', 'verified_at', 'failing_since', 'pointing_method'];

    /**
     * One page of websites, newest first, with the list's counts under the same search.
     *
     * @param  list<int>  $types  site type ids
     * @param  list<int>  $plans  plan ids (the customer's plan)
     * @return array{rows: Collection<int, Site>, older: string|null, newer: string|null, groups: array<string, int>, types: array<int, int>, plans: array<int, int>}
     */
    public function page(string $search, string $status, array $types, array $plans, int $per, string $after, string $before): array
    {
        $anchorUlid = $before !== '' ? $before : $after;
        $newer = $before !== '';
        $anchor = $anchorUlid === '' ? null : Site::query()->withTrashed()->where('ulid', $anchorUlid)->value('id');
        if ($anchor === null) {
            $newer = false;
        }
        $direction = $newer ? 'asc' : 'desc';

        $rows = $this->filtered($search)
            ->when($status !== '', fn (Builder $w) => $w->where('sites.status', $status))
            ->when($types !== [], fn (Builder $w) => $w->whereIn('sites.site_type_id', $types))
            ->when($plans !== [], fn (Builder $w) => $w->whereIn('sites.tenant_id', Tenant::query()->withTrashed()->select('id')->whereIn('plan_id', $plans)))
            ->when($anchor !== null, fn (Builder $w) => $w->where('sites.id', $newer ? '>' : '<', Cast::int($anchor)))
            ->select(self::PICKED)
            ->with([
                'tenant' => fn (BelongsTo $q) => $q->withTrashed()->select(['id', 'ulid', 'name', 'plan_id']),
                'siteType' => fn (BelongsTo $q) => $q->select(['id', 'key', 'label']),
                'domains' => fn (HasMany $q) => $q->select(self::DOMAIN_COLUMNS)->orderBy('id'),
            ])
            ->orderBy('sites.id', $direction)
            ->limit($per + 1)
            ->get();

        if ($anchor !== null && $rows->isEmpty()) {
            // a page link gone stale (nothing older or newer any more): the first page
            return $this->page($search, $status, $types, $plans, $per, '', '');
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
            ...$this->tally($this->groups($search), $types, $plans),
        ];
    }

    /**
     * The websites matching $search for the console's search, in the list's order (newest first, on the
     * identity key), after the website $after (a ulid; one that is no website continues nothing), each
     * with the address shown under its name (shownHost: its main name, else its first): one statement,
     * the matches found as the list finds them. Only a search an index serves (looksUp()); nothing else.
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
        }
        $rows = $this->filtered($search)
            ->when($anchor !== null, fn (Builder $w) => $w->where('sites.id', '<', Cast::int($anchor)))
            ->select(['sites.id', 'sites.ulid', 'sites.name', 'sites.status'])
            ->addSelect(['shown_host' => DB::table('domains')->select('hostname')->whereColumn('domains.site_id', 'sites.id')
                ->orderByDesc('is_primary')->orderBy('id')->limit(1)])
            ->orderBy('sites.id', 'desc')
            ->limit($per + 1)
            ->get();
        $shown = array_values($rows->take($per)->all());
        $last = $shown === [] ? null : $shown[array_key_last($shown)];

        return ['rows' => $shown, 'older' => $rows->count() > $per && $last !== null ? $last->ulid : null];
    }

    /**
     * How many websites match $search, counted up to $cap + 1 at most (the console search's «100+»); 0 for
     * a search no index serves (looksUp()).
     *
     * @param  positive-int  $cap
     */
    public function matchCountUpTo(string $search, int $cap): int
    {
        if (! self::looksUp($search)) {
            return 0;
        }
        $matches = $this->filtered($search)->toBase()->select('sites.id')->limit($cap + 1);

        return Cast::int(DB::query()->fromSub($matches, 'm')->count());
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
        if (preg_match('/^[0-9a-z]{6}$/', $needle) === 1) {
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
     * How many websites match $search in each (status, type, customer plan): one GROUP BY.
     *
     * @return list<array{status: string, type: int|null, plan: int|null, n: int}>
     */
    private function groups(string $search): array
    {
        $rows = $this->filtered($search)->toBase()
            ->leftJoin('tenants', 'tenants.id', '=', 'sites.tenant_id')
            ->selectRaw('sites.status, sites.site_type_id, tenants.plan_id, count(*) as n')
            ->groupBy('sites.status', 'sites.site_type_id', 'tenants.plan_id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $out[] = [
                'status' => Cast::string($row['status'] ?? ''),
                'type' => is_numeric($row['site_type_id'] ?? null) ? (int) $row['site_type_id'] : null,
                'plan' => is_numeric($row['plan_id'] ?? null) ? (int) $row['plan_id'] : null,
                'n' => Cast::int($row['n'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Sums the groups the way the board counts: each status group within the chosen types and plans;
     * each type within the chosen plans and each plan within the chosen types, whatever the status
     * group (a filter's own counts never shrink to the group shown).
     *
     * @param  list<array{status: string, type: int|null, plan: int|null, n: int}>  $rows
     * @param  list<int>  $types
     * @param  list<int>  $plans
     * @return array{groups: array<string, int>, types: array<int, int>, plans: array<int, int>}
     */
    private function tally(array $rows, array $types, array $plans): array
    {
        $groups = ['all' => 0] + array_fill_keys(self::STATUSES, 0);
        $byType = [];
        $byPlan = [];

        foreach ($rows as $row) {
            $typeOk = $types === [] || ($row['type'] !== null && in_array($row['type'], $types, true));
            $planOk = $plans === [] || ($row['plan'] !== null && in_array($row['plan'], $plans, true));
            if ($planOk && $row['type'] !== null) {
                $byType[$row['type']] = ($byType[$row['type']] ?? 0) + $row['n'];
            }
            if ($typeOk && $row['plan'] !== null) {
                $byPlan[$row['plan']] = ($byPlan[$row['plan']] ?? 0) + $row['n'];
            }
            if (! $typeOk || ! $planOk) {
                continue;
            }
            if (array_key_exists($row['status'], $groups)) {
                $groups[$row['status']] += $row['n'];
            }
            $groups['all'] += $row['n'];
        }

        return ['groups' => $groups, 'types' => $byType, 'plans' => $byPlan];
    }
}
