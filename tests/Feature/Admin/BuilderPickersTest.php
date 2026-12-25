<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\FormPicker;
use App\Modules\Admin\Support\Builder\ProductPicker;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockIcons;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Trình dựng»'s choices in place of typed codes (board 27): the products of a grid picked by name,
 * a form block's form picked from the list, a list item's icon picked from one dialog. Saved values
 * keep their shape.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function pickerBuilder(array $permissions = ['entries.create', 'entries.edit.any', 'catalog.view']): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'editor', $permissions);

    return Livewire::actingAs($user->fresh())->test(Editor::class)
        ->set('title', 'Trang chọn '.Str::lower(Str::random(8)))
        ->call('openBuilder')
        ->assertSet('builderOpen', true);
}

function pickerProduct(string $name, string $status = 'published'): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now() : null]);
    $slug = Str::slug($name).'-'.Str::lower(Str::random(4));
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);
    if ($status === 'published') {
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/'.$slug, 'product_id' => $product->id]);
    }

    return $product;
}

/** @param  list<mixed>  $keys */
function pickerGrid(array $keys = []): array
{
    return [['type' => 'product_grid', 'props' => ['source' => 'picked', 'product_keys' => $keys]]];
}

/** How the website shows its products: selling or presenting, and what happens to those out of stock. */
function pickerStockRule(string $mode, string $out): void
{
    foreach (['mode' => ['value' => $mode], CatalogMode::DISPLAY => ['out_of_stock' => $out]] as $key => $value) {
        SiteSetting::query()->updateOrCreate(['group_name' => CatalogMode::GROUP, 'key' => $key], ['value' => $value]);
    }
}

/** What the last answer asks the browser to run. */
function pickerJs(Testable $c): string
{
    return implode("\n", array_map(static fn (mixed $x): string => is_array($x) ? (string) ($x['expression'] ?? '') : (string) $x, $c->effects['xjs'] ?? []));
}

it('searches products by name without accents and saves the chosen keys in order', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $a = pickerProduct('Trục vít chính xác');
        $b = pickerProduct('Bánh răng côn');
        $draft = pickerProduct('Trục nháp', 'draft');

        $c = pickerBuilder()->set('blocks', pickerGrid())
            ->assertSee('Chưa chọn sản phẩm nào')
            // the browser sends the whole list when the grid is the first block, one entry otherwise
            ->call('openProductSearch', 0)
            ->set('productQuery', ['truc vit'])
            ->assertSet('productOpen', 0)
            ->assertSet('productQuery', ['truc vit'])
            ->assertSee('Trục vít chính xác')
            ->assertDontSee('Bánh răng côn')
            ->set('productQuery.0', 'banh rang')
            ->assertSee('Bánh răng côn')
            ->assertDontSee('Trục vít chính xác')
            ->call('toggleBlock', 0)
            ->assertSet('productOpen', null)
            ->assertSet('productQuery', [])
            ->call('addPickedProduct', 0, $a->ulid)
            ->call('addPickedProduct', 0, $b->ulid)
            ->call('addPickedProduct', 0, $b->ulid)
            ->call('addPickedProduct', 0, $draft->ulid)
            ->call('addPickedProduct', 0, 'not-a-key');
        expect($c->get('blocks.0.props.product_keys'))->toBe([strtoupper($a->ulid), strtoupper($b->ulid)]);

        $c->call('moveItemUp', 0, 'product_keys', 1);
        expect($c->get('blocks.0.props.product_keys'))->toBe([strtoupper($b->ulid), strtoupper($a->ulid)]);
        $c->set('productQuery.0', 'khong co gi het')->assertSee('Không tìm thấy');
        expect($c->html())->not->toContain('wire:model="blocks.0.props.product_keys.0"');
    });
});

