<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * site:load-content --media — the image step. A dry run lists what each image slot would do and
 * uploads nothing; --apply uploads the pack's files through the media library's own upload path
 * (magic-byte sniffing, content-hash key, one row per (collection, hash)), reuses a file the site
 * already has, reports one in the Trash instead of restoring it, and files every new key under the
 * site's own permanent code, so a website with the same name never shares its folder.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    Storage::fake('r2');
    $this->folder = ContentPacks::use();
    $this->siteId = ContentPacks::site();
});

afterEach(fn () => ContentPacks::cleanup());

/**
 * Dry run of the image step, then apply what it printed; returns the apply's [exit code, output].
 *
 * @param  list<string>  $force
 * @return array{0: int, 1: string}
 */
function mediaLoad(array $force = []): array
{
    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true, '--force-item' => $force]);
    if ($exit !== 0) {
        throw new RuntimeException("Image dry run failed:\n".$output);
    }

    return ContentPacks::run('demo-co', ['--media' => true, '--apply' => true, '--plan' => ContentPacks::fingerprint($output), '--force-item' => $force]);
}

/** @return array<string, string> slot file name → the site's media row key, for the pack's two files */
function packMedia(int $siteId): array
{
    return ContentPacks::in($siteId, fn () => Media::query()->withTrashed()->whereIn('original_filename', ['header.png', 'news-1.png'])
        ->pluck('storage_key', 'original_filename')->all());
}

it('uploads nothing on a dry run and prints what each slot would do', function (): void {
    $writes = ContentPacks::writes(function () use (&$exit, &$output): void {
        [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true]);
    });

    expect($exit)->toBe(0, $output)
        ->and($writes)->toBe([])
        ->and(Storage::disk('r2')->allFiles())->toBe([])
        ->and(ContentPacks::fingerprint($output))->toMatch('/^[0-9a-f]{12}$/')
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('upload')
        ->and(ContentPacks::verdict($output, 'media:news-1'))->toBe('upload')
        ->and($output)->toMatch('#media:header\s.*'.siteCode($this->siteId).'/header-[0-9a-f]{4}\.png#');
});

it('uploads each file once through the media library and reuses it on the next run (one row, one put)', function (): void {
    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output);

    $keys = packMedia($this->siteId);
    expect($keys)->toHaveCount(2)
        ->and($keys['header.png'])->toMatch('#^'.siteCode($this->siteId).'/header-[0-9a-f]{4}\.png$#')
        ->and(Storage::disk('r2')->allFiles())->toEqualCanonicalizing(array_values($keys));

    $header = ContentPacks::in($this->siteId, fn () => Media::query()->where('storage_key', $keys['header.png'])->firstOrFail());
    expect($header->hash)->toBe(hash_file('sha256', $this->folder.'/media/header.png'))
        ->and($header->mime)->toBe('image/png')
        ->and($header->width)->toBe(8)
        ->and($header->alt)->toBe(['vi' => 'Đầu trang'])
        ->and($header->created_by)->toBeNull();

    // A second put would bring the original bytes back over this marker.
    Storage::disk('r2')->put($keys['header.png'], 'marker');

    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('reuse')
        ->and(ContentPacks::verdict($output, 'media:news-1'))->toBe('reuse')
        ->and(packMedia($this->siteId))->toBe($keys)
        ->and(ContentPacks::in($this->siteId, fn () => Media::query()->count()))->toBe(2)
        ->and(Storage::disk('r2')->get($keys['header.png']))->toBe('marker');
});

it('loads the pack\'s images on a website with no room left, counting them, even with the storage switch on', function (): void {
    config(['media.storage_enforce' => true]);
    ContentPacks::in($this->siteId, fn () => SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 0]));

    [$exit, $output] = mediaLoad();

    expect($exit)->toBe(0, $output)->and(packMedia($this->siteId))->toHaveCount(2);
    $sizes = ContentPacks::in($this->siteId, fn () => (int) Media::query()->sum('size'));
    expect(ContentPacks::in($this->siteId, fn () => app(SiteCounters::class)->read([MediaStorage::BYTES])['values'][MediaStorage::BYTES]))
        ->toBe($sizes)->toBeGreaterThan(0);
});

