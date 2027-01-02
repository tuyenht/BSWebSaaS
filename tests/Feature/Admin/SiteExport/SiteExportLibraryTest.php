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
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Notifications\SendQueuedNotifications;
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
        $picture = ! str_ends_with($name, '.csv') && ! str_ends_with($name, '.txt') && ! str_ends_with($name, '.html') && ! preg_match('~\Adata(-\d+)?/~', $name);
        // an empty list a machine reads is stored as it is, whatever was asked
        expect($zip->statIndex($i)['comp_method'] === ZipArchive::CM_STORE)->toBe($picture || (str_ends_with($name, '.ndjson') && $bytes === ''));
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

/** The store gives no answer for a picture whose name holds one of $names; every other it gives. */
function selSilent(array $names, ?Closure $asked = null): void
{
    selStore(function (string $key, FilesystemAdapter $real) use ($names, $asked) {
        $asked?->__invoke($key);

        return Str::contains($key, $names) ? null : $real->readStream($key);
    }, fn (string $key): bool => Str::contains($key, $names) ? throw new RuntimeException('no answer') : false);
}

/** @return list<string> the pictures of every file of the newest export, in order */
function selAllPictures(): array
{
    return array_merge(...array_map(fn (int $file): array => selPictures(selZip($file)), range(1, selLast()->finishedFiles())));
}

/** Two files: the first is made, the run of the second is handed back. */
function selSecond(string $folder): MakeSiteExport
{
    selLimits($folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    selRun(selNext());

    return selNext();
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
        // each read-me is true of its own file, and names the whole by what it holds
        ->and(selZip(1)['DOC-TRUOC.txt'])->toContain('Bản xuất nội dung và thư viện ảnh', 'không chứa ảnh', 'còn tệp khác')->not->toContain('thu-vien', 'Tên tệp ảnh ở đây')
        ->and(selZip(2)['DOC-TRUOC-2.txt'])->toContain('Bản xuất nội dung và thư viện ảnh', 'chứa 1 ảnh', 'sau khi bản xuất bắt đầu');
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
            'thu-vien/anh-'.strtolower($first->ulid).'.png', 'thu-vien/anh-'.strtolower($second->ulid).'.png',
            'thu-vien/ANH-'.strtolower($third->ulid).'.png', 'thu-vien/_con-'.strtolower($reserved->ulid).'.png',
        ]);
});

it('gives no name twice when a picture is deleted for good between two files, or added again', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    $twin = selPicture('anh.png', with: ['storage_key' => 'a/library/anh.png']);
    $alone = selPicture('logo-ab12.png');
    selPicture('anh.png', with: ['storage_key' => 'a/cover/anh.png', 'collection' => 'cover']);
    selPress(selMember());
    selRun(selNext());
    selRun(selNext());
    DB::connection('pgsql_admin')->table('media')->whereIn('id', [$twin->id, $alone->id])->delete();
    selPicture('logo-ab12.png');
    selRun(selNext());

    expect(selLast()->status)->toBe(SiteExport::READY)
        ->and(selAllPictures())->toBe(['thu-vien/anh-'.strtolower($twin->ulid).'.png', 'thu-vien/logo-ab12.png', 'thu-vien/anh.png'])
        ->and(selLast()->counts)->toMatchArray(['pictures' => 3, 'pictures_total' => 3]);
});

