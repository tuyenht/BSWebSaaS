<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Rendering\BlockStyles;
use App\Modules\Theme\Rendering\LayoutSlots;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Fixtures\StorefrontCards;

/*
 * The list layouts that are not a card grid: rows with a small photo (list-photo), two columns of
 * large photos (grid-large) and product rows with a price column (list-price). Each draws the same
 * list page as the card grids around its own rows. Prices and stock are only what the website shows.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/**
 * A website whose news category and catalog have the given list layouts: $posts news posts (the
 * first without a photo) and three products: reduced with stock and specifications, plain, and one
 * with no price. The catalog's own category is a post category with a product category below it, as the
 * platform sets a website up; all three products are filed under both.
 */
function lookSite(?string $news = 'list-photo', ?string $catalog = 'list-price', int $posts = 5, string $name = 'Xưởng Mẫu', string $host = 'mau.platform.test'): int
{
    $siteId = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($siteId, function () use ($news, $catalog, $posts, $name): void {
        $photo = StorefrontCards::media('anh-'.md5($name), 960, 720);
        $category = StorefrontCards::news();
        $category->update(['list_template' => $news]);
        $at = fn (int $day): CarbonImmutable => CarbonImmutable::parse('2026-10-01 08:00', 'UTC')->addDays($day);
        for ($n = 1; $n <= $posts; $n++) {
            StorefrontCards::post($category, "{$name} bài {$n}", "bai-{$n}", $at($n), excerpt: "Tóm tắt {$n}.", cover: $n === 5 ? null : $photo);
        }

        $root = StorefrontCards::category('Sản phẩm', 'san-pham', null, $catalog);
        StorefrontCards::catalog($root);
        $shop = StorefrontCards::category('Trục và bạc', 'truc-bac', $root, $catalog, vocabulary: 'product_cat');
        $table = '<table><tbody><tr><td>Vật liệu:</td><td>SKD11</td></tr><tr><td>Kích thước</td><td>Ø40 × 120</td></tr><tr><td>Xuất xứ</td><td>Thử nghiệm</td></tr></tbody></table>';
        $sale = StorefrontCards::product("{$name} trục", 'truc', $shop, $photo, $at(3), 'Mô tả trục.');
        $sale->update(['sku' => 'TR-01', 'price' => 3900000, 'sale_price' => 3480000, 'stock' => 4]);
        $sale->translations()->firstOrFail()->update(['description' => $table]);
        StorefrontCards::product("{$name} bạc", 'bac', $shop, null, $at(2))->update(['price' => 185000]);
        StorefrontCards::product("{$name} khớp", 'khop', $shop, $photo, $at(1));
    });

    // a selling website: prices and stock are shown
    lookSettings($siteId, 'commerce');

    return $siteId;
}

function lookGet(string $path, string $host = 'mau.platform.test'): string
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }

    return (string) test()->get("http://{$host}{$path}")->assertOk()->getContent();
}

/** The list's own part of the page. */
function lookMain(string $html): string
{
    preg_match('#<main\b.*?</main>#s', $html, $found);

    return $found[0] ?? '';
}

function lookSettings(int $siteId, string $mode, array $display = []): void
{
    app(Tenancy::class)->enter($siteId, function () use ($mode, $display): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => $mode]]);
        if ($display !== []) {
            SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => CatalogMode::DISPLAY], ['value' => $display]);
        }
    });
    // settings already read in this process are not what the next request reads
    app()->forgetScopedInstances();
}

it('draws the news list the category chose', function (string $layout, string $look, string $frame): void {
    lookSite($layout);
    $html = lookGet('/tin-tuc');
    $main = lookMain($html);

    expect($main)->toContain('<ul class="sf-catlist sf-catlist--'.$look.'">')
        ->toContain('sf-card__frame--'.$frame)
        ->toContain('<a class="sf-catlist__link" href="')
        ->toContain('<p class="sf-catlist__sum">Tóm tắt 5.</p>')
        ->toContain('<time datetime="2026-10-06">')
        // the news list's own search box stays; no card grid and no wide first card
        ->toContain('sf-list-search')
        ->not->toContain('sf-card--featured')
        ->not->toContain('sf-grid')
        ->and(substr_count($main, '<h2 class="sf-catlist__title">'))->toBe(5)
        ->and(substr_count($main, '<h1'))->toBe(1)
        // the newest has no photo: its frame is kept, and the next photo is the one of high priority
        ->and(substr_count($main, ' sf-nopic"'))->toBe(1)
        ->and(substr_count($main, 'fetchpriority="high"'))->toBe(1)
        ->and(substr_count($main, 'loading="lazy"'))->toBe(3)
        ->and(BlockStyles::needed($html))->toContain('resources/css/sf-catlist.css');
})->with([
    'rows with a small photo' => ['list-photo', 'photo', '4x3'],
    'two columns of large photos' => ['grid-large', 'large', '8x5'],
]);