it('reports a matching file in the Trash without restoring it, and restores it only when forced', function (): void {
    mediaLoad();
    $key = packMedia($this->siteId)['header.png'];
    ContentPacks::in($this->siteId, fn () => Media::query()->where('storage_key', $key)->firstOrFail()->delete());

    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('in-trash')
        ->and($output)->toContain('--force-item=media:header')
        ->and(ContentPacks::in($this->siteId, fn () => Media::onlyTrashed()->where('storage_key', $key)->exists()))->toBeTrue();

    [$exit, $output] = mediaLoad(['media:header']);
    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('restore (forced)')
        ->and(ContentPacks::in($this->siteId, fn () => Media::query()->where('storage_key', $key)->exists()))->toBeTrue()
        ->and(ContentPacks::in($this->siteId, fn () => Media::query()->withTrashed()->count()))->toBe(2);
});

it('files the images under the site\'s own code when another website\'s name gave the same folder', function (): void {
    $otherId = StorefrontCards::site('DEMO!', 'khac.platform.test');   // the old layout filed both under demo/

    [$exit, $output] = mediaLoad();

    expect($exit)->toBe(0, $output)
        ->and(siteCode($otherId))->not->toBe(siteCode($this->siteId))
        ->and(packMedia($this->siteId)['header.png'] ?? '')->toStartWith(siteCode($this->siteId).'/')
        ->and(Storage::disk('r2')->allFiles())->each->toStartWith(siteCode($this->siteId).'/');
});

it('files the images under their collection in single-site mode', function (): void {
    [$exit, $output] = inSingleSiteMode(fn (): array => mediaLoad());

    expect($exit)->toBe(0, $output)
        ->and(packMedia($this->siteId)['header.png'] ?? '')->toMatch('#^library/header-[0-9a-f]{4}\.png$#');
});

it('refuses an apply whose image plan changed since the dry run', function (): void {
    [, $output] = ContentPacks::run('demo-co', ['--media' => true]);
    // Staff upload the same picture in between: the slot would now be reused, not uploaded.
    $bytes = (string) file_get_contents($this->folder.'/media/header.png');
    ContentPacks::in($this->siteId, fn () => Media::query()->create([
        'collection' => 'library', 'slug' => 'dau-trang', 'hash' => hash('sha256', $bytes),
        'storage_key' => 'demo/library/dau-trang-0000.png', 'mime' => 'image/png', 'size' => strlen($bytes),
    ]));

    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true, '--apply' => true, '--plan' => ContentPacks::fingerprint($output)]);

    expect($exit)->toBe(1, $output)->and($output)->toContain('plan changed')
        ->and(packMedia($this->siteId))->toBe([])
        ->and(Storage::disk('r2')->allFiles())->toBe([]);
});

it('takes only media slot keys for --force-item with --media', function (): void {
    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true, '--force-item' => ['page:/gioi-thieu']]);

    expect($exit)->toBe(1)->and($output)->toContain('--force-item with --media takes media:<slot> keys');
});

it('leaves another website\'s media alone, even with the same bytes', function (): void {
    $otherId = StorefrontCards::site('Khác', 'khac.platform.test');
    $bytes = (string) file_get_contents($this->folder.'/media/header.png');
    ContentPacks::in($otherId, fn () => Media::query()->create([
        'collection' => 'library', 'slug' => 'header', 'hash' => hash('sha256', $bytes),
        'storage_key' => 'khac/library/header-0000.png', 'mime' => 'image/png', 'size' => strlen($bytes),
    ]));
    Storage::disk('r2')->put('khac/library/header-0000.png', 'theirs');
    $before = DB::connection('pgsql_admin')->table('media')->where('site_id', $otherId)->get()->map(fn ($row) => (array) $row)->all();

    [$exit, $output] = mediaLoad();

    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('upload')
        ->and(packMedia($this->siteId))->toHaveCount(2)
        ->and(DB::connection('pgsql_admin')->table('media')->where('site_id', $otherId)->get()->map(fn ($row) => (array) $row)->all())->toBe($before)
        ->and(Storage::disk('r2')->get('khac/library/header-0000.png'))->toBe('theirs')
        ->and(Site::query()->whereKey($otherId)->exists())->toBeTrue();
});

