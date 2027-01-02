<?php

declare(strict_types=1);

use App\Modules\Admin\Jobs\MakeSiteExport;
use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\SiteExport\SiteExportContent;
use App\Modules\Admin\Support\SiteExport\SiteExportData;
use App\Modules\Admin\Support\SiteExport\SiteExportFile;
use App\Modules\Admin\Support\SiteExport\SiteExportLabels;
use App\Modules\Admin\Support\SiteExport\SiteExportLimits;
use App\Modules\Admin\Support\SiteExport\SiteExportSignature;
use App\Modules\Admin\Support\SiteExport\SiteExportStopped;
use App\Modules\Admin\Support\SiteExport\SiteExportStorage;
use App\Modules\Admin\Support\SiteExport\StartSiteExport;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * The folder `data` of an archive, which a machine reads: one line for each page, post, product, category, shared
 * block, file and menu, named by its public ulid in every place, its texts included; nothing internal in any value;
 * a manifest that tells a changed list, and a seal that tells a changed manifest; and the same cost and limits as
 * the rest of the export.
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
    $this->folder = storage_path('framework/testing/site-export-data-'.Str::random(8));
    File::ensureDirectoryExists($this->folder);
    sedLimits($this->folder);
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

/** @param  array<string, int>  $with */
function sedLimits(string $folder, array $with = []): SiteExportLimits
{
    return app()->instance(SiteExportLimits::class, new SiteExportLimits(...['freeBytes' => 0, 'folder' => $folder, ...$with]));
}

/** A number no other value of an export can be by chance: each row made here takes one as its id. */
function sedId(): int
{
    static $id = 770_000_000;

    return ++$id;
}

/**
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function sedIn(Closure $work, int $site = 1): mixed
{
    return app(Tenancy::class)->enter($site, $work);
}

/** The second language of website A. */
function sedEnglish(): void
{
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
}

/** @param  array<string, mixed>  $with */
function sedMedia(string $name, array $with = [], int $site = 1, int $bytes = 10): Media
{
    $key = ($site === 1 ? 'aaaaaa' : 'bbbbbb').'/library/'.$name;
    Storage::disk(MediaKey::disk())->put($key, str_repeat('p', $bytes));

    return sedIn(fn (): Media => Media::query()->create([
        'id' => sedId(), 'collection' => 'library', 'slug' => Str::beforeLast($name, '.'), 'hash' => hash('sha256', $key), 'storage_key' => $key, 'disk' => MediaKey::disk(),
        'original_filename' => $name, 'mime' => 'image/png', 'size' => $bytes, 'width' => 800, 'height' => 600, ...$with,
    ]), $site);
}

/**
 * @param  array<string, mixed>  $attrs
 * @param  array<string, array<string, mixed>>  $versions  by language
 */
function sedEntry(array $attrs, array $versions = ['vi' => []], int $site = 1): Entry
{
    return sedIn(function () use ($attrs, $versions): Entry {
        $entry = Entry::query()->create(['id' => sedId(), 'type' => 'post', 'status' => 'published', ...$attrs]);
        foreach ($versions as $locale => $version) {
            $entry->translations()->create(['id' => sedId(), 'locale' => $locale, 'title' => 'Bài', 'slug' => 'bai-'.Str::lower(Str::random(8)), 'status' => 'published', 'body' => sedBody([]), ...$version]);
            if (isset($version['body'])) {
                sedStored('entry_translations', ['entry_id' => $entry->id, 'locale' => $locale], ['body' => json_encode($version['body'], JSON_THROW_ON_ERROR)]);
            }
        }

        return $entry;
    }, $site);
}

/**
 * Put $values in a row as an older version may have left them: a model would clean them first.
 *
 * @param  array<string, mixed>  $row
 * @param  array<string, string>  $values
 */
function sedStored(string $table, array $row, array $values): void
{
    expect(DB::table($table)->where($row)->update($values))->toBe(1);
}

/** @param  list<array<string, mixed>>  $blocks @return array{blocks: list<array<string, mixed>>} */
function sedBody(array $blocks): array
{
    return ['blocks' => $blocks];
}

/** @param  array<string, mixed>  $with */
function sedTerm(string $name, array $with = [], int $site = 1): Taxonomy
{
    return sedIn(function () use ($name, $with): Taxonomy {
        $term = Taxonomy::query()->create(['id' => sedId(), 'vocabulary' => 'post_cat', ...$with]);
        $term->translations()->create(['id' => sedId(), 'locale' => 'vi', 'name' => $name, 'slug' => Str::slug($name)]);

        return $term;
    }, $site);
}

/** @return array<string, string> path in the ZIP at $path => its bytes */
function sedRead(string $path): array
{
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue();
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $out[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();

    return $out;
}

/** @return array<string, string> the export of a website's content */
function sedExport(int $site = 1, string $format = SiteExport::ARCHIVE): array
{
    $file = new SiteExportFile((string) Str::ulid(), app(SiteExportLimits::class));
    try {
        app(SiteExportContent::class)->write($site, $format, 'vi', $file);

        return sedRead($file->pack());
    } finally {
        $file->remove();
    }
}

/** What is in $value with the keys of every object in one order: a stored body keeps none. */
function sedSorted(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(sedSorted(...), $value);
}

/** @param  array<string, string>  $zip @return list<array<string, mixed>> the lines of one list */
function sedLines(array $zip, string $list, string $folder = 'data'): array
{
    $text = $zip["{$folder}/{$list}.ndjson"];
    expect($text === '' || str_ends_with($text, "\n"))->toBeTrue();

    return array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $text === '' ? [] : explode("\n", substr($text, 0, -1)));
}

/** The one language version a list of one item holds. @param  array<string, string>  $zip */
function sedBlocks(array $zip, string $list = 'entries'): array
{
    return sedSorted(sedLines($zip, $list)[0]['versions']['vi']['body']['blocks']);
}

/** Ask for an export as a member who may, and hand back the run queued. */
function sedPress(string $scope): MakeSiteExport
{
    $user = User::factory()->create();
    sedIn(fn () => grantRole($user, 'sed-'.$scope, ['settings.manage', 'entries.view', 'entries.edit.any', 'catalog.view', 'media.view']));
    app(TeamContext::class)->forget();
    expect(sedIn(fn (): bool => app(StartSiteExport::class)->start($user->fresh(), SiteExport::ARCHIVE, null, $scope)))->toBeTrue();

    return sedNext();
}

/** The newest run queued. */
function sedNext(): MakeSiteExport
{
    return Queue::pushed(MakeSiteExport::class)->last();
}

function sedRun(MakeSiteExport $job): SiteExport
{
    app()->forgetScopedInstances();   // as the worker does before each job
    app()->call([$job, 'handle']);

    return sedIn(fn (): SiteExport => SiteExport::query()->orderByDesc('id')->firstOrFail());
}

/** @return array<string, string> file $file of this export */
function sedPart(SiteExport $export, int $file = 1): array
{
    return sedRead(Storage::disk('exports')->path(SiteExportStorage::ofFile((string) $export->storage_key, $file)));
}

