<?php

use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\ContactPageSetting;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * What visitors see of a product's price, stock and contact button follows the site's product settings
 * (CatalogMode) everywhere: its page, the category list, the blocks, the related products, the search,
 * the structured data, the Markdown reading, the sitemap and llms.txt. Nothing saved = no price, no
 * stock, the standard button.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/** The next request starts as Octane starts one: no scoped instance and no cached controller carried over. */
function offerFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

/** A site with one category page, a page of product blocks and three products: 12 left, none left, not tracked. */
function offerSite(string $host = 'mau.platform.test', string $name = 'Xưởng Mẫu'): int
{
    $siteId = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($siteId, function (): void {
        $at = fn (int $day): CarbonImmutable => CarbonImmutable::parse('2026-10-01 08:00', 'UTC')->addDays($day);
        $catalog = StorefrontCards::category('Sản phẩm', 'san-pham', null, 'grid-product');
        StorefrontCards::catalog($catalog);
        StorefrontCards::product('Khuôn còn hàng', 'khuon-con', $catalog, null, $at(3), 'Mô tả còn.')->update(['price' => 1250000, 'stock' => 12, 'sku' => 'KH-001']);
        StorefrontCards::product('Khuôn hết hàng', 'khuon-het', $catalog, null, $at(4), 'Mô tả hết.')->update(['price' => 90000, 'stock' => 0, 'sku' => 'KH-002']);
        StorefrontCards::product('Khuôn đặt làm', 'khuon-dat', $catalog, null, $at(2), 'Mô tả đặt.');
        StorefrontCards::page('/khoi', 'Khối', [
            ['type' => 'product_grid', 'props' => ['heading' => 'Lưới', 'limit' => 6]],
            ['type' => 'product_grid', 'props' => ['heading' => 'Ảnh', 'limit' => 6, 'variant' => 'overlay']],
        ]);
    });

    return $siteId;
}

/** @param array<string, mixed> $display */
function offerSettings(int $siteId, ?string $mode, array $display = []): void
{
    app(Tenancy::class)->enter($siteId, function () use ($mode, $display): void {
        if ($mode !== null) {
            SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => $mode]]);
        }
        if ($display !== []) {
            SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => CatalogMode::DISPLAY], ['value' => $display]);
        }
    });
    offerFresh();
}

function offerGet(string $path, string $host = 'mau.platform.test'): string
{
    offerFresh();

    return (string) test()->get("http://{$host}{$path}")->assertOk()->getContent();
}

/** @return array<string, mixed> the page's Product JSON-LD */
function offerLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $found);
    foreach ($found[1] as $json) {
        $data = json_decode($json, true);
        foreach (is_array($data) ? [$data, ...($data['@graph'] ?? [])] : [] as $node) {
            if (is_array($node) && ($node['@type'] ?? null) === 'Product') {
                return $node;
            }
        }
    }

    return [];
}

it('leaves the product page, the list and the blocks as they were with nothing saved', function (): void {
    $site = offerSite();
    $priced = [offerGet('/khuon-con'), offerGet('/san-pham'), offerGet('/khoi')];

    // the contact box, to the byte
    expect($priced[0])->toContain(<<<'HTML'
                        <div class="product__contact">
                            <p class="product__price">Giá theo yêu cầu – liên hệ để được báo giá.</p>
                            <div class="product__actions">
                                <a class="product__quote" href="/lien-he">Yêu cầu báo giá</a>
                            </div>
                        </div>
    HTML)
        ->and($priced[1])->toContain('Khuôn hết hàng')
        ->and($priced[1])->toMatch('#<h2 class="sf-card__title"><a class="sf-card__link" href="/khuon-con">Khuôn còn hàng</a></h2>\n        <span class="sf-card__foot"#')
        ->and($priced[2])->toMatch('#Khuôn còn hàng</a>\s*</h3>\n +<p class="entry-grid__outcome">#');
    foreach ($priced as $html) {
        expect($html)->not->toContain('₫')->not->toContain('__stock')->not->toContain('Hết hàng<')->not->toContain('product__offer');
    }
    expect(offerLd($priced[0]))->toHaveKey('name')->not->toHaveKey('offers');

    // the stored amounts change nothing a visitor is sent
    app(Tenancy::class)->enter($site, fn () => Product::query()->toBase()->update(['price' => null, 'stock' => null]));
    expect([offerGet('/khuon-con'), offerGet('/san-pham'), offerGet('/khoi')])->toBe($priced);
});

