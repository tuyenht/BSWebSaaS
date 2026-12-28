<?php

use App\Modules\Admin\Livewire\Catalog\Index;
use App\Modules\Admin\Support\Catalog\ProductListQuery;
use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The products list and the nightly emptying of the product Trash each have an index on the order
 * they read in. The definitions are pinned here, and the queries the list and the purge really send
 * are planned against them as app_user, inside the website's tenancy context (RLS on). The test
 * database is small, so the planner is told to avoid a full table read (`enable_seqscan = off`)
 * and must then pick an index that can serve the query; each test starts from the same analysed
 * rows. A query rewritten so it no longer matches its index (the soft-delete predicate above all,
 * which a partial index matches only as written) fails here.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    // 2,000 products on each of the two websites, a third in each status, edited over 2,000 hours,
    // one in ten in the Trash since a day of the last 40 (so a few are past the 30 days)
    $admin->statement(<<<'SQL'
        insert into products (ulid, site_id, sku, price, stock, status, created_at, updated_at, deleted_at)
        select lpad(s::text || '-' || g::text, 26, 'P'), s, 'IX-' || g, 1000 * g, g % 9,
               (array['published', 'draft', 'archived'])[1 + g % 3],
               timestamptz '2026-12-01 00:00:00+00' - g * interval '1 hour',
               timestamptz '2026-12-01 00:00:00+00' - g * interval '1 hour',
               case when g % 10 = 0 then timestamptz '2027-01-15 00:00:00+00' - (g % 40) * interval '1 day' end
        from generate_series(1, 2) s, generate_series(1, 2000) g
    SQL);
    $admin->statement('analyze products');
});

/**
 * The page query (`limit per + 1`) the list sent on its first render with these URL values.
 *
 * @param  array<string, mixed>  $params
 * @return array{sql: string, bindings: array<int, mixed>}
 */
function productPageQuery(array $params): array
{
    $manager = User::factory()->create();
    grantRole($manager, 'cat-index-manager', ['catalog.view', 'catalog.manage']);
    $page = null;
    DB::listen(function (QueryExecuted $query) use (&$page): void {
        if ($page === null && str_contains($query->sql, 'from "products"') && str_contains($query->sql, 'limit 21')) {
            $page = ['sql' => $query->sql, 'bindings' => $query->connection->prepareBindings($query->bindings)];
        }
    });

    Livewire::withQueryParams($params)->actingAs($manager->fresh())->test(Index::class)->assertOk();

    expect($page)->not->toBeNull('The list sent no page query.');

    return $page;
}

/**
 * The index scans Postgres plans for $sql, in the current tenancy context, when a full table read
 * is ruled out: [index name, index condition] each. With $inOrder a sort is ruled out too wherever an index gives
 * the order (on a small table Postgres may rightly sort instead), and each sort left is listed as ['Sort', ''].
 *
 * @param  array<int, mixed>  $bindings
 * @return list<array{0: string, 1: string}>
 */
function productPlannedScans(string $sql, array $bindings, bool $inOrder = false): array
{
    return DB::transaction(function () use ($sql, $bindings, $inOrder): array {
        DB::statement('SET LOCAL enable_seqscan = off');
        if ($inOrder) {
            DB::statement('SET LOCAL enable_sort = off');
        }
        $plan = json_decode((string) array_values((array) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings))[0], true);
        $scans = [];
        $walk = function (array $node) use (&$walk, &$scans, $inOrder): void {
            if ($inOrder && in_array($node['Node Type'], ['Sort', 'Incremental Sort'], true)) {
                $scans[] = ['Sort', ''];
            }
            if (isset($node['Index Name'])) {
                $scans[] = [(string) $node['Index Name'], (string) ($node['Index Cond'] ?? '')];
            }
            foreach ($node['Plans'] ?? [] as $child) {
                $walk($child);
            }
        };
        $walk($plan[0]['Plan']);

        return $scans;
    });
}

/** @param  array<int, mixed>  $bindings */
function productPlannedIndexes(string $sql, array $bindings): array
{
    return array_values(array_unique(array_map(fn (array $scan): string => $scan[0], productPlannedScans($sql, $bindings))));
}

it('defines each index of the products list as measured', function (string $index, string $definition): void {
    $row = DB::selectOne('select pg_get_indexdef(indexrelid) as def, indisvalid as valid from pg_index where indexrelid = to_regclass(?)', [$index]);

    expect($row)->not->toBeNull("{$index} is missing")
        ->and($row->valid)->toBeTrue()
        ->and($row->def)->toBe("CREATE INDEX {$index} ON public.products USING btree {$definition}");
})->with([
    'live products by last edit' => ['products_live_updated_idx', '(site_id, updated_at NULLS FIRST, id) WHERE (deleted_at IS NULL)'],
    'live products of one status by last edit' => ['products_live_status_idx', '(site_id, status, updated_at NULLS FIRST, id) WHERE (deleted_at IS NULL)'],
    'live products of one status by price' => ['products_live_price_idx', '(site_id, status, price, id) WHERE (deleted_at IS NULL)'],
    'live products with a sale price by it' => ['products_live_sale_price_idx', '(site_id, status, sale_price, id) WHERE ((deleted_at IS NULL) AND (sale_price IS NOT NULL))'],
    'the Trash by deletion time' => ['products_trash_idx', '(site_id, deleted_at NULLS FIRST, id) WHERE (deleted_at IS NOT NULL)'],
]);

