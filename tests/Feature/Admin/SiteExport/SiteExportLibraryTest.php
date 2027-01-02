<?php

use App\Modules\Admin\Jobs\MakeSiteExport;
use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Notifications\SiteExportNotification;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportLimits;
use App\Modules\Admin\Support\SiteExport\SiteExportOutcome;
use App\Modules\Admin\Support\SiteExport\SiteExportStorage;
use App\Modules\Admin\Support\SiteExport\StartSiteExport;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * An export that takes the library of pictures out, alone or beside the content: one file after another, each
 * whole by itself, every picture in exactly one of them; what happens to a picture the store does not
 * give, and to an export whose store, rights, time or worker fails between two files.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_exports, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    Storage::fake('exports');
    Storage::fake(MediaKey::disk());
    Queue::fake();
    $this->folder = storage_path('framework/testing/site-export-library-'.Str::random(8));
    File::ensureDirectoryExists($this->folder);
    selLimits($this->folder);
    $this->travelTo('2027-01-01 03:00:00+00:00');
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

const SEL_ALL = ['settings.manage', 'entries.view', 'entries.edit.any', 'catalog.view', 'media.view'];

/** @param  array<string, int>  $with */
function selLimits(string $folder, array $with = []): void
{
    app()->instance(SiteExportLimits::class, new SiteExportLimits(...['freeBytes' => 0, 'folder' => $folder, ...$with]));
}

/** @param  list<string>  $rights */
function selMember(int $site = 1, array $rights = SEL_ALL): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'sel-'.md5(implode(',', $rights)), $rights));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** @param  array<string, mixed>  $with */
function selPicture(string $name, int $bytes = 100_000, array $with = [], int $site = 1, bool $stored = true): Media
{
    $key = ($with['storage_key'] ?? null) ?? ($site === 1 ? 'aaaaaa/' : 'bbbbbb/').$name;
    if ($stored) {
        Storage::disk(MediaKey::disk())->put($key, str_repeat(substr($name, 0, 1), $bytes));
    }

    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => Str::beforeLast($name, '.'), 'hash' => hash('sha256', $key), 'storage_key' => $key, 'disk' => MediaKey::disk(),
        'original_filename' => 'Gốc '.$name, 'mime' => 'image/png', 'size' => $bytes, 'width' => 800, 'height' => 600, ...$with,
    ]));
}

function selPress(User $user, string $scope = SiteExport::MEDIA, int $site = 1, string $format = SiteExport::ARCHIVE): bool
{
    return app(Tenancy::class)->enter($site, fn (): bool => app(StartSiteExport::class)->start($user, $format, null, $scope));
}

function selLast(int $site = 1): SiteExport
{
    return app(Tenancy::class)->enter($site, fn (): SiteExport => SiteExport::query()->orderByDesc('id')->firstOrFail());
}

/** The newest run queued. */
function selNext(): MakeSiteExport
{
    return Queue::pushed(MakeSiteExport::class)->last();
}

function selRun(MakeSiteExport $job): void
{
    app()->forgetScopedInstances();   // as the worker does before each job
    app()->call([$job, 'handle']);
}

/** Run every job queued, in order, those they queue included; how many ran. */
function selWork(): int
{
    for ($ran = 0; $ran < 20 && ($job = Queue::pushed(MakeSiteExport::class)->values()->get($ran)) !== null; $ran++) {
        selRun($job);
    }

    return $ran;
}

/** @return array<string, string> path in file $file of the newest export => its bytes, tables as UTF-8 */
function selZip(int $file = 1, int $site = 1): array
{
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('exports')->path(SiteExportStorage::ofFile((string) selLast($site)->storage_key, $file)), ZipArchive::CHECKCONS))->toBeTrue();
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        $bytes = (string) $zip->getFromIndex($i);
        $picture = ! str_ends_with($name, '.csv') && ! str_ends_with($name, '.txt') && ! str_ends_with($name, '.html');
        expect($zip->statIndex($i)['comp_method'] === ZipArchive::CM_STORE)->toBe($picture);
        $out[$name] = str_ends_with($name, '.csv') ? mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE') : $bytes;
    }
    $zip->close();

    return $out;
}

