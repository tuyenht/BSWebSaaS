<?php

use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\Guide\ScreenGuide;
use App\Modules\Admin\Support\MediaDeleteRights;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\ReplaceMedia;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Jobs\CountPdfPages;
use App\Modules\Media\Jobs\DropFreedObjects;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * «Thay tệp» in the library's file drawer (board 12): the same row gets a new file, under a new
 * address, so every place that names the row shows the new file. The new file passes the checks of a
 * normal upload; it must be of the old file's group (a picture for a picture, a PDF for a PDF) and no
 * copy of a file the library already holds. The old stored file goes for good, though only later and
 * when nothing of the website names it any more (DropFreedObjects), so it takes the upload right and
 * the right to delete that file, and support staff signed in for a member never do it. A refused or
 * failed replace leaves the row, the old file and the storage total as they were.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    Queue::fake([DropFreedObjects::class]);
    app()->setLocale('vi');
    config(['media.storage_enforce' => false]);
    DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'media.file.replaced')->delete();
});

/** A real PNG of that size; $tail after its end makes another file (another hash) of the same size and type. */
function rplPng(int $width = 1, int $height = 1, string $tail = ''): string
{
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    $rows = str_repeat("\0".str_repeat("\xff", $width), $height);

    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NN', $width, $height)."\x08\x00\x00\x00\x00")
        .$chunk('IDAT', (string) gzcompress($rows)).$chunk('IEND', '').$tail;
}

/** The smallest bytes that sniff as a GIF of that size. */
function rplGif(int $width = 1, int $height = 1): string
{
    return 'GIF89a'.pack('vv', $width, $height)."\x80\x00\x00\xff\xff\xff\x00\x00\x00,\x00\x00\x00\x00".pack('vv', $width, $height)."\x00\x02\x02D\x01\x00;";
}

function rplPdf(string $tail = ''): string
{
    return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n".$tail;
}

/**
 * A library file with its stored object, its size and hash those of its bytes, counted in the total.
 *
 * @param  array<string, mixed>  $attrs
 */
function rplFile(string $name, string $bytes, array $attrs = [], int $site = 1): Media
{
    return app(Tenancy::class)->enter($site, function () use ($name, $bytes, $attrs, $site): Media {
        $slug = pathinfo($name, PATHINFO_FILENAME);
        $hash = hash('sha256', $bytes);
        $pdf = str_ends_with($name, '.pdf');
        $media = Media::query()->create(array_merge([
            'collection' => 'library', 'slug' => $slug, 'hash' => $hash, 'disk' => 'r2',
            'storage_key' => siteCode($site).'/'.$slug.'-'.substr($hash, 0, 4).'.'.pathinfo($name, PATHINFO_EXTENSION),
            'original_filename' => $name, 'mime' => $pdf ? 'application/pdf' : 'image/png', 'size' => strlen($bytes),
            'width' => $pdf ? null : 1, 'height' => $pdf ? null : 1,
        ], $attrs));
        Storage::disk('r2')->put($media->storage_key, $bytes);
        app(SiteCounters::class)->add(MediaStorage::BYTES, strlen($bytes));

        return $media;
    });
}

/** A finished direct upload: the object under its staging key, and the website it was issued to. */
function rplStage(string $bytes, int $site = 1, string $name = '01new.png'): string
{
    $key = "_incoming/s{$site}/{$name}";
    Storage::disk('r2')->put($key, $bytes);
    Cache::put(PresignMediaUpload::ownershipKey($key), $site, now()->addMinutes(5));

    return $key;
}

const RPL_RIGHTS = ['media.view', 'media.upload', 'media.delete.any'];

/** @param  list<string>  $rights */
function rplUser(array $rights = RPL_RIGHTS, int $site = 1): User
{
    $user = User::factory()->create(['name' => 'Chị Lan']);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'editor', $rights));

    return $user->fresh() ?? $user;
}

/** The library with $media's drawer open. Call inside the site. */
function rplOpen(User $user, Media $media): Testable
{
    return Livewire::actingAs($user)->test(Library::class)->call('openDetail', $media->ulid);
}

/** «Thay tệp» from the drawer, as the browser sends it after the upload. */
function rplReplace(User $user, Media $media, string $tempKey, int $site = 1): Testable
{
    return app(Tenancy::class)->enter($site, fn (): Testable => rplOpen($user, $media)->call('replaceDetail', $media->ulid, $tempKey));
}

/** The row as it is stored now, in or out of the Trash, read past RLS. */
function rplRow(Media $media): stdClass
{
    return DB::connection('pgsql_admin')->table('media')->where('id', $media->id)->first() ?? new stdClass;
}

function rplTotal(string $metric = MediaStorage::BYTES, int $site = 1): int
{
    return (int) DB::connection('pgsql_admin')->table('site_counters')->where('site_id', $site)->where('metric', $metric)->value('value');
}

/** The later look at stored objects: runs what is queued, $minutes after now; how many looks ran. */
function rplLook(int $minutes = 16): int
{
    $jobs = Queue::pushed(DropFreedObjects::class);
    Queue::fake([DropFreedObjects::class]); // a look that asks for another one queues it here
    test()->travel($minutes)->minutes();
    $jobs->each(fn (DropFreedObjects $job) => app()->call([$job, 'handle']));
    test()->travelBack();

    return $jobs->count();
}

/** What must not change when a replace is refused: the row, its object's bytes and the total; the later look leaves no other object. */
function rplExpectUntouched(Media $media, stdClass $before, int $total, string $bytes): void
{
    rplLook();
    expect(rplRow($media))->toEqual($before)
        ->and(Storage::disk('r2')->get($media->storage_key))->toBe($bytes)
        ->and(rplTotal())->toBe($total)
        ->and(collect(Storage::disk('r2')->allFiles())->reject(fn (string $key): bool => str_starts_with($key, '_incoming/'))
            ->diff(DB::connection('pgsql_admin')->table('media')->pluck('storage_key'))->values()->all())->toBe([]);
}

/** What every query that looks a file up by its ulid from now on says: whether it names the website itself, besides RLS. */
function rplWatchScope(): ArrayObject
{
    $scoped = new ArrayObject;
    DB::listen(function (QueryExecuted $query) use ($scoped): void {
        if (preg_match('/ from "media" .*"ulid" = \?/', $query->sql) === 1) {
            $scoped[] = str_contains($query->sql, '"site_id" = ?');
        }
    });

    return $scoped;
}

/** A product whose description is $html. Call inside the site. */
function rplDescribe(string $html): void
{
    Product::query()->create(['sku' => 'MO-TA', 'status' => 'draft'])
        ->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may-mo-ta', 'description' => $html]);
}

