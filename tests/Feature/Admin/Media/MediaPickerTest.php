<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\MediaUsageLocator;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Services\ExternalImageFetcher;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * Media picker v2 (docs/design_handoff_media_picker, Phase 2) — the two-tab modal on the
 * WithMediaLibraryPicker trait. Covers the §2 invariants at birth (cross-site ids never
 * select/insert/move, every action re-gated), the library tab's server-side filters/sort/
 * pagination, folder CRUD, bulk ops, and the v1 contracts that must keep working
 * (admin-editor-insert-image payload, addGalleryImage order). Catalog\Editor is the host.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/**
 * Seed one library master in the CURRENT site context.
 *
 * @param  array<string, mixed>  $attrs
 */
function seedPickerMedia(string $suffix, array $attrs = []): Media
{
    return Media::query()->create(array_merge([
        'collection' => 'library',
        'slug' => "anh-{$suffix}",
        'hash' => hash('sha256', $suffix),
        'storage_key' => "s/library/anh-{$suffix}.jpg",
        'disk' => 'r2',
        'original_filename' => "anh-{$suffix}.jpg",
        'mime' => 'image/jpeg',
        'size' => 1024,
    ], $attrs));
}

/** Real 1×1 PNG bytes for the URL-source fetch fakes (finfo sniffs image/png). */
function pickerPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
}

/**
 * A picker-capable catalog manager for site 1 (media.view + any extra grants).
 *
 * @param  list<string>  $extra
 */
function pickerManager(array $extra = []): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($user, $extra): void {
        grantRole($user, 'picker-manager', array_merge(['catalog.view', 'catalog.manage', 'media.view'], $extra));
    });

    return $user->fresh() ?? $user;
}

it('filters the grid by folder, search, format and used/unused — combined AND', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $folder = MediaFolder::query()->create(['name' => 'Sản phẩm', 'slug' => 'san-pham']);
        seedPickerMedia('jig', ['folder_id' => $folder->id, 'original_filename' => 'do-ga-phay.jpg']);
        seedPickerMedia('banner', ['original_filename' => 'banner-tet.png', 'mime' => 'image/png', 'storage_key' => 's/library/banner.png']);
        $used = seedPickerMedia('used', ['original_filename' => 'da-dung.jpg', 'storage_key' => 's/library/da-dung.jpg']);
        // "Used" = referenced by a product gallery (or an entry cover) — MediaUsageLocator.
        $product = Product::query()->create(['status' => 'published']);
        ProductImage::query()->create(['product_id' => $product->id, 'media_id' => $used->id, 'position' => 0]);

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');

        // Folder narrows to its own file.
        $component->call('setPickerFolder', $folder->id);
        expect($component->instance()->mediaPickerState()['page']->pluck('original_filename')->all())
            ->toBe(['do-ga-phay.jpg']);

        // Search hits by name fragment, back on the whole library.
        $component->call('setPickerFolder', null)->set('pickerSearch', 'banner');
        expect($component->instance()->mediaPickerState()['page']->pluck('original_filename')->all())
            ->toBe(['banner-tet.png']);

        // Format narrows by extension label; used/unused follow the attachments.
        $component->set('pickerSearch', '')->set('pickerFormat', 'png');
        expect($component->instance()->mediaPickerState()['page']->pluck('mime')->unique()->all())
            ->toBe(['image/png']);

        $component->set('pickerFormat', 'all')->set('pickerType', 'used');
        expect($component->instance()->mediaPickerState()['page']->pluck('original_filename')->all())
            ->toBe(['da-dung.jpg']);

        $component->set('pickerType', 'unused');
        expect($component->instance()->mediaPickerState()['page']->pluck('original_filename')->all())
            ->not->toContain('da-dung.jpg');
    });
});

it('sorts by name and size and paginates server-side at 24 per page', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        foreach (range(1, 30) as $i) {
            seedPickerMedia("m{$i}", [
                'original_filename' => sprintf('anh-%02d.jpg', $i),
                'size' => $i * 100,
            ]);
        }

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');

        $component->set('pickerSort', 'nameAsc');
        $state = $component->instance()->mediaPickerState();
        expect($state['page']->count())->toBe(24)
            ->and($state['page']->first()?->original_filename)->toBe('anh-01.jpg')
            ->and($state['page']->lastPage())->toBe(2);

        $component->call('pickerNext');
        expect($component->instance()->mediaPickerState()['page']->count())->toBe(6);

        // Way past the end snaps back to the real last page.
        $component->set('pickerPage', 99);
        expect($component->instance()->mediaPickerState()['page']->currentPage())->toBe(2);

        $component->set('pickerSort', 'sizeDesc')->set('pickerPage', 1);
        expect($component->instance()->mediaPickerState()['page']->first()?->size)->toBe(3000);
    });
});

it('editor mode single-selects and insert dispatches the image event (v1 contract)', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $a = seedPickerMedia('one')->id;
        $b = seedPickerMedia('two')->id;

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('togglePickerItem', $a)
            ->call('togglePickerItem', $b); // editor mode: replaces, never stacks

        expect($component->get('pickerSelected'))->toBe([$b]);

        $component->call('insertPicked')
            ->assertDispatched('admin-editor-insert-image')
            ->assertSet('showImagePicker', false);
    });
});

it('gallery mode inserts the picked items into the host in picked order', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $a = seedPickerMedia('ga')->id;
        $b = seedPickerMedia('gb')->id;

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('togglePickerItem', $b)
            ->call('togglePickerItem', $a)
            ->call('insertPicked')
            ->assertSet('imageMediaIds', [$b, $a])
            ->assertSet('showImagePicker', false);
    });
});

it('never selects, filters into, or moves into another site\'s data', function (): void {
    $user = pickerManager(['media.upload']);

    $foreignMedia = app(Tenancy::class)->enter(2, fn (): int => seedPickerMedia('foreign')->id);
    $foreignFolder = app(Tenancy::class)->enter(2, fn (): int => MediaFolder::query()->create(['name' => 'B', 'slug' => 'b'])->id);

    app(Tenancy::class)->enter(1, function () use ($user, $foreignMedia, $foreignFolder): void {
        $mine = seedPickerMedia('mine');

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('togglePickerItem', $foreignMedia);
        expect($component->get('pickerSelected'))->toBe([]);

        // A foreign folder id in the filter falls back to "all" (never leaks, never errors)…
        $component->call('setPickerFolder', $foreignFolder);
        expect($component->get('pickerFolderId'))->toBeNull();

        // …and a foreign folder as a bulk-move target is a no-op write.
        $component->call('togglePickerItem', $mine->id)->call('pickerBulkMove', $foreignFolder);
        expect($mine->fresh()?->folder_id)->toBeNull();
    });
});

it('bulk delete soft-deletes the selection behind media.delete.any', function (): void {
    $user = pickerManager(['media.delete.any']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $a = seedPickerMedia('d1');
        $b = seedPickerMedia('d2');

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('togglePickerItem', $a->id)
            ->call('togglePickerItem', $b->id)
            ->call('pickerBulkDelete')
            ->assertSet('pickerSelected', []);

        expect(Media::query()->count())->toBe(0)
            ->and(Media::query()->withTrashed()->count())->toBe(2);
    });
});

it('403s bulk delete without a delete right and folder create without media.folders', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $m = seedPickerMedia('nope');

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('togglePickerItem', $m->id)
            ->call('pickerBulkDelete')
            ->assertStatus(403);

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->set('pickerNewFolderName', 'Cấm')
            ->call('createPickerFolder')
            ->assertStatus(403);
    });
});

it('refuses a new folder to media.upload alone, which still moves files into an existing one', function (): void {
    $user = pickerManager(['media.upload']); // the author's media rights: no media.folders

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $folder = MediaFolder::query()->create(['name' => 'Banner', 'slug' => 'banner']);
        $m = seedPickerMedia('mv');

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->assertDontSeeHtml("\$set('pickerNewFolderOpen', true)")
            ->set('pickerNewFolderName', 'Cấm')
            ->call('createPickerFolder')
            ->assertStatus(403);
        expect(MediaFolder::query()->count())->toBe(1);

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('togglePickerItem', $m->id)
            ->call('pickerBulkMove', $folder->id);
        expect($m->fresh()?->folder_id)->toBe($folder->id);
    });
});