it('keeps a gone product with its notice and never names another website\'s product', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => pickerProduct('Hàng của website khác')->ulid);
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        pickerBuilder()->set('blocks', pickerGrid([$foreign]))
            ->assertSee('Sản phẩm không còn')
            ->assertDontSee('Hàng của website khác')
            ->set('productQuery.0', 'Hang cua website')
            ->assertDontSee('Hàng của website khác')
            ->set('blocks', pickerGrid())
            ->call('addPickedProduct', 0, $foreign)
            ->assertSet('blocks.0.props.product_keys', []);
    });
});

it('names and adds no product for a member who may not see products', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $a = pickerProduct('Trục vít chính xác');
        $b = pickerProduct('Bánh răng côn');
        pickerBuilder(['entries.create', 'entries.edit.any'])->set('blocks', pickerGrid([$a->ulid]))
            ->assertSee('Sản phẩm bạn không có quyền xem')
            ->assertDontSee('Trục vít chính xác')
            ->assertDontSee('Bánh răng côn')
            ->call('addPickedProduct', 0, $b->ulid)
            ->assertSet('blocks.0.props.product_keys', [$a->ulid]);
    });
});

it('stops at the most a grid holds', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = [];
        for ($n = 0; $n < SectionProps::PRODUCT_PICK_MAX; $n++) {
            $keys[] = strtoupper(pickerProduct("Hàng số {$n}")->ulid);
        }
        $more = pickerProduct('Hàng thêm');
        pickerBuilder()->set('blocks', pickerGrid($keys))
            ->assertSee('Đã đủ '.SectionProps::PRODUCT_PICK_MAX)
            ->call('addPickedProduct', 0, $more->ulid)
            ->assertSet('blocks.0.props.product_keys', $keys);
    });
});

it('reads the names in one query and searches only for the grid whose search is open', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = [pickerProduct('Một')->ulid, pickerProduct('Hai')->ulid, pickerProduct('Ba')->ulid];
        $reads = static function (Closure $draw): array {
            app()->forgetInstance(ProductPicker::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $draw();
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            $search = array_values(array_filter($log, static fn (string $q): bool => str_contains($q, 'as "category"')));

            // the picker's own read, and the publish checklist's one of the languages the picked products have
            return [count(array_filter($log, static fn (string $q): bool => str_contains($q, '"name_here"') && ! str_contains($q, 'as "category"'))), $search, count(array_filter($log, static fn (string $q): bool => str_contains($q, 'product_translations')))];
        };
        $c = pickerBuilder();
        $blocks = [...pickerGrid([$keys[0]]), ...pickerGrid([$keys[1]]), ...pickerGrid([$keys[2]])];

        [$names, $search, $versions] = $reads(fn () => $c->set('blocks', $blocks));
        expect($names)->toBe(1)->and($search)->toBe([])->and($versions)->toBe(2);

        [, $search] = $reads(fn () => $c->call('openProductSearch', 1));
        expect($search)->toHaveCount(1)
            ->and($search[0])->toContain('products.updated_at desc nulls last, products.id desc');

        [, $search] = $reads(fn () => $c->set('productQuery.2', 'mot'));
        expect($search)->toHaveCount(1);
        $c->assertSet('productOpen', 2)->assertSet('productQuery', [2 => 'mot']);
    });
});