/** @return list<array<string, string>> the lines of table $file, by column */
function selTable(array $zip, int $file = 1): array
{
    $lines = array_map(fn (string $line): array => str_getcsv($line, "\t", '"', ''), explode("\r\n", trim($zip['thu-vien-'.$file.'.csv'])));
    $head = array_shift($lines);

    return array_map(fn (array $line): array => array_combine($head, $line), $lines);
}

/** @param  array<string, string>  $zip @return list<string> */
function selPictures(array $zip): array
{
    return array_values(array_filter(array_keys($zip), fn (string $name): bool => str_starts_with($name, 'thu-vien/')));
}

/** The store of the pictures, as it is but for what $read answers; null: what it holds. */
function selStore(Closure $read, Closure|bool $exists = true): void
{
    $real = Storage::disk(MediaKey::disk());
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('readStream')->andReturnUsing(fn (string $key) => $read($key, $real));
    $disk->shouldReceive('exists')->andReturnUsing(fn (string $key): bool => $exists instanceof Closure ? $exists($key) : $exists);
    $disk->shouldReceive('size')->andReturnUsing(fn (string $key): int => $real->size($key));
    Storage::set(MediaKey::disk(), $disk);
}

it('puts every picture in exactly one of the files, each whole by itself, and gives the place away between two', function (): void {
    selLimits($this->folder, ['pictureBytes' => 150_000]);
    $pictures = collect(['mot-ab12.png', 'hai-cd34.png', 'ba-ef56.png'])->map(fn (string $name): Media => selPicture($name));
    expect(selPress(selMember()))->toBeTrue();
    $export = selLast();

    selRun(selNext());
    $between = selLast();
    $next = selNext();
    expect($between->status)->toBe(SiteExport::QUEUED)
        ->and($between->files)->toHaveCount(1)->and($between->files[0]['pictures'])->toBe(2)
        ->and($between->next_media_id)->toBe($pictures[1]->id)
        ->and($between->counts)->toMatchArray(['pictures' => 2, 'pictures_total' => 3, 'pictures_unread' => 0])
        ->and($between->worked_at)->not->toBeNull()
        ->and([$next->file, $next->attempt])->toBe([2, 1])->and($next->delay)->toBeGreaterThan(60)
        ->and(Cache::lock(MakeSiteExport::LOCK, 5)->get())->toBeTrue()
        ->and(File::allFiles($this->folder))->toBe([]);
    Cache::lock(MakeSiteExport::LOCK)->forceRelease();

    selRun($next);
    $made = selLast();
    $site = (string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('ulid');
    $keys = ['exports/'.$site.'/'.$export->ulid, 'exports/'.$site.'/'.$export->ulid.'-2'];
    $sizes = array_map(fn (string $key): int => Storage::disk('exports')->size($key), $keys);
    expect($made->status)->toBe(SiteExport::READY)->and($made->storage_key)->toBe($keys[0])
        ->and(Storage::disk('exports')->allFiles())->toEqualCanonicalizing($keys)
        ->and(array_column($made->files ?? [], 'bytes'))->toBe($sizes)->and($made->bytes)->toBe(array_sum($sizes))
        ->and(array_column($made->files ?? [], 'pictures'))->toBe([2, 1])
        ->and($made->counts)->toMatchArray(['pictures' => 3, 'pictures_total' => 3, 'pictures_unread' => 0])
        ->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(2);

    $zips = [1 => selZip(1), 2 => selZip(2)];
    $address = fn (Media $picture): string => app(MediaUrlResolver::class)->fileUrl($picture->storage_key);
    expect(selPictures($zips[1]))->toBe(['thu-vien/mot-ab12.png', 'thu-vien/hai-cd34.png'])
        ->and(selPictures($zips[2]))->toBe(['thu-vien/ba-ef56.png'])
        ->and($zips[2]['thu-vien/ba-ef56.png'])->toBe(str_repeat('b', 100_000))
        ->and(array_column([...selTable($zips[1]), ...selTable($zips[2], 2)], 'Địa chỉ'))->toBe($pictures->map($address)->all())
        ->and($zips[1]['DOC-TRUOC.txt'])->toContain('tệp số 1', 'còn tệp khác', 'chứa 2 ảnh')
        ->and($zips[2]['DOC-TRUOC-2.txt'])->toContain('tệp số 2', 'tệp cuối cùng', 'chứa 1 ảnh', 'thu-vien-2.csv');
    foreach ($zips as $n => $zip) {
        expect(array_column(selTable($zip, $n), 'Tệp trong bản xuất'))->toBe(selPictures($zip));
    }
    // unpacked into one folder, no file takes the place of another
    $names = array_map(mb_strtolower(...), [...array_keys($zips[1]), ...array_keys($zips[2])]);
    expect(array_unique($names))->toHaveCount(count($names));

    $audits = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'settings.content_export.%')->orderBy('id')->get(['action', 'meta']);
    expect($audits->pluck('action')->all())->toBe(['settings.content_export.created', 'settings.content_export.finished'])
        ->and($audits->map(fn (stdClass $row): string => json_decode($row->meta, true)['scope'])->all())->toBe(['media', 'media']);
});

