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
 * The indexes Postgres plans to read for $sql when a full table read is ruled out.
 *
 * @param  array<int, mixed>  $bindings
 * @return list<string>
 */
function nameOrderPlannedIndexes(string $sql, array $bindings): array
{
    return DB::transaction(function () use ($sql, $bindings): array {
        DB::statement('SET LOCAL enable_seqscan = off');
        $plan = (array) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings);
        preg_match_all('/"Index Name":\s*"([a-z0-9_]+)"/', (string) reset($plan), $names);

        return array_values(array_unique($names[1]));
    });
}

/** A live row well inside the table: the anchor of a later page. */
function nameOrderAnchor(string $table): string
{
    return trim((string) DB::table($table)->whereNull('deleted_at')->orderBy('id')->skip(700)->value('ulid'));
}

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

    expect(nameOrderPlannedIndexes($sql, $bindings))->toContain($index);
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

    expect(nameOrderPlannedIndexes($sql, $bindings))->toContain(...$indexes);
})->with([
    'name A → Z' => [SiteDirectory::SORT_AZ, ['sites_name_vi_order_index']],
    // the customers walked on their name index, each one's websites through the tenant_id index
    'by customer' => [SiteDirectory::SORT_CUSTOMER, ['tenants_name_vi_order_index', 'sites_tenant_id_live_index']],
])->with([
    'first page' => false,
    'after an anchor' => true,
]);