it('shows the new-folder control in the picker to media.folders', function (): void {
    $user = pickerManager(['media.upload', 'media.folders']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->assertSeeHtml("\$set('pickerNewFolderOpen', true)");
    });
});

it('bulk move re-folders the selection and move-to-root clears it', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $folder = MediaFolder::query()->create(['name' => 'Banner', 'slug' => 'banner']);
        $m = seedPickerMedia('mv');

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('togglePickerItem', $m->id)
            ->call('pickerBulkMove', $folder->id);
        expect($m->fresh()?->folder_id)->toBe($folder->id);

        $component->call('togglePickerItem', $m->id)->call('pickerBulkMove', null);
        expect($m->fresh()?->folder_id)->toBeNull();
    });
});

it('creates a folder behind media.folders and selects the new folder', function (): void {
    $user = pickerManager(['media.upload', 'media.folders']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->set('pickerNewFolderName', 'Sản phẩm')
            ->call('createPickerFolder');

        $folder = MediaFolder::query()->where('slug', 'san-pham')->first();
        expect($folder)->not->toBeNull()
            ->and($folder?->name)->toBe('Sản phẩm')          // name keeps its diacritics
            ->and($component->get('pickerFolderId'))->toBe($folder?->id);
    });
});

it('transliterates the slug from the name, previews it live, and de-dups WP-style', function (): void {
    $user = pickerManager(['media.upload', 'media.folders']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');

        // Vietnamese name → diacritic-free ASCII slug, previewed live, no fallback warning.
        $component->set('pickerNewFolderName', 'Đồ gá & Khuôn');
        expect($component->get('pickerNewFolderSlug'))->toBe('do-ga-khuon')
            ->and($component->get('pickerNewFolderSlugFallback'))->toBeFalse();

        // Same base name twice → the second folder de-dups to -2 (never an error).
        $component->call('createPickerFolder');
        $component->set('pickerNewFolderOpen', true)->set('pickerNewFolderName', 'Đồ gá & Khuôn')->call('createPickerFolder');

        expect(MediaFolder::query()->pluck('slug')->sort()->values()->all())->toBe(['do-ga-khuon', 'do-ga-khuon-2']);
    });
});

it('falls back to an auto slug for an all-ideograph name and flags it for editing', function (): void {
    $user = pickerManager(['media.upload', 'media.folders']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->set('pickerNewFolderName', '製品カタログ'); // no Latin transliteration

        expect($component->get('pickerNewFolderSlug'))->toStartWith('thu-muc-')
            ->and($component->get('pickerNewFolderSlugFallback'))->toBeTrue();

        $component->call('createPickerFolder');
        $folder = MediaFolder::query()->first();
        expect($folder?->name)->toBe('製品カタログ')                 // Unicode name preserved
            ->and($folder?->slug)->toMatch('/^thu-muc-\d+$/');    // ASCII fallback slug
    });
});

it('honours a hand-edited slug over the derived one', function (): void {
    $user = pickerManager(['media.upload', 'media.folders']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->set('pickerNewFolderName', 'Bài viết')
            ->call('editPickerFolderSlug')       // pencil → freeze auto-derive
            ->set('pickerNewFolderName', 'Bài viết đổi tên') // name change no longer moves the slug
            ->set('pickerNewFolderSlug', 'Tin Tức Nổi Bật')  // sanitized on save
            ->call('createPickerFolder');

        expect(MediaFolder::query()->value('slug'))->toBe('tin-tuc-noi-bat');
    });
});

it('renders the modal with the library tab, folder sidebar and picker strings', function (): void {
    $user = pickerManager(['media.upload']); // the upload tab is drawn only for who may add files (design 13)

    app(Tenancy::class)->enter(1, function () use ($user): void {
        MediaFolder::query()->create(['name' => 'Bài viết', 'slug' => 'bai-viet']);
        seedPickerMedia('render', ['original_filename' => 'thay-duoc.jpg']);

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->assertSee(__('media.picker_title'))
            ->assertSee(__('media.picker_tab_upload'))
            ->assertSee(__('media.picker_all_images'))
            ->assertSee('Bài viết')
            ->assertSee('thay-duoc.jpg');
    });
});

it('keeps the picker interaction on a flat query budget (no per-row N+1)', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $folder = MediaFolder::query()->create(['name' => 'Nhiều', 'slug' => 'nhieu']);
        foreach (range(1, 30) as $i) {
            seedPickerMedia("q{$i}", ['folder_id' => $i % 2 === 0 ? $folder->id : null]);
        }

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');

        // One picker update = hydrate + gates + host render + the picker's flat set (page rows,
        // count, folders+counts, total, formats). An N+1 over the 24 visible rows would add 24+
        // queries and blow far past this ceiling.
        $queries = countQueries(fn () => $component->call('setPickerFolder', null));
        expect($queries)->toBeLessThanOrEqual(35);
    });
});

it('rejects a non-image URL shape before any fetch, and previews a valid one', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::preventStrayRequests();

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'editor');

        // A page URL (no image extension) is refused by the client-shape guard — no network hit.
        $component->set('pickerUrlInput', 'https://example.com/trang-san-pham')->call('previewPickerUrl')
            ->assertHasErrors('pickerUrlInput');
        Http::assertNothingSent();

        // A valid public image URL previews (the server fetched + sniffed it).
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);
        $component->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl')
            ->assertHasNoErrors()
            ->assertSet('pickerSource', 'url');
        expect($component->instance()->pickerUrlPreview)->not->toBeNull()
            ->and($component->instance()->hasUrlPick())->toBeTrue();
    });
});

it('403s a URL fetch for a view-only actor (fetch is an upload-class action)', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Http::preventStrayRequests();

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')
            ->call('previewPickerUrl')
            ->assertStatus(403);
        Http::assertNothingSent();
    });
});

it('drops an un-inserted URL preview\'s staged bytes when the modal closes', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl');

        $tempKey = $component->instance()->pickerUrlPreview['tempKey'];
        Storage::disk('r2')->assertExists($tempKey);

        $component->call('closeImagePicker');
        Storage::disk('r2')->assertMissing($tempKey); // no abandoned object left behind
    });
});

it('rate-limits URL fetches per user', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        // A fresh response per request — one shared instance would drain its body stream after the
        // first read (the streamed fetch reads to eof), making later fetches look empty.
        Http::fake(fn () => Http::response(pickerPng(), 200));

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'editor');
        // 20/min cap — the 21st distinct URL is throttled, not fetched.
        for ($i = 1; $i <= 20; $i++) {
            $component->set('pickerUrlInput', "https://93.184.216.34/a{$i}.jpg")->call('previewPickerUrl')
                ->assertHasNoErrors();
        }
        $component->set('pickerUrlInput', 'https://93.184.216.34/over.jpg')->call('previewPickerUrl')
            ->assertHasErrors('pickerUrlInput');
    });
});

it('imports a URL copy in the editor — a real master row + insert event', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl')
            ->call('insertPicked')
            ->assertDispatched('admin-editor-insert-image')
            ->assertSet('showImagePicker', false);

        expect(Media::query()->count())->toBe(1); // the copy became a library master
        $media = Media::query()->sole();
        expect([$media->width, $media->height, $media->created_by])->toBe([1, 1, $user->id]);
    });
});

it('puts a picture taken from a link into a product description from the library, never from the other server', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl')
            ->call('insertPicked')
            ->assertDispatched('admin-editor-insert-image', fn (string $name, array $params): bool => str_contains($params['url'], Media::query()->sole()->storage_key)
                && ! str_contains($params['url'], '93.184.216.34'));
    });
});

