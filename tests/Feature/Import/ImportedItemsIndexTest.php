<?php

declare(strict_types=1);

use App\Modules\Import\Models\ImportItem;
use App\Modules\Import\Support\ImportedItems;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * The list of a website's imported items is read along (site_id, id), from the last item read on: its cost
 * follows the page, not the rows of other websites. The index is pinned here, and the statement ImportedItems
 * really sends is planned against it as app_user inside the website's context. The test table is small, where
 * reading a whole website and sorting it is cheap, so the planner is told to do without both: the plan then
 * shows whether an index gives the rows in order, and which.
 */

beforeEach(function (): void {
    seedTenancy();
    // 300 items of website A, 1 in 10 failed, each after fifty of website B: along the ids alone all of them are read
    DB::connection('pgsql_admin')->statement(<<<'SQL'
        insert into import_items (site_id, ulid, item_kind, locale, source_key, source_url, status)
        select case when g % 51 = 0 then 1 else 2 end, lpad('i' || g::text, 26, '0'), 'page', 'vi',
               sha256(convert_to(g::text, 'UTF8')), 'https://old.example/p-' || g, case when g % 10 = 0 then 'failed' else 'created' end
        from generate_series(1, 15300) g
        order by g
    SQL);
    DB::connection('pgsql_admin')->statement('analyze import_items');
});

/**
 * The plan of the statement that reads the page after $after, top down: [node type, index name, index condition].
 *
 * @return list<array{0: string, 1: string, 2: string}>
 */
function importedItemsPlan(?string $outcome, int $after): array
{
    $sent = [];
    DB::listen(function (QueryExecuted $query) use (&$sent): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "import_items"')) {
            $sent[] = [$query->sql, $query->connection->prepareBindings($query->bindings)];
        }
    });
    app(ImportedItems::class)->page(null, $outcome, null, $after);
    expect($sent)->toHaveCount(1);

    $plan = DB::transaction(function () use ($sent): array {
        DB::statement('SET LOCAL enable_seqscan = off');
        DB::statement('SET LOCAL enable_sort = off');

        return json_decode((string) array_values((array) DB::selectOne('EXPLAIN (FORMAT JSON) '.$sent[0][0], $sent[0][1]))[0], true)[0]['Plan'];
    });
    $nodes = [];
    $walk = function (array $node) use (&$walk, &$nodes): void {
        $nodes[] = [(string) $node['Node Type'], (string) ($node['Index Name'] ?? ''), (string) ($node['Index Cond'] ?? '')];
        foreach ($node['Plans'] ?? [] as $child) {
            $walk($child);
        }
    };
    $walk($plan);

    return $nodes;
}

it('defines the index of the list in the order it is read', function (): void {
    $row = DB::selectOne('select pg_get_indexdef(indexrelid) as def, indisvalid as valid from pg_index where indexrelid = to_regclass(?)', ['import_items_site_id_id_index']);

    expect($row)->not->toBeNull()
        ->and($row->valid)->toBeTrue()
        ->and($row->def)->toBe('CREATE INDEX import_items_site_id_id_index ON public.import_items USING btree (site_id, id)');
});

it('reads the first page, a later one and a filtered one along that index, with no sort', function (?string $outcome, bool $later): void {
    app(Tenancy::class)->enter(1, function () use ($outcome, $later): void {
        $after = $later ? (int) ImportItem::query()->orderBy('id')->skip(49)->value('id') : 0;
        $nodes = importedItemsPlan($outcome, $after);
        $scan = array_values(array_filter($nodes, static fn (array $node): bool => $node[1] === 'import_items_site_id_id_index'));

        expect($scan)->toHaveCount(1)
            ->and($scan[0][2])->toContain('site_id')->toContain('id >')
            ->and(array_column($nodes, 0))->not->toContain('Sort')->not->toContain('Incremental Sort');
    });
})->with([
    'the first page' => [null, false],
    'a later page' => [null, true],
    'the failed ones' => ['failed', false],
]);
