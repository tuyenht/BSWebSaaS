<?php

declare(strict_types=1);

use App\Modules\Signup\Support\AbuseReportKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The abuse_reports table: platform-wide with no row-level security (listed in RlsCoverageTest). The app
 * reads, adds and deletes reports and never rewrites one; a report outlives its website; no column holds a
 * network address.
 */

function abuseReportsMigration(): Migration
{
    return require database_path('migrations/2142_01_01_000000_create_abuse_reports.php');
}

/** Runs $step on the privileged connection, as migrations run. */
function asAbuseReportsMigrator(Closure $step): mixed
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        return $step();
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** @param  array<string, mixed>  $overrides */
function abuseReportRow(array $overrides = []): array
{
    return array_merge([
        'ulid' => (string) Str::ulid(), 'site_id' => 1, 'website_host' => 'a.test', 'kind' => 'fraud',
        'description' => null, 'reporter_email' => null, 'locale' => 'vi',
    ], $overrides);
}

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate abuse_reports restart identity');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate abuse_reports restart identity');
});

it('has its columns and indexes, and no row-level security', function (): void {
    $admin = DB::connection('pgsql_admin');

    $columns = array_map(
        static fn (object $c): array => [$c->column_name, $c->udt_name, $c->is_nullable],
        $admin->select("select column_name, udt_name, is_nullable from information_schema.columns where table_schema = 'public' and table_name = 'abuse_reports' order by ordinal_position"),
    );
    expect($columns)->toBe([
        ['id', 'int8', 'NO'],
        ['ulid', 'bpchar', 'NO'],
        ['site_id', 'int8', 'YES'],
        ['website_host', 'varchar', 'NO'],
        ['kind', 'varchar', 'NO'],
        ['description', 'text', 'YES'],
        ['reporter_email', 'citext', 'YES'],
        ['locale', 'varchar', 'NO'],
        ['is_mailed', 'bool', 'NO'],
        ['created_at', 'timestamptz', 'NO'],
    ]);

    $indexes = collect($admin->select("select indexname, indexdef from pg_indexes where schemaname = 'public' and tablename = 'abuse_reports'"))
        ->mapWithKeys(static fn (object $i): array => [$i->indexname => $i->indexdef])->all();
    expect($indexes)->toHaveCount(4)
        ->and($indexes['abuse_reports_site_id_created_at_index'])->toEndWith('USING btree (site_id, created_at)')
        ->and($indexes['abuse_reports_created_at_index'])->toEndWith('USING btree (created_at)');

    expect($admin->scalar("select relrowsecurity from pg_class where oid = 'abuse_reports'::regclass"))->toBeFalse();
});

it('lets the app read, add and delete reports, never rewrite one', function (): void {
    DB::table('abuse_reports')->insert(abuseReportRow());

    expect(DB::table('abuse_reports')->count())->toBe(1)
        ->and(fn () => DB::table('abuse_reports')->update(['kind' => 'other']))->toThrow(QueryException::class, 'permission denied')
        ->and(DB::table('abuse_reports')->delete())->toBe(1)
        ->and(DB::connection('pgsql_admin')->scalar("select has_table_privilege('app_user', 'abuse_reports', 'TRUNCATE')"))->toBeFalse();
});

it('takes every kind the form offers and no other', function (): void {
    foreach (AbuseReportKind::cases() as $kind) {
        DB::table('abuse_reports')->insert(abuseReportRow(['kind' => $kind->value]));
    }

    expect(DB::table('abuse_reports')->count())->toBe(count(AbuseReportKind::cases()))
        ->and(fn () => DB::table('abuse_reports')->insert(abuseReportRow(['kind' => 'spam'])))->toThrow(QueryException::class, 'abuse_reports_kind_check')
        ->and(fn () => DB::table('abuse_reports')->insert(abuseReportRow(['description' => str_repeat('a', 2001)])))->toThrow(QueryException::class, 'abuse_reports_description_check');
});

it('keeps a report and its address when the website is deleted', function (): void {
    DB::table('abuse_reports')->insert(abuseReportRow(['site_id' => 2, 'website_host' => 'b.test']));

    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->delete();

    $row = DB::table('abuse_reports')->first();
    expect($row?->site_id)->toBeNull()->and($row?->website_host)->toBe('b.test');
});

it('refuses to roll back while a report is stored', function (): void {
    DB::table('abuse_reports')->insert(abuseReportRow());

    expect(fn () => asAbuseReportsMigrator(fn () => abuseReportsMigration()->down()))
        ->toThrow(RuntimeException::class, 'Refused: abuse_reports holds 1 report(s)')
        ->and(DB::table('abuse_reports')->count())->toBe(1);
});

it('takes an empty table away and makes it again, with the same rights for the app', function (): void {
    asAbuseReportsMigrator(function (): void {
        try {
            abuseReportsMigration()->down();
            expect(DB::scalar("select to_regclass('public.abuse_reports')"))->toBeNull();
        } finally {
            abuseReportsMigration()->up();
        }
    });

    DB::table('abuse_reports')->insert(abuseReportRow());
    expect(DB::table('abuse_reports')->value('is_mailed'))->toBeFalse()
        ->and(DB::connection('pgsql_admin')->scalar("select has_table_privilege('app_user', 'abuse_reports', 'UPDATE')"))->toBeFalse();
});
