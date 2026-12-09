<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\VideoEmbed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * P1 slice-2a — the catalog product editor: a structured form (no block-engine) persisting the
 * product row + its default-locale translation + the product_cat pivot, every row stamped with
 * the current site_id (§2). Create/edit are gated by catalog.manage at the route AND by
 * CatalogPolicy in mount (the livewire/update endpoint bypasses route middleware). Uniqueness
 * (slug per locale, sku per site) is validated app-side so the partial UNIQUE(site_id, sku)
 * index never surfaces as a raw 500.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** Seed a localized product_cat category in the CURRENT site context; returns its id. */
function seedProductCategory(string $slug = 'do-ga', string $name = 'Đồ gá'): int
{
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);

    return $category->id;
}

/** Seed a live library image in the CURRENT site context; returns its id. */
function seedCatalogMedia(string $suffix = 'a'): int
{
    $media = Media::query()->create([
        'collection' => 'library',
        'slug' => "anh-{$suffix}",
        'hash' => str_repeat($suffix, 64),
        'storage_key' => "s/library/anh-{$suffix}.png",
        'disk' => 'r2',
        'mime' => 'image/png',
        'size' => 1024,
    ]);

    return $media->id;
}

it('opens the create and edit routes to who may see products — the form to change, to read only, or the no-permission card', function (): void {
    $manager = User::factory()->create();
    $viewer = User::factory()->create();
    $nobody = User::factory()->create();

    $ulid = app(Tenancy::class)->enter(1, function () use ($manager, $viewer, $nobody): string {
        grantRole($manager, 'cat-manager', ['catalog.view', 'catalog.manage']);
        grantRole($viewer, 'cat-viewer', ['catalog.view']);
        grantRole($nobody, 'cat-none', ['media.view']);

        return Product::query()->create(['status' => 'draft'])->ulid;
    });

    // 200s also prove the component is registered with Livewire (an unregistered
    // admin component renders as a 500 "Unable to find component").
    $this->actingAs($manager->fresh())->get('http://a.test/admin/catalog/create')->assertOk()->assertSee('Thêm sản phẩm');
    $this->actingAs($manager->fresh())->get("http://a.test/admin/catalog/{$ulid}/edit")->assertOk()->assertSee('Sửa sản phẩm')->assertDontSee('Chỉ được xem.');
    // only the right to see products: adding one is the no-permission card, a product is read only
    $this->actingAs($viewer->fresh())->get('http://a.test/admin/catalog/create')->assertOk()->assertSee('Bạn chưa được thêm sản phẩm')->assertSee('“cat-viewer”', false);
    $this->actingAs($viewer->fresh())->get("http://a.test/admin/catalog/{$ulid}/edit")->assertOk()
        ->assertSee('Xem sản phẩm')->assertSee('Chỉ được xem.')->assertDontSee('wire:click="publish"', false)->assertDontSee('data-guide="trash"', false);
    $this->actingAs($nobody->fresh())->get("http://a.test/admin/catalog/{$ulid}/edit")->assertOk()->assertSee('Bạn chưa được xem sản phẩm');
});