it('puts the content and a small library in the one file an export always had', function (): void {
    $picture = selPicture('anh-ab12.png');
    app(Tenancy::class)->enter(1, fn () => Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $picture->id])
        ->translations()->create(['locale' => 'vi', 'title' => 'Bài', 'slug' => 'bai', 'status' => 'published', 'body' => ['blocks' => []]]));
    selPress(selMember(), SiteExport::SITE);
    expect(selWork())->toBe(1);

    $made = selLast();
    $zip = selZip();
    expect($made->status)->toBe(SiteExport::READY)
        ->and(Storage::disk('exports')->allFiles())->toBe([$made->storage_key])->and($made->storage_key)->toEndWith('/'.$made->ulid)
        ->and($made->counts)->toMatchArray(['posts' => 1, 'pages' => 0, 'pictures' => 1, 'pictures_total' => 1, 'pictures_unread' => 0])
        ->and(array_keys($zip))->toContain('bai-viet.csv', 'noi-dung/bai-viet/vi/bai.html', 'dia-chi-anh.csv', 'thu-vien-1.csv', 'thu-vien/anh-ab12.png', 'DOC-TRUOC.txt')
        // the picture of a text is found by the end of its address
        ->and($zip['bai-viet.csv'])->toContain('/anh-ab12.png')
        ->and($zip['DOC-TRUOC.txt'])->toContain('1 bài viết', 'chỉ gồm một tệp này', 'chứa 1 ảnh')->not->toContain('Ảnh không nằm trong tệp này');
});

it('goes on with the library once the content has used up the first file', function (): void {
    selLimits($this->folder, ['pictureSeconds' => 0]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember(), SiteExport::SITE);

    // no time is left for a picture beside the content; after it each run brings one at least
    expect(selWork())->toBe(3)->and(selLast()->status)->toBe(SiteExport::READY)
        ->and(array_column(selLast()->files ?? [], 'pictures'))->toBe([0, 1, 1])
        ->and(array_keys(selZip(1)))->toContain('trang.csv')->and(array_keys(selZip(2)))->not->toContain('trang.csv')
        ->and(selZip(2)['DOC-TRUOC-2.txt'])->toContain('thư viện ảnh');
});

