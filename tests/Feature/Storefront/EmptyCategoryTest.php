<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\ProductsInLanguage;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\ContentSectionCategory;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * A category with nothing to read is open to visitors but not offered to search engines: its page is noindex, and
 * the sitemap and /llms.txt leave it out, all three by one rule (CategoryContent), on every website.
 */

/** @return array{page: bool, sitemap: bool, llms: bool} whether each of the three offers the category's address */
function ecOffered(string $path, string $host = 'mau.platform.test', string $llms = '/llms.txt', ?Closure $before = null): array
{
    $ask = function (string $address) use ($host, $before): string {
        app()->forgetScopedInstances();
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        Cache::flush();
        $before === null || $before();

        return (string) test()->withoutExceptionHandling()->get('http://'.$host.$address)->assertOk()->getContent();
    };
    $address = 'http://'.$host.$path;

    return [
        'page' => ! str_contains($ask($path), 'content="noindex,follow"'),
        'sitemap' => str_contains($ask('/sitemap.xml'), '<loc>'.$address.'</loc>'),
        'llms' => str_contains($ask($llms), '('.$address.')'),
    ];
}

function ecAll(bool $offered): array
{
    return ['page' => $offered, 'sitemap' => $offered, 'llms' => $offered];
}

function ecOnSite(int $site, Closure $work): mixed
{
    return app(Tenancy::class)->enter($site, $work);
}

/** A post published in $category. */
function ecPost(Taxonomy $category, string $slug): void
{
    StorefrontCards::post($category, 'Bài '.$slug, $slug);
}

/** A product published in $category with Vietnamese words alone. */
function ecProduct(Taxonomy $category): Product
{
    return StorefrontCards::product('Đồ gá A', 'do-ga-a', $category);
}

beforeEach(function (): void {
    StorefrontCards::reset();
    $this->site = StorefrontCards::site();
});

it('offers a category from its first public item on, and its parent with it', function (): void {
    $child = ecOnSite($this->site, function (): Taxonomy {
        $parent = StorefrontCards::category('Dịch vụ', 'dich-vu', null, 'grid-news');

        return StorefrontCards::category('Gia công', 'gia-cong', $parent, 'grid-news');
    });
    expect(ecOffered('/dich-vu'))->toBe(ecAll(false))->and(ecOffered('/gia-cong'))->toBe(ecAll(false));

    ecOnSite($this->site, fn () => ecPost($child, 'bai-dau'));
    expect(ecOffered('/dich-vu'))->toBe(ecAll(true))->and(ecOffered('/gia-cong'))->toBe(ecAll(true));

    ecOnSite($this->site, fn () => Entry::query()->where('type', 'post')->firstOrFail()->update(['status' => 'draft']));
    expect(ecOffered('/dich-vu'))->toBe(ecAll(false))->and(ecOffered('/gia-cong'))->toBe(ecAll(false));
});

it('offers an empty category that says something of its own', function (?string $description, array $meta, bool $offered): void {
    ecOnSite($this->site, function () use ($description, $meta): void {
        $category = StorefrontCards::category('Tuyển dụng', 'tuyen-dung');
        $category->update(['meta' => $meta]);
        $category->translations()->update(['description' => $description]);
    });

    expect(ecOffered('/tuyen-dung'))->toBe(ecAll($offered));
})->with([
    'a description' => ['Chỗ làm mới mở hằng tháng.', [], true],
    'spaces alone' => ["  \n ", [], false],
    'blocks before the list' => [null, ['layout_blocks' => ['before_list' => ['vi' => ['blocks' => [['type' => 'heading', 'props' => ['text' => 'Vì sao chọn chúng tôi']]]]]]], true],
    'blocks after the list' => [null, ['layout_blocks' => ['after_list' => ['vi' => ['blocks' => [['type' => 'heading', 'props' => ['text' => 'Liên hệ']]]]]]], true],
    'an emptied slot' => [null, ['layout_blocks' => ['before_list' => ['vi' => ['blocks' => []]]]], false],
    'a hidden slot' => [null, ['layout_blocks' => ['before_list' => 'none', 'after_list' => 'none']], false],
    'blocks of a post, not of the list' => [null, ['layout_blocks' => ['after_post' => ['vi' => ['blocks' => [['type' => 'heading', 'props' => ['text' => 'Đọc thêm']]]]]]], false],
]);