it('offers no way to keep only the link, and still takes the field a page opened earlier sends', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);

        $screen = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl');
        expect($screen->html())->toContain(e(__('media.picker_url_save_copy')))
            ->not->toMatch('/wire:[a-z.:]+="[^"]*pickerUrlSaveCopy/');

        $screen->set('pickerUrlSaveCopy', false)->call('insertPicked')->assertHasNoErrors();
        expect(Media::query()->count())->toBe(1);
    });
});

it('asks for another link when the address names a type the library does not take', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Http::fake();

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.avif')->call('previewPickerUrl')
            ->assertHasErrors('pickerUrlInput');

        Http::assertNothingSent();
    });
});

it('always imports a URL image in gallery mode (a gallery row needs a master)', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl')
            ->call('insertPicked');

        expect(Media::query()->count())->toBe(1)
            ->and($component->get('imageMediaIds'))->toHaveCount(1);
    });
});

it('keeps inserted image links working after a folder is renamed (storage_key, not slug)', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function (): void {
        $folder = MediaFolder::query()->create(['name' => 'Sản phẩm', 'slug' => 'san-pham']);
        $media = seedPickerMedia('keep', ['folder_id' => $folder->id]);
        $before = app(MediaUrlResolver::class)->url($media->storage_key, 1200);

        // Rename + reslug the folder — the image URL is derived from storage_key, never the slug.
        $folder->update(['name' => 'Danh mục mới', 'slug' => 'danh-muc-moi']);

        $after = app(MediaUrlResolver::class)->url($media->fresh()->storage_key, 1200);
        expect($after)->toBe($before)
            ->and($media->fresh()->folder_id)->toBe($folder->id); // still in the same (renamed) folder
    });
});

it('opens the detail panel for a library image and loads its alt in the site locale', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $media = seedPickerMedia('detail', ['alt' => ['vi' => 'Đồ gá phay CNC', 'en' => 'CNC milling jig']]);

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerDetail', $media->ulid);

        expect($component->get('pickerDetailUlid'))->toBe($media->ulid)
            ->and($component->get('pickerDetailAlt'))->toBe('Đồ gá phay CNC'); // site default = vi
        expect($component->instance()->mediaPickerState()['detail']?->id)->toBe($media->id);

        $component->call('closePickerDetail');
        expect($component->get('pickerDetailUlid'))->toBeNull();
    });
});

it('writes sizes in the list and the detail panel in the page language\'s format: «1,5 MB», «860 KB»', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        app()->setLocale('vi');
        $big = seedPickerMedia('lon', ['size' => 1_572_864]);
        seedPickerMedia('nho', ['size' => 880_640]);

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('setPickerView', 'list');
        $list = $component->html();

        expect($list)->toContain('1,5 MB')->toContain('860 KB')
            ->not->toContain('1.5 MB')
            ->not->toContain('0.8 MB');

        $detail = $component->call('openPickerDetail', $big->ulid)->html();
        expect($detail)->toContain(e(__('media.picker_detail_size')))
            ->and(substr_count($detail, '1,5 MB'))->toBeGreaterThanOrEqual(2); // the list row and the panel
    });
});

it('saves alt for the site locale without touching other locales (media.upload)', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $media = seedPickerMedia('alt', ['alt' => ['en' => 'keep me']]);

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerDetail', $media->ulid)
            ->set('pickerDetailAlt', '  Bàn gá khoan  ')
            ->call('savePickerDetailAlt');

        $fresh = $media->fresh();
        expect($fresh?->alt)->toBe(['en' => 'keep me', 'vi' => 'Bàn gá khoan']); // trimmed, en preserved
    });
});

it('keeps another language changed between opening the detail and saving its alt', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $media = seedPickerMedia('altrace', ['alt' => ['vi' => 'cũ', 'en' => 'old']]);

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerDetail', $media->ulid)
            ->set('pickerDetailAlt', 'Bàn gá khoan');

        // Meanwhile another editor saves the English words in the library drawer.
        $other = $media->fresh();
        $other?->update(['alt' => ['vi' => 'cũ', 'en' => 'Drilling jig']]);

        $component->call('savePickerDetailAlt')->assertHasNoErrors();

        expect($media->fresh()?->alt)->toEqual(['vi' => 'Bàn gá khoan', 'en' => 'Drilling jig']); // jsonb keeps its own key order
    });
});

it('refuses an alt text longer than the SEO hard cap and saves one at the cap', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $media = seedPickerMedia('altcap', ['alt' => ['vi' => 'giữ nguyên']]);

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerDetail', $media->ulid)
            ->set('pickerDetailAlt', str_repeat('ả', 189))
            ->call('savePickerDetailAlt');

        expect($media->fresh()?->alt)->toBe(['vi' => 'giữ nguyên']);
        $component->assertHasErrors(['pickerDetailAlt' => __('media.picker_detail_alt_too_long', ['max' => 188])])
            ->assertSeeHtml(e(__('media.picker_detail_alt_too_long', ['max' => 188])));

        $component->set('pickerDetailAlt', str_repeat('ả', 188))
            ->call('savePickerDetailAlt')
            ->assertHasNoErrors();
        expect($media->fresh()?->alt)->toBe(['vi' => str_repeat('ả', 188)]);
    });
});

it('403s saving alt without media.upload', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $media = seedPickerMedia('ro');

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerDetail', $media->ulid)
            ->set('pickerDetailAlt', 'nope')
            ->call('savePickerDetailAlt')
            ->assertStatus(403);

        expect($media->fresh()?->alt)->toBe([]);
    });
});

it('never opens the detail of another site\'s image', function (): void {
    $user = pickerManager();

    $foreign = app(Tenancy::class)->enter(2, fn (): string => seedPickerMedia('foreign2')->ulid);

    app(Tenancy::class)->enter(1, function () use ($user, $foreign): void {
        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerDetail', $foreign)
            ->assertSet('pickerDetailUlid', null); // RLS-scoped resolve → nothing
    });
});

it('shows only trashed media in the trash view and keeps live media out', function (): void {
    $user = pickerManager(['media.delete.any']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $live = seedPickerMedia('live', ['original_filename' => 'con-song.jpg']);
        $binned = seedPickerMedia('binned', ['original_filename' => 'da-xoa.jpg']);
        $binned->delete();

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')
            ->assertSet('pickerTrash', true);

        $names = $component->instance()->mediaPickerState()['page']->pluck('original_filename')->all();
        expect($names)->toBe(['da-xoa.jpg'])                       // only the trashed one
            ->and($component->instance()->mediaPickerState()['trashTotal'])->toBe(1);

        // Leaving trash for a folder returns to live media.
        $component->call('setPickerFolder', null)->assertSet('pickerTrash', false);
        expect($component->instance()->mediaPickerState()['page']->pluck('original_filename')->all())->toBe(['con-song.jpg']);
    });
});

it('restores a trashed image to its original folder', function (): void {
    $user = pickerManager(['media.delete.any']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $folder = MediaFolder::query()->create(['name' => 'Sản phẩm', 'slug' => 'san-pham']);
        $media = seedPickerMedia('r', ['folder_id' => $folder->id]);
        $media->delete();

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')
            ->call('togglePickerItem', $media->id)
            ->call('restorePickerSelection')
            ->assertSet('pickerSelected', []);

        $fresh = $media->fresh();
        expect($fresh?->trashed())->toBeFalse()
            ->and($fresh?->folder_id)->toBe($folder->id); // back where it was
    });
});

it('permanently deletes a trashed image + its R2 object (purge fires the observer)', function (): void {
    $user = pickerManager(['media.delete.any', 'media.purge']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        $media = seedPickerMedia('p', ['storage_key' => 's/library/purge-me.jpg']);
        Storage::disk('r2')->put($media->storage_key, 'bytes');
        $media->delete();

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')
            ->call('togglePickerItem', $media->id)
            ->call('purgePickerSelection');

        expect(Media::withTrashed()->whereKey($media->id)->exists())->toBeFalse(); // row gone
    });
    Storage::disk('r2')->assertMissing('s/library/purge-me.jpg'); // object gone once the purge committed
});

