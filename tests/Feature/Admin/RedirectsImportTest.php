<?php

use App\Modules\Admin\Livewire\Settings\Redirects;
use App\Modules\Admin\Providers\AdminServiceProvider;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Redirects\RedirectBook;
use App\Modules\Cms\Redirects\RedirectImport;
use App\Modules\Cms\Routing\RedirectRules;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\FileUploadController;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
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

/** A file stored the way the upload endpoint stores one: its signed reference, as the browser sends it on. */
function rimpStored(string $csv): string
{
    FileUploadConfiguration::storage();

    return (string) (new FileUploadController)->validateAndStore([rimpFile($csv)], FileUploadConfiguration::disk())->first();
}

/** A temporary upload stored $hours ago (its path on the temporary disk). */
function rimpAged(string $name, int $hours): string
{
    $storage = FileUploadConfiguration::storage();
    $path = FileUploadConfiguration::path($name);
    $storage->put($path, 'x');
    touch($storage->path($path), now()->subHours($hours)->getTimestamp());

    return $path;
}

/** Whether a temporary upload and the name/type note Livewire keeps beside it are still stored. */
function rimpKept(TemporaryUploadedFile $file): array
{
    $storage = FileUploadConfiguration::storage();

    return [
        'file' => $storage->exists(FileUploadConfiguration::path($file->getFilename())),
        'note' => $storage->exists(FileUploadConfiguration::path($file->getFilename().'.json')),
    ];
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
    rimpIn(fn () => app(OverrideSiteFeature::class)->handle(RedirectRules::EXTERNAL_FEATURE, true, null, 'Thử chuyển hướng ra ngoài'));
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

it('takes the first row as the column names only when it cannot be a redirect, and reports it otherwise', function (string $csv, int $ok, array $errs, ?string $firstFrom): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(function () use ($admin, $csv, $ok, $errs, $firstFrom): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')->set('csvFile', rimpFile($csv))
            ->assertSet('csvError', '')->assertSet('csvOkN', $ok)->assertSet('csvErrN', count($errs));

        expect($page->get('csvErrs'))->toBe($errs);
        if ($firstFrom !== null) {
            expect($page->get('csvOk')[0]['from'])->toBe($firstFrom);
        }
    });
})->with([
    // an address needs no "/": the first row is a redirect, not the column names
    'no column names, the first old address without a slash' => fn () => ["vi,gioi-thieu.html,/gioi-thieu,301\nvi,/b-cu,/b-moi,301\n", 2, [], '/gioi-thieu.html'],
    'one row, default language, old address without a slash' => fn () => [",gioi-thieu.html,/gioi-thieu,301\n", 1, [], '/gioi-thieu.html'],
    // a language that is off is still a redirect row: reported with its line, never dropped
    'a first row in a language that is off' => fn () => ["fr,gioi-thieu.html,/x,301\nvi,/a-cu,/a-moi,301\n", 1, [rimpLine(1, __('admin.rd.csv_err_lang', ['lang' => 'fr', 'list' => 'vi, en']))], '/a-cu'],
    // the column names are found on the first line that is not blank
    'column names after a blank line' => fn () => ["\nngon_ngu,dia_chi_cu,dia_chi_moi,kieu\nvi,/a-cu,/a-moi,301\n", 1, [], '/a-cu'],
    'semicolon column names after a blank line' => fn () => ["\r\nngon_ngu;dia_chi_cu;dia_chi_moi;kieu\r\nvi;/a-cu;/a-moi;302\r\n", 1, [], '/a-cu'],
]);

it('shows a sample in the admin’s language that the import reads as column names and two rows', function (string $locale): void {
    $admin = blockLibraryUser(1, 'admin');
    $sample = __('admin.rd.csv_sample', [], $locale);

    expect(Lang::has('admin.rd.csv_sample', $locale, false))->toBeTrue();

    rimpIn(fn () => Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
        ->set('csvFile', rimpFile($sample."\n"))
        ->assertSet('csvError', '')->assertSet('csvOkN', 2)->assertSet('csvErrN', 0));
})->with(['vi', 'en', 'ja', 'zh']);

it('shows the sample from the language file, not written into the screen', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(fn () => Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
        ->assertSee(__('admin.rd.csv_sample')));

    $view = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/livewire/settings/redirects.blade.php'));
    expect($view)->not->toContain('ngon_ngu')->not->toContain('/san-pham-cu');
});