it('defines the index on the names of products as measured', function (): void {
    $row = DB::selectOne("select pg_get_indexdef(indexrelid) as def, indisvalid as valid from pg_index where indexrelid = to_regclass('product_translations_name_icu_idx')");

    expect($row?->valid)->toBeTrue()
        ->and($row->def)->toBe('CREATE INDEX product_translations_name_icu_idx ON public.product_translations USING btree (site_id, locale, name COLLATE "vi-VN-x-icu", product_id)');
});

it('plans the first page of each group on its index', function (array $params, string $index): void {
    app(Tenancy::class)->enter(1, function () use ($params, $index): void {
        ['sql' => $sql, 'bindings' => $bindings] = productPageQuery($params);

        expect(productPlannedIndexes($sql, $bindings))->toBe([$index]);
    });
})->with([
    'Tất cả' => [[], 'products_live_updated_idx'],
    'Nháp' => [['tab' => 'draft'], 'products_live_status_idx'],
    'Lưu trữ' => [['tab' => 'archived'], 'products_live_status_idx'],
    'Thùng rác' => [['tab' => 'trash'], 'products_trash_idx'],
]);

it('plans a cursor page deep in the list with the cursor as a range of the index', function (string $tab, string $index): void {
    app(Tenancy::class)->enter(1, function () use ($tab, $index): void {
        $list = new ProductListQuery(1, $tab, '', 'vi');
        $at = $list->rows('updated', match ($tab) {
            'trash' => 150, 'draft' => 500, default => 1500
        }, 1)->first();
        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent): void {
            $sent[] = ['sql' => $query->sql, 'bindings' => $query->connection->prepareBindings($query->bindings)];
        });

        $rows = $list->rows('updated', 0, 21, ['v' => $at->getAttribute('__sv'), 'id' => $at->id]);

        // a full page from the rows with an edit time: one statement, and no "or no value" in it
        expect($rows)->toHaveCount(21)->and($sent)->toHaveCount(1)
            ->and($sent[0]['sql'])->not->toContain(' is null)');
        $scans = productPlannedScans($sent[0]['sql'], $sent[0]['bindings']);
        expect($scans)->toHaveCount(1)
            ->and($scans[0][0])->toBe($index)
            ->and($scans[0][1])->toContain('ROW(');
    });
})->with([
    'Tất cả' => ['all', 'products_live_updated_idx'],
    'Nháp' => ['draft', 'products_live_status_idx'],
    'Thùng rác' => ['trash', 'products_trash_idx'],
]);

it('plans the nightly purge of the Trash on the Trash index', function (): void {
    $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'UTC'));
    $chunk = null;
    DB::listen(function (QueryExecuted $query) use (&$chunk): void {
        if ($chunk === null && str_contains($query->sql, 'from "products"') && str_contains($query->sql, 'for update')) {
            $chunk = ['sql' => $query->sql, 'bindings' => $query->connection->prepareBindings($query->bindings)];
        }
    });

    $this->artisan('products:purge-trash')->assertSuccessful();

    expect($chunk)->not->toBeNull('The purge sent no chunk query.');
    app(Tenancy::class)->enter(1, function () use ($chunk): void {
        expect(productPlannedIndexes($chunk['sql'], $chunk['bindings']))->toBe(['products_trash_idx']);
    });
});

/** The products of beforeEach as a block lists them: half out of stock, half featured, one in 99 on sale, with a name and an address. */
function productBlockRows(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement("update products set published_at = created_at, is_featured = id % 4 < 2, stock = case when id % 2 = 0 then 0 end, sale_price = case when id % 99 = 0 then price / 2 end, sale_ends_at = case when id % 198 = 0 then timestamptz '2027-06-01 00:00:00+00' end");
    // the block lists products that have a name and an address in the page's language
    $admin->statement("insert into product_translations (site_id, product_id, locale, name, slug, created_at, updated_at) select site_id, id, 'vi', 'SP ' || id, 'sp-' || id, now(), now() from products");
    $admin->statement("insert into routes (site_id, locale, path, product_id, created_at, updated_at) select site_id, 'vi', '/sp-' || id, id, now(), now() from products");
    $admin->statement('analyze products, product_translations, routes');
}

