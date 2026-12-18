<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Customers;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\ContactPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads the platform's customer list (design 03 "Khách hàng"). `tenants`, `users`, `sites` and
 * `plans` are platform-wide tables (D6, no RLS): the platform console reads across every customer
 * by design, behind its own permission, and never enters a tenant context.
 *
 * Built for 10,000+ customers:
 * - pages move by the last row seen, never by counting or skipping rows, in the order chosen (SORTS,
 *   board 03 «Sắp xếp»): newest first (created_at, id; tenants_listing_order_index), the name A → Z in
 *   the Vietnamese alphabet (name COLLATE "vi-VN-x-icu", id; tenants_name_vi_order_index), or most live
 *   websites first, then the name, then id (live_site_count, kept by a trigger on sites;
 *   tenants_live_site_count_order_index). The URL carries that row's ulid, never its id, and the row's
 *   values are read again from the database;
 * - the owner's name and email come in the page's own query (a join on tenants.owner_user_id),
 *   and the live-site count as a sub-select per row of the page — no query per row;
 * - group and plan counts come from one GROUP BY over the same matches, in the page's statement.
 *
 * Search ignores diacritics and case (VietnameseFold) over the customer's name and its owner's
 * name and email, through the trigram indexes on those folded expressions (tenants:
 * 2044_01_01_000000; users: 2039_01_01_000100), anywhere in the text. A trigram index needs three
 * letters or digits in a row, so a shorter search ("an", "hà", "a b") looks for a customer or
 * owner name with a word starting with each part instead ("an" finds "Cơ khí An Vinh", not
 * "Thanh"; emails are not words), through the word indexes on the same folded names
 * (2044_01_01_000000): a trigram index can find word starts too, but checks every row it found
 * again with the fold (about 300 ms for 20,000 matches). The customer's code ("KH-000123", "000123" or "123"; prefix and
 * padding from config/customers.php) is matched exactly on customer_no, at any length. A search
 * written as a phone number (digits, spaces and `+ - . ( )` only, three digits or more, however
 * short its groups: "0901", "234 567", "09 01 23") also looks for the customer's contact phone
 * anywhere in its digits (a leading 0 is the home country code, ContactPhone::searchDigits, or a
 * piece from inside the number), through a trigram index on the phone (2047_01_01_000000). Text
 * with no letter or digit at all is no search: the list stays as it is and says so.
 */
final class CustomerDirectory
{
    public const array STATUSES = ['active', 'suspended'];

    /** How long the whole list's status counts behind a search are reused (baseCounts). */
    public const int BASE_COUNTS_SECONDS = 30;

    /** @var list<int> */
    public const array PER_PAGE = [10, 20, 50];

    public const int SEARCH_MAX = 100;

    public const string SORT_NEW = 'new';

    public const string SORT_AZ = 'az';

    public const string SORT_SITES = 'sites';

    /** @var list<string> the orders the list offers; the first is the default (newest first) */
    public const array SORTS = [self::SORT_NEW, self::SORT_AZ, self::SORT_SITES];

    /** A name in the Vietnamese alphabet: word for word the indexes' collation, after the column. */
    private const string VI = ' collate "vi-VN-x-icu"';

    /** What a page row needs from `tenants`, what the matches of a search carry, and every order's columns. */
    private const array PICKED = ['tenants.id', 'tenants.ulid', 'tenants.name', 'tenants.status', 'tenants.plan_id',
        'tenants.created_at', 'tenants.owner_user_id', 'tenants.deleted_at', 'tenants.live_site_count'];

    /** How many letters or digits in a row a trigram index can look up. */
    private const int TRIGRAM = 3;

    /** The most parts of a short search looked up at word starts (each is a scan of the word indexes). */
    public const int MAX_PARTS = 5;