it('leaves the styles of these lists off a page that has none of them', function (): void {
    lookSite('grid-news', 'grid-product');

    expect(BlockStyles::needed(lookGet('/tin-tuc')))->not->toContain('resources/css/sf-catlist.css')
        ->and(BlockStyles::needed(lookGet('/san-pham')))->not->toContain('resources/css/sf-catlist.css');
});

it('says a news category with no posts is empty, as the news list does', function (string $layout): void {
    lookSite($layout, posts: 0);

    expect(lookMain(lookGet('/tin-tuc')))->toContain('sf-empty-state')->not->toContain('sf-catlist');
})->with(['list-photo', 'grid-large']);

it('shows code, text, two specification rows, prices and stock of each product', function (string $path): void {
    lookSite();
    $main = lookMain(lookGet($path));

    expect($main)->toContain('<ul class="sf-catlist sf-catlist--price">')
        ->toContain('<p class="sf-catlist__meta">Mã TR-01</p>')
        ->toContain('<div><dt>Vật liệu</dt><dd>SKD11</dd></div>')
        ->toContain('<div><dt>Kích thước</dt><dd>Ø40 × 120</dd></div>')
        ->not->toContain('Xuất xứ')
        ->toContain("<p class=\"sf-catlist__price\">3.480.000\u{00A0}₫ <s class=\"sf-catlist__was\"><span class=\"sr-only\">Giá gốc </span>3.900.000\u{00A0}₫</s></p>")
        ->toContain("<p class=\"sf-catlist__price\">185.000\u{00A0}₫</p>")
        ->toContain('<p class="sf-catlist__stock">')
        ->and(substr_count($main, '<dl '))->toBe(1)
        ->and(substr_count($main, '<p class="sf-catlist__meta">'))->toBe(1)
        ->and(substr_count($main, 'Giá theo yêu cầu'))->toBe(1);
})->with(['the catalog itself' => '/san-pham', 'a product category' => '/truc-bac']);

it('prints no price anywhere on a website that hides prices', function (string $mode, array $display): void {
    $site = lookSite();
    lookSettings($site, $mode, $display);
    $html = lookGet('/san-pham');

    expect($html)->toContain('sf-catlist--price')
        ->not->toContain('₫')
        ->not->toContain('3.480.000')
        ->not->toContain('3480000')
        ->not->toContain('185000')
        ->not->toContain('185.000')
        ->not->toContain('sf-catlist__price')
        ->not->toContain('sf-catlist__stock')
        ->and(substr_count($html, 'Giá theo yêu cầu'))->toBe(3);
})->with([
    'a presenting website' => ['brochure', ['reference_price' => false]],
]);

it('shows a presenting website\'s reference prices, with no stock', function (): void {
    $site = lookSite();
    lookSettings($site, 'brochure', ['reference_price' => true]);

    expect(lookMain(lookGet('/san-pham')))->toContain('185.000')->not->toContain('sf-catlist__stock');
});

it('prints a specification name whole, without the colon its author typed', function (string $name, string $shown): void {
    $site = lookSite();
    app(Tenancy::class)->enter($site, fn () => Product::query()->where('sku', 'TR-01')->firstOrFail()->translations()->firstOrFail()
        ->update(['description' => "<table><tbody><tr><td>{$name}</td><td>C3604 đồng thau</td></tr></tbody></table>"]));

    // hidden prices leave the rows as they are: «đồng» is also copper
    lookSettings($site, 'brochure', ['reference_price' => false]);

    expect(lookMain(lookGet('/san-pham')))->toContain("<div><dt>{$shown}</dt><dd>C3604 đồng thau</dd></div>");
})->with([['Bánh đà', 'Bánh đà'], ['Bánh đà :', 'Bánh đà'], ['ゴム', 'ゴム'], ['材質：', '材質']]);