it('never counts more pictures than the library is said to have, whatever comes or goes meanwhile', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    $again = selPicture('hai-cd34.png');
    $gone = selPicture('ba-ef56.png');
    app(Tenancy::class)->enter(1, fn () => $again->delete());
    selPress(selMember());
    selRun(selNext());
    expect(selLast()->counts)->toMatchArray(['pictures' => 1, 'pictures_total' => 2]);

    // one comes back out of the Trash, one is added, one leaves
    app(Tenancy::class)->enter(1, fn () => $again->restore());
    selPicture('moi-ab12.png');
    selRun(selNext());
    expect(selLast()->counts)->toMatchArray(['pictures' => 2, 'pictures_total' => 2]);
    app(Tenancy::class)->enter(1, fn () => $gone->delete());
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 2, 'pictures_total' => 2, 'pictures_unread' => 0])
        ->and(selAllPictures())->toBe(['thu-vien/mot-ab12.png', 'thu-vien/hai-cd34.png']);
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
        ->and(implode('', array_keys(selZip())).implode('', selZip()))->not->toContain('bo-ab12')
        ->and(selZip()['DOC-TRUOC.txt'])->toContain('Bản xuất thư viện ảnh', 'không chứa ảnh', 'chỉ gồm một tệp này')->not->toContain('thu-vien', 'Tên tệp ảnh ở đây');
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

it('asks at once a second time for a picture the store gives no answer for, and once for one it does not have', function (): void {
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPicture('mat-ef56.png', stored: false);
    $asked = [];
    selStore(function (string $key, FilesystemAdapter $real) use (&$asked) {
        $asked[] = Str::afterLast($key, '/');

        return $asked === ['mot-ab12.png'] ? throw new RuntimeException('no answer') : $real->readStream($key);
    }, false);
    selPress(selMember());

    expect(selWork())->toBe(1)->and($asked)->toBe(['mot-ab12.png', 'mot-ab12.png', 'hai-cd34.png', 'mat-ef56.png'])
        ->and(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 2, 'pictures_unread' => 1]);
});

it('makes the file again for a picture that breaks off on its way, then offers it without, and says so', function (): void {
    selPicture('dut-ab12.png');
    selPicture('du-cd34.png');
    $asked = 0;
    selStore(function (string $key, FilesystemAdapter $real) use (&$asked) {
        if (! str_contains($key, 'dut')) {
            return $real->readStream($key);
        }
        $asked++;
        $half = fopen('php://memory', 'w+b');
        fwrite($half, str_repeat('d', 500));
        rewind($half);

        return $half;
    });
    selPress(selMember());
    foreach ([1, 2] as $try) {
        selRun(selNext());
        expect(selLast()->status)->toBe(SiteExport::QUEUED)->and([selNext()->file, selNext()->attempt, selNext()->delay])->toBe([1, $try + 1, 60]);
    }
    selRun(selNext());

    $told = Queue::pushed(SendQueuedNotifications::class)->map(fn (SendQueuedNotifications $job): array => [$job->notification->error, $job->notification->leftOut])->all();
    expect($told)->toBe([[null, 1]])->and($asked)->toBe(6)->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(3)
        ->and(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 1, 'pictures_unread' => 1])
        ->and(array_column(selTable(selZip()), 'Trạng thái'))->toBe(['Chưa đọc được từ kho lưu trữ', 'Có trong tệp này'])
        ->and(selPictures(selZip()))->toBe(['thu-vien/du-cd34.png']);
});

it('fails when the store was silent for the last three pictures, and not for the last two', function (int $silent, string $status, ?string $error): void {
    selPicture('co-ab12.png');
    foreach (range(1, $silent) as $n) {
        selPicture("im-{$n}.png");
    }
    selSilent(['im-']);
    selPress(selMember());

    expect(selWork())->toBe(3)->and(selLast()->status)->toBe($status)->and(selLast()->error_code)->toBe($error)
        ->and(Storage::disk('exports')->allFiles())->toHaveCount($error === null ? 1 : 0);
    if ($error === null) {
        expect(selLast()->counts)->toMatchArray(['pictures' => 1, 'pictures_total' => 3, 'pictures_unread' => 2]);
    }
})->with(['two' => [2, SiteExport::READY, null], 'three' => [3, SiteExport::FAILED, 'reading']]);