it('empties the whole trash but never touches live media', function (): void {
    $user = pickerManager(['media.delete.any', 'media.purge']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        $live = seedPickerMedia('keep');
        foreach (['a', 'b', 'c'] as $s) {
            seedPickerMedia("bin-{$s}")->delete();
        }

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')
            ->call('emptyPickerTrash');

        expect(Media::withTrashed()->count())->toBe(1)                 // only the live one remains
            ->and(Media::query()->whereKey($live->id)->exists())->toBeTrue();
    });
});

it('lets media.delete.any restore from the picker Trash but keeps deleting for good to media.purge', function (): void {
    $user = pickerManager(['media.delete.any']); // the editor's media rights: no media.purge

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        $a = seedPickerMedia('keep-a');
        $b = seedPickerMedia('keep-b');
        $a->delete();
        $b->delete();

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')
            ->call('togglePickerItem', $a->id)
            ->assertDontSeeHtml('$wire.purgePickerSelection()')
            ->assertDontSeeHtml('$wire.emptyPickerTrash()')
            ->assertSeeHtml('wire:click="restorePickerSelection"');

        $component->call('purgePickerSelection')->assertStatus(403);
        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')->call('emptyPickerTrash')->assertStatus(403);
        expect(Media::onlyTrashed()->count())->toBe(2); // nothing went for good

        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')->call('togglePickerItem', $a->id)->call('restorePickerSelection');
        expect($a->fresh()?->trashed())->toBeFalse();
    });
});

it('shows the delete-for-good controls in the picker Trash to media.purge', function (): void {
    $user = pickerManager(['media.delete.any', 'media.purge']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $m = seedPickerMedia('bin');
        $m->delete();

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')
            ->call('togglePickerItem', $m->id)
            ->assertSeeHtml('$wire.purgePickerSelection()')
            ->assertSeeHtml('$wire.emptyPickerTrash()');
    });
});

/**
 * A member of site 1 holding the media rights of the shipped role template of that name, plus
 * the catalog rights the picker's host (the product editor) needs to open at all.
 */
function pickerTemplateUser(string $role): User
{
    $spec = PermissionRegistry::tenantRoleTemplates('corporate')[$role]['permissions'];
    $rights = array_values(array_unique(array_merge(
        $spec === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $spec,
        ['catalog.view', 'catalog.manage'],
    )));
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $rights));

    return $user->fresh() ?? $user;
}

it('gives each shipped role exactly its picker media actions, control and server alike', function (string $role, string $action, bool $allowed): void {
    $user = pickerTemplateUser($role);

    app(Tenancy::class)->enter(1, function () use ($user, $role, $action, $allowed): void {
        Storage::fake('r2');
        // The author may delete only what they uploaded, so here the files are theirs (someone
        // else's are pinned below and in LibraryDeleteOwnAnyTest).
        $mine = $role === 'author' ? ['created_by' => $user->id] : [];
        $picker = fn () => Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');
        $see = $allowed ? 'assertSeeHtml' : 'assertDontSeeHtml';

        if ($action === 'folders') {
            $component = $picker()->{$see}("\$set('pickerNewFolderOpen', true)")
                ->set('pickerNewFolderName', 'Ảnh mới')->call('createPickerFolder');
            $allowed ? $component->assertHasNoErrors() : $component->assertStatus(403);
            expect(MediaFolder::query()->where('slug', 'anh-moi')->exists())->toBe($allowed);

            return;
        }

        if ($action === 'trash') {
            $m = seedPickerMedia('live', $mine);
            $component = $picker()->call('togglePickerItem', $m->id)
                ->{$see}('$wire.pickerBulkDelete()')
                ->call('pickerBulkDelete');
            $allowed ? $component->assertOk() : $component->assertStatus(403);
            expect(Media::onlyTrashed()->whereKey($m->id)->exists())->toBe($allowed);

            return;
        }

        $a = seedPickerMedia('bin-a', $mine);
        $b = seedPickerMedia('bin-b', $mine);
        $a->delete();
        $b->delete();

        $component = $picker()->call('openPickerTrash')->assertSet('pickerTrash', true)->call('togglePickerItem', $a->id);

        [$control, $method] = match ($action) {
            'restore' => ['wire:click="restorePickerSelection"', 'restorePickerSelection'],
            'purge' => ['$wire.purgePickerSelection()', 'purgePickerSelection'],
            'empty trash' => ['$wire.emptyPickerTrash()', 'emptyPickerTrash'],
        };
        $component->{$see}($control)->call($method);
        $allowed ? $component->assertOk() : $component->assertStatus(403);

        [$restored, $purged] = match ($action) {
            'restore' => [$allowed ? 1 : 0, 0],
            'purge' => [0, $allowed ? 1 : 0],
            'empty trash' => [0, $allowed ? 2 : 0],
        };
        expect(Media::query()->count())->toBe($restored)
            ->and(Media::onlyTrashed()->count())->toBe(2 - $restored - $purged);
    });
})->with([
    'author · folders' => ['author', 'folders', false],
    'author · trash' => ['author', 'trash', true],
    'author · restore' => ['author', 'restore', true],
    'author · purge' => ['author', 'purge', false],
    'author · empty trash' => ['author', 'empty trash', false],
    'editor · folders' => ['editor', 'folders', false],
    'editor · trash' => ['editor', 'trash', true],
    'editor · restore' => ['editor', 'restore', true],
    'editor · purge' => ['editor', 'purge', false],
    'editor · empty trash' => ['editor', 'empty trash', false],
    'admin · folders' => ['admin', 'folders', true],
    'admin · trash' => ['admin', 'trash', true],
    'admin · restore' => ['admin', 'restore', true],
    'admin · purge' => ['admin', 'purge', true],
    'admin · empty trash' => ['admin', 'empty trash', true],
    'owner · folders' => ['owner', 'folders', true],
    'owner · trash' => ['owner', 'trash', true],
    'owner · restore' => ['owner', 'restore', true],
    'owner · purge' => ['owner', 'purge', true],
    'owner · empty trash' => ['owner', 'empty trash', true],
]);

it('shows the author only their own files in the picker Trash, and someone else\'s stays trashed', function (): void {
    $user = pickerTemplateUser('author');

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $theirs = seedPickerMedia('bin');
        $theirs->delete();

        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->assertSeeHtml('wire:click="openPickerTrash"')
            ->call('openPickerTrash')->assertSet('pickerTrash', true)
            ->assertDontSee('anh-bin.jpg')
            ->set('pickerSelected', [$theirs->id])->call('restorePickerSelection');
        expect(Media::onlyTrashed()->count())->toBe(1);
    });
});

it('403s restore/purge/empty without a delete right', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $media = seedPickerMedia('nope');
        $media->delete();

        // The trash view itself is refused to this actor; a forged selection still cannot restore.
        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->set('pickerSelected', [$media->id])
            ->call('restorePickerSelection')->assertStatus(403);

        expect($media->fresh()?->trashed())->toBeTrue(); // untouched
    });
});

it('403s opening the trash view without a delete right and lists nothing trashed', function (): void {
    $user = pickerManager(['media.upload']); // may view + upload, may not delete

    app(Tenancy::class)->enter(1, function () use ($user): void {
        seedPickerMedia('an')->delete();
        seedPickerMedia('live'); // one live file, so the count below tells live from trashed

        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->call('openPickerTrash')->assertStatus(403);

        // The library this actor does see holds no trashed file, and not even the trash count.
        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');
        expect($component->instance()->pickerTrash)->toBeFalse()
            ->and($component->instance()->mediaPickerState()['page']->total())->toBe(1)
            ->and($component->instance()->mediaPickerState()['trashTotal'])->toBe(0);
    });
});

it('refuses a client write that switches on the trash view (locked property)', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        seedPickerMedia('an')->delete();

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');

        expect(fn () => $component->set('pickerTrash', true))->toThrow(CannotUpdateLockedPropertyException::class);
        expect($component->instance()->pickerTrash)->toBeFalse();
    });
});