describe('what a replace changes', function (): void {
    it('keeps the row and its words and gives it the new file under a new address', function (): void {
        $user = rplUser();
        $old = rplPng(1, 1);
        $media = rplFile('may-phay.png', $old, [
            'alt' => ['vi' => 'Máy phay'], 'title' => ['vi' => 'VMC-850'], 'created_by' => $user->id, 'position' => 7, 'meta' => ['note' => 'giữ'],
        ]);
        $before = rplRow($media);
        $new = rplPng(3, 2, 'một tệp khác, dài hơn');
        $temp = rplStage($new);

        rplReplace($user, $media, $temp)->assertHasNoErrors()
            ->assertSet('toast', __('media.drw.replaced'))->assertSet('toastTone', 'success')
            ->assertSet('pickerDetailUlid', $media->ulid)
            ->assertDispatched('media-detail-replaced', ok: true);

        $row = rplRow($media);
        $hash = hash('sha256', $new);
        expect($row->id)->toBe($before->id)->and($row->ulid)->toBe($before->ulid)
            ->and($row->storage_key)->toMatch('#^'.siteCode(1).'/may-phay-[0-9a-f]{4,64}\.png$#')
            ->and($row->storage_key)->toBe(siteCode(1).'/may-phay-'.substr($hash, 0, 4).'.png')
            ->and($row->storage_key)->not->toBe($before->storage_key)
            ->and($row->hash)->toBe($hash)
            ->and((int) $row->size)->toBe(strlen($new))
            ->and([$row->width, $row->height])->toBe([3, 2])
            ->and(json_decode($row->meta, true))->toMatchArray(['note' => 'giữ']);
        foreach (['slug', 'original_filename', 'alt', 'title', 'folder_id', 'created_by', 'position', 'collection', 'mime', 'created_at', 'deleted_at'] as $kept) {
            expect($row->{$kept})->toEqual($before->{$kept}, $kept);
        }
        expect(Storage::disk('r2')->get($row->storage_key))->toBe($new)
            ->and(Storage::disk('r2')->get($before->storage_key))->toBe($old) // pages kept at the edge still show it
            ->and(Storage::disk('r2')->exists($temp))->toBeFalse()
            ->and(rplTotal())->toBe(strlen($new));
    });

    it('lets the name follow the new file only when its format changes', function (?string $name, string $bytes, ?string $want): void {
        $media = rplFile('may.png', rplPng(1, 1), ['original_filename' => $name]);

        rplReplace(rplUser(), $media, rplStage($bytes))->assertSet('toastTone', 'success');

        expect(rplRow($media)->original_filename)->toBe($want);
    })->with([
        'another format' => ['Máy phay.v2.png', rplGif(2, 2), 'Máy phay.v2.gif'],
        'another format, upper case' => ['MAY.PNG', rplGif(2, 2), 'MAY.gif'],
        'the same format' => ['MAY.PNG', rplPng(2, 2), 'MAY.PNG'],
        'no name stored' => [null, rplGif(2, 2), null],
        'a name with no extension' => ['Máy phay', rplGif(2, 2), 'Máy phay.gif'],
    ]);

    it('forgets the focal point only when the picture size changes', function (int $width, int $height, array $want): void {
        $media = rplFile('may.png', rplPng(1, 1), ['meta' => ['focal_point' => [0.2, 0.8], 'seed_source' => 'x/y.png']]);

        rplReplace(rplUser(), $media, rplStage(rplPng($width, $height, 'khác')))->assertSet('toastTone', 'success');

        expect(collect((array) json_decode(rplRow($media)->meta, true))->except(MediaKey::PREVIOUS_KEYS)->all())->toEqual($want);
    })->with([
        'another width' => [2, 1, ['seed_source' => 'x/y.png']],
        'another height' => [1, 2, ['seed_source' => 'x/y.png']],
        'the same size' => [1, 1, ['focal_point' => [0.2, 0.8], 'seed_source' => 'x/y.png']],
    ]);

    it('counts the pages of a new PDF again, once the change is committed', function (): void {
        Queue::fake();
        $media = rplFile('bao-gia.pdf', rplPdf(), ['meta' => ['pages' => 12, 'pages_unreadable' => true]]);

        rplReplace(rplUser(), $media, rplStage(rplPdf('%thêm'), name: '01new.pdf'))->assertSet('toastTone', 'success');

        expect(array_keys((array) json_decode(rplRow($media)->meta, true)))->toBe([MediaKey::PREVIOUS_KEYS]);
        Queue::assertPushed(CountPdfPages::class, 1);
    });

    it('counts no pages for a picture', function (): void {
        Queue::fake();

        rplReplace(rplUser(), rplFile('may.png', rplPng(1, 1)), rplStage(rplPng(2, 2)));

        Queue::assertNotPushed(CountPdfPages::class);
    });

    it('moves the storage total by the difference, up and down', function (string $bytes): void {
        $media = rplFile('may.png', rplPng(1, 1, str_repeat('x', 500)));
        rplFile('khac.png', rplPng(1, 1, 'khác'));
        $total = rplTotal();

        rplReplace(rplUser(), $media, rplStage($bytes))->assertSet('toastTone', 'success');

        expect(rplTotal())->toBe($total - strlen(rplPng(1, 1, str_repeat('x', 500))) + strlen($bytes))
            ->and(rplTotal(MediaStorage::TRASH))->toBe(0);
    })->with(['a smaller file' => [rplPng(2, 2)], 'a larger file' => [rplPng(2, 2, str_repeat('y', 4000))]]);

    it('writes the change to the audit log, under its own sentence', function (): void {
        $user = rplUser();
        $media = rplFile('may-phay.png', rplPng(1, 1));

        rplReplace($user, $media, rplStage(rplPng(2, 2, 'dài hơn')));

        $log = AuditLog::query()->where('action', 'media.file.replaced')->sole();
        expect($log->site_id)->toBe(1)->and($log->actor_id)->toBe($user->id)->and($log->auditable_id)->toBe($media->id)
            ->and($log->meta)->toMatchArray(['name' => 'may-phay.png', 'from' => $media->storage_key, 'to' => rplRow($media)->storage_key,
                'old_size' => strlen(rplPng(1, 1)), 'new_size' => strlen(rplPng(2, 2, 'dài hơn')),
            ]);
        foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
            app()->setLocale($locale);
            expect(app(AuditCatalog::class)->label('media.file.replaced'))->not->toBe(__('admin.audit.act_other'))->not->toStartWith('admin.');
        }
        expect(app(AuditCatalog::class)->groupOf('media.file.replaced'))->toBe('content');
    });

    it('keeps the words being typed in the drawer', function (): void {
        $media = rplFile('may.png', rplPng(1, 1), ['alt' => ['vi' => 'Máy phay']]);
        $temp = rplStage(rplPng(2, 2));

        $user = rplUser();

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp): void {
            rplOpen($user, $media)->set('detailAlt.vi', 'Đang gõ dở')
                ->call('replaceDetail', $media->ulid, $temp)
                ->assertSet('detailAlt.vi', 'Đang gõ dở')
                ->call('saveDetail')->assertHasNoErrors();
        });

        expect(json_decode(rplRow($media)->alt, true))->toBe(['vi' => 'Đang gõ dở']);
    });

    it('says how many places changed with it', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        app(Tenancy::class)->enter(1, function () use ($media): void {
            $product = Product::query()->create(['sku' => 'VMC-850', 'status' => 'draft']);
            ProductImage::query()->create(['product_id' => $product->id, 'media_id' => $media->id, 'position' => 0]);
        });

        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toast', __('media.drw.replaced_used', ['n' => 1]));
    });
});