it('counts the pictures without an answer on from one file to the next', function (bool $answers): void {
    selLimits($this->folder, ['maxBytes' => 1_000_000, 'roomBytes' => 100_000]);
    selPicture('co-ab12.png');
    selPicture('im-1.png');
    selPicture('im-2.png');
    selPicture('to-ef56.png', 850_000);   // fits no file another picture is in
    selSilent($answers ? ['im-'] : ['im-', 'to-']);
    selPress(selMember());
    foreach ([1, 2, 3] as $try) {
        selRun(selNext());
    }
    expect(selLast()->files)->toHaveCount(1)->and(selLast()->unanswered)->toBe(2)->and([selNext()->file, selNext()->attempt])->toBe([2, 1]);

    foreach ($answers ? [1] : [1, 2, 3] as $try) {
        selRun(selNext());
    }
    expect(selLast()->status)->toBe($answers ? SiteExport::READY : SiteExport::FAILED)->and(selLast()->error_code)->toBe($answers ? null : 'reading')
        ->and(Storage::disk('exports')->allFiles())->toHaveCount($answers ? 2 : 0);
})->with(['it answers again' => [true], 'it stays silent' => [false]]);

it('leaves a picture that takes too long to a file of its own', function (): void {
    selLimits($this->folder, ['lateSeconds' => 1]);
    selPicture('nhanh-ab12.png');
    selPicture('cham-cd34.png');
    $asked = 0;
    selStore(function (string $key, FilesystemAdapter $real) use (&$asked) {
        if (str_contains($key, 'cham') && ++$asked === 1) {
            usleep(1_100_000);
        }

        return $real->readStream($key);
    });
    selPress(selMember());

    expect(selWork())->toBe(2)->and(selLast()->status)->toBe(SiteExport::READY)->and(array_column(selLast()->files ?? [], 'pictures'))->toBe([1, 1])
        ->and(selAllPictures())->toBe(['thu-vien/nhanh-ab12.png', 'thu-vien/cham-cd34.png']);
});

it('offers nothing when the store of the pictures is down: two more tries, then the export and its files go', function (int $files): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    foreach (range(1, $files + 3) as $n) {
        selPicture("anh-{$n}.png");
    }
    selPress(selMember());
    for ($made = 0; $made < $files; $made++) {
        selRun(selNext());
    }
    expect(Storage::disk('exports')->allFiles())->toHaveCount($files);
    selStore(fn (): mixed => null, fn () => throw new RuntimeException('no answer'));
    selLimits($this->folder);

    foreach ([1, 2] as $try) {
        selRun(selNext());
        expect(selLast()->status)->toBe(SiteExport::QUEUED)->and([selNext()->file, selNext()->attempt, selNext()->delay])->toBe([$files + 1, $try + 1, 60])
            ->and(Storage::disk('exports')->allFiles())->toHaveCount($files);
    }
    selRun(selNext());

    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('reading')->and(selLast()->storage_key)->toBeNull()
        ->and(Storage::disk('exports')->allFiles())->toBe([])->and(File::allFiles($this->folder))->toBe([])
        ->and(Queue::pushed(MakeSiteExport::class))->toHaveCount($files + 3);
})->with(['at the first file' => [0], 'at the second' => [1], 'at the third' => [2]]);

it('fails a store that is silent for so long that each file is over after one picture, at the third of them', function (): void {
    selLimits($this->folder, ['pictureSeconds' => 0]);
    foreach (['co-1.png', 'im-1.png', 'im-2.png', 'im-3.png', 'im-4.png'] as $name) {
        selPicture($name);
    }
    selSilent(['im-']);
    selPress(selMember());

    expect(selWork())->toBe(1 + 3 * 3)->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('reading')
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
});

it('offers the library without the one picture that takes too long, wherever that lies', function (array $names): void {
    selLimits($this->folder, ['lateSeconds' => 1, 'pictureSeconds' => 1]);
    foreach ($names as $name) {
        selPicture($name);
    }
    selStore(function (string $key, FilesystemAdapter $real) {
        if (str_contains($key, 'cham')) {
            usleep(1_050_000);
        }

        return $real->readStream($key);
    });
    selPress(selMember());
    selWork();

    expect(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 2, 'pictures_total' => 3, 'pictures_unread' => 1])
        ->and(selAllPictures())->toBe(['thu-vien/mot-1.png', 'thu-vien/hai-1.png']);
})->with(['the first' => [['cham-1.png', 'mot-1.png', 'hai-1.png']], 'in the middle' => [['mot-1.png', 'cham-1.png', 'hai-1.png']]]);