it('marks the chosen and the found products the website hides while they are out of stock', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pickerStockRule(CatalogMode::COMMERCE, CatalogMode::OUT_HIDE);
        $none = pickerProduct('Trục hết');
        $none->update(['stock' => 0]);
        $some = pickerProduct('Trục còn');
        $some->update(['stock' => 3]);
        $untracked = pickerProduct('Trục không đếm');
        $draft = pickerProduct('Trục nháp', 'draft');
        $draft->update(['stock' => 0]);
        $keys = [$some->ulid, $none->ulid, $untracked->ulid, $draft->ulid];

        $label = 'Hết hàng, khách không thấy';
        $c = pickerBuilder()->set('blocks', pickerGrid($keys));
        $chosen = app(ProductPicker::class)->chosen(pickerGrid($keys), 'vi');
        expect(array_column($chosen, 'out', 'name'))->toEqual(['Trục còn' => false, 'Trục hết' => true, 'Trục không đếm' => false, 'Trục nháp' => false]);
        // one chip; the three buttons of its row say it too
        expect(substr_count($c->html(), $label))->toBe(4);
        $c->assertSeeHtml('aria-label="Bỏ khỏi danh sách: Trục hết ('.$label.')"')
            ->assertSeeHtml('aria-label="Bỏ khỏi danh sách: Trục còn"')
            ->assertSee(__('entries.pick_products_out_note', ['n' => 1]));

        // a search result says it after its small line
        $found = app(ProductPicker::class)->results('truc', [], 'vi');
        expect(array_column($found, 'meta', 'name'))->toEqual(['Trục còn' => '', 'Trục hết' => $label, 'Trục không đếm' => '']);

        // a member who may not see products learns nothing of the stock either
        app()->forgetInstance(ProductPicker::class);
        $c = pickerBuilder(['entries.create', 'entries.edit.any'])->set('blocks', pickerGrid($keys));
        $c->assertDontSee($label)->assertDontSee('Website đang ẩn sản phẩm hết hàng');
    });

    // the products of another website are unknown here, whatever their stock
    $other = app(Tenancy::class)->enter(2, function (): string {
        $product = pickerProduct('Hàng nơi khác');
        $product->update(['stock' => 0]);

        return (string) $product->ulid;
    });
    app(Tenancy::class)->enter(1, function () use ($other): void {
        pickerBuilder();
        expect(array_values(app(ProductPicker::class)->chosen(pickerGrid([$other]), 'vi')))->toBe([['name' => null, 'gone' => true, 'out' => false, 'untranslated' => false]]);
    });
});

it('marks nothing where the website keeps showing what is out of stock', function (string $mode, string $out): void {
    app(Tenancy::class)->enter(1, function () use ($mode, $out): void {
        pickerStockRule($mode, $out);
        $none = pickerProduct('Trục hết');
        $none->update(['stock' => 0]);

        pickerBuilder()->set('blocks', pickerGrid([$none->ulid]))
            ->assertSee('Trục hết')
            ->assertDontSee('Hết hàng, khách không thấy')
            ->assertDontSee('Website đang ẩn sản phẩm hết hàng');
        expect(array_column(app(ProductPicker::class)->results('truc', [], 'vi'), 'meta'))->toBe(['']);
    });
})->with([
    'shown and marked' => [CatalogMode::COMMERCE, CatalogMode::OUT_SHOW],
    'a website that only presents' => [CatalogMode::BROCHURE, CatalogMode::OUT_HIDE],
]);

it('drops the open search when the blocks change places', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pickerBuilder()->set('blocks', [...pickerGrid(), ...pickerGrid()]);
        foreach ([['moveDown', 0], ['moveUp', 1], ['sortBlocks', 0, 1], ['removeBlock', 1]] as $change) {
            $c->set('productQuery.0', 'truc')->assertSet('productOpen', 0)
                ->call(...$change)
                ->assertSet('productOpen', null)
                ->assertSet('productQuery', []);
        }
    });
});

it('keeps the focus on the chosen list after a move, a removal and an addition', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = array_map(static fn (string $name): string => strtoupper(pickerProduct($name)->ulid), ['Một', 'Hai', 'Ba']);
        $c = pickerBuilder()->set('blocks', pickerGrid($keys));

        $c->call('movePickedProduct', 0, 2, -1)->assertSet('blocks.0.props.product_keys', [$keys[0], $keys[2], $keys[1]]);
        expect(pickerJs($c))->toContain('pb-pp-0-1-up');
        $c->call('movePickedProduct', 0, 1, -1);
        expect(pickerJs($c))->toContain('pb-pp-0-0-down');
        $c->call('removePickedProduct', 0, 0)->assertSet('blocks.0.props.product_keys', [$keys[0], $keys[1]]);
        expect(pickerJs($c))->toContain('pb-pp-0-0-del');
        $c->call('removePickedProduct', 0, 1);
        expect(pickerJs($c))->toContain('"pb-pp-0"');
        $c->call('addPickedProduct', 0, $keys[2]);
        expect(pickerJs($c))->toContain('"pb-pp-0"')
            ->and($c->html())->toContain('id="pb-pp-0-0-up"')->not->toContain('wire:key="pp-0-0-');
    });
});

