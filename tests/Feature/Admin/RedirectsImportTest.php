<?php

use App\Modules\Admin\Livewire\Settings\Redirects;
use App\Modules\Admin\Support\Redirects\RedirectImport;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Routing\RedirectRules;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * «Nhập từ tệp» on «Chuyển hướng»: a CSV file of redirects (language, old address, new address,
 * kind). The file is judged by what it holds, never its name: at most 1 MB of UTF-8 text and at most
 * RedirectImport::MAX_ROWS rows. Choosing it shows a preview (the rows that will be added, and each
 * row that will be skipped with its line and why) and writes nothing; «Nhập N dòng» writes the good
 * rows together. Each row passes the add dialog's checks (this website's addresses only, another
 * website's https address only while the website may, no address twice, no loop, also inside the
 * file). Rows land in the current site only. settings.manage-gated, like the rest of the screen.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->statement('truncate audit_logs');
    DB::connection('pgsql_admin')->table('site_locales')->insert(
        ['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    );
    app(SiteLocale::class)->forget();
});

afterEach(function (): void {
    Livewire::flushState();
});

function rimpIn(Closure $step, int $site = 1): mixed
{
    return app(Tenancy::class)->enter($site, $step);
}

function rimpFile(string $csv, string $name = 'chuyen-huong.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $csv);
}

/** @return list<array{from: string, to: string, code: int, locale: string}> $site's rows, read past RLS */
function rimpRows(int $site): array
{
    return DB::connection('pgsql_admin')->table('redirects')->where('site_id', $site)->orderBy('id')
        ->get(['from_path', 'to_path', 'status_code', 'locale'])
        ->map(fn ($r): array => ['from' => (string) $r->from_path, 'to' => (string) $r->to_path, 'code' => (int) $r->status_code, 'locale' => (string) $r->locale])
        ->all();
}

function rimpLine(int $line, string $problem): string
{
    return __('admin.rd.csv_line', ['line' => $line, 'problem' => $problem]);
}

it('previews a file’s good rows and each skipped one with why, writes nothing, then imports the good ones', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    rimpIn(fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/uu-dai', 'to_path' => '/khuyen-mai', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]));

    $csv = implode("\n", [
        'ngon_ngu,dia_chi_cu,dia_chi_moi,kieu',
        'vi,/san-pham-cu,/san-pham,301',
        'vi,/uu-dai,/giam-gia,302',
        'vi,/khong-moi,,301',
        'vi,/x,/y,303',
        'fr,/a,/b,301',
        'en,/old-page,/about,302',
        'vi,/vong-a,/vong-b,301',
        'vi,/vong-b,/vong-a,301',
        'vi,https://evil.example/cu,/moi,301',
        'vi,/ra-ngoai,https://evil.example/x,301',
        ',/mac-dinh,/trang-chu,',
    ])."\n";

    rimpIn(function () use ($admin, $csv): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)
            ->call('openCsv')->assertSet('csvOpen', true)
            ->assertSee(__('admin.rd.csv_title'))->assertSee(__('admin.rd.csv_how'))->assertSee(__('admin.rd.csv_pick'))
            ->set('csvFile', rimpFile($csv))
            ->assertSet('csvReady', true)->assertSet('csvError', '')
            ->assertSet('csvOkN', 4)->assertSet('csvErrN', 7)
            ->assertSee(__('admin.rd.csv_ok_n', ['n' => '4']))->assertSee(__('admin.rd.csv_err_n', ['n' => '7']))
            ->assertSee(__('admin.rd.csv_import', ['n' => '4']));

        expect($page->get('csvOk'))->toBe([
            ['locale' => 'vi', 'from' => '/san-pham-cu', 'to' => '/san-pham', 'code' => 301],
            ['locale' => 'en', 'from' => '/old-page', 'to' => '/about', 'code' => 302],
            ['locale' => 'vi', 'from' => '/vong-a', 'to' => '/vong-b', 'code' => 301],
            ['locale' => 'vi', 'from' => '/mac-dinh', 'to' => '/trang-chu', 'code' => 301],
        ]);
        $errs = $page->get('csvErrs');
        expect($errs)->toHaveCount(7)
            ->and($errs[0])->toStartWith('Dòng 3: ')
            ->and($errs[1])->toBe(rimpLine(4, __('admin.rd.err_to_empty')))
            ->and($errs[2])->toBe(rimpLine(5, __('admin.rd.csv_err_kind', ['kind' => '303'])))
            ->and($errs[3])->toBe(rimpLine(6, __('admin.rd.csv_err_lang', ['lang' => 'fr', 'list' => 'vi, en'])))
            ->and($errs[4])->toStartWith('Dòng 9: ')->toContain('/vong-b → /vong-a → /vong-b')
            ->and($errs[5])->toBe(rimpLine(10, __('admin.rd.err_from_site')))
            ->and($errs[6])->toBe(rimpLine(11, __('admin.rd.err_to_site')));

        // the preview wrote nothing
        expect(Redirect::query()->count())->toBe(1);

        $page->call('importCsv')->assertSet('csvOpen', false)->assertSet('csvFile', null)
            ->assertSet('toast', __('admin.rd.csv_done_skipped', ['n' => '4', 'm' => '7']));
    });

    expect(rimpRows(1))->toBe([
        ['from' => '/uu-dai', 'to' => '/khuyen-mai', 'code' => 301, 'locale' => 'vi'],
        ['from' => '/san-pham-cu', 'to' => '/san-pham', 'code' => 301, 'locale' => 'vi'],
        ['from' => '/old-page', 'to' => '/about', 'code' => 302, 'locale' => 'en'],
        ['from' => '/vong-a', 'to' => '/vong-b', 'code' => 301, 'locale' => 'vi'],
        ['from' => '/mac-dinh', 'to' => '/trang-chu', 'code' => 301, 'locale' => 'vi'],
    ]);
});