it('offers the library without a silent picture that begins a file, though the next one fits none', function (): void {
    selLimits($this->folder, ['maxBytes' => 1_000_000, 'roomBytes' => 100_000, 'pictureBytes' => 150_000]);
    foreach (['mot-1.png' => 100_000, 'hai-1.png' => 100_000, 'im-1.png' => 100_000, 'to-1.png' => 2_000_000, 'ba-1.png' => 100_000] as $name => $bytes) {
        selPicture($name, $bytes);
    }
    selSilent(['im-']);
    selPress(selMember());

    expect(selWork())->toBe(5)->and(selLast()->status)->toBe(SiteExport::READY)->and(selLast()->counts)->toMatchArray(['pictures' => 3, 'pictures_unread' => 2])
        ->and(selAllPictures())->toBe(['thu-vien/mot-1.png', 'thu-vien/hai-1.png', 'thu-vien/ba-1.png']);
});

it('offers the content though the one picture of the library is silent, and no library without a picture', function (string $scope, string $status): void {
    selPicture('im-1.png');
    selSilent(['im-']);
    selPress(selMember(), $scope);

    expect(selWork())->toBe(3)->and(selLast()->status)->toBe($status)->and(selLast()->error_code)->toBe($status === SiteExport::READY ? null : 'reading');
    if ($status === SiteExport::READY) {
        expect(selLast()->counts)->toMatchArray(['pictures' => 0, 'pictures_total' => 1, 'pictures_unread' => 1])
            ->and(array_column(selTable(selZip()), 'Trạng thái'))->toBe(['Chưa đọc được từ kho lưu trữ']);
    }
})->with([[SiteExport::SITE, SiteExport::READY], [SiteExport::MEDIA, SiteExport::FAILED]]);

it('offers no library without a picture, whatever became of those it has, and wherever they lie', function (array $pictures): void {
    selLimits($this->folder, ['maxBytes' => 1_000_000, 'roomBytes' => 100_000]);
    foreach ($pictures as $n => $kind) {
        selPicture("{$kind}-{$n}.png", $kind === 'to' ? 950_000 : 1_000, stored: $kind !== 'mat');
    }
    selPress(selMember());
    selWork();

    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('reading')->and(Storage::disk('exports')->allFiles())->toBe([]);
})->with(['lost' => [['mat']], 'two lost' => [['mat', 'mat']], 'too big' => [['to']], 'two too big' => [['to', 'to']], 'lost, too big' => [['mat', 'to']], 'too big, lost' => [['to', 'mat']]]);

it('offers no library without a picture either when a slow one fills the first file and the store lost the rest', function (): void {
    selLimits($this->folder, ['lateSeconds' => 1, 'pictureSeconds' => 1]);
    selPicture('cham-1.png');
    selPicture('mat-1.png', stored: false);
    selStore(function (string $key, FilesystemAdapter $real) {
        if (str_contains($key, 'cham')) {
            usleep(1_050_000);
        }

        return str_contains($key, 'mat') ? null : $real->readStream($key);
    }, false);
    selPress(selMember());
    selWork();

    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('reading')->and(Storage::disk('exports')->allFiles())->toBe([]);
});

