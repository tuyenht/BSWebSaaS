<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Catalog\Index;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // The products list on a selling site, with a realistic set: two languages, short and very long names, every
    // price shape (none, plain, one thousand million, on sale with an end date), every stock kind, labels, a
    // three-level category and some products without the English translation. GET-only, like the other screens.
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => 'commerce']]);
        $cat = fn (string $name, ?Taxonomy $parent, string $en): Taxonomy => app(CreateTaxonomy::class)
            ->handle('product_cat', $parent, new TaxonomyData(names: ['vi' => $name, 'en' => $en]));
        $machines = $cat('Máy gia công', null, 'Machines');
        $milling = $cat('Máy phay', $machines, 'Milling');
        $fiveAxis = $cat('Máy phay CNC năm trục liên động', $milling, 'Five-axis CNC milling');
        $tools = $cat('Dụng cụ cắt', null, 'Cutting tools');

        $long = 'Mũi khoan thép gió dài HSS đường kính 10 mm, chuôi trụ, mài chính xác, phủ titan nitrua cho gia công cơ khí chính xác';
        $rows = [
            ['Mũi khoan HSS 10', 'mui-khoan-hss-10', 'MK-HSS-10', 480000, null, null, 6, [], $tools, true],
            [$long, 'mui-khoan-hss-dai', 'MK-HSS-DAI', 1090000000, null, null, 1234, ['featured'], $fiveAxis, true],
            ['Bộ dao phay ngón', 'bo-dao-phay-ngon', null, null, null, null, null, [], null, true],
            ['Đồ gá kẹp phôi CNC 5 trục', 'do-ga-kep-phoi', 'DG-CNC-002', 12500000, 9900000, '2026-12-31 16:59:00', 3, ['best'], $milling, true],
            ['Dao tiện ngoài', 'dao-tien-ngoai', 'DT-01', 250000, null, null, 0, ['featured', 'best'], $tools, false],
            ['Ê tô máy phay', 'e-to-may-phay', 'ET-02', 3200000, 2800000, null, 6, [], $machines, false],
            ['Mũi taro M8', 'mui-taro-m8', 'MT-08', 95000, null, null, 1234, [], $tools, true],
            ['Máy phay CNC năm trục liên động độ chính xác cao', 'may-phay-5-truc', 'MP-5T', 850000000, null, null, 3, ['featured'], $fiveAxis, true],
            ['Đầu kẹp dao ER32', 'dau-kep-er32', 'ER-32', 180000, null, null, null, [], $tools, false],
            ['Dầu cắt gọt tổng hợp 20 lít', 'dau-cat-got', 'DC-20', 1450000, null, null, 0, [], null, true],
            ['Thước cặp điện tử 150 mm', 'thuoc-cap', 'TC-150', 790000, 690000, '2026-11-30 16:59:00', 6, ['best'], $tools, false],
            ['Phôi thép S45C', 'phoi-thep', 'S45C', 42000, null, null, 1234, [], null, true],
        ];
        foreach ($rows as [$name, $slug, $sku, $price, $sale, $saleEnd, $stock, $tags, $category, $hasEn]) {
            $product = Product::query()->create(['status' => $stock === 0 ? 'archived' : 'published', 'sku' => $sku, 'price' => $price, 'stock' => $stock,
                'sale_price' => $sale, 'sale_ends_at' => $saleEnd, 'is_featured' => in_array('featured', $tags, true), 'is_bestseller' => in_array('best', $tags, true)]);
            $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);
            if ($hasEn) {
                $product->translations()->create(['locale' => 'en', 'name' => 'Product '.$slug, 'slug' => 'en-'.$slug]);
            }
            if ($category !== null) {
                $product->assignCategories([$category->id]);
            }
        }
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog')->assertOk()->getContent();
    expect($html)->toContain('Mũi khoan thép gió dài', 'Bộ dao phay ngón', 'list-langs2');
    file_put_contents($dir.'/product-list.html', $html);

    // The same list with 3 rows ticked (the sticky bar and its one skip sentence), and with the "Đổi chuyên mục chính"
    // dialog open for 2 products over about 15 categories (one of them three levels deep). The component is rendered
    // by the Livewire test harness and put in place of the list's own root, so the page keeps its real shell.
    $ulids = app(Tenancy::class)->enter(1, function (): array {
        $cat = fn (string $name, ?Taxonomy $parent): Taxonomy => app(CreateTaxonomy::class)
            ->handle('product_cat', $parent, new TaxonomyData(names: ['vi' => $name, 'en' => $name]));
        $machines = Taxonomy::query()->where('vocabulary', 'product_cat')->whereHas('translations', fn ($q) => $q->where('name', 'Máy gia công'))->firstOrFail();
        $names = ['Phụ kiện máy', 'Đồ gá và kẹp', 'Dụng cụ đo kiểm', 'Vật tư tiêu hao', 'Dầu và chất làm mát', 'Thiết bị an toàn lao động',
            'Máy tiện CNC', 'Máy mài', 'Máy cắt dây', 'Máy khoan đứng'];
        foreach ($names as $name) {
            $cat($name, str_starts_with($name, 'Máy') ? $machines : null);
        }

        return Product::query()->whereIn('sku', ['MK-HSS-10', 'DT-01', 'DG-CNC-002'])->orderBy('sku')->pluck('ulid')->all();
    });
    expect($ulids)->toHaveCount(3);
    $mount = fn () => Livewire::actingAs($owner)->test(Index::class);
    // the harness leaves the snapshot off the root once an action ran; put it back so the browser can boot the component
    $withSnapshot = function ($test): string {
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($test);

        return (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $test->html(), 1);
    };
    $swap = function (string $page, string $component, string $name = 'admin\\.catalog\\.index'): string {
        // the list's own root: the div that carries its snapshot (after its key, when it is a child), up to the div that closes it
        expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*'.$name.'/', $page, $m, PREG_OFFSET_CAPTURE))->toBe(1);
        $from = $m[0][1];
        preg_match_all('#<div\b|</div>#', $page, $tags, PREG_OFFSET_CAPTURE, $from);
        $depth = 0;
        $to = null;
        foreach ($tags[0] as [$tag, $at]) {
            $depth += $tag === '</div>' ? -1 : 1;
            if ($depth === 0) {
                $to = $at + 6;
                break;
            }
        }
        expect($to)->not->toBeNull();

        return substr($page, 0, $from).$component.substr($page, $to);
    };
    $ticked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($mount()->call('toggleSelect', $ulids)));
    expect($ticked)->toContain('role="region"', 'Bỏ chọn');
    file_put_contents($dir.'/product-list-selected.html', $swap($html, $ticked));
    $dialog = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($mount()->call('toggleSelect', [$ulids[0], $ulids[1]])->call('openCategory')));
    file_put_contents($dir.'/product-list-category.html', $swap($html, $dialog));

    // The product editor on a selling site: the price card open with a sale running and both labels, a
    // new product's empty card, and the card after a save its sale price stopped (the editor's root put in
    // place of the page's own, as above).
    $priced = app(Tenancy::class)->enter(1, function (): Product {
        $product = Product::query()->create(['status' => 'draft', 'sku' => 'DG-CNC-004', 'price' => 12500000, 'sale_price' => 9900000,
            'sale_starts_at' => '2026-11-01 01:00:00', 'stock' => 3, 'is_featured' => true, 'is_bestseller' => true]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá kẹp phôi CNC 4 trục', 'slug' => 'do-ga-kep-phoi-cnc-4-truc']);

        return $product;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$priced->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('Giá &amp; tồn kho', '9.900.000')->not->toContain('Mở khối giá');
    file_put_contents($dir.'/product-editor-price.html', $html);
    $failed = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $priced->ulid])
        ->set('salePrice', '12.500.000')->call('save')));
    expect($failed)->toContain('Giá khuyến mãi cần thấp hơn giá bán');
    file_put_contents($dir.'/product-editor-price-error.html', $swap($html, $failed, 'admin\\.catalog\\.editor'));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/create')->assertOk()->getContent();
    expect($html)->toContain('Giá &amp; tồn kho');
    file_put_contents($dir.'/product-new-price.html', $html);

    // The product editor with three categories (the first the main one) and a strip of three pictures, and a
    // product opened from the Trash (the same product read only is drawn at the end: the plan's member limit).
    [$filed, $binned] = app(Tenancy::class)->enter(1, function () use ($priced): array {
        $priced->assignCategories(array_map(intval(...), Taxonomy::query()->where('vocabulary', 'product_cat')->orderBy('id')->limit(3)->pluck('id')->all()));
        foreach (array_values(Media::query()->where('collection', 'library')->orderBy('id')->limit(3)->pluck('id')->all()) as $i => $id) {
            $priced->images()->create(['media_id' => (int) $id, 'position' => $i]);
        }
        $binned = Product::query()->create(['status' => 'published', 'published_at' => now(), 'sku' => 'DG-CNC-005']);
        $binned->translations()->create(['locale' => 'vi', 'name' => 'Bàn gá phay đa năng', 'slug' => 'ban-ga-phay-da-nang']);
        $binned->delete();

        return [$priced->ulid, $binned->ulid];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$filed.'/edit')->assertOk()->getContent();
    expect($html)->toContain('ped-strip', 'Mục chính', 'Đặt làm ảnh đại diện');
    file_put_contents($dir.'/product-editor-full.html', $html);
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$binned.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-state="trash"', 'wire:click="restore"');
    file_put_contents($dir.'/product-editor-trash.html', $html);

    $preview->withSnapshot = $withSnapshot;
    $preview->swap = $swap;
    $preview->filed = $filed;
};