it('deletes the chosen file and clears the preview when the dialog is closed in the browser', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
            ->set('csvFile', rimpFile("vi,/mot,/dich-1,301\n"))->assertSet('csvReady', true);
        $file = $page->get('csvFile');
        expect($file)->toBeInstanceOf(TemporaryUploadedFile::class)->and($file->exists())->toBeTrue();

        // a request that only carries the flag closed (the dialog's dismiss call carries it too)
        $page->set('csvOpen', false)
            ->assertSet('csvFile', null)->assertSet('csvReady', false)->assertSet('csvOkN', 0)->assertSet('csvOk', []);

        expect($file->exists())->toBeFalse();
    });

    expect(rimpRows(1))->toBe([]);
});

it('deletes the chosen file at once when the dialog is closed in the browser, drawing nothing again', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
            ->set('csvFile', rimpFile("vi,/mot,/dich-1,301\n"))->assertSet('csvReady', true);
        $file = $page->get('csvFile');

        // ✕, Escape or the backdrop: hidden in the browser, then dismiss="closeCsv" runs on the server
        $page->call('closeCsv')
            ->assertSet('csvOpen', false)->assertSet('csvFile', null)->assertSet('csvReady', false);

        expect($page->effects)->not->toHaveKey('html')
            ->and($file->exists())->toBeFalse();
    });

    expect(rimpRows(1))->toBe([]);
});

it('refuses closing the dialog through its state to a member who may not manage settings', function (): void {
    $user = blockLibraryUser(1, 'viewer');

    rimpIn(fn () => Livewire::actingAs($user)->test(Redirects::class)->set('csvOpen', false)->assertForbidden());
});

it('reads the redirects its checks follow in a few queries, still catching a loop through a saved one or inside the file', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    rimpIn(fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/da-co', 'to_path' => '/chuoi-1', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]));

    // a chain written backwards: each row's new address already leads on, up to the length a loop check follows
    $lines = array_map(fn (int $i): string => "vi,/c-{$i},/c-".($i + 1).',301', range(100, 1));
    $lines[] = 'vi,/chuoi-1,/da-co,301';
    $lines[] = 'vi,/c-101,/c-95,301';
    $lines[] = 'vi,/da-co,/khac,301';

    rimpIn(function () use ($admin, $lines): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv');
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $page->set('csvFile', rimpFile(implode("\n", $lines)."\n"))->assertSet('csvOkN', 100)->assertSet('csvErrN', 3);

        // one write per good row and a handful of reads, never one read per row and per step
        expect($queries)->toBeLessThan(100 + 25);
        expect($page->get('csvErrs'))->sequence(
            fn ($e) => $e->toStartWith('Dòng 101: ')->toContain('/chuoi-1 → /da-co → /chuoi-1'),
            fn ($e) => $e->toStartWith('Dòng 102: ')->toContain('/c-101 → /c-95 → /c-96'),
            fn ($e) => $e->toBe(rimpLine(103, __('admin.rd.err_taken', ['to' => '/chuoi-1']))),
        );
    });

    expect(rimpRows(1))->toHaveCount(1);
});

it('refuses every step of an upload to a member who may not manage settings, before anything runs', function (string $role): void {
    $user = blockLibraryUser(1, $role);
    $signed = rimpStored("vi,/a,/b,301\n");
    // Livewire clears day-old uploads when it takes one: a refused call must not get that far
    $old = rimpAged('cu-'.$role.'.csv', 25);

    rimpIn(function () use ($user, $signed): void {
        foreach ([
            ['_finishUpload', 'csvFile', [$signed], false],
            ['_uploadErrored', 'csvFile', json_encode(['errors' => ['files.0' => ['too big']]]), false],
            ['_uploadErrored', 'csvFile', null, false],
            ['_removeUpload', 'csvFile', 'x.csv'],
        ] as $call) {
            Livewire::actingAs($user)->test(Redirects::class)->call(...$call)->assertForbidden();
        }
        // set() runs the browser's whole upload (start, store, finish), refused at its start. What the
        // test client then does with the later steps is no answer of the server's (a 404 here, an
        // exception there), so only "never a success" is checked; the day-old file below shows that
        // no step ran Livewire's cleanup.
        $page = Livewire::actingAs($user)->test(Redirects::class);
        expect(fn () => $page->set('csvFile', rimpFile("vi,/a,/b,301\n"))->assertSuccessful())->toThrow(Exception::class);
    });

    expect(FileUploadConfiguration::storage()->exists($old))->toBeTrue()
        ->and(rimpRows(1))->toBe([]);
})->with(['editor', 'viewer']);