it('describes every file of the library, documents and videos too, in the folder it lies in', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $folder = app(Tenancy::class)->enter(1, function (): MediaFolder {
        $top = MediaFolder::query()->create(['name' => 'Ảnh / 2026', 'slug' => 'anh-2026']);

        return MediaFolder::query()->create(['name' => '..', 'slug' => 'con', 'parent_id' => $top->id]);
    });
    selPicture('logo-ab12.png', with: ['folder_id' => $folder->id, 'original_filename' => '=HYPERLINK("x")', 'alt' => ['vi' => 'Biểu trưng', 'en' => 'Logo'], 'title' => ['en' => 'Our logo']]);
    selPicture('gia-cd34.pdf', with: ['mime' => 'application/pdf', 'width' => null, 'height' => null]);
    selPicture('phim-ef56.mp4', with: ['mime' => 'video/mp4']);
    selPress(selMember());
    selWork();

    $zip = selZip();
    [$logo, $pdf, $film] = selTable($zip);
    expect(selPictures($zip))->toBe(['thu-vien/Ảnh-2026/_/logo-ab12.png', 'thu-vien/gia-cd34.pdf', 'thu-vien/phim-ef56.mp4'])
        ->and($logo)->toMatchArray([
            'Tên tệp gốc' => "'=HYPERLINK(\"x\")", 'Loại' => 'Ảnh', 'Dung lượng (byte)' => '100000', 'Rộng (px)' => '800', 'Cao (px)' => '600',
            'Văn bản thay thế (vi)' => 'Biểu trưng', 'Văn bản thay thế (en)' => 'Logo', 'Tiêu đề ảnh (vi)' => '', 'Tiêu đề ảnh (en)' => 'Our logo', 'Trạng thái' => 'Có trong tệp này',
        ])
        ->and($pdf)->toMatchArray(['Loại' => 'Tài liệu', 'Rộng (px)' => '', 'Tên tệp gốc' => 'Gốc gia-cd34.pdf'])
        ->and($film['Loại'])->toBe('Video');
});

it('gives no two pictures one name, over all files, whatever their folder of the store or their capitals', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    $first = selPicture('anh.png', with: ['storage_key' => 'a/library/anh.png']);
    $second = selPicture('anh.png', with: ['storage_key' => 'a/cover/anh.png', 'collection' => 'cover']);
    $third = selPicture('anh.png', with: ['storage_key' => 'a/og/ANH.png', 'collection' => 'og']);
    $reserved = selPicture('con.png', with: ['storage_key' => 'a/library/con.png']);
    selPress(selMember());
    selRun(selNext());
    // the first one leaves between two files: the second keeps the name it has beside it
    app(Tenancy::class)->enter(1, fn () => $first->delete());
    foreach (range(2, 4) as $file) {
        selRun(selNext());
    }

    expect(selLast()->status)->toBe(SiteExport::READY)
        ->and(array_merge(...array_map(fn (int $file): array => selPictures(selZip($file)), [1, 2, 3, 4])))->toBe([
            'thu-vien/anh.png', 'thu-vien/anh-'.strtolower($second->ulid).'.png',
            'thu-vien/ANH-'.strtolower($third->ulid).'.png', 'thu-vien/_con-'.strtolower($reserved->ulid).'.png',
        ]);
});

it('keeps two websites apart while their exports take turns', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    foreach ([1 => 'aaa', 2 => 'bbb'] as $site => $mark) {
        selPicture($mark.'-1.png', site: $site);
        selPicture($mark.'-2.png', site: $site);
        selPress(selMember($site), site: $site);
    }
    expect(selWork())->toBe(4);

    foreach ([1 => 'aaa', 2 => 'bbb'] as $site => $mark) {
        $made = selLast($site);
        expect($made->status)->toBe(SiteExport::READY)->and($made->counts['pictures_total'] ?? null)->toBe(2)
            ->and([...selPictures(selZip(1, $site)), ...selPictures(selZip(2, $site))])->toBe(["thu-vien/{$mark}-1.png", "thu-vien/{$mark}-2.png"])
            ->and(implode('', selZip(1, $site)).implode('', selZip(2, $site)))->not->toContain($site === 1 ? 'bbb-' : 'aaa-');
    }
    expect(Storage::disk('exports')->allFiles())->toHaveCount(4);
});

it('leaves out what lies in the Trash, and makes one file of an empty library', function (): void {
    $picture = selPicture('bo-ab12.png');
    app(Tenancy::class)->enter(1, fn () => $picture->delete());
    selPress(selMember());
    selWork();

    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 0, 'pictures_total' => 0, 'pictures_unread' => 0])
        ->and(implode('', array_keys(selZip())).implode('', selZip()))->not->toContain('bo-ab12');
});

