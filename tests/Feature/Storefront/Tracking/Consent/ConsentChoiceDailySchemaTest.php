<?php

use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * consent_choice_daily: per website and website day, how many stored consent choices accepted,
 * rejected, customized or withdrew. A website table: row-level security forced and fail closed, the
 * app's role may read and write its own website's rows only (no TRUNCATE), the counts are never
 * negative, one row per (website, day), and the rows go with their website. down() drops it; up()
 * builds it again, twice in a row.
 */

beforeEach(function (): void {
    seedTenancy();
});

const CCD_MIGRATION = 'database/migrations/2150_01_01_000000_create_consent_choice_daily_table.php';

/** A tally row of $siteId, written as the migration role. */
function ccdRow(int $siteId, string $day, int $accepted = 1): int
{
    return (int) DB::connection('pgsql_admin')->table('consent_choice_daily')->insertGetId([
        'site_id' => $siteId, 'day' => $day, 'accepted' => $accepted, 'rejected' => 0, 'customized' => 0, 'withdrawn' => 0,
    ]);
}

/** @return array<string, mixed> */
function ccdShape(): array
{
    $db = DB::connection('pgsql_admin');
    $names = fn (string $sql): array => array_map(fn (object $r): string => (string) $r->n, $db->select($sql));

    return [
        'columns' => $names("select column_name || ':' || data_type || ':' || is_nullable || ':' || coalesce(column_default, '') as n from information_schema.columns where table_name = 'consent_choice_daily' order by ordinal_position"),
        'rls' => $names("select relrowsecurity || ':' || relforcerowsecurity as n from pg_class where relname = 'consent_choice_daily' and relkind = 'r'"),
        'policies' => $names("select policyname || ':' || permissive || ':' || cmd || ':' || coalesce(qual, '') || ':' || coalesce(with_check, '') as n from pg_policies where tablename = 'consent_choice_daily' order by 1"),
        'grants' => $names("select privilege_type as n from information_schema.role_table_grants where table_name = 'consent_choice_daily' and grantee = 'app_user' order by 1"),
        'constraints' => $names("select conname || ':' || pg_get_constraintdef(oid) as n from pg_constraint where conrelid = to_regclass('public.consent_choice_daily') order by 1"),
        'indexes' => $names("select indexdef as n from pg_indexes where tablename = 'consent_choice_daily' order by indexname"),
    ];
}

it('has the shape it was designed with, and rolls back and forward twice on a real database', function (): void {
    $migration = require base_path(CCD_MIGRATION);
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = ccdShape();
        $site = "(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)";
        expect($shape['columns'])->toBe([
            'id:bigint:NO:', 'site_id:bigint:NO:', 'day:date:NO:',
            'accepted:integer:NO:0', 'rejected:integer:NO:0', 'customized:integer:NO:0', 'withdrawn:integer:NO:0',
            'created_at:timestamp with time zone:NO:now()', 'updated_at:timestamp with time zone:NO:now()',
        ])
            ->and($shape['rls'])->toBe(['true:true'])
            // one fail-closed policy for every command; no append-only policies (a mutable tally)
            ->and($shape['policies'])->toBe(["consent_choice_daily_site_isolation:PERMISSIVE:ALL:{$site}:{$site}"])
            // no TRUNCATE, REFERENCES or TRIGGER
            ->and($shape['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE'])
            ->and($shape['constraints'])->toBe([
                'consent_choice_daily_accepted_check:CHECK ((accepted >= 0))',
                'consent_choice_daily_customized_check:CHECK ((customized >= 0))',
                'consent_choice_daily_pkey:PRIMARY KEY (id)',
                'consent_choice_daily_rejected_check:CHECK ((rejected >= 0))',
                'consent_choice_daily_site_day_unique:UNIQUE (site_id, day)',
                'consent_choice_daily_site_id_fkey:FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE',
                'consent_choice_daily_withdrawn_check:CHECK ((withdrawn >= 0))',
            ])
            // the upsert's target, the day-range read and the site key's lookup; no other index
            ->and($shape['indexes'])->toBe([
                'CREATE UNIQUE INDEX consent_choice_daily_pkey ON public.consent_choice_daily USING btree (id)',
                'CREATE UNIQUE INDEX consent_choice_daily_site_day_unique ON public.consent_choice_daily USING btree (site_id, day)',
            ]);

        $migration->down();
        expect(ccdShape()['columns'])->toBe([]);
        $migration->down();     // twice is harmless

        $migration->up();
        $migration->up();       // twice is harmless too
        expect(ccdShape())->toEqual($shape);
    } finally {
        $migration->up();
        DB::setDefaultConnection($previous);
    }
});

