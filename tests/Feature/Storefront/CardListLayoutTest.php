<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Tests\Fixtures\StorefrontCards;

/*
 * Category lists as card grids (list templates grid-news / grid-project / grid-product): the title
 * band is the page's one h1 and card titles are h2; the first photo is high priority, the rest
 * lazy; child-category chips link to the children's own pages; a parent lists its whole subtree;
 * a category under the catalog root lists its products on either layout; dates are the site's
 * local day; empty lists say so; another site's rows never show.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/** A site with a news tree (2 routed children + 1 unrouted) and a catalog with a child category. */
function cardSite(string $name = 'Xưởng Mẫu', string $host = 'mau.platform.test', ?string $newsTemplate = 'grid-news', ?string $catalogTemplate = 'grid-product'): int
{
    $siteId = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($siteId, function () use ($newsTemplate, $catalogTemplate, $name): void {
        $photo = StorefrontCards::media('anh-'.md5($name), 960, 600);
        $news = StorefrontCards::news();
        $news->update(['list_template' => $newsTemplate]);
        $internal = StorefrontCards::category('Tin nội bộ', 'tin-noi-bo', $news, $newsTemplate, 1);
        $industry = StorefrontCards::category('Tin ngành', 'tin-nganh', $news, $newsTemplate, 2);
        $hidden = StorefrontCards::category('Lưu trữ', 'luu-tru', $news, $newsTemplate, 3, false);

        $at = fn (int $day): CarbonImmutable => CarbonImmutable::parse('2026-10-01 08:00', 'UTC')->addDays($day);
        StorefrontCards::post($news, 'Tin gốc một', 'tin-goc-mot', $at(1), excerpt: 'Tóm tắt gốc.', cover: $photo);
        StorefrontCards::post($news, 'Tin gốc hai', 'tin-goc-hai', $at(2), cover: $photo);
        StorefrontCards::post($internal, 'Họp toàn xưởng', 'hop-toan-xuong', CarbonImmutable::parse('2026-10-09 23:30', 'UTC'), cover: $photo);
        StorefrontCards::post($internal, 'Đào tạo an toàn', 'dao-tao-an-toan', $at(4), cover: $photo);
        StorefrontCards::post($industry, 'Xu hướng CNC', 'xu-huong-cnc', $at(5), cover: $photo);
        StorefrontCards::post($hidden, 'Tin cũ', 'tin-cu', $at(0));

        $catalog = StorefrontCards::category('Sản phẩm', 'san-pham', null, $catalogTemplate);
        StorefrontCards::catalog($catalog);
        $jigs = StorefrontCards::category('Đồ gá', 'do-ga', $catalog, $catalogTemplate, 1);
        $welding = StorefrontCards::category('Đồ gá hàn', 'do-ga-han', $jigs, $catalogTemplate, 1);
        StorefrontCards::category('Khuôn', 'khuon', $catalog, $catalogTemplate, 2);
        StorefrontCards::product('Jig kiểm VF7', 'jig-vf7', $jigs, $photo, $at(3));
        StorefrontCards::product('Gá hàn sườn', 'ga-han-suon', $welding, $photo, $at(2));
        StorefrontCards::product('Bàn máp', 'ban-map', $catalog, $photo, $at(1));
    });

    return $siteId;
}

function cardPage(string $path, string $host = 'mau.platform.test'): string
{
    return test()->get('http://'.$host.$path)->assertOk()->getContent();
}

it('makes the title band the one h1 and card titles h2', function (string $path): void {
    cardSite();
    $html = cardPage($path);

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toMatch('#<h1 class="page-band__title">[^<]+</h1>#')
        ->and($html)->toContain('<h2 class="sf-card__title"><a class="sf-card__link"')
        ->and($html)->not->toContain('<h3 class="sf-card__title"');
})->with(['/tin-tuc', '/san-pham']);

it('loads the first photo with high priority and the rest lazily', function (): void {
    cardSite();
    preg_match_all('#<img class="sf-card__img"[^>]*>#', cardPage('/tin-tuc'), $images);

    expect($images[0])->toHaveCount(5)
        ->and($images[0][0])->toContain('loading="eager" fetchpriority="high"');
    foreach (array_slice($images[0], 1) as $image) {
        expect($image)->toContain('loading="lazy" decoding="async" fetchpriority="low"');
    }
});

it('leads each list page with exactly one high-priority image', function (string $path): void {
    cardSite();

    expect(preg_match_all('#<img\b[^>]*\sfetchpriority="high"#', cardPage($path)))->toBe(1);
})->with(['/tin-tuc', '/san-pham']);