it('tells a removed product from a hidden one, and draws the list for a hand-picked grid only', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $moulds = app(CreateTaxonomy::class)->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Khuôn']));
        $inside = pickerProduct('Khuôn ép nhựa');
        $inside->assignCategories([$moulds->id]);
        $outside = pickerProduct('Đồ gá hàn');
        $removed = strtoupper((string) Str::ulid());

        $user = User::factory()->create();
        grantRole($user, 'cat-manager', ['entries.create', 'entries.edit.any', 'catalog.view']);
        DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $user->id, 'taxonomy_id' => $moulds->id]);
        app(CategoryScopes::class)->forget();

        $c = Livewire::actingAs($user->fresh())->test(Editor::class)->set('title', 'Trang giới hạn')->call('openBuilder')
            ->set('blocks', pickerGrid([$outside->ulid, $removed]))
            ->assertSee('Sản phẩm bạn không có quyền xem')
            ->assertSee('Sản phẩm không còn')
            ->assertDontSee('Đồ gá hàn')
            ->call('openProductSearch', 0)
            ->assertSee('Khuôn ép nhựa')
            ->assertDontSee('Đồ gá hàn')
            ->set('blocks', pickerGrid())
            ->call('addPickedProduct', 0, $outside->ulid)
            ->assertSet('blocks.0.props.product_keys', [])
            ->call('addPickedProduct', 0, $inside->ulid)
            ->assertSet('blocks.0.props.product_keys', [strtoupper($inside->ulid)]);

        $latest = pickerGrid([$removed]);
        $latest[0]['props']['source'] = 'latest';
        $c->set('blocks', $latest)->assertDontSee('Sản phẩm bạn không có quyền xem')->assertDontSee('Đã chọn (hiện đúng thứ tự này)');
        expect($c->html())->toContain('wire:model.live="blocks.0.props.source"');
    });
});

it('lists the forms by name, marks a gone one and keeps the saved key', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        Form::query()->create(['key' => 'bao-gia', 'status' => 'active', 'name' => ['vi' => 'Yêu cầu báo giá']]);
        Form::query()->create(['key' => 'tat', 'status' => 'disabled', 'name' => ['vi' => 'Biểu mẫu đã tắt']]);

        $c = pickerBuilder()->set('blocks', [['type' => 'form', 'props' => ['form_key' => 'bao-gia']]])
            ->assertSee('Yêu cầu báo giá')
            ->assertDontSee('Biểu mẫu đã tắt')
            ->assertDontSee('Biểu mẫu không còn trên website')
            ->assertDontSee('Mở màn Biểu mẫu');
        expect($c->html())->toContain('wire:model.live="blocks.0.props.form_key"');
        $c->set('blocks.0.props.form_key', 'tat')->assertSee('Biểu mẫu không còn trên website');

        Form::query()->delete();
        app()->forgetInstance(FormPicker::class);
        pickerBuilder()->set('blocks', [['type' => 'form', 'props' => ['form_key' => 'bao-gia']]])
            ->assertSee('Website chưa có biểu mẫu nào');
    });
});

it('shows the contact form as chosen for an empty key without writing it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        Form::query()->create(['key' => 'contact', 'status' => 'active', 'name' => ['vi' => 'Liên hệ']]);
        $c = pickerBuilder()->set('blocks', [['type' => 'form', 'props' => ['form_key' => '']]])
            ->assertSet('blocks.0.props.form_key', '');
        expect($c->html())->toMatch('/value="contact"\s+checked/');
    });
});