it('refuses the trash list itself when the trash flag is on without a delete right (defence in depth)', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        seedPickerMedia('an')->delete();

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');
        $component->instance()->pickerTrash = true; // as if a future server path forgot the gate

        expect(fn () => $component->instance()->mediaPickerState())
            ->toThrow(HttpException::class);
    });
});

it('refuses selecting a trashed file when the trash flag is on without a delete right', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $binned = seedPickerMedia('an');
        $binned->delete();

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');
        $component->instance()->pickerTrash = true; // as if a future server path forgot the gate

        expect(fn () => $component->instance()->togglePickerItem($binned->id))
            ->toThrow(HttpException::class);
    });
});

it('refuses a pasted-URL copy that would take a trashed file out of the Trash without a delete right', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);
        $binned = seedPickerMedia('png', ['hash' => hash('sha256', pickerPng()), 'mime' => 'image/png']);
        $binned->delete();

        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl')
            ->call('insertPicked')
            ->assertHasErrors(['pickerUrlInput'])
            ->assertSee(__('media.err_in_trash'))
            ->assertNotDispatched('admin-editor-insert-image')
            ->assertSet('imageMediaIds', []);

        expect($binned->fresh()?->trashed())->toBeTrue();
    });
});

it('drops a refused URL preview so a second insert does not hit the deleted staged bytes', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);
        $binned = seedPickerMedia('png', ['hash' => hash('sha256', pickerPng()), 'mime' => 'image/png']);
        $binned->delete();

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl');
        $tempKey = $component->instance()->pickerUrlPreview['tempKey'];

        $component->call('insertPicked')
            ->assertSee(__('media.err_in_trash'))
            ->assertSet('pickerUrlPreview', null)
            ->assertSet('pickerUrlInput', 'https://93.184.216.34/a.jpg'); // kept, so a re-preview is one tap
        Storage::disk('r2')->assertMissing($tempKey);

        $component->call('insertPicked')
            ->assertDontSee(__('media.err_upload_missing'))
            ->assertSet('imageMediaIds', []);
    });
});

it('restores a trashed file from a pasted-URL copy for someone holding media.delete.any', function (): void {
    $user = pickerManager(['media.upload', 'media.delete.any']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);
        $binned = seedPickerMedia('png', ['hash' => hash('sha256', pickerPng()), 'mime' => 'image/png']);
        $binned->delete();

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl')
            ->call('insertPicked')
            ->assertHasNoErrors();

        expect($binned->fresh()?->trashed())->toBeFalse()
            ->and($component->get('imageMediaIds'))->toBe([$binned->id]);
    });
});

it('403s the device upload pane for a view-only actor', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('openPickerSource', 'device') // writes real media → needs media.upload
            ->assertStatus(403);
    });
});

it('opens the device pane with media.upload and lands on the library after a batch', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('openPickerSource', 'device')
            ->assertSet('pickerSource', 'device')
            ->dispatch('media-uploaded')                 // the island fires this after register
            ->assertSet('pickerTab', 'library')
            ->assertSet('pickerSource', null);
    });
});

it('keeps the device pane open when a file of the batch failed, so its reason stays in view', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('openPickerSource', 'device')
            ->dispatch('media-uploaded', failed: 2)
            ->assertSet('pickerSource', 'device')
            ->dispatch('media-uploaded', failed: 0)
            ->assertSet('pickerTab', 'library')
            ->assertSet('pickerSource', null);
    });
});

it('gives the device pane the upload list: a plain sentence per refusal and the row labels', function (): void {
    $user = pickerManager(['media.upload']);
    app()->setLocale('vi');

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $html = Livewire::actingAs($user)->test(Library::class)
            ->call('openUpload')
            ->call('openPickerSource', 'device')
            ->assertSet('pickerSource', 'device')
            ->html();

        expect(preg_match('/data-msgs="([^"]*)"/', $html, $m))->toBe(1);
        $msgs = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        // what the board says for each refusal a device upload can meet; the size limit comes from the upload rule
        expect(array_keys($msgs))->toBe(['unsupported_type', 'unsupported_svg', 'too_large', 'resize_failed', 'image_too_large', 'file_invalid',
            'upload_session_invalid', 'upload_missing', 'storage_failed', 'unexpected'])
            ->and($msgs['too_large'])->toBe('Tệp nặng :size, quá mức 10 MB. Hãy nén ảnh hoặc giảm kích thước rồi tải lên lại.')
            ->and($msgs['storage_failed'])->toBe('Chưa lưu được tệp — không phải lỗi của bạn. Bấm Thử lại sau ít phút.');

        expect(preg_match('/data-labels="([^"]*)"/', $html, $m))->toBe(1);
        $labels = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        expect($labels)->toMatchArray(['retry' => 'Thử lại', 'failed' => 'Chưa tải được', 'stop' => 'Dừng tải :name',
            'headErr' => ':n tệp chưa tải được', 'meta' => ':size · :w × :h điểm ảnh · đã vào Thư viện'])
            ->and($html)->toContain('data-up-summary', 'Ẩn tệp đã xong', 'template data-icon="retry"');
    });
});

it('shows the uploader and every product/post using the image in the detail panel', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $media = seedPickerMedia('used', ['created_by' => $user->id, 'storage_key' => 's/library/used.jpg']);

        $product = Product::query()->create(['status' => 'published']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá phay CNC', 'slug' => 'do-ga-phay']);
        ProductImage::query()->create(['product_id' => $product->id, 'media_id' => $media->id, 'position' => 0]);

        $entry = Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $media->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Bài giới thiệu', 'slug' => 'bai-gt', 'status' => 'published']);

        $component = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'gallery')
            ->call('openPickerDetail', $media->ulid);

        $state = $component->instance()->mediaPickerState();
        expect($state['detailUploader'])->toBe($user->name)
            ->and(collect($state['detailUsages'])->pluck('label')->all())->toContain('Đồ gá phay CNC', 'Bài giới thiệu')
            ->and(collect($state['detailUsages'])->pluck('kind')->all())->toContain('product', 'post');
    });
});

it('filters used vs unused across product galleries and entry covers', function (): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $inGallery = seedPickerMedia('g', ['storage_key' => 's/library/g.jpg']);
        $asCover = seedPickerMedia('c', ['storage_key' => 's/library/c.jpg']);
        $unused = seedPickerMedia('n', ['storage_key' => 's/library/n.jpg', 'original_filename' => 'chua-dung.jpg']);

        $product = Product::query()->create(['status' => 'published']);
        ProductImage::query()->create(['product_id' => $product->id, 'media_id' => $inGallery->id, 'position' => 0]);
        Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $asCover->id, 'meta' => []]);

        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');

        $component->set('pickerType', 'used');
        expect($component->instance()->mediaPickerState()['page']->pluck('id')->all())
            ->toContain($inGallery->id, $asCover->id)->not->toContain($unused->id);

        $component->set('pickerType', 'unused');
        expect($component->instance()->mediaPickerState()['page']->pluck('id')->all())
            ->toContain($unused->id)->not->toContain($inGallery->id, $asCover->id);
    });
});

it('translates every picker string in all four admin languages', function (): void {
    $vi = json_decode((string) file_get_contents(lang_path('vi.json')), true, 512, JSON_THROW_ON_ERROR);
    $pickerKeys = array_filter(array_keys($vi), fn (string $k): bool => str_starts_with($k, 'media.picker_'));
    expect($pickerKeys)->not->toBeEmpty();

    foreach (['en', 'ja', 'zh'] as $locale) {
        $pack = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true, 512, JSON_THROW_ON_ERROR);
        $missing = array_values(array_diff($pickerKeys, array_keys($pack)));
        expect($missing)->toBe([]);
    }
});