it('shows the new file in every place that uses the row, in one render of each page', function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $site = StorefrontCards::site();

    $media = rplFile('xuong.png', rplPng(1, 1), [], $site);
    $pdf = rplFile('ho-so.pdf', rplPdf(), [], $site);
    app(Tenancy::class)->enter($site, function () use ($media, $pdf): void {
        $news = StorefrontCards::news();
        $news->update(['list_template' => 'grid-news']);
        StorefrontCards::post($news, 'Bài có ảnh bìa', 'bai-co-anh', cover: $media);
        StorefrontCards::product('Máy phay', 'may-phay', image: $media);
        StorefrontCards::page('/khoi', 'Các khối', [
            ['type' => 'gallery', 'props' => ['columns' => '4', 'images' => [['image' => $media->id, 'caption' => 'Xưởng']]]],
            ['type' => 'rich_text', 'props' => ['html' => "<p><img data-media-id=\"{$media->id}\" alt=\"Xưởng\"></p>"]],
            ['type' => 'cta', 'props' => ['heading' => 'Tải', 'button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file', 'media' => $pdf->ulid]]],
        ]);
    });
    $product = app(Tenancy::class)->enter($site, fn (): string => (string) DB::table('routes')->whereNotNull('product_id')->value('path'));
    $shown = static fn (): array => array_map(
        static fn (string $path): string => str_replace('\/', '/', (string) test()->get('http://mau.platform.test'.$path)->assertOk()->getContent()),
        ['news' => '/tin-tuc', 'post' => '/tin-tuc/bai-co-anh', 'product' => $product, 'blocks' => '/khoi'],
    );
    $imageStem = pathinfo($media->storage_key, PATHINFO_FILENAME);
    $pdfStem = pathinfo($pdf->storage_key, PATHINFO_FILENAME);
    $before = $shown();
    $on = static fn (array $pages, string $stem): array => array_keys(array_filter($pages, static fn (string $html): bool => str_contains($html, $stem)));
    $all = ['news', 'post', 'product', 'blocks'];
    expect($on($before, $imageStem))->toBe($all);
    $inBlocks = substr_count($before['blocks'], $imageStem);
    expect($before['blocks'])->toContain($pdfStem)->and($inBlocks)->toBeGreaterThan(1);

    app(Tenancy::class)->enter($site, function () use ($media, $pdf, $site): void {
        app(ReplaceMedia::class)->handle(Media::query()->where('ulid', $media->ulid), rplStage(rplPng(1, 1, 'mới'), $site));
        app(ReplaceMedia::class)->handle(Media::query()->where('ulid', $pdf->ulid), rplStage(rplPdf('%mới'), $site, '01new.pdf'));
    });

    $newImage = pathinfo((string) rplRow($media)->storage_key, PATHINFO_FILENAME);
    $newPdf = pathinfo((string) rplRow($pdf)->storage_key, PATHINFO_FILENAME);
    $after = $shown();
    expect($on($after, $newImage))->toBe($all)->and($on($after, $imageStem))->toBe([])->and(substr_count($after['blocks'], $newImage))->toBe($inBlocks)
        ->and($after['blocks'])->toContain($newPdf)->not->toContain($pdfStem);
});