it('shows the reference price of a presenting site and keeps the contact button, with no stock', function (): void {
    $site = offerSite();
    offerSettings($site, 'brochure', ['reference_price' => true, 'stock_count' => true, 'out_of_stock' => 'hide']);

    $page = offerGet('/khuon-con');
    expect($page)->toContain("<p class=\"product__offer-price\">1.250.000\u{00A0}₫</p>")
        ->toContain('>Yêu cầu báo giá</a>')
        ->not->toContain('Giá theo yêu cầu')
        ->not->toContain('product__offer-stock')
        ->and(offerLd($page)['offers'] ?? null)->toMatchArray(['@type' => 'Offer', 'price' => 1250000, 'priceCurrency' => 'VND'])
        ->and(offerLd($page)['offers'])->not->toHaveKey('availability')
        // the choices of the selling mode do nothing here: the product with none left stays listed
        ->and(offerGet('/san-pham'))->toContain("<p class=\"sf-card__price\">90.000\u{00A0}₫</p>")->toContain('Khuôn hết hàng')->not->toContain('sf-card__stock')
        ->and(offerGet('/khoi'))->toContain('entry-grid__price')->toContain('sf-card__price');

    // a product without a price keeps the line that says so, and offers nothing in its data
    $asked = offerGet('/khuon-dat');
    expect($asked)->toContain('Giá theo yêu cầu')->not->toContain('product__offer')
        ->and(offerLd($asked))->not->toHaveKey('offers');
});

it('shows price and stock when selling, the number left only when asked', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce');

    $in = offerGet('/khuon-con');
    $out = offerGet('/khuon-het');
    expect($in)->toContain('<p class="product__offer-stock">Còn hàng</p>')
        ->and(offerLd($in)['offers']['availability'] ?? null)->toBe('https://schema.org/InStock')
        ->and($out)->toContain('<p class="product__offer-stock">Hết hàng</p>')
        ->and(offerLd($out)['offers']['availability'] ?? null)->toBe('https://schema.org/OutOfStock')
        ->and(offerGet('/khuon-dat'))->not->toContain('product__offer')
        ->and(offerGet('/san-pham'))->toContain('<p class="sf-card__stock">Hết hàng</p>')->toContain('<p class="sf-card__stock">Còn hàng</p>')
        ->and(offerGet('/khuon-con?format=markdown'))->toContain('1.250.000 ₫')->toContain('Còn hàng');

    offerSettings($site, null, ['stock_count' => true]);
    expect(offerGet('/khuon-con'))->toContain('<p class="product__offer-stock">Còn 12 sản phẩm</p>')
        ->and(offerGet('/khuon-het'))->toContain('<p class="product__offer-stock">Hết hàng</p>')
        ->and(offerGet('/khoi'))->toContain('<p class="entry-grid__stock">Còn 12 sản phẩm</p>')->toContain('<p class="sf-card__stock">Còn 12 sản phẩm</p>');
});

it('shows a running sale with the earlier price struck out, and lets the edge keep the page only until it ends', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce');
    $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'UTC'));
    app(Tenancy::class)->enter($site, fn () => Product::query()->where('sku', 'KH-001')->first()?->update(['sale_price' => 990000, 'sale_ends_at' => now()->addMinutes(2)]));

    foreach (['/khuon-con', '/san-pham', '/khoi'] as $path) {
        offerFresh();
        $response = $this->get('http://mau.platform.test'.$path)->assertOk();
        expect((string) $response->getContent())->toContain("990.000\u{00A0}₫")->toContain("<span class=\"sr-only\">Giá gốc </span>1.250.000\u{00A0}₫</s>");
        preg_match('/s-maxage=(\d+)/', (string) $response->headers->get('Cache-Control'), $kept);
        expect((int) ($kept[1] ?? 0))->toBeGreaterThan(0)->toBeLessThanOrEqual(120);
    }
    expect(offerLd(offerGet('/khuon-con'))['offers']['price'] ?? null)->toBe(990000)
        ->and(offerGet('/khuon-con?format=markdown'))->toContain('1.250.000 ₫~~');

    $this->travel(3)->minutes();
    expect(offerGet('/khuon-con'))->not->toContain('990.000')->toContain("<p class=\"product__offer-price\">1.250.000\u{00A0}₫</p>");
});