it('resolves the pack\'s image slots to the uploaded media on the next content load', function (): void {
    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output);
    $keys = packMedia($this->siteId);

    [, $dry] = ContentPacks::run();
    expect($dry)->toContain('2 with the pack\'s own image');

    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);

    ContentPacks::in($this->siteId, function () use ($keys): void {
        $header = Media::query()->where('storage_key', $keys['header.png'])->firstOrFail();
        $entry = Entry::query()->whereKey(SiteRoute::query()->where('path', '/gioi-thieu')->value('entry_id'))->firstOrFail();
        $post = Entry::query()->whereKey(EntryTranslation::query()->where('slug', 'ra-mat-website')->value('entry_id'))->firstOrFail();

        expect($entry->translationFor('vi')?->body['blocks'][0]['props']['image_url'])->toBe($header->id)
            ->and(Mediable::query()->where('mediable_type', 'entry')->where('mediable_id', $entry->id)->where('media_id', $header->id)->exists())->toBeTrue()
            ->and(Media::query()->whereKey($post->cover_media_id)->value('storage_key'))->toBe($keys['news-1.png'])
            ->and($post->meta)->not->toHaveKey('image_url');   // the card image is the post's one cover, by its row
    });

    $html = $this->get('http://'.ContentPacks::HOST.'/gioi-thieu')->assertOk()->getContent();
    expect($html)->toContain('header-');
});

it('loads a post\'s card image as its one cover: the plan reads a cover by its row, a new image replaces it and an unset one clears it', function (): void {
    mediaLoad();
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    $post = fn (): Entry => ContentPacks::in($this->siteId, fn (): Entry => Entry::query()->whereKey(EntryTranslation::query()->where('slug', 'ra-mat-website')->value('entry_id'))->firstOrFail());
    $media = fn (string $name): int => ContentPacks::in($this->siteId, fn (): int => (int) Media::query()->where('original_filename', $name)->value('id'));

    // the post as the editor stores it once a member saves it: its picture by its row, no old key
    ContentPacks::in($this->siteId, fn () => $post()->update(['cover_media_id' => $media('news-1.png'), 'meta' => []]));
    [, $dry] = ContentPacks::run();
    expect(ContentPacks::verdict($dry, 'post:ra-mat-website'))->toBe('unchanged');

    ContentPacks::item($this->folder, 'posts.json', 'post:ra-mat-website', fn (array $item): array => ['image' => ['media' => 'header']] + $item);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)
        ->and($post()->cover_media_id)->toBe($media('header.png'))
        ->and($post()->meta)->not->toHaveKey('image_url');

    ContentPacks::item($this->folder, 'posts.json', 'post:ra-mat-website', fn (array $item): array => array_diff_key($item, ['image' => true]));
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)
        ->and($post()->cover_media_id)->toBeNull()
        ->and($post()->meta)->not->toHaveKey('image_url');
});

it('refuses an upload that would overwrite an object no image of the site owns', function (): void {
    [, $output] = ContentPacks::run('demo-co', ['--media' => true]);
    preg_match('#('.siteCode($this->siteId).'/header-[0-9a-f]{4}\.png)#', $output, $m);
    Storage::disk('r2')->put($m[1], 'left by an earlier owner of the folder');

    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true]);

    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('would overwrite an object')
        ->and(Storage::disk('r2')->get($m[1]))->toBe('left by an earlier owner of the folder')
        ->and(packMedia($this->siteId))->toBe([]);
});

