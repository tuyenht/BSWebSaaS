<?php

use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Admin\Support\Builder\ProductPicker;
use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\ProductsInLanguage;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A list of products on a public page holds only the products with a version in the page's language that has
 * a name and an address, each with both in that language; what a list counts and says about more is counted
 * over those same products. They are found in one of two ways (from the first product of the order on, or
 * from the language's versions when those are few), which must never differ.
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_locales')->insert(array_map(static fn (int $site): array => [
        'site_id' => $site, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ], [1, 2]));
});

/**
 * Product $n is published on day $n of March (a higher number is newer), with the versions given: language =>
 * `full`, `no-name` or `no-address`.
 *
 * @param  array<string, string>  $versions
 */
function plpProduct(int $n, Taxonomy $category, array $versions, string $status = 'published'): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => sprintf('2026-03-%02d 08:00:00', $n)]);
    foreach ($versions as $locale => $kind) {
        $name = $kind === 'no-name' ? '' : ($locale === 'vi' ? "Hàng {$n}" : "Item {$n}");
        $slug = ($locale === 'vi' ? 'hang-' : 'item-').$n;
        $product->translations()->create(['locale' => $locale, 'name' => $name, 'slug' => $slug]);
        if ($kind !== 'no-address') {
            SiteRoute::query()->create(['locale' => $locale, 'path' => '/'.$slug, 'product_id' => $product->id]);
        }
    }
    $product->assignCategories([$category->id]);

    return $product->refresh();
}

/**
 * Products 1, 4 and 6 have both languages; 2 has no English, 3 an English draft alone, 5 an English version
 * without a name, 7 one without an address; 8 is not published; 9 has both languages and is in the trash.
 *
 * @return array{0: Taxonomy, 1: array<int, Product>}
 */
function plpSeed(): array
{
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat']);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);
    $category->translations()->create(['locale' => 'en', 'name' => 'Jigs', 'slug' => 'jigs']);
    $both = ['vi' => 'full', 'en' => 'full'];
    $products = [
        1 => plpProduct(1, $category, $both),
        2 => plpProduct(2, $category, ['vi' => 'full']),
        3 => plpProduct(3, $category, ['vi' => 'full']),
        4 => plpProduct(4, $category, $both),
        5 => plpProduct(5, $category, ['vi' => 'full', 'en' => 'no-name']),
        6 => plpProduct(6, $category, $both),
        7 => plpProduct(7, $category, ['vi' => 'full', 'en' => 'no-address']),
        8 => plpProduct(8, $category, $both, 'draft'),
        9 => plpProduct(9, $category, $both),
    ];
    $products[9]->delete();
    DB::table('product_translation_drafts')->insert([
        'site_id' => $products[3]->site_id, 'product_id' => $products[3]->id, 'locale' => 'en',
        'name' => 'Item 3', 'slug' => 'item-3', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$category, $products];
}

/**
 * @param  array<string, mixed>  $props
 * @return list<string> "title|address" of each card
 */
function plpCards(array $props): array
{
    return array_map(static fn (array $row): string => $row['title'].'|'.$row['url'], app(ProductGridComponent::class)->data($props)['items']);
}

it('lists, from every source and order, the products of the page\'s language', function (bool $few, string $variant): void {
    app(Tenancy::class)->enter(1, function () use ($few, $variant): void {
        [$category, $products] = plpSeed();
        app(ProductsInLanguage::class)->learn('en', $few);
        $all = ['Item 6|/en/item-6', 'Item 4|/en/item-4', 'Item 1|/en/item-1'];
        $base = ['limit' => 10, 'variant' => $variant];
        $keys = array_map(static fn (int $n): string => $products[$n]->ulid, [4, 2, 9, 1, 5, 7, 3]);

        app()->setLocale('en');
        expect(plpCards($base))->toBe($all)
            ->and(plpCards($base + ['sort' => 'oldest']))->toBe(array_reverse($all))
            ->and(plpCards($base + ['source' => 'category', 'taxonomy_key' => $category->ulid]))->toBe($all)
            ->and(plpCards($base + ['source' => 'picked', 'product_keys' => $keys]))->toBe(['Item 4|/en/item-4', 'Item 1|/en/item-1']);
        if ($variant === 'overlay') {
            expect(app(ProductGridComponent::class)->data($base)['items'][0]['label'])->toBe('Jigs');
        }

        app()->setLocale('vi');
        expect(plpCards($base))->toHaveCount(7)->and(plpCards($base)[0])->toBe('Hàng 7|/hang-7');
    });
})->with(['from the first product' => false, 'from the versions' => true])->with(['grid', 'overlay']);

it('takes the website\'s default for a page whose language the website does not have', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        plpSeed();
        app()->setLocale('ja');

        expect(plpCards(['limit' => 1]))->toBe(['Hàng 7|/hang-7']);
    });
});