it('frames photos by kind: 8:5 for news and projects, 4:3 for products', function (): void {
    cardSite();
    expect(cardPage('/tin-tuc'))->toContain('sf-card--news')->toContain('sf-card__frame--8x5')->not->toContain('sf-card__frame--4x3')
        ->and(cardPage('/san-pham'))->toContain('sf-card--product')->toContain('sf-card__frame--4x3');

    app(Tenancy::class)->enter(1, fn () => StorefrontCards::news()->update(['list_template' => 'grid-project']));
    expect(cardPage('/tin-tuc'))->toContain('sf-card--project')->toContain('<span class="sf-card__shade" aria-hidden="true"></span>');
});

it('links chips to the routed children, marks the current one and skips a child without a route', function (): void {
    cardSite();
    $parent = cardPage('/tin-tuc');
    $child = cardPage('/tin-noi-bo');

    expect($parent)->toContain('<nav class="sf-chips" aria-label="Chuyên mục">')
        ->and($parent)->toContain('<a class="sf-chips__chip" href="/tin-tuc" aria-current="page">Tất cả</a>')
        ->and($parent)->toContain('<a class="sf-chips__chip" href="/tin-noi-bo">Tin nội bộ</a>')
        ->and($parent)->toContain('<a class="sf-chips__chip" href="/tin-nganh">Tin ngành</a>')
        ->and($parent)->not->toMatch('#class="sf-chips__chip"[^>]*>Lưu trữ#')
        ->and(strpos($parent, 'Tin nội bộ</a>'))->toBeLessThan(strpos($parent, 'Tin ngành</a>'))
        ->and($child)->toContain('<a class="sf-chips__chip" href="/tin-tuc">Tất cả</a>')
        ->and($child)->toContain('<a class="sf-chips__chip" href="/tin-noi-bo" aria-current="page">Tin nội bộ</a>');
});

it('lists the whole subtree on a card layout and only its own posts on the titles layout', function (): void {
    cardSite();
    $cards = cardPage('/tin-tuc');
    expect($cards)->toContain('Họp toàn xưởng')->toContain('Xu hướng CNC')->toContain('Tin gốc một')->toContain('Tin cũ')
        ->and($cards)->toContain('<span class="sf-card__chip">Tin nội bộ</span>');

    app(Tenancy::class)->enter(1, fn () => StorefrontCards::news()->update(['list_template' => null]));
    $titles = cardPage('/tin-tuc');
    expect($titles)->toContain('Tin gốc một')->toContain('Tin gốc hai')
        ->and($titles)->not->toContain('Họp toàn xưởng')->not->toContain('Xu hướng CNC');
});

it('lists a child product category’s products on either layout', function (?string $template, array $shown, array $hidden): void {
    cardSite(catalogTemplate: $template);
    $html = cardPage('/do-ga');

    foreach ($shown as $name) {
        expect($html)->toContain($name);
    }
    foreach ($hidden as $name) {
        expect($html)->not->toContain($name);
    }
    expect($html)->not->toContain(__('storefront.no_posts'));
})->with([
    'card layout: the subtree' => ['grid-product', ['Jig kiểm VF7', 'Gá hàn sườn'], ['Bàn máp']],
    'titles layout: its own' => [null, ['Jig kiểm VF7'], ['Gá hàn sườn', 'Bàn máp']],
]);

it('dates news cards by the site’s local day', function (): void {
    cardSite();

    expect(cardPage('/tin-noi-bo'))->toContain('<time class="sf-card__date" datetime="2026-10-10">10/10/2026</time>');
});

it('says so when a list is empty, with a way back to all', function (): void {
    cardSite();
    expect(cardPage('/khuon'))->toContain('<div class="sf-empty-box">')->toContain('Chưa có sản phẩm nào.')
        ->toContain('<a class="sf-empty-box__link" href="/san-pham">Tất cả</a>');

    app(Tenancy::class)->enter(1, fn () => StorefrontCards::category('Tin trống', 'tin-trong', StorefrontCards::news(), 'grid-news', 4));
    // a news category says so as the board draws it, its button to the parent list's newest news
    expect(cardPage('/tin-trong'))->toContain('Chuyên mục này chưa có bài viết')->toContain('<a class="sf-empty-state__button" href="/tin-tuc">Xem tin mới nhất');
});