it('restores a row stored under an old key in place when forced', function (): void {
    $bytes = (string) file_get_contents($this->folder.'/media/header.png');
    ContentPacks::in($this->siteId, fn () => Media::query()->create([
        'collection' => 'library', 'slug' => 'cu', 'hash' => hash('sha256', $bytes),
        'storage_key' => 'cu/library/cu-0000.png', 'mime' => 'image/png', 'size' => strlen($bytes),
    ])->delete());

    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true]);
    expect($exit)->toBe(0, $output)->and(ContentPacks::verdict($output, 'media:header'))->toBe('in-trash');

    [$exit, $output] = mediaLoad(['media:header']);
    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('restore (forced)')
        ->and(Storage::disk('r2')->get('cu/library/cu-0000.png'))->toBe($bytes);
});

it('gives two slots with the same bytes one row, and forcing either restores it for both', function (): void {
    ContentPacks::edit($this->folder, 'media.json', function (array $media): array {
        $media['slots'][] = ['slot' => 'header-copy', 'file' => 'media/header.png', 'alt' => ['vi' => 'Bản sao']];

        return $media;
    });

    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('upload')
        ->and(ContentPacks::verdict($output, 'media:header-copy'))->toBe('reuse')
        ->and(ContentPacks::in($this->siteId, fn () => Media::query()->count()))->toBe(2);

    $key = packMedia($this->siteId)['header.png'];
    ContentPacks::in($this->siteId, fn () => Media::query()->where('storage_key', $key)->firstOrFail()->delete());

    [, $output] = ContentPacks::run('demo-co', ['--media' => true]);
    expect(ContentPacks::verdict($output, 'media:header'))->toBe('in-trash')
        ->and(ContentPacks::verdict($output, 'media:header-copy'))->toBe('in-trash');

    [$exit, $output] = mediaLoad(['media:header-copy']);
    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('restore')
        ->and(ContentPacks::verdict($output, 'media:header-copy'))->toBe('reuse (forced)')
        ->and(ContentPacks::in($this->siteId, fn () => Media::query()->where('storage_key', $key)->exists()))->toBeTrue();
});

it('puts back the stored copy of a file the site has when it went missing, and records the run', function (): void {
    $before = (int) AuditLog::query()->max('id'); // audit rows outlive the tables a test truncates
    mediaLoad();
    $key = packMedia($this->siteId)['header.png'];
    Storage::disk('r2')->delete($key);

    [$exit, $output] = mediaLoad();

    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('repair')
        ->and(ContentPacks::verdict($output, 'media:news-1'))->toBe('reuse')
        ->and(Storage::disk('r2')->get($key))->toBe(file_get_contents($this->folder.'/media/header.png'))
        ->and(AuditLog::query()->where('action', 'content_pack.media_applied')->where('id', '>', $before)->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'content_pack.media_applied')->where('id', '>', $before)->latest('id')->firstOrFail()->meta)->toMatchArray(['pack' => 'demo-co', 'written' => 1]);
});

it('never resolves a content slot to a file in the Trash', function (): void {
    mediaLoad();
    $key = packMedia($this->siteId)['header.png'];
    ContentPacks::in($this->siteId, fn () => Media::query()->where('storage_key', $key)->firstOrFail()->delete());

    [, $output] = ContentPacks::run();

    expect($output)->toContain('1 with the pack\'s own image')
        ->and($output)->toContain("image slot 'header' is not uploaded yet (run with --media first)");
});

it('uploads over an object that already holds the same bytes (left by a run that failed after its put)', function (): void {
    [, $output] = ContentPacks::run('demo-co', ['--media' => true]);
    preg_match('#('.siteCode($this->siteId).'/header-[0-9a-f]{4}\.png)#', $output, $m);
    Storage::disk('r2')->put($m[1], (string) file_get_contents($this->folder.'/media/header.png'));

    [$exit, $output] = mediaLoad();

    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('upload')
        ->and(packMedia($this->siteId)['header.png'] ?? null)->toBe($m[1]);
});

