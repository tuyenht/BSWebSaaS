<?php

declare(strict_types=1);

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\MapLink;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Tests\Fixtures\StorefrontCards;

/*
 * The contact block's map and the form beside a map load only when the visitor presses the
 * placeholder's button (partials.sf-map-load + sf-map.js): the page's HTML holds no map frame and no
 * address on the map host outside data-src, a real button, and an «Open in Google Maps» link to the
 * same place in a new tab.
 */

const MAP_PB = 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d12503.4!2d105.85833024594946!3d21.29902948043917!2m3!1f0!2f0!3f0!5e0';

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    config(['cms.map_hosts' => ['www.google.com']]);
    app()->setLocale('vi');
    test()->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(collect((array) $entrypoints)->map(fn (string $entry): string => '<script type="module" src="/'.$entry.'"></script>')->implode(''));
        }
    });
});

/** @param  list<array<string, mixed>>  $blocks */
function mapClickPage(array $blocks): string
{
    $siteId = StorefrontCards::site();
    app(Tenancy::class)->enter($siteId, function () use ($blocks): void {
        StorefrontCards::page('/ban-do', 'Liên hệ', $blocks);
    });

    return test()->get('http://mau.platform.test/ban-do')->assertOk()->getContent();
}

/** The map's column: the box with its button and note. */
function mapColumn(string $html): string
{
    $at = strpos($html, '<div class="sf-map__col">');
    expect($at)->not->toBeFalse();

    return substr($html, (int) $at, (int) strpos($html, '</p>', (int) $at) + 4 - (int) $at);
}

const OPEN_CARDS = '<a class="sf-map__btn sf-map__open" href="https://www.google.com/maps/search/?api=1&amp;query=KCN%20Th%C4%83ng%20Long%2C%20H%C3%A0%20N%E1%BB%99i" target="_blank" rel="noopener">Mở Google Maps';

it('draws the contact cards map as a placeholder, with the open link under the info list and the focus on the heading', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => [
        'variant' => 'cards', 'heading' => 'Liên hệ xưởng', 'address' => 'KCN Thăng Long, Hà Nội', 'map_embed' => MAP_PB,
    ]]]);
    $column = mapColumn($html);
    preg_match('/<h2 class="contact__heading" id="([^"]+)">Liên hệ xưởng/', $html, $heading);

    expect($html)->not->toContain('<iframe')
        ->and(substr_count($html, 'https://www.google.com/maps/embed'))->toBe(2)                  // data-src + the <noscript> link, no frame
        ->and($heading)->toHaveCount(2)
        ->and($column)->toContain('<div class="sf-map sf-map__box" data-sf-map data-src="'.e(MAP_PB).'" data-title="Liên hệ xưởng" data-focus="'.$heading[1].'">')
        ->and($column)->toContain('<button type="button" class="sf-map__btn">')
        ->and($column)->toContain('Xem bản đồ</button>')
        ->and($column)->toContain('<p class="sf-map__note">Bản đồ tải khi bạn bấm</p>')
        ->and($column)->not->toContain('sf-map__open')                                            // the link is not in the map's column
        ->and($html)->toContain(OPEN_CARDS)
        ->and($html)->toContain('<span class="sr-only"> (mở thẻ mới)</span></a>')
        ->and(strpos($html, 'sf-contact-card__text'))->toBeLessThan(strpos($html, OPEN_CARDS))      // under the info list …
        ->and(strpos($html, OPEN_CARDS))->toBeLessThan(strpos($html, 'data-sf-map'))                 // … and before the map
        ->and($html)->toContain('<script type="module" src="/resources/js/sf-map.js"></script>');
});

it('names the hidden heading as the focus target when the cards block has none of its own', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => ['variant' => 'cards', 'address' => 'Số 1 Lê Lợi', 'map_embed' => MAP_PB]]]);
    preg_match('/<h2 class="sr-only" id="([^"]+)">/', $html, $heading);

    expect($heading)->toHaveCount(2)->and($html)->toContain('data-focus="'.$heading[1].'"');
});

