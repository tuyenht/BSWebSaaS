<?php

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * consent_notices + consent_records: what each banner said and what each visitor chose. Row-level
 * security forced and fail closed; append-only for the app's role — no UPDATE, no back-dated
 * created_at, DELETE only of rows past 36 months (a RESTRICTIVE policy), and a notice a record
 * points at cannot go; a record can only point at a notice of its own website. A notice names the
 * account that published it (published_by, emptied when that account goes). down() drops both;
 * up() builds them again, twice in a row.
 */

beforeEach(function (): void {
    seedTenancy();
});

const CNS_KEY = 'AbCdEfGhIjKlMnOpQrStUv_-01';

/** A notice of $siteId, written as the migration role (which may set created_at). */
function cnsNotice(int $siteId, string $version = 'v1', ?string $createdAt = null, string $locale = 'vi'): int
{
    return (int) DB::connection('pgsql_admin')->table('consent_notices')->insertGetId([
        'site_id' => $siteId, 'locale' => $locale, 'version' => $version, 'text' => '{"title":"Cookie"}',
        'created_at' => $createdAt ?? now(),
    ]);
}

/** A record of $siteId under $noticeId, written as the migration role. */
function cnsRecord(int $siteId, int $noticeId, ?string $createdAt = null, string $key = CNS_KEY): int
{
    return (int) DB::connection('pgsql_admin')->table('consent_records')->insertGetId([
        'site_id' => $siteId, 'visitor_key' => $key, 'notice_id' => $noticeId,
        'choices' => '{"analytics":true,"ads":false,"functional":true}', 'gpc' => false, 'source' => 'banner',
        'created_at' => $createdAt ?? now(),
    ]);
}

/** The later migrations that change consent_notices, run again after the table was rebuilt. */
function cnsLaterMigrations(): void
{
    foreach (['2151_01_01_000000_add_published_by_to_consent_notices', '2151_01_01_000100_index_consent_notices_published_by'] as $name) {
        (require base_path("database/migrations/{$name}.php"))->up();
    }
}

/** @return array<string, mixed> */
function cnsShape(): array
{
    $db = DB::connection('pgsql_admin');
    $names = fn (string $sql): array => array_map(fn (object $r): string => (string) $r->n, $db->select($sql));

    return [
        'tables' => $names("select relname as n from pg_class where relname in ('consent_notices', 'consent_records') and relkind = 'r' order by 1"),
        'rls' => $names("select relname || ':' || relrowsecurity || ':' || relforcerowsecurity as n from pg_class where relname in ('consent_notices', 'consent_records') and relkind = 'r' order by 1"),
        'policies' => $names("select tablename || '.' || policyname || ':' || permissive || ':' || cmd as n from pg_policies where tablename in ('consent_notices', 'consent_records') order by 1"),
        'table_grants' => $names("select table_name || ':' || privilege_type as n from information_schema.role_table_grants where table_name in ('consent_notices', 'consent_records') and grantee = 'app_user' order by 1"),
        'column_grants' => $names("select table_name || '.' || column_name || ':' || privilege_type as n from information_schema.column_privileges where table_name in ('consent_notices', 'consent_records') and grantee = 'app_user' and privilege_type in ('INSERT', 'UPDATE') order by 1"),
        'constraints' => $names("select conname || ':' || contype::text || ':' || condeferrable || ':' || condeferred as n from pg_constraint where conrelid in (to_regclass('public.consent_notices'), to_regclass('public.consent_records')) order by 1"),
        'indexes' => $names("select indexdef as n from pg_indexes where tablename in ('consent_notices', 'consent_records') order by indexname"),
    ];
}

