<?php

use App\Modules\Admin\Support\Customers\CustomerDirectory;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * The orders of the console's customer and website lists each have an index (2070_01_01_000000 and
 * 000200; `tenants` and `sites` are platform-wide, D6, so they lead with the ordered expression). The
 * definitions are pinned here, and the page statement the list really sends, first page and a page after
 * an anchor, is planned against them: the test database is small, so the planner is told to avoid a full
 * table read (`enable_seqscan = off`) and must then pick an index that serves the order. Each test starts
 * from the same analysed rows (2,000 customers, 4,000 websites). A list query rewritten so its order no
 * longer matches its index word for word (the collation above all) fails here.
 */

beforeEach(function (): void {
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement(<<<'SQL'
        insert into tenants (ulid, name, status, settings, created_at, updated_at)
        select lpad(g::text, 26, '0'), 'Khách ' || (g * 7919 % 2000), 'active', '{}', now() - g * interval '1 hour', now()
        from generate_series(1, 2000) g
    SQL);
    $admin->statement(<<<'SQL'
        insert into sites (ulid, tenant_id, name, status, created_at, updated_at)
        select lpad(g::text, 26, 'w'), 2 + g % 1500, 'Web ' || (g * 104729 % 4000), 'active', now() - g * interval '1 minute', now()
        from generate_series(1, 4000) g
    SQL);
    $admin->statement('analyze tenants');
    $admin->statement('analyze sites');
});

/**
 * The statement the list sent for its page rows, recognised by $marker in its SQL.
 *
 * @return array{sql: string, bindings: array<int, mixed>}
 */
function nameOrderStatement(Closure $render, string $marker): array
{
    $sent = null;
    DB::listen(function (QueryExecuted $query) use (&$sent, $marker): void {
        if (str_contains($query->sql, $marker)) {
            $sent = ['sql' => $query->sql, 'bindings' => $query->connection->prepareBindings($query->bindings)];
        }
    });
    $render();

    expect($sent)->not->toBeNull('The list sent no page statement.');

    return $sent;
}

/**
 * The plan Postgres picks for $sql when a full table read is ruled out.
 *
 * @param  array<int, mixed>  $bindings
 * @return array<string, mixed>
 */
function nameOrderPlan(string $sql, array $bindings): array
{
    $plan = DB::transaction(function () use ($sql, $bindings): array {
        DB::statement('SET LOCAL enable_seqscan = off');
        $row = (array) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings);

        return (array) json_decode((string) reset($row), true);
    });

    return $plan[0]['Plan'];
}

/**
 * The index scans in a plan: per index name, the `Index Cond` of every scan node on it ('' for a scan
 * with none, that is, a walk from the start of the index with the comparison left to a Filter).
 *
 * @param  array<string, mixed>  $plan
 * @return array<string, list<string>>
 */
function nameOrderPlannedScans(array $plan): array
{
    $scans = [];
    $walk = function (array $node) use (&$walk, &$scans): void {
        if (isset($node['Index Name'])) {
            $scans[(string) $node['Index Name']][] = (string) ($node['Index Cond'] ?? '');
        }
        foreach ($node['Plans'] ?? [] as $child) {
            $walk($child);
        }
    };
    $walk($plan);

    return $scans;
}

/**
 * The sorting nodes in a plan that sort an unbounded input: a Sort or Incremental Sort with a scan of one
 * of the list's own $tables below it and no Limit in between. The tables are named by the test, not read
 * from the Sort Key: Postgres leaves the key unprefixed for a one-table statement and renames an inner
 * table read under the same alias (tenants_1), while a scan's Relation Name is always the real table. None means the index itself provides the order. A sort above a Limit
 * (the page's 21 picked rows re-ordered after the owner join, or the merge of two limited branches)
 * handles a page's worth of rows and says nothing about the index.
 *
 * @param  array<string, mixed>  $plan
 * @param  list<string>  $tables
 * @return list<string>
 */
function nameOrderSortNodes(array $plan, array $tables): array
{
    // a scan of a listed table reached without passing a Limit; the joined owner rows (users) may be read
    // whole by a hash join and do not count
    $unbounded = function (array $node) use (&$unbounded, $tables): bool {
        if (($node['Node Type'] ?? '') === 'Limit') {
            return false;
        }
        if (str_ends_with((string) ($node['Node Type'] ?? ''), 'Scan') && in_array($node['Relation Name'] ?? null, $tables, true)) {
            return true;
        }
        foreach ($node['Plans'] ?? [] as $child) {
            if ($unbounded($child)) {
                return true;
            }
        }

        return false;
    };
    $found = [];
    $walk = function (array $node) use (&$walk, &$found, $unbounded): void {
        if (in_array($node['Node Type'] ?? '', ['Sort', 'Incremental Sort'], true) && $unbounded($node)) {
            $found[] = (string) $node['Node Type'].' on '.implode(', ', array_map(strval(...), (array) ($node['Sort Key'] ?? [])));
        }
        foreach ($node['Plans'] ?? [] as $child) {
            $walk($child);
        }
    };
    $walk($plan);

    return $found;
}

/**
 * A page after an anchor must be seeked inside the index: every scan of $index carries a condition, and
 * the anchor's comparison (a row comparison) is among them, not left to a Filter.
 *
 * @param  array<string, list<string>>  $scans
 */
function expectSeekInIndexCond(array $scans, string $index): void
{
    expect($scans)->toHaveKey($index)
        ->and(array_filter($scans[$index], static fn (string $cond): bool => $cond === ''))->toBe([], "A scan of {$index} has no Index Cond: the anchor comparison became a Filter.")
        ->and(implode(' ', $scans[$index]))->toContain('ROW(');
}