it('takes a product out of stock off every list, block, search and sitemap when asked, and still answers on its own page', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce', ['out_of_stock' => 'hide']);

    $lists = ['/san-pham', '/khoi', '/khuon-con', '/tim-kiem?q=khuon', '/sitemap.xml', '/llms.txt'];
    foreach ($lists as $path) {
        expect(offerGet($path))->not->toContain('khuon-het')->toContain('khuon-dat');
    }
    $suggest = (string) $this->getJson('http://mau.platform.test'.PathBuilder::SUGGEST_PATH.'?q=khuon')->getContent();
    expect($suggest)->not->toContain('khuon-het')
        ->and(offerGet('/khuon-het'))->toContain('Hết hàng')->toContain('<h1 class="product__title">Khuôn hết hàng</h1>');

    // listed again once some are left
    app(Tenancy::class)->enter($site, fn () => Product::query()->where('sku', 'KH-002')->first()?->update(['stock' => 1]));
    foreach ($lists as $path) {
        expect(offerGet($path))->toContain('khuon-het');
    }
});

it('counts no products beside a category in the suggestions while the sold out ones are hidden', function (): void {
    $site = offerSite();
    app(Tenancy::class)->enter($site, function (): void {
        // the category of the products section is a post category here, with one of each kind below it; the last lists posts
        $catalog = Taxonomy::query()->whereHas('translations', fn ($q) => $q->where('slug', 'san-pham'))->firstOrFail();
        $below = StorefrontCards::category('Jig hàn', 'jig-han', $catalog);
        StorefrontCards::product('Jig một', 'jig-mot', $below);
        $typed = StorefrontCards::category('Dao phay', 'dao-phay', $catalog, vocabulary: 'product_cat');
        StorefrontCards::product('Dao một', 'dao-mot', $typed);
        StorefrontCards::post(StorefrontCards::category('Tin xưởng', 'tin-xuong'), 'Tin một', 'tin-mot');
    });
    $meta = fn (string $typed): mixed => collect((array) $this->getJson('http://mau.platform.test'.PathBuilder::SUGGEST_PATH.'?q='.urlencode($typed))->json('items'))->firstWhere('label', $typed)['meta'] ?? null;
    $all = fn (): array => array_map($meta, ['Sản phẩm', 'Jig hàn', 'Dao phay', 'Tin xưởng']);
    offerSettings($site, 'commerce', ['out_of_stock' => 'show']);
    expect($all())->toBe(['Bài viết · 5 mục', 'Bài viết · 1 mục', 'Sản phẩm · 1 mục', 'Bài viết · 1 mục']);

    offerSettings($site, 'commerce', ['out_of_stock' => 'hide']);
    expect($all())->toBe(['Bài viết', 'Bài viết', 'Sản phẩm', 'Bài viết · 1 mục']);
});

it('fills a list page and its next page past the hidden products', function (): void {
    $site = offerSite();
    app(Tenancy::class)->enter($site, function (): void {
        $catalog = Taxonomy::query()->whereHas('translations', fn ($q) => $q->where('slug', 'san-pham'))->firstOrFail();
        foreach (range(1, 30) as $n) {
            // every other one has none left: 15 listed, plus the two of the site itself
            StorefrontCards::product("Hàng {$n}", "hang-{$n}", $catalog, null, CarbonImmutable::parse('2026-10-10', 'UTC')->addHours($n))->update(['stock' => $n % 2]);
        }
    });
    offerSettings($site, 'commerce', ['out_of_stock' => 'hide']);

    $count = fn (string $html): int => substr_count($html, '<article class="sf-card');
    $first = offerGet('/san-pham');
    $second = offerGet('/san-pham?page=2');
    expect($count($first))->toBe(12)->and($first)->toContain('?page=2')
        ->and($count($second))->toBe(5)->and($second)->not->toContain('?page=3');
});

it('prints the contact button in the words of each language, escaped, else the standard ones', function (): void {
    $site = offerSite();
    app(Tenancy::class)->enter($site, function (): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    });
    offerSettings($site, null, ['contact_label' => ['vi' => 'Hỏi giá <b>& mẫu', 'en' => '']]);

    expect(offerGet('/khuon-con'))->toContain('>Hỏi giá &lt;b&gt;&amp; mẫu</a>');
    app(Tenancy::class)->enter($site, function (): void {
        expect(app(CatalogMode::class)->contactLabel('en'))->toBeNull()
            ->and(app(CatalogMode::class)->contactLabel('vi'))->toBe('Hỏi giá <b>& mẫu');
    });
});