it('tells the real store how long a picture may take, and leaves one that took longer to the next file', function (): void {
    selLimits($this->folder, ['lateSeconds' => 1]);
    selPicture('mot-1.png', 5);
    selPicture('hai-1.png', 5);
    $limits = [];
    $gives = static function (string $bytes, int $wait = 0) use (&$limits): Closure {
        return static function (CommandInterface $command) use ($bytes, $wait, &$limits): Result {
            $limits[] = [$command->getName(), $command['@http']['timeout'] ?? null, $command['@http']['connect_timeout'] ?? null];
            usleep($wait);

            return $wait > 0 ? throw new AwsException('cURL error 28', $command) : new Result(['Body' => Utils::streamFor($bytes)]);
        };
    };
    Storage::set(MediaKey::disk(), Storage::build([
        'driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'auto', 'bucket' => 'b', 'endpoint' => 'https://r2.example.test', 'http' => ['connect_timeout' => 3],
        'throw' => false, 'handler' => new MockHandler([$gives('mmmmm'), $gives('', 1_050_000), $gives('hhhhh')]),
    ]));
    selPress(selMember());

    expect(selWork())->toBe(2)->and(selLast()->status)->toBe(SiteExport::READY)->and(array_column(selLast()->files ?? [], 'pictures'))->toBe([1, 1])
        ->and(selAllPictures())->toBe(['thu-vien/mot-1.png', 'thu-vien/hai-1.png'])
        ->and($limits)->toBe([['GetObject', 1.0, 3], ['GetObject', 1.0, 3], ['GetObject', 1.0, 3]]);
});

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
    expect($asked)->toBe(41)->and(selNext()->attempt)->toBe(2);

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
    expect(selWork())->toBe(3)->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('reading');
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

it('makes a file again after a fault of the database that lasted a moment', function (Closure $arm): void {
    $second = selSecond($this->folder);
    $struck = false;
    $arm(function () use (&$struck): void {
        if (! $struck) {
            $struck = true;
            throw new RuntimeException('server closed the connection unexpectedly');
        }
    });
    selRun($second);
    expect($struck)->toBeTrue()->and(selLast()->status)->toBe(SiteExport::QUEUED)->and([selNext()->file, selNext()->attempt])->toBe([2, 2])
        ->and(Storage::disk('exports')->allFiles())->not->toBeEmpty();

    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::READY)->and(selAllPictures())->toBe(['thu-vien/mot-ab12.png', 'thu-vien/hai-cd34.png']);
})->with([
    'while the file is filled' => [function (Closure $strike): void {
        DB::listen(fn (QueryExecuted $query) => str_contains($query->sql, 'over (partition') ? $strike() : null);
    }],
    'as the export is marked as ready' => [function (Closure $strike): void {
        SiteExport::updating(fn (SiteExport $export) => $export->status === SiteExport::READY ? $strike() : null);
    }],
]);

it('makes a file again that ran out of its time', function (): void {
    $second = selSecond($this->folder);
    selLimits($this->folder, ['seconds' => -1]);
    selRun($second);
    expect(selLast()->status)->toBe(SiteExport::QUEUED)->and([selNext()->file, selNext()->attempt])->toBe([2, 2]);

    selLimits($this->folder);
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::READY)->and(selAllPictures())->toBe(['thu-vien/mot-ab12.png', 'thu-vien/hai-cd34.png']);
});

it('makes a file again whose worker was killed, and lets a late word of the killed one end nothing', function (Closure $until): void {
    $second = selSecond($this->folder);
    $until($this->folder);
    $second->failed(new MaxAttemptsExceededException);
    $waiting = selLast()->getAttributes();
    $retry = selNext();
    expect($waiting['status'])->toBe(SiteExport::QUEUED)->and([$retry->file, $retry->attempt, $retry->delay])->toBe([2, 2, 60])
        ->and(File::allFiles($this->folder))->toBe([]);

    // while the retry waits
    $second->failed(new MaxAttemptsExceededException);
    selRun($second);
    expect(selLast()->getAttributes())->toBe($waiting)->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(3);

    // while it runs
    selStore(function (string $key, FilesystemAdapter $real) use ($second) {
        $second->failed(new MaxAttemptsExceededException);

        return $real->readStream($key);
    });
    selRun($retry);
    $made = selLast();
    expect($made->status)->toBe(SiteExport::READY)->and($made->files)->toHaveCount(2)
        ->and(selAllPictures())->toBe(['thu-vien/mot-ab12.png', 'thu-vien/hai-cd34.png'])
        ->and(Storage::disk('exports')->allFiles())->toHaveCount(2)->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(3);

    // after it ended
    $second->failed(new MaxAttemptsExceededException);
    $retry->failed(new MaxAttemptsExceededException);
    expect(selLast()->getAttributes())->toBe($made->getAttributes());
})->with([
    'before it began' => [fn (string $folder) => null],
    'while it ran' => [function (string $folder): void {
        app(Tenancy::class)->enter(1, fn () => selLastInside()->update(['status' => SiteExport::RUNNING]));
        File::ensureDirectoryExists($folder.'/site-exports/'.selLast()->ulid);
        File::put($folder.'/site-exports/'.selLast()->ulid.'/0', 'half');
    }],
    'after its file was in the store' => [function (): void {
        app(Tenancy::class)->enter(1, fn () => selLastInside()->update(['status' => SiteExport::RUNNING]));
        Storage::disk('exports')->put(selLast()->storage_key.'-2', 'a file no row tells of');
    }],
]);

