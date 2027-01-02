<?php

use App\Modules\Tenancy\Context\Tenancy;
use Tests\Fixtures\StorefrontCards;

/*
 * A card of the plain grid without a photo: a product grid keeps the photo's place with the empty tile, as does
 * a list where another card has a photo; a list where nobody has one stays plain text.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/** @param array<string, mixed> $block */
function photoPlacePage(Closure $seed, array $block): string
{
    $siteId = StorefrontCards::site();
    app(Tenancy::class)->enter($siteId, function () use ($seed, $block): void {
        $category = StorefrontCards::category('Mục', 'muc');
        $seed($category);
        StorefrontCards::page('/khoi', 'Các khối', [$block]);
    });

    return test()->get('http://mau.platform.test/khoi')->assertOk()->getContent();
}

it('keeps the photo place of a product grid where no product has a photo', function (): void {
    $html = photoPlacePage(function ($category): void {
        StorefrontCards::catalog($category);
        StorefrontCards::product('Khuôn dập', 'khuon-dap', $category);
        StorefrontCards::product('Đồ gá', 'do-ga', $category);
    }, ['type' => 'product_grid', 'props' => ['heading' => 'Sản phẩm']]);

    expect(substr_count($html, '<div class="entry-grid__photo sf-nopic"></div>'))->toBe(2)
        ->and($html)->not->toContain('class="entry-grid__image"');
});

it('gives the post without a photo the empty tile when another post of the list has one', function (): void {
    $html = photoPlacePage(function ($category): void {
        StorefrontCards::post($category, 'Có ảnh', 'co-anh', cover: StorefrontCards::media('card', 960, 720));
        StorefrontCards::post($category, 'Không ảnh', 'khong-anh');
    }, ['type' => 'entry_grid', 'props' => ['heading' => 'Bài', 'taxonomy_slug' => 'muc']]);

    expect(substr_count($html, '<div class="entry-grid__photo sf-nopic"></div>'))->toBe(1)
        ->and(substr_count($html, 'class="entry-grid__image"'))->toBe(1);
});

it('gives a picture value no browser may load the empty tile', function (): void {
    $html = photoPlacePage(function ($category): void {
        StorefrontCards::post($category, 'Có ảnh', 'co-anh', cover: StorefrontCards::media('card', 960, 720));
        StorefrontCards::post($category, 'Đường dẫn cụt', 'duong-dan-cut', meta: ['image_url' => 'uploads/a.jpg']);
    }, ['type' => 'entry_grid', 'props' => ['heading' => 'Bài', 'taxonomy_slug' => 'muc']]);

    expect(substr_count($html, '<div class="entry-grid__photo sf-nopic"></div>'))->toBe(1)
        ->and(substr_count($html, 'class="entry-grid__photo'))->toBe(2);
});

it('keeps a list of posts where nobody has a photo as plain text', function (): void {
    $html = photoPlacePage(function ($category): void {
        StorefrontCards::post($category, 'Một', 'mot');
        StorefrontCards::post($category, 'Hai', 'hai', meta: ['image_url' => 'shield']);
        StorefrontCards::post($category, 'Ba', 'ba', meta: ['image_url' => 'uploads/a.jpg']);
    }, ['type' => 'entry_grid', 'props' => ['heading' => 'Bài', 'taxonomy_slug' => 'muc']]);

    expect($html)->toContain('entry-grid__card')->not->toContain('entry-grid__photo');
});