it('reads a broken setting as nothing chosen', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce', ['reference_price' => 'yes', 'stock_count' => 1, 'out_of_stock' => 'gone', 'contact_label' => 'x']);

    app(Tenancy::class)->enter($site, function (): void {
        expect(app(CatalogMode::class)->display())->toBe(['reference_price' => false, 'stock_count' => false, 'out_of_stock' => 'show', 'contact_label' => []]);
    });
});

it('keeps one website\'s choices to itself', function (): void {
    $one = offerSite();
    offerSite('khac.platform.test', 'Xưởng Khác');
    offerSettings($one, 'commerce', ['out_of_stock' => 'hide', 'contact_label' => ['vi' => 'Gọi cho xưởng']]);

    expect(offerGet('/san-pham'))->not->toContain('khuon-het')->toContain('sf-card__price')
        ->and(offerGet('/san-pham', 'khac.platform.test'))->toContain('khuon-het')->not->toContain('sf-card__price')
        ->and(offerGet('/khuon-con', 'khac.platform.test'))->toContain('>Yêu cầu báo giá</a>')->not->toContain('Gọi cho xưởng');
});

it('adds no query to a product page, a list or a block, whatever is chosen', function (): void {
    $site = offerSite();
    $cost = function (string $path): int {
        offerGet($path);
        offerFresh();

        return countQueries(fn () => test()->get('http://mau.platform.test'.$path)->assertOk());
    };
    $paths = ['/khuon-con', '/san-pham', '/khoi', '/tim-kiem?q=khuon'];
    $before = array_map($cost, $paths);
    offerSettings($site, 'commerce', ['stock_count' => true, 'contact_label' => ['vi' => 'Hỏi giá']]);

    expect(array_map($cost, $paths))->toBe($before);
});

it('lets the edge keep a page only until a sale that has not started yet begins', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce');
    $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'UTC'));
    app(Tenancy::class)->enter($site, fn () => Product::query()->where('sku', 'KH-001')->first()?->update(['sale_price' => 990000, 'sale_starts_at' => now()->addMinutes(2)]));

    foreach (['/khuon-con', '/san-pham', '/khoi'] as $path) {
        offerFresh();
        $response = $this->get('http://mau.platform.test'.$path)->assertOk();
        expect((string) $response->getContent())->not->toContain('990.000');
        preg_match('/s-maxage=(\d+)/', (string) $response->headers->get('Cache-Control'), $kept);
        expect((int) ($kept[1] ?? 0))->toBeGreaterThan(0)->toBeLessThanOrEqual(120);
    }

    $this->travel(3)->minutes();
    expect(offerGet('/khuon-con'))->toContain("990.000\u{00A0}₫");
});

it('lets the edge keep a block ordered by price only until a sale brings another product in', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce');
    $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'UTC'));
    app(Tenancy::class)->enter($site, function (): void {
        Product::query()->where('sku', 'KH-001')->first()?->update(['sale_price' => 40000, 'sale_starts_at' => now()->addMinutes(2)]);
        $other = StorefrontCards::category('Phụ kiện', 'phu-kien', null, 'grid-product', 2);
        StorefrontCards::product('Ốc vít', 'oc-vit', $other, null, CarbonImmutable::parse('2026-10-02 08:00', 'UTC'), 'Mô tả ốc.')->update(['price' => 1000000, 'sku' => 'OC-001']);
        $one = ['heading' => 'Một', 'limit' => 1];
        StorefrontCards::page('/moi-nhat', 'Mới', [['type' => 'product_grid', 'props' => $one]]);
        StorefrontCards::page('/re-nhat', 'Rẻ', [['type' => 'product_grid', 'props' => $one + ['sort' => 'price_asc']]]);
        StorefrontCards::page('/dang-giam', 'Giảm', [['type' => 'product_grid', 'props' => $one + ['on_sale_only' => true]]]);
        StorefrontCards::page('/phu-kien-re', 'Phụ', [['type' => 'product_grid', 'props' => $one + ['sort' => 'price_asc', 'source' => 'category', 'taxonomy_key' => $other->refresh()->ulid]]]);
    });
    $kept = function (string $path): int {
        offerFresh();
        $response = $this->get('http://mau.platform.test'.$path)->assertOk();
        preg_match('/s-maxage=(\d+)/', (string) $response->headers->get('Cache-Control'), $found);
        expect((string) $response->getContent())->not->toContain('Khuôn còn hàng');

        return (int) ($found[1] ?? 0);
    };

    // the product whose sale starts is on none of these pages yet; the last two do not choose by its price
    expect($kept('/re-nhat'))->toBeGreaterThan(0)->toBeLessThanOrEqual(120)
        ->and($kept('/dang-giam'))->toBeGreaterThan(0)->toBeLessThanOrEqual(120)
        ->and($kept('/moi-nhat'))->toBeGreaterThan(120)
        ->and($kept('/phu-kien-re'))->toBeGreaterThan(120);

    $this->travel(3)->minutes();
    foreach (['/re-nhat', '/dang-giam'] as $path) {
        expect(offerGet($path))->toContain('Khuôn còn hàng')->toContain("40.000\u{00A0}₫");
    }
});