it('lets a late word of a run that queued its own retry end nothing', function (): void {
    $second = selSecond($this->folder);
    $real = Storage::disk('exports');
    $refuses = Mockery::mock(FilesystemAdapter::class);
    $refuses->shouldReceive('put')->once()->andReturn(false);
    Storage::set('exports', $refuses);
    selRun($second);
    Storage::set('exports', $real);
    $second->failed(new MaxAttemptsExceededException);
    expect(selLast()->status)->toBe(SiteExport::QUEUED);

    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::READY)->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(3);
});

it('fails an export whose worker is killed at every try, and the sweep takes its files', function (): void {
    selSecond($this->folder);
    foreach ([1, 2, 3] as $try) {
        expect(selLast()->status)->toBe(SiteExport::QUEUED)->and(selNext()->attempt)->toBe($try);
        app(Tenancy::class)->enter(1, fn () => selLastInside()->update(['status' => SiteExport::RUNNING]));
        selNext()->failed(new MaxAttemptsExceededException);
    }
    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('fault')
        ->and(Queue::pushed(MakeSiteExport::class))->toHaveCount(4);

    $this->artisan('exports:sweep')->assertSuccessful();
    expect(Storage::disk('exports')->allFiles())->toBe([])->and(selLast()->storage_key)->toBeNull();
});

it('goes on with the files made when a run put back is reported dead while the one in its place works', function (): void {
    $second = selSecond($this->folder);
    $lock = Cache::lock(MakeSiteExport::LOCK, 360);
    $lock->get();
    selRun($second);
    $lock->release();
    $instead = selNext();
    $told = false;
    selStore(function (string $key, FilesystemAdapter $real) use ($second, &$told) {
        if (! $told) {
            $told = true;
            $second->failed(new MaxAttemptsExceededException);
        }

        return $real->readStream($key);
    });
    selRun($instead);
    expect($told)->toBeTrue()->and(selLast()->status)->toBe(SiteExport::QUEUED)->and(selNext()->attempt)->toBe(2)
        ->and(Storage::disk('exports')->allFiles())->toContain((string) selLast()->storage_key);

    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::READY)->and(selAllPictures())->toBe(['thu-vien/mot-ab12.png', 'thu-vien/hai-cd34.png']);
});

it('fails, and leaves no file, when the queue refuses the run of the next one', function (): void {
    selLimits($this->folder, ['pictureBytes' => 1]);
    selPicture('mot-ab12.png');
    selPicture('hai-cd34.png');
    selPress(selMember());
    $first = selNext();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('no queue'));
    selRun($first);

    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('fault')->and(selLast()->storage_key)->toBeNull()
        ->and(Storage::disk('exports')->allFiles())->toBe([])->and(File::allFiles($this->folder))->toBe([]);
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

    // which try it is stays with it, or the tries would never end
    selNext()->failed(new MaxAttemptsExceededException);
    $retry = selNext();
    selRun($retry);
    expect(selNext())->not->toBe($retry)->and([selNext()->file, selNext()->attempt])->toBe([2, 2]);

    $this->travel(MakeSiteExport::WAIT_SECONDS)->seconds();
    Cache::lock(MakeSiteExport::LOCK, 360)->get();
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('busy')
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
});

