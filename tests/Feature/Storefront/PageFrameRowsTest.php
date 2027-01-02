<?php

declare(strict_types=1);

use App\Modules\Storefront\Support\Rows\RowsData;
use App\Modules\Storefront\Support\Rows\RowsHeader;
use App\Modules\Storefront\Support\Rows\RowsView;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\FrameRows;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Rendering\BlockStyles;

/*
 * The header and footer a page with a frame of its own is printed with, worked out without a database: the small
 * ones, the header over the first picture and the one that waits for the visitor to scroll.
 */

const PFR_ROLES = ['color-surface' => '#ffffff', 'color-surface-tint' => '#f4f6fa', 'color-dark' => '#10213f', 'color-primary' => '#1456c0', 'color-on-primary' => '#ffffff'];

const PFR_PICTURE = '<section class="hero"><img src="/a.jpg" alt=""><div class="hero__content">Mở đầu</div></section>';

/** A saved header: a line of contacts, then the row with the logo and the menu in $bg, which stays when $sticky. */
function pfrOwn(string $bg = 'brand', bool $sticky = true): ChromeRows
{
    return ChromeRows::header([
        'rows_version' => 1,
        'rows' => [
            ['id' => 'r1', 'bg' => 'soft', 'cells' => [[['id' => 'i1', 't' => 'email']], [], []]],
            ['id' => 'r2', 'bg' => $bg, 'sticky' => $sticky, 'cells' => [[['id' => 'i2', 't' => 'logo']], [], [['id' => 'i3', 't' => 'nav']]]],
        ],
        'phone_row' => ['id' => 'p', 'bg' => 'light', 'cells' => [[['id' => 'i4', 't' => 'burger']], [['id' => 'i5', 't' => 'logo']], []]],
        'drawer' => ['items' => [['id' => 'i6', 't' => 'size']]],
    ], 'vi', 'vi') ?? throw new RuntimeException('the rows are not read');
}

/** @param  array<string, mixed>  $brand */
function pfrView(array $brand): RowsView
{
    return new RowsView(new RowsData, $brand, PFR_ROLES, 'vi');
}

/**
 * The header partial as the page layout includes it.
 *
 * @param  array<string, mixed>  $with
 */
function pfrHeader(array $with): string
{
    return view('theme::partials.header', $with + [
        'header' => null, 'headerRows' => null, 'menu' => [['label' => 'Giới thiệu', 'url' => '/gioi-thieu', 'active' => false, 'children' => []]],
        'brand' => ['name' => 'Xưởng Mẫu', 'phone' => '0901 234 567'], 'homeUrl' => '/', 'tokens' => PFR_ROLES, 'lang' => 'vi',
        'leadBlock' => 'hero', 'firstBlock' => PFR_PICTURE,
    ])->render();
}

/** @param  array<string, mixed>  $brand */
function pfrMini(?ChromeRows $own, bool $sticky, array $brand): string
{
    $view = pfrView($brand);

    return pfrHeader(['frame' => ['head' => 'mini'], 'menu' => [], 'brand' => $brand, 'headerRows' => (new RowsHeader($own === null ? $view->withOneLogo() : $view, PFR_ROLES))->print(FrameRows::header($own, $sticky, $view->mainNumber()), null)]);
}

it('draws the small header in the colours of the row with the logo: the logo and the number, nothing else', function (): void {
    $html = pfrMini(pfrOwn(), false, ['name' => 'Xưởng Mẫu', 'hotline' => '0901 234 567']);

    expect($html)->toContain('href="tel:0901234567"')->toContain('>0901 234 567<')->toContain('>Xưởng Mẫu<')
        ->toContain('--rw-bg:#1456c0')->toContain('sf-rw--mini')->toContain('sf-rw__stick')
        ->and(substr_count($html, 'class="sf-rw '))->toBe(1)
        ->and($html)->not->toContain('<nav')->not->toContain('<button')->not->toContain('sf-drawer"')->not->toContain('sf-spanel')->not->toContain('mailto:');
});

it('draws it dark on a website without rows, and lets it scroll away when the website’s own does', function (): void {
    $brand = ['name' => 'Cửa hàng Nhỏ', 'phone' => '028 1234 5678', 'logos' => ['logo' => ['src' => '/logo.png', 'width' => 200, 'height' => 50]]];

    expect(pfrMini(null, true, $brand))->toContain('--rw-bg:#10213f')->toContain('src="/logo.png"')->toContain('tel:02812345678')->toContain('sf-rw__stick')
        ->and(pfrMini(null, false, $brand))->not->toContain('sf-rw__stick')
        ->and(pfrMini(pfrOwn(sticky: false), true, $brand))->not->toContain('sf-rw__stick');
});