it('keeps a chosen form that is past the listed ones', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        for ($n = 0; $n <= FormPicker::LIMIT; $n++) {
            Form::query()->create(['key' => "bm-{$n}", 'status' => 'active', 'name' => ['vi' => "Biểu mẫu số {$n}"]]);
        }
        pickerBuilder()->set('blocks', [['type' => 'form', 'props' => ['form_key' => 'bm-'.FormPicker::LIMIT]]])
            ->assertSee('Biểu mẫu số '.FormPicker::LIMIT)
            ->assertDontSee('Biểu mẫu không còn trên website');
    });
});

it('names the icon the website draws for a missing or unknown value, and keeps the value', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pickerBuilder()->set('blocks', [
            ['type' => 'quick_links', 'props' => ['items' => [['label' => 'A'], ['label' => 'B', 'icon' => 'ri-khong-co']]]],
            ['type' => 'features', 'props' => ['items' => [['title' => 'C', 'icon' => 'ri-khong-co']]]],
        ])->assertSet('blocks.0.props.items.1.icon', 'ri-khong-co');

        expect(substr_count($c->html(), 'aria-label="Chọn biểu tượng: '.__('entries.icon_name.link').'"'))->toBeGreaterThanOrEqual(2)
            ->and($c->html())->toContain('aria-label="Chọn biểu tượng: '.__('entries.icon_none').'"')
            ->not->toContain('aria-label="Chọn biểu tượng: Chọn biểu tượng"');
        // one search box in each of the two dialogs (a list's icon, a button's), there before any set of icons
        // is, so the dialog can open on it
        expect(preg_match_all('/<input\b[^<]*\sdata-icon-search/', $c->html()))->toBe(2)
            // the icon in use is named under the grid, for a finger as for a mouse
            ->and(substr_count($c->html(), 'data-icon-now'))->toBe(count([BlockIcons::FEATURES, BlockIcons::LINKS, BlockIcons::BUTTONS]))
            ->and($c->html())->not->toMatch('/<template x-if="pick[^>]*>\s*<div[^>]*>\s*<input/');
    });
});

it('names the ✕ of each icon dialog after its own title, the title as tall as the ✕', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $dialogs = [];
        preg_match_all('/data-icon-dialog="(\w+)".*?<h2[^>]*>(.*?)<\/h2>.*?aria-label="([^"]*)"/s', pickerBuilder()->html(), $found, PREG_SET_ORDER);
        foreach ($found as [, $kind, $title, $close]) {
            expect($title)->toContain('min-h-control')->toContain('items-center');
            $dialogs[$kind] = [trim(strip_tags($title)), $close];
        }

        expect($dialogs)->toBe([
            'list' => ['Chọn biểu tượng', 'Đóng hộp Chọn biểu tượng'],
            'button' => ['Biểu tượng trên nút', 'Đóng hộp Biểu tượng trên nút'],
        ]);
    });
});

it('fills the place in use of a button\'s icon, and offers a list\'s icons no place', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $html = pickerBuilder()->html();
        preg_match_all('/<button type="button" class="([^"]*)"\s+data-icon-pos="(\w+)"/', $html, $found);

        expect($found[2])->toBe(BlockIcons::POSITIONS)
            ->and($found[1])->each->toContain('aria-pressed:bg-primary-soft')
            ->and(strpos($html, 'data-icon-pos='))->toBeGreaterThan((int) strpos($html, 'data-icon-dialog="button"'));
    });
});

it('carries the icon dialog only while the builder is open', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pickerBuilder()->assertSeeHtml('data-icon-picker');

        $c->call('closeBuilder')->assertDontSeeHtml('data-icon-picker')
            ->call('openBuilder')->assertSeeHtml('data-icon-picker');
    });
});