it('has the shape it was designed with, and rolls back and forward twice on a real database', function (): void {
    $migration = require base_path('database/migrations/2112_01_01_000000_create_consent_records.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = cnsShape();
        expect($shape['tables'])->toBe(['consent_notices', 'consent_records'])
            ->and($shape['rls'])->toBe(['consent_notices:true:true', 'consent_records:true:true'])
            ->and($shape['policies'])->toBe([
                'consent_notices.consent_notices_delete_expired:RESTRICTIVE:DELETE',
                'consent_notices.consent_notices_no_update:RESTRICTIVE:UPDATE',
                'consent_notices.consent_notices_site_isolation:PERMISSIVE:ALL',
                'consent_records.consent_records_delete_expired:RESTRICTIVE:DELETE',
                'consent_records.consent_records_no_update:RESTRICTIVE:UPDATE',
                'consent_records.consent_records_site_isolation:PERMISSIVE:ALL',
            ])
            // no UPDATE, no TRUNCATE; INSERT only on the columns the app fills
            ->and($shape['table_grants'])->toBe(['consent_notices:DELETE', 'consent_notices:SELECT', 'consent_records:DELETE', 'consent_records:SELECT'])
            ->and($shape['column_grants'])->toBe([
                'consent_notices.locale:INSERT', 'consent_notices.published_by:INSERT', 'consent_notices.site_id:INSERT', 'consent_notices.text:INSERT', 'consent_notices.version:INSERT',
                'consent_records.choices:INSERT', 'consent_records.gpc:INSERT', 'consent_records.notice_id:INSERT', 'consent_records.site_id:INSERT',
                'consent_records.source:INSERT', 'consent_records.visitor_key:INSERT',
            ])
            ->and($shape['constraints'])->toContain('consent_records_notice_fk:f:false:false', 'consent_notices_published_by_fk:f:false:false')
            ->and($shape['indexes'])->toContain(
                'CREATE INDEX consent_records_site_visitor_latest_idx ON public.consent_records USING btree (site_id, visitor_key, created_at DESC, id DESC)',
                'CREATE INDEX consent_records_site_notice_created_idx ON public.consent_records USING btree (site_id, notice_id, created_at)',
                'CREATE UNIQUE INDEX consent_notices_site_locale_version_unique ON public.consent_notices USING btree (site_id, locale, version)',
                'CREATE INDEX consent_notices_published_by_idx ON public.consent_notices USING btree (published_by) WHERE (published_by IS NOT NULL)',
            );

        $migration->down();
        expect(cnsShape()['tables'])->toBe([]);
        $migration->down();     // twice is harmless

        $migration->up();
        $migration->up();       // twice is harmless too
        cnsLaterMigrations();
        cnsLaterMigrations();   // and so are the later ones
        expect(cnsShape())->toEqual($shape);

        $migration->down();
        $migration->up();
        cnsLaterMigrations();
        expect(cnsShape())->toEqual($shape);
    } finally {
        $migration->up();
        cnsLaterMigrations();
        DB::setDefaultConnection($previous);
    }
});

it('refuses a row the endpoint or the banner settings would never write', function (): void {
    $notice = cnsNotice(1);
    $db = DB::connection('pgsql_admin');
    $record = ['site_id' => 1, 'visitor_key' => CNS_KEY, 'notice_id' => $notice, 'choices' => '{"analytics":true,"ads":false,"functional":true}', 'gpc' => false, 'source' => 'banner'];

    foreach ([
        ['visitor_key' => 'short'], ['visitor_key' => str_repeat('a', 65)], ['visitor_key' => 'AbCdEfGhIjKlMnOpQrStUv+/'],
        ['choices' => '{"analytics":true,"ads":false}'],                                       // a group missing
        ['choices' => '{"analytics":true,"ads":false,"functional":true,"necessary":true}'],     // an unknown group
        ['choices' => '{"analytics":"yes","ads":false,"functional":true}'],                    // not a boolean
        ['choices' => '[true,false,true]'],
        ['source' => 'api'],
        ['notice_id' => $notice + 1000],                                                       // no such notice
    ] as $bad) {
        expect(fn () => $db->table('consent_records')->insert([...$record, ...$bad]))->toThrow(QueryException::class);
    }
    $db->table('consent_records')->insert($record);

    foreach ([['locale' => 'VI'], ['version' => 'v 1'], ['text' => '[]'], ['text' => '"x"']] as $bad) {
        expect(fn () => $db->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => 'v9', 'text' => '{}', ...$bad]))->toThrow(QueryException::class);
    }
    expect(fn () => cnsNotice(1))->toThrow(QueryException::class);   // one notice per (website, locale, version)
});