it('names a picture the store does not have, or no file can hold, and goes on', function (): void {
    selLimits($this->folder, ['maxBytes' => 1_000_000, 'roomBytes' => 100_000]);
    selPicture('mat-ab12.png', stored: false);
    selPicture('co-cd34.png');
    selPicture('to-ef56.png', 950_000);
    selPicture('sau-ab78.png');
    // the library remembers a size the store's whole object no longer has
    selPicture('doi-ab90.png', 5_000, ['size' => 4_000]);
    selPress(selMember());
    selWork();

    $made = selLast();
    $lines = collect(range(1, count($made->files ?? [])))->flatMap(fn (int $file): array => selTable(selZip($file), $file))->keyBy('Tên tệp gốc');
    expect($made->status)->toBe(SiteExport::READY)->and($made->counts)->toMatchArray(['pictures' => 3, 'pictures_total' => 5, 'pictures_unread' => 2])
        ->and($lines->map(fn (array $line): string => $line['Trạng thái'])->all())->toBe([
            'Gốc mat-ab12.png' => 'Không còn trong kho lưu trữ', 'Gốc co-cd34.png' => 'Có trong tệp này', 'Gốc to-ef56.png' => 'Lớn hơn mức một tệp chứa được',
            'Gốc sau-ab78.png' => 'Có trong tệp này', 'Gốc doi-ab90.png' => 'Có trong tệp này',
        ])
        ->and($lines['Gốc mat-ab12.png']['Tệp trong bản xuất'])->toBe('')->and($lines['Gốc mat-ab12.png']['Địa chỉ'])->toEndWith('/mat-ab12.png')
        ->and($lines['Gốc doi-ab90.png']['Dung lượng (byte)'])->toBe('5000')
        ->and(selZip()['DOC-TRUOC.txt'])->toContain('Có 1 mục không đưa vào tệp được');
});

it('counts a picture that breaks off on its way as not read', function (): void {
    selPicture('dut-ab12.png');
    selPicture('du-cd34.png');
    selStore(function (string $key, FilesystemAdapter $real) {
        if (! str_contains($key, 'dut')) {
            return $real->readStream($key);
        }
        $half = fopen('php://memory', 'w+b');
        fwrite($half, str_repeat('d', 500));
        rewind($half);

        return $half;
    });
    selPress(selMember());
    selWork();

    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 1, 'pictures_unread' => 1])
        ->and(array_column(selTable(selZip()), 'Trạng thái'))->toBe(['Chưa đọc được từ kho lưu trữ', 'Có trong tệp này'])
        ->and(selPictures(selZip()))->toBe(['thu-vien/du-cd34.png']);
});

it('offers nothing when the store of the pictures is down: two more tries, then the export and its files go', function (int $files): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    foreach (range(1, $files + 2) as $n) {
        selPicture("anh-{$n}.png");
    }
    selPress(selMember());
    for ($made = 0; $made < $files; $made++) {
        selRun(selNext());
    }
    expect(Storage::disk('exports')->allFiles())->toHaveCount($files);
    selStore(fn (): mixed => null, fn () => throw new RuntimeException('no answer'));
    if ($files > 0) {
        selLimits($this->folder, ['pictureSeconds' => 0]);   // the run is over before the store answered once
    }

    foreach ([1, 2] as $try) {
        selRun(selNext());
        expect(selLast()->status)->toBe(SiteExport::QUEUED)->and([selNext()->file, selNext()->attempt, selNext()->delay])->toBe([$files + 1, $try + 1, 60])
            ->and(Storage::disk('exports')->allFiles())->toHaveCount($files);
    }
    selRun(selNext());

    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('storage')->and(selLast()->storage_key)->toBeNull()
        ->and(Storage::disk('exports')->allFiles())->toBe([])->and(File::allFiles($this->folder))->toBe([])
        ->and(Queue::pushed(MakeSiteExport::class))->toHaveCount($files + 3);
})->with(['at the first file' => [0], 'at the second' => [1], 'at the third' => [2]]);

it('stops after twenty pictures in a row without an answer, not after as many the store says it does not have', function (): void {
    selPicture('co-ab12.png');
    foreach (range(1, 25) as $n) {
        selPicture("mat-{$n}.png", stored: false);
    }
    $asked = 0;
    selStore(function (string $key, FilesystemAdapter $real) use (&$asked) {
        $asked++;

        return str_contains($key, 'co-') ? $real->readStream($key) : null;
    }, fn () => throw new RuntimeException('no answer'));
    $user = selMember();
    selPress($user);
    selRun(selNext());
    expect($asked)->toBe(21)->and(selNext()->attempt)->toBe(2);

    selStore(fn (string $key, FilesystemAdapter $real) => $real->readStream($key), false);
    Storage::fake(MediaKey::disk())->put('aaaaaa/co-ab12.png', str_repeat('c', 100_000));
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 1, 'pictures_unread' => 25]);
});