it('refuses every write of a member who may only see products, on the server (the update endpoint skips route middleware)', function (string $call, array $args): void {
    $viewer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($viewer, $call, $args): void {
        grantRole($viewer, 'cat-viewer', ['catalog.view', 'media.view']);
        $category = seedProductCategory();
        $media = seedCatalogMedia();
        $product = Product::query()->create(['status' => 'published', 'published_at' => now()]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);
        $product->images()->create(['media_id' => $media, 'position' => 0]);
        $ulid = Taxonomy::query()->whereKey($category)->value('ulid');

        $c = Livewire::actingAs($viewer->fresh())->test(Editor::class, ['ulid' => $product->ulid])->assertSet('canEdit', false);
        $args = array_map(static fn (mixed $a): mixed => match ($a) {
            '@cat' => $ulid, '@catId' => $category, '@media' => $media, default => $a,
        }, $args);
        match ($call) {
            'set' => $c->set(...$args)->assertForbidden(),
            // the ⋮'s move refuses in words (a right taken away since the screen opened is told, not a dead end)
            'trash' => $c->call('trash')->assertOk()->assertDispatched('bs-toast', text: __('catalog.ed.refused_trash'))->assertSet('screen', 'form'),
            default => $c->call($call, ...$args)->assertForbidden(),
        };

        expect(Product::query()->whereKey($product->id)->value('status'))->toBe('published')
            ->and(DB::table('product_taxonomies')->count())->toBe(0)
            ->and(DB::table('product_images')->count())->toBe(1);
    });
})->with([
    'save' => ['save', []], 'publish' => ['publish', []], 'unpublish' => ['unpublish', []], 'toDraft' => ['toDraft', []],
    'autosave' => ['autosave', []], 'resetChanges' => ['resetChanges', []],
    'toggleCategory' => ['toggleCategory', ['@cat']], 'setMainCategory' => ['setMainCategory', ['@cat']],
    'removeImage' => ['removeImage', [0]], 'moveImage' => ['moveImage', [0, 0]], 'setCover' => ['setCover', [0]],
    'pickImage' => ['pickImage', ['@media']], 'set price' => ['set', ['price', '10']],
    'trash' => ['trash', []], 'undoLast' => ['undoLast', []],
    'moveImageUp' => ['moveImageUp', [0]], 'moveImageDown' => ['moveImageDown', [0]],
    'set categoryId' => ['set', ['categoryId', '@catId']], 'set sku' => ['set', ['sku', 'DG-9']],
    'set stock' => ['set', ['stock', '5']], 'set salePrice' => ['set', ['salePrice', '5']],
    'set saleStartsAt' => ['set', ['saleStartsAt', '2026-11-20T08:00']], 'set saleEndsAt' => ['set', ['saleEndsAt', '2026-11-30T08:00']],
]);

it('refuses a new product to a member who may only see products, and writes nothing', function (): void {
    $viewer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($viewer): void {
        grantRole($viewer, 'cat-viewer', ['catalog.view']);

        Livewire::actingAs($viewer->fresh())->test(Editor::class)
            ->assertSet('screen', 'noperm')
            ->set('name', 'Lén')
            ->call('save')->assertForbidden();

        expect(Product::query()->count())->toBe(0);
    });
});

it('creates a product with its translation and category pivot, all stamped with the site id', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);
        $categoryId = seedProductCategory();

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá hàn khung')
            ->set('slug', 'do-ga-han-khung')
            ->set('description', '<p>Thép C45, dung sai ±0.01mm</p>')
            ->set('categoryId', $categoryId)
            ->set('price', '25000000')
            ->set('sku', 'DG-001')
            ->call('publish')
            ->assertHasNoErrors();

        $product = Product::query()->first();
        expect($product)->not->toBeNull()
            ->and($product->site_id)->toBe(1)
            ->and($product->status)->toBe('published')
            ->and($product->sku)->toBe('DG-001')
            ->and($product->price)->toBe(25000000);

        $translation = $product->translationFor('vi');
        expect($translation)->not->toBeNull()
            ->and($translation?->name)->toBe('Đồ gá hàn khung')
            ->and($translation?->slug)->toBe('do-ga-han-khung')
            ->and($translation?->description)->toBe('<p>Thép C45, dung sai ±0.01mm</p>')
            ->and($translation?->site_id)->toBe(1);

        $pivot = DB::table('product_taxonomies')->where('product_id', $product->id)->first();
        expect($pivot)->not->toBeNull()
            ->and((int) $pivot->site_id)->toBe(1)
            ->and((int) $pivot->taxonomy_id)->toBe($categoryId);
    });
});

it('loads an existing product into the form and updates it in place', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        $product = Product::query()->create(['status' => 'draft', 'sku' => 'DG-001', 'price' => 1000000]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga', 'description' => 'Cũ']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product->ulid])
            ->assertSet('name', 'Đồ gá')
            ->assertSet('slug', 'do-ga')
            ->assertSet('price', '1.000.000')    // shown the Vietnamese way
            ->assertSet('sku', 'DG-001')
            ->set('name', 'Đồ gá CNC')
            ->call('save')
            ->assertHasNoErrors();

        expect(Product::query()->count())->toBe(1)             // updated in place, no new product
            ->and($product->translations()->count())->toBe(1)  // updateOrCreate, no duplicate row
            ->and($product->translationFor('vi')?->name)->toBe('Đồ gá CNC');
    });
});

it('rejects a duplicate slug and a duplicate sku with friendly errors', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        $existing = Product::query()->create(['status' => 'draft', 'sku' => 'DG-001']);
        $existing->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Sản phẩm khác')
            ->set('slug', 'do-ga')     // taken by $existing
            ->set('sku', 'DG-001')     // taken by $existing
            ->call('save')
            ->assertHasErrors(['slug', 'sku']);

        expect(Product::query()->count())->toBe(1); // nothing new persisted

        // Saving the existing product with its own slug/sku is not a self-collision.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $existing->ulid])
            ->call('save')
            ->assertHasNoErrors();
    });
});