it('refuses a client-written URL preview, so closing the picker cannot delete another site\'s file', function (): void {
    $user = pickerManager();
    Storage::fake('r2');
    $foreign = 'b/library/logo-ab12.png';
    Storage::disk('r2')->put($foreign, pickerPng());

    app(Tenancy::class)->enter(1, function () use ($user, $foreign): void {
        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery');

        expect(fn () => $component->set('pickerUrlPreview', [
            'tempKey' => $foreign, 'url' => 'https://example.com/x.png', 'filename' => 'x.png',
            'mime' => 'image/png', 'size' => 10, 'width' => null, 'height' => null,
        ]))->toThrow(CannotUpdateLockedPropertyException::class);

        $component->call('closeImagePicker');
    });

    Storage::disk('r2')->assertExists($foreign);
});

it('counts a category picture as in use, in the detail list and in the used / unused filter', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $picture = seedPickerMedia('cat', ['storage_key' => 's/library/cat.jpg']);
        $free = seedPickerMedia('free', ['storage_key' => 's/library/free.jpg']);
        Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'cover_media_id' => $picture->id])
            ->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);   // no picture: NOT IN still works

        $locator = app(MediaUsageLocator::class);
        $used = Media::query();
        $locator->constrain($used, true);
        $unused = Media::query();
        $locator->constrain($unused, false);

        expect($locator->usagesFor($picture, 'vi'))->toBe([['kind' => 'category', 'role' => 'cover', 'label' => 'Tin tức', 'url' => route('admin.taxonomies.index')]])
            ->and($used->pluck('id')->all())->toBe([$picture->id])
            ->and($unused->pluck('id')->all())->toBe([$free->id]);
    });
});

it('names a use with no name in the asked language in plain words, never by its row number', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $picture = seedPickerMedia('cat', ['storage_key' => 's/library/cat.jpg']);
        Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'cover_media_id' => $picture->id])
            ->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $picture->id, 'meta' => []]);

        $labels = array_column(app(MediaUsageLocator::class)->usagesFor($picture, 'en'), 'label', 'kind');

        expect($labels)->toBe(['post' => __('entries.untitled'), 'category' => __('catalog.untitled')])
            ->and(implode(' ', $labels))->not->toContain('#');
    });
});

it('names the two own sources as board 13 does: «Ảnh trong máy» and «Chụp ảnh», the device pane titled the same', function (): void {
    $user = pickerManager(['media.upload']);
    app()->setLocale('vi');
    $label = fn (string $html, string $key): string => trim((string) HTMLDocument::createFromString($html, LIBXML_NOERROR)
        ->querySelector('button[data-mp-big="'.$key.'"]')?->textContent);

    app(Tenancy::class)->enter(1, function () use ($user, $label): void {
        $page = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('setPickerTab', 'upload')
            ->assertSet('pickerTab', 'upload');
        $sources = $page->html();
        expect($label($sources, 'device'))->toBe('Ảnh trong máy')
            ->and($label($sources, 'camera'))->toBe('Chụp ảnh');

        $pane = $page->call('openPickerSource', 'device')->html();
        expect(HTMLDocument::createFromString($pane, LIBXML_NOERROR)->querySelector('[data-picker-root]')?->textContent)->toContain('Ảnh trong máy')
            ->not->toContain('Thiết bị của tôi');
    });
});

it('draws board 13\'s source screen: two big buttons, the narrow-box line and only the five clouds in the grid', function (): void {
    $user = pickerManager(['media.upload']);
    app()->setLocale('vi');

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $html = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('setPickerTab', 'upload')
            ->html();
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $device = $doc->querySelector('button[data-mp-big="device"]');
        $camera = $doc->querySelector('button[data-mp-big="camera"]');
        expect($device?->getAttribute('wire:click'))->toBe("openPickerSource('device')")
            ->and($camera?->getAttribute('wire:click'))->toBe("openPickerSource('camera')")
            ->and($device?->hasAttribute('disabled'))->toBeFalse()
            ->and($camera?->hasAttribute('disabled'))->toBeFalse()
            // the two buttons come before the drop block, and the line under them is the board's
            ->and($doc->querySelector('.mp-mob > button[data-mp-big="device"] + button[data-mp-big="camera"]'))->not->toBeNull()
            ->and(trim((string) $doc->querySelector('.mp-mob > .mp-mobnote')?->textContent))->toBe('Hoặc lấy từ nguồn khác bên dưới')
            ->and(trim((string) $doc->querySelector('.mp-dnd')?->textContent))->toContain('Kéo & thả ảnh vào đây', 'hoặc lấy từ nguồn khác bên dưới')
            ->and($html)->not->toContain('quickInput')
            ->and($html)->not->toContain('chọn tệp');

        // the grid is announced as the list «Nguồn ảnh»: one list item per cloud, each an inert button
        $grid = $doc->querySelector('.mp-srcstrip');
        $items = iterator_to_array($doc->querySelectorAll('.mp-srcstrip > [role="listitem"]'));
        expect($grid?->getAttribute('role'))->toBe('list')
            ->and($grid?->getAttribute('aria-label'))->toBe('Nguồn ảnh')
            ->and($grid?->children->length)->toBe(count($items))
            ->and(array_map(fn ($i): string => (string) $i->getAttribute('wire:key'), $items))
            ->toBe(['mp-src-dropbox', 'mp-src-gdrive', 'mp-src-onedrive', 'mp-src-unsplash', 'mp-src-box'])
            ->and(array_map(fn ($i): bool => (bool) $i->firstElementChild?->matches('button[disabled]'), $items))
            ->toBe(array_fill(0, 5, true));
    });
});

it('refuses the «Chụp ảnh» pane to a view-only actor (a shot writes real media)', function (): void {
    $user = pickerManager(); // media.view only

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('openPickerSource', 'camera')
            ->assertStatus(403);
    });
});