it('does not call an export ready when the store has none of many pictures', function (): void {
    foreach (range(1, 21) as $n) {
        selPicture("mat-{$n}.png", stored: false);
    }
    selPress(selMember());
    expect(selWork())->toBe(3)->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('storage');
});

it('makes a file again when the private store refused it, and keeps the content to its one try', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    selRun(selNext());
    $real = Storage::disk('exports');
    $refuses = Mockery::mock(FilesystemAdapter::class);
    $refuses->shouldReceive('put')->once()->andReturn(false);
    Storage::set('exports', $refuses);
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::QUEUED)->and(selLast()->files)->toHaveCount(1);

    Storage::set('exports', $real);
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->files)->toHaveCount(2)
        ->and(selPictures(selZip(2)))->toBe(['thu-vien/hai-cd34.png']);

    selLimits($this->folder, ['seconds' => -1]);
    selPress(selMember(2), SiteExport::CONTENT, 2);
    selRun(selNext());
    expect(selLast(2)->status)->toBe(SiteExport::FAILED)->and(selLast(2)->error_code)->toBe('time');
});

it('does nothing in a run handed out twice, or in one of a file already made', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    $first = selNext();
    selRun($first);
    $before = selLast()->getAttributes();

    selRun($first);
    $first->failed(new MaxAttemptsExceededException);
    expect(selLast()->getAttributes())->toBe($before)->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(2);

    $second = selNext();
    selRun($second);
    selRun($second);
    $second->failed(new MaxAttemptsExceededException);
    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->files)->toHaveCount(2)
        ->and(Storage::disk('exports')->allFiles())->toHaveCount(2)
        ->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(2);
});

it('stops between two files when the asker lost the right to the library, and takes the files made with it', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    $user = selMember();
    selPress($user);
    selRun(selNext());
    expect(Storage::disk('exports')->allFiles())->toHaveCount(1);
    app(Tenancy::class)->enter(1, function () use ($user): void {
        $user->syncRoles([]);
        grantRole($user, 'sel-less', array_values(array_diff(SEL_ALL, ['media.view'])));
    });
    selRun(selNext());

    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('right')->and(selLast()->storage_key)->toBeNull()
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
});

it('takes its files away when the export ended while the second one was on its way', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    selRun(selNext());
    $real = Storage::disk('exports');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturnUsing(function (string $key, mixed $contents, mixed $options = []) use ($real): bool {
        app(Tenancy::class)->enter(1, fn () => selLastInside()->update(['status' => SiteExport::FAILED, 'error_code' => 'fault', 'finished_at' => now()]));

        return $real->put($key, $contents, $options);
    });
    $disk->shouldReceive('delete')->andReturnUsing(fn (string $key): bool => $real->delete($key));
    Storage::set('exports', $disk);
    selRun(selNext());

    expect($real->allFiles())->toBe([])->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->storage_key)->toBeNull()
        ->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(2);
});

it('waits for its next file as it waits for its first, and takes the files made with it when its turn never comes', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    selRun(selNext());
    $next = selNext();
    Cache::lock(MakeSiteExport::LOCK, 360)->get();

    selRun($next);
    expect(selNext())->not->toBe($next)->and([selNext()->file, selNext()->since])->toBe([2, $next->since])
        ->and(selLast()->status)->toBe(SiteExport::QUEUED);

    $this->travel(MakeSiteExport::WAIT_SECONDS)->seconds();
    Cache::lock(MakeSiteExport::LOCK, 360)->get();
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('busy')
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
});

it('fails a library that needs more files than an export may be', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1, 'maxFiles' => 2]);
    foreach (range(1, 3) as $n) {
        selPicture("anh-{$n}.png");
    }
    selPress(selMember());

    expect(selWork())->toBe(2)->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('too_many')
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
});