it('refuses two slots that would be stored under the same key', function (): void {
    File::ensureDirectoryExists($this->folder.'/other');
    // Another picture under the same file name whose hash starts like the first one's (other bytes:
    // a trailer after the PNG's end, tried until the first four hex characters match).
    $header = File::get($this->folder.'/media/header.png');
    $want = substr(hash('sha256', $header), 0, 4);
    for ($i = 0; substr(hash('sha256', $header.$i), 0, 4) !== $want; $i++);
    File::put($this->folder.'/other/header.png', $header.$i);
    ContentPacks::edit($this->folder, 'media.json', function (array $media): array {
        $media['slots'][] = ['slot' => 'header-other', 'file' => 'other/header.png'];

        return $media;
    });

    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true]);

    expect($exit)->toBe(1, $output)->and($output)->toContain('would both be stored under');
});

it('repairs a row stored under an old key in place', function (): void {
    $bytes = (string) file_get_contents($this->folder.'/media/header.png');
    ContentPacks::in($this->siteId, fn () => Media::query()->create([
        'collection' => 'library', 'slug' => 'cu', 'hash' => hash('sha256', $bytes),
        'storage_key' => 'cu/library/cu-0000.png', 'mime' => 'image/png', 'size' => strlen($bytes),
    ]));

    [$exit, $output] = mediaLoad();

    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:header'))->toBe('repair')
        ->and(Storage::disk('r2')->get('cu/library/cu-0000.png'))->toBe($bytes);
});

it('records the files written before a run stopped part-way', function (): void {
    $before = (int) AuditLog::query()->max('id'); // audit rows outlive the tables a test truncates
    [, $output] = ContentPacks::run('demo-co', ['--media' => true]);
    $created = 0;
    Media::creating(function () use (&$created): void {
        if (++$created > 1) {
            throw new RuntimeException('the database went away');
        }
    });

    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true, '--apply' => true, '--plan' => ContentPacks::fingerprint($output)]);

    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('stopped part-way (1 written)')
        ->and(packMedia($this->siteId))->toHaveCount(1)
        ->and(AuditLog::query()->where('action', 'content_pack.media_applied')->where('id', '>', $before)->sole()->meta)->toMatchArray(['written' => 1]);
});

it('uploads a document slot as a PDF through the media library', function (): void {
    $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    File::put($this->folder.'/media/profile.pdf', $pdf);
    ContentPacks::edit($this->folder, 'media.json', function (array $media): array {
        $media['slots'][] = ['slot' => 'profile', 'kind' => 'document', 'file' => 'media/profile.pdf', 'alt' => ['vi' => 'Hồ sơ năng lực']];

        return $media;
    });

    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::verdict($output, 'media:profile'))->toBe('upload');

    $row = ContentPacks::in($this->siteId, fn () => Media::query()->where('original_filename', 'profile.pdf')->firstOrFail());
    expect($row->mime)->toBe('application/pdf')
        ->and($row->storage_key)->toMatch('#^'.siteCode($this->siteId).'/profile-[0-9a-f]{4}\.pdf$#')
        ->and($row->hash)->toBe(hash('sha256', $pdf))
        ->and($row->width)->toBeNull()
        ->and($row->alt)->toBe(['vi' => 'Hồ sơ năng lực'])
        ->and(Storage::disk('r2')->get($row->storage_key))->toBe($pdf);
});

/** The pack's company profile as a document slot, with a download button on the about page; returns the PDF's bytes. */
function profileButton(string $folder): string
{
    $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    File::put($folder.'/media/profile.pdf', $pdf);
    ContentPacks::edit($folder, 'media.json', function (array $media): array {
        $media['slots'][] = ['slot' => 'profile', 'kind' => 'document', 'file' => 'media/profile.pdf'];

        return $media;
    });
    ContentPacks::item($folder, 'pages.json', 'page:/gioi-thieu', function (array $page): array {
        $page['body']['vi'][] = ['type' => 'cta', 'props' => [
            'heading' => 'Hồ sơ năng lực',
            'button_label' => ['text' => 'Tải hồ sơ', 'type_and_size_of' => 'profile'],
            'button_url_do' => ['k' => 'file', 'file' => ['media' => 'profile']],
        ]];

        return $page;
    });

    return $pdf;
}