describe('the old stored file', function (): void {
    it('stays through the change, and goes later, when nothing names it any more', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($media, $temp): void {
            app(ReplaceMedia::class)->handle(Media::query()->whereKey($media->id), $temp);

            expect(Media::query()->findOrFail($media->id)->storage_key)->not->toBe($media->storage_key)
                ->and(Queue::pushed(DropFreedObjects::class))->toHaveCount(0); // asked for only after the commit
        });

        expect(rplLook(0))->toBe(1)->and(Storage::disk('r2')->exists($media->storage_key))->toBeTrue();
    });

    it('is there as long as a page kept at the edge may show it, then goes', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');

        $job = Queue::pushed(DropFreedObjects::class)->sole();
        $due = $job->delay instanceof DateTimeInterface ? $job->delay->getTimestamp() : 0;
        // a customer domain's pages live up to six minutes at the edge, and a job run early does nothing
        expect($due)->toBeGreaterThan(now()->addMinutes(6)->getTimestamp());
        test()->travel(6)->minutes();
        app()->call([$job, 'handle']);
        test()->travelBack();
        expect(Storage::disk('r2')->exists($media->storage_key))->toBeTrue();

        rplLook();

        expect(Queue::pushed(DropFreedObjects::class))->toHaveCount(0)
            ->and(Storage::disk('r2')->exists($media->storage_key))->toBeFalse()
            ->and(Storage::disk('r2')->exists((string) rplRow($media)->storage_key))->toBeTrue();
    });

    it('stays, with the row as it was and no new object left, when the transaction rolls back', function (): void {
        $old = rplPng(1, 1);
        $media = rplFile('may.png', $old);
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));

        expect(fn () => app(Tenancy::class)->enter(1, function () use ($media, $temp): never {
            app(ReplaceMedia::class)->handle(Media::query()->whereKey($media->id), $temp);
            throw new LogicException('later work failed');
        }))->toThrow(LogicException::class, 'later work failed');

        rplExpectUntouched($media, $before, $total, $old);
        expect(AuditLog::query()->where('action', 'media.file.replaced')->exists())->toBeFalse();
    });

    it('stays when the storage total cannot be written', function (): void {
        $user = rplUser();
        $old = rplPng(1, 1);
        $media = rplFile('may.png', $old);
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));

        $admin = DB::connection('pgsql_admin');
        $admin->beginTransaction();
        try {
            $admin->update("update site_counters set value = value where site_id = 1 and metric = 'media.bytes'");
            rplReplace($user, $media, $temp)->assertSet('toast', __('media.err_unexpected'))->assertSet('toastTone', 'error');
        } finally {
            $admin->rollBack();
        }

        rplExpectUntouched($media, $before, $total, $old);
    });

    it('stays when it is a shared seed file', function (): void {
        config(['media.seed_folders' => ['seed-demo']]);
        DB::connection('pgsql_admin')->table('reserved_site_codes')->insert(['code' => 'seed-demo', 'reason' => 'legacy_key', 'site_id' => 1]);
        $bytes = rplPng(1, 1);
        $media = rplFile('may.png', $bytes);
        DB::connection('pgsql_admin')->table('media')->where('id', $media->id)->update(['storage_key' => 'seed-demo/library/may-abcd.png']);
        Storage::disk('r2')->put('seed-demo/library/may-abcd.png', $bytes);

        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');

        rplLook();
        expect(Storage::disk('r2')->exists('seed-demo/library/may-abcd.png'))->toBeTrue()
            ->and(rplRow($media)->storage_key)->toStartWith(siteCode(1).'/may-');
    });

    it('goes under its older address too, unless another file still holds that address', function (bool $shared): void {
        $media = rplFile('may.png', rplPng(1, 1), ['meta' => ['moved_from' => 'a/library/may-cu.png']]);
        Storage::disk('r2')->put('a/library/may-cu.png', 'bytes');
        if ($shared) {
            rplFile('khac.png', rplPng(1, 1, 'khác'), ['meta' => ['moved_from' => 'a/library/may-cu.png']]);
        }

        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');

        rplLook();
        expect(Storage::disk('r2')->exists('a/library/may-cu.png'))->toBe($shared)
            ->and(Storage::disk('r2')->exists($media->storage_key))->toBeFalse()
            ->and(json_decode(rplRow($media)->meta, true))->toMatchArray(['moved_from' => 'a/library/may-cu.png']); // old content still finds the row
    })->with(['no one else' => [false], 'another file' => [true]]);

    it('stays while a product’s description shows it, and goes once the description is edited', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $address = 'https://files.example.test/cdn-cgi/image/width=800/'.$media->storage_key;
        $product = app(Tenancy::class)->enter(1, function () use ($address): Product {
            $product = Product::query()->create(['sku' => 'VMC-850', 'status' => 'draft']);
            $product->translations()->create(['locale' => 'vi', 'name' => 'Máy phay', 'slug' => 'may-phay', 'description' => '<p><img src="'.$address.'"></p>']);

            return $product;
        });

        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');

        rplLook();
        expect(Storage::disk('r2')->get($media->storage_key))->toBe(rplPng(1, 1));
        rplLook(80);
        expect(Storage::disk('r2')->get($media->storage_key))->toBe(rplPng(1, 1));

        DB::connection('pgsql_admin')->table('product_translations')->where('product_id', $product->id)->update(['description' => '<p>Không còn ảnh</p>']);
        rplLook(450);
        expect(Storage::disk('r2')->exists($media->storage_key))->toBeFalse();
    });

    it('stays when the row takes it back, and through a second change right after', function (): void {
        $user = rplUser();
        $media = rplFile('may.png', rplPng(1, 1));
        $first = $media->storage_key;
        rplReplace($user, $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');
        $looks = Queue::pushed(DropFreedObjects::class);
        $this->travel(14)->minutes();
        rplReplace($user, $media, rplStage(rplPng(1, 1)))->assertSet('toastTone', 'success');
        expect(rplRow($media)->storage_key)->toBe($first);

        // the first change's look, now that the row holds the file again
        $this->travel(2)->minutes();
        $looks->each(fn (DropFreedObjects $job) => app()->call([$job, 'handle']));
        expect(Storage::disk('r2')->get($first))->toBe(rplPng(1, 1));

        // given up once more: pages made a moment ago show it, whatever the older look was about
        rplReplace($user, $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');
        $this->travel(2)->minutes();
        $looks->each(fn (DropFreedObjects $job) => app()->call([$job, 'handle']));
        expect(Storage::disk('r2')->exists($first))->toBeTrue();
        $this->travelBack();

        rplLook(60);
        expect(Storage::disk('r2')->exists($first))->toBeFalse()
            ->and(Storage::disk('r2')->get((string) rplRow($media)->storage_key))->toBe(rplPng(2, 2));
    });

    it('is remembered by the row under its former address, the latest ten', function (): void {
        $media = rplFile('may.png', rplPng(1, 1), ['meta' => [MediaKey::PREVIOUS_KEYS => array_map(
            static fn (int $n): array => ['key' => "a/x-{$n}.png", 'at' => $n], range(1, 12),
        )]]);
        $user = rplUser();

        rplReplace($user, $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');
        $second = (string) rplRow($media)->storage_key;
        rplReplace($user, $media, rplStage(rplPng(1, 1)))->assertSet('toastTone', 'success');
        rplReplace($user, $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');

        $kept = array_column(json_decode(rplRow($media)->meta, true)[MediaKey::PREVIOUS_KEYS], 'at', 'key');
        expect(array_keys($kept))->toBe([...array_map(static fn (int $n): string => "a/x-{$n}.png", range(5, 12)), $second, $media->storage_key])
            ->and($kept[$media->storage_key])->toBeGreaterThan(now()->subMinute()->getTimestamp());
    });

    it('is never asked for twice by a change that rolled back, and the copy it left goes later', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $copy = siteCode(1).'/may-'.substr(hash('sha256', rplPng(2, 2)), 0, 4).'.png';
        $temp = rplStage(rplPng(2, 2));

        expect(fn () => app(Tenancy::class)->enter(1, function () use ($media, $temp): never {
            app(ReplaceMedia::class)->handle(Media::query()->whereKey($media->id), $temp);
            throw new LogicException('later work failed');
        }))->toThrow(LogicException::class);

        $job = Queue::pushed(DropFreedObjects::class)->sole();
        expect($job->keys)->toBe([$copy])->and($job->siteId)->toBe(1)->and(Storage::disk('r2')->exists($copy))->toBeTrue();
        rplLook();
        expect(Storage::disk('r2')->exists($copy))->toBeFalse()->and(Storage::disk('r2')->exists($media->storage_key))->toBeTrue();
    });
});

/*
 * Two people at once. No change deletes anything while it runs, so whatever the order, an object goes
 * only by the later look, which keeps everything a committed row names and everything claimed.
 */
describe('two changes at once', function (): void {
    it('keeps the file when the same bytes are sent twice for one row', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $bytes = rplPng(2, 2);
        $key = siteCode(1).'/may-'.substr(hash('sha256', $bytes), 0, 4).'.png';
        $temp = rplStage($bytes);
        $raced = false;
        // the other submit, with the same address, commits before this one's lock
        DB::listen(function (QueryExecuted $query) use (&$raced, $media, $bytes, $key): void {
            if (! $raced && str_contains($query->sql, 'pg_advisory_xact_lock_shared')) {
                $raced = true;
                DB::connection('pgsql_admin')->table('media')->where('id', $media->id)->update(['storage_key' => $key, 'hash' => hash('sha256', $bytes)]);
            }
        });

        rplReplace(rplUser(), $media, $temp)->assertSet('toast', __('media.err_replace_same'));

        expect($raced)->toBeTrue()->and(rplRow($media)->storage_key)->toBe($key);
        rplLook();
        expect(Storage::disk('r2')->get($key))->toBe($bytes);
    });

    it('keeps the file of the winner when an upload and a change of the same bytes meet and the upload rolls back', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $bytes = rplPng(2, 2);
        expect(fn () => app(Tenancy::class)->enter(1, function () use ($bytes): never {
            app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('may.png', $bytes));
            throw new LogicException('the upload fails late');
        }))->toThrow(LogicException::class, 'the upload fails late');

        rplReplace(rplUser(), $media, rplStage($bytes))->assertSet('toastTone', 'success');

        $key = (string) rplRow($media)->storage_key;
        rplLook();
        expect($key)->toBe(siteCode(1).'/may-'.substr(hash('sha256', $bytes), 0, 4).'.png')
            ->and(Storage::disk('r2')->get($key))->toBe($bytes);
    });

    it('holds a claim on the new address until it commits', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $key = siteCode(1).'/may-'.substr(hash('sha256', rplPng(2, 2)), 0, 4).'.png';
        $temp = rplStage(rplPng(2, 2));
        $free = static fn (): bool => DB::connection('pgsql_admin')->transaction(
            static fn (): bool => (bool) DB::connection('pgsql_admin')->scalar("select pg_try_advisory_xact_lock(hashtext('media-object:1'), hashtext(?) & 255)", [$key]),
        );

        app(Tenancy::class)->enter(1, function () use ($media, $temp, $free): void {
            expect($free())->toBeTrue();
            app(ReplaceMedia::class)->handle(Media::query()->whereKey($media->id), $temp);
            expect($free())->toBeFalse();
        });

        expect($free())->toBeTrue();
    });
});

