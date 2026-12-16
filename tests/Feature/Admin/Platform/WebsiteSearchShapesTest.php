<?php

use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Shared\Support\VietnameseFold;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * The console's website lookup (SiteDirectory::matches / matchCountUpTo) reads in three shapes so its
 * cost does not grow with the number of matches: a narrow search gathers its candidates from the indexes
 * and cuts the page from them; a broad one walks the newest websites; one too thin for the walk's window
 * reads the indexes in full. Each shape must find exactly what the list's search finds: the websites in
 * no trash whose name, whose customer's name, whose code or (with a dot) one of whose addresses holds the
 * text, accents and case aside, newest first. That is checked here against every row, read in PHP.
 *
 * Seeded (ids in this order): 1,200 old websites named "Web Lò Hơi …" (every tenth in the trash), 5,200
 * websites that match nothing, then 30 new ones: a third by name, a third through their customer's name,
 * a third nothing. Every website but A and B has one address, w{id}.example.vn.
 */

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (a.test) and B (b.test)
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert([
        ['ulid' => 'TENANT0000000000000000002', 'name' => 'Công ty Lò Hơi Việt', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()],
        ['ulid' => 'TENANT0000000000000000003', 'name' => 'Khách khác', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $admin->statement(<<<'SQL'
        insert into sites (ulid, tenant_id, name, status, created_at, updated_at, deleted_at)
        select lpad(upper(to_hex(i)), 26, 'L'), 3, 'Web Lò Hơi ' || i, 'active', now(), now(), case when i % 10 = 0 then now() end
        from generate_series(1, 1200) as i
        SQL);
    $admin->statement(<<<'SQL'
        insert into sites (ulid, tenant_id, name, status, created_at, updated_at)
        select lpad(upper(to_hex(i)), 26, 'N'), 3, 'Trang ' || i, 'active', now(), now() from generate_series(1, 5200) as i
        SQL);
    $admin->statement(<<<'SQL'
        insert into sites (ulid, tenant_id, name, status, created_at, updated_at)
        select lpad(upper(to_hex(i)), 26, 'M'), case when i % 3 = 1 then 2 else 3 end,
               case when i % 3 = 0 then 'Lò hơi mới ' || i when i % 3 = 1 then 'Nhà máy ' || i else 'Xưởng ' || i end, 'active', now(), now()
        from generate_series(1, 30) as i
        SQL);
    $admin->statement(<<<'SQL'
        insert into domains (site_id, hostname, kind, is_primary, verified_at, created_at, updated_at)
        select id, 'w' || id || '.example.vn', 'custom', true, now(), now(), now() from sites where id > 2
        SQL);
    $admin->statement('analyze sites, tenants, domains');
});

/**
 * Every website the list's search finds for $search, newest first, read row by row in PHP.
 *
 * @return list<int>
 */
function wssExpected(string $search): array
{
    $needle = SiteDirectory::needle($search);
    $rows = DB::select('select sites.id, sites.name, sites.code, tenants.name as customer, '
        ."(select string_agg(hostname::text, ' ') from domains where domains.site_id = sites.id) as hosts "
        .'from sites join tenants on tenants.id = sites.tenant_id where sites.deleted_at is null order by sites.id desc');
    $found = [];
    foreach ($rows as $row) {
        $hit = str_contains(VietnameseFold::text($row->name), $needle)
            || str_contains(VietnameseFold::text($row->customer), $needle)
            || (preg_match('/^[0-9a-z]{6}$/', $needle) === 1 && $row->code === $needle)
            || (str_contains($needle, '.') && str_contains(mb_strtolower((string) $row->hosts), $needle));
        if ($hit) {
            $found[] = (int) $row->id;
        }
    }

    return $found;
}

/**
 * The websites matches() returns page after page of $per, and the statements each page sent.
 *
 * @return array{ids: list<int>, statements: list<list<string>>}
 */
function wssPages(string $search, int $per, int $pages = PHP_INT_MAX): array
{
    $sent = [];
    DB::listen(function (QueryExecuted $query) use (&$sent): void {
        $sent[] = $query->sql;
    });
    $ids = [];
    $statements = [];
    $after = '';
    for ($page = 0; $page < $pages; $page++) {
        $sent = [];
        $result = app(SiteDirectory::class)->matches($search, $per, $after);
        $statements[] = $sent;
        foreach ($result['rows'] as $site) {
            expect($site->ulid)->toBeString()->and($site->name)->toBeString()->and($site->status)->toBe('active')
                ->and($site->getAttribute('shown_host'))->toBe("w{$site->id}.example.vn");
            $ids[] = (int) $site->id;
        }
        expect(count($result['rows']))->toBeLessThanOrEqual($per);
        if ($result['older'] === null) {
            break;
        }
        expect($result['older'])->toBe($result['rows'][array_key_last($result['rows'])]->ulid);
        $after = $result['older'];
    }

    return ['ids' => $ids, 'statements' => $statements];
}

function wssShape(string $sql): string
{
    return match (true) {
        str_starts_with($sql, 'with g as materialized') => 'gather',
        str_contains($sql, 'order by id desc limit 2000') => 'walk',
        str_contains($sql, 'from "sites" where "sites"."id" in (') => 'indexes',
        default => 'other',
    };
}

it('finds a narrow search in one statement, the page cut from its gathered candidates', function (string $search): void {
    $pages = wssPages($search, 5);

    expect($pages['ids'])->toBe(wssExpected($search))->not->toBe([])
        ->and(array_map(wssShape(...), $pages['statements'][0]))->toBe(['gather']);
})->with([
    'website names' => ['nha may'],
    'customer name' => ['lo hoi viet'],
    'website name, one' => ['lò hơi 1199'],
    'an address with a dot' => ['w6400.example'],
    'part of many addresses' => ['11.example.vn'],
]);

it('finds a website by its code, in one statement', function (): void {
    $code = (string) DB::table('sites')->where('name', 'Trang 77')->value('code');

    expect(wssPages($code, 5)['ids'])->toBe(wssExpected($code))->toHaveCount(1);
});

it('walks the newest websites for a broad search, then reads the indexes past the walk\'s window, with no gap and no repeat', function (): void {
    $expected = wssExpected('lo hoi');
    expect(count($expected))->toBeGreaterThan(1000);

    // the first pages: the twenty new matches, found by the walk
    $first = wssPages('lo hoi', 5, 6);
    expect($first['ids'])->toBe(array_slice($expected, 0, 30))
        ->and(array_map(wssShape(...), $first['statements'][0]))->toBe(['gather', 'walk'])
        // right past the twenty new ones, the walk's window (the 5,200 that match nothing) holds none:
        // the indexes, in full; further on, among the old matches, the walk fills the page again
        ->and(array_map(wssShape(...), $first['statements'][4]))->toBe(['other', 'gather', 'walk', 'indexes'])
        ->and(array_map(wssShape(...), $first['statements'][5]))->toBe(['other', 'gather', 'walk']);

    // every page, to the end
    expect(wssPages('lo hoi', 100)['ids'])->toBe($expected);
});

it('walks the newest websites for a broad search found only in their addresses', function (): void {
    // every website but A and B has an address under example.vn and no name holding it: the gather
    // overflows, and only the walk's address check can fill the page
    $expected = wssExpected('example.vn');
    expect(count($expected))->toBeGreaterThan(6000);

    $first = wssPages('example.vn', 5, 6);
    expect($first['ids'])->toBe(array_slice($expected, 0, 30))
        ->and(array_map(wssShape(...), $first['statements'][0]))->toBe(['gather', 'walk']);
    foreach (array_slice($first['statements'], 1) as $statements) {
        expect(array_map(wssShape(...), $statements))->toBe(['other', 'gather', 'walk']);
    }

    // every page, to the end (the last ones gathered once fewer than GATHER are left past the anchor)
    expect(wssPages('example.vn', 100)['ids'])->toBe($expected);
});

it('counts up to the cap from the gathered candidates, exactly below it', function (string $search, int $expected): void {
    expect(min(count(wssExpected($search)), 101))->toBe($expected);
    $sent = [];
    DB::listen(function (QueryExecuted $query) use (&$sent): void {
        $sent[] = $query->sql;
    });

    expect(app(SiteDirectory::class)->matchCountUpTo($search, 100))->toBe($expected)
        ->and($sent)->toHaveCount(1);
})->with([
    'broad: capped' => ['lo hoi', 101],
    'website names' => ['nha may', 10],
    'customer name' => ['lo hoi viet', 10],
    'broad address with a dot: capped' => ['example.vn', 101],
    'one address with a dot' => ['w6400.example', 1],
    'nothing' => ['khong co gi', 0],
]);

it('counts in full when the gathered candidates are the same few websites many times over', function (): void {
    // one website with 500 addresses holding the text: 500 candidates, one website
    $site = (int) DB::table('sites')->where('name', 'Trang 5')->value('id');
    DB::connection('pgsql_admin')->statement(<<<'SQL'
        insert into domains (site_id, hostname, kind, is_primary, verified_at, created_at, updated_at)
        select ?, 'x' || i || '.lohoi-dup.vn', 'custom', false, now(), now(), now() from generate_series(1, 500) as i
        SQL, [$site]);

    expect(app(SiteDirectory::class)->matchCountUpTo('lohoi-dup.vn', 100))->toBe(1)
        ->and(app(SiteDirectory::class)->matches('lohoi-dup.vn', 5)['rows'])->toHaveCount(1);
});