it('draws the plain contact map the same way, the link before it', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => ['address' => 'Số 1 Lê Lợi', 'map_embed' => MAP_PB]]]);
    $open = 'href="https://www.google.com/maps/search/?api=1&amp;query=S%E1%BB%91%201%20L%C3%AA%20L%E1%BB%A3i"';

    expect($html)->not->toContain('<iframe')
        ->and($html)->toContain('<div class="contact__map sf-map__box" data-sf-map data-src="'.e(MAP_PB).'" data-title="Bản đồ">')   // no heading: no data-focus
        ->and($html)->toContain($open)
        ->and(strpos($html, $open))->toBeLessThan(strpos($html, 'data-sf-map'));
});

it('points the plain block\'s focus at its heading when it has one', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => ['heading' => 'Liên hệ', 'address' => 'Số 1', 'map_embed' => MAP_PB]]]);
    preg_match('/<h2 class="contact__heading" id="([^"]+)">Liên hệ/', $html, $heading);

    expect($heading)->toHaveCount(2)->and($html)->toContain('data-focus="'.$heading[1].'"');
});

it('draws the map beside a form as a placeholder with no open link, focusing the form heading', function (): void {
    $html = mapClickPage([['type' => 'form', 'props' => ['form_key' => 'contact', 'heading' => 'Gửi câu hỏi', 'map_embed' => MAP_PB]]]);
    $column = mapColumn($html);
    preg_match('/<h2 class="lead-form__heading" id="([^"]+)">/', $html, $heading);

    expect($html)->not->toContain('<iframe')
        ->and($heading)->toHaveCount(2)
        ->and($column)->toContain('<div class="lead-form__map sf-map__box" data-sf-map data-src="'.e(MAP_PB).'" data-title="Bản đồ" data-focus="'.$heading[1].'">')
        ->and($column)->toContain('<button type="button" class="sf-map__btn">')
        ->and($html)->not->toContain('sf-map__open')
        ->and($html)->not->toContain('Mở Google Maps')
        ->and($html)->toContain('src="/resources/js/sf-map.js"');
});

it('loads no map script on a page without a map', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => ['address' => 'Số 1 Lê Lợi']]]);

    expect($html)->not->toContain('sf-map')->and($html)->not->toContain('data-sf-map');
});

it('builds the open-in-Google-Maps address from the embed text, else the address, else the map centre', function (): void {
    $search = 'https://www.google.com/maps/search/?api=1&query=';

    expect(MapLink::open('https://www.google.com/maps?q=C%C6%A1%20kh%C3%AD%20An%20Vinh&output=embed', 'Khác'))->toBe($search.'C%C6%A1%20kh%C3%AD%20An%20Vinh')
        ->and(MapLink::open('https://www.google.com/maps/embed?pb=1', ' Số 1 '))->toBe($search.'S%E1%BB%91%201')
        ->and(MapLink::open(MAP_PB))->toBe($search.'21.29902948043917%2C105.85833024594946')
        ->and(MapLink::open('https://www.google.com/maps/embed?pb=1', '  '))->toBeNull()
        ->and(MapLink::open('https://maps.example/e'))->toBeNull();
});

it('keeps each map heading id unique when one page holds the same contact block twice', function (): void {
    $block = ['type' => 'contact', 'props' => [
        'variant' => 'cards', 'heading' => 'Liên hệ xưởng', 'address' => 'KCN Thăng Long, Hà Nội', 'map_embed' => MAP_PB,
    ]];
    $html = mapClickPage([$block, $block]);
    preg_match_all('/data-focus="([^"]+)"/', $html, $focus);

    expect($focus[1])->toHaveCount(2)
        ->and(array_unique($focus[1]))->toHaveCount(2)
        ->and(substr_count($html, 'id="'.$focus[1][0].'"'))->toBe(1)
        ->and(substr_count($html, 'id="'.$focus[1][1].'"'))->toBe(1);
});

it('gives a visitor without scripts a plain link to the map', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => ['heading' => 'Liên hệ', 'map_embed' => MAP_PB]]]);

    expect($html)->toContain('<noscript><a class="sf-map__nojs" href="'.e(MAP_PB).'" target="_blank" rel="noopener">Xem bản đồ</a></noscript>');
});