it('judges each language by itself, blocks by the default language where it has none', function (): void {
    ecOnSite($this->site, function (): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['enabled' => true, 'is_public' => true]);
        foreach (['mot' => null, 'hai' => ['before_list' => ['vi' => ['blocks' => [['type' => 'heading', 'props' => ['text' => 'Chào']]]]]]] as $slug => $slots) {
            $category = StorefrontCards::category('Mục '.$slug, $slug, null, 'grid-news');
            $category->translations()->create(['locale' => 'en', 'name' => 'Section '.$slug, 'slug' => $slug]);
            SiteRoute::query()->create(['locale' => 'en', 'path' => '/'.$slug, 'taxonomy_id' => $category->id]);
            if ($slots !== null) {
                $category->update(['meta' => ['layout_blocks' => $slots]]);
            } else {
                ecPost($category, 'bai-viet');
            }
        }
    });

    expect(ecOffered('/mot'))->toBe(ecAll(true))
        ->and(ecOffered('/en/mot', llms: '/en/llms.txt'))->toBe(ecAll(false))
        ->and(ecOffered('/hai'))->toBe(ecAll(true))
        ->and(ecOffered('/en/hai', llms: '/en/llms.txt'))->toBe(ecAll(true));
});

it('follows what the products section lists: its products, or posts while there is none', function (): void {
    [$shop, $branch] = ecOnSite($this->site, function (): array {
        $shop = StorefrontCards::category('Sản phẩm', 'san-pham', null, 'grid-product', vocabulary: 'product_cat');
        StorefrontCards::catalog($shop);

        return [$shop, StorefrontCards::category('Đồ gá', 'do-ga', $shop, 'grid-product', vocabulary: 'product_cat')];
    });
    expect(ecOffered('/san-pham'))->toBe(ecAll(false))->and(ecOffered('/do-ga'))->toBe(ecAll(false));

    ecOnSite($this->site, fn () => ecPost($branch, 'bai-ve-do-ga'));
    expect(ecOffered('/san-pham'))->toBe(ecAll(true))->and(ecOffered('/do-ga'))->toBe(ecAll(true));

    // from the first product on the section lists products: the post is not shown there any more
    ecOnSite($this->site, fn () => StorefrontCards::product('Đồ gá A', 'do-ga-a'));
    expect(ecOffered('/san-pham'))->toBe(ecAll(true))->and(ecOffered('/do-ga'))->toBe(ecAll(false));
});

it('goes by what the list shows: a list of titles its own items, a card layout the whole branch', function (?string $parent, ?string $child, bool $offered): void {
    ecOnSite($this->site, function () use ($parent, $child): void {
        $top = StorefrontCards::category('Trên cùng', 'tren-cung', null, $parent);
        $middle = StorefrontCards::category('Ở giữa', 'o-giua', $top, $child);
        ecPost(StorefrontCards::category('Dưới cùng', 'duoi-cung', $middle), 'bai-duoi');
    });

    expect(ecOffered('/o-giua'))->toBe(ecAll($offered))->and(ecOffered('/duoi-cung'))->toBe(ecAll(true));
})->with([
    'titles' => [null, null, false],
    'cards' => [null, 'grid-news', true],
    'follows cards' => ['grid-news', '@parent', true],
    'follows titles' => ['category', '@parent', false],
    'follows a layout the theme has not' => ['gone', '@parent', false],
]);