it('takes a finished upload, its error or its removal for its own file field only', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    $signed = rimpStored("vi,/a,/b,301\n");

    rimpIn(function () use ($admin, $signed): void {
        foreach ([
            ['_finishUpload', 'search', [$signed], false],
            ['_finishUpload', 'csvFile', [$signed], true],
            ['_finishUpload', 'csvFile', [], false],
            ['_finishUpload', 'csvFile', [$signed, $signed], false],
            ['_finishUpload', 'csvFile', ['x' => $signed], false],
            ['_finishUpload', 'csvFile', [null], false],
            ['_uploadErrored', 'search', null, false],
            ['_removeUpload', 'search', 'x.csv'],
        ] as $call) {
            Livewire::actingAs($admin)->test(Redirects::class)->call(...$call)->assertForbidden();
        }
    });
});

it('says a file the upload refused is over 1 MB in the dialog’s own words', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(fn () => Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
        ->call('_uploadErrored', 'csvFile', json_encode(['errors' => ['files.0' => ['The files.0 field must not be greater than 1024 kilobytes.']]]), false)
        ->assertSet('csvError', __('admin.rd.csv_err_size'))->assertSee(__('admin.rd.csv_err_size'))
        ->assertHasNoErrors()->assertDispatched('upload:errored', name: 'csvFile'));
});

it('deletes a chosen file with the note Livewire keeps beside it, when another is chosen, removed or the dialog closed', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv')
            ->set('csvFile', rimpFile("vi,/mot,/dich-1,301\n"))->assertSet('csvOkN', 1);
        $first = $page->get('csvFile');
        expect(rimpKept($first))->toBe(['file' => true, 'note' => true]);

        // another file while the first one's preview shows: the first is gone, the second previewed
        $page->set('csvFile', rimpFile("vi,/hai,/dich-2,301\nvi,/ba,/dich-3,301\n"))->assertSet('csvOkN', 2);
        $second = $page->get('csvFile');
        expect($second->getFilename())->not->toBe($first->getFilename())
            ->and(rimpKept($first))->toBe(['file' => false, 'note' => false])
            ->and(rimpKept($second))->toBe(['file' => true, 'note' => true]);

        // the dialog closed
        $page->call('closeCsv')->assertSet('csvFile', null);
        expect(rimpKept($second))->toBe(['file' => false, 'note' => false]);

        // Livewire's own remove
        $page->call('openCsv')->set('csvFile', rimpFile("vi,/bon,/dich-4,301\n"));
        $third = $page->get('csvFile');
        $page->call('_removeUpload', 'csvFile', $third->getFilename())->assertSet('csvFile', null);
        expect(rimpKept($third))->toBe(['file' => false, 'note' => false]);
    });

    expect(rimpRows(1))->toBe([]);
});

it('stores at most 1 MB through the upload endpoint, on its own disk, a few files a minute per member', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    FileUploadConfiguration::storage();
    $url = 'http://a.test'.URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), [], false);
    // as Livewire's script sends it: a form with the file, answered in JSON
    $send = fn (int $kb) => $this->actingAs($admin)->withHeader('Accept', 'application/json')
        ->post($url, ['files' => [UploadedFile::fake()->create('chuyen-huong.csv', $kb, 'text/csv')]]);

    $send(1025)->assertStatus(422)->assertJsonValidationErrors('files.0');
    $send(1024)->assertOk()->assertJsonCount(1, 'paths');
    expect(config('livewire.temporary_file_upload.disk'))->toBe('livewire-tmp')
        ->and(config('filesystems.disks.livewire-tmp'))->toMatchArray(['driver' => 'local', 'root' => storage_path('app/livewire-tmp')]);

    // the same signed address sent again: a few files a minute, then refused until the minute passes
    foreach (range(3, AdminServiceProvider::UPLOADS_PER_MINUTE) as $ignored) {
        $send(1)->assertOk();
    }
    $send(1)->assertStatus(429);
    $this->travel(61)->seconds();
    $send(1)->assertOk();
});