it('opens the «Chụp ảnh» pane with the board\'s viewfinder, buttons and script hooks, and the uploader it hands shots to still reports to the library', function (): void {
    $user = pickerManager(['media.upload']);
    app()->setLocale('vi');

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->call('setPickerTab', 'upload')
            ->call('openPickerSource', 'camera')
            ->assertSet('pickerSource', 'camera');
        $doc = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
        $pane = $doc->querySelector('[data-picker-camera]');

        expect($pane?->getAttribute('x-data'))->toBe('pickerCamera')
            ->and($pane?->hasAttribute('wire:ignore'))->toBeTrue()
            ->and(trim((string) $doc->querySelector('[data-cam-wait] > span')?->textContent))->toBe('Đang xem trước máy ảnh…')
            ->and($doc->querySelector('[data-cam-switch]')?->getAttribute('aria-label'))->toBe('Đổi camera')
            ->and($doc->querySelector('[data-cam-shoot]')?->getAttribute('aria-label'))->toBe('Chụp')
            ->and($doc->querySelector('[data-cam-shoot]')?->getAttribute('class'))->toContain('mp-cam-shoot')
            ->and($doc->querySelector('button[aria-label="Bộ đếm giờ"]')?->hasAttribute('disabled'))->toBeTrue()
            ->and(trim((string) $doc->querySelector('.mp-cam-shots-h')?->textContent))->toBe('Ảnh đã chụp')
            // the hooks resources/js/media-picker-camera.js reads; until the camera is on, the live
            // badge and the video stay hidden and «Đổi camera» is off (it turns on with 2+ cameras)
            ->and($doc->querySelector('[data-picker-camera] video[data-cam-video][playsinline][muted]')?->hasAttribute('hidden'))->toBeTrue()
            ->and($doc->querySelector('[data-picker-camera] [data-cam-live]')?->hasAttribute('hidden'))->toBeTrue()
            ->and($doc->querySelector('[data-picker-camera] [data-cam-wait][role="status"]'))->not->toBeNull()
            ->and($doc->querySelector('[data-picker-camera] button[data-cam-switch]')?->hasAttribute('disabled'))->toBeTrue()
            ->and($doc->querySelector('[data-picker-camera] [data-cam-shots]')?->hasAttribute('hidden'))->toBeTrue()
            ->and($doc->querySelector('[data-picker-camera] [data-cam-row] > button[data-cam-add]'))->not->toBeNull()
            // the pane sits inside the picker root whose `shut` the island watches to turn the camera off
            ->and($doc->querySelector('[data-picker-root] [data-picker-camera]'))->not->toBeNull();

        // one state at a time, the live one first; each with the board's words and buttons
        $text = fn (string $selector): string => trim((string) preg_replace('/\s+/u', ' ', (string) $doc->querySelector($selector)?->textContent));
        $hidden = [];
        foreach ($doc->querySelectorAll('[data-picker-camera] > [data-cam-state]') as $state) {
            $hidden[$state->getAttribute('data-cam-state')] = $state->hasAttribute('hidden');
        }
        expect($hidden)->toBe(['live' => false, 'shot' => true, 'denied' => true, 'busy' => true, 'none' => true])
            ->and($doc->querySelector('[data-cam-add]')?->getAttribute('aria-label'))->toBe('Chụp thêm ảnh')
            ->and($text('[data-cam-state="shot"]'))->toBe('Ảnh vừa chụp Ảnh sẽ tải lên Thư viện như ảnh chọn từ máy (cùng giới hạn 10 MB và cùng bước kiểm tra). Chưa gửi được ảnh. Mạng có thể vừa chập chờn. Ảnh vừa chụp vẫn còn — bấm «Dùng ảnh này» để gửi lại. Chụp lại Dùng ảnh này')
            ->and($text('[data-cam-state="shot"] button[data-cam-retake]'))->toBe('Chụp lại')
            ->and($text('[data-cam-state="shot"] button[data-cam-use]'))->toBe('Dùng ảnh này')
            ->and($doc->querySelector('[data-cam-state="shot"] img[data-cam-photo]'))->not->toBeNull()
            ->and($text('[data-cam-state="denied"] > [role="alert"]'))->toBe('Chưa được dùng máy ảnh Trình duyệt đang chặn máy ảnh cho trang này. Bấm biểu tượng ổ khóa cạnh địa chỉ trang, chọn cho phép Máy ảnh rồi bấm Thử lại. Hoặc chọn ảnh có sẵn trong máy. Thử lại Ảnh trong máy')
            ->and($text('[data-cam-state="denied"] button[data-cam-retry]'))->toBe('Thử lại')
            ->and($doc->querySelector('[data-cam-state="shot"] [data-cam-send-err][role="alert"]')?->hasAttribute('hidden'))->toBeTrue()
            ->and($text('[data-cam-state="shot"] [data-cam-send-err] b'))->toBe('Chưa gửi được ảnh.')
            ->and($text('[data-cam-state="busy"] > [role="alert"]'))->toBe('Chưa mở được máy ảnh Máy ảnh đang được ứng dụng khác dùng (ví dụ Zalo, Zoom hoặc Google Meet) hoặc chưa sẵn sàng. Tắt ứng dụng đó rồi bấm Thử lại. Hoặc chọn ảnh có sẵn trong máy. Thử lại Ảnh trong máy')
            ->and($text('[data-cam-state="busy"] button[data-cam-retry]'))->toBe('Thử lại')
            ->and($text('[data-cam-state="none"] > [role="status"]'))->toBe('Máy này không có máy ảnh Không tìm thấy máy ảnh trên thiết bị. Chụp bằng điện thoại rồi chọn «Ảnh trong máy», hoặc lấy ảnh từ nguồn khác. Ảnh trong máy');
        foreach (['denied', 'busy', 'none'] as $state) {
            expect($text('[data-cam-state="'.$state.'"] button[wire\\:click="openPickerSource(\'device\')"]'))->toBe('Ảnh trong máy');
        }

        // the island hands the shot to the device pane's uploader, which reports the batch as usual
        $page->call('openPickerSource', 'device')
            ->assertSet('pickerSource', 'device')
            ->dispatch('media-uploaded')
            ->assertSet('pickerTab', 'library')
            ->assertSet('pickerSource', null);
    });
});

it('lets the «Ảnh trong máy» pane of a picture field take, and name, pictures only', function (string $mode): void {
    app()->setLocale('vi');
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user, $mode): void {
        $html = Livewire::actingAs($user)->test(Editor::class)
            ->call('openImagePicker', $mode)
            ->call('setPickerTab', 'upload')
            ->call('openPickerSource', 'device')
            ->html();
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $images = array_values(array_filter(array_keys(UploadMedia::MIME_EXT), fn (string $mime): bool => str_starts_with($mime, 'image/')));

        expect($doc->querySelector('input[data-input]')?->getAttribute('accept'))->toBe(implode(',', $images))
            ->and($doc->querySelector('[data-picker-uploader]')?->getAttribute('data-allowed'))->toBe(implode(',', $images))
            ->and($doc->querySelector('[data-drop]')?->textContent)->toContain('JPG, PNG, WebP hoặc GIF · tối đa 10 MB mỗi tệp')->not->toContain('PDF')
            ->and(trim((string) $doc->querySelector('[data-drop] > button[type="button"][disabled]')?->textContent))->toBe(__('media.picker_device_browse')) // its island opens it
            ->and($doc->querySelector('[data-picker-uploader]')?->getAttribute('data-msgs'))->not->toContain('PDF')
            ->and(trim((string) $doc->querySelector('[data-rz-hint="on"]')?->textContent))->toBe('JPG, PNG, WebP hoặc GIF · ảnh lớn được tự thu nhỏ · GIF và ảnh động tối đa 10 MB')
            ->and($doc->querySelector('#mp-rz-note')?->textContent)->toEndWith('Ảnh động giữ nguyên.')->not->toContain('PDF');
    });
})->with(['editor', 'single', 'gallery']);

it('draws «Tự thu nhỏ ảnh lớn» on, between the drop zone and the upload list, and says what it does', function (): void {
    app()->setLocale('vi');
    $user = pickerManager(['media.upload']);
    preg_match('/MAX_WIDTH = (\d+);/', (string) file_get_contents(resource_path('js/media-shrink.js')), $width);

    app(Tenancy::class)->enter(1, function () use ($user, $width): void {
        $html = Livewire::actingAs($user)->test(Library::class)
            ->call('openUpload')
            ->call('openPickerSource', 'device')
            ->html();
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $switch = $doc->querySelector('[data-picker-uploader][wire\\:ignore] [data-drop] ~ .mp-rz > button[data-rz]');

        expect($switch?->getAttribute('role'))->toBe('switch')
            ->and($switch?->getAttribute('aria-checked'))->toBe('true')
            ->and($switch?->hasAttribute('disabled'))->toBeTrue() // until the uploader's code hears a press
            ->and($switch?->hasAttribute('wire:click'))->toBeFalse()
            ->and(trim((string) $switch?->textContent))->toBe('Tự thu nhỏ ảnh lớn')
            ->and($switch?->getAttribute('aria-describedby'))->toBe('mp-rz-note')
            ->and($doc->querySelector('.mp-rz ~ .mp-upwrap'))->not->toBeNull()
            // the width said is the width the browser makes pictures
            ->and(trim((string) $doc->querySelector('#mp-rz-note')?->textContent))
            ->toBe("Ảnh JPG, PNG, WebP rộng hơn {$width[1]} điểm ảnh hoặc nặng hơn 10 MB được thu về rộng tối đa {$width[1]} điểm ảnh nếu nhờ vậy nhẹ hơn; giữ nguyên tỉ lệ, không cắt ảnh. Ảnh động và PDF giữ nguyên.")
            ->and(trim((string) $doc->querySelector('[data-rz-hint="on"]')?->textContent))->toBe('JPG, PNG, WebP, GIF hoặc PDF · ảnh lớn được tự thu nhỏ · GIF, PDF và ảnh động tối đa 10 MB')
            ->and($doc->querySelector('[data-rz-hint="off"]')?->hasAttribute('hidden'))->toBeTrue()
            ->and(json_decode((string) $doc->querySelector('[data-picker-uploader]')?->getAttribute('data-msgs'), true)['resize_failed'])
            ->toBe('Ảnh này quá lớn nên trình duyệt không thu nhỏ được. Hãy giảm kích thước ảnh trên máy xuống dưới 10 MB rồi tải lên lại.');
    });
});