it('leaves the price sentence out where the product page prints the website\'s own text in its place', function (array $block, bool $says): void {
    $site = lookSite();
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => LayoutSlots::SETTING_GROUP, 'key' => LayoutSlots::SETTING_KEY], ['value' => [
        'product_before_action' => ['vi' => ['blocks' => [$block + ['type' => 'richtext_html', 'props' => ['html' => '<p>Chế tạo theo bản vẽ.</p>']]]]],
    ]]));

    expect(str_contains(lookMain(lookGet('/san-pham')), 'Giá theo yêu cầu'))->toBe($says)
        ->and(str_contains(lookMain(lookGet('/khop')), 'Giá theo yêu cầu'))->toBe($says);
})->with(['a shown text' => [[], false], 'a hidden one' => [['disabled' => true], true]]);

/**
 * The words in place of the price sentence, per place (site, first category, second category): none, the
 * category's "none", own words, a shared block, or one that is gone. The first category holds «khop», the
 * second «chot», both with no price.
 *
 * @param  array<string, string|null>  $places
 */
function lookPriceWords(array $places): void
{
    // made first: it ends by dropping the scoped instances, the tenancy one among them
    $siteId = lookSite();
    app(Tenancy::class)->enter($siteId, function () use ($places): void {
        $words = [['type' => 'richtext_html', 'props' => ['html' => '<p>Chế tạo theo bản vẽ.</p>']]];
        $ref = fn (string $ulid): array => ['vi' => ['blocks' => [['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $ulid]]]]];
        $shared = function () use ($words): string {
            $block = ContentBlock::query()->create(['key' => 'gia-'.Str::lower(Str::random(6)), 'name' => 'Khối giá', 'region' => 'inline', 'status' => 'published']);
            ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => $words]]);

            return $block->ulid;
        };
        $value = fn (?string $what): array|string|null => match ($what) {
            'none' => LayoutSlots::NONE,
            'words' => ['vi' => ['blocks' => $words]],
            'shared' => $ref($shared()),
            'gone' => $ref((string) Str::ulid()),
            default => null,
        };
        $of = fn (string $slug): Taxonomy => Taxonomy::query()->findOrFail(TaxonomyTranslation::query()->where('slug', $slug)->value('taxonomy_id'));
        StorefrontCards::product('Chốt định vị', 'chot', StorefrontCards::category('Chốt', 'nhom-chot', $of('san-pham'), 'list-price', 2, vocabulary: 'product_cat'));
        foreach (['first' => 'truc-bac', 'second' => 'nhom-chot'] as $place => $slug) {
            if (($own = $value($places[$place] ?? null)) !== null) {
                $of($slug)->update(['meta' => [LayoutSlots::META_KEY => ['product_before_action' => $own]]]);
            }
        }
        if (($site = $value($places['site'] ?? null)) !== null) {
            SiteSetting::query()->updateOrCreate(['group_name' => LayoutSlots::SETTING_GROUP, 'key' => LayoutSlots::SETTING_KEY], ['value' => ['product_before_action' => $site]]);
        }
    });
}

it('says the price is on request on a row exactly where that product\'s own page does', function (array $places, bool $first, bool $second): void {
    lookPriceWords($places);
    $says = fn (string $path): bool => str_contains(lookMain(lookGet($path)), 'Giá theo yêu cầu');

    expect([$says('/khop'), $says('/chot')])->toBe([$first, $second])
        ->and([$says('/truc-bac'), $says('/nhom-chot')])->toBe([$first, $second])
        ->and(substr_count(lookMain(lookGet('/san-pham')), 'Giá theo yêu cầu'))->toBe((int) $first + (int) $second);
})->with([
    'one category has words of its own' => [['first' => 'words'], false, true],
    'one category hides the website\'s words' => [['site' => 'words', 'first' => 'none'], true, false],
    'a shared block' => [['site' => 'shared'], false, false],
    'a shared block that is gone' => [['site' => 'gone'], true, true],
    'a shared block in one category, a gone one in the other' => [['first' => 'shared', 'second' => 'gone'], false, true],
]);

it('reads the shared blocks of every category on the list together', function (): void {
    $count = function (array $places): int {
        StorefrontCards::reset();
        lookPriceWords($places);
        lookGet('/san-pham');

        return countQueries(fn () => lookGet('/san-pham'));
    };

    expect($count(['first' => 'shared', 'second' => 'shared']))->toBe($count(['first' => 'shared']));
});

it('says what these lists show when read as markdown, each photo by its title', function (): void {
    lookSite();
    $news = lookGet('/tin-tuc?format=markdown');
    $shop = lookGet('/san-pham?format=markdown');

    expect($news)->toContain('![Xưởng Mẫu bài 4](')->not->toContain('![](')
        ->and($shop)->toContain('![Xưởng Mẫu trục](')->toContain('TR-01')->toContain('SKD11')->toContain('3.480.000')->toContain('3.900.000')->not->toContain('![](');
});

it('says nothing about the price of a product where the website offers no way to ask', function (): void {
    $site = lookSite();
    app(Tenancy::class)->enter($site, function (): void {
        SiteProfile::query()->firstOrFail()->update(['hotline' => null, 'phone' => null, 'social_links' => []]);
        SiteSetting::query()->where('group_name', 'catalog')->where('key', 'contact_page')->delete();
    });
    $main = lookMain(lookGet('/san-pham'));
    $page = lookGet('/khop');

    // the same answer as the product's own page
    expect($main)->not->toContain('Giá theo yêu cầu')
        ->and($page)->not->toContain('Giá theo yêu cầu');
});

it('says there are no products in an empty product category', function (): void {
    $site = lookSite();
    app(Tenancy::class)->enter($site, fn () => Product::query()->toBase()->update(['status' => 'draft']));

    expect(lookMain(lookGet('/san-pham')))->toContain('Chưa có sản phẩm nào.')->not->toContain('sf-catlist');
});

it('falls back to the plain list for a layout of another kind', function (): void {
    lookSite('hero', 'list-photo');

    expect(lookMain(lookGet('/tin-tuc')))->toContain('category__list')->not->toContain('sf-catlist')
        ->and(lookMain(lookGet('/truc-bac')))->toContain('category__list')->not->toContain('sf-catlist');
});

it('offers each kind its layouts in the order of the picker', function (): void {
    expect(TemplateCatalog::offeredLists(TemplateCatalog::KIND_POST))->toBe(['grid-news', 'list-photo', 'grid-large', 'grid-project', 'grid-job', 'grid-capability', 'grid-product', 'category'])
        // the catalog's own category is a post category: it may hold the price list, though a post section is not offered it
        ->and(TemplateCatalog::fits('list-price', TemplateCatalog::ROLE_LIST, TemplateCatalog::KIND_POST))->toBeTrue()
        ->and(TemplateCatalog::offeredLists(TemplateCatalog::KIND_PRODUCT))->toBe(['grid-product', 'list-price', 'category']);
});

it('names the new layouts in every language of the panel', function (string $locale): void {
    $words = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);

    expect($words)->toHaveKeys(['categories.ui_layout_list-photo', 'categories.ui_layout_grid-large', 'categories.ui_layout_list-price']);
})->with(['vi', 'en', 'ja', 'zh']);

