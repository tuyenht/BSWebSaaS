<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * sites.last_admin_seen_at (when a member last opened the website's admin) and the `paused` status of a
 * free trial left idle: a nullable timestamptz with no default and no index, filled with the release's
 * moment for every website already there, and a validated status CHECK that takes `paused` beside the
 * four statuses before it and nothing else.
 */

const IDLE_MIG_ADD = 'migrations/2134_01_01_000000_add_last_admin_seen_at_and_paused_to_sites.php';

const IDLE_MIG_VALIDATE = 'migrations/2134_01_01_000100_validate_sites_status_check.php';

beforeEach(function (): void {
    seedTenancy();
});

afterEach(function (): void {
    seedTenancy();
});

/** Runs $work with the privileged connection as the default (ALTER needs it). */
function idleMigAsAdmin(Closure $work): void
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        DB::transaction(fn () => $work());
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** @return array{column: array<string, mixed>|null, check: array<string, mixed>|null, indexed: bool} */
function idleMigSchema(): array
{
    $admin = DB::connection('pgsql_admin');
    $column = $admin->selectOne("select data_type, is_nullable, column_default from information_schema.columns where table_schema = current_schema() and table_name = 'sites' and column_name = 'last_admin_seen_at'");
    $check = $admin->selectOne("select convalidated, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'sites'::regclass and conname = 'sites_status_check'");
    $indexed = $admin->selectOne("select 1 from pg_indexes where tablename = 'sites' and indexdef like '%last_admin_seen_at%'") !== null;

    return ['column' => $column === null ? null : (array) $column, 'check' => $check === null ? null : (array) $check, 'indexed' => $indexed];
}

it('adds a nullable visit time with no default and no index, and a validated status CHECK that takes paused', function (): void {
    $schema = idleMigSchema();

    expect($schema['column'])->toBe(['data_type' => 'timestamp with time zone', 'is_nullable' => 'YES', 'column_default' => null])
        ->and($schema['indexed'])->toBeFalse()
        ->and($schema['check']['convalidated'])->toBeTrue()
        ->and($schema['check']['def'])->toContain("'paused'")->toContain("'provisioning'")->toContain("'active'")
        ->toContain("'suspended'")->toContain("'archived'");

    $admin = DB::connection('pgsql_admin');
    $admin->table('sites')->where('id', 1)->update(['status' => 'paused']);
    expect($admin->table('sites')->where('id', 1)->value('status'))->toBe('paused');
    expect(fn () => $admin->table('sites')->where('id', 2)->update(['status' => 'sleeping']))
        ->toThrow(QueryException::class, 'sites_status_check');
});

it('refuses to go down while a website is paused, changing nothing', function (): void {
    /** @var Migration $add */
    $add = require database_path(IDLE_MIG_ADD);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'paused']);
    $before = idleMigSchema();

    expect(fn () => idleMigAsAdmin(fn () => $add->down()))
        ->toThrow(RuntimeException::class, '1 websites are paused');
    expect(idleMigSchema())->toBe($before);
});

it('starts every website already there at the release, so none counts its idle days from its creation', function (): void {
    /** @var Migration $add */
    $add = require database_path(IDLE_MIG_ADD);
    /** @var Migration $validate */
    $validate = require database_path(IDLE_MIG_VALIDATE);
    $admin = DB::connection('pgsql_admin');
    $admin->table('sites')->where('id', 1)->update(['last_admin_seen_at' => null, 'created_at' => now()->subDays(400)]);
    $admin->table('sites')->where('id', 2)->update(['last_admin_seen_at' => '2026-01-02 03:04:05+00']);

    try {
        idleMigAsAdmin(fn () => $add->up());
    } finally {
        idleMigAsAdmin(fn () => $validate->up());
    }

    $seen = $admin->table('sites')->orderBy('id')->pluck('last_admin_seen_at', 'id')->all();
    expect($seen[1])->not->toBeNull()
        ->and(now()->diffInMinutes((string) $seen[1], true))->toBeLessThan(5)
        ->and(CarbonImmutable::parse((string) $seen[2])->utc()->toIso8601String())->toBe('2026-01-02T03:04:05+00:00')
        ->and(idleMigSchema()['check']['convalidated'])->toBeTrue();
})->skip(getenv('CI') !== 'true', 'swaps the status CHECK of sites: runs on CI\'s own database only');

it('goes down and up again cleanly, each twice', function (): void {
    /** @var Migration $add */
    $add = require database_path(IDLE_MIG_ADD);
    /** @var Migration $validate */
    $validate = require database_path(IDLE_MIG_VALIDATE);
    $after = idleMigSchema();

    try {
        idleMigAsAdmin(function () use ($add, $validate): void {
            $validate->down();
            $add->down();
        });
        idleMigAsAdmin(fn () => $add->down());
        $down = idleMigSchema();
        expect($down['column'])->toBeNull()
            ->and($down['check']['convalidated'])->toBeTrue()
            ->and($down['check']['def'])->not->toContain("'paused'");
    } finally {
        idleMigAsAdmin(fn () => $add->up());
        idleMigAsAdmin(fn () => $add->up());
        idleMigAsAdmin(fn () => $validate->up());
        idleMigAsAdmin(fn () => $validate->up());
    }

    expect(idleMigSchema())->toBe($after);
})->skip(getenv('CI') !== 'true', 'drops and re-adds a column of sites: runs on CI\'s own database only');
