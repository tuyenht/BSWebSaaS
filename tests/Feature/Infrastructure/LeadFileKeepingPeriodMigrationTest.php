<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The two migrations behind a CV's keeping period: keep_months and delete_after on the lead files, set
 * together or not at all, the period one of 1, 3, 6 and 12 months; then the index the sweeper finds the
 * ended ones by. Taken down and up again over a file that was there before, and run twice.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** @return array{columns: array<string, string>, valid: bool|null, index: string|null} */
function kpmShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'columns' => collect($db->select("select column_name, data_type, is_nullable from information_schema.columns where table_name = 'form_submission_files' and column_name in ('keep_months', 'delete_after')"))
            ->mapWithKeys(fn ($r): array => [$r->column_name => $r->data_type.($r->is_nullable === 'YES' ? ' null' : '')])->sortKeys()->all(),
        'valid' => $db->scalar("select convalidated from pg_constraint where conname = 'form_submission_files_keep_check'"),
        'index' => $db->scalar("select i.indexdef from pg_indexes i join pg_index x on x.indexrelid = to_regclass(i.indexname) where i.indexname = 'form_submission_files_expiry_idx' and x.indisvalid"),
    ];
}

function kpmInsert(?int $months, ?string $until): void
{
    DB::connection('pgsql_admin')->table('form_submission_files')->insert([
        'site_id' => 1, 'ulid' => (string) Str::ulid(), 'field_key' => 'cv', 'original_name' => 'x.pdf', 'size_bytes' => 1, 'status' => 'stored',
        'storage_key' => 'leads/x', 'keep_months' => $months, 'delete_after' => $until,
    ]);
}

it('adds the period, its check and its index, and takes them down and up again over the files already kept', function (): void {
    $columns = require base_path('database/migrations/2165_01_01_000000_add_keeping_period_to_form_submission_files.php');
    $index = require base_path('database/migrations/2166_01_01_000000_index_expiring_form_submission_files.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $after = kpmShape();
        expect($after['columns'])->toBe(['delete_after' => 'timestamp with time zone null', 'keep_months' => 'smallint null'])
            ->and($after['valid'])->toBeTrue()
            ->and($after['index'])->toContain('(site_id, delete_after, id) WHERE ((delete_after IS NOT NULL) AND (form_submission_id IS NOT NULL))');

        kpmInsert(null, null);
        $index->down();
        DB::transaction(fn () => $columns->down());
        expect(kpmShape())->toBe(['columns' => [], 'valid' => null, 'index' => null]);

        DB::transaction(fn () => $columns->up());
        $index->up();
        expect(kpmShape())->toBe($after)
            ->and(DB::table('form_submission_files')->whereNull('keep_months')->whereNull('delete_after')->count())->toBe(1);

        // a second run changes nothing
        $index->up();
        expect(kpmShape())->toBe($after);
    } finally {
        DB::transaction(fn () => $columns->up());
        $index->up();
        DB::setDefaultConnection($previous);
    }
});

it('takes the two together only, and only the four periods', function (): void {
    foreach ([1, 3, 6, 12] as $months) {
        kpmInsert($months, '2027-01-31 00:00:00+00');
    }
    kpmInsert(null, null);
    expect(DB::connection('pgsql_admin')->table('form_submission_files')->count())->toBe(5);

    foreach ([[3, null], [null, '2027-01-31 00:00:00+00'], [2, '2027-01-31 00:00:00+00'], [0, '2027-01-31 00:00:00+00'], [24, '2027-01-31 00:00:00+00']] as [$months, $until]) {
        expect(fn () => kpmInsert($months, $until))->toThrow(QueryException::class, 'form_submission_files_keep_check');
    }
});