/** A live row well inside the table: the anchor of a later page. */
function nameOrderAnchor(string $table): string
{
    return trim((string) DB::table($table)->whereNull('deleted_at')->orderBy('id')->skip(700)->value('ulid'));
}

it('counts a sort over a whole scan of a listed table, and not the re-sort of a page above its Limit', function (): void {
    $scan = static fn (string $table, string $alias): array => ['Node Type' => 'Index Scan', 'Relation Name' => $table, 'Alias' => $alias, 'Index Name' => 'x'];
    // the whole customers table sorted under the page's Limit, read under the subquery's alias (tenants_1),
    // its key unprefixed as for a one-table statement
    $whole = ['Node Type' => 'Limit', 'Plans' => [['Node Type' => 'Sort', 'Sort Key' => ['name COLLATE "vi-VN-x-icu"', 'id'], 'Plans' => [$scan('tenants', 'tenants_1')]]]];
    // what CI planned: the 21 picked rows hash-joined to their owners and sorted again above the Limit
    $page = ['Node Type' => 'Sort', 'Sort Key' => ['tenants.name'], 'Plans' => [['Node Type' => 'Hash Join', 'Plans' => [
        ['Node Type' => 'Subquery Scan', 'Plans' => [['Node Type' => 'Limit', 'Plans' => [$scan('tenants', 'tenants_1')]]]],
        ['Node Type' => 'Hash', 'Plans' => [['Node Type' => 'Seq Scan', 'Relation Name' => 'users', 'Alias' => 'users']]],
    ]]]];

    expect(nameOrderSortNodes($whole, ['tenants']))->toBe(['Sort on name COLLATE "vi-VN-x-icu", id'])
        ->and(nameOrderSortNodes($whole, ['sites']))->toBe([])
        ->and(nameOrderSortNodes($page, ['tenants']))->toBe([]);
});

it('defines each order index as the lists write their order', function (string $index, string $definition): void {
    $row = DB::selectOne('select pg_get_indexdef(indexrelid) as def, indisvalid as valid from pg_index where indexrelid = to_regclass(?)', [$index]);

    expect($row)->not->toBeNull("{$index} is missing")
        ->and($row->valid)->toBeTrue()
        ->and($row->def)->toBe("CREATE INDEX {$index} ON public.{$definition}");
})->with([
    'customers by name' => ['tenants_name_vi_order_index', 'tenants USING btree (name COLLATE "vi-VN-x-icu", id)'],
    'customers by live websites' => ['tenants_live_site_count_order_index', 'tenants USING btree (live_site_count DESC, name COLLATE "vi-VN-x-icu", id) WHERE (deleted_at IS NULL)'],
    'websites by name' => ['sites_name_vi_order_index', 'sites USING btree (name COLLATE "vi-VN-x-icu", id) WHERE (deleted_at IS NULL)'],
]);

it('plans each customer order on its index, the first page and a later one', function (string $sort, string $index, bool $later): void {
    $after = $later ? nameOrderAnchor('tenants') : '';
    ['sql' => $sql, 'bindings' => $bindings] = nameOrderStatement(
        fn () => app(CustomerDirectory::class)->page('', '', [], 20, $after, '', $sort),
        'left join "users"',
    );

    $plan = nameOrderPlan($sql, $bindings);
    $scans = nameOrderPlannedScans($plan);

    expect(array_keys($scans))->toContain($index);
    if ($later) {
        expectSeekInIndexCond($scans, $index);
    } else {
        expect(nameOrderSortNodes($plan, ['tenants']))->toBe([], 'The first page sorts: the index does not provide the order.');
    }
})->with([
    'name A → Z' => [CustomerDirectory::SORT_AZ, 'tenants_name_vi_order_index'],
    'most websites first' => [CustomerDirectory::SORT_SITES, 'tenants_live_site_count_order_index'],
])->with([
    'first page' => false,
    'after an anchor' => true,
]);

it('plans each website order on its indexes, the first page and a later one', function (string $sort, array $indexes, bool $later): void {
    $after = $later ? nameOrderAnchor('sites') : '';
    ['sql' => $sql, 'bindings' => $bindings] = nameOrderStatement(
        fn () => app(SiteDirectory::class)->page('', '', [], [], 20, $after, '', [], $sort),
        'limit 21',
    );

    $plan = nameOrderPlan($sql, $bindings);
    $scans = nameOrderPlannedScans($plan);

    expect(array_keys($scans))->toContain(...$indexes);
    if ($later) {
        expectSeekInIndexCond($scans, $indexes[0]);
    } else {
        // by customer, the customers come in order from their index and the websites of one customer are
        // ordered within it (an Incremental Sort on the key the index already delivered); a full Sort is never allowed
        $sorts = nameOrderSortNodes($plan, ['sites', 'tenants']);
        if ($sort === SiteDirectory::SORT_CUSTOMER) {
            $sorts = array_values(array_filter($sorts, static fn (string $node): bool => ! str_starts_with($node, 'Incremental Sort')));
        }
        expect($sorts)->toBe([], 'The first page sorts: the index does not provide the order.');
    }
})->with([
    'name A → Z' => [SiteDirectory::SORT_AZ, ['sites_name_vi_order_index']],
    // the customers walked on their name index, each one's websites through the tenant_id index
    'by customer' => [SiteDirectory::SORT_CUSTOMER, ['tenants_name_vi_order_index', 'sites_tenant_id_live_index']],
])->with([
    'first page' => false,
    'after an anchor' => true,
]);
