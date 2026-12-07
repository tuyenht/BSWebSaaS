<?php

use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Tests\Fixtures\StorefrontCards;

/*
 * A capability post whose body opens with a title band that carries a photo: the band is the page's
 * head (the photo behind the post's own title, its breadcrumb, the subtitle), so the layout draws
 * neither its dark band nor the cover photo again under it, the band stays full width above the text
 * and its side column, and the band's photo is the page's one high-priority image. The news look
 * (the post layout the capability look includes) does the same. A capability post without such a
 * band keeps the layout's band and cover.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/** One post at /nang-luc/gia-cong-cnc with a cover photo, on the $template look; $band = the body's first block, or none. */
function capabilityBandPage(?array $band, ?string $template = 'capability'): string
{
    $siteId = StorefrontCards::site();
    app(Tenancy::class)->enter($siteId, function () use ($band, $template): void {
        $category = StorefrontCards::category('Năng lực sản xuất', 'nang-luc');
        $category->update(['detail_template' => $template]);
        $cover = StorefrontCards::media('cnc-cover');
        $post = StorefrontCards::post($category, 'Gia công Phay-Tiện CNC', 'gia-cong-cnc', CarbonImmutable::parse('2026-11-04 08:00', 'UTC'), [], 'Phay, tiện CNC theo bản vẽ.', $cover);
        $blocks = [['type' => 'richtext_html', 'props' => ['html' => '<h2>Tổng quan</h2><p>Gia công theo bản vẽ.</p>']]];
        if ($band !== null) {
            $band['props']['image_url'] ??= $cover->id;
            array_unshift($blocks, $band);
        }
        EntryTranslation::query()->where('entry_id', $post->id)->update(['body' => ['blocks' => $blocks]]);
    });

    return test()->get('http://mau.platform.test/nang-luc/gia-cong-cnc')->assertOk()->getContent();
}

it('draws the leading photo band as the page head, with no second band or cover under it', function (?string $template): void {
    $html = capabilityBandPage(['type' => 'page_header', 'props' => ['subtitle' => 'Chính xác theo bản vẽ – từ mẫu thử đến sản xuất loạt']], $template);

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toMatch('#<h1 class="page-band__title">Gia công Phay-Tiện CNC</h1>#')
        ->and($html)->toContain('<p class="page-band__subtitle">Chính xác theo bản vẽ – từ mẫu thử đến sản xuất loạt</p>')
        ->and($html)->toMatch('#<img class="page-band__bg"[^>]*cnc-cover[^>]*fetchpriority="high"#s')
        ->and($html)->toContain('page-band__crumbs')
        ->and($html)->not->toContain('class="post-band')
        ->and($html)->not->toContain('class="post-cover')
        ->and(substr_count($html, 'class="page-band__title"'))->toBe(1)
        ->and(substr_count($html, 'fetchpriority="high"'))->toBe(1)
        // Full width above the text and its side column, as on the board: never inside the body column.
        ->and(strpos($html, '<section class="page-band'))->toBeLessThan(strpos($html, 'class="post__body'));
})->with(['capability look' => 'capability', 'news look' => null]);

it('keeps the layout band and the cover photo when the body opens with no band', function (): void {
    $html = capabilityBandPage(null);

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h1 class="post-band__title">Gia công Phay-Tiện CNC</h1>')
        ->and($html)->toContain('class="post-cover"')
        ->and($html)->not->toContain('page-band__bg');
});