it('sweeps every file of an export, the one that was on its way included, and no export that still works', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    $this->travel(149)->minutes();
    selRun(selNext());

    // asked for five hours ago, a file made not long ago
    $this->travel(149)->minutes();
    $this->artisan('exports:sweep')->assertSuccessful();
    expect(selLast()->status)->toBe(SiteExport::QUEUED)->and(Storage::disk('exports')->allFiles())->toHaveCount(1);
    app(Tenancy::class)->enter(1, fn () => selLastInside()->update(['status' => SiteExport::RUNNING, 'worked_at' => now()->subMinutes(14)]));
    $this->artisan('exports:sweep')->assertSuccessful();
    expect(selLast()->status)->toBe(SiteExport::RUNNING);

    // lost while its second file was on its way
    Storage::disk('exports')->put(selLast()->storage_key.'-2', 'rest');
    $this->travel(2)->minutes();
    $this->artisan('exports:sweep')->expectsOutputToContain('Deleted 1 export file(s).')->assertSuccessful();
    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->storage_key)->toBeNull()
        ->and(Storage::disk('exports')->allFiles())->toBe([]);

    Queue::fake();
    selPress(selMember());
    expect(selWork())->toBe(2)->and(selLast()->status)->toBe(SiteExport::READY)->and(Storage::disk('exports')->allFiles())->toHaveCount(2);
    $this->travel(SiteExportStorage::KEEP_HOURS)->hours();
    $this->artisan('exports:sweep')->assertSuccessful();
    expect(selLast()->status)->toBe(SiteExport::EXPIRED)->and(Storage::disk('exports')->allFiles())->toBe([]);
});

function selLastInside(): SiteExport
{
    return SiteExport::query()->orderByDesc('id')->firstOrFail();
}

it('keeps the key while one of the files could not be deleted', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    selWork();
    $key = (string) selLast()->storage_key;
    $this->travel(SiteExportStorage::KEEP_HOURS)->hours();
    $asked = [];
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->andReturnUsing(function (string $one) use (&$asked, $key): bool {
        $asked[] = $one;

        return $one !== $key.'-2';
    });
    Storage::set('exports', $disk);

    $this->artisan('exports:sweep')->assertFailed();
    expect($asked)->toBe([$key, $key.'-2', $key.'-3'])->and(selLast()->storage_key)->toBe($key)->and(selLast()->status)->toBe(SiteExport::READY);
});

it('asks for the rights to what it holds', function (): void {
    $holds = fn (User $user, string $scope): bool => app(Tenancy::class)->enter(1, fn (): bool => app(SiteExportAccess::class)->allows($user, $scope));
    $all = [SiteExport::CONTENT, SiteExport::MEDIA, SiteExport::SITE];
    $may = fn (User $user): array => array_values(array_filter($all, fn (string $scope): bool => $holds($user, $scope)));
    $limited = selMember();
    app(Tenancy::class)->enter(1, fn () => MemberCategoryScope::query()->create([
        'user_id' => $limited->id, 'taxonomy_id' => Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0])->id,
    ]));

    expect($may(selMember()))->toBe($all)
        ->and($may(selMember(1, array_values(array_diff(SEL_ALL, ['media.view'])))))->toBe([SiteExport::CONTENT])
        ->and($may(selMember(1, ['settings.manage', 'media.view'])))->toBe([SiteExport::MEDIA])
        ->and($may(selMember(1, ['media.view', 'entries.view', 'entries.edit.any', 'catalog.view'])))->toBe([])
        ->and($may($limited))->toBe([SiteExport::MEDIA]);
    foreach ([SiteExport::MEDIA, SiteExport::SITE] as $scope) {
        expect(fn () => selPress(selMember(1, SiteExportAccess::PERMISSIONS), $scope))->toThrow(AuthorizationException::class)
            ->and(fn () => selPress(selMember(), $scope, format: SiteExport::CSV))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => selPress(selMember(), 'everything'))->toThrow(InvalidArgumentException::class);

    $user = selMember();
    $this->startSession();
    request()->setLaravelSession(session()->driver());
    $this->actingAs($user);
    app(SupportSession::class)->start(User::factory()->create(), $user, 1, 'hỗ trợ', now()->addHour());
    expect(fn () => selPress($user))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(DB::connection('pgsql_admin')->table('site_exports')->count())->toBe(0);
});