it('prints the logo of a website without rows straight on the dark ground, as its own dark header does, and keeps the plate in rows', function (): void {
    $light = ['src' => '/logo.png', 'width' => 200, 'height' => 50];
    $brand = ['name' => 'Cửa hàng Nhỏ', 'logo' => '/logo.png', 'logos' => ['logo' => $light, 'logo_dark' => null]];

    expect(pfrMini(null, true, $brand))->toContain('src="/logo.png"')->toContain('width="200"')->not->toContain('sf-rw__logo--on-')
        // its own header prints this logo also beside one for dark ground, and also by its address alone
        ->and(pfrMini(null, true, ['logos' => ['logo' => $light, 'logo_dark' => ['src' => '/toi.png']]] + $brand))->toContain('src="/logo.png"')->not->toContain('/toi.png')
        ->and(pfrMini(null, true, ['logos' => []] + $brand))->toContain('src="/logo.png"')->not->toContain('sf-rw__logo--on-')
        ->and(pfrMini(pfrOwn(), true, $brand))->toContain('sf-rw__logo--on-light');
});

it('shows the logo alone without a number, and the name without a logo', function (): void {
    expect(pfrMini(pfrOwn(), true, ['name' => 'Xưởng Mẫu']))->toContain('>Xưởng Mẫu<')->not->toContain('tel:')->not->toContain('sf-rw__btn')
        // a further number is never offered as the company's own
        ->and(pfrMini(pfrOwn(), true, ['name' => 'Xưởng Mẫu', 'more_phones' => [['key' => 'kho', 'number' => '0901 000 009', 'label' => 'Kho']]]))->not->toContain('tel:');
});

it('knows whether the website’s header offers the text size', function (): void {
    expect(FrameRows::sizes(pfrOwn()))->toBeTrue()->and(FrameRows::sizes(FrameRows::header(null, true, '0901')))->toBeFalse();
});

it('keeps the legal name, the number and the last line’s colours in the small footer', function (): void {
    $own = ChromeRows::footer(['rows_version' => 1, 'rows' => [['id' => 'f1', 'bg' => 'soft', 'cells' => [[['id' => 'f2', 't' => 'about']]]]], 'copyright' => ['bg' => 'brand']], 'vi', 'vi');
    $brand = ['name' => 'Xưởng Mẫu', 'legal_name' => 'Công ty TNHH Xưởng Mẫu', 'license' => '0101234567', 'description' => 'Giới thiệu dài', 'moit_url' => 'https://online.gov.vn/x'];
    $mine = pfrView($brand)->footer(FrameRows::footer($own, 'vi', 'vi'));
    $none = pfrView($brand)->footer(FrameRows::footer(null, 'vi', 'vi'));
    $held = pfrView($brand)->footer(FrameRows::footer(ChromeRows::footer(['rows_version' => 1, 'rows' => [], 'copyright' => ['holder' => ['vi' => 'Nhóm thợ mộc']]], 'vi', 'vi'), 'vi', 'vi'));

    expect($mine['rows'])->toBe([])->and($mine['scripts'])->toBe([])
        ->and($mine['last']['owner'])->toBe('Công ty TNHH Xưởng Mẫu')->and($mine['last']['seal'])->toBe('https://online.gov.vn/x')
        ->and($mine['last']['style'])->toContain('--rw-bg:#1456c0')
        ->and($none['last']['style'])->toContain('--rw-bg:#10213f')->and($none['last']['owner'])->toBe('Công ty TNHH Xưởng Mẫu')
        // the name saved for the copyright line wins; without a legal name, the website's own
        ->and($held['last']['owner'])->toBe('Nhóm thợ mộc')
        ->and(pfrView(['name' => 'Xưởng Mẫu'])->footer(FrameRows::footer(null, 'vi', 'vi'))['last']['owner'])->toBe('Xưởng Mẫu');
});

