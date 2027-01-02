<?php

use App\Modules\Theme\Chrome\StorefrontChrome;

/*
 * What the classic header and footer and the ones made of rows share: a name for each search landmark,
 * headings of the menu that are words, and a phone number that dials and reads in its order.
 */

beforeEach(fn () => app()->setLocale('vi'));

it('gives every search form a page may hold a name of its own', function (string $locale): void {
    app()->setLocale($locale);
    $name = static function (array $with): string {
        preg_match('~role="search" aria-label="([^"]+)"~', view('theme::partials.sf-search-field', ['action' => '/tim-kiem', 'id' => 'q'] + $with)->render(), $found);

        return $found[1] ?? '';
    };
    // the search panel, a box in a header row, the one in the phone menu, the search page
    $names = [$name(['close' => true]), $name(['small' => true]), $name(['id' => 'sf-search-drawer', 'small' => true]), $name([])];

    expect($names)->not->toContain('')
        ->and(array_unique($names))->toHaveCount(4)
        ->and(implode(' ', $names))->not->toContain('storefront.')
        // the 404 page's box is named by its visible label
        ->and($name(['label' => __('storefront.search.field'), 'small' => true]))->toBe(__('storefront.search.field'));
})->with(['vi', 'en', 'ja', 'zh']);

it('prints a menu heading below the first level as words, never a link to the top of the page', function (string $partial, array $with): void {
    $link = static fn (string $label, string $url, array $children = []): array => ['label' => $label, 'url' => $url, 'active' => false, 'children' => $children];
    $items = [$link('Giới thiệu', '#', [$link('Nhóm', '#', [$link('Cấp ba', '#', [$link('Lá', '/la')])])])];

    $html = view($partial, ['items' => $items] + $with)->render();

    expect($html)->not->toContain('href="#"')->toContain('href="/la"')->toContain('Nhóm')->toContain('Cấp ba');
})->with([
    'the menu of a computer' => ['theme::partials.nav-disclosure', ['depth' => 0, 'idPrefix' => 'dm', 'overview' => null]],
    'the phone menu' => ['theme::partials.nav-disclosure', ['depth' => 0, 'idPrefix' => 'mm', 'overview' => null, 'drawer' => true]],
    'the plain header' => ['theme::partials.menu-list', ['level' => 0]],
]);

it('prints an item of the plain menu that leads nowhere as words on every level, with its choice of screens', function (): void {
    $leaf = ['label' => 'Sắp có', 'url' => '#', 'active' => false, 'children' => [], 'device' => 'desktop'];
    $html = view('theme::partials.menu-list', ['level' => 0, 'items' => [$leaf, ['label' => 'Nhóm', 'url' => '#', 'active' => false, 'children' => [$leaf + ['children' => []]]]]])->render();

    expect($html)->not->toContain('href="#"')
        ->and(substr_count($html, '<span class="site-nav__link">Sắp có</span>'))->toBe(2)
        ->and(substr_count($html, ' sf-only-desk'))->toBe(2);
});

it('shows the phone in the footer when the hotline holds no number to dial', function (?string $hotline, string $number, string $href): void {
    $html = view('theme::partials.footer-rich', [
        'footer' => StorefrontChrome::footer(['about' => ['vi' => 'Giới thiệu'], 'show_contact' => true], 'vi', 'vi'),
        'footerMenu' => [],
        'footerYear' => 2027,
        'brand' => ['name' => 'Xưởng', 'hotline' => $hotline, 'phone' => '028 1234 5678'],
    ])->render();

    expect($html)->toContain('<a href="'.$href.'" dir="ltr">'.$number.'</a>');
})->with([
    'words only' => ['Chỉ Zalo', '028 1234 5678', 'tel:02812345678'],
    'none' => [null, '028 1234 5678', 'tel:02812345678'],
    'a number' => ['0901 234 567', '0901 234 567', 'tel:0901234567'],
]);

it('says the phone in the top bar when the hotline holds no number to dial', function (): void {
    $header = StorefrontChrome::header(['top_bar' => ['items' => [['kind' => 'phone', 'text' => '0900 000 000', 'value' => '0900000000']]]], 'vi', 'vi');

    $bar = StorefrontChrome::withBusiness((array) $header, ['hotline' => 'Chỉ Zalo', 'phone' => '028 1234 5678'])['top_bar'];

    expect($bar[0]['text'])->toBe('028 1234 5678')
        ->and($bar[0]['href'])->toBe('tel:02812345678');
});

it('keeps the digit groups of the plain footer number in their order in right-to-left text', function (): void {
    $html = view('theme::partials.footer', ['brand' => ['name' => 'Xưởng', 'phone' => '028 1234 5678'], 'menu' => [], 'footerYear' => 2027])->render();

    expect($html)->toContain('<a href="tel:02812345678" dir="ltr">028 1234 5678</a>');
});