it('takes another website’s https address only while the website may, auditing it on import and not on preview', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    rimpIn(fn () => app(OverrideSiteFeature::class)->handle(RedirectRules::EXTERNAL_FEATURE, true));
    $csv = "vi,/ra-ngoai,https://partner.example/x,301\nvi,/khong-an-toan,http://partner.example/y,301\n";

    rimpIn(function () use ($admin, $csv): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')->set('csvFile', rimpFile($csv))
            ->assertSet('csvOkN', 1)->assertSet('csvErrN', 1);

        expect($page->get('csvErrs')[0])->toStartWith('Dòng 2: ')
            ->and(DB::connection('pgsql_admin')->table('audit_logs')->count())->toBe(0)
            ->and(Redirect::query()->count())->toBe(0);

        $page->call('importCsv');
    });

    expect(rimpRows(1))->toBe([['from' => '/ra-ngoai', 'to' => 'https://partner.example/x', 'code' => 301, 'locale' => 'vi']])
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->count())->toBe(1);
});

it('refuses a file by what it holds, whatever its name says', function (string $bytes, string $message): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(function () use ($admin, $bytes, $message): void {
        Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')->set('csvFile', rimpFile($bytes, 'doi.csv'))
            ->assertSet('csvReady', false)->assertSet('csvError', $message)->assertSet('csvFile', null)
            ->assertSee($message);
    });

    expect(rimpRows(1))->toBe([]);
})->with([
    'a picture named .csv' => fn () => [base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), __('admin.rd.csv_err_type')],
    'text with a NUL byte' => fn () => ["vi,/a,/b,301\n\0vi,/c,/d,301\n", __('admin.rd.csv_err_type')],
    'not UTF-8' => fn () => ["vi,/gi\xE1i-thi\xEAu,/b,301\n", __('admin.rd.csv_err_type')],
    'only the column names' => fn () => ["ngon_ngu,dia_chi_cu,dia_chi_moi,kieu\n\n", __('admin.rd.csv_err_empty')],
    'larger than 1 MB' => fn () => [str_repeat("vi,/a,/b,301\n", intdiv(RedirectImport::MAX_BYTES, 13) + 1), __('admin.rd.csv_err_size')],
    'more rows than allowed' => fn () => [implode('', array_map(fn (int $i): string => "vi,/cu-{$i},/moi,301\n", range(1, RedirectImport::MAX_ROWS + 1))), __('admin.rd.csv_err_rows', ['max' => RedirectImport::MAX_ROWS])],
]);