/** The props of the about page's last block, as stored. */
function aboutLastBlock(int $siteId): array
{
    return ContentPacks::in($siteId, function (): array {
        $entry = Entry::query()->whereKey(SiteRoute::query()->where('path', '/gioi-thieu')->value('entry_id'))->firstOrFail();
        $blocks = $entry->translationFor('vi')?->body['blocks'] ?? [];

        return end($blocks)['props'] ?? [];
    });
}

it('gives a page button the uploaded document and its label the file\'s type and size', function (): void {
    profileButton($this->folder);
    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);

    $profile = ContentPacks::in($this->siteId, fn (): Media => Media::query()->where('original_filename', 'profile.pdf')->firstOrFail());
    $key = $profile->storage_key;
    expect(aboutLastBlock($this->siteId))->toMatchArray([
        'button_label' => 'Tải hồ sơ (PDF · 1 KB)',
        'button_url_do' => ['k' => 'file', 'media' => $profile->ulid],   // by its library row, never its address
    ]);

    $html = $this->get('http://'.ContentPacks::HOST.'/gioi-thieu')->assertOk()->getContent();
    expect($html)->toMatch('#<a [^>]*href="[^"]*'.preg_quote((string) $key, '#').'"[^>]*download[^>]*>.*?Tải hồ sơ \(PDF · 1 KB\)#s');
});

it('leaves the download button out, with a warning, while its document is not uploaded', function (): void {
    profileButton($this->folder);
    [$exit, $plan] = ContentPacks::run();
    expect($exit)->toBe(0, $plan)
        ->and($plan)->toContain("page:/gioi-thieu: document slot 'profile' is not uploaded yet (run with --media first); the download button is left out.");

    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)
        ->and(aboutLastBlock($this->siteId))->toMatchArray(['button_label' => 'Tải hồ sơ'])->not->toHaveKey('button_url_do');
});

it('finds a legacy_key\'s file by the old key its row records, never by its file name alone', function (string $field): void {
    profileButton($this->folder);
    $legacy = 'an-vinh/tai-lieu/ho-so-ab12cd.pdf';
    $moved = siteCode($this->siteId).'/ho-so-ab12cdef.pdf';
    ContentPacks::in($this->siteId, function () use ($legacy, $moved, $field): void {
        // Same file name under the code, but it never held the legacy key: not the slot's file.
        Media::query()->create([
            'collection' => 'library', 'slug' => 'ho-so', 'hash' => hash('sha256', 'other'),
            'storage_key' => siteCode($this->siteId).'/ho-so-ab12cd.pdf', 'mime' => 'application/pdf', 'size' => 1024,
        ]);
        Media::query()->create([
            'collection' => 'library', 'slug' => 'ho-so', 'hash' => hash('sha256', 'ho-so'),
            'storage_key' => $moved, 'mime' => 'application/pdf', 'size' => 2048, 'meta' => [$field => $legacy],
        ]);
    });
    ContentPacks::edit($this->folder, 'media.json', function (array $media) use ($legacy): array {
        $media['slots'] = array_map(fn (array $slot): array => $slot['slot'] === 'profile'
            ? ['slot' => 'profile', 'kind' => 'document', 'legacy_key' => $legacy]
            : $slot, $media['slots']);

        return $media;
    });

    [$exit, $output] = ContentPacks::load();
    $ulid = ContentPacks::in($this->siteId, fn () => Media::query()->where('storage_key', $moved)->value('ulid'));
    expect($exit)->toBe(0, $output)
        ->and(aboutLastBlock($this->siteId))->toMatchArray(['button_url_do' => ['k' => 'file', 'media' => $ulid]]);
})->with([
    'moved by media:rekey-site' => 'moved_from',
    'copied by a seeder' => 'seed_source',
]);