it('cannot attach a category from another site (RLS-scoped exists rule)', function (): void {
    $editor = User::factory()->create();
    $foreignCategory = app(Tenancy::class)->enter(2, fn (): int => seedProductCategory('cat-b', 'Cat B'));

    app(Tenancy::class)->enter(1, function () use ($editor, $foreignCategory): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Sản phẩm')
            ->set('slug', 'san-pham')
            ->set('categoryId', $foreignCategory) // lives in site 2 — invisible under RLS
            ->call('save')
            ->assertHasErrors('categoryId');

        expect(Product::query()->count())->toBe(0);
    });
});

it('sanitizes rich text on write — scripts and junk styles out, allowlisted markup in', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá')
            ->set('slug', 'do-ga')
            ->set('description', '<script>alert(1)</script><p style="font-size:14pt;position:absolute">Chi tiết</p>'
                .'<table><tbody><tr><td style="color:red">±0.01mm</td></tr></tbody></table>'
                .'<p>m<sup>2</sup> CO<sub>2</sub></p><img src="https://files.baoson.net/x.png" alt="jig">'
                .'<iframe src="https://www.youtube.com/embed/abc123"></iframe>'
                .'<iframe src="https://evil.example.com/steal"></iframe>')
            ->set('summary', '<h2>To</h2><strong>đậm</strong><a href="javascript:alert(1)">x</a>')
            ->call('save')
            ->assertHasNoErrors();

        $translation = Product::query()->first()?->translationFor('vi');
        expect($translation)->not->toBeNull()
            // full profile: script gone entirely, table + allowlisted styles kept, others stripped
            ->and($translation?->description)->not->toContain('<script')
            ->and($translation?->description)->toContain('<table')
            ->and($translation?->description)->toContain('font-size')
            ->and($translation?->description)->toContain('color:#FF0000') // purifier canonicalizes `red`
            ->and($translation?->description)->not->toContain('position')
            // technical units + library image survive; only youtube/vimeo iframes do
            ->and($translation?->description)->toContain('<sup>2</sup>')
            ->and($translation?->description)->toContain('<sub>2</sub>')
            ->and($translation?->description)->toContain('<img src="https://files.baoson.net/x.png"')
            ->and($translation?->description)->toContain('youtube.com/embed/abc123')
            ->and($translation?->description)->not->toContain('evil.example.com')
            // the summary is plain text: kept as typed, and the website prints it as text (escaped)
            ->and($translation?->summary)->toBe('<h2>To</h2><strong>đậm</strong><a href="javascript:alert(1)">x</a>');
    });
});

it('editor-mode picking dispatches the insert event and never touches the gallery', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        $media = seedCatalogMedia('a');

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('openImagePicker', 'editor')
            ->assertSet('imagePickerMode', 'editor')
            ->call('pickImage', $media)
            ->assertDispatched('admin-editor-insert-image')
            ->assertSet('imageMediaIds', [])          // gallery untouched
            ->assertSet('showImagePicker', false);    // editor mode closes after inserting
    });
});

it('the video dialog builds the canonical embed server-side and rejects junk', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('openVideoDialog')
            ->assertSet('showVideoDialog', true)
            ->set('videoUrl', 'https://evil.example.com/embed/xxx')
            ->call('insertVideo')
            ->assertHasErrors('videoUrl')
            ->assertNotDispatched('admin-editor-insert-html')
            // a full address from a host it cannot play says which hosts it can, not «start with https://»
            ->assertSeeHtml(e(__('catalog.video_unsupported')))
            ->assertDontSeeHtml(e(__('catalog.video_invalid')))
            ->set('videoUrl', 'https://www.youtube.com/watch?v=SxwkhMy4Ywo')
            ->set('videoAutoplay', true)
            ->call('insertVideo')
            ->assertDispatched('admin-editor-insert-html')
            ->assertSet('showVideoDialog', false)
            ->assertSet('videoUrl', ''); // form resets for the next embed
    });
});