it('lets a record point only at a notice of its own website', function (): void {
    $noticeOfA = cnsNotice(1);

    expect(fn () => cnsRecord(2, $noticeOfA))->toThrow(QueryException::class, 'consent_records_notice_fk');
});

it('keeps each website’s notices and records to itself, and shows none outside a website', function (): void {
    cnsRecord(1, cnsNotice(1));
    cnsRecord(2, cnsNotice(2), key: 'ZZZZZZZZZZZZZZZZZZZZZZ');
    $tenancy = app(Tenancy::class);

    expect($tenancy->enter(1, fn () => DB::table('consent_records')->pluck('visitor_key')->all()))->toBe([CNS_KEY])
        ->and($tenancy->enter(2, fn () => DB::table('consent_records')->pluck('visitor_key')->all()))->toBe(['ZZZZZZZZZZZZZZZZZZZZZZ'])
        ->and($tenancy->enter(1, fn () => DB::table('consent_notices')->count()))->toBe(1)
        // a raw query naming the other website still sees nothing of it
        ->and($tenancy->enter(1, fn () => DB::table('consent_records')->where('site_id', 2)->count()))->toBe(0)
        // outside any website: nothing (fail closed)
        ->and(DB::table('consent_records')->count())->toBe(0)
        ->and(DB::table('consent_notices')->count())->toBe(0);

    // and the app cannot write a row for another website from inside one
    expect(fn () => $tenancy->enter(1, fn () => DB::table('consent_notices')->insert(['site_id' => 2, 'locale' => 'vi', 'version' => 'x', 'text' => '{}'])))
        ->toThrow(QueryException::class, 'row-level security');
});

it('holds row-level security for the tables’ owner too (FORCE)', function (): void {
    cnsRecord(1, cnsNotice(1));
    $admin = DB::connection('pgsql_admin');

    // hand both tables to a plain, non-superuser owner for one rolled-back transaction and read as it
    $admin->beginTransaction();
    try {
        $admin->statement('CREATE ROLE consent_force_probe NOLOGIN NOSUPERUSER NOBYPASSRLS');
        $admin->statement('ALTER TABLE consent_notices OWNER TO consent_force_probe');
        $admin->statement('ALTER TABLE consent_records OWNER TO consent_force_probe');
        $admin->statement('SET LOCAL ROLE consent_force_probe');
        $seen = $admin->scalar('select count(*) from consent_records');
        $admin->statement("select set_config('app.current_site_id', '1', true)");
        $seenInSite = $admin->scalar('select count(*) from consent_records');
    } finally {
        $admin->rollBack();
    }

    expect($seen)->toBe(0)->and($seenInSite)->toBe(1);
});

it('refuses any UPDATE from the app, even of its own website’s rows', function (): void {
    $notice = cnsNotice(1);
    cnsRecord(1, $notice);
    $tenancy = app(Tenancy::class);

    expect(fn () => $tenancy->enter(1, fn () => DB::update("update consent_records set choices = '{\"analytics\":false,\"ads\":false,\"functional\":false}'")))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => $tenancy->enter(1, fn () => DB::update("update consent_notices set text = '{}'")))
        ->toThrow(QueryException::class, 'permission denied');
});

it('refuses a back-dated created_at from the app, so nothing written today can be made deletable', function (): void {
    $notice = cnsNotice(1);

    expect(fn () => app(Tenancy::class)->enter(1, fn () => DB::table('consent_records')->insert([
        'visitor_key' => CNS_KEY, 'notice_id' => $notice, 'site_id' => 1, 'choices' => '{"analytics":true,"ads":true,"functional":true}',
        'gpc' => false, 'source' => 'banner', 'created_at' => now()->subYears(4),
    ])))->toThrow(QueryException::class, 'permission denied');
});