it('counts and says about more over the products of the language alone', function (bool $few): void {
    app(Tenancy::class)->enter(1, function () use ($few): void {
        plpSeed();
        app(ProductsInLanguage::class)->learn('en', $few);
        app()->setLocale('en');
        $grid = app(ProductGridComponent::class);
        $more = static fn (int $limit): bool => $grid->data(['limit' => $limit, 'layout' => 'grid'])['display']['view_all'];

        expect($more(2))->toBeTrue()
            ->and($more(3))->toBeFalse()
            ->and($grid->listCount(['limit' => 10], 'en'))->toBe(3)
            ->and($grid->listCount(['limit' => 10], 'vi'))->toBe(7);
        app()->setLocale('vi');
        // the panel counts in the language being edited, whatever the language of the panel
        expect(app(ListCount::class)->of('product_grid', ['limit' => 10], 'en'))->toBe(3)
            ->and(app(ListCount::class)->of('product_grid', ['limit' => 10], 'vi'))->toBe(7);
    });
})->with(['from the first product' => false, 'from the versions' => true]);

it('tells the panel and the checklist which picked products a language leaves out', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [, $products] = plpSeed();
        $block = static fn (int ...$ns): array => ['type' => 'product_grid', 'props' => ['source' => 'picked', 'product_keys' => array_map(static fn (int $n): string => $products[$n]->ulid, $ns)]];
        $chosen = app(ProductPicker::class)->chosen([$block(1, 2, 5, 7)], 'en');

        expect(array_map(static fn (int $n): bool => $chosen[$products[$n]->ulid]['untranslated'], [1, 2, 5, 7]))->toBe([false, true, true, true]);

        $blocks = [$block(2, 3), $block(1, 2)];
        $empty = Str::after(__('entries.pf.picked_products_empty', ['block' => '|']), '|');
        $items = array_filter(app(PublishChecklist::class)->check(['vi' => $blocks, 'en' => $blocks]), static fn (array $item): bool => str_contains($item['text'], $empty));

        expect(array_values(array_map(static fn (array $item): string => $item['locale'].$item['index'], $items)))->toBe(['en0']);
    });
});

it('leaves a product out of stock off the list of a language when the website hides it', function (bool $few): void {
    app(Tenancy::class)->enter(1, function () use ($few): void {
        foreach (['mode' => ['value' => CatalogMode::COMMERCE], CatalogMode::DISPLAY => ['out_of_stock' => CatalogMode::OUT_HIDE]] as $key => $value) {
            SiteSetting::query()->updateOrCreate(['group_name' => CatalogMode::GROUP, 'key' => $key], ['value' => $value]);
        }
        [, $products] = plpSeed();
        $products[4]->update(['stock' => 0]);
        app(ProductsInLanguage::class)->learn('en', $few);
        app()->setLocale('en');
        $keys = [$products[4]->ulid, $products[1]->ulid];

        expect(plpCards(['limit' => 10]))->toBe(['Item 6|/en/item-6', 'Item 1|/en/item-1'])
            ->and(plpCards(['source' => 'picked', 'product_keys' => $keys]))->toBe(['Item 1|/en/item-1'])
            ->and(app(ProductGridComponent::class)->listCount(['limit' => 10], 'en'))->toBe(2)
            ->and(app(ProductGridComponent::class)->data(['limit' => 2, 'layout' => 'grid'])['display']['view_all'])->toBeFalse();
    });
})->with(['from the first product' => false, 'from the versions' => true]);

it('draws a website of one language as before: every published product, with its name, summary and address', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->where('locale', 'en')->delete();
    app(Tenancy::class)->enter(1, function (): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat']);
        $products = [];
        foreach ([1, 2, 3] as $n) {
            $products[$n] = plpProduct($n, $category, ['vi' => 'full']);
            $products[$n]->translations()->update(['summary' => "Tóm tắt {$n}"]);
        }
        plpProduct(4, $category, ['vi' => 'full'], 'draft');
        $cards = static fn (int ...$ns): array => array_map(static fn (int $n): array => [
            'title' => "Hàng {$n}", 'url' => "/hang-{$n}", 'image' => '', 'srcset' => null, 'short_outcome' => "Tóm tắt {$n}", 'sector' => '',
        ], $ns);
        $items = static fn (array $props): array => app(ProductGridComponent::class)->data($props)['items'];

        expect($items(['limit' => 6]))->toBe($cards(3, 2, 1))
            ->and($items(['limit' => 6, 'sort' => 'oldest']))->toBe($cards(1, 2, 3))
            ->and($items(['limit' => 6, 'source' => 'category', 'taxonomy_key' => $category->ulid]))->toBe($cards(3, 2, 1))
            ->and($items(['source' => 'picked', 'product_keys' => [$products[2]->ulid, $products[3]->ulid]]))->toBe($cards(2, 3));
    });
});