it('the video dialog says under the field, in the warning tone, that a link was not recognised', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        app()->setLocale('vi');

        $dialog = Livewire::actingAs($editor->fresh())->test(Editor::class)->call('openVideoDialog');
        $clean = new DOMXPath(videoDialogDom($dialog->html()));
        expect($clean->query('//input[@id="video-embed-url"][@aria-invalid]')?->length)->toBe(0)
            ->and($clean->query('//*[@id="video-embed-url-error"]')?->length)->toBe(0);

        $xp = new DOMXPath(videoDialogDom($dialog->set('videoUrl', 'youtube.com/watch?v=SxwkhMy4Ywo')->call('insertVideo')->assertHasErrors('videoUrl')->html()));
        $input = $xp->query('//input[@id="video-embed-url"]')?->item(0);
        $line = $xp->query('//*[@id="video-embed-url-error"]')?->item(0);
        expect($input)->toBeInstanceOf(DOMElement::class)
            ->and($line)->toBeInstanceOf(DOMElement::class);
        /** @var DOMElement $input */
        /** @var DOMElement $line */
        $classes = preg_split('/\s+/', trim($line->getAttribute('class'))) ?: [];

        expect(trim($line->textContent))->toBe('Chưa nhận ra liên kết — dán địa chỉ đầy đủ bắt đầu bằng https://')
            ->and($classes)->toContain('text-warning-text')->toContain('text-caption')->toContain('items-center')
            ->not->toContain('text-admin-danger-text')
            // the board's ri-error-warning-line before the words
            ->and($xp->query('./*[1][local-name()="svg"]', $line)?->length)->toBe(1)
            // the field says it is wrong and where the reason is
            ->and($input->getAttribute('aria-invalid'))->toBe('true')
            ->and($input->getAttribute('aria-describedby'))->toBe('video-embed-url-error')
            // a screen reader is told when the line appears
            ->and($line->getAttribute('role'))->toBe('alert')
            // the line sits right under the field, in the same block
            ->and($input->parentNode?->getNodePath())->toBe($line->parentNode?->getNodePath());
    });
});

it('the video dialog shows no leftover warning after close and reopen, or after a later valid insert', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);

        $dialog = Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->call('openVideoDialog')
            ->set('videoUrl', 'not a link')
            ->call('insertVideo')
            ->assertHasErrors('videoUrl')
            ->call('closeVideoDialog')
            ->assertHasNoErrors('videoUrl')
            ->call('openVideoDialog')
            ->assertHasNoErrors('videoUrl');
        $xp = new DOMXPath(videoDialogDom($dialog->html()));
        expect($xp->query('//input[@id="video-embed-url"][@aria-invalid]')?->length)->toBe(0)
            ->and($xp->query('//*[@id="video-embed-url-error"]')?->length)->toBe(0);

        $dialog->set('videoUrl', 'not a link')->call('insertVideo')->assertHasErrors('videoUrl')
            ->set('videoUrl', 'https://www.youtube.com/watch?v=SxwkhMy4Ywo')
            ->call('insertVideo')
            ->assertHasNoErrors('videoUrl')
            ->call('openVideoDialog')
            ->assertHasNoErrors('videoUrl');
    });
});

it('the video dialog sends the switches and the frame shape with the address, then starts over', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('openVideoDialog')
            ->assertSet('videoAutoplay', false)->assertSet('videoLoop', false)->assertSet('videoControls', true)->assertSet('videoRatio', '16/9')
            ->set('videoUrl', 'https://vimeo.com/123456789')
            ->set('videoAutoplay', true)
            ->set('videoLoop', true)
            ->set('videoControls', false)
            ->set('videoRatio', '4/3')
            ->call('insertVideo')
            ->assertHasNoErrors()
            ->assertDispatched('admin-editor-insert-html', html: VideoEmbed::html('https://vimeo.com/123456789', true, true, false, '4/3'))
            ->assertSet('showVideoDialog', false)
            ->assertSet('videoAutoplay', false)->assertSet('videoLoop', false)->assertSet('videoControls', true)->assertSet('videoRatio', '16/9')
            // a dialog opened again starts from the defaults
            ->call('openVideoDialog')
            ->set('videoLoop', true)->set('videoRatio', '1/1')
            ->call('closeVideoDialog')
            ->call('openVideoDialog')
            ->assertSet('videoLoop', false)->assertSet('videoRatio', '16/9');

        expect(VideoEmbed::html('https://vimeo.com/123456789', true, true, false, '4/3'))
            ->toStartWith('<div class="video-embed video-embed--4x3"><iframe src="https://player.vimeo.com/video/123456789?autoplay=1&amp;muted=1&amp;loop=1&amp;controls=0"');
    });
});