it('never shows another site’s categories or products', function (): void {
    cardSite();
    $other = cardSite('Xưởng Khác', 'khac.platform.test');
    app(Tenancy::class)->enter($other, function (): void {
        $catalog = Taxonomy::query()->whereHas('translations', fn ($q) => $q->where('slug', 'do-ga'))->firstOrFail();
        StorefrontCards::category('Chỉ ở site khác', 'chi-o-site-khac', $catalog, 'grid-product', 5);
        StorefrontCards::product('Sản phẩm site khác', 'san-pham-site-khac', $catalog, null);
    });

    $html = cardPage('/do-ga').cardPage('/san-pham').cardPage('/tin-tuc');

    expect($html)->not->toContain('Chỉ ở site khác')->not->toContain('Sản phẩm site khác')
        ->and(cardPage('/do-ga', 'khac.platform.test'))->toContain('Sản phẩm site khác')->toContain('Chỉ ở site khác');
});

it('gives each list card kind its footer: “Đọc thêm” news, “Xem dự án” projects, “Chi tiết” products', function (): void {
    cardSite();
    $news = cardPage('/tin-tuc');
    $products = cardPage('/san-pham');

    expect($news)->toContain('<span class="sf-card__more sf-card__row-hide" aria-hidden="true">Đọc thêm')
        ->not->toContain('Xem dự án')
        ->and($products)->toContain('<span class="sf-card__foot" aria-hidden="true"><span class="sf-card__more">Chi tiết')
        ->and(substr_count($products, 'class="sf-card__foot"'))->toBe(3)
        ->and($products)->toContain('class="sf-grid sf-grid--3p"');

    app(Tenancy::class)->enter(1, fn () => StorefrontCards::news()->update(['list_template' => 'grid-project']));
    $projects = cardPage('/tin-tuc');
    expect($projects)->toContain('Xem dự án <span class="sf-card__arrow">→</span>')
        ->and($projects)->toContain('<span class="sf-card__tag sf-card__row-hide">Tin nội bộ</span>')
        ->and($projects)->toContain('sf-card sf-card--project sf-card--list sf-card--row')
        ->and($projects)->not->toContain('sf-card--featured');
});

it('leads page 1 of a news list with one featured card, then compact rows; a later page is a plain grid', function (): void {
    cardSite();
    $html = cardPage('/tin-tuc');

    expect(substr_count($html, 'sf-card--featured'))->toBe(1)
        ->and($html)->toMatch('#<article class="sf-card sf-card--news sf-card--featured">.*?<h2 class="sf-card__title"><a class="sf-card__link" href="/tin-noi-bo/hop-toan-xuong">Họp toàn xưởng</a></h2>#s')
        ->and($html)->toContain('<span class="sf-card__flag">Nổi bật</span>')
        ->and($html)->toContain('Đọc bài viết <span class="sf-card__arrow">→</span>')
        ->and(substr_count($html, 'sf-card sf-card--news sf-card--list sf-card--row'))->toBe(5)
        ->and(preg_match_all('#<img\b[^>]*\sfetchpriority="high"#', $html))->toBe(1);

    // Three posts or fewer: no featured card.
    $few = cardPage('/tin-noi-bo');
    expect($few)->not->toContain('sf-card--featured');
});

it('keeps the block card looks free of the list footers', function (): void {
    cardSite();
    app(Tenancy::class)->enter(1, fn () => StorefrontCards::page('/khoi', 'Khối', [
        ['type' => 'product_grid', 'props' => ['variant' => 'overlay', 'limit' => 6]],
        ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'tin-tuc', 'variant' => 'news-cards', 'limit' => 6]],
    ]));
    $html = cardPage('/khoi');

    expect($html)->toContain('sf-card--product-overlay')
        ->not->toContain('sf-card__foot')
        ->not->toContain('sf-card--list')
        ->not->toContain('sf-card--featured');
});

it('gives the one high-priority photo to the first grid card with a photo when the featured card has none and the list has no cover', function (): void {
    cardSite();
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereHas('translations', fn ($q) => $q->where('slug', 'hop-toan-xuong'))->update(['meta' => []]));
    $html = cardPage('/tin-tuc');

    expect($html)->toContain('sf-card--featured')
        ->and(preg_match_all('#<img\b[^>]*\sfetchpriority="high"#', $html))->toBe(1);
});

it('keeps exactly one high-priority photo when the list cover and a featured card both have photos', function (): void {
    cardSite();
    app(Tenancy::class)->enter(1, function (): void {
        StorefrontCards::news()->update(['cover_media_id' => StorefrontCards::media('bia-tin-tuc', 1600, 600)->id]);
    });
    $html = cardPage('/tin-tuc');

    expect($html)->toContain('sf-card--featured')->toContain('page-band__bg')
        ->and(preg_match_all('#<img\b[^>]*\sfetchpriority="high"#', $html))->toBe(1);
});