it('leaves the download button out when its document slot names an existing image', function (): void {
    profileButton($this->folder);
    $image = ContentPacks::in($this->siteId, fn (): Media => StorefrontCards::media('brochure'));
    ContentPacks::edit($this->folder, 'media.json', function (array $media) use ($image): array {
        $media['slots'] = array_map(fn (array $slot): array => $slot['slot'] === 'profile'
            ? ['slot' => 'profile', 'kind' => 'document', 'legacy_key' => $image->storage_key]
            : $slot, $media['slots']);

        return $media;
    });

    [$exit, $plan] = ContentPacks::run();
    expect($exit)->toBe(0, $plan)
        ->and($plan)->toContain("page:/gioi-thieu: document slot 'profile' names a file that is not a document; the download button is left out.");

    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)
        ->and(aboutLastBlock($this->siteId))->toMatchArray(['button_label' => 'Tải hồ sơ'])->not->toHaveKey('button_url_do');
});

it('plans a download button stored by its row as unchanged on the next run, and a member\'s other file as their edit', function (): void {
    profileButton($this->folder);
    mediaLoad();
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    $profile = ContentPacks::in($this->siteId, fn (): Media => Media::query()->where('original_filename', 'profile.pdf')->firstOrFail());
    expect(ContentPacks::in($this->siteId, fn (): bool => Mediable::query()->where('media_id', $profile->id)->where('mediable_type', 'entry')->exists()))->toBeTrue();

    [, $again] = ContentPacks::run();
    expect(ContentPacks::verdict($again, 'page:/gioi-thieu'))->toBe('unchanged');
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)->and($output)->toContain('0 items written');

    // a member points the button at another document of the library: their edit, never undone by the pack
    $code = siteCode($this->siteId);
    ContentPacks::in($this->siteId, function () use ($code): void {
        $other = Media::query()->create([
            'collection' => 'library', 'slug' => 'bang-gia', 'hash' => hash('sha256', 'bang-gia'),
            'storage_key' => $code.'/bang-gia-0123abcd.pdf', 'mime' => 'application/pdf', 'size' => 1024,
        ]);
        $translation = EntryTranslation::query()->where('entry_id', SiteRoute::query()->where('path', '/gioi-thieu')->value('entry_id'))->where('locale', 'vi')->firstOrFail();
        $body = $translation->body;
        $last = array_key_last($body['blocks']);
        $body['blocks'][$last]['props']['button_url_do'] = ['k' => 'file', 'media' => $other->ulid];
        $translation->update(['body' => $body]);
    });
    [, $edited] = ContentPacks::run();
    expect(ContentPacks::verdict($edited, 'page:/gioi-thieu'))->toBe('skip:edited');
});

it('writes the download button again when its document left the library for good, never reading it as a member\'s edit', function (): void {
    profileButton($this->folder);
    mediaLoad();
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    $old = ContentPacks::in($this->siteId, fn (): Media => Media::query()->where('original_filename', 'profile.pdf')->firstOrFail());

    // the document is purged from the library (no row holds its ulid any more), then uploaded again
    DB::connection('pgsql_admin')->table('media')->where('id', $old->id)->delete();
    [$exit, $output] = mediaLoad();
    expect($exit)->toBe(0, $output);
    $new = ContentPacks::in($this->siteId, fn (): Media => Media::query()->where('original_filename', 'profile.pdf')->firstOrFail());
    expect($new->ulid)->not->toBe($old->ulid);

    [, $plan] = ContentPacks::run();
    expect(ContentPacks::verdict($plan, 'page:/gioi-thieu'))->toBe('update', $plan);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)
        ->and(aboutLastBlock($this->siteId))->toMatchArray(['button_url_do' => ['k' => 'file', 'media' => $new->ulid]]);

    [, $settled] = ContentPacks::run();
    expect(ContentPacks::verdict($settled, 'page:/gioi-thieu'))->toBe('unchanged');
});