/*
 * A form opened before the change still holds the old address, and finds the row by it when it saves.
 * The row remembers its former addresses (MediaKey::PREVIOUS_KEYS); the forms do not read them yet.
 */
describe('a form opened before the change', function (): void {
    it('saves a post’s text that shows the picture by its old address')->todo('the lookup is in EntryProseBody, outside the media code');
    it('saves the settings’ brand picture and undoes it by its old address')->todo('the lookups are in the settings code (SetBrandImages, ResetSettingsSection, BranchList), outside the media code');
    it('prints the post’s cover by its row')->todo('the print is in the post editor, outside the media code');
    it('keeps the category’s and the e-mail’s picture')->todo('the lookups are in EditsTaxonomyTree and EmailSettings, outside the media code');
});

describe('what is refused, with nothing changed', function (): void {
    it('refuses a file of the other group, in plain words', function (string $name, string $old, string $new): void {
        $media = rplFile($name, $old);
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage($new);

        rplReplace(rplUser(), $media, $temp)->assertSet('toastTone', 'error')
            ->assertSet('toast', 'Tệp thay thế phải cùng loại với tệp cũ (ảnh thay ảnh, PDF thay PDF).')
            ->assertDispatched('media-detail-replaced', ok: false);

        rplExpectUntouched($media, $before, $total, $old);
        expect(Storage::disk('r2')->exists($temp))->toBeFalse();
    })->with([
        'a PDF for a picture' => ['may.png', rplPng(1, 1), rplPdf()],
        'a picture for a PDF' => ['bao-gia.pdf', rplPdf(), rplPng(1, 1)],
    ]);

    it('refuses the very file it already holds', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $before = rplRow($media);
        $total = rplTotal();

        rplReplace(rplUser(), $media, rplStage(rplPng(1, 1)))->assertSet('toastTone', 'error')
            ->assertSet('toast', 'Tệp mới giống hệt tệp đang có, không có gì để thay.');

        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
    });

    it('refuses a copy of another file, naming that file', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        rplFile('xuong-moi.png', rplPng(2, 2));
        $before = rplRow($media);
        $total = rplTotal();

        $toast = (string) rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'error')->get('toast');

        expect($toast)->toBe(__('media.err_replace_duplicate', ['name' => 'xuong-moi.png']))->toContain('xuong-moi.png');
        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
    });

    it('refuses a copy of a file in the Trash without naming it', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $binned = rplFile('bi-mat.png', rplPng(2, 2));
        DB::connection('pgsql_admin')->table('media')->where('id', $binned->id)->update(['deleted_at' => now()]);
        $before = rplRow($media);
        $total = rplTotal();

        $toast = (string) rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'error')->get('toast');

        expect($toast)->toBe(__('media.err_replace_in_trash'))->not->toContain('bi-mat');
        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
        expect(rplRow($binned)->deleted_at)->not->toBeNull(); // not restored by the way
    });

    it('answers a copy that lands between the check and the write the same way', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $before = rplRow($media);
        $temp = rplStage(rplPng(2, 2));
        $bytes = rplPng(2, 2);
        $raced = false;
        // another upload of the same bytes commits right before this row's write, with its own object
        DB::listen(function (QueryExecuted $query) use (&$raced, $bytes): void {
            if (! $raced && str_contains($query->sql, 'for update') && str_contains($query->sql, '"media"')) {
                $raced = true;
                DB::connection('pgsql_admin')->table('media')->insert([
                    'site_id' => 1, 'ulid' => '01hzzzzzzzzzzzzzzzzzzzzzzz', 'collection' => 'library', 'slug' => 'may', 'hash' => hash('sha256', $bytes), 'disk' => 'r2',
                    'storage_key' => siteCode(1).'/may-'.substr(hash('sha256', $bytes), 0, 4).'.png', 'original_filename' => 'vua-tai.png',
                    'mime' => 'image/png', 'size' => strlen($bytes), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $toast = (string) rplReplace(rplUser(), $media, $temp)->assertSet('toastTone', 'error')->get('toast');

        expect($raced)->toBeTrue()
            ->and($toast)->toBe(__('media.err_replace_duplicate', ['name' => 'vua-tai.png']))
            ->and(rplRow($media))->toEqual($before)
            ->and(Storage::disk('r2')->get($media->storage_key))->toBe(rplPng(1, 1))
            // the other upload's object has the same address: it is not this replace's to give away
            ->and(rplLook())->toBe(1)
            ->and(Storage::disk('r2')->exists(siteCode(1).'/may-'.substr(hash('sha256', $bytes), 0, 4).'.png'))->toBeTrue();
    });

    it('refuses a disguised, oversize or missing file like any upload', function (Closure $stage, string $message): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $before = rplRow($media);
        $total = rplTotal();

        rplReplace(rplUser(), $media, $stage())->assertSet('toastTone', 'error')->assertSet('toast', __($message));

        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
        expect(Storage::disk('r2')->allFiles('_incoming'))->toBe([]);
    })->with([
        'a script named .png' => [fn (): string => rplStage('<?php echo 1;'), 'media.err_mimes'],
        'a vector picture' => [fn (): string => rplStage('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>'), 'media.err_mimes'],
        'over the size limit' => [fn (): string => rplStage(rplPng(1, 1, str_repeat('x', UploadMedia::MAX_KB * 1024))), 'media.err_max'],
        'nothing uploaded' => [function (): string {
            $key = rplStage(rplPng(2, 2));
            Storage::disk('r2')->delete($key);

            return $key;
        }, 'media.err_upload_missing'],
    ]);

    it('takes no upload issued to another website, and leaves it there', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2), 2);

        rplReplace(rplUser(), $media, $temp)->assertSet('toastTone', 'error')->assertSet('toast', __('media.err_upload_session_invalid'));

        expect(Storage::disk('r2')->exists($temp))->toBeTrue()
            ->and(Cache::get(PresignMediaUpload::ownershipKey($temp)))->toBe(2);
        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
    });

    it('uses an upload once', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $user = rplUser();
        $temp = rplStage(rplPng(2, 2));

        rplReplace($user, $media, $temp)->assertSet('toastTone', 'success');
        rplReplace($user, $media, $temp)->assertSet('toast', __('media.err_upload_session_invalid'));
    });

    it('leaves the row alone when the copy to its new address fails', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));
        // the new address cannot be written: a directory stands in its place
        Storage::disk('r2')->makeDirectory(siteCode(1).'/may-'.substr(hash('sha256', rplPng(2, 2)), 0, 4).'.png');

        Log::spy();

        rplReplace(rplUser(), $media, $temp)->assertSet('toastTone', 'error')->assertSet('toast', __('media.err_storage_failed'));

        Log::shouldHaveReceived('warning')->with('Media storage did not keep a file', Mockery::on(
            fn (array $line): bool => $line['step'] === 'replace' && $line['site_id'] === 1,
        ))->once();

        expect(rplRow($media))->toEqual($before)->and(rplTotal())->toBe($total)
            ->and(Storage::disk('r2')->get($media->storage_key))->toBe(rplPng(1, 1));
        // storage may have stored the copy before it answered with a failure
        expect(Queue::pushed(DropFreedObjects::class)->sole()->keys)->toBe([siteCode(1).'/may-'.substr(hash('sha256', rplPng(2, 2)), 0, 4).'.png']);
    });
});