it('the video dialog refuses a frame shape it does not offer', function (string $ratio): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor, $ratio): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('openVideoDialog')
            ->set('videoUrl', 'https://www.youtube.com/watch?v=SxwkhMy4Ywo')
            ->set('videoRatio', $ratio)
            ->call('insertVideo')
            ->assertHasErrors('videoRatio')
            ->assertNotDispatched('admin-editor-insert-html')
            ->assertSet('showVideoDialog', true);
    });
})->with(['21/9', '', '16/9 video-embed--x', '4x3']);

it('the video dialog needs the media right to insert, as before', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-writer', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->set('videoUrl', 'https://www.youtube.com/watch?v=SxwkhMy4Ywo')
            ->set('videoLoop', true)
            ->call('insertVideo')
            ->assertForbidden();
    });
});

it('the video dialog draws the board: three switches, the frame shape, cancel, and insert waiting for a playable link', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        app()->setLocale('vi');

        $dialog = Livewire::actingAs($editor->fresh())->test(Editor::class)->call('openVideoDialog');
        $xp = new DOMXPath(videoDialogDom($dialog->html()));
        $box = $xp->query('//*[@role="dialog"][@aria-labelledby="video-embed-title"]')?->item(0);
        expect($box)->toBeInstanceOf(DOMElement::class);
        /** @var DOMElement $box */
        $text = preg_replace('/\s+/u', ' ', $box->textContent);

        expect($text)->toContain('Chèn video')
            ->toContain('Dán liên kết YouTube hoặc Vimeo')
            ->toContain('Liên kết video')
            ->toContain('Tự động phát khi mở trang')
            ->toContain('Trình duyệt chỉ cho tự phát khi video tắt tiếng — nền tảng tự bật tắt tiếng giúp bạn.')
            ->toContain('Phát lại liên tục')
            ->toContain('Hiện thanh điều khiển')
            ->toContain('Tỷ lệ khung')
            // the board's note about the editor's preview card waits for that card
            ->not->toContain('Khung soạn thảo hiện thẻ xem trước')
            ->toContain('Đóng')
            ->toContain('Hủy');

        $switches = [];
        foreach ($xp->query('.//button[@role="switch"]', $box) ?? [] as $switch) {
            /** @var DOMElement $switch */
            $label = $xp->query('//*[@id="'.$switch->getAttribute('aria-labelledby').'"]')?->item(0);
            $switches[trim((string) $label?->textContent)] = $switch->getAttribute('aria-checked');
            expect($switch->getAttribute('class'))->toBe('switch hit-area');
        }
        expect($switches)->toBe(['Tự động phát khi mở trang' => 'false', 'Phát lại liên tục' => 'false', 'Hiện thanh điều khiển' => 'true'])
            ->and($xp->query('.//b[.="tắt tiếng"]', $box)?->length)->toBe(1);

        $ratios = [];
        foreach ($xp->query('.//*[@aria-labelledby="video-ratio-l"]//button', $box) ?? [] as $button) {
            /** @var DOMElement $button */
            $ratios[trim($button->textContent)] = $button->getAttribute('aria-pressed');
        }
        expect($ratios)->toBe(['16:9' => 'true', '4:3' => 'false', '1:1' => 'false']);

        // the insert button waits for a link the server can play
        $insert = fn (string $html): ?DOMElement => (new DOMXPath(videoDialogDom($html)))->query('(//*[@role="dialog"][@aria-labelledby="video-embed-title"]//button)[last()]')?->item(0);
        expect($insert($dialog->html())?->hasAttribute('disabled'))->toBeTrue()
            ->and($insert($dialog->set('videoUrl', 'https://youtu.be/SxwkhMy4Ywo')->html())?->hasAttribute('disabled'))->toBeFalse();
    });
});

function videoDialogDom(string $html): DOMDocument
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);

    return $dom;
}

it('persists and reloads the summary and SEO meta fields', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá')
            ->set('slug', 'do-ga')
            ->set('summary', 'Teaser ngắn, gọn')
            ->set('seoTitle', 'Đồ gá hàn | An Vinh')
            ->set('seoDescription', 'Đồ gá hàn chính xác cho khung máy.')
            ->call('save')
            ->assertHasNoErrors();

        $product = Product::query()->first();
        $translation = $product?->translationFor('vi');
        expect($translation)->not->toBeNull()
            ->and($translation?->summary)->toBe('Teaser ngắn, gọn')
            ->and($translation?->seo_title)->toBe('Đồ gá hàn | An Vinh')
            ->and($translation?->seo_description)->toBe('Đồ gá hàn chính xác cho khung máy.')
            ->and($translation?->site_id)->toBe(1);

        // The edit form round-trips them back into the component state.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product?->ulid])
            ->assertSet('summary', 'Teaser ngắn, gọn')
            ->assertSet('seoTitle', 'Đồ gá hàn | An Vinh')
            ->assertSet('seoDescription', 'Đồ gá hàn chính xác cho khung máy.');
    });
});