it('plans the lists of a product block on the index of their order, one walk for each part', function (): void {
    productBlockRows();
    $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'UTC'));

    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => 'commerce']]); // with prices shown
        // how many times the statement reads each index
        $plans = static function (array $props, bool $inOrder = false): array {
            $sent = null;
            DB::listen(function (QueryExecuted $query) use (&$sent): void {
                if ($sent === null && str_contains($query->sql, '"products"') && str_contains($query->sql, 'limit ')) {
                    $sent = ['sql' => $query->sql, 'bindings' => $query->connection->prepareBindings($query->bindings)];
                }
            });
            app(ProductGridComponent::class)->data($props + ['limit' => 6, 'locale' => 'vi']);
            expect($sent)->not->toBeNull('The block sent no list query.');

            return array_count_values(array_column(productPlannedScans($sent['sql'], $sent['bindings'], $inOrder), 0));
        };

        // by price: the products at their own price and those without one; by sale price: those on sale and the next change
        // each part can be read in its index's order: the one sort left puts the few rows of the parts together
        expect($plans(['sort' => 'price_asc'], true))->toMatchArray(['products_live_price_idx' => 2, 'products_live_sale_price_idx' => 2, 'Sort' => 1])
            ->and($plans(['sort' => 'price_asc', 'on_sale_only' => true], true))->toMatchArray(['products_live_sale_price_idx' => 2, 'Sort' => 1])
            // by name: one walk of the names, and one more for the products out of stock
            ->and($plans(['sort' => 'title'], true))->toMatchArray(['product_translations_name_icu_idx' => 1, 'Sort' => 1])
            ->and($plans(['sort' => 'title', 'out_of_stock' => 'last'], true))->toMatchArray(['product_translations_name_icu_idx' => 2, 'Sort' => 1])
            // by date: the featured and the others; each of those in stock and out of it
            ->and($plans(['sort' => 'featured'], true))->toMatchArray(['products_site_id_status_published_at_id_index' => 2, 'Sort' => 1])
            ->and($plans(['sort' => 'featured', 'out_of_stock' => 'last'], true))->toMatchArray(['products_site_id_status_published_at_id_index' => 4, 'Sort' => 1]);
    });
});

it('reads a later part of a block\'s list only when the parts before it leave room', function (): void {
    productBlockRows();

    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => 'commerce']]);
        // for each part, whether its walk of $index was started when the statement ran
        $read = static function (string $index, array $props): array {
            $sent = null;
            DB::listen(function (QueryExecuted $query) use (&$sent): void {
                if ($sent === null && str_contains($query->sql, '"products"') && str_contains($query->sql, 'limit ')) {
                    $sent = ['sql' => $query->sql, 'bindings' => $query->connection->prepareBindings($query->bindings)];
                }
            });
            app(ProductGridComponent::class)->data($props + ['limit' => 6, 'locale' => 'vi', 'out_of_stock' => 'last']);

            return DB::transaction(function () use ($sent, $index): array {
                DB::statement('SET LOCAL enable_seqscan = off');
                DB::statement('SET LOCAL enable_sort = off');
                DB::statement('SET LOCAL jit = off');
                $plan = json_decode((string) array_values((array) DB::selectOne('EXPLAIN (ANALYZE, FORMAT JSON) '.$sent['sql'], $sent['bindings']))[0], true);
                // the settings would outlive this savepoint, and the next list drawn would be planned under them
                foreach (['enable_seqscan', 'enable_sort', 'jit'] as $setting) {
                    DB::statement("SET LOCAL {$setting} TO DEFAULT");
                }
                $started = [];
                $walk = function (array $node) use (&$walk, &$started, $index): void {
                    if (($node['Index Name'] ?? '') === $index) {
                        $started[] = $node['Actual Loops'] > 0;
                    }
                    array_map($walk, $node['Plans'] ?? []);
                };
                $walk($plan[0]['Plan']);

                return $started;
            });
        };
        [$byName, $byDate] = ['product_translations_name_icu_idx', 'products_site_id_status_published_at_id_index'];

        // hundreds are in stock, featured or not: the first part is the whole list
        expect($read($byName, ['sort' => 'title']))->toBe([true, false])
            ->and($read($byName, ['sort' => 'title', 'offset' => 20]))->toBe([true, false])
            ->and($read($byDate, ['sort' => 'newest']))->toBe([true, false])
            ->and($read($byDate, ['sort' => 'featured']))->toBe([true, false, false, false]);

        // six left in stock, none of them featured
        DB::update('update products set stock = 0');
        DB::update("update products set stock = 5, is_featured = false where id in (select id from products where status = 'published' and deleted_at is null order by id limit 6)");
        expect($read($byName, ['sort' => 'title']))->toBe([true, false])
            ->and($read($byName, ['sort' => 'title', 'offset' => 1]))->toBe([true, true])
            ->and($read($byDate, ['sort' => 'featured']))->toBe([true, true, false, false])
            ->and($read($byDate, ['sort' => 'featured', 'offset' => 1]))->toBe([true, true, true, false]);
    });
});