describe('the storage ceiling', function (): void {
    /** Site 1 at its ceiling: 1 MB allowed, $used bytes stored besides the files made here. */
    function rplCap(int $used): void
    {
        config(['media.storage_enforce' => true]);
        app(Tenancy::class)->enter(1, function () use ($used): void {
            SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 1]);
            app(SiteCounters::class)->add(MediaStorage::BYTES, $used);
        });
    }

    it('refuses a larger file that does not fit, and changes nothing', function (): void {
        $old = rplPng(1, 1);
        $media = rplFile('may.png', $old);
        rplCap(1048576 - strlen($old) - 2048);
        $before = rplRow($media);
        $total = rplTotal();

        // some room is left, only not enough: the sentence names the file and the room
        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2, str_repeat('x', 5000))))->assertSet('toastTone', 'error')
            ->assertSet('toast', __('media.err_quota_left', ['size' => Bytes::size(strlen(rplPng(2, 2, str_repeat('x', 5000)))), 'left' => Bytes::size(2048)]));

        expect($total)->toBe(1048576 - 2048);
        rplExpectUntouched($media, $before, $total, $old);
    });

    it('takes a file no larger than the old one, even on a website past its ceiling', function (): void {
        $old = rplPng(1, 1, str_repeat('x', 900));
        $media = rplFile('may.png', $old);
        rplCap(2_000_000);
        $total = rplTotal();

        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');

        expect(rplTotal())->toBe($total - strlen($old) + strlen(rplPng(2, 2)));
    });

    it('answers before the upload by the difference, not by the whole file', function (int $size, int $status, ?int $site): void {
        $this->withoutMiddleware(PreventRequestForgery::class);
        $media = rplFile('may.png', rplPng(1, 1, str_repeat('x', 900)), [], $site ?? 1);
        rplCap(2_000_000);
        $user = rplUser();
        $scoped = rplWatchScope();

        $this->actingAs($user)->postJson('http://a.test/admin/media/presign', [
            'filename' => 'moi.png', 'mime' => 'image/png', 'size' => $size, 'replaces' => $media->ulid,
        ])->assertStatus($status);

        expect($scoped->getArrayCopy())->toBe([true]);
    })->with([
        'smaller' => [500, 200, null],
        'larger' => [5000, 422, null],
        'another website’s file frees nothing here' => [500, 422, 2],
    ]);
});