it('refuses a negative count and a second row for the same website day', function (): void {
    ccdRow(1, '2026-12-01');
    $db = DB::connection('pgsql_admin');

    foreach (['accepted', 'rejected', 'customized', 'withdrawn'] as $column) {
        expect(fn () => $db->table('consent_choice_daily')->insert(['site_id' => 1, 'day' => '2026-12-02', $column => -1]))
            ->toThrow(QueryException::class, "consent_choice_daily_{$column}_check");
    }
    expect(fn () => ccdRow(1, '2026-12-01'))->toThrow(QueryException::class, 'consent_choice_daily_site_day_unique')
        ->and(ccdRow(2, '2026-12-01'))->toBeInt();   // another website's same day is its own row
});

it('keeps each website’s tallies to itself, and shows none outside a website', function (): void {
    ccdRow(1, '2026-12-01', 3);
    ccdRow(2, '2026-12-01', 7);
    $tenancy = app(Tenancy::class);

    expect($tenancy->enter(1, fn () => DB::table('consent_choice_daily')->pluck('accepted')->all()))->toBe([3])
        ->and($tenancy->enter(2, fn () => DB::table('consent_choice_daily')->pluck('accepted')->all()))->toBe([7])
        // a raw query naming the other website sees nothing of it, and changes nothing of it
        ->and($tenancy->enter(1, fn () => DB::table('consent_choice_daily')->where('site_id', 2)->count()))->toBe(0)
        ->and($tenancy->enter(1, fn () => DB::update('update consent_choice_daily set accepted = 0 where site_id = 2')))->toBe(0)
        ->and($tenancy->enter(1, fn () => DB::delete('delete from consent_choice_daily where site_id = 2')))->toBe(0)
        // outside any website: nothing (fail closed)
        ->and(DB::table('consent_choice_daily')->count())->toBe(0)
        ->and(DB::update('update consent_choice_daily set accepted = 0'))->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('consent_choice_daily')->orderBy('site_id')->pluck('accepted')->all())->toBe([3, 7]);

    // the app cannot write a row for another website from inside one, nor any row outside one
    expect(fn () => $tenancy->enter(1, fn () => DB::table('consent_choice_daily')->insert(['site_id' => 2, 'day' => '2026-12-02'])))
        ->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => DB::table('consent_choice_daily')->insert(['site_id' => 1, 'day' => '2026-12-03']))
        ->toThrow(QueryException::class, 'row-level security')
        // nor move a row of its own website to another one
        ->and(fn () => $tenancy->enter(1, fn () => DB::update('update consent_choice_daily set site_id = 2')))
        ->toThrow(QueryException::class, 'row-level security');
});

it('refuses TRUNCATE from the app', function (): void {
    ccdRow(1, '2026-12-01');

    expect(fn () => app(Tenancy::class)->enter(1, fn () => DB::statement('truncate consent_choice_daily')))
        ->toThrow(QueryException::class, 'permission denied');
});

it('holds row-level security for the table’s owner too (FORCE)', function (): void {
    ccdRow(1, '2026-12-01');
    $admin = DB::connection('pgsql_admin');

    $admin->beginTransaction();
    try {
        $admin->statement('CREATE ROLE consent_tally_force_probe NOLOGIN NOSUPERUSER NOBYPASSRLS');
        $admin->statement('ALTER TABLE consent_choice_daily OWNER TO consent_tally_force_probe');
        $admin->statement('SET LOCAL ROLE consent_tally_force_probe');
        $seen = $admin->scalar('select count(*) from consent_choice_daily');
        $admin->statement("select set_config('app.current_site_id', '1', true)");
        $seenInSite = $admin->scalar('select count(*) from consent_choice_daily');
    } finally {
        $admin->rollBack();
    }

    expect($seen)->toBe(0)->and($seenInSite)->toBe(1);
});

it('goes with a website removed for good', function (): void {
    ccdRow(1, '2026-12-01');
    ccdRow(2, '2026-12-01');
    $admin = DB::connection('pgsql_admin');

    $admin->table('sites')->where('id', 2)->delete();

    expect($admin->table('consent_choice_daily')->pluck('site_id')->all())->toBe([1]);
});