it('attaches gallery images in picked order with site-stamped rows (duplicates ignored)', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        $first = seedCatalogMedia('a');
        $second = seedCatalogMedia('b');

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá')
            ->set('slug', 'do-ga')
            ->call('openImagePicker')
            ->call('pickImage', $first)
            ->call('pickImage', $second)
            ->call('pickImage', $first) // duplicate — ignored (UNIQUE guard, app-side)
            ->assertSet('imageMediaIds', [$first, $second])
            ->call('save')
            ->assertHasNoErrors();

        $rows = DB::table('product_images')->orderBy('position')->get();
        expect($rows)->toHaveCount(2)
            ->and((int) $rows[0]->media_id)->toBe($first)
            ->and((int) $rows[0]->position)->toBe(0)
            ->and((int) $rows[0]->site_id)->toBe(1) // §2: the row must carry the site
            ->and((int) $rows[1]->media_id)->toBe($second)
            ->and((int) $rows[1]->position)->toBe(1);
    });
});

it('says how many pictures «Chọn ảnh» added, and that the first is the cover when the strip was empty', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        $first = seedCatalogMedia('a');
        $second = seedCatalogMedia('b');
        $third = seedCatalogMedia('c');

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->call('openImagePicker')
            ->call('togglePickerItem', $first)
            ->call('togglePickerItem', $second)
            ->call('insertPicked')
            ->assertSet('imageMediaIds', [$first, $second])
            ->assertSet('toastMsg', __('catalog.ed.toast_img_added_first', ['count' => 2]))
            ->call('openImagePicker')
            ->call('togglePickerItem', $third)
            ->call('insertPicked')
            ->assertSet('toastMsg', __('catalog.ed.toast_img_added', ['count' => 1]));
    });
});

it('reorders and removes gallery images across saves without tripping the unique index', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        $first = seedCatalogMedia('a');
        $second = seedCatalogMedia('b');

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá')
            ->set('slug', 'do-ga')
            ->call('pickImage', $first)
            ->call('pickImage', $second)
            ->call('save')
            ->assertHasNoErrors();

        $product = Product::query()->first();

        // Swap the order and save again — updateOrCreate must ride UNIQUE(product_id, media_id).
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product?->ulid])
            ->assertSet('imageMediaIds', [$first, $second])
            ->call('moveImageDown', 0)
            ->assertSet('imageMediaIds', [$second, $first])
            ->call('save')
            ->assertHasNoErrors();

        expect((int) DB::table('product_images')->where('media_id', $second)->value('position'))->toBe(0)
            ->and((int) DB::table('product_images')->where('media_id', $first)->value('position'))->toBe(1);

        // Remove the now-first image — its row is deleted, the survivor re-packs to position 0.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product?->ulid])
            ->call('removeImage', 0)
            ->call('save')
            ->assertHasNoErrors();

        $rows = DB::table('product_images')->get();
        expect($rows)->toHaveCount(1)
            ->and((int) $rows[0]->media_id)->toBe($first)
            ->and((int) $rows[0]->position)->toBe(0);
    });
});

it('rejects gallery ids from another site (RLS-scoped exists rule), exactly as it rejects an unknown id', function (): void {
    $editor = User::factory()->create();
    $foreignMedia = app(Tenancy::class)->enter(2, fn (): int => seedCatalogMedia('c'));

    app(Tenancy::class)->enter(1, function () use ($editor, $foreignMedia): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);

        // Injected straight into the wire payload — the pickImage path never allows it, so the
        // validation rule is the net that must hold. The same error for both ids: the answer must
        // not tell whether an id exists on another site.
        foreach ([$foreignMedia, 9_000_000_000_000_000] as $id) {
            Livewire::actingAs($editor->fresh())
                ->test(Editor::class)
                ->set('name', 'Sản phẩm')
                ->set('slug', 'san-pham')
                ->set('imageMediaIds', [$id])
                ->call('save')
                ->assertHasErrors(['imageMediaIds.0' => 'exists']);
        }

        expect(Product::query()->count())->toBe(0);
    });
});

