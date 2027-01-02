<?php

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The table of website exports: a website reads and writes its own rows only (RLS, forced, fail closed),
 * and holds at most one export a day that has not failed.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) + 2 (b.test)
    DB::connection('pgsql_admin')->statement('truncate site_exports restart identity cascade');
});

/** @param array<string, mixed> $attrs */
function setRow(int $site, array $attrs = []): SiteExport
{
    return app(Tenancy::class)->enter($site, fn (): SiteExport => SiteExport::query()->create(array_merge([
        'scope' => SiteExport::CONTENT, 'format' => SiteExport::ARCHIVE, 'status' => SiteExport::QUEUED,
        'locale' => 'vi', 'day' => '2027-01-01', 'requested_at' => now(),
    ], $attrs)));
}

it('shows a website only its own exports, and none at all without a website', function (): void {
    $mine = setRow(1);

    expect($mine->site_id)->toBe(1)
        ->and(strlen($mine->ulid))->toBe(26)
        ->and(app(Tenancy::class)->enter(1, fn () => SiteExport::query()->count()))->toBe(1)
        ->and(app(Tenancy::class)->enter(2, fn () => DB::table('site_exports')->count()))->toBe(0);

    DB::transaction(function (): void {
        DB::statement("select set_config('app.current_site_id', '', true)");
        expect(DB::table('site_exports')->count())->toBe(0);
    });
});

it('refuses a row written for another website, and a change of one', function (): void {
    $theirs = setRow(2);
    $changed = app(Tenancy::class)->enter(1, fn () => DB::table('site_exports')->where('id', $theirs->id)->update(['status' => 'failed']));

    expect($changed)->toBe(0)
        ->and(fn () => app(Tenancy::class)->enter(1, fn () => DB::table('site_exports')->insert([
            'site_id' => 2, 'ulid' => str_repeat('A', 26), 'scope' => 'content', 'format' => 'csv', 'status' => 'queued',
            'locale' => 'vi', 'day' => '2027-01-02', 'requested_at' => now(),
        ])))->toThrow(QueryException::class, 'row-level security');
});

it('forces row-level security on the table', function (): void {
    $flags = DB::connection('pgsql_admin')->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'site_exports'");

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
});

it('holds one export a website a day, not counting a failed one', function (): void {
    setRow(1, ['status' => SiteExport::FAILED]);
    setRow(1);
    setRow(2);
    setRow(1, ['day' => '2027-01-02']);

    expect(fn () => setRow(1))->toThrow(QueryException::class, 'site_exports_site_day_unique')
        ->and(fn () => setRow(1, ['status' => SiteExport::EXPIRED]))->toThrow(QueryException::class, 'site_exports_site_day_unique');
});

it('lets an export hold the library, and goes back to the content only with such rows there', function (): void {
    $columns = require base_path('database/migrations/2212_01_01_000000_let_a_site_export_hold_pictures.php');
    $check = require base_path('database/migrations/2213_01_01_000000_validate_the_scope_of_site_exports.php');
    $admin = DB::connection('pgsql_admin');
    $shape = fn (): array => [
        collect($admin->select("select column_name, data_type, is_nullable from information_schema.columns where table_name = 'site_exports' and column_name in ('next_media_id', 'last_media_id', 'files', 'attempt', 'unanswered', 'worked_at')"))
            ->mapWithKeys(fn (stdClass $row): array => [$row->column_name => $row->data_type.' '.$row->is_nullable])->sortKeys()->all(),
        (array) $admin->selectOne("select convalidated, pg_get_constraintdef(oid) as says from pg_constraint where conname = 'site_exports_scope_check'"),
    ];
    $add = function (string $day): void {
        foreach (['content', 'media', 'site'] as $n => $scope) {
            setRow(1, ['scope' => $scope, 'day' => $day.($n + 1)]);
        }
    };
    $scopes = fn (): array => $admin->table('site_exports')->orderBy('id')->pluck('scope')->all();
    $previous = DB::getDefaultConnection();
    $after = $shape();
    expect($after[0])->toBe([
        'attempt' => 'smallint NO', 'files' => 'jsonb YES', 'last_media_id' => 'bigint YES', 'next_media_id' => 'bigint YES', 'unanswered' => 'smallint NO', 'worked_at' => 'timestamp with time zone YES',
    ])
        ->and($after[1]['convalidated'])->toBeTrue();
    $add('2027-01-0');
    $run = function (Closure $step) use ($previous): void {
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction($step);
        } finally {
            DB::setDefaultConnection($previous);
        }
    };

    try {
        $run($check->down(...));
        $run($columns->down(...));
        expect($scopes())->toBe(['content'])->and($shape()[0])->toBe([])->and($shape()[1]['says'])->not->toContain('media')
            ->and(fn () => $add('2027-01-1'))->toThrow(QueryException::class, 'site_exports_scope_check');
    } finally {
        $run($columns->up(...));
        $run($check->up(...));
    }
    expect($shape())->toBe($after);
    $add('2027-01-2');
    expect($scopes())->toBe(['content', 'content', 'content', 'media', 'site'])
        ->and(fn () => setRow(1, ['scope' => 'everything', 'day' => '2027-02-01']))->toThrow(QueryException::class, 'site_exports_scope_check');

    // a second run changes nothing
    $run($columns->up(...));
    $run($check->up(...));
    expect($shape())->toBe($after);
});

it('never calls an export ready without its file, or expired with one', function (): void {
    expect(fn () => setRow(1, ['status' => SiteExport::READY]))->toThrow(QueryException::class, 'site_exports_ready_check')
        ->and(fn () => setRow(1, ['status' => SiteExport::EXPIRED, 'storage_key' => 'exports/x']))->toThrow(QueryException::class, 'site_exports_expired_check');
});