it('reads the same number of times for few rows and for many', function (string $path): void {
    $count = function (int $rows) use ($path): int {
        StorefrontCards::reset();
        $site = lookSite(posts: $rows);
        app(Tenancy::class)->enter($site, function () use ($rows): void {
            $photo = StorefrontCards::media('them', 960, 720);
            $shop = Taxonomy::query()->findOrFail(TaxonomyTranslation::query()->where('slug', 'truc-bac')->value('taxonomy_id'));
            for ($n = 4; $n <= $rows; $n++) {
                StorefrontCards::product("Món {$n}", "mon-{$n}", $shop, $photo)->update(['price' => 1000 * $n]);
            }
        });
        lookGet($path);

        return countQueries(fn () => lookGet($path));
    };

    expect($count(12))->toBe($count(3));
})->with(['/tin-tuc', '/san-pham']);

it('keeps two websites apart', function (): void {
    $first = lookSite();
    $other = lookSite(name: 'Nhà Khác', host: 'khac.platform.test');
    foreach ([$first => '#3b82f6', $other => '#be123c'] as $site => $colour) {
        app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => ['primary' => $colour]]));
    }

    expect(lookGet('/san-pham'))->toContain('#3b82f6')->not->toContain('#be123c')
        ->and(lookGet('/san-pham', 'khac.platform.test'))->toContain('#be123c')->not->toContain('#3b82f6');

    expect(lookMain(lookGet('/tin-tuc', 'khac.platform.test')))->toContain('Nhà Khác bài 1')->not->toContain('Xưởng Mẫu')
        ->and(lookMain(lookGet('/san-pham', 'khac.platform.test')))->toContain('Nhà Khác trục')->not->toContain('Xưởng Mẫu')
        ->and(lookMain(lookGet('/san-pham')))->toContain('Xưởng Mẫu trục')->not->toContain('Nhà Khác');
});
