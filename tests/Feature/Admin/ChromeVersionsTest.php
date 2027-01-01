<?php

declare(strict_types=1);

use App\Modules\Admin\Models\SiteChromeVersion;
use App\Modules\Admin\Support\Settings\ChromeVersions;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * «Các bản trước» of the header and footer on real Postgres: what is recorded comes back as it was, the
 * newest 20 stay, and a website never sees, reads or trims another's. Constraint violations let the
 * exception leave enter(), so the aborted transaction rolls back cleanly.
 */

beforeEach(fn () => seedTenancy());

/** Record $count versions on a website, the header of each numbered from $from. */
function chromeVersions(int $site, int $count, int $from = 1): void
{
    app(Tenancy::class)->enter($site, function () use ($count, $from): void {
        for ($n = $from; $n < $from + $count; $n++) {
            app(ChromeVersions::class)->record(['n' => $n], ['rows' => []], null);
        }
    });
}

it('gives back a version as it was recorded, with who saved it and when', function (): void {
    $user = User::factory()->create(['name' => 'Lan']);
    $header = ['rows_version' => 1, 'rows' => [['id' => 'r1', 'cells' => [[], [['id' => 'i1', 't' => 'logo']], []]]]];
    $footer = ['copyright' => ['holder' => ['vi' => 'Công ty A']], 'factories' => []];
    $saved = Carbon::parse('2027-01-02 03:04:05', 'UTC');
    $recorded = app(Tenancy::class)->enter(1, fn (): SiteChromeVersion => app(ChromeVersions::class)->record($header, $footer, $user->id, $saved));

    app(Tenancy::class)->enter(1, function () use ($recorded, $header, $footer, $user, $saved): void {
        $read = app(ChromeVersions::class)->find($recorded->ulid);
        expect($read)->not->toBeNull()
            ->and($read->header)->toEqual($header)
            ->and($read->footer)->toEqual($footer)
            ->and($read->saved_by)->toBe($user->id)
            ->and($read->saved_at->equalTo($saved))->toBeTrue()
            ->and(app(ChromeVersions::class)->find('01HZZZZZZZZZZZZZZZZZZZZZZZ'))->toBeNull();

        $listed = app(ChromeVersions::class)->latest()->sole();
        expect($listed->ulid)->toBe($recorded->ulid)
            ->and($listed->savedBy?->name)->toBe('Lan')
            // a list of 20 does not carry 20 headers and footers
            ->and($listed->getAttributes())->not->toHaveKeys(['header', 'footer']);
    });
});

it('records a website that had no header or footer yet', function (): void {
    $version = app(Tenancy::class)->enter(1, fn (): SiteChromeVersion => app(ChromeVersions::class)->record([], [], null));

    app(Tenancy::class)->enter(1, fn () => expect(app(ChromeVersions::class)->find($version->ulid))
        ->header->toBe([])
        ->footer->toBe([])
        ->saved_by->toBeNull()
        ->saved_at->not->toBeNull());
});

it('keeps the newest 20 of each website, the last one recorded first', function (): void {
    chromeVersions(2, 3);
    chromeVersions(1, 22);

    $headers = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => SiteChromeVersion::query()->orderByDesc('id')->get()
        ->map(fn (SiteChromeVersion $v): int => $v->header['n'])->all());
    expect($headers(1))->toBe(range(22, 3))
        ->and($headers(2))->toBe([3, 2, 1]);

    // more than 20 there already: the next one recorded brings them back to 20
    DB::connection('pgsql_admin')->statement("insert into site_chrome_versions (ulid, site_id, header, footer) select lpad(g::text, 26, '0'), 2, '{\"n\": 0}', '{}' from generate_series(1, 30) g");
    chromeVersions(2, 1, 9);
    expect($headers(2))->toHaveCount(ChromeVersions::KEEP)
        ->and($headers(2)[0])->toBe(9)
        ->and($headers(1))->toHaveCount(ChromeVersions::KEEP);

    app(Tenancy::class)->enter(1, fn () => expect(app(ChromeVersions::class)->latest()->pluck('id')->all())
        ->toBe(SiteChromeVersion::query()->orderByDesc('id')->pluck('id')->all()));
});

it('shows a website nothing of another\'s, and nothing at all without a website', function (): void {
    chromeVersions(1, 2);
    $ulid = app(Tenancy::class)->enter(1, fn (): string => SiteChromeVersion::query()->firstOrFail()->ulid);

    app(Tenancy::class)->enter(2, function () use ($ulid): void {
        expect(app(ChromeVersions::class)->latest())->toBeEmpty()
            ->and(app(ChromeVersions::class)->find($ulid))->toBeNull()
            // the policy alone, past the model's scope
            ->and(DB::table('site_chrome_versions')->count())->toBe(0)
            ->and(DB::table('site_chrome_versions')->delete())->toBe(0)
            ->and(DB::table('site_chrome_versions')->update(['saved_by' => null]))->toBe(0);
    });
    expect(DB::table('site_chrome_versions')->count())->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('site_chrome_versions')->count())->toBe(2);
});

it('refuses a row written for another website', function (): void {
    app(Tenancy::class)->enter(1, fn () => DB::table('site_chrome_versions')
        ->insert(['ulid' => str_repeat('0', 26), 'site_id' => 2, 'header' => '{}', 'footer' => '{}']));
})->throws(QueryException::class, 'row-level security');

it('refuses a row written without a website', function (): void {
    DB::table('site_chrome_versions')->insert(['ulid' => str_repeat('0', 26), 'site_id' => 1, 'header' => '{}', 'footer' => '{}']);
})->throws(QueryException::class, 'row-level security');

it('refuses a header or footer that is no object, and a second version by the same ulid', function (array $row, string $constraint): void {
    chromeVersions(1, 1);
    $row = ['ulid' => str_repeat('0', 26), 'site_id' => 1, 'header' => '{}', 'footer' => '{}', ...$row];
    $admin = DB::connection('pgsql_admin');

    expect(fn () => $admin->transaction(function () use ($admin, $row): void {
        $admin->table('site_chrome_versions')->insert($row);
        $admin->table('site_chrome_versions')->insert(['header' => '{}', 'footer' => '{}'] + $row);
    }))->toThrow(QueryException::class, $constraint);
})->with([
    'header' => [['header' => '[]'], 'site_chrome_versions_header_check'],
    'footer' => [['footer' => '"x"'], 'site_chrome_versions_footer_check'],
    'ulid' => [[], 'site_chrome_versions_ulid_unique'],
]);

it('forces row level security, goes with its website and is dropped and built again', function (): void {
    chromeVersions(1, 1);
    chromeVersions(2, 1);
    $admin = DB::connection('pgsql_admin');
    $admin->table('sites')->where('id', 1)->delete();
    expect($admin->table('site_chrome_versions')->pluck('site_id')->all())->toBe([2]);

    $migration = require database_path('migrations/2208_01_01_000000_create_site_chrome_versions_table.php');
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $admin->transaction(function () use ($admin, $migration, &$gone): void {
            $migration->down();
            $gone = $admin->selectOne("select to_regclass('public.site_chrome_versions') is null as n")->n;
            $migration->up();
        });
    } finally {
        DB::setDefaultConnection($original);
    }

    $table = $admin->selectOne("select relrowsecurity and relforcerowsecurity as forced from pg_class where relname = 'site_chrome_versions'");
    expect($gone)->toBeTrue()->and($table->forced)->toBeTrue();
    chromeVersions(2, 1);
    expect($admin->table('site_chrome_versions')->count())->toBe(1);
});