it('tells by mail what the export holds, and never of a format pictures do not have', function (string $locale): void {
    app()->setLocale($locale);
    $user = selMember();
    $mail = fn (string $scope, ?string $error): array => app(Tenancy::class)->enter(1, fn (): array => [
        ($message = (new SiteExportNotification(1, $error, '2027-01-02T03:00:00+00:00', null, $scope))->toMail($user))->subject, implode(' ', $message->introLines),
    ]);

    $seen = [];
    foreach (SiteExport::SCOPES as $scope) {
        foreach ([null, ...SiteExportOutcome::CODES] as $error) {
            [$subject, $text] = $mail($scope, $error);
            expect($subject.$text)->not->toContain('site_export.');
            $seen[$error === null ? 'ready' : 'failed'][$scope] = $subject;
            if ($scope !== SiteExport::CONTENT && in_array($error, ['size', 'time'], true)) {
                expect($text)->not->toContain(__('site_export.error.'.$error));
            }
        }
    }
    expect(array_unique($seen['ready']))->toHaveCount(3)->and(array_unique($seen['failed']))->toHaveCount(3);
    $less = selMember(1, SiteExportAccess::PERMISSIONS);
    expect(app(Tenancy::class)->enter(1, fn (): bool => (new SiteExportNotification(1, null, scope: SiteExport::SITE))->shouldSend($less, 'mail')))->toBeFalse();
})->with(['vi', 'en', 'ja', 'zh']);

it('reads a job queued before files had numbers as the first try of the first file', function (): void {
    $old = array_diff_key((new MakeSiteExport(1, 5, 100))->__serialize(), ['file' => 1, 'attempt' => 1]);
    $job = (new ReflectionClass(MakeSiteExport::class))->newInstanceWithoutConstructor();
    $job->__unserialize($old);

    expect([$job->exportId, $job->file, $job->attempt])->toBe([5, 1, 1]);
});

it('asks the database as often for forty pictures as for two', function (): void {
    $user = selMember();
    $count = function () use ($user): int {
        DB::connection('pgsql_admin')->statement('truncate site_exports restart identity cascade');
        selPress($user);

        return countQueries(fn () => selRun(selNext()));
    };
    foreach (range(1, 2) as $n) {
        selPicture("it-{$n}.png", 10);
    }
    $count();   // warm
    $few = $count();
    foreach (range(1, 38) as $n) {
        selPicture("nhieu-{$n}.png", 10);
    }

    expect($count())->toBe($few)->and(selLast()->counts['pictures'] ?? 0)->toBe(40);
});

it('takes no more memory for a big picture than for a small one', function (): void {
    $user = selMember();
    selPicture('nho-ab12.png', 10);
    selPress($user);
    selRun(selNext());   // warm
    DB::connection('pgsql_admin')->statement('truncate site_exports restart identity cascade');
    $size = 30 * 1024 * 1024;
    selPicture('to-ab12.png', 1, ['size' => $size]);
    $big = fopen(Storage::disk(MediaKey::disk())->path('aaaaaa/to-ab12.png'), 'wb');
    for ($n = 0; $n < 30; $n++) {
        fwrite($big, random_bytes(1024 * 1024));
    }
    fclose($big);
    selPress($user);
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    selRun(selNext());
    $used = memory_get_peak_usage() - $before;

    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->bytes)->toBeGreaterThan($size)
        ->and($used)->toBeLessThan(8 * 1024 * 1024);
});

it('never makes a file larger than the plain ZIP format holds', function (): void {
    $limits = new SiteExportLimits;
    // packed without compression it takes what it holds and the names
    expect(2 * $limits->maxBytes)->toBeLessThan(4 * 1024 ** 3)
        ->and($limits->pictureBytes + $limits->roomBytes)->toBeLessThan($limits->maxBytes)
        ->and($limits->pictureSeconds)->toBeLessThan($limits->seconds);
});