it('deletes a record only once it is past 36 months, whatever the query asks', function (): void {
    $notice = cnsNotice(1, createdAt: (string) now()->subMonths(40));
    $old = cnsRecord(1, $notice, (string) now()->subMonths(36)->subDay());
    $live = cnsRecord(1, $notice, (string) now()->subMonths(36)->addDay(), 'LLLLLLLLLLLLLLLLLLLLLL');
    $fresh = cnsRecord(1, $notice, key: 'FFFFFFFFFFFFFFFFFFFFFF');

    $deleted = app(Tenancy::class)->enter(1, fn () => DB::delete('delete from consent_records where site_id = 1'));

    expect($deleted)->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('consent_records')->orderBy('id')->pluck('id')->all())->toBe([$live, $fresh])
        ->and($old)->not->toBe($live);
});

it('keeps a notice while a record points at it, and a live one whatever points at it', function (): void {
    $oldReferenced = cnsNotice(1, 'v1', (string) now()->subMonths(40));
    cnsRecord(1, $oldReferenced, (string) now()->subMonths(37));
    $live = cnsNotice(1, 'v2', (string) now()->subMonths(2));
    $tenancy = app(Tenancy::class);

    expect(fn () => $tenancy->enter(1, fn () => DB::delete('delete from consent_notices where id = ?', [$oldReferenced])))
        ->toThrow(QueryException::class, 'consent_records_notice_fk')
        ->and($tenancy->enter(1, fn () => DB::delete('delete from consent_notices where id = ?', [$live])))->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('consent_notices')->count())->toBe(2);
});

it('goes with a website removed for good, notices and records together', function (): void {
    cnsRecord(2, cnsNotice(2), key: 'BBBBBBBBBBBBBBBBBBBBBB');
    cnsRecord(1, cnsNotice(1));
    $admin = DB::connection('pgsql_admin');

    $admin->table('sites')->where('id', 2)->delete();

    expect($admin->table('consent_records')->pluck('site_id')->all())->toBe([1])
        ->and($admin->table('consent_notices')->pluck('site_id')->all())->toBe([1]);
});

it('lets the app name the account that published a notice, and change it no more than the text', function (): void {
    $user = User::factory()->create();
    $tenancy = app(Tenancy::class);

    $tenancy->enter(1, fn () => DB::table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => '2', 'text' => '{}', 'published_by' => $user->id]));

    expect(DB::connection('pgsql_admin')->table('consent_notices')->value('published_by'))->toBe($user->id)
        ->and(fn () => $tenancy->enter(1, fn () => DB::update('update consent_notices set published_by = null')))
        ->toThrow(QueryException::class, 'permission denied');
});

it('empties the author of a notice when that account is removed, append-only rules and all', function (): void {
    $gone = User::factory()->create();
    $kept = User::factory()->create();
    $admin = DB::connection('pgsql_admin');
    foreach ([[1, 'a', $gone->id], [2, 'b', $gone->id], [1, 'c', $kept->id]] as [$site, $version, $by]) {
        $admin->table('consent_notices')->insert(['site_id' => $site, 'locale' => 'vi', 'version' => $version, 'text' => '{}', 'published_by' => $by]);
    }

    // the key's ON DELETE SET NULL runs as the table's owner and is not held by the no-update policy
    $admin->table('users')->where('id', $gone->id)->delete();

    expect($admin->table('consent_notices')->orderBy('version')->pluck('published_by', 'version')->all())
        ->toBe(['a' => null, 'b' => null, 'c' => $kept->id])
        ->and(fn () => $admin->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => 'd', 'text' => '{}', 'published_by' => $gone->id]))
        ->toThrow(QueryException::class, 'consent_notices_published_by_fk');
});
