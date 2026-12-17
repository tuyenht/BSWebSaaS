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

/** The part of the page from the map's column to its end. */
function mapColumn(string $html): string
{
    $at = strpos($html, '<div class="sf-map__col">');
    expect($at)->not->toBeFalse();

    return substr($html, (int) $at, (int) strpos($html, '</a>', (int) $at) + 4 - (int) $at);
}

it('draws the contact cards map as a placeholder with a button and an open-in-Google-Maps link, and no frame', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => [
        'variant' => 'cards', 'heading' => 'Liên hệ xưởng', 'address' => 'KCN Thăng Long, Hà Nội', 'map_embed' => MAP_PB,
    ]]]);
    $column = mapColumn($html);

    expect($html)->not->toContain('<iframe')
        ->and(substr_count($html, 'https://www.google.com/maps/embed'))->toBe(1)                  // only in data-src
        ->and($column)->toContain('<div class="sf-map sf-map__box" data-sf-map data-src="'.e(MAP_PB).'" data-title="Liên hệ xưởng">')
        ->and($column)->toContain('<button type="button" class="sf-map__btn">')
        ->and($column)->toContain('Xem bản đồ</button>')
        ->and($column)->toContain('<p class="sf-map__note">Bản đồ tải khi bạn bấm</p>')
        ->and($column)->toContain('<a class="sf-map__btn sf-map__open" href="https://www.google.com/maps/search/?api=1&amp;query=KCN%20Th%C4%83ng%20Long%2C%20H%C3%A0%20N%E1%BB%99i" target="_blank" rel="noopener">Mở Google Maps')
        ->and($column)->toContain('<span class="sr-only"> (mở thẻ mới)</span></a>')
        ->and($html)->toContain('<script type="module" src="/resources/js/sf-map.js"></script>');
});

it('draws the plain contact map the same way, sized by its own box', function (): void {
    $html = mapClickPage([['type' => 'contact', 'props' => ['address' => 'Số 1 Lê Lợi', 'map_embed' => MAP_PB]]]);

    expect($html)->not->toContain('<iframe')
        ->and($html)->toContain('<div class="contact__map sf-map__box" data-sf-map data-src="'.e(MAP_PB).'" data-title="Bản đồ">')
        ->and(mapColumn($html))->toContain('href="https://www.google.com/maps/search/?api=1&amp;query=S%E1%BB%91%201%20L%C3%AA%20L%E1%BB%A3i"');
});

it('draws the map beside a form as a placeholder whose link opens the map\'s own centre', function (): void {
    $html = mapClickPage([['type' => 'form', 'props' => ['form_key' => 'contact', 'map_embed' => MAP_PB]]]);
    $column = mapColumn($html);

    expect($html)->not->toContain('<iframe')
        ->and($column)->toContain('<div class="lead-form__map sf-map__box" data-sf-map data-src="'.e(MAP_PB).'" data-title="Bản đồ">')
        ->and($column)->toContain('<button type="button" class="sf-map__btn">')
        ->and($column)->toContain('href="https://www.google.com/maps/search/?api=1&amp;query=21.29902948043917%2C105.85833024594946" target="_blank" rel="noopener"')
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
