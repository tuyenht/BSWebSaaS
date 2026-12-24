<?php

use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * page_view_daily: per website and website day, how many page views it had. A website table:
 * row-level security forced and fail closed, the app's role may read and write its own website's rows
 * only (no TRUNCATE), the count is never negative, one row per (website, day), and the rows go with
 * their website. down() drops it; up() builds it again, twice in a row.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 / 2
});

const PVS_MIGRATION = 'database/migrations/2174_01_01_000000_create_page_view_daily_table.php';

/** A row of $siteId, written as the migration role. */
function pvsRow(int $siteId, string $day, int $views = 1): int
{
    return (int) DB::connection('pgsql_admin')->table('page_view_daily')->insertGetId(['site_id' => $siteId, 'day' => $day, 'views' => $views]);
}

/** @return array<string, list<string>> */
function pvsShape(): array
{
    $db = DB::connection('pgsql_admin');
    $names = fn (string $sql): array => array_map(fn (object $r): string => (string) $r->n, $db->select($sql));

    return [
        'columns' => $names("select column_name || ':' || data_type || ':' || is_nullable || ':' || coalesce(column_default, '') as n from information_schema.columns where table_name = 'page_view_daily' order by ordinal_position"),
        'rls' => $names("select relrowsecurity || ':' || relforcerowsecurity as n from pg_class where relname = 'page_view_daily' and relkind = 'r'"),
        'policies' => $names("select policyname || ':' || permissive || ':' || cmd || ':' || coalesce(qual, '') || ':' || coalesce(with_check, '') as n from pg_policies where tablename = 'page_view_daily' order by 1"),
        'grants' => $names("select privilege_type as n from information_schema.role_table_grants where table_name = 'page_view_daily' and grantee = 'app_user' order by 1"),
        'constraints' => $names("select conname || ':' || pg_get_constraintdef(oid) as n from pg_constraint where conrelid = to_regclass('public.page_view_daily') order by 1"),
        'indexes' => $names("select indexdef as n from pg_indexes where tablename = 'page_view_daily' order by indexname"),
    ];
}

it('has the shape it was designed with, and rolls back and forward twice on a real database', function (): void {
    $migration = require base_path(PVS_MIGRATION);
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = pvsShape();
        $site = "(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)";
        expect($shape['columns'])->toBe([
            'id:bigint:NO:', 'site_id:bigint:NO:', 'day:date:NO:', 'views:integer:NO:0',
            'updated_at:timestamp with time zone:NO:now()',
        ])
            ->and($shape['rls'])->toBe(['true:true'])
            ->and($shape['policies'])->toBe(["page_view_daily_site_isolation:PERMISSIVE:ALL:{$site}:{$site}"])
            // no TRUNCATE, REFERENCES or TRIGGER
            ->and($shape['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE'])
            ->and($shape['constraints'])->toBe([
                'page_view_daily_pkey:PRIMARY KEY (id)',
                'page_view_daily_site_day_unique:UNIQUE (site_id, day)',
                'page_view_daily_site_id_fkey:FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE',
                'page_view_daily_views_check:CHECK ((views >= 0))',
            ])
            // the upsert's target, a day range of one website and the site key's lookup; no other index
            ->and($shape['indexes'])->toBe([
                'CREATE UNIQUE INDEX page_view_daily_pkey ON public.page_view_daily USING btree (id)',
                'CREATE UNIQUE INDEX page_view_daily_site_day_unique ON public.page_view_daily USING btree (site_id, day)',
            ]);

        $migration->down();
        expect(pvsShape()['columns'])->toBe([]);
        $migration->down();     // twice is harmless

        $migration->up();
        $migration->up();       // twice is harmless too
        expect(pvsShape())->toEqual($shape);
    } finally {
        $migration->up();
        DB::setDefaultConnection($previous);
    }
});

it('refuses a negative count and a second row for the same website day', function (): void {
    pvsRow(1, '2026-12-01');

    expect(fn () => pvsRow(1, '2026-12-02', -1))->toThrow(QueryException::class, 'page_view_daily_views_check')
        ->and(fn () => pvsRow(1, '2026-12-01'))->toThrow(QueryException::class, 'page_view_daily_site_day_unique')
        ->and(pvsRow(2, '2026-12-01'))->toBeInt();   // another website's same day is its own row
});

it('keeps each website’s views to itself, and shows none outside a website', function (): void {
    pvsRow(1, '2026-12-01', 3);
    pvsRow(2, '2026-12-01', 7);
    $tenancy = app(Tenancy::class);

    expect($tenancy->enter(1, fn () => DB::table('page_view_daily')->pluck('views')->all()))->toBe([3])
        ->and($tenancy->enter(2, fn () => DB::table('page_view_daily')->pluck('views')->all()))->toBe([7])
        // a raw query naming the other website sees nothing of it, and changes nothing of it
        ->and($tenancy->enter(1, fn () => DB::table('page_view_daily')->where('site_id', 2)->count()))->toBe(0)
        ->and($tenancy->enter(1, fn () => DB::update('update page_view_daily set views = 0 where site_id = 2')))->toBe(0)
        ->and($tenancy->enter(1, fn () => DB::delete('delete from page_view_daily where site_id = 2')))->toBe(0)
        // outside any website: nothing (fail closed)
        ->and(DB::table('page_view_daily')->count())->toBe(0)
        ->and(DB::update('update page_view_daily set views = 0'))->toBe(0)
        ->and(DB::delete('delete from page_view_daily'))->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('page_view_daily')->orderBy('site_id')->pluck('views')->all())->toBe([3, 7]);

    // the app cannot write a row for another website from inside one, nor any row outside one
    expect(fn () => $tenancy->enter(1, fn () => DB::table('page_view_daily')->insert(['site_id' => 2, 'day' => '2026-12-02'])))
        ->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => DB::table('page_view_daily')->insert(['site_id' => 1, 'day' => '2026-12-03']))
        ->toThrow(QueryException::class, 'row-level security')
        // nor move a row of its own website to another one
        ->and(fn () => $tenancy->enter(1, fn () => DB::update('update page_view_daily set site_id = 2')))
        ->toThrow(QueryException::class, 'row-level security');
});

it('refuses TRUNCATE from the app', function (): void {
    expect(fn () => app(Tenancy::class)->enter(1, fn () => DB::statement('truncate page_view_daily')))
        ->toThrow(QueryException::class, 'permission denied');
});

it('goes with a website removed for good', function (): void {
    pvsRow(1, '2026-12-01');
    pvsRow(2, '2026-12-01');
    $admin = DB::connection('pgsql_admin');

    $admin->table('sites')->where('id', 2)->delete();

    expect($admin->table('page_view_daily')->pluck('site_id')->all())->toBe([1]);
});