it('locks the files a load writes together with the files of the published documents, in one ordered read', function (): void {
    ContentPacks::item($this->folder, 'posts.json', 'post:giai-thuong-mau', fn (array $item): array => ['image' => ['media' => 'header']] + $item);
    mediaLoad();
    ContentPacks::in($this->siteId, function (): void {
        // only a website with the library asks for the files of its published documents
        ContentSection::query()->create(['key' => DocumentLibrary::KEY, 'label' => 'Thư viện tài liệu', 'entry_type' => 'post', 'sort_order' => 90]);
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subDay()]);
        $file = Media::query()->create(['collection' => 'library', 'slug' => 'catalogue', 'hash' => hash('sha256', 'catalogue'), 'disk' => 'r2',
            'storage_key' => "s{$this->siteId}/library/catalogue-abcdef123456.pdf", 'original_filename' => 'catalogue.pdf', 'mime' => 'application/pdf', 'size' => 1024]);
        Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'entry', 'mediable_id' => $post->id, 'site_id' => $this->siteId, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => 0]);
    });
    [$exit, $output] = ContentPacks::run();
    expect($exit)->toBe(0, $output);
    $locks = [];
    DB::listen(static function (QueryExecuted $query) use (&$locks): void {
        if (str_contains($query->sql, 'from "media"') && str_ends_with($query->sql, 'for key share')) {
            $locks[] = $query->sql;
        }
    });

    [$exit, $output] = ContentPacks::run(options: ['--apply' => true, '--plan' => ContentPacks::fingerprint($output)]);

    expect($exit)->toBe(0, $output)
        ->and($locks[0])->toEndWith('order by "id" asc for key share')
        ->and(preg_match('/"id" in \(([\d, ]+)\)/', $locks[0], $named))->toBe(1);
    $keys = [packMedia($this->siteId)['header.png'], "s{$this->siteId}/library/catalogue-abcdef123456.pdf"];
    $files = ContentPacks::in($this->siteId, fn (): array => Media::query()->whereIn('storage_key', $keys)->pluck('id')->all());
    $locked = array_map(intval(...), explode(', ', $named[1]));
    $sorted = $locked;
    sort($sorted);
    expect($files)->toHaveCount(2)
        ->and(array_diff($files, $locked))->toBe([])
        ->and($locked)->toBe($sorted);
});

it('reads every file a load writes in one locked query, whatever the number of items naming them', function (): void {
    profileButton($this->folder);
    ContentPacks::in($this->siteId, fn () => StorefrontCards::media('product-a'));
    ContentPacks::item($this->folder, 'posts.json', 'post:giai-thuong-mau', fn (array $item): array => ['image' => ['media' => 'header']] + $item);
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => ['cover' => ['media' => 'header']] + $item);
    mediaLoad();
    [$exit, $output] = ContentPacks::run();
    expect($exit)->toBe(0, $output);

    // every read of the library the writers make themselves to turn the pack's keys into rows (the
    // loader, and the cover helper it once called per post); the usage bookkeeping the saves trigger
    // (cover, gallery and block usage) reads by the rows already chosen and is not counted
    $lookups = [];
    DB::listen(function (QueryExecuted $query) use (&$lookups): void {
        if (! str_contains(strtolower($query->sql), 'from "media"')) {
            return;
        }
        $frames = array_values(array_filter(
            array_map(fn (array $frame): string => (string) ($frame['file'] ?? ''), debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)),
            // the connection class every statement passes is not who asked
            fn (string $file): bool => str_contains($file, '/app/Modules/') && ! str_contains($file, '/Tenancy/Database/'),
        ));
        $writer = $frames !== [] && in_array(basename($frames[0]), ['Applier.php', 'EntryCover.php'], true);
        if ($writer && array_filter($frames, fn (string $file): bool => str_ends_with($file, '/ContentPack/Applier.php')) !== []) {
            $lookups[] = $query->sql;
        }
    });
    [$exit, $output] = ContentPacks::run(options: ['--apply' => true, '--plan' => ContentPacks::fingerprint($output)]);
    expect($exit)->toBe(0, $output)
        ->and($lookups)->toHaveCount(1)
        ->and(strtolower($lookups[0]))->toContain('for key share');

    ContentPacks::in($this->siteId, function (): void {
        $header = Media::query()->where('original_filename', 'header.png')->value('id');
        $post = Entry::query()->whereKey(EntryTranslation::query()->where('slug', 'giai-thuong-mau')->value('entry_id'))->firstOrFail();
        expect($post->cover_media_id)->toBe($header)->and($post->meta)->not->toHaveKey('image_url');
    });
});
