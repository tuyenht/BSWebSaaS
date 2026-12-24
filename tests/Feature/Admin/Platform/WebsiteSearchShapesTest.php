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
 * a third nothing. Every website but A and B has one address, w{id}.example.vn. The websites found by
 * their own name or not at all are spread over 100 customers: each new website adds one to its
 * customer's count, and thousands of additions to one row in one statement take 17 seconds.
 */

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (a.test) and B (b.test)
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert([
        ['ulid' => 'TENANT0000000000000000002', 'name' => 'Công ty Lò Hơi Việt', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()],
    ]);
    // ids 3 to 102
    $admin->statement(<<<'SQL'
        insert into tenants (ulid, name, settings, created_at, updated_at)
        select lpad(upper(to_hex(i)), 26, 'K'), 'Khách khác ' || i, '{}', now(), now() from generate_series(1, 100) as i order by i
        SQL);
    $admin->statement(<<<'SQL'
        insert into sites (ulid, tenant_id, name, status, created_at, updated_at, deleted_at)
        select lpad(upper(to_hex(i)), 26, 'L'), 3 + i % 100, 'Web Lò Hơi ' || i, 'active', now(), now(), case when i % 10 = 0 then now() end
        from generate_series(1, 1200) as i
        SQL);
    $admin->statement(<<<'SQL'
        insert into sites (ulid, tenant_id, name, status, created_at, updated_at)
        select lpad(upper(to_hex(i)), 26, 'N'), 3 + i % 100, 'Trang ' || i, 'active', now(), now() from generate_series(1, 5200) as i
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

it('walks for a broad code-shaped search, and finds the website holding the code beside those whose names hold it', function (): void {
    // the newest website's code, put into the names of the 5,200 old ones: the gather overflows on names,
    // and only the walk's code check finds the newest website, whose own name does not hold its code
    $code = (string) DB::table('sites')->where('name', 'Lò hơi mới 30')->value('code');
    expect($code)->toMatch('/^[0-9a-z]{6}$/');
    DB::connection('pgsql_admin')->statement("update sites set name = 'Trang {$code} ' || id where name like 'Trang %'");
    DB::connection('pgsql_admin')->statement('analyze sites');

    $expected = wssExpected($code);
    expect(count($expected))->toBeGreaterThan(5000);
    $newest = (int) DB::table('sites')->where('name', 'Lò hơi mới 30')->value('id');
    $first = wssPages($code, 5, 3);

    expect($expected[0])->toBe($newest)
        ->and($first['ids'])->toBe(array_slice($expected, 0, 15))
        ->and(array_map(wssShape(...), $first['statements'][0]))->toBe(['gather', 'walk']);
});

it('finds the live websites of a trashed customer, in the gather and in the walk', function (): void {
    DB::connection('pgsql_admin')->table('tenants')->where('ulid', 'TENANT0000000000000000002')->update(['deleted_at' => now()]);

    // narrow: gathered
    $narrow = wssPages('lo hoi viet', 5);
    expect($narrow['ids'])->toBe(wssExpected('lo hoi viet'))->toHaveCount(10)
        ->and(array_map(wssShape(...), $narrow['statements'][0]))->toBe(['gather']);

    // broad: walked (the customers' websites are among the newest thirty)
    $expected = wssExpected('lo hoi');
    $broad = wssPages('lo hoi', 5, 6);
    expect($broad['ids'])->toBe(array_slice($expected, 0, 30))
        ->and(array_map(wssShape(...), $broad['statements'][0]))->toBe(['gather', 'walk'])
        ->and(array_intersect($broad['ids'], wssExpected('lo hoi viet')))->toHaveCount(10);
});

it('takes % and _ in a broad search as the characters they are, on the walk path', function (string $mark): void {
    // half of the old websites hold "xyz{mark}abc" (three letters a side: a search needs a trigram), the other half "xyzXabc" (what an unescaped wildcard would also match)
    DB::connection('pgsql_admin')->statement(
        "update sites set name = 'Trang xyz' || case when id % 2 = 0 then ? else 'X' end || 'abc ' || id where name like 'Trang %'", [$mark]);
    DB::connection('pgsql_admin')->statement('analyze sites');

    $search = "xyz{$mark}abc";
    $expected = wssExpected($search);
    expect(count($expected))->toBeGreaterThan(2000);
    $first = wssPages($search, 5, 6);

    expect($first['ids'])->toBe(array_slice($expected, 0, 30))
        ->and(array_map(wssShape(...), $first['statements'][0]))->toBe(['gather', 'walk'])
        ->and(DB::table('sites')->whereIn('id', $first['ids'])->where('name', 'like', 'Trang xyzXabc%')->count())->toBe(0);
})->with(['percent' => ['%'], 'underscore' => ['_']]);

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