it('lists the products that have words in the language, and offers the category by them', function (?string $template, bool $few): void {
    ecOnSite($this->site, function () use ($template): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['enabled' => true, 'is_public' => true]);
        $shop = StorefrontCards::category('Sản phẩm', 'san-pham', null, $template, vocabulary: 'product_cat');
        StorefrontCards::catalog($shop);
        $branch = StorefrontCards::category('Đồ gá', 'do-ga', $shop, $template === null ? null : '@parent', vocabulary: 'product_cat');
        foreach (['san-pham' => $shop, 'do-ga' => $branch] as $slug => $category) {
            $category->translations()->create(['locale' => 'en', 'name' => 'Section '.$slug, 'slug' => $slug]);
            SiteRoute::query()->create(['locale' => 'en', 'path' => '/'.$slug, 'taxonomy_id' => $category->id]);
        }
        ecProduct($branch);
    });
    // both ways of reading a language (ProductsInLanguage): its few words first, or the products in their order
    $english = fn (string $path): array => ecOffered($path, llms: '/en/llms.txt', before: fn () => ecOnSite($this->site, fn () => app(ProductsInLanguage::class)->learn('en', $few)));

    expect(ecOffered('/san-pham'))->toBe(ecAll(true))->and(ecOffered('/do-ga'))->toBe(ecAll(true))
        ->and($english('/en/san-pham'))->toBe(ecAll(false))->and($english('/en/do-ga'))->toBe(ecAll(false));

    ecOnSite($this->site, fn () => Product::query()->firstOrFail()->translations()->create(['locale' => 'en', 'name' => 'Jig A', 'slug' => 'jig-a']));
    expect($english('/en/san-pham'))->toBe(ecAll(true))->and($english('/en/do-ga'))->toBe(ecAll(true));
})->with([
    'titles' => [null, false],
    'cards' => ['grid-product', false],
    'cards, few words' => ['grid-product', true],
]);

it('keeps offering a category whose products are all sold out and hidden for a while', function (): void {
    ecOnSite($this->site, function (): void {
        $shop = StorefrontCards::category('Sản phẩm', 'san-pham', null, 'grid-product', vocabulary: 'product_cat');
        StorefrontCards::catalog($shop);
        ecProduct($shop)->update(['stock' => 0]);
        foreach (['mode' => ['value' => CatalogMode::COMMERCE], CatalogMode::DISPLAY => ['out_of_stock' => CatalogMode::OUT_HIDE]] as $key => $value) {
            SiteSetting::query()->updateOrCreate(['group_name' => CatalogMode::GROUP, 'key' => $key], ['value' => $value]);
        }
    });

    expect(ecOffered('/san-pham'))->toBe(ecAll(true));
});

it('offers the official documents by the ones their pages list', function (): void {
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => $this->site, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    [$circulars, $forms] = ecOnSite($this->site, function (): array {
        $laws = StorefrontCards::category('Văn bản', 'van-ban');
        $section = ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $laws->id]);
        // one the section covers beside its own category, not below it
        $forms = StorefrontCards::category('Biểu mẫu', 'bieu-mau');
        ContentSectionCategory::query()->create(['content_section_id' => $section->id, 'taxonomy_id' => $forms->id]);

        return [StorefrontCards::category('Thông tư', 'thong-tu', $laws), $forms];
    });
    foreach (['/van-ban', '/thong-tu', '/bieu-mau'] as $path) {
        expect(ecOffered($path))->toBe(ecAll(false));
    }

    ecOnSite($this->site, fn () => ecPost($forms, 'mau-1'));
    expect(ecOffered('/van-ban'))->toBe(ecAll(true))->and(ecOffered('/bieu-mau'))->toBe(ecAll(true))->and(ecOffered('/thong-tu'))->toBe(ecAll(false));

    ecOnSite($this->site, fn () => ecPost($circulars, 'thong-tu-1'));
    expect(ecOffered('/thong-tu'))->toBe(ecAll(true));
});

it('knows no other website’s items', function (): void {
    $other = StorefrontCards::site('Xưởng Khác', 'khac.platform.test');
    ecOnSite($other, fn () => ecPost(StorefrontCards::category('Tin', 'tin', null, 'grid-news'), 'bai-khac'));
    ecOnSite($this->site, fn () => StorefrontCards::category('Tin', 'tin', null, 'grid-news'));

    expect(ecOffered('/tin'))->toBe(ecAll(false))->and(ecOffered('/tin', 'khac.platform.test'))->toBe(ecAll(true));
});