it('says at once that a library is larger than all the files an export may be', function (string $scope): void {
    selLimits($this->folder, ['pictureBytes' => 1, 'maxFiles' => 2]);
    foreach (range(1, 3) as $n) {
        selPicture("anh-{$n}.png");
    }
    selStore(fn () => throw new LogicException('no picture is asked for'));
    selPress(selMember(), $scope);

    expect(selWork())->toBe(1)->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('too_many')
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
})->with([SiteExport::MEDIA, SiteExport::SITE]);

it('fails a library whose last file may hold no more, and pictures are left', function (): void {
    // by their bytes three might fit two files; the first of each fills it
    selLimits($this->folder, ['pictureBytes' => 100_000, 'maxFiles' => 2]);
    foreach (range(1, 3) as $n) {
        selPicture("anh-{$n}.png");
    }
    selPress(selMember());

    expect(selWork())->toBe(2)->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('too_many')
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
});

it('ends a library of too many pictures for the time they take after a tenth of the files, not after them all', function (int $pictures, int $runs, string $status): void {
    selLimits($this->folder, ['pictureSeconds' => 0, 'maxFiles' => 11]);   // one picture a file
    foreach (range(1, $pictures) as $n) {
        selPicture("anh-{$n}.png");
    }
    selPress(selMember());

    expect(selWork())->toBe($runs)->and(selLast()->status)->toBe($status)->and(selLast()->error_code)->toBe($status === SiteExport::FAILED ? 'too_many' : null)
        ->and(Storage::disk('exports')->allFiles())->toHaveCount($status === SiteExport::FAILED ? 0 : $runs);
})->with([
    'one more than the files may hold' => [12, 2, SiteExport::FAILED],
    'just as many' => [11, 11, SiteExport::READY],
]);

it('ends an export for its rest only when that is too much by pictures and by bytes', function (): void {
    $limits = new SiteExportLimits(maxFiles: 60);
    $mb = 1_000_000;
    $small = [2_400, 240 * $mb];   // pictures of 100 KB

    expect($limits->mayFinish(6, $small, [129_601, 12_961 * $mb]))->toBeFalse()
        // enough by pictures alone: a few large ones after many small ones; then by bytes alone: many small after a few large
        ->and($limits->mayFinish(6, $small, [129_600, 99_000 * $mb]))->toBeTrue()
        ->and($limits->mayFinish(6, $small, [990_000, 12_960 * $mb]))->toBeTrue()
        ->and($limits->mayFinish(7, $small, [129_600, 12_960 * $mb]))->toBeFalse();
});

it('does not end an export for one slow file', function (): void {
    foreach (range(1, 7) as $n) {
        selPicture("anh-{$n}.png");
    }
    selLimits($this->folder, ['pictureBytes' => 200_000, 'maxFiles' => 4]);   // two pictures a file
    selPress(selMember());
    selRun(selNext());
    selLimits($this->folder, ['pictureSeconds' => 0, 'maxFiles' => 4]);   // one: the two files left take the four others at the pace of the first
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::QUEUED)->and(array_column(selLast()->files ?? [], 'pictures'))->toBe([2, 1]);

    // and the next one, just as slow, leaves three for the last
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('too_many');
});

it('counts the pictures that could not be taken into the pace, and leaves those too big for any file out of the rest', function (): void {
    foreach (range(1, 8) as $n) {
        selPicture("anh-{$n}.png", with: $n === 8 ? ['size' => 10 ** 9] : [], stored: $n > 1);
    }
    selLimits($this->folder, ['pictureBytes' => 100_000, 'maxFiles' => 4]);
    selPress(selMember());
    selRun(selNext());
    expect(selLast()->counts)->toMatchArray(['pictures' => 1, 'pictures_unread' => 1]);

    // two at once before: the files left may take the four others
    selLimits($this->folder, ['pictureSeconds' => 0, 'maxFiles' => 4]);
    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::QUEUED);
});