it('reads a semicolon file from Excel with a BOM and no column names', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(fn () => Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
        ->set('csvFile', rimpFile("\xEF\xBB\xBFvi;/a-cu;/a-moi;302\r\nEN;/b-old;/b-new;\r\n"))
        ->assertSet('csvOkN', 2)->assertSet('csvErrN', 0)->call('importCsv'));

    expect(rimpRows(1))->toBe([
        ['from' => '/a-cu', 'to' => '/a-moi', 'code' => 302, 'locale' => 'vi'],
        ['from' => '/b-old', 'to' => '/b-new', 'code' => 301, 'locale' => 'en'],
    ]);
});

it('writes every row to the current website only, never another website’s', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    rimpIn(fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/trung', 'to_path' => '/cua-b', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]), 2);
    $before = rimpRows(2);
    $csv = "vi,/trung,/cua-a,301\nvi,https://b.test/cua-b-cu,/moi,301\nvi,/sang-b,https://b.test/trang,301\n";

    rimpIn(function () use ($admin, $csv): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')->set('csvFile', rimpFile($csv))
            ->assertSet('csvOkN', 1)->assertSet('csvErrN', 2);
        $page->call('importCsv');
    });

    expect(rimpRows(1))->toBe([['from' => '/trung', 'to' => '/cua-a', 'code' => 301, 'locale' => 'vi']])
        ->and(rimpRows(2))->toBe($before)
        ->and(DB::connection('pgsql_admin')->table('redirects')->whereNotIn('site_id', [1, 2])->count())->toBe(0);

    // the writer refuses to start when the database session is not the current website's
    rimpIn(function (): void {
        $current = app(CurrentSite::class);
        $current->setId(2);
        try {
            expect(fn () => app(RedirectImport::class)->run([['line' => 1, 'cells' => ['vi', '/lot', '/sang', '301']]], ['b.test'], false, true))
                ->toThrow(RuntimeException::class);
        } finally {
            $current->setId(1);
        }
    });

    expect(DB::connection('pgsql_admin')->table('redirects')->where('from_path', '/lot')->count())->toBe(0);
});

it('checks the file again on import, skipping a row taken since the preview', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
            ->set('csvFile', rimpFile("vi,/mot,/dich-1,301\nvi,/hai,/dich-2,301\n"))->assertSet('csvOkN', 2);
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/hai', 'to_path' => '/khac', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]);
        $page->call('importCsv')->assertSet('toast', __('admin.rd.csv_done_skipped', ['n' => '1', 'm' => '1']));
    });

    expect(array_column(rimpRows(1), 'to', 'from'))->toBe(['/hai' => '/khac', '/mot' => '/dich-1']);
});

it('refuses the import to a member who may not manage settings', function (string $role): void {
    $user = blockLibraryUser(1, $role);

    rimpIn(function () use ($user): void {
        foreach ([['openCsv'], ['closeCsv'], ['importCsv'], ['_startUpload', 'csvFile', [['name' => 'a.csv', 'size' => 10, 'type' => 'text/csv']], false]] as $call) {
            Livewire::actingAs($user)->test(Redirects::class)->call(...$call)->assertForbidden();
        }
    });

    expect(rimpRows(1))->toBe([]);
})->with(['editor', 'viewer']);

it('starts an upload for its own file field only', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(fn () => Livewire::actingAs($admin)->test(Redirects::class)
        ->call('_startUpload', 'search', [['name' => 'a.csv', 'size' => 10, 'type' => 'text/csv']], false)->assertForbidden());
});