it('deletes the temporary uploads stored over a day ago, every hour', function (): void {
    $old = rimpAged('cu.csv', 25);
    $oldNote = rimpAged('cu.csv.json', 25);
    $fresh = rimpAged('moi.csv', 23);
    $storage = FileUploadConfiguration::storage();

    $this->artisan('uploads:purge-temporary')->expectsOutputToContain('Deleted 2 temporary upload file(s)')->assertSuccessful();

    expect($storage->exists($old))->toBeFalse()->and($storage->exists($oldNote))->toBeFalse()->and($storage->exists($fresh))->toBeTrue();
    $this->artisan('uploads:purge-temporary')->expectsOutputToContain('Deleted 0 temporary upload file(s)')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'uploads:purge-temporary'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('writes a file’s rows with no savepoint for each, still auditing each redirect to another website', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    rimpIn(fn () => app(OverrideSiteFeature::class)->handle(RedirectRules::EXTERNAL_FEATURE, true, null, 'Thử chuyển hướng ra ngoài'));
    $lines = [
        ...array_map(fn (int $i): string => "vi,/noi-{$i},/dich-{$i},301", range(1, 80)),
        ...array_map(fn (int $i): string => "vi,/ngoai-{$i},https://partner.example/{$i},302", range(1, 20)),
    ];

    rimpIn(function () use ($admin, $lines): void {
        $page = Livewire::actingAs($admin)->test(Redirects::class)->call('openCsv');
        $begun = 0;
        Event::listen(TransactionBeginning::class, function () use (&$begun): void {
            $begun++;
        });

        $page->set('csvFile', rimpFile(implode("\n", $lines)."\n"))->assertSet('csvOkN', 100)->assertSet('csvErrN', 0);
        // the run's own transaction and the screen's reads: never one per row
        expect($begun)->toBeLessThan(10)
            ->and(Redirect::query()->count())->toBe(0)
            ->and(DB::connection('pgsql_admin')->table('audit_logs')->count())->toBe(0);

        $begun = 0;
        $page->call('importCsv')->assertSet('toast', __('admin.rd.csv_done', ['n' => '100']));
        expect($begun)->toBeLessThan(10);
    });

    expect(rimpRows(1))->toHaveCount(100)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', RedirectBook::AUDIT_ADDED)->count())->toBe(20);
});

it('adds nothing at an address taken meanwhile, leaving the import’s transaction usable', function (): void {
    rimpIn(function (): void {
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/da-co', 'to_path' => '/a', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]);
        $book = app(RedirectBook::class);

        expect($book->addInTransaction('vi', '/da-co', '/b', 301, ['a.test']))->toBeNull()
            ->and(Redirect::query()->where('from_path', '/da-co')->value('to_path'))->toBe('/a');
        $added = $book->addInTransaction('vi', '/moi', '/c', 302, ['a.test']);
        expect($added)->toBeInstanceOf(Redirect::class)
            ->and($added->site_id)->toBe(1)->and($added->ulid)->not->toBeEmpty()->and($added->status_code)->toBe(302)
            ->and($added->source)->toBe(Redirect::SOURCE_MANUAL);
    });

    expect(array_column(rimpRows(1), 'to', 'from'))->toBe(['/da-co' => '/a', '/moi' => '/c']);
});

/** Runs $step while another list holds website 1's turn; a wait with no bound of its own ends at 8s. */
function rimpWhileAnotherListRuns(Closure $step): void
{
    config(['database.connections.rimp_rival' => config('database.connections.pgsql_admin')]);
    $rival = DB::connection('rimp_rival');
    $rival->beginTransaction();
    $rival->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['redirects:1']);
    try {
        rimpIn(function () use ($step): void {
            DB::statement("set local statement_timeout = '8s'");
            $before = DB::scalar("select current_setting('lock_timeout')");
            $step();
            expect(DB::scalar("select current_setting('lock_timeout')"))->toBe($before);
        });
    } finally {
        $rival->rollBack();
        DB::purge('rimp_rival');
    }
}

it('gives up on a preview, an import and a saved row while another list is being written, and says so', function (): void {
    $user = blockLibraryUser(1, 'admin');

    rimpWhileAnotherListRuns(function () use ($user): void {
        Livewire::actingAs($user)->test(Redirects::class)
            ->call('openCsv')->set('csvFile', rimpFile("vi,/cu,/moi,301\n"))
            ->assertSet('csvError', __('admin.settings.busy'))->assertSet('csvReady', false);
        Livewire::actingAs($user)->test(Redirects::class)
            ->call('openAdd')->set('edFrom', '/cu')->set('edTo', '/moi')->call('save')
            ->assertSet('toast', __('admin.settings.busy'))->assertSet('edOpen', true)->assertSet('edFrom', '/cu');
    });

    expect(rimpRows(1))->toBe([]);
});