it('writes an icon only from the list\'s own set and never prints an unknown one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pickerBuilder()->set('blocks', [
            ['type' => 'features', 'props' => ['items' => [['title' => 'A', 'icon' => 'ri-khong-co']]]],
            ['type' => 'quick_links', 'props' => ['items' => [['label' => 'B', 'icon' => 'phone']]]],
        ]);
        expect($c->html())->toContain('aria-label="Chọn biểu tượng: Điện thoại"')
            ->not->toContain('class="ri-khong-co')
            ->not->toContain('wire:model="blocks.0.props.items.0.icon"');

        $c->call('setBlockIcon', 0, 'items', 0, 'truck')->assertSet('blocks.0.props.items.0.icon', 'truck')
            ->call('setBlockIcon', 0, 'items', 0, 'phone')->assertSet('blocks.0.props.items.0.icon', 'truck')
            ->call('setBlockIcon', 0, 'items', 0, '')->assertSet('blocks.0.props.items.0.icon', '')
            ->call('setBlockIcon', 1, 'items', 0, 'none')->assertSet('blocks.1.props.items.0.icon', 'none')
            ->call('setBlockIcon', 1, 'items', 0, '')->assertSet('blocks.1.props.items.0.icon', 'none')
            ->call('setBlockIcon', 1, 'items', 5, 'map')->assertSet('blocks.1.props.items.0.icon', 'none')
            ->call('setBlockIcon', 1, 'label', 0, 'map')->assertSet('blocks.1.props.items.0.icon', 'none');
    });
});

it('draws and names every icon it offers, in every admin language', function (): void {
    foreach ([BlockIcons::FEATURES => 'theme::partials.icon', BlockIcons::LINKS => 'theme::partials.sf-icon'] as $set => $view) {
        foreach (BlockIcons::glyphs($set) as $glyph) {
            expect(view($view, ['name' => $glyph])->render())->toContain('<svg');
            foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
                expect(trans()->has('entries.icon_name.'.$glyph, $locale, false))->toBeTrue("{$glyph} {$locale}")
                    ->and(trans()->has('entries.icon_words.'.$glyph, $locale, false))->toBeTrue("{$glyph} {$locale}");
            }
        }
    }
    // a button's glyphs are named by the icon list's words, or by the menus' picker's
    foreach (BlockIcons::glyphs(BlockIcons::BUTTONS) as $glyph) {
        expect(view('theme::partials.sf-icon', ['name' => $glyph])->render())->toContain('<svg');
        foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
            expect(trans()->has('entries.icon_name.'.$glyph, $locale, false) || trans()->has('menus.icon_'.$glyph, $locale, false))->toBeTrue("{$glyph} {$locale}");
        }
    }
    preg_match_all("/^    '([a-z]+)' => '</m", (string) file_get_contents(base_path('themes/default/partials/icon.blade.php')), $drawn);
    expect($drawn[1])->toEqualCanonicalizing(BlockIcons::glyphs(BlockIcons::FEATURES));
});

it('leaves out a product grid\'s settings that do nothing under its source', function (string $source, array $idle): void {
    $props = ['source' => $source];
    $left = array_values(array_filter(['source', 'taxonomy_key', 'sort', 'limit', 'heading'], fn (string $prop): bool => ProductPicker::idle('product_grid', $prop, $props)));

    expect($left)->toBe($idle)
        ->and(ProductPicker::idle('entry_grid', 'taxonomy_key', $props))->toBeFalse();

    app(Tenancy::class)->enter(1, function () use ($source): void {
        $category = 'wire:model.live="blocks.0.props.taxonomy_key"';
        $limit = 'blocks.0.props.limit"';
        $c = pickerBuilder()->set('blocks', [['type' => 'product_grid', 'props' => ['source' => $source, 'limit' => 4]]]);

        $source === 'category' ? $c->assertSeeHtml($category) : $c->assertDontSeeHtml($category);
        $source === 'picked' ? $c->assertDontSeeHtml($limit) : $c->assertSeeHtml($limit);
        $c->assertSet('blocks.0.props.limit', 4); // kept as saved
    });
})->with([
    'the newest' => ['latest', ['taxonomy_key']],
    'a category' => ['category', []],
    'picked by hand' => ['picked', ['taxonomy_key', 'sort', 'limit']],
]);