it('keeps a trashed-media gallery row saveable, shows it as missing, and refuses re-picking trashed media', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage', 'media.view']);
        $attached = seedCatalogMedia('a');
        $trashedOther = seedCatalogMedia('b');

        $product = Product::query()->create(['status' => 'draft']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);
        $product->images()->create(['media_id' => $attached, 'position' => 0]);

        // Both media go to the Trash (soft delete).
        Media::query()->whereKey([$attached, $trashedOther])->get()->each->delete();

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product->ulid])
            ->assertSee(__('catalog.gallery_missing'))   // renders as missing, no broken <img>
            ->call('pickImage', $trashedOther)           // trashed → global scope refuses the ADD path
            ->assertSet('imageMediaIds', [$attached])
            ->call('save')                               // saving with the trashed-but-attached row must not block
            ->assertHasNoErrors();

        expect(DB::table('product_images')->count())->toBe(1); // the attached row survives (restore heals it)
    });
});

it('stores cleared price and sku as NULL — brochure rows share the partial sku index', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        // TWO skuless products: if '' were stored instead of NULL, the second save would
        // violate the partial UNIQUE(site_id, sku) index and blow up as a QueryException.
        foreach ([['SP một', 'sp-mot'], ['SP hai', 'sp-hai']] as [$name, $slug]) {
            Livewire::actingAs($editor->fresh())
                ->test(Editor::class)
                ->set('name', $name)
                ->set('slug', $slug)
                ->set('price', '')  // cleared number input arrives as ''
                ->set('sku', '')
                ->call('save')
                ->assertHasNoErrors();
        }

        expect(Product::query()->count())->toBe(2)
            ->and(Product::query()->whereNull('sku')->count())->toBe(2)
            ->and(Product::query()->whereNull('price')->count())->toBe(2);
    });
});

/** The stored public path of a product in $locale, or null when it has none. */
function productRoutePath(Product $product, string $locale = 'vi'): ?string
{
    $path = SiteRoute::query()->where('product_id', $product->id)->where('locale', $locale)->value('path');

    return is_string($path) ? $path : null;
}

it('gives a published product its public address and its first publication date', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá hàn khung')
            ->set('slug', 'do-ga-han-khung')
            ->call('publish')
            ->assertHasNoErrors();

        $product = Product::query()->firstOrFail();
        expect(productRoutePath($product))->toBe('/do-ga-han-khung')   // flat: the default preset
            ->and($product->published_at)->not->toBeNull();
    });
});

it('leaves a draft without an address until it is published', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Jig kiểm')
            ->set('slug', 'jig-kiem')
            ->call('save')
            ->assertHasNoErrors();

        $product = Product::query()->firstOrFail();
        expect(productRoutePath($product))->toBeNull()
            ->and($product->published_at)->toBeNull();

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product->ulid])
            ->call('publish')
            ->assertHasNoErrors();

        expect(productRoutePath($product))->toBe('/jig-kiem');
    });
});

it('moves the address with a 301 when a published product is renamed, keeping its publication date', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá')
            ->set('slug', 'do-ga-cu')
            ->call('publish')
            ->assertHasNoErrors();

        $product = Product::query()->firstOrFail();
        $publishedAt = $product->published_at?->toIso8601String();
        $this->travel(1)->hours();

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product->ulid])
            ->set('slug', 'do-ga-moi')
            ->call('save')
            ->assertHasNoErrors();

        expect(productRoutePath($product))->toBe('/do-ga-moi')
            ->and(Redirect::query()->where('from_path', '/do-ga-cu')->where('to_path', '/do-ga-moi')->where('status_code', 301)->exists())->toBeTrue()
            ->and($product->fresh()->published_at?->toIso8601String())->toBe($publishedAt);
    });
});

it('refuses an address a page already owns and keeps nothing of the save', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'author_id' => $editor->id]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'published', 'body' => ['blocks' => []]]);
        app(RouteSync::class)->sync($page->fresh(), 'vi', 'gioi-thieu');

        // A new product: nothing is created, and the form stays a create form.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Sản phẩm')
            ->set('slug', 'gioi-thieu')
            ->call('publish')
            ->assertHasErrors(['slug'])
            ->assertSet('ulid', null);

        expect(Product::query()->count())->toBe(0);

        // A live product renamed onto the page's address: its slug and address stay as they were.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Sản phẩm')
            ->set('slug', 'san-pham-a')
            ->call('publish')
            ->assertHasNoErrors();
        $product = Product::query()->firstOrFail();

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $product->ulid])
            ->set('slug', 'gioi-thieu')
            ->call('save')
            ->assertHasErrors(['slug']);

        expect($product->fresh()->translationFor('vi')?->slug)->toBe('san-pham-a')
            ->and(productRoutePath($product))->toBe('/san-pham-a');
    });
});