    /**
     * One page of customers in the order $sort (SORTS; anything else reads as the default), with the
     * list's counts under the same search.
     *
     * One statement when searching: the customers matching the search are found once (a
     * MATERIALIZED CTE, with the columns a page row needs), then both counted and paged from there,
     * never by joining them back to `tenants` (that read the whole table again). With no search, the page and the
     * counts read the table directly (two statements, each cheaper than gathering everyone). A wide search spends most of its time finding them (the
     * trigram index checks every matched row again with the fold), so a second statement for the
     * counts would double it.
     *
     * `base` is the status groups with neither the search nor the plans (the "N trong M" totals)
     * when they came from the same GROUP BY as `counts` (no search), else null: counts('', [])
     * gives them then.
     *
     * @param  list<string>  $plans  plan keys
     * @return array{rows: Collection<int, Tenant>, older: string|null, newer: string|null, counts: array{groups: array{all: int, active: int, suspended: int}, plans: array<int, int>}, base: array{all: int, active: int, suspended: int}|null}
     */
    public function page(string $search, string $status, array $plans, int $per, string $after, string $before, string $sort = self::SORT_NEW): array
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : self::SORT_NEW;
        $keys = self::orderKeys($sort, 'tenants');
        $anchorUlid = $before !== '' ? $before : $after;
        $newer = $before !== '';
        // the anchor's own values, read from the database (never from the URL): where the page starts
        $anchor = $anchorUlid === '' ? null : Tenant::query()->where('ulid', $anchorUlid)->first(['id', 'created_at', 'name', 'live_site_count']);
        if ($anchor === null) {
            $newer = false;
        }

        $searching = self::searches($search);
        // the plans as their ids, not a subquery: with the ids written in, the planner knows how
        // many customers each plan holds and keeps the ordered index read; behind a subquery it
        // guessed from sampled statistics and at times read the whole plan to sort it
        $chosen = $this->planIds($plans);
        $order = self::orderSql($keys, $newer);
        // the page's rows are picked from tenants alone, then joined to their owners: joining first
        // made the planner hash every member before sorting (about 50 ms at 50,000)
        $seeks = $anchor === null ? [null] : self::seek($keys, self::anchorValues($sort, $anchor), $newer);
        $picked = self::picked($searching, $status, $chosen, $seeks[0], $order, $per);
        if (count($seeks) > 1) {
            // an order with keys running both ways («Nhiều website trước»: the count down, the name up) has
            // no single row comparison: one branch per run of keys, each a range of the index, then the
            // page's rows from both
            foreach (array_slice($seeks, 1) as $seek) {
                $picked->unionAll(self::picked($searching, $status, $chosen, $seek, $order, $per));
            }
            $picked = Tenant::query()->fromSub($picked, 'tenants')->orderByRaw($order)->limit($per + 1);
        }
        $page = Tenant::query()->fromSub($picked, 'tenants')
            ->leftJoin('users', 'users.id', '=', 'tenants.owner_user_id')
            ->select(['tenants.id', 'tenants.ulid', 'tenants.name', 'tenants.status', 'tenants.plan_id', 'tenants.created_at',
                'tenants.live_site_count', 'users.name as owner_name', 'users.email as owner_email'])
            ->withCount('sites')
            ->orderByRaw($order);

        if ($searching) {
            $matches = $this->filtered($search)->toBase()->select(self::PICKED);
            // the counts row is always there; the page joins it, and may be empty
            $sql = 'with customer_matches as materialized ('.$matches->toSql().') '
                .'select c.match_counts, p.* from (select json_agg(g) as match_counts from '
                .'(select status, plan_id, count(*) as n from customer_matches group by status, plan_id) as g) as c '
                .'left join lateral ('.$page->toSql().') as p on true '
                .'order by '.self::orderSql(self::orderKeys($sort, 'p'), $newer);
            $read = Tenant::fromQuery($sql, [...$matches->getBindings(), ...$page->getBindings()]);
            $first = $read->first();
            $tally = is_string($first?->getAttribute('match_counts')) ? json_decode($first->getAttribute('match_counts'), true) : [];
            $counts = $this->tally(is_array($tally) ? $tally : [], $chosen);
            $base = null;
            $rows = $read->filter(fn (Tenant $t): bool => $t->getKey() !== null)
                ->each(fn (Tenant $t) => $t->offsetUnset('match_counts'));
        } else {
            // no search: every customer matches, so the matches are not gathered first (that alone
            // cost about 80 ms at 50,000); the page and one GROUP BY read the table directly, and
            // that GROUP BY gives the totals with no plan chosen too
            $rows = $page->get();
            $groups = $this->groups('');
            $counts = $this->tally($groups, $chosen);
            $base = $chosen === null ? $counts['groups'] : $this->tally($groups, null)['groups'];
        }

