<?php

use App\Modules\Cms\Models\Redirect;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Actions\ImportRedirects;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportSource;
use App\Modules\Import\Exceptions\ImportFault;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;

/*
 * An old website's addresses added as redirects through the redirect file's own checks: only by a member
 * who may change the settings, each old address once per language, one that is here never changed, a
 * refused one kept with its reason, never to another website, and a trial that leaves nothing.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    app()->setLocale('vi');
});

function imrMember(array $permissions = ['settings.manage'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'imr-admin-'.$site, $permissions));

    return $user->fresh() ?? $user;
}

/** @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $rows */
function imrImport(array $rows, User $actor, int $site = 1, bool $trial = false): ImportReport
{
    $items = array_map(static fn (array $row): ImportedRedirect => new ImportedRedirect(...$row), $rows);

    return app(ImportRedirects::class)->handle($site, new ImportBatch(ImportSource::Manual, ImportChannel::Cli, 'old.example', $items, $trial), $actor);
}

/** @return list<array{0: string, 1: string|null}> */
function imrSaid(ImportReport $report): array
{
    return array_map(static fn (ImportItemResult $item): array => [$item->outcome->value, $item->problem], $report->items);
}

function imrRows(string $table, int $site = 1): array
{
    return DB::connection('pgsql_admin')->table($table)->where('site_id', $site)->orderBy('id')->get()->all();
}

it('adds the good addresses, says what is wrong with the others, and keeps both with the run', function (): void {
    $admin = imrMember();
    app(Tenancy::class)->enter(1, fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/uu-dai', 'to_path' => '/khuyen-mai', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]));

    $report = imrImport([
        ['vi', '/cu.html', '/moi'], ['', 'https://a.test/cu-2/', '/moi-2', '302'], ['vi', '/uu-dai', '/khac'], ['vi', '/ra-ngoai', 'https://evil.example/x'],
        ['vi', '', '/moi'], ['vi', "/a\0b", '/moi'], ['fr', '/fr', '/moi'], ['vi', '/cu.html', '/moi'], ['vi', '/cu.html', '/moi-khac'],
    ], $admin);

    $run = imrRows('import_runs')[0];
    expect(imrSaid($report))->toBe([
        ['created', null], ['created', null], ['failed', __('admin.rd.err_taken', ['to' => '/khuyen-mai'])], ['failed', __('admin.rd.err_to_site')],
        ['failed', __('admin.rd.err_from_empty')], ['failed', __('import.address_unreadable')], ['failed', __('admin.rd.csv_err_lang', ['lang' => 'fr', 'list' => 'vi'])],
        ['skipped', __('import.already_here')], ['skipped', __('import.redirect_changed')],
    ])
        ->and(array_map(static fn (object $r): array => [$r->from_path, $r->to_path, $r->status_code], imrRows('redirects')))
        ->toBe([['/uu-dai', '/khuyen-mai', 301], ['/cu.html', '/moi', 301], ['/cu-2', '/moi-2', 302]])
        ->and(collect(imrRows('import_items'))->countBy('status')->all())->toEqual(['created' => 2, 'failed' => 3])
        ->and(array_unique(array_column(imrRows('import_items'), 'item_kind')))->toBe(['redirect'])
        ->and([$run->source_kind, $run->channel, $run->created_count, $run->skipped_count, $run->failed_count])->toBe(['manual', 'cli', 2, 2, 5])
        ->and($run->finished_at)->not->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->pluck('action')->all())->toBe(['import.run.finished']);
});

it('skips what it added before, never changing it, and tries a refused one again', function (): void {
    $admin = imrMember();
    imrImport([['vi', '/a', '/moi'], ['vi', '/b', 'https://evil.example/x']], $admin);

    expect(imrSaid(imrImport([['vi', 'https://www.old.example/a/', '/moi'], ['vi', '/a', '/moi'], ['vi', '/b', '/dung']], $admin)))
        ->toBe([['skipped', __('import.already_here')], ['skipped', __('import.already_here')], ['created', null]])
        ->and(imrSaid(imrImport([['vi', '/a', '/khac']], $admin)))->toBe([['skipped', __('import.redirect_changed')]])
        ->and(array_column(imrRows('redirects'), 'to_path'))->toBe(['/moi', '/dung'])
        ->and(imrRows('import_items'))->toHaveCount(2);
});