it('writes every kind of row by its public name, in each language', function (): void {
    sedEnglish();
    $author = User::factory()->create(['id' => sedId(), 'name' => 'Nguyễn Tác Giả']);
    [$cover, $share, $second, $mark] = [sedMedia('bia.png', ['alt' => ['vi' => 'Ảnh bìa', 'en' => 'Cover'], 'title' => ['vi' => 'Nhan đề']]), sedMedia('chia-se.png'), sedMedia('hang-hai.png'), sedMedia('muc.png')];
    $menu = sedIn(fn (): Menu => Menu::query()->create(['id' => sedId(), 'handle' => 'menu-chinh', 'name' => 'Tên trong nhà']));
    sedIn(fn (): Menu => Menu::query()->create(['id' => sedId(), 'handle' => 'khong-ai-nhac', 'name' => 'X']));
    $term = sedTerm('Tin tức', ['position' => 3, 'cover_media_id' => $mark->id, 'list_template' => 'luoi', 'detail_template' => 'rong']);
    sedIn(fn () => $term->translations()->create(['locale' => 'en', 'name' => 'News', 'slug' => 'news', 'description' => 'All', 'card_label' => 'Read', 'seo_title' => 'N', 'seo_description' => 'D']));
    $group = sedTerm('Máy', ['vocabulary' => 'product_cat']);
    $home = sedEntry(['type' => 'page', 'page_kind' => 'about', 'position' => 4, 'template_override' => 'rong', 'published_at' => '2026-05-01 00:00:00+00', 'expires_at' => '2027-05-01 00:00:00+00'], [
        'vi' => ['title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'body' => sedBody([['id' => 'bk1', 'type' => 'hero_slider', 'props' => ['cat_from' => 'menu', 'cat_menu' => $menu->ulid]]])],
    ]);
    $post = sedEntry(['status' => 'draft', 'parent_id' => null, 'author_id' => $author->id, 'cover_media_id' => $cover->id, 'meta' => [
        'display_date' => '2026-04-30', 'badge' => ['vi' => 'Gấp'], 'facts' => [['text' => ['vi' => 'Hà Nội'], 'tone' => 'accent']], 'frame' => ['head' => 'mini'],
    ]], [
        'vi' => ['title' => 'Bài «một»', 'slug' => 'bai-mot', 'excerpt' => 'Tóm', 'author_name' => 'Ban biên tập', 'seo_title' => 'ST', 'seo_description' => 'SD', 'focus_keyword' => 'máy tiện', 'cover_alt' => 'Ảnh của bài', 'og_image_id' => $share->id, 'body' => sedBody([['id' => 'bk2', 'type' => 'richtext_html', 'props' => ['html' => '<p>Chữ / tiếng Việt</p>']]])],
        'en' => ['title' => 'Post one', 'slug' => 'post-one', 'status' => 'draft'],
    ]);
    $child = sedEntry(['type' => 'page', 'parent_id' => $home->id], ['vi' => ['title' => 'Con', 'slug' => 'con']]);
    $product = sedIn(function () use ($post, $term, $group, $cover, $second): Product {
        DB::table('entry_taxonomies')->insert(['site_id' => 1, 'entry_id' => $post->id, 'taxonomy_id' => $term->id, 'position' => 2]);
        $product = Product::query()->create(['id' => sedId(), 'status' => 'published', 'sku' => 'M-01', 'price' => 120000, 'sale_price' => 99000, 'sale_starts_at' => '2026-12-01 00:00:00+00', 'sale_ends_at' => null,
            'stock' => 7, 'is_featured' => true, 'published_at' => '2026-06-01 00:00:00+00', 'meta' => ['videos' => [['yt' => 'abcdefghijk', 'title' => 'Chạy thử']]]]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy tiện', 'slug' => 'may-tien', 'summary' => 'Ngắn']);
        sedStored('product_translations', ['product_id' => $product->id], ['description' => '<p>Dài</p><img data-media-id="'.$second->id.'" alt="">']);
        $product->translations()->create(['locale' => 'en', 'name' => 'Lathe', 'slug' => 'lathe']);
        DB::table('product_taxonomies')->insert(['site_id' => 1, 'product_id' => $product->id, 'taxonomy_id' => $group->id, 'position' => 0]);
        foreach ([$second, $cover] as $n => $media) {
            DB::table('product_images')->insert(['site_id' => 1, 'product_id' => $product->id, 'media_id' => $media->id, 'position' => $n, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $product;
    });
    $shared = sedIn(function (): ContentBlock {
        $block = ContentBlock::query()->create(['id' => sedId(), 'key' => 'lien-he', 'name' => 'Khối liên hệ', 'region' => 'inline', 'status' => 'published']);
        $block->translations()->create(['locale' => 'vi', 'body' => sedBody([['type' => 'richtext_html', 'props' => ['html' => '<p>Gọi</p>']]])]);

        return $block;
    });

    $zip = sedExport();
    $file = fn (Media $media): array => [
        'ulid' => $media->ulid, 'sha256' => $media->hash, 'collection' => 'library', 'name' => $media->original_filename, 'mime' => 'image/png', 'bytes' => 10,
        'alt' => $media->alt ?? [], 'title' => $media->title ?? [], 'address' => app(MediaUrlResolver::class)->fileUrl($media->storage_key), 'trashed' => false, 'path' => null,
    ];
    $entries = array_column(sedLines($zip, 'entries'), null, 'ulid');

    expect(sedSorted(sedLines($zip, 'media')))->toBe(sedSorted(array_map($file, [$cover, $share, $second, $mark])))
        ->and(sedLines($zip, 'menus'))->toBe([['ulid' => $menu->ulid, 'handle' => 'menu-chinh']])
        ->and(sedLines($zip, 'categories'))->toBe([
            ['ulid' => $term->ulid, 'vocabulary' => 'post_cat', 'parent' => null, 'position' => 3, 'cover' => $mark->ulid, 'list_template' => 'luoi', 'detail_template' => 'rong', 'layout_blocks' => [], 'versions' => [
                'en' => ['name' => 'News', 'slug' => 'news', 'description' => 'All', 'card_label' => 'Read', 'seo_title' => 'N', 'seo_description' => 'D'],
                'vi' => ['name' => 'Tin tức', 'slug' => 'tin-tuc', 'description' => null, 'card_label' => null, 'seo_title' => null, 'seo_description' => null],
            ]],
            ['ulid' => $group->ulid, 'vocabulary' => 'product_cat', 'parent' => null, 'position' => 0, 'cover' => null, 'list_template' => null, 'detail_template' => null, 'layout_blocks' => [], 'versions' => [
                'vi' => ['name' => 'Máy', 'slug' => 'may', 'description' => null, 'card_label' => null, 'seo_title' => null, 'seo_description' => null],
            ]],
        ])
        ->and(sedLines($zip, 'blocks'))->toBe([['ulid' => $shared->ulid, 'key' => 'lien-he', 'name' => 'Khối liên hệ', 'region' => 'inline', 'status' => 'published', 'versions' => [
            'vi' => ['body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Gọi</p>']]]]],
        ]]])
        ->and(sedLines($zip, 'products'))->toBe([[
            'ulid' => $product->ulid, 'status' => 'published', 'published_at' => '2026-06-01T00:00:00Z', 'expires_at' => null, 'sku' => 'M-01', 'price' => 120000, 'sale_price' => 99000,
            'sale_starts_at' => '2026-12-01T00:00:00Z', 'sale_ends_at' => null, 'stock' => 7, 'is_featured' => true, 'is_bestseller' => false, 'gallery' => [$second->ulid, $cover->ulid],
            'terms' => [['ulid' => $group->ulid, 'position' => 0]], 'videos' => [['yt' => 'abcdefghijk', 'title' => 'Chạy thử']], 'versions' => [
                'en' => ['name' => 'Lathe', 'slug' => 'lathe', 'summary' => null, 'description' => null, 'seo_title' => null, 'seo_description' => null],
                'vi' => ['name' => 'Máy tiện', 'slug' => 'may-tien', 'summary' => 'Ngắn', 'description' => '<p>Dài</p><img alt="">', 'seo_title' => null, 'seo_description' => null],
            ],
        ]])
        ->and($entries)->toHaveCount(3)
        ->and($entries[$home->ulid])->toBe([
            'ulid' => $home->ulid, 'type' => 'page', 'page_kind' => 'about', 'parent' => null, 'status' => 'published', 'published_at' => '2026-05-01T00:00:00Z', 'expires_at' => '2027-05-01T00:00:00Z',
            'position' => 4, 'template' => 'rong', 'cover' => null, 'old_cover' => null, 'author' => null, 'terms' => [], 'meta' => [], 'document' => null, 'versions' => ['vi' => [
                'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'excerpt' => null, 'status' => 'published', 'author_name' => null, 'seo_title' => null, 'seo_description' => null, 'focus_keyword' => null, 'cover_alt' => null, 'og_image' => null,
                'body' => ['blocks' => [['type' => 'hero_slider', 'id' => 'bk1', 'props' => ['cat_from' => 'menu', 'cat_menu' => $menu->ulid]]]],
            ]],
        ])
        ->and($entries[$child->ulid]['parent'])->toBe($home->ulid)
        ->and(sedSorted($entries[$post->ulid]))->toBe(sedSorted([
            'ulid' => $post->ulid, 'type' => 'post', 'page_kind' => null, 'parent' => null, 'status' => 'draft', 'published_at' => null, 'expires_at' => null, 'position' => 0, 'template' => null,
            'cover' => $cover->ulid, 'old_cover' => null, 'author' => 'Nguyễn Tác Giả', 'terms' => [['ulid' => $term->ulid, 'position' => 2]],
            'meta' => ['frame' => ['head' => 'mini'], 'display_date' => '2026-04-30', 'facts' => [['text' => ['vi' => 'Hà Nội'], 'tone' => 'accent']], 'badge' => ['vi' => 'Gấp']],
            'document' => null, 'versions' => [
                'en' => ['title' => 'Post one', 'slug' => 'post-one', 'excerpt' => null, 'status' => 'draft', 'author_name' => null, 'seo_title' => null, 'seo_description' => null, 'focus_keyword' => null, 'cover_alt' => null, 'og_image' => null, 'body' => ['blocks' => []]],
                'vi' => ['title' => 'Bài «một»', 'slug' => 'bai-mot', 'excerpt' => 'Tóm', 'status' => 'published', 'author_name' => 'Ban biên tập', 'seo_title' => 'ST', 'seo_description' => 'SD', 'focus_keyword' => 'máy tiện', 'cover_alt' => 'Ảnh của bài', 'og_image' => $share->ulid,
                    'body' => ['blocks' => [['type' => 'richtext_html', 'id' => 'bk2', 'props' => ['html' => '<p>Chữ / tiếng Việt</p>']]]]],
            ],
        ]))
        ->and($zip['data/entries.ndjson'])->toContain('<p>Chữ / tiếng Việt</p>')   // as it is, not escaped
        ->and($zip['DOC-TRUOC.txt'])->toContain('Thư mục data dùng để nhập lại nội dung vào website. Xin đừng sửa các tệp trong đó.');
});

it('names every file in a text by its ulid, and keeps all else as it is stored', function (): void {
    [$photo, $back, $video, $inText, $trashed, $download] = array_map(sedMedia(...), ['anh.png', 'nen.png', 'phim.mp4', 'trong-chu.png', 'da-bo.png', 'tai-ve.pdf']);
    $other = sedMedia('cua-nguoi-khac.png', [], 2);
    sedIn(fn () => $trashed->delete());
    $missing = sedId();
    $hero = ['heading' => 'Chào', 'image_url' => $photo->id, 'bg_video' => $video->id, 'bg' => 'image', 'bg_image' => $back->id, 'cta_label' => 'Xem', 'cta_url' => '#part-bk3', 'cta2_label' => 'Tải', 'cta2_url_do' => ['k' => 'file', 'media' => $download->ulid]];
    $named = [...$hero, 'image_url' => $photo->ulid, 'bg_video' => $video->ulid, 'bg_image' => $back->ulid];
    sedEntry(['type' => 'page'], ['vi' => ['body' => sedBody([
        ['id' => 'bk1', 'type' => 'hero', 'src' => 'mau-1', 'props' => $hero],
        ['id' => 'bk2', 'type' => 'hero', 'disabled' => true, 'props' => $hero],
        ['id' => 'bk3', 'type' => 'gallery', 'props' => ['images' => array_map(fn (mixed $image): array => ['image' => $image, 'caption' => 'C'], [
            $photo->id, $trashed->id, $missing, $other->id, 'https://anh.example/cu.png', 'http://anh.example/cu.png', 'aaaaaa/library/anh.png', (string) $photo->id,
        ])]],
        ['id' => 'bk4', 'type' => 'richtext_html', 'props' => ['html' => '<p>1</p><img alt="a &gt; b" data-media-id="'.$inText->id.'" data-size="full" /><p>2</p><img data-media-id="'.$missing.'" alt="mất" /><img data-media-id="'.$other->id.'" alt="" /><img src="https://anh.example/x.png"><p>3</p>']],
        ['id' => 'bk5', 'type' => 'khong_ai_biet', 'src' => 'mau-2', 'disabled' => true, 'props' => ['image' => $photo->id, 'text' => 'Chữ của khối lạ']],
    ])]]);

    $zip = sedExport();

    expect(sedBlocks($zip))->toBe(sedSorted([
        ['type' => 'hero', 'id' => 'bk1', 'src' => 'mau-1', 'props' => $named],
        ['type' => 'hero', 'id' => 'bk2', 'disabled' => true, 'props' => $named],
        ['type' => 'gallery', 'id' => 'bk3', 'props' => ['images' => array_map(fn (?string $image): array => ['image' => $image, 'caption' => 'C'], [
            $photo->ulid, $trashed->ulid, null, null, 'https://anh.example/cu.png', null, null, null,
        ])]],
        ['type' => 'richtext_html', 'id' => 'bk4', 'props' => ['html' => '<p>1</p><img data-media-id="'.$inText->ulid.'" alt="a &gt; b" data-size="full" /><p>2</p><img src="https://anh.example/x.png"><p>3</p>']],
        ['type' => 'khong_ai_biet', 'id' => 'bk5', 'src' => 'mau-2', 'disabled' => true, 'unread' => true],
    ]))
        ->and($zip['data/entries.ndjson'])->not->toContain('Chữ của khối lạ')
        ->and($zip['DOC-TRUOC.txt'])->toContain(__('site_export.file.readme_unread', [], 'vi'))
        // the file of a button and the one in the Trash are described too, another website's is not
        ->and(array_column(sedLines($zip, 'media'), 'trashed', 'ulid'))->toBe([
            $photo->ulid => false, $back->ulid => false, $video->ulid => false, $inText->ulid => false, $trashed->ulid => true, $download->ulid => false,
        ]);
});

it('treats the blocks of a shared block and of a category\'s own slots the same way', function (): void {
    [$one, $two, $three] = [sedMedia('mot.png'), sedMedia('hai.png'), sedMedia('ba.png')];
    sedIn(fn () => ContentBlock::query()->create(['key' => 'k', 'name' => 'K', 'region' => 'inline', 'status' => 'draft'])
        ->translations()->create(['locale' => 'vi', 'body' => sedBody([['type' => 'about', 'props' => ['image_url' => $one->id]]])]));
    sedTerm('Mục', ['meta' => ['rieng' => 'BI-MAT', 'layout_blocks' => [
        'before_list' => ['vi' => ['blocks' => [['id' => 'bk1', 'type' => 'about', 'disabled' => true, 'props' => ['image_url' => $two->id, 'html' => '<img data-media-id="'.$three->id.'">']]]]],
        'after_list' => 'none',
        'khong_co_cho_nay' => ['vi' => ['blocks' => []]],
    ]]]);

    $zip = sedExport();
    $term = sedLines($zip, 'categories')[0];

    expect(sedBlocks($zip, 'blocks'))->toBe([['props' => ['image_url' => $one->ulid], 'type' => 'about']])
        ->and(sedSorted($term['layout_blocks']))->toBe(sedSorted([
            'before_list' => ['vi' => ['blocks' => [['id' => 'bk1', 'type' => 'about', 'disabled' => true, 'props' => ['image_url' => $two->ulid, 'html' => '<img data-media-id="'.$three->ulid.'">']]]]],
            'after_list' => 'none',
        ]))
        ->and(array_column(sedLines($zip, 'media'), 'ulid'))->toBe([$one->ulid, $two->ulid, $three->ulid]);
});

it('says in the read-me that a block of a category\'s own slots could not be read', function (): void {
    sedTerm('Mục', ['meta' => ['layout_blocks' => ['before_list' => ['vi' => ['blocks' => [['type' => 'khong_ai_biet', 'props' => []]]]]]]]);

    expect(sedExport()['DOC-TRUOC.txt'])->toContain(__('site_export.file.readme_unread', [], 'vi'));
});

it('keeps an older cover that is a drawn sign or an outside address, and no other', function (string $stored, bool $kept): void {
    sedEntry(['meta' => ['image_url' => str_replace('{kho}', app(MediaUrlResolver::class)->fileUrl('aaaaaa/library/x.png'), $stored)]]);

    expect(sedLines(sedExport(), 'entries')[0]['old_cover'])->toBe($kept ? $stored : null);
})->with([
    'a drawn sign' => ['icon:wrench', true],
    'an outside address' => ['https://anh.example/bia.png', true],
    'not https' => ['http://anh.example/bia.png', false],
    'an address of the store' => ['{kho}', false],
    'a place in the store' => ['aaaaaa/library/x.png', false],
    'a script' => ['javascript:alert(1)//', false],
]);

it('writes a category after the one it lies under, whichever was made first', function (): void {
    $leaf = sedTerm('Lá');
    $branch = sedTerm('Cành');
    $root = sedTerm('Gốc');
    sedIn(function () use ($leaf, $branch, $root): void {
        $leaf->update(['parent_id' => $branch->id]);
        $branch->update(['parent_id' => $root->id]);
    });

    expect(array_column(sedLines(sedExport(), 'categories'), 'parent', 'ulid'))->toBe([$root->ulid => null, $branch->ulid => $root->ulid, $leaf->ulid => $branch->ulid]);
});

it('keeps an official document\'s files in their order, with its facts', function (): void {
    [$first, $second, $unrelated] = [sedMedia('mot.pdf'), sedMedia('hai.pdf'), sedMedia('khac.pdf')];
    $entry = sedEntry([]);
    sedIn(function () use ($entry, $first, $second, $unrelated): void {
        foreach ([[$first, 2, 'document_file'], [$second, 1, 'document_file'], [$unrelated, 0, 'content']] as [$media, $order, $collection]) {
            DB::table('mediables')->insert(['site_id' => 1, 'media_id' => $media->id, 'mediable_type' => 'entry', 'mediable_id' => $entry->id, 'collection' => $collection, 'sort_order' => $order, 'created_at' => now(), 'updated_at' => now()]);
        }
        LegalDocumentDetail::query()->create(['entry_id' => $entry->id, 'doc_number' => '12/QĐ', 'issued_on' => '2026-01-02', 'effective_on' => null, 'issuer' => 'Sở Công Thương', 'validity' => 'partial']);
    });

    $zip = sedExport();

    expect(sedLines($zip, 'entries')[0]['document'])->toBe([
        'files' => [$second->ulid, $first->ulid], 'doc_number' => '12/QĐ', 'issued_on' => '2026-01-02', 'effective_on' => null, 'issuer' => 'Sở Công Thương', 'validity' => 'partial',
    ])
        ->and(array_column(sedLines($zip, 'media'), 'ulid'))->toBe([$first->ulid, $second->ulid]);
});

it('never holds a row of another website, though this one names it', function (): void {
    $theirs = sedMedia('CUA-HAI.png', [], 2);
    $theirMenu = sedIn(fn (): Menu => Menu::query()->create(['handle' => 'CUA-HAI-menu', 'name' => 'B']), 2);
    sedTerm('CUA-HAI mục', [], 2);
    sedEntry([], ['vi' => ['title' => 'CUA-HAI bài']], 2);
    sedIn(function (): void {
        Product::query()->create(['status' => 'published'])->translations()->create(['locale' => 'vi', 'name' => 'CUA-HAI hàng', 'slug' => 'h']);
        ContentBlock::query()->create(['key' => 'k', 'name' => 'CUA-HAI khối', 'region' => 'inline', 'status' => 'published']);
    }, 2);
    sedEntry(['type' => 'page'], ['vi' => ['title' => 'CUA-MOT', 'body' => sedBody([
        ['type' => 'hero', 'props' => ['image_url' => $theirs->id, 'cta_url_do' => ['k' => 'file', 'media' => $theirs->ulid]]],
        ['type' => 'hero_slider', 'props' => ['cat_menu' => $theirMenu->ulid]],
        ['type' => 'richtext_html', 'props' => ['html' => '<a href="'.app(MediaUrlResolver::class)->fileUrl($theirs->storage_key).'">x</a>']],
    ])]]);

    $zip = sedExport();

    expect($zip['data/entries.ndjson'])->toContain('CUA-MOT')->not->toContain((string) $theirs->id);
    foreach (['media', 'menus', 'categories', 'products', 'blocks'] as $list) {
        expect(sedLines($zip, $list))->toBe([]);
    }
    expect(sedLines($zip, 'entries'))->toHaveCount(1)
        ->and(sedLines(sedExport(2), 'entries'))->toHaveCount(1);
});

it('holds nothing internal in any value of any line', function (): void {
    $people = [];
    foreach (['author' => 'TEN-TAC-GIA', 'worker' => 'BI-MAT-nguoi-lam'] as $key => $name) {
        $people[$key] = User::factory()->create(['id' => sedId(), 'name' => $name, 'email' => "bi-mat-{$key}@example.test"]);
    }
    [$author, $worker] = [$people['author']->id, $people['worker']->id];
    $media = sedMedia('anh.png', ['created_by' => $worker, 'title' => ['vi' => 'x'], 'meta' => ['previous_keys' => ['BI-MAT-khoa-cu'], 'exif' => ['gps' => 'BI-MAT-vi-tri']]]);
    $old = '<p>Chữ</p><img data-media-id="'.$media->id.'"><figure DATA-MEDIA-ID="'.$media->id.'">x</figure><img data-media-id='.sedId().'><p DATA-media-id='.$media->id.'>x</p data-media-id="'.$media->id.'">';
    $html = '<p>Chữ</p><img data-media-id="'.$media->id.'" alt="" /><p data-media-id="'.$media->id.'">x</p><img data-media-id="'.sedId().'" alt="" />';
    $open = ['BI-MAT-khoa-la' => 'BI-MAT-gia-tri', 'seed_source' => 'BI-MAT-nguon', 'layout_blocks' => ['after_list' => ['vi' => ['note' => 'BI-MAT-ghi', 'blocks' => [
        ['type' => 'about', 'note' => 'BI-MAT-khoi', 'props' => ['image_url' => $media->id, 'html' => $old]],
    ]]]]];
    $term = sedTerm('Mục', ['meta' => $open, 'cover_media_id' => $media->id, 'items_count' => 8_123_456]);
    $post = sedEntry(['author_id' => $author, 'assigned_to' => $worker, 'scheduled_by' => $worker, 'workflow_state' => 'BI-MAT-buoc', 'view_count' => 8_123_457, 'cover_media_id' => $media->id,
        'meta' => [...$open, 'display_date' => 'BI-MAT-ngay', 'badge' => ['vi' => ['BI-MAT-lop']], 'facts' => [['text' => ['vi' => 'Chữ'], 'tone' => 'BI-MAT-sac', 'note' => 'BI-MAT-o']]]],
        ['vi' => ['og_image_id' => $media->id, 'body' => ['note' => 'BI-MAT-than', ...sedBody([
            ['type' => 'richtext_html', 'note' => 'BI-MAT-khoi', 'props' => ['html' => $html, 'photo_cu' => $media->id, 'so_cu' => (string) $media->id, 'cho_cu' => $media->storage_key, 'sau' => ['trong' => ['id' => $media->id, 'html' => $html]]]],
            ['type' => 'hero', 'props' => ['image_url' => (string) $media->id, 'anchor_id' => $media->id, 'cta_url' => (float) $media->id, 'bg' => $media->id, 'cta_url_do' => ['k' => 'file', 'media' => $media->ulid, 'file' => $media->storage_key, 'id' => $media->id]]],
            ['type' => 'hero_slider', 'props' => ['cat_menu' => (string) $media->id]],
            ['type' => 'khong_ai_biet', 'props' => ['anh' => $media->id, 'html' => $html]],
        ])]]]);
    sedEntry(['type' => 'page', 'parent_id' => $post->id, 'deleted_at' => now()], ['vi' => ['title' => 'BI-MAT-thung-rac']]);
    sedIn(function () use ($post, $term, $media, $worker, $open, $html): void {
        $product = Product::query()->create(['id' => sedId(), 'status' => 'published', 'price' => 5, 'stock' => 6, 'meta' => [...$open, 'videos' => [['yt' => 'abcdefghijk', 'title' => 'V', 'by' => 'BI-MAT-phim']]]]);
        $product->translations()->create(['id' => sedId(), 'locale' => 'vi', 'name' => 'H', 'slug' => 'h']);
        sedStored('product_translations', ['product_id' => $product->id], ['description' => $html]);
        DB::table('entry_taxonomies')->insert(['site_id' => 1, 'entry_id' => $post->id, 'taxonomy_id' => $term->id, 'position' => 0]);
        DB::table('product_taxonomies')->insert(['site_id' => 1, 'product_id' => $product->id, 'taxonomy_id' => $term->id, 'position' => 0]);
        DB::table('product_images')->insert(['id' => sedId(), 'site_id' => 1, 'product_id' => $product->id, 'media_id' => $media->id, 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('entry_drafts')->insert(['id' => sedId(), 'site_id' => 1, 'entry_id' => $post->id, 'workflow_state' => 'BI-MAT-nhap', 'assigned_to' => $worker, 'content' => '{"locales":{"vi":{"title":"BI-MAT-nhap"}}}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('entry_revisions')->insert(['id' => sedId(), 'ulid' => (string) Str::ulid(), 'site_id' => 1, 'entry_id' => $post->id, 'locale' => 'vi', 'kind' => 'edit', 'snapshot' => '{"title":"BI-MAT-ban-cu"}', 'created_by' => $worker]);
        DB::table('redirects')->insert(['id' => sedId(), 'site_id' => 1, 'locale' => 'vi', 'from_path' => '/BI-MAT-cu', 'to_path' => '/BI-MAT-moi', 'entry_id' => $post->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('import_items')->insert(['id' => sedId(), 'ulid' => (string) Str::ulid(), 'site_id' => 1, 'item_kind' => 'post', 'locale' => 'vi', 'source_key' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'source_url' => 'https://BI-MAT-nguon.example/', 'status' => 'created', 'entry_id' => $post->id]);
        ContentBlock::query()->create(['id' => sedId(), 'key' => 'k', 'name' => 'K', 'region' => 'inline', 'status' => 'published'])
            ->translations()->create(['id' => sedId(), 'locale' => 'vi', 'body' => sedBody([['type' => 'about', 'props' => ['image_url' => $media->id]]])]);
    });
    $ids = [$author, $worker];
    foreach (['entries', 'entry_translations', 'media', 'taxonomies', 'taxonomy_translations', 'products', 'product_translations', 'product_images', 'content_blocks', 'content_block_translations', 'entry_drafts', 'entry_revisions', 'redirects', 'import_items'] as $table) {
        $rows = DB::connection('pgsql_admin')->table($table)->where('site_id', 1)->pluck('id')->all();
        expect($rows)->not->toBe([]);
        $ids = [...$ids, ...$rows];
    }

    $export = sedPress(SiteExport::SITE);
    $zip = sedPart(sedRun($export));
    $data = array_filter($zip, fn (string $name): bool => str_starts_with($name, 'data/'), ARRAY_FILTER_USE_KEY);
    $seen = 0;
    $walk = function (mixed $value, string $key) use (&$walk, &$seen, $ids, $media): void {
        if (is_array($value)) {
            foreach ($value as $name => $one) {
                expect((string) $name)->not->toMatch('/BI-MAT|site_id|\bid\b.*\d/i');
                $walk($one, is_string($name) ? $name : $key);
            }

            return;
        }
        $seen++;
        if (is_int($value) || is_float($value)) {
            expect($key)->toBeIn(['position', 'price', 'sale_price', 'stock', 'bytes'])->and($value)->not->toBeIn([...$ids, 8_123_456, 8_123_457]);
        } elseif (is_string($value)) {
            expect($value)->not->toMatch('/BI-MAT|@example\.test|workflow/i');
            expect(preg_match_all('/\d{9,}/', $value, $numbers) > 0 ? array_intersect($numbers[0], array_map(strval(...), $ids)) : [])->toBe([]);
            expect($key === 'address' || ! str_contains($value, $media->storage_key))->toBeTrue();
        }
    };
    foreach (['media', 'categories', 'blocks', 'products', 'entries'] as $list) {
        expect(sedLines($zip, $list))->not->toBe([]);
        foreach (sedLines($zip, $list) as $line) {
            $walk($line, $list);
        }
    }
    $all = implode("\n", $data);

    expect($seen)->toBeGreaterThan(80)
        ->and($all)->toContain('TEN-TAC-GIA')->not->toContain('BI-MAT')->not->toContain('a.test')->not->toMatch('/8123456|8123457|7700\d{5}/')
        ->and(preg_match_all('/data-media-id=\\\\"([^"\\\\]*)/i', $all, $named))->toBeGreaterThan(2)
        ->and(array_values(array_unique($named[1])))->toBe([$media->ulid]);
});

it('says in the manifest what each list holds, and seals it', function (): void {
    sedEnglish();
    sedEntry([]);
    $zip = sedExport();
    $manifest = json_decode($zip['data/manifest.json'], true);
    $check = app(SiteExportSignature::class);

    expect(array_diff_key($manifest, ['files' => 1, 'export' => 1, 'made_at' => 1]))->toBe([
        'format' => 1, 'kind' => SiteExportData::KIND, 'scope' => 'content', 'part' => 1, 'last' => true, 'not_taken' => 0, 'default_locale' => 'vi', 'locales' => ['vi', 'en'],
    ])
        ->and($manifest['export'])->toMatch('/\A[0-9A-HJKMNP-TV-Z]{26}\z/')->and($manifest['made_at'])->toMatch('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/')
        ->and(array_keys($manifest['files']))->toEqualCanonicalizing(['media.ndjson', 'categories.ndjson', 'blocks.ndjson', 'products.ndjson', 'entries.ndjson', 'menus.ndjson']);
    foreach ($manifest['files'] as $name => $holds) {
        $bytes = $zip['data/'.$name];
        expect($holds)->toBe(['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'lines' => substr_count($bytes, "\n")]);
    }
    expect($manifest['files']['entries.ndjson']['lines'])->toBe(1)
        ->and(hash('sha256', str_replace('Bài', 'Bàj', $zip['data/entries.ndjson'])))->not->toBe($manifest['files']['entries.ndjson']['sha256'])
        ->and($zip['data/signature.txt'])->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($check->check($zip['data/manifest.json'], $zip['data/signature.txt']))->toBeTrue()
        ->and($check->check($zip['data/manifest.json'], $zip['data/signature.txt']."\n"))->toBeTrue()   // an editor ends a file so
        ->and($check->check(substr_replace($zip['data/manifest.json'], '2', strpos($zip['data/manifest.json'], '1'), 1), $zip['data/signature.txt']))->toBeFalse()
        ->and($check->check($zip['data/manifest.json'], ''))->toBeFalse();
});

it('knows its seal by the application\'s key and its older ones, and is made with a key for this alone', function (): void {
    [$old, $new, $other] = [random_bytes(32), random_bytes(32), random_bytes(32)];
    $with = fn (string $key, array $previous = []): SiteExportSignature => new SiteExportSignature((new Encrypter($key, 'aes-256-cbc'))->previousKeys($previous));
    $seal = $with($old)->make('{"format":1}');

    expect($with($old)->check('{"format":1}', $seal))->toBeTrue()
        ->and($with($new, [$other, $old])->check('{"format":1}', $seal))->toBeTrue()
        ->and($with($new)->check('{"format":1}', $seal))->toBeFalse()
        ->and($with($new, [$old])->make('{"format":1}'))->not->toBe($seal)
        ->and($seal)->not->toBe(hash_hmac('sha256', '{"format":1}', $old));
});

/**
 * Every column of the website's content: where it stands in the lists (`carried`), or why it stays out (`left`).
 *
 * @return array<string, array{carried: array<string, string>, left: array<string, string>}>
 */
function sedColumns(): array
{
    $row = ['id' => 'a database id', 'site_id' => 'a database id', 'created_at' => 'when the row was written', 'updated_at' => 'when the row was written'];
    $within = fn (string $owner): array => [$owner => 'a database id: the version stands in its item'];
    $fields = fn (string $at, string ...$names): array => array_combine($names, array_map(fn (string $name): string => $at.'.'.$name, $names));

    return [
        'entries' => [
            'carried' => ['parent_id' => 'entries.parent', 'template_override' => 'entries.template', 'author_id' => 'entries.author', 'cover_media_id' => 'entries.cover',
                ...$fields('entries', 'ulid', 'type', 'page_kind', 'status', 'published_at', 'expires_at', 'position', 'meta')],
            'left' => [...$row, 'workflow_state' => 'the state of the work', 'assigned_to' => 'a person at work', 'scheduled_by' => 'a person at work', 'view_count' => 'counted', 'deleted_at' => 'nothing in the Trash is written'],
        ],
        'entry_translations' => [
            'carried' => ['locale' => 'entries.versions.vi', 'og_image_id' => 'entries.versions.vi.og_image',
                ...$fields('entries.versions.vi', 'title', 'slug', 'body', 'excerpt', 'seo_title', 'seo_description', 'status', 'author_name', 'cover_alt', 'focus_keyword')],
            'left' => [...$row, ...$within('entry_id'), 'content_changed_at' => 'worked out from the changes here'],
        ],
        'products' => [
            'carried' => ['meta' => 'products.videos',
                ...$fields('products', 'ulid', 'sku', 'price', 'sale_price', 'sale_starts_at', 'sale_ends_at', 'stock', 'is_featured', 'is_bestseller', 'status', 'published_at', 'expires_at')],
            'left' => [...$row, 'deleted_at' => 'nothing in the Trash is written'],
        ],
        'product_translations' => [
            'carried' => ['locale' => 'products.versions.vi', ...$fields('products.versions.vi', 'name', 'slug', 'summary', 'description', 'seo_title', 'seo_description')],
            'left' => [...$row, ...$within('product_id'), 'content_changed_at' => 'worked out from the changes here'],
        ],
        'taxonomies' => [
            'carried' => ['parent_id' => 'categories.parent', 'cover_media_id' => 'categories.cover', 'meta' => 'categories.layout_blocks', ...$fields('categories', 'ulid', 'vocabulary', 'position', 'list_template', 'detail_template')],
            'left' => [...$row, 'path' => 'made from the parents, of database ids', 'items_count' => 'counted'],
        ],
        'taxonomy_translations' => [
            'carried' => ['locale' => 'categories.versions.vi', ...$fields('categories.versions.vi', 'name', 'slug', 'description', 'card_label', 'seo_title', 'seo_description')],
            'left' => [...$row, ...$within('taxonomy_id'), 'public_own_count' => 'counted', 'public_tree_count' => 'counted'],
        ],
        'content_blocks' => ['carried' => $fields('blocks', 'ulid', 'key', 'name', 'region', 'status'), 'left' => $row],
        'content_block_translations' => ['carried' => ['locale' => 'blocks.versions.vi', 'body' => 'blocks.versions.vi.body'], 'left' => [...$row, ...$within('content_block_id')]],
        'legal_document_details' => [
            'carried' => $fields('entries.document', 'doc_number', 'issued_on', 'effective_on', 'issuer', 'validity'),
            'left' => [...array_diff_key($row, ['id' => 1]), ...$within('entry_id'), 'issuer_key' => 'made from the issuer'],
        ],
        'product_images' => ['carried' => ['media_id' => 'products.gallery.0', 'position' => 'products.gallery'], 'left' => [...$row, ...$within('product_id')]],
        'entry_taxonomies' => ['carried' => ['taxonomy_id' => 'entries.terms.0.ulid', 'position' => 'entries.terms.0.position'], 'left' => [...$row, ...$within('entry_id')]],
        'product_taxonomies' => ['carried' => ['taxonomy_id' => 'products.terms.0.ulid', 'position' => 'products.terms.0.position'], 'left' => [...$row, ...$within('product_id')]],
        'media' => [
            'carried' => ['hash' => 'media.sha256', 'original_filename' => 'media.name', 'size' => 'media.bytes', 'storage_key' => 'media.address', 'deleted_at' => 'media.trashed', ...$fields('media', 'ulid', 'collection', 'mime', 'alt', 'title')],
            'left' => [...$row, 'slug' => 'in the address', 'disk' => 'where the platform keeps it', 'width' => 'read from the file', 'height' => 'read from the file', 'folder_id' => 'how the staff keep the library',
                'position' => 'how the staff keep the library', 'meta' => 'the history and the camera of the file', 'created_by' => 'a person at work', 'deleted_by' => 'a person at work'],
        ],
    ];
}

it('carries every column of the content, or leaves it out for a reason', function (): void {
    $media = sedMedia('anh.png');
    $term = sedTerm('Mục');
    $post = sedEntry([]);
    sedIn(function () use ($media, $term, $post): void {
        LegalDocumentDetail::query()->create(['entry_id' => $post->id, 'validity' => 'in_force']);
        ContentBlock::query()->create(['key' => 'k', 'name' => 'K', 'region' => 'inline', 'status' => 'published'])->translations()->create(['locale' => 'vi', 'body' => sedBody([])]);
        $product = Product::query()->create(['status' => 'published']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'H', 'slug' => 'h']);
        DB::table('entry_taxonomies')->insert(['site_id' => 1, 'entry_id' => $post->id, 'taxonomy_id' => $term->id, 'position' => 0]);
        DB::table('product_taxonomies')->insert(['site_id' => 1, 'product_id' => $product->id, 'taxonomy_id' => $term->id, 'position' => 0]);
        DB::table('product_images')->insert(['site_id' => 1, 'product_id' => $product->id, 'media_id' => $media->id, 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
    });
    $zip = sedExport();
    $first = [];
    foreach (['entries', 'products', 'categories', 'blocks', 'media'] as $list) {
        $first[$list] = sedLines($zip, $list)[0];
    }

    foreach (sedColumns() as $table => ['carried' => $carried, 'left' => $left]) {
        $real = DB::connection('pgsql_admin')->table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->pluck('column_name')->all();
        // a new column: write it in SiteExportData, or say here why it stays out
        expect([...array_keys($carried), ...array_keys($left)])->toEqualCanonicalizing($real, "the columns of {$table}");
        foreach ($carried as $column => $at) {
            expect(Arr::has($first, $at))->toBeTrue("{$table}.{$column} is not at {$at}");
        }
    }
});

it('leaves an export of tables alone as it was', function (): void {
    sedEntry([]);
    $zip = sedExport(1, SiteExport::CSV);

    expect(array_filter(array_keys($zip), fn (string $name): bool => str_starts_with($name, 'data/')))->toBe([])
        ->and($zip['DOC-TRUOC.txt'])->not->toContain('Thư mục data');
});

it('lists in each file of a library exactly the pictures packed there, by their path', function (): void {
    sedLimits($this->folder, ['pictureBytes' => 150_000]);
    [$one, $two, $three] = [sedMedia('mot.png', [], 1, 100_000), sedMedia('hai.png', [], 1, 100_000), sedMedia('ba.png', [], 1, 100_000)];
    sedRun(sedPress(SiteExport::MEDIA));
    $export = sedRun(sedNext());
    expect($export->status)->toBe(SiteExport::READY)->and($export->files)->toHaveCount(2);

    $listed = [];
    foreach ([1, 2] as $part) {
        $zip = sedPart($export, $part);
        $folder = ['', 'data', 'data-2'][$part];   // unpacked into one place, neither takes the other's
        $lines = sedLines($zip, 'media', $folder);
        $pictures = array_values(array_filter(array_keys($zip), fn (string $name): bool => str_starts_with($name, 'thu-vien/')));
        $manifest = json_decode($zip[$folder.'/manifest.json'], true);
        expect(array_column($lines, 'path'))->toBe($pictures)
            ->and(array_values(array_filter(array_keys($zip), fn (string $name): bool => str_starts_with($name, 'data'))))->toBe([$folder.'/media.ndjson', $folder.'/manifest.json', $folder.'/signature.txt'])
            ->and([$manifest['export'], $manifest['scope'], $manifest['part'], $manifest['last'], $manifest['not_taken'], $manifest['files']['media.ndjson']['lines']])->toBe([$export->ulid, 'media', $part, $part === 2, 0, count($lines)])
            ->and(app(SiteExportSignature::class)->check($zip[$folder.'/manifest.json'], $zip[$folder.'/signature.txt']))->toBeTrue()
            ->and($zip[$part === 1 ? 'DOC-TRUOC.txt' : 'DOC-TRUOC-2.txt'])->toContain("Thư mục {$folder} dùng");
        foreach ($lines as $line) {
            expect([strlen($zip[$line['path']]), hash('sha256', $zip[$line['path']])])->toBe([$line['bytes'], $line['sha256']]);   // sedMedia() stores another hash
        }
        $listed[] = array_column($lines, 'ulid');
    }

    expect(array_map(count(...), $listed))->toBe([2, 1])->and(array_merge(...$listed))->toEqualCanonicalizing([$one->ulid, $two->ulid, $three->ulid]);
});

it('says of a picture only what was read of it, when the library never read it itself', function (): void {
    sedLimits($this->folder, ['pictureBytes' => 40_000]);
    // as EnsureMediaFromKey leaves them: the hash of the place, and no size
    $pictures = [sedMedia('mot.png', ['size' => 0], 1, 50_000), sedMedia('hai.png', ['size' => 0], 1, 50_000)];
    sedEntry(['cover_media_id' => $pictures[0]->id], ['vi' => ['og_image_id' => $pictures[1]->id]]);

    $first = sedPart(sedRun(sedPress(SiteExport::SITE)));
    $lines = array_column(sedLines($first, 'media'), null, 'ulid');

    expect($lines)->toHaveCount(2)
        ->and([$lines[$pictures[0]->ulid]['bytes'], $lines[$pictures[0]->ulid]['sha256']])->toBe([50_000, hash('sha256', $first[$lines[$pictures[0]->ulid]['path']])])
        ->and(array_intersect_key($lines[$pictures[1]->ulid], ['bytes' => 1, 'sha256' => 1, 'path' => 1]))->toBe(['sha256' => null, 'bytes' => null, 'path' => null])
        ->and(json_decode($first['data/manifest.json'], true)['last'])->toBeFalse();
});

it('says in the manifest how many pictures each file should hold and does not', function (): void {
    sedLimits($this->folder, ['pictureBytes' => 40_000]);
    $pictures = array_map(fn (string $name): Media => sedMedia($name, [], 1, 50_000), ['mot.png', 'hai.png', 'ba.png', 'bon.png']);
    Storage::disk(MediaKey::disk())->delete([$pictures[0]->storage_key, $pictures[2]->storage_key]);

    sedRun(sedPress(SiteExport::MEDIA));
    $export = sedRun(sedNext());
    $said = [];
    foreach (['data', 'data-2'] as $n => $folder) {
        $zip = sedPart($export, $n + 1);
        $manifest = json_decode($zip[$folder.'/manifest.json'], true);
        $said[] = [$manifest['last'], $manifest['not_taken'], array_column(sedLines($zip, 'media', $folder), 'ulid')];
    }

    expect($said)->toBe([[false, 1, [$pictures[1]->ulid]], [true, 1, [$pictures[3]->ulid]]]);
});

it('keeps a number a visitor reads, and none where a block names something by another name', function (): void {
    $link = (string) Str::ulid();
    sedEntry(['type' => 'page'], ['vi' => ['body' => sedBody([
        ['type' => 'hero_slider', 'props' => ['overlay' => 45, 'cat_menu' => 45]],
        ['type' => 'hero', 'props' => ['heading' => 2024, 'cta_label' => '45']],
        ['type' => 'hero_slider', 'props' => ['cat_menu' => $link]],
        ['type' => 'hero_slider', 'props' => ['cat_menu' => '45']],
    ])]]);

    expect(array_column(sedBlocks(sedExport()), 'props'))->toBe([
        ['cat_menu' => null, 'overlay' => 45], ['cta_label' => '45', 'heading' => '2024'], ['cat_menu' => $link], ['cat_menu' => null],
    ]);
});

it('takes a file\'s number out of every tag, and leaves words that only name the attribute', function (string $stored, string $written): void {
    [$photo, $ulid] = [7_700_001, '01KMEDQ7Z8XJ5R2N4T6V8W0Y1A'];
    $name = fn (int $id): ?string => $id === $photo ? $ulid : null;

    expect(SiteExportLabels::html(strtr($stored, ['{id}' => (string) $photo]), $name))->toBe(strtr($written, ['{ulid}' => $ulid]));
})->with([
    'words between tags' => ['<p>Viết data-media-id="5" trong thẻ</p>', '<p>Viết data-media-id="5" trong thẻ</p>'],
    'words in the description of a picture' => ['<img data-media-id="{id}" alt="Thuộc tính data-media-id=5" data-size="full" />', '<img data-media-id="{ulid}" alt="Thuộc tính data-media-id=5" data-size="full" />'],
    'words at the end of a description' => ['<img data-media-id="{id}" alt="Viết data-media-id=" data-size="full" />', '<img data-media-id="{ulid}" alt="Viết data-media-id=" data-size="full" />'],
    'words at the end of a description before the name' => ['<img alt="Viết data-media-id=" data-media-id="{id}" />', '<img data-media-id="{ulid}" alt="Viết data-media-id=" />'],
    'words beside a video' => ['<iframe src="https://player.vimeo.com/video/1">Video</iframe><p>data-media-id=5</p>', '<iframe src="https://player.vimeo.com/video/1">Video</iframe><p>data-media-id=5</p>'],
    'a picture that is gone' => ['<p>a</p><img data-media-id="5" alt="" /><p>b</p>', '<p>a</p><p>b</p>'],
    'a picture not named by a number' => ['<p>a</p><img data-media-id="x5" alt="" />', '<p>a</p>'],
    'named twice' => ['<img data-media-id="{id}" alt="" data-media-id="5" />', '<img data-media-id="{ulid}" alt="" />'],
    'on another tag' => ['<figure data-media-id="{id}"><p>x</p></figure>', '<figure><p>x</p></figure>'],
    // from before the sanitizer
    'capitals and other quotes' => ["<p>x</p><IMG alt='a > b' DATA-MEDIA-ID={id}>", '<p>x</p><img data-media-id="{ulid}" alt="a &gt; b" />'],
    'on an end tag' => ['<p>x</p data-media-id="{id}">', '<p>x</p>'],
    'without a space between' => ['<p data-media-id="{id}"class="w">x</p>', '<p>x</p>'],
    'on a tag that never ends' => ['<p>x</p><b data-media-id="{id}"', '<p>x</p><b></b>'],
    'after a comment that holds half a tag' => ['<!-- <p title=" --><b class=">" data-media-id={id}>x</b>', '<b>x</b>'],
    'after a frame that holds half a tag' => ['<iframe><p title="</iframe><b class=">" data-media-id=5>x</b>', '<iframe><p>" data-media-id=5&gt;x</p></iframe>'],   // words, as the website draws them
    'after an end tag that is none' => ['</ <p title="><b class=">" data-media-id=5>x</b>', ' <p>" data-media-id=5&gt;x</p>'],
    'in a comment' => ['<!-- data-media-id="{id}" --><p>x</p>', '<p>x</p>'],
]);

it('keeps the pictures a description of a product names by their address, without a number beside one', function (string $html, string $written): void {
    expect(SiteExportLabels::html($html, null))->toBe($written)
        ->and(app(SiteExportLabels::class)->refs([], [$html])['ids'])->toBe([]);
})->with([
    'not in the shape of today' => [
        '<p>data-media-id<img data-media-id=7 alt=a><img src="https://anh.example/x.png" alt="b"></p>',
        '<p>data-media-id<img src="https://anh.example/x.png" alt="b" /></p>',
    ],
    'in the shape of today' => [
        '<h1 class="ten">Máy</h1><p><img src="https://anh.example/x.png" data-media-id="7" alt="b" /></p>',
        '<h1 class="ten">Máy</h1><p><img src="https://anh.example/x.png" alt="b" /></p>',
    ],
    'in a page that a frame holds' => ['<p>x</p><iframe srcdoc="&lt;img data-media-id=&quot;7&quot;&gt;"></iframe>', '<p>x</p><iframe></iframe>'],
]);

it('describes in the first file of a whole website what its texts name beside what it holds, each once', function (): void {
    sedLimits($this->folder, ['pictureBytes' => 40_000]);
    $pictures = [sedMedia('mot.png', [], 1, 50_000), sedMedia('hai.png', [], 1, 50_000)];
    sedEntry(['cover_media_id' => $pictures[0]->id], ['vi' => ['og_image_id' => $pictures[1]->id]]);

    $zip = sedPart(sedRun(sedPress(SiteExport::SITE)));
    $paths = array_column(sedLines($zip, 'media'), 'path', 'ulid');
    $packed = array_values(array_filter(array_keys($zip), fn (string $name): bool => str_starts_with($name, 'thu-vien/')));

    expect(sedLines($zip, 'media'))->toHaveCount(2)->and($packed)->toHaveCount(1)
        ->and(array_keys($paths))->toEqualCanonicalizing([$pictures[0]->ulid, $pictures[1]->ulid])
        ->and(array_values(array_filter($paths)))->toBe($packed)
        ->and(sedLines($zip, 'entries'))->toHaveCount(1);
});

it('keeps room for what the texts name, so that no file passes its limit', function (): void {
    sedLimits($this->folder, ['maxBytes' => 1_000_000, 'pictureBytes' => 1_000_000, 'roomBytes' => 30_000]);
    $long = str_repeat('mô tả ', 400);   // about 3 KB a line
    $pictures = array_map(fn (int $n): Media => sedMedia("anh-{$n}.png", ['alt' => ['vi' => $long]], 1, 50_000), range(1, 40));
    sedEntry([], ['vi' => ['body' => sedBody([['type' => 'gallery', 'props' => ['images' => array_map(fn (Media $media): array => ['image' => $media->id], $pictures)]]])]]);

    $export = sedRun(sedPress(SiteExport::SITE));

    expect($export->files)->toHaveCount(1)->and($export->error_code)->toBeNull();
    $zip = sedPart($export);
    expect(sedLines($zip, 'media'))->toHaveCount(40)
        ->and(array_sum(array_map(strlen(...), $zip)))->toBeLessThanOrEqual(1_000_000)
        ->and($export->files[0]['pictures'])->toBeGreaterThan(10)->toBeLessThan(40);
});

it('fails a file for what people read or for its lists, each by the same limit, and not for both together', function (int $read, int $lists, int $beside, bool $fits): void {
    $file = new SiteExportFile('LIMIT', sedLimits($this->folder, ['maxBytes' => 1_000, 'roomBytes' => 0]));
    $file->list('a', 'data/a.ndjson');
    $file->text('doc.txt', str_repeat('x', $read));
    $file->record('a', str_repeat('x', $lists));
    $file->besideLists('data/b.txt', str_repeat('x', $beside));

    $fits ? $file->check() : expect(fn () => $file->check())->toThrow(SiteExportStopped::class);
    expect($file->bytes())->toBe($read + $lists + $beside);
    $file->remove();
})->with([
    'both at their limit' => [1_000, 900, 100, true],
    'a byte too much to read' => [1_001, 0, 0, false],
    'a byte too much in the lists' => [0, 1_001, 0, false],
    'a byte too much beside the lists' => [0, 900, 101, false],
]);

it('counts its lists in the room a file has for pictures', function (): void {
    $file = new SiteExportFile('ROOM', sedLimits($this->folder, ['maxBytes' => 1_000, 'roomBytes' => 100]));
    $file->list('a', 'data/a.ndjson');
    $file->text('doc.txt', str_repeat('x', 300));
    $file->record('a', str_repeat('x', 300));

    expect($file->hasRoomFor(300))->toBeTrue()->and($file->hasRoomFor(301))->toBeFalse();
    $file->remove();
});

it('still takes content whose readable part alone is within the limit', function (): void {
    sedEntry([], ['vi' => ['body' => sedBody([['type' => 'richtext_html', 'props' => ['html' => '<p>'.str_repeat('chữ dài ', 20_000).'</p>']]])]]);
    $sizes = array_map(strlen(...), sedExport());
    $read = array_sum(array_filter($sizes, fn (string $name): bool => ! str_starts_with($name, 'data/'), ARRAY_FILTER_USE_KEY));
    expect(array_sum($sizes))->toBeGreaterThan(1.9 * $read);

    sedLimits($this->folder, ['maxBytes' => $read]);
    expect(sedExport())->toHaveCount(count($sizes));

    sedLimits($this->folder, ['maxBytes' => $read - 1_000]);
    expect(fn () => sedExport())->toThrow(SiteExportStopped::class);
});

it('says truly where the text of a category\'s own blocks is', function (string $locale, string $words): void {
    sedTerm('Mục', ['meta' => ['layout_blocks' => ['before_list' => ['vi' => ['blocks' => [['type' => 'about', 'props' => ['heading' => 'CHU-CUA-MUC']]]]]]]]);
    $zip = sedExport();
    $read = array_filter($zip, fn (string $name): bool => ! str_starts_with($name, 'data/'), ARRAY_FILTER_USE_KEY);

    expect(implode("\n", array_map(fn (string $bytes): string => str_replace("\0", '', $bytes), $read)))->not->toContain('CHU-CUA-MUC')
        ->and($zip['data/categories.ndjson'])->toContain('CHU-CUA-MUC')
        ->and(__('site_export.file.readme_left_out', [], $locale))->toEndWith($words);
})->with([
    ['vi', 'Chữ trong các khối đặt riêng cho một chuyên mục không nằm trong các bảng và các tệp HTML để đọc.'],
    ['en', 'The text of blocks set for one category only is not in the tables or in the HTML files to read.'],
    ['ja', '1 つのカテゴリー専用に置いたブロックの文章は、表と、読むための HTML ファイルには含まれません。'],
    ['zh', '为某个分类单独设置的区块中的文字，不在表格和供阅读的 HTML 文件中。'],
]);

it('makes a whole file again after a try that failed, with each line once', function (): void {
    $picture = sedMedia('mot.png', [], 1, 50_000);
    sedEntry(['cover_media_id' => $picture->id]);
    sedTerm('Mục');
    $real = Storage::disk('exports');
    $refuses = Mockery::mock(FilesystemAdapter::class);
    $refuses->shouldReceive('put')->once()->andReturn(false);
    Storage::set('exports', $refuses);
    expect(sedRun(sedPress(SiteExport::SITE))->status)->toBe(SiteExport::QUEUED);

    Storage::set('exports', $real);
    // and what a killed worker left of this very export
    $left = new SiteExportFile(sedIn(fn (): string => SiteExport::query()->firstOrFail()->ulid), app(SiteExportLimits::class));
    $left->list(SiteExportData::ENTRIES, 'data/entries.ndjson');
    $left->record(SiteExportData::ENTRIES, "{\"con\":\"lai\"}\n");
    $export = sedRun(sedNext());
    $zip = sedPart($export);

    expect($export->status)->toBe(SiteExport::READY)->and(array_count_values(array_keys($zip)))->each->toBe(1);
    foreach (['entries', 'categories', 'media'] as $list) {
        expect(sedLines($zip, $list))->toHaveCount(1)
            ->and(hash('sha256', $zip["data/{$list}.ndjson"]))->toBe(json_decode($zip['data/manifest.json'], true)['files'][$list.'.ndjson']['sha256']);
    }
});

it('costs the same queries for a few items of each kind as for a full batch', function (): void {
    $menu = sedIn(fn (): Menu => Menu::query()->create(['handle' => 'm', 'name' => 'M']));
    $top = ['page' => sedEntry(['type' => 'page']), 'post' => sedEntry([]), 'term' => sedTerm('Trên')];
    $one = function (int $n) use ($menu, $top): void {
        [$a, $b] = [sedMedia("a-{$n}.png"), sedMedia("b-{$n}.png")];
        $body = sedBody([['type' => 'hero', 'props' => ['image_url' => $a->id]], ['type' => 'hero_slider', 'props' => ['cat_menu' => $menu->ulid]], ['type' => 'richtext_html', 'props' => ['html' => '<img data-media-id="'.$b->id.'">']]]);
        $term = sedTerm("Mục {$n}", ['parent_id' => $top['term']->id, 'cover_media_id' => $a->id, 'meta' => ['layout_blocks' => ['after_list' => ['vi' => $body]]]]);
        sedEntry(['type' => 'page', 'parent_id' => $top['page']->id, 'cover_media_id' => $a->id], ['vi' => ['og_image_id' => $b->id, 'body' => $body]]);
        $post = sedEntry(['cover_media_id' => $a->id], ['vi' => ['og_image_id' => $b->id, 'body' => $body]]);
        sedIn(function () use ($n, $post, $term, $a, $b, $body): void {
            $product = Product::query()->create(['status' => 'published']);
            $product->translations()->create(['locale' => 'vi', 'name' => 'H', 'slug' => 'h-'.$n]);
            sedStored('product_translations', ['product_id' => $product->id], ['description' => '<img data-media-id="'.$b->id.'">']);
            DB::table('entry_taxonomies')->insert(['site_id' => 1, 'entry_id' => $post->id, 'taxonomy_id' => $term->id, 'position' => 0]);
            DB::table('product_taxonomies')->insert(['site_id' => 1, 'product_id' => $product->id, 'taxonomy_id' => $term->id, 'position' => 0]);
            DB::table('product_images')->insert(['site_id' => 1, 'product_id' => $product->id, 'media_id' => $a->id, 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('mediables')->insert(['site_id' => 1, 'media_id' => $b->id, 'mediable_type' => 'entry', 'mediable_id' => $post->id, 'collection' => 'document_file', 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
            LegalDocumentDetail::query()->create(['entry_id' => $post->id, 'doc_number' => "{$n}/QĐ", 'validity' => 'in_force']);
            ContentBlock::query()->create(['key' => 'k-'.$n, 'name' => 'K', 'region' => 'inline', 'status' => 'published'])->translations()->create(['locale' => 'vi', 'body' => $body]);
        });
    };
    $one(1);
    sedExport();   // warm
    $few = countQueries(fn () => sedExport());
    foreach (range(2, 48) as $n) {
        $one($n);
    }
    $zip = [];

    // 49 and not 50: whether a batch of 50 is the last is asked with one query more, as before
    expect(countQueries(function () use (&$zip): void {
        $zip = sedExport();
    }))->toBe($few)
        ->and(array_map(fn (string $list): int => count(sedLines($zip, $list)), ['entries', 'products', 'categories', 'blocks', 'media', 'menus']))->toBe([98, 48, 49, 48, 96, 1]);
});