        if ($anchor !== null && $rows->isEmpty()) {
            // a page link gone stale (nothing older or newer any more): the first page
            return $this->page($search, $status, $plans, $per, '', '', $sort);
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
            'counts' => $counts,
            'base' => $base,
        ];
    }

    /**
     * The page's rows of one branch, picked from tenants alone (or the search's matches), in the order,
     * after the anchor when $seek says how.
     *
     * @param  list<int>|null  $chosen  the chosen plans' ids, null when none is chosen
     * @param  array{0: literal-string, 1: list<mixed>}|null  $seek
     * @param  literal-string  $order
     * @return Builder<Tenant>
     */
    private static function picked(bool $searching, string $status, ?array $chosen, ?array $seek, string $order, int $per): Builder
    {
        $query = Tenant::query()
            ->when($searching, fn (Builder $w) => $w->from('customer_matches', 'tenants'))
            ->when($status !== '', fn (Builder $w) => $w->where('tenants.status', $status))
            ->when($chosen !== null, fn (Builder $w) => $w->whereIn('tenants.plan_id', $chosen ?? []));
        if ($seek !== null) {
            $query->whereRaw($seek[0], $seek[1]);
        }

        return $query->select(self::PICKED)->orderByRaw($order)->limit($per + 1);
    }

    /**
     * The keys of an order on the table aliased $t, each its SQL, whether it runs descending, and how its
     * anchor value is bound. Always ending on id, so no two rows tie.
     *
     * @param  literal-string  $t
     * @return list<array{0: literal-string, 1: bool, 2: literal-string}>
     */
    private static function orderKeys(string $sort, string $t): array
    {
        return match ($sort) {
            self::SORT_AZ => [[$t.'.name'.self::VI, false, '?'], [$t.'.id', false, '?']],
            self::SORT_SITES => [[$t.'.live_site_count', true, '?'], [$t.'.name'.self::VI, false, '?'], [$t.'.id', false, '?']],
            // a customer with no created_at sorts as the oldest, so it still pages (a NULL in the row
            // comparison would make every page after it empty)
            default => [['coalesce('.$t.".created_at, '-infinity')", true, "coalesce(?::timestamptz, '-infinity')"], [$t.'.id', true, '?']],
        };
    }

    /**
     * The anchor's values for the order's keys, in the keys' order.
     *
     * @return list<mixed>
     */
    private static function anchorValues(string $sort, Tenant $anchor): array
    {
        return match ($sort) {
            self::SORT_AZ => [$anchor->getAttribute('name'), $anchor->getKey()],
            self::SORT_SITES => [$anchor->getAttribute('live_site_count'), $anchor->getAttribute('name'), $anchor->getKey()],
            default => [$anchor->getRawOriginal('created_at'), $anchor->getKey()],
        };
    }

    /**
     * ORDER BY for the keys, read forward, or backward for the page before the anchor (every key flipped).
     *
     * @param  list<array{0: literal-string, 1: bool, 2: literal-string}>  $keys
     * @return literal-string
     */
    private static function orderSql(array $keys, bool $backward): string
    {
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = $key[0].($key[1] !== $backward ? ' desc' : ' asc');
        }

        return implode(', ', $parts);
    }

    /**
     * The rows after the anchor in the order (before it, read backward), as one condition per run of keys
     * going the same way: the run as a row comparison, every earlier key equal to the anchor's. One run
     * (newest first, name A → Z) is one condition; «Nhiều website trước» (count down, then name and id up)
     * is two, the anchor's count after its name and the lower counts, which together are exactly the rows
     * after it, each an index range. Bindings only for the values.
     *
     * @param  list<array{0: literal-string, 1: bool, 2: literal-string}>  $keys
     * @param  list<mixed>  $values
     * @return list<array{0: literal-string, 1: list<mixed>}>
     */
    private static function seek(array $keys, array $values, bool $backward): array
    {
        $runs = [];
        foreach ($keys as $i => $key) {
            if ($runs === [] || $keys[$runs[array_key_last($runs)][0]][1] !== $key[1]) {
                $runs[] = [$i];
            } else {
                $runs[array_key_last($runs)][] = $i;
            }
        }

        $out = [];
        $equal = [];
        $equalBindings = [];
        foreach ($runs as $run) {
            $columns = [];
            $bound = [];
            $bindings = $equalBindings;
            foreach ($run as $i) {
                $columns[] = $keys[$i][0];
                $bound[] = $keys[$i][2];
                $bindings[] = $values[$i] ?? null;
            }
            $op = $keys[$run[0]][1] !== $backward ? '<' : '>';
            $out[] = [implode(' and ', [...$equal, '('.implode(', ', $columns).') '.$op.' ('.implode(', ', $bound).')']), $bindings];
            foreach ($run as $i) {
                $equal[] = $keys[$i][0].' = '.$keys[$i][2];
                $equalBindings[] = $values[$i] ?? null;
            }
        }

        return $out;
    }

    /**
     * The status groups of the whole list (no search, no plans): the "M" of a search's "N trong
     * M". A count over every customer (about 9 ms at 50,000), so it is read once per
     * BASE_COUNTS_SECONDS for every search typed, not on each keystroke; a customer added or
     * suspended meanwhile shows in it at the latest that much later. The key carries a version:
     * a value cached in another shape by an earlier deploy must never be read as this one.
     *
     * @return array{all: int, active: int, suspended: int}
     */
    public function baseCounts(): array
    {
        try {
            /** @var array{all: int|string, active: int|string, suspended: int|string} $groups */
            $groups = Cache::remember('admin:customers:base-counts:v1', self::BASE_COUNTS_SECONDS, fn (): array => $this->counts('', [])['groups']);
        } catch (QueryException $e) {
            throw $e;
        } catch (Throwable $e) {
            // the cache store is down: count live rather than fail the list
            report($e);
            $groups = $this->counts('', [])['groups'];
        }

        // a cache store may hand numbers back as strings
        return ['all' => (int) $groups['all'], 'active' => (int) $groups['active'], 'suspended' => (int) $groups['suspended']];
    }

    /**
     * The list's counts under the search alone (no page): the status groups with neither the
     * search nor the plans give the "N trong M" totals.
     *
     * @param  list<string>  $plans  plan keys
     * @return array{groups: array{all: int, active: int, suspended: int}, plans: array<int, int>}
     */
    public function counts(string $search, array $plans): array
    {
        return $this->tally($this->groups($search), $this->planIds($plans));
    }

    /**
     * The customers matching $search for the console's search, in the list's order (newest first, the id
     * breaking a tie), after the customer $after (a ulid; one that is no customer continues nothing), each
     * with its owner's name and email: one statement, the matches found as the list finds them. Nothing
     * when $search does not narrow the list.
     *
     * @param  positive-int  $per
     * @return array{rows: list<Tenant>, older: string|null}
     */
    public function matches(string $search, int $per, string $after = ''): array
    {
        if (! self::searches($search)) {
            return ['rows' => [], 'older' => null];
        }
        $anchor = null;
        if ($after !== '') {
            // trashed or not: a row moved to the trash after its page was shown still marks where it ended
            $anchor = Tenant::query()->withTrashed()->where('ulid', $after)->first(['id', 'created_at']);
            if ($anchor === null) {
                return ['rows' => [], 'older' => null];
            }
        }
        $picked = $this->filtered($search)
            ->when($anchor !== null, fn (Builder $w) => $w->whereRaw(
                "(coalesce(tenants.created_at, '-infinity'), tenants.id) < (coalesce(?::timestamptz, '-infinity'), ?)",
                [$anchor?->getRawOriginal('created_at'), $anchor?->getKey()],
            ))
            ->select(self::PICKED)
            ->orderByRaw("coalesce(tenants.created_at, '-infinity') desc")->orderBy('tenants.id', 'desc')
            ->limit($per + 1);
        $rows = Tenant::query()->fromSub($picked, 'tenants')
            ->leftJoin('users', 'users.id', '=', 'tenants.owner_user_id')
            ->select(['tenants.id', 'tenants.ulid', 'tenants.name', 'tenants.status', 'tenants.created_at',
                'users.name as owner_name', 'users.email as owner_email'])
            ->orderByRaw("coalesce(tenants.created_at, '-infinity') desc")->orderBy('tenants.id', 'desc')
            ->get();
        $shown = array_values($rows->take($per)->all());
        $last = $shown === [] ? null : $shown[array_key_last($shown)];

        return ['rows' => $shown, 'older' => $rows->count() > $per && $last !== null ? $last->ulid : null];
    }

    /**
     * How many customers match $search, counted up to $cap + 1 at most (the console search's «100+»); 0
     * when $search does not narrow the list.
     *
     * @param  positive-int  $cap
     */
    public function matchCountUpTo(string $search, int $cap): int
    {
        if (! self::searches($search)) {
            return 0;
        }
        $matches = $this->filtered($search)->toBase()->select('tenants.id')->limit($cap + 1);

        return Cast::int(DB::query()->fromSub($matches, 'm')->count());
    }

    /**
     * How many customers match $search in each (status, plan): one GROUP BY.
     *
     * @return list<array<array-key, mixed>>
     */
    private function groups(string $search): array
    {
        $rows = $this->filtered($search)->toBase()
            ->selectRaw('tenants.status, tenants.plan_id, count(*) as n')->groupBy('tenants.status', 'tenants.plan_id')->get();

        return array_values($rows->map(fn (object $row): array => (array) $row)->all());
    }

    /**
     * The ids of the chosen plans, null when none is chosen.
     *
     * @param  list<string>  $plans  plan keys
     * @return list<int>|null
     */
    private function planIds(array $plans): ?array
    {
        return $plans === [] ? null
            : array_values(array_map(fn (mixed $id): int => Cast::int($id), Plan::query()->whereIn('key', $plans)->pluck('id')->all()));
    }

    /**
     * Sums the (status, plan) groups: how many customers each status group holds within the
     * chosen plans (all plans when none is chosen), and how many each plan holds whatever the plan
     * filter (the plan filter's own counts). The groups are few (statuses x plans).
     *
     * @param  array<array-key, mixed>  $rows  {status, plan_id, n} each
     * @param  list<int>|null  $chosen  the chosen plans' ids, null when none is chosen
     * @return array{groups: array{all: int, active: int, suspended: int}, plans: array<int, int>}
     */
    private function tally(array $rows, ?array $chosen): array
    {
        $groups = ['all' => 0, 'active' => 0, 'suspended' => 0];
        $byPlan = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $status = is_string($row['status'] ?? null) ? $row['status'] : '';
            $plan = is_numeric($row['plan_id'] ?? null) ? (int) $row['plan_id'] : null;
            $n = is_numeric($row['n'] ?? null) ? (int) $row['n'] : 0;
            if ($plan !== null) {
                $byPlan[$plan] = ($byPlan[$plan] ?? 0) + $n;
            }
            if ($chosen !== null && ($plan === null || ! in_array($plan, $chosen, true))) {
                continue;
            }
            if (array_key_exists($status, $groups)) {
                $groups[$status] += $n;
            }
            $groups['all'] += $n;
        }

        return ['groups' => $groups, 'plans' => $byPlan];
    }

    /**
     * Every plan, in the catalog's order: the sold ones and those no longer sold (still held by
     * some customers).
     *
     * @return Collection<int, Plan>
     */
    public function plans(): Collection
    {
        return Plan::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'key', 'name', 'is_active']);
    }

    /** Whether $search narrows the list: false when it is empty or has no letter or digit. */
    public static function searches(string $search): bool
    {
        return self::parts(self::needle($search)) !== [];
    }

    /** Typed, but with no letter or digit to look for: the list says what to type. */
    public static function unsearchable(string $search): bool
    {
        return self::needle($search) !== '' && ! self::searches($search);
    }

    /**
     * Customers matching the search (every customer when it does not narrow, see searches()).
     *
     * @return Builder<Tenant>
     */
    private function filtered(string $search): Builder
    {
        $query = Tenant::query();
        if (! self::searches($search)) {
            return $query;
        }

        $needle = self::needle($search);
        $number = self::customerNo($needle);
        $byCode = $number === null ? null : Tenant::query()->select('id')->where('customer_no', $number);

        $phone = self::phoneFragments($search);
        if (! self::wordy($needle)) {
            // too short for a trigram: word starts, on the word indexes
            [$from, $bindings] = self::wordStarts($needle, $number, $phone);

            return $query->fromRaw($from, $bindings);
        }

        $like = VietnameseFold::like($needle);
        // Each condition is its own lookup, joined by UNION, so each is served by its own index
        // (the customer's name, the owner's name, the owner's email, then the owner's customers,
        // and the customer's number when the search reads as a code). Written as one OR across
        // tenants and users, no index serves it, and the name of every customer is folded on each
        // search (about 10 µs a row with this letter table).
        $owners = User::query()->select('id')->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like])
            ->union(User::query()->select('id')->whereRaw('lower(email) LIKE ?', [$like]));
        $matching = Tenant::query()->select('id')->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like])
            ->union(Tenant::query()->select('id')->whereIn('owner_user_id', $owners));
        if ($byCode !== null) {
            $matching->union($byCode);
        }
        foreach ($phone as $fragment) {
            $matching->union(Tenant::query()->select('id')->where('contact_phone', 'like', '%'.$fragment.'%'));
        }

        return $query->whereIn('tenants.id', $matching);
    }

    /**
     * A search too short for a trigram: the customers with a word starting with each part of the
     * needle in their own name or their owner's, on the word indexes (VietnameseFold::words), and
     * the customer with that number, and, for a search written as a phone number ("09 01 23"),
     * the customers with those digits in their phone. Such a search often matches a large share of
     * the customers, so each lookup returns the rows themselves, and the lookups never overlap (by
     * the owner; by the customer's own name, owner not matched; by code, neither; by phone, none of
     * those): gathering ids first and
     * reading those customers again cost a pass over the whole table, and dropping duplicates
     * (UNION) hashed every row matched, spilling to disk at 50,000. The owners matched are read
     * once (a MATERIALIZED CTE), as both lookups use them. Measured at 50,000 (median of five):
     * 25-27 ms when two fifths of the customers match by name; about 205 ms when every owner
     * matches (the owners are hashed twice), within the wide-search budget. Leaving the customers
     * found by name out of the owner lookup instead measured 37-49 and 91-99 ms. Deleted customers
     * go in the caller's scope.
     *
     * @param  list<string>  $phone  the digits to look for in the phones (phoneFragments)
     * @return array{0: literal-string, 1: list<int|string>} the FROM expression, aliased "tenants", and its bindings
     */
    private static function wordStarts(string $needle, ?int $number, array $phone): array
    {
        $words = VietnameseFold::words('name')." @@ to_tsquery('simple', ?)";
        // each part is a prefix scan on the word indexes: repeats add nothing, and more than
        // MAX_PARTS would only add work (the first ones narrow the list)
        $parts = array_slice(array_values(array_unique(self::parts($needle))), 0, self::MAX_PARTS);
        $prefixes = implode(' & ', array_map(fn (string $part): string => $part.':*', $parts));
        $columns = implode(', ', self::PICKED);
        $notCode = $number === null ? '' : ' and tenants.customer_no <> ?';
        $code = $number === null ? [] : [$number];

        $sql = "with owners as materialized (select id from users where {$words}) "
            ."select {$columns} from tenants where tenants.owner_user_id in (select id from owners){$notCode} "
            ."union all select {$columns} from tenants where {$words}"
            ." and (tenants.owner_user_id is null or tenants.owner_user_id not in (select id from owners)){$notCode}"
            .($number === null ? '' : " union all select {$columns} from tenants where tenants.customer_no = ?")
            .($phone === [] ? '' : " union all select {$columns} from tenants where ("
                .implode(' or ', array_fill(0, count($phone), 'tenants.contact_phone like ?')).')'
                .' and (tenants.owner_user_id is null or tenants.owner_user_id not in (select id from owners))'
                ." and not ({$words}){$notCode}");

        /** @var literal-string $from built from constants only; the needle goes in the bindings */
        $from = "({$sql}) as tenants";

        $phones = array_map(fn (string $fragment): string => '%'.$fragment.'%', $phone);

        return [$from, [$prefixes, ...$code, $prefixes, ...$code, ...$code, ...($phone === [] ? [] : [...$phones, $prefixes, ...$code])]];
    }

    private static function needle(string $search): string
    {
        if (! mb_check_encoding($search, 'UTF-8')) {
            return '';
        }

        return VietnameseFold::text(trim(mb_substr(trim($search), 0, self::SEARCH_MAX)));
    }

    /** At least TRIGRAM letters or digits in a row: what a trigram index can look up. */
    private static function wordy(string $needle): bool
    {
        return preg_match('/[\p{L}\p{Nd}]{'.self::TRIGRAM.'}/u', $needle) === 1;
    }

    /**
     * The runs of letters and decimal digits in the folded needle ("an-v." → an, v): what a short
     * search looks for at the start of words. Only what PostgreSQL's parser keeps as a word ("½" and
     * "²" it drops, so they are no part), so each is safe in a tsquery and none is lost.
     *
     * @return list<string>
     */
    private static function parts(string $needle): array
    {
        return preg_match_all('/[\p{L}\p{Nd}]+/u', $needle, $m) > 0 ? $m[0] : [];
    }

    /**
     * The digits a search written as a phone number looks for in the customers' phones: as
     * ContactPhone::searchDigits reads them ("0901" → "84901"), and as typed when they start with
     * one 0, which may also be a piece from inside the number ("0567" in +84901230567).
     *
     * @return list<string>
     */
    private static function phoneFragments(string $search): array
    {
        $digits = ContactPhone::searchDigits(trim($search));
        if ($digits === null) {
            return [];
        }
        $typed = (string) preg_replace('/\D/', '', $search);

        return str_starts_with($typed, '0') && ! str_starts_with($typed, '00') && $typed !== $digits ? [$digits, $typed] : [$digits];
    }

    /**
     * The customer number when the folded needle reads as a customer code: the configured prefix
     * (any case, diacritics ignored) or none, then digits, padded or not ("KH-000123", "kh-123",
     * "000123", "123" → 123). Past 18 digits it is no code (no overflow); 0 is none.
     */
    private static function customerNo(string $needle): ?int
    {
        $prefix = VietnameseFold::text(Cast::string(config('customers.code_prefix')));
        if (preg_match('/^(?:'.preg_quote($prefix, '/').')?0*(\d{1,18})$/u', $needle, $m) !== 1) {
            return null;
        }
        $number = (int) $m[1];

        return $number > 0 ? $number : null;
    }
}