it('puts the request’s own lock_timeout back once a saved row or a file import has its turn', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpIn(function () use ($admin): void {
        DB::statement("set local lock_timeout = '7s'");

        Livewire::actingAs($admin)->test(Redirects::class)
            ->call('openAdd')->set('edFrom', '/cu')->set('edTo', '/moi')->call('save')->assertSet('edOpen', false);
        expect(DB::scalar("select current_setting('lock_timeout')"))->toBe('7s');

        Livewire::actingAs($admin)->test(Redirects::class)
            ->call('openCsv')->set('csvFile', rimpFile("vi,/cu-hon,/moi,301\n"))->call('importCsv')
            ->assertSet('toast', __('admin.rd.csv_done', ['n' => '1']));
        expect(DB::scalar("select current_setting('lock_timeout')"))->toBe('7s');
    });
});

it('takes the turn before it checks a saved row', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    rimpWhileAnotherListRuns(function () use ($admin): void {
        Livewire::actingAs($admin)->test(Redirects::class)
            ->call('openAdd')->set('edFrom', '/cu')->call('save')
            ->assertSet('toast', __('admin.settings.busy'))->assertHasNoErrors()->assertSet('edOpen', true);
    });
});

it('writes nothing when another list took the turn between the preview and the import', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    $page = rimpIn(fn () => Livewire::actingAs($admin)->test(Redirects::class)
        ->call('openCsv')->set('csvFile', rimpFile("vi,/cu,/moi,301\n"))->assertSet('csvOkN', 1));

    rimpWhileAnotherListRuns(function () use ($page): void {
        $page->call('importCsv')->assertSet('csvError', __('admin.settings.busy'))->assertSet('csvReady', false);
    });

    expect(rimpRows(1))->toBe([]);
});

it('refuses in the dialog a default-language old address the website opens as another language’s, keeping such a row listed and removable', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    $old = rimpIn(fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/en/da-luu', 'to_path' => '/moi', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]));
    $refused = ['edFrom' => __('admin.rd.err_from_prefixed')];

    rimpIn(function () use ($admin, $old, $refused): void {
        foreach (['/en/about-us', '/vi/en/about-us', '/EN'] as $from) {
            $page = Livewire::actingAs($admin)->test(Redirects::class)
                ->call('openAdd')->set('edFrom', $from)->set('edTo', '/moi')->call('save');
            expect($page->errors()->first('edFrom'))->toBe($refused['edFrom'], $from);
        }

        Livewire::actingAs($admin)->test(Redirects::class)
            ->assertSee('/en/da-luu')
            ->call('openEdit', $old->ulid)->call('save')->assertHasErrors($refused)->call('closeEditor')
            ->call('switchCode', $old->ulid);
        expect($old->refresh()->status_code)->toBe(302);
        Livewire::actingAs($admin)->test(Redirects::class)
            ->call('trashOne', $old->ulid)
            ->call('askPurge', $old->ulid)->call('purgeNow');
    });
    expect(rimpRows(1))->toBe([]);

    // a language visitors cannot open is no language there: the address is looked up as it is
    DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->where('locale', 'en')->update(['is_public' => false]);
    rimpIn(function () use ($admin): void {
        app(SiteLocale::class)->forget();
        Livewire::actingAs($admin)->test(Redirects::class)
            ->call('openAdd')->set('edFrom', '/en/about-us')->set('edTo', '/moi')->call('save')->assertHasNoErrors();
    });
    expect(array_column(rimpRows(1), 'from'))->toBe(['/en/about-us']);
});

it('skips a file’s default-language row whose old address the website opens as another language’s, and takes the default language’s own code off', function (): void {
    $admin = blockLibraryUser(1, 'admin');
    $csv = "vi,/en/about-us,/moi,301\n,/vi/x,/moi,301\nen,/en/about-us,/moi,301\n";

    rimpIn(function () use ($admin, $csv): void {
        Livewire::actingAs($admin)->test(Redirects::class)
            ->call('openCsv')->set('csvFile', rimpFile($csv))
            ->assertSet('csvOkN', 2)->assertSet('csvErrN', 1)
            ->assertSee(rimpLine(1, __('admin.rd.err_from_prefixed')))
            ->call('importCsv');
    });

    // a row's own language code is not stored: the website looks the address up without it
    expect(rimpRows(1))->toBe([['from' => '/x', 'to' => '/moi', 'code' => 301, 'locale' => 'vi'], ['from' => '/about-us', 'to' => '/moi', 'code' => 301, 'locale' => 'en']]);
});