it('lays the last row and the phone row over a picture as a saved header does, and only over a picture', function (): void {
    $printed = (new RowsHeader(pfrView(['name' => 'Xưởng Mẫu']), PFR_ROLES, [['label' => 'Tin', 'url' => '/tin', 'children' => []]], true))->print(FrameRows::over(pfrOwn()), null);
    // a website with rows always has the header's setting beside them
    $over = ['frame' => ['head' => 'over'], 'headerRows' => $printed, 'header' => StorefrontChrome::header([], 'vi', 'vi')];

    expect(substr_count(pfrHeader($over), 'sf-rw__over'))->toBe(2)
        ->and(pfrHeader($over))->not->toContain('class="sf-over"')
        ->and(pfrHeader(['firstBlock' => ''] + $over))->not->toContain('sf-rw__over')
        ->and(pfrHeader(['firstBlock' => '<section class="hero">Không ảnh</section>'] + $over))->not->toContain('sf-rw__over');
});

it('lays the last row that prints something over the picture, the same as a header saved that way', function (): void {
    $row = static fn (string $id, string $type, array $more = []): array => ['id' => $id, 'bg' => 'brand', 'cells' => [[['id' => 'c'.$id, 't' => $type]], [], []], ...$more];
    $print = static function (array $rows, bool $over): array {
        $own = ChromeRows::header(['rows_version' => 1, 'rows' => $rows, 'phone_row' => ['id' => 'p', 'bg' => 'light', 'cells' => [[], [['id' => 'i5', 't' => 'logo']], []]]], 'vi', 'vi') ?? throw new RuntimeException('the rows are not read');

        return (new RowsHeader(pfrView(['name' => 'Xưởng Mẫu', 'email' => 'lienhe@mau.test']), PFR_ROLES))->print($over ? FrameRows::over($own) : $own, null);
    };
    $contacts = $row('r1', 'email');
    $logo = $row('r2', 'logo');
    $html = pfrHeader(['frame' => ['head' => 'over'], 'headerRows' => $print([$contacts, $logo, $row('r3', 'lang')], true), 'header' => StorefrontChrome::header([], 'vi', 'vi')]);

    // the languages of a website with one print nothing: the logo's row lies there, never the contacts
    expect($print([$contacts, $logo], true))->toBe($print([$contacts, [...$logo, 'over' => true]], false))
        ->and(substr_count($html, 'sf-rw__over'))->toBe(2)
        ->and(substr_count(strstr($html, 'mailto:', true) ?: '', 'sf-rw__over'))->toBe(0);
});

it('keeps a notice above the box of a header that lies over a picture', function (): void {
    expect(pfrHeader(['frame' => ['head' => 'over'], 'noticeBar' => 'Nghỉ lễ hai ngày']))->toStartWith('<div class="sf-notice">')->toMatch('~</div>\s*<div class="sf-over">\s*<header~');
});

it('puts a box around a header without rows that lies over a picture, and leaves the header as it is', function (?array $header): void {
    $own = pfrHeader(['header' => $header]);
    $over = pfrHeader(['header' => $header, 'frame' => ['head' => 'over']]);

    expect($own)->not->toContain('sf-over')->not->toContain('sf-late')
        ->and($over)->toStartWith('<div class="sf-over">')->toContain(trim($own))
        ->and(BlockStyles::needed($over))->toContain('resources/css/sf-frame.css')
        ->and(BlockStyles::needed($own))->not->toContain('resources/css/sf-frame.css')
        ->and(pfrHeader(['header' => $header, 'frame' => ['head' => 'over'], 'firstBlock' => '']))->toBe($own)
        ->and(pfrHeader(['header' => $header, 'frame' => ['head' => 'site']]))->toBe($own);
})->with(['the plain header' => [null], 'the header with a bar' => [fn (): ?array => StorefrontChrome::header(['sticky' => true], 'vi', 'vi')]]);

it('prints the header that waits for a scroll whole, after its script', function (): void {
    $html = pfrHeader(['frame' => ['head' => 'scroll']]);

    expect($html)->toStartWith("<div class=\"sf-late\">\n<script>".StorefrontChrome::LATE_HEADER_BOOT.'</script>')->toContain(trim(pfrHeader([])));
});

it('waits with solid rows, also where the website’s own lie over the picture', function (): void {
    $printed = (new RowsHeader(pfrView(['name' => 'Xưởng Mẫu']), PFR_ROLES))->print(FrameRows::over(pfrOwn()), null);

    $with = ['headerRows' => $printed, 'header' => StorefrontChrome::header([], 'vi', 'vi')];

    expect(pfrHeader($with))->toContain('sf-rw__over')
        ->and(pfrHeader([...$with, 'frame' => ['head' => 'scroll']]))->toContain('sf-rw__stick')->not->toContain('sf-rw__over');
});