it('still shows a count that cannot be saved while the products are picked by hand', function (): void {
    foreach ([99, 0, -1, 'x', 5.5, '5.5', '1e1', ' 5', [5]] as $limit) {
        expect(ProductPicker::idle('product_grid', 'limit', ['source' => 'picked', 'limit' => $limit]))->toBeFalse();
    }
    foreach ([null, '', 1, '50'] as $limit) {
        expect(ProductPicker::idle('product_grid', 'limit', ['source' => 'picked', 'limit' => $limit]))->toBeTrue();
    }
});

it('leaves a field out with an @if, so the fields after it keep their places on the page', function (): void {
    // Livewire marks an @if's place and matches the page by it; after a @continue there is no mark, and the
    // next field takes over the input of the one left out
    expect((string) file_get_contents(app_path('Modules/Admin/resources/views/livewire/entries/partials/builder/block-form.blade.php')))
        ->toMatch('/@if \(! .*FieldGroups::idle/')
        ->not->toMatch('/@continue\(.*FieldGroups::idle/');
});

it('says on a plan without products that the chosen ones are kept, with no search and nothing to drop them for', function (): void {
    config(['tenancy.writes_by_plan' => true]);   // the test website is on no plan, which gives no products
    app(Tenancy::class)->enter(1, function (): void {
        $live = pickerProduct('Trục vít');
        $draft = pickerProduct('Bánh răng', 'draft');
        $keys = [strtoupper($live->ulid), strtoupper($draft->ulid)];

        $c = pickerBuilder()->set('blocks', pickerGrid($keys))
            ->assertSee('Trục vít')
            ->assertSee(__('entries.pick_products_plan'))
            // a draft would not come back with the plan: only its own row says so
            ->assertSeeHtml('id="pb-gone-0-1">'.e(__('entries.product_pick_gone')))
            ->assertDontSeeHtml('id="pb-gone-0-0">'.e(__('entries.product_pick_gone')))
            ->assertDontSee('Sản phẩm không còn')
            ->assertDontSeeHtml('productQuery.0')
            ->call('openProductSearch', 0)
            ->assertDontSee(__('entries.pick_products_no_match'))
            ->call('removePickedProduct', 0, 1)
            ->assertSet('blocks.0.props.product_keys', [$keys[0]]);
        expect(pickerJs($c))->toContain('pb-pp-0-0-del');

        // the only one left: no row and no search to go to, so the list itself takes the focus
        $c->call('removePickedProduct', 0, 0)->assertSeeHtml('id="pb-pp-0-list"');
        expect(pickerJs($c))->toContain('pb-pp-0-list');

        // a member who may not see products is told that, not that the product is gone (no plan gives one
        // page, which the builder above has taken: this one's is made before the plan counts)
        config(['tenancy.writes_by_plan' => false]);
        $other = pickerBuilder(['entries.create', 'entries.edit.any']);
        config(['tenancy.writes_by_plan' => true]);
        // a product nobody has read yet: the picker remembers one member's answers for the length of a
        // request, and a test is one request for both members
        $other->set('blocks', pickerGrid([strtoupper(pickerProduct('Vòng bi')->ulid)]))
            ->assertSee('Sản phẩm bạn không có quyền xem')
            ->assertDontSee('Vòng bi')
            ->assertDontSee('Sản phẩm không còn');
    });
});

it('closes the product search when another block form is opened', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pickerProduct('Trục vít');
        pickerBuilder()->set('blocks', [...pickerGrid(), ...pickerGrid()])
            ->call('openProductSearch', 0)
            ->assertSet('productOpen', 0)
            ->set('openBlock', 1)
            ->assertSet('productOpen', null);
    });
});