describe('who may', function (): void {
    it('refuses a direct call without the rights, whatever the screen shows', function (array $rights): void {
        $user = rplUser($rights);
        $media = rplFile('may.png', rplPng(1, 1), ['created_by' => $user->id]);
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp): void {
            rplOpen($user, $media)->assertDontSee(__('media.drw.replace_btn'))
                ->call('replaceDetail', $media->ulid, $temp)->assertForbidden();
            // refused before anything is looked up: no answer about which files exist
            rplOpen($user, $media)->call('replaceDetail', '01ARZ3NDEKTSV4RRFFQ69G5FAV', $temp)->assertForbidden();
        });

        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
    })->with([
        'upload without delete' => [['media.view', 'media.upload']],
        'delete without upload' => [['media.view', 'media.delete.any']],
        'own delete without upload' => [['media.view', 'media.delete.own']],
        'purge is neither' => [['media.view', 'media.upload', 'media.purge']],
        'view only' => [['media.view']],
    ]);

    it('with the own right takes only this person’s own unused files', function (bool $mine, bool $used, bool $may): void {
        $user = rplUser(['media.view', 'media.upload', 'media.delete.own']);
        $media = rplFile('may.png', rplPng(1, 1), ['created_by' => $mine ? $user->id : User::factory()->create()->id]);
        if ($used) {
            app(Tenancy::class)->enter(1, function () use ($media): void {
                $product = Product::query()->create(['sku' => 'VMC-850', 'status' => 'draft']);
                ProductImage::query()->create(['product_id' => $product->id, 'media_id' => $media->id, 'position' => 0]);
            });
        }
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp, $may): void {
            $page = rplOpen($user, $media);
            if ($may) {
                $page->assertSee(__('media.drw.replace_btn'))->call('replaceDetail', $media->ulid, $temp)->assertSet('toastTone', 'success');
            } else {
                $page->assertDontSee(__('media.drw.replace_btn'))->call('replaceDetail', $media->ulid, $temp)->assertForbidden();
            }
        });

        if ($may) {
            expect(rplRow($media)->hash)->toBe(hash('sha256', rplPng(2, 2)));
        } else {
            rplExpectUntouched($media, $before, $total, rplPng(1, 1));
        }
    })->with([
        'their own, unused' => [true, false, true],
        'their own, in use' => [true, true, false],
        'someone else’s' => [false, false, false],
    ]);

    it('with the own right takes no file a text of the website holds the address of', function (Closure $write, array $rights, bool $may): void {
        $user = rplUser($rights);
        $media = rplFile('may.png', rplPng(1, 1), ['created_by' => $user->id, 'meta' => ['moved_from' => 'a/library/may-cu.png']]);
        app(Tenancy::class)->enter(1, fn () => $write($media));
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp, $may): void {
            $page = rplOpen($user, $media);
            expect($page->instance()->replaceHeld($media->ulid))->toBe($may ? 1 : -1);
            $page->call('replaceDetail', $media->ulid, $temp)->assertSet('toastTone', $may ? 'success' : 'error');
            if (! $may) {
                $page->assertSet('toast', __('media.err_replace_held'));
            }
        });

        $may ? expect(rplRow($media)->hash)->toBe(hash('sha256', rplPng(2, 2))) : rplExpectUntouched($media, $before, $total, rplPng(1, 1));
    })->with([
        'a description' => [fn (Media $m) => rplDescribe('<img src="https://x.test/'.$m->storage_key.'">')],
        'a description, under the older address' => [fn (Media $m) => rplDescribe('<a href="https://x.test/a/library/may-cu.png">cũ</a>')],
    ])->with([
        'own' => [['media.view', 'media.upload', 'media.delete.own'], false],
        'any' => [RPL_RIGHTS, true],
    ]);

    it('counts a search that takes too long as a text that holds the address', function (): void {
        $user = rplUser(['media.view', 'media.upload', 'media.delete.own']);
        $media = rplFile('may.png', rplPng(1, 1), ['created_by' => $user->id]);
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));
        // the search waits for a table somebody holds, longer than a person is made to wait
        $admin = DB::connection('pgsql_admin');
        $admin->beginTransaction();
        try {
            $admin->statement('lock table product_translations in access exclusive mode');
            app(Tenancy::class)->enter(1, function () use ($user, $media, $temp): void {
                $page = rplOpen($user, $media);
                expect($page->instance()->replaceHeld($media->ulid))->toBe(-1);
                $page->call('replaceDetail', $media->ulid, $temp)->assertSet('toast', __('media.err_replace_held'));
            });
        } finally {
            $admin->rollBack();
        }

        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
    });

    it('answers how many places hold the address only to someone who may replace, about the open file', function (): void {
        $media = rplFile('may.png', rplPng(1, 1));
        app(Tenancy::class)->enter(1, fn () => rplDescribe('<img src="/'.$media->storage_key.'">'));
        foreach ([['media.view', 'media.delete.any'], ['media.view', 'media.upload']] as $rights) {
            $user = rplUser($rights);
            app(Tenancy::class)->enter(1, fn () => rplOpen($user, $media)->call('replaceHeld', $media->ulid)->assertForbidden());
        }

        $user = rplUser();
        app(Tenancy::class)->enter(1, function () use ($user, $media): void {
            $open = rplOpen($user, $media)->instance();
            expect($open->replaceHeld($media->ulid))->toBe(1)
                ->and($open->replaceHeld('01ARZ3NDEKTSV4RRFFQ69G5FAV'))->toBe(0);
        });
    });

    it('with the any right takes anyone’s file, in use or not', function (): void {
        $media = rplFile('may.png', rplPng(1, 1), ['created_by' => User::factory()->create()->id]);

        rplReplace(rplUser(), $media, rplStage(rplPng(2, 2)))->assertSet('toastTone', 'success');

        expect(rplRow($media)->hash)->toBe(hash('sha256', rplPng(2, 2)));
    });

    it('re-reads the row under its lock: a file handed over or binned while it is checked is not touched', function (array $change): void {
        $user = rplUser(['media.view', 'media.upload', 'media.delete.own']);
        $media = rplFile('may.png', rplPng(1, 1), ['created_by' => $user->id]);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));
        $changed = false;

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp, $change, &$changed): void {
            $page = rplOpen($user, $media);
            // at the check for a copy: after the row was first read, before it is locked
            DB::listen(function (QueryExecuted $query) use ($media, $change, &$changed): void {
                if (! $changed && preg_match('/ from "media" .*"hash" = \?/', $query->sql) === 1) {
                    $changed = true;
                    DB::connection('pgsql_admin')->table('media')->where('id', $media->id)->update($change);
                }
            });
            $page->call('replaceDetail', $media->ulid, $temp)
                ->assertSet('toast', __('media.err_replace_gone'))->assertSet('toastTone', 'error');
        });

        expect($changed)->toBeTrue()
            ->and(rplRow($media)->hash)->toBe(hash('sha256', rplPng(1, 1)))
            ->and(rplLook())->toBe(1)
            ->and(Storage::disk('r2')->allFiles())->toBe([$media->storage_key])
            ->and(rplTotal())->toBe($total);
    })->with([
        'handed over' => [['created_by' => null]],
        'binned' => [['deleted_at' => '2026-12-01 00:00:00+00']],
    ]);

    it('reads the row with the same right as the screen: a file handed over meanwhile is not touched', function (): void {
        $user = rplUser(['media.view', 'media.upload', 'media.delete.own']);
        $media = rplFile('may.png', rplPng(1, 1), ['created_by' => $user->id]);
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp): void {
            $this->actingAs($user);
            $allowed = app(MediaDeleteRights::class)->trashable(Media::query()->where('ulid', $media->ulid));
            Media::query()->whereKey($media->id)->update(['created_by' => null]);

            expect(fn () => app(ReplaceMedia::class)->handle($allowed, $temp))->toThrow(MediaRejectedException::class, 'replace_gone');
        });

        expect(rplRow($media)->hash)->toBe(hash('sha256', rplPng(1, 1)));
    });

    it('never lets support staff signed in for a member replace a file', function (): void {
        $user = rplUser();
        $media = rplFile('may.png', rplPng(1, 1));
        $before = rplRow($media);
        $total = rplTotal();
        $temp = rplStage(rplPng(2, 2));
        $session = app('session')->driver();
        request()->setLaravelSession($session);
        auth()->login($user);
        app()->rebinding('request', function ($app, Request $request) use ($session): void {
            if (! $request->hasSession()) {
                $request->setLaravelSession($session);
            }
        });

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp): void {
            app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));

            $page = rplOpen($user, $media)->assertSee(__('media.drw.replace_btn'))->assertSee(__('admin.support.locked'))
                ->assertDontSeeHtml('mdrw-replace-ask');
            $page->call('replaceDetail', $media->ulid, $temp)->assertForbidden();
        });

        rplExpectUntouched($media, $before, $total, rplPng(1, 1));
    });

    it('never touches a file in the Trash', function (): void {
        $user = rplUser();
        $media = rplFile('may.png', rplPng(1, 1));
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($user, $media, $temp): void {
            $page = rplOpen($user, $media);
            // put in the Trash meanwhile, from another tab
            DB::table('media')->where('id', $media->id)->update(['deleted_at' => now()]);
            $page->call('replaceDetail', $media->ulid, $temp)
                ->assertSet('toastTone', 'error')->assertSet('toast', __('media.err_replace_gone'));
            // and opened from the Trash, it offers no «Thay tệp»
            rplOpen($user, $media)->assertSet('pickerDetailUlid', $media->ulid)->assertDontSee(__('media.drw.replace_btn'));
        });

        expect(rplRow($media)->hash)->toBe(hash('sha256', rplPng(1, 1)))
            ->and(Storage::disk('r2')->exists($media->storage_key))->toBeTrue();
    });

    it('finds nothing on another website: its drawer does not open, its row is not found', function (): void {
        $user = rplUser();
        $theirs = rplFile('cua-site-khac.png', rplPng(1, 1), [], 2);
        $mine = rplFile('may.png', rplPng(1, 1, 'của mình'));
        $before = rplRow($theirs);
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($user, $theirs, $mine, $temp): void {
            rplOpen($user, $theirs)->assertSet('pickerDetailUlid', null)
                ->call('replaceDetail', $theirs->ulid, $temp)->assertSet('toast', __('media.err_replace_gone'));
            // a forged ulid beside an open file of one's own
            rplOpen($user, $mine)->call('replaceDetail', $theirs->ulid, $temp)->assertSet('toast', __('media.err_replace_gone'));

            expect(fn () => app(ReplaceMedia::class)->handle(Media::query()->where('ulid', $theirs->ulid), $temp))
                ->toThrow(MediaRejectedException::class, 'replace_gone');
        });

        expect(rplRow($theirs))->toEqual($before)
            ->and(rplRow($mine)->hash)->toBe(hash('sha256', rplPng(1, 1, 'của mình')))
            ->and(Storage::disk('r2')->exists($theirs->storage_key))->toBeTrue();
    });

    it('names the website in every query that looks the file up, besides RLS', function (): void {
        $user = rplUser();
        $media = rplFile('may.png', rplPng(1, 1));
        $temp = rplStage(rplPng(2, 2));

        $scoped = app(Tenancy::class)->enter(1, function () use ($user, $media, $temp): ArrayObject {
            $page = rplOpen($user, $media);
            $scoped = rplWatchScope();
            $page->call('replaceDetail', $media->ulid, $temp)->assertSet('toastTone', 'success');

            return $scoped;
        });

        expect(count($scoped))->toBeGreaterThanOrEqual(4) // the endpoint's two looks, the action's, the one under the lock
            ->and($scoped->getArrayCopy())->not->toContain(false);
    });

    it('does nothing to a drawer left open on a website this request is not on', function (): void {
        $user = rplUser();
        app(Tenancy::class)->enter(2, fn () => grantRole($user, 'editor', RPL_RIGHTS));
        $theirs = rplFile('cua-site-khac.png', rplPng(1, 1), [], 2);
        $before = rplRow($theirs);
        $temp = rplStage(rplPng(2, 2));

        $open = app(Tenancy::class)->enter(2, fn (): Testable => rplOpen($user->fresh() ?? $user, $theirs)->assertSet('pickerDetailUlid', $theirs->ulid));
        app(Tenancy::class)->enter(1, fn () => $open->call('replaceDetail', $theirs->ulid, $temp)->assertSet('toast', __('media.err_replace_gone')));

        expect(rplRow($theirs))->toEqual($before)->and(Storage::disk('r2')->exists($theirs->storage_key))->toBeTrue();
    });

    it('replaces only the file whose drawer is open: an upload that ends after another file was opened changes nothing', function (): void {
        $user = rplUser();
        $first = rplFile('mot.png', rplPng(1, 1));
        $second = rplFile('hai.png', rplPng(1, 1, 'hai'));
        $temp = rplStage(rplPng(2, 2));

        app(Tenancy::class)->enter(1, function () use ($user, $first, $second, $temp): void {
            rplOpen($user, $first)->call('openDetail', $second->ulid)
                ->call('replaceDetail', $first->ulid, $temp)->assertSet('toast', __('media.err_replace_gone'));
        });

        expect(rplRow($first)->hash)->toBe(hash('sha256', rplPng(1, 1)))
            ->and(rplRow($second)->hash)->toBe(hash('sha256', rplPng(1, 1, 'hai')));
    });
});