it('refuses a link another product holds in this language, with the same message, whatever its capitals', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(2, function (): void {
        $elsewhere = Product::query()->create(['status' => 'draft']);
        $elsewhere->translations()->create(['locale' => 'vi', 'name' => 'Bàn máy', 'slug' => 'ban-may']);
    });

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        $existing = Product::query()->create(['status' => 'draft']);
        $existing->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);
        $english = Product::query()->create(['status' => 'draft']);
        $english->translations()->create(['locale' => 'en', 'name' => 'Lathe', 'slug' => 'may-tien']);

        $taken = Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->set('name', 'Sản phẩm khác')->set('slug', 'do-ga')->call('save')
            ->assertHasErrors(['slug']);
        expect($taken->errors()->get('slug'))->toBe([__('catalog.slug_taken')]);

        $capitals = Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->set('name', 'Sản phẩm khác')->set('slug', 'Do-Ga')->call('save')
            ->assertHasErrors(['slug']);
        expect($capitals->errors()->get('slug'))->toBe([__('catalog.slug_format'), __('catalog.slug_taken')]);

        // Another language and another website may hold the same link.
        Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->set('name', 'Máy tiện')->set('slug', 'may-tien')->call('save')
            ->assertHasNoErrors();
        Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->set('name', 'Bàn máy')->set('slug', 'ban-may')->call('save')
            ->assertHasNoErrors();

        expect(Product::query()->count())->toBe(4);
    });
});

it('refuses a draft link that a category route already owns, in the category\'s words', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);
        $category = app(CreateTaxonomy::class)
            ->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Đồ cắt'], slugs: ['vi' => 'dao-cat']));
        expect($category->id)->toBeInt();

        $test = Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->set('name', 'Đĩa cắt')->set('slug', 'dao-cat')->call('save')
            ->assertHasErrors(['slug']);

        expect($test->errors()->get('slug'))->toBe([__('catalog.slug_owner_category', ['slug' => 'dao-cat', 'name' => 'Đồ cắt'])])
            ->and(Product::query()->count())->toBe(0);
    });
});

it('gives a new product named like an application path a free address instead of an error', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Login')
            ->set('slug', '')
            ->call('publish')
            ->assertHasNoErrors();

        expect(Product::query()->first()?->translationFor('vi')?->slug)->toBe('login-2');
    });
});

it('shows the SKU message on the SKU field when the SKU is taken by a request that won the race', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        $armed = true;
        DB::beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into "products"')) {
                $armed = false;
                Product::query()->create(['status' => 'draft', 'sku' => 'RACE-1']);
            }
        });

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', 'Đồ gá hàn khung')
            ->set('slug', 'do-ga-han-khung')
            ->set('sku', 'RACE-1')
            ->call('save')
            ->assertHasErrors(['sku' => __('catalog.sku_taken')])
            ->assertHasNoErrors(['slug'])
            // the save says it stopped, as when a field check stops it
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('catalog.ed.toast_fix', ['n' => 1]));
    });
});

it('drops the address it made from the name when the save loses a SKU race', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        $armed = true;
        DB::beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into "products"')) {
                $armed = false;
                Product::query()->create(['status' => 'draft', 'sku' => 'RACE-2']);
            }
        });

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('slug', '')
            ->set('name', 'Đồ gá hàn khung')
            ->set('sku', 'RACE-2')
            ->call('save')
            ->assertHasErrors(['sku' => __('catalog.sku_taken')])
            ->assertSet('slug', '');
    });
});

it('stores the name trimmed of every kind of space, so padding never pushes it past the column', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'cat-manager', ['catalog.view', 'catalog.manage']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class)
            ->set('name', "\u{00A0}\u{200B}Đồ gá kẹp".str_repeat("\u{00A0}", 300))
            ->set('slug', 'do-ga-kep')
            ->call('save')
            ->assertHasNoErrors();

        expect(Product::query()->first()?->translationFor('vi')?->name)->toBe('Đồ gá kẹp');
    });
});