it('tries the list out and leaves nothing', function (): void {
    $admin = imrMember();
    $rows = [['vi', '/a', '/b'], ['vi', '/b', '/a'], ['vi', '/c', '']];

    $trial = imrImport($rows, $admin, trial: true);
    $left = array_map(static fn (string $table): array => imrRows($table), ['redirects', 'import_items', 'import_runs', 'audit_logs']);

    expect($left)->toBe([[], [], [], []])
        ->and([$trial->trial, $trial->runUlid, $trial->notice])->toBe([true, null, __('import.trial_notice')])
        ->and(array_column(imrSaid($trial), 0))->toBe(['created', 'failed', 'failed'])
        ->and(imrSaid(imrImport($rows, $admin)))->toBe(imrSaid($trial));
});

it('asks for the right to change the settings of this very website, an open one, and a list that fits', function (): void {
    $admin = imrMember();
    $many = array_map(static fn (int $n): array => ['vi', '/cu-'.$n, '/moi'], range(1, 501));

    expect(fn () => imrImport([['vi', '/a', '/b']], imrMember(['entries.create'])))->toThrow(AuthorizationException::class, __('import.redirects_forbidden'))
        ->and(fn () => imrImport([['vi', '/a', '/b']], imrMember(site: 2)))->toThrow(AuthorizationException::class)
        ->and(fn () => imrImport($many, $admin))->toThrow(ValidationException::class, __('import.batch_too_big', ['max' => 500]));
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'archived']);
    expect(fn () => imrImport([['vi', '/a', '/b']], $admin))->toThrow(SiteNotActive::class)
        ->and(imrRows('import_runs'))->toBe([])
        ->and(imrRows('redirects'))->toBe([]);
});

it('keeps the same old address apart on two websites', function (): void {
    imrImport([['vi', '/a', '/b-moi']], imrMember(site: 2), site: 2);

    expect(imrSaid(imrImport([['vi', '/a', '/moi']], imrMember())))->toBe([['created', null]])
        ->and(array_column(imrRows('redirects'), 'to_path'))->toBe(['/moi'])
        ->and(array_column(imrRows('redirects', 2), 'to_path'))->toBe(['/b-moi']);
});

it('undoes the whole list on a database fault, in plain words, and logs no address', function (): void {
    Exceptions::fake();
    $admin = imrMember();
    $broken = true;
    Event::listen('eloquent.retrieved: '.Redirect::class, function (Redirect $row) use (&$broken): void {
        if ($broken && $row->from_path === '/b') {
            DB::select('select cast(? as integer)', ['/dia-chi-rieng']);
        }
    });

    $report = imrImport([['vi', '/a', '/moi'], ['vi', '/b', '/moi']], $admin);
    $broken = false;

    expect(imrSaid($report))->toBe([['failed', __('import.fault')], ['failed', __('import.fault')]])
        ->and(imrRows('redirects'))->toBe([])
        ->and(imrRows('import_runs')[0]->failed_count)->toBe(2);
    Exceptions::assertReported(fn (ImportFault $e): bool => ! str_contains((string) $e, '/dia-chi-rieng'));
});

it('takes a full list with the same few reads as a short one', function (): void {
    $admin = imrMember();
    imrImport([['vi', '/khoi-dong', '/moi']], $admin);
    $rows = static fn (string $set, int $n): array => array_map(static fn (int $i): array => ['vi', "/{$set}-{$i}", '/moi'], range(1, $n));

    $short = countQueries(fn () => imrImport($rows('ngan', 10), $admin));
    $long = countQueries(fn () => imrImport($rows('dai', 500), $admin));

    // one write per redirect; the addresses already here are looked up in blocks
    expect($long - $short)->toBeLessThanOrEqual(490 + 2);
});