describe('the drawer', function (): void {
    it('draws the section, its button and its question as board 12 does', function (): void {
        $user = rplUser();
        $media = rplFile('may-phay.png', rplPng(1, 1));

        app(Tenancy::class)->enter(1, function () use ($user, $media): void {
            rplOpen($user, $media)
                ->assertSee('Thay tệp')
                ->assertSee('Những nơi chọn tệp này từ Thư viện tự đổi theo tệp mới; mô tả sản phẩm và liên kết đã sao chép thì không tự đổi.')
                ->assertSee('Thay tệp…')
                ->assertSee('Thay tệp cho "may-phay.png"?')
                ->assertSee('Mô tả sản phẩm và liên kết đã sao chép trong website vẫn hiện tệp cũ cho đến khi được sửa; chỗ nào ngoài website đang dùng địa chỉ cũ cần dán lại.')
                ->assertDontSee('nơi đang dùng ảnh này tự đổi theo tệp mới.')
                ->assertSee('Chọn tệp thay thế')
                ->assertSeeHtml('accept="image/jpeg,image/png,image/webp,image/gif"');

            $product = Product::query()->create(['sku' => 'VMC-850', 'status' => 'draft']);
            ProductImage::query()->create(['product_id' => $product->id, 'media_id' => $media->id, 'position' => 0]);
            rplOpen($user, $media)->assertSee('1 nơi đang dùng ảnh này tự đổi theo tệp mới.');
        });
    });

    it('offers a PDF only for a PDF', function (): void {
        $user = rplUser();
        $media = rplFile('bao-gia.pdf', rplPdf());

        app(Tenancy::class)->enter(1, fn () => rplOpen($user, $media)->assertSeeHtml('accept="application/pdf"'));
    });

    it('is not offered where no upload could take the file’s place', function (): void {
        $user = rplUser();
        $media = rplFile('bo-cai.zip', 'PK', ['mime' => 'application/zip']);

        app(Tenancy::class)->enter(1, fn () => rplOpen($user, $media)->assertSet('pickerDetailUlid', $media->ulid)
            ->assertDontSee(__('media.drw.replace_btn'))->assertDontSeeHtml('bsMediaReplace'));
    });

    it('tells a failed upload in plain words, and never text sent by the browser', function (string $reason, string $key): void {
        $user = rplUser();
        $media = rplFile('may.png', rplPng(1, 1));

        app(Tenancy::class)->enter(1, fn () => rplOpen($user, $media)->call('replaceFailed', $reason)
            ->assertSet('toastTone', 'error')->assertSet('toast', __($key)));
    })->with([
        'a known reason' => ['too_large', 'media.err_max'],
        'the wrong group' => ['replace_group', 'media.err_replace_group'],
        'a made-up reason' => ['<b>x</b>', 'media.err_unexpected'],
        'a reason that needs a name' => ['replace_duplicate', 'media.err_unexpected'],
    ]);

    it('names the size and the room left when the browser was refused for space, and says it is used up only with none', function (): void {
        $user = rplUser();
        $media = rplFile('may.png', rplPng(1, 1));
        config(['media.storage_enforce' => true]);
        app(Tenancy::class)->enter(1, function () use ($user, $media): void {
            SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 1]);
            app(SiteCounters::class)->add(MediaStorage::BYTES, 1048576 - 4096 - strlen(rplPng(1, 1)));

            rplOpen($user, $media)->call('replaceFailed', 'storage_full', 2 * 1048576)
                ->assertSet('toast', __('media.err_quota_left', ['size' => Bytes::size(2 * 1048576), 'left' => Bytes::size(4096)]));

            app(SiteCounters::class)->add(MediaStorage::BYTES, 4096);
            rplOpen($user, $media)->call('replaceFailed', 'storage_full', 2 * 1048576)
                ->assertSet('toast', __('media.err_storage_full'));
        });
    });

    it('refuses the failure notice to someone who cannot upload', function (): void {
        $user = rplUser(['media.view']);
        $media = rplFile('may.png', rplPng(1, 1));

        app(Tenancy::class)->enter(1, fn () => rplOpen($user, $media)->call('replaceFailed', 'too_large')->assertForbidden());
    });

    it('says in the guide that the address changes and that copies already kept elsewhere stay', function (): void {
        foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
            app()->setLocale($locale);
            expect(__('guide.media.q3'))->not->toBe('guide.media.q3')->and(__('guide.media.a3'))->not->toBe('guide.media.a3');
        }
        app()->setLocale('vi');

        $user = rplUser();
        $answers = app(Tenancy::class)->enter(1, fn (): array => array_column(ScreenGuide::for('media', $user, 'X')->toArray($user, 1)['faq'], 'a'));

        expect(implode(' ', $answers))->toContain('Địa chỉ tệp sẽ đổi')->toContain('không gỡ được bản cũ')
            ->toContain('Mô tả sản phẩm và liên kết đã sao chép trong website vẫn hiện tệp cũ cho đến khi được sửa');
    });
});