it('prints the second language\'s own button words on that language\'s page', function (): void {
    $site = offerSite();
    app(Tenancy::class)->enter($site, function (): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        $product = Product::query()->where('sku', 'KH-001')->firstOrFail();
        $product->translations()->create(['locale' => 'en', 'name' => 'Mould in stock', 'slug' => 'mould-in']);
        app(RouteSync::class)->syncProduct($product->id, null, 'en', 'mould-in');
        // the button leads to the contact page, so that page has an address in the language too
        $setting = SiteSetting::query()->where('group_name', ContactPageSetting::GROUP)->where('key', ContactPageSetting::KEY)->firstOrFail();
        $contact = Entry::query()->where('ulid', ContactPageSetting::ulid($setting->value))->firstOrFail();
        $contact->translations()->create(['locale' => 'en', 'title' => 'Contact', 'slug' => 'contact', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/contact', 'entry_id' => $contact->id]);
    });
    offerSettings($site, null, ['contact_label' => ['vi' => 'Hỏi giá', 'en' => 'Ask us']]);

    expect(offerGet('/en/mould-in'))->toContain('>Ask us</a>')->not->toContain('Hỏi giá')
        ->and(offerGet('/khuon-con'))->toContain('>Hỏi giá</a>')->not->toContain('Ask us');
});

it('gives no link to a product list that would be empty, and the list itself says it has no products', function (): void {
    $site = offerSite();
    app(Tenancy::class)->enter($site, function (): void {
        Product::query()->update(['stock' => 0]);
        StorefrontCards::category('Khuôn dập', 'khuon-dap', Taxonomy::query()->whereHas('translations', fn ($q) => $q->where('slug', 'san-pham'))->firstOrFail());
    });
    $link = fn (): ?string => app(Tenancy::class)->enter($site, fn (): ?string => app(ProductIndexLink::class)->for('vi'));
    offerSettings($site, 'commerce', ['out_of_stock' => 'show']);
    expect($link())->toEndWith('/san-pham');

    offerSettings($site, null, ['out_of_stock' => 'hide']);
    expect($link())->toBeNull();
    foreach (['/san-pham', '/khuon-dap'] as $path) {
        expect(offerGet($path))->toContain(__('storefront.no_products'))
            ->not->toContain('<article class="sf-card')->not->toContain(__('storefront.empty_category_title'));
    }
});

it('lets a block\'s ticks take away price, earlier price, stock and photo, and add the sale\'s percent', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce');
    $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'UTC'));
    app(Tenancy::class)->enter($site, fn () => Product::query()->where('sku', 'KH-001')->first()?->update(['sale_price' => 990000, 'sale_ends_at' => now()->addDay()]));
    $cards = function (array $ticks, string $variant = 'grid') use ($site): array {
        offerFresh(); // before entering the website: it drops the website entered as well

        return app(Tenancy::class)->enter($site, fn (): array => collect(app(ProductGridComponent::class)->data(['variant' => $variant, 'limit' => 6, 'locale' => 'vi'] + $ticks)['items'])->keyBy('title')->all());
    };
    $sale = "990.000\u{00A0}₫";
    $before = "1.250.000\u{00A0}₫";

    foreach (['grid', 'overlay'] as $variant) {
        expect($cards([], $variant)['Khuôn còn hàng']['offer'])->toMatchArray(['price' => $sale, 'was' => $before])->not->toHaveKey('off')
            // 260.000 of 1.250.000 is 20.8%
            ->and($cards(['show_badge' => true], $variant)['Khuôn còn hàng']['offer']['off'])->toBe(21)
            ->and($cards(['show_badge' => true], $variant)['Khuôn hết hàng']['offer'])->not->toHaveKey('off')
            ->and($cards(['show_compare' => false], $variant)['Khuôn còn hàng']['offer'])->toMatchArray(['price' => $sale, 'was' => ''])
            ->and($cards(['show_price' => false], $variant)['Khuôn còn hàng']['offer'])->toMatchArray(['amount' => null, 'price' => '', 'was' => '', 'state' => 'in'])
            ->and($cards(['show_price' => false, 'show_badge' => true], $variant)['Khuôn còn hàng']['offer'])->toMatchArray(['price' => '', 'off' => 21])
            ->and($cards(['show_stock' => false], $variant)['Khuôn hết hàng']['offer'])->toMatchArray(['state' => null, 'stock' => ''])
            ->and($cards(['show_price' => false, 'show_stock' => false], $variant)['Khuôn còn hàng'])->not->toHaveKey('offer');
    }

    // the queries of the block are the same with every tick
    $queries = function (array $ticks) use ($cards): int {
        $cards($ticks);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $cards($ticks);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    expect($queries(['show_image' => false, 'show_price' => false, 'show_badge' => true]))->toBe($queries([]));

    // what a tick hides is not in the page nor in its Markdown reading
    app(Tenancy::class)->enter($site, fn () => StorefrontCards::page('/an-gia', 'Ẩn giá', [
        ['type' => 'product_grid', 'props' => ['heading' => 'Lưới', 'limit' => 6, 'show_price' => false, 'show_image' => false, 'show_badge' => true]],
    ]));
    foreach (['/an-gia', '/an-gia?format=markdown'] as $path) {
        expect(offerGet($path))->toContain('Khuôn còn hàng')->toContain('-21%')->not->toContain('990.000')->not->toContain('1.250.000')->not->toContain('<img class="entry-grid__image"');
    }

    // the website's own choice stays above the block's
    offerSettings($site, 'brochure');
    expect($cards(['show_price' => true, 'show_compare' => true, 'show_badge' => true, 'show_stock' => true])['Khuôn còn hàng'])->not->toHaveKey('offer');
});