it('lets the library page’s upload pane take, and name, every type the server accepts', function (): void {
    app()->setLocale('vi');
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $html = Livewire::actingAs($user)->test(Library::class)
            ->call('openUpload')
            ->call('openPickerSource', 'device')
            ->html();
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        expect($doc->querySelector('input[data-input]')?->getAttribute('accept'))->toBe(implode(',', array_keys(UploadMedia::MIME_EXT)))
            ->and($doc->querySelector('[data-drop]')?->textContent)->toContain('JPG, PNG, WebP, GIF hoặc PDF · tối đa 10 MB mỗi tệp');
    });
});

it('opens a pane on the library page for every source that can be pressed there', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = Livewire::actingAs($user)->test(Library::class)->call('openUpload');
        $doc = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
        $sources = [];
        foreach ($doc->querySelectorAll('[data-upload-folder] button:not([disabled])') as $button) {
            if (preg_match('/^openPickerSource\(\'(\w+)\'\)$/', (string) $button->getAttribute('wire:click'), $m) === 1) {
                $sources[] = $m[1];
            }
        }
        expect($sources)->toBe(['device', 'camera']); // no cloud source is ready here

        foreach (['device' => '[data-picker-uploader]', 'camera' => '[data-picker-camera]'] as $source => $pane) {
            $opened = HTMLDocument::createFromString($page->call('openPickerSource', $source)->html(), LIBXML_NOERROR);
            expect($opened->querySelector('[data-upload-folder] '.$pane))->not->toBeNull($source)
                ->and($opened->querySelector('[data-mp-big]'))->toBeNull($source)
                // a kept island (wire:ignore) gives way to another one only when each has a key of its own
                ->and($opened->querySelector($pane)?->getAttribute('wire:key'))->toBe('mp-'.$source)
                ->and($opened->querySelector($pane)?->getAttribute('data-unloaded'))->toBe(__('media.drive_err_stopped'));
            $back = HTMLDocument::createFromString($page->call('backToPickerSources')->html(), LIBXML_NOERROR);
            expect($back->querySelector($pane))->toBeNull($source)
                ->and($back->querySelector('[data-mp-big="camera"]'))->not->toBeNull($source);
        }
    });
});

it('draws the grid and the list as one listbox of options named by ulid, with one Tab stop', function (string $view, string $mode, string $multi): void {
    $user = pickerManager();

    app(Tenancy::class)->enter(1, function () use ($user, $view, $mode, $multi): void {
        $first = seedPickerMedia('mot', ['created_at' => now()->subMinute()]);
        $second = seedPickerMedia('hai');

        $page = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', $mode)
            ->call('setPickerView', $view)->call('togglePickerItem', $first->id);
        $doc = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
        $wrap = $doc->querySelector('[x-data="bsPickList"]');
        $box = $wrap?->querySelector('[role="listbox"]');
        $options = $doc->querySelectorAll('[x-data="bsPickList"] > [role="listbox"] > [role="option"]');

        expect($box?->getAttribute('aria-multiselectable'))->toBe($multi)
            ->and($box?->getAttribute('aria-label'))->toBe(__('media.picker_'.$view.'_label'))
            ->and($options->length)->toBe(2)
            ->and($options->item(0)?->getAttribute('data-mpid'))->toBe($second->ulid)
            ->and($options->item(0)?->getAttribute('aria-selected'))->toBe('false')
            ->and($options->item(1)?->getAttribute('aria-selected'))->toBe('true')
            ->and($options->item(1)?->getAttribute('wire:click'))->toBe("togglePickerItem({$first->id})")
            ->and($wrap?->querySelectorAll('[tabindex="0"]')->length)->toBe(2) // the option and its «Chi tiết»
            ->and($doc->querySelectorAll('[role="listbox"] > [role="option"][tabindex="0"]')->length)->toBe(1)
            // an option holds no control (axe nested-interactive), the listbox nothing but options
            ->and($box?->querySelectorAll('button, a, input')->length)->toBe(0)
            ->and($wrap?->querySelectorAll('button[data-mp-of="'.$second->ulid.'"][tabindex="0"]')->length)->toBe(1);
        if ($view === 'list') {
            // one title cell per row cell, the «Chi tiết» place included, or the titles stand beside their columns
            expect($wrap?->previousElementSibling?->childElementCount)->toBe($options->item(0)?->childElementCount);
        }
    });
})->with([
    'grid, several' => ['grid', 'gallery', 'true'],
    'grid, one' => ['grid', 'single', 'false'],
    'list, several' => ['list', 'gallery', 'true'],
    'list, one' => ['list', 'editor', 'false'],
]);

it('keeps size and dimensions under the name for a narrow list at a larger text size', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        seedPickerMedia('photo', ['width' => 4032, 'height' => 3024, 'size' => 1_000_000]);
        seedPickerMedia('no-size', ['width' => null, 'height' => null, 'size' => 1_000_000, 'storage_key' => 's/library/no-size.jpg']);

        $html = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->call('setPickerView', 'list')->html();
        $rows = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.mp-rows [role="option"]');
        $lines = [];
        foreach ($rows as $row) {
            // the two columns the narrow list hides, and the line that takes their place
            expect($row->querySelectorAll('.mp-more-col')->length)->toBe(2);
            $lines[] = trim((string) $row->querySelector('.mp-more-sub')?->textContent);
        }

        expect($lines)->toEqualCanonicalizing(['977 KB · 4032 × 3024', '977 KB']);
    });

    expect((string) file_get_contents(resource_path('css/admin-upload.css')))
        ->toMatch('/@container \(width < 40rem\) \{[^@]*\.mp-more-col \{ display: none; \}[^@]*\.mp-more-sub \{ display: block; \}/');
});

it('fetches no picture by its address and counts none while no place for a long wait is free, and keeps the address', function (string $taken): void {
    $user = pickerManager(['media.upload']);
    $held = leaveNoWaitingPlace(1, $taken);

    app(Tenancy::class)->enter(1, function () use ($user, $held): void {
        Storage::fake('r2');
        Http::fake(['https://93.184.216.34/a.jpg' => Http::response(pickerPng(), 200)]);
        $component = Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://93.184.216.34/a.jpg')->call('previewPickerUrl')
            ->assertHasErrors(['pickerUrlInput' => __('media.picker_url_busy')])
            ->assertSet('pickerUrlInput', 'https://93.184.216.34/a.jpg')->assertSet('pickerUrlPreview', null);
        Http::assertNothingSent();
        expect(RateLimiter::attempts('media:url-preview:'.$user->id))->toBe(0);

        array_walk($held, WaitingPlaces::giveBack(...));
        $component->call('previewPickerUrl')->assertHasNoErrors()->assertSet('pickerSource', 'url');
        expect(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES);
    });
})->with(['all', 'own']);

it('says that a picture took too long, keeps its address, stores nothing and gives its place back', function (): void {
    $user = pickerManager(['media.upload']);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Storage::fake('r2');
        Http::preventStrayRequests();
        app()->instance(ExternalImageFetcher::class, new class(app(CurrentSite::class)) extends ExternalImageFetcher
        {
            public const int SECONDS = 1;

            protected function resolveHostIps(string $host): array
            {
                usleep(1_100_000);    // a lookup that outlasts the limit

                return ['93.184.216.34'];
            }
        });
        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'editor')
            ->set('pickerUrlInput', 'https://anh.vi-du.test/a.jpg')->call('previewPickerUrl')
            ->assertHasErrors(['pickerUrlInput' => __('media.err_fetch_slow')])
            ->assertSet('pickerUrlInput', 'https://anh.vi-du.test/a.jpg')->assertSet('pickerUrlPreview', null);

        Http::assertNothingSent();
        expect(Storage::disk('r2')->allFiles())->toBe([])
            ->and(freeWaitingPlaces())->toBe(WaitingPlaces::PLACES);
    });
});