it('goes on with many small pictures after a large one', function (): void {
    selLimits($this->folder, ['pictureSeconds' => 0, 'maxFiles' => 4]);   // one picture a file
    selPicture('anh-0.png', 500_000);
    foreach (range(1, 6) as $n) {
        selPicture("anh-{$n}.png", 1_000);
    }
    selPress(selMember());

    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::QUEUED)->and(selLast()->finishedFiles())->toBe(1);
});

it('counts as left what the export still takes, and nothing that came or went meanwhile', function (): void {
    selLimits($this->folder, ['pictureSeconds' => 0, 'maxFiles' => 4]);   // one picture a file
    $pictures = array_map(fn (int $n): Media => selPicture("anh-{$n}.png"), range(1, 5));
    selPress(selMember());
    $once = false;
    selStore(function (string $key, FilesystemAdapter $real) use (&$once, $pictures) {
        if (! $once) {
            $once = true;
            selPicture('moi.png', stored: false);
            app(Tenancy::class)->enter(1, fn () => $pictures[4]->delete());
        }

        return $real->readStream($key);
    });

    expect(selWork())->toBe(4)->and(selLast()->status)->toBe(SiteExport::READY);
});

it('keeps its pace when the pictures it took go to the Trash meanwhile', function (): void {
    selLimits($this->folder, ['pictureSeconds' => 0, 'maxFiles' => 4]);
    $pictures = array_map(fn (int $n): Media => selPicture("anh-{$n}.png"), range(1, 4));
    selPress(selMember());
    selStore(function (string $key, FilesystemAdapter $real) use ($pictures) {
        foreach ($pictures as $picture) {
            if ($picture->storage_key === $key) {
                app(Tenancy::class)->enter(1, fn () => $picture->delete());
            }
        }

        return $real->readStream($key);
    });

    expect(selWork())->toBe(4)->and(selLast()->status)->toBe(SiteExport::READY);
});

it('does not take the pictures that were in the Trash before for a better pace', function (): void {
    selLimits($this->folder, ['pictureSeconds' => 0, 'maxFiles' => 4]);   // one picture a file
    foreach (range(1, 9) as $n) {
        $old = selPicture("cu-{$n}.png");
        app(Tenancy::class)->enter(1, fn () => $old->delete());
    }
    $this->travel(1)->minutes();
    foreach (range(1, 5) as $n) {
        selPicture("anh-{$n}.png");
    }
    selPress(selMember());

    expect(selWork())->toBe(1)->and(selLast()->status)->toBe(SiteExport::FAILED)->and(selLast()->error_code)->toBe('too_many');
});

it('does not judge the pace by a file that its bytes filled', function (): void {
    selLimits($this->folder, ['pictureSeconds' => 0, 'pictureBytes' => 100_000, 'maxFiles' => 4]);
    foreach (range(1, 6) as $n) {
        selPicture("anh-{$n}.png");
    }
    selPress(selMember());

    selRun(selNext());
    expect(selLast()->status)->toBe(SiteExport::QUEUED);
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
    $said = fn (int $leftOut, ?string $error = null): string => app(Tenancy::class)->enter(1, fn (): string => implode(' ', (new SiteExportNotification(1, $error, '2027-01-02T03:00:00+00:00', null, SiteExport::MEDIA, $leftOut))->toMail($user)->introLines));
    expect($said(27))->toContain('27')->not->toContain('site_export.')->and($said(0))->toBe($mail(SiteExport::MEDIA, null)[1])->and($said(27, 'reading'))->not->toContain('27')
        // a picture that cannot be read is not a file that cannot be saved
        ->and(__('site_export.error.reading'))->not->toBe(__('site_export.error.storage'))
        ->and(array_unique($seen['ready']))->toHaveCount(3)->and(array_unique($seen['failed']))->toHaveCount(3);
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
        ->and($limits->pictureSeconds)->toBeLessThan($limits->lateSeconds)->and($limits->lateSeconds)->toBeLessThan($limits->seconds);
});