it('moves a product in the blocks of a public page when its stock, its flag or its name changes', function (): void {
    $site = offerSite();
    offerSettings($site, 'commerce');
    app(Tenancy::class)->enter($site, function (): void {
        foreach (['last' => ['out_of_stock' => 'last'], 'hide' => ['out_of_stock' => 'hide'], 'featured' => ['sort' => 'featured'], 'title' => ['sort' => 'title']] as $path => $props) {
            StorefrontCards::page('/khoi-'.$path, 'Khối', [['type' => 'product_grid', 'props' => $props + ['limit' => 6]]]);
        }
    });
    $order = static function (string $path): array {
        preg_match_all('#href="[^"]*/khuon-(con|het|dat)"#', offerGet($path), $found);

        return array_values(array_unique($found[1]));
    };
    $change = static fn (string $sku, Closure $write) => app(Tenancy::class)->enter($site, fn () => $write(Product::query()->where('sku', $sku)->firstOrFail()));

    expect($order('/khoi-last'))->toBe(['con', 'dat', 'het'])->and($order('/khoi-hide'))->toBe(['con', 'dat'])
        ->and($order('/khoi-featured'))->toBe(['het', 'con', 'dat'])->and($order('/khoi-title'))->toBe(['con', 'dat', 'het']);

    $change('KH-002', fn (Product $product) => $product->update(['stock' => 3]));
    $change('KH-001', fn (Product $product) => $product->update(['stock' => 0, 'is_featured' => true]));
    $change('KH-001', fn (Product $product) => $product->translations()->first()?->update(['name' => 'Vòng còn hàng']));

    expect($order('/khoi-last'))->toBe(['het', 'dat', 'con'])->and($order('/khoi-hide'))->toBe(['het', 'dat'])
        ->and($order('/khoi-featured'))->toBe(['con', 'het', 'dat'])->and($order('/khoi-title'))->toBe(['dat', 'het', 'con']);
});
