<?php

use App\Modules\Storefront\Support\Rows\RowsData;
use App\Modules\Storefront\Support\Rows\RowsHeader;
use App\Modules\Storefront\Support\Rows\RowsView;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/*
 * What a visitor keeps whatever a header made of rows was saved with: the menu button, a way to call, the
 * text size, the marks of the current page and section, and a menu on one line. No database: RowsHeader is
 * given everything.
 */

const RK_ROLES = ['color-primary' => '#1e3a8a', 'color-surface' => '#ffffff', 'color-text-strong' => '#111111', 'surface' => '#ffffff', 'ink' => '#111111'];
const RK_CALL = '0901 234 567';

function rkLink(string $label, string $url, array $more = []): array
{
    return ['label' => $label, 'url' => $url, 'active' => false, 'children' => [], ...$more];
}

/** @return list<array<string, mixed>> */
function rkMenu(int $links): array
{
    return array_map(static fn (int $n): array => rkLink('Trang mục '.$n, '/muc-'.$n), range(1, $links));
}

/** @param  list<array<string, mixed>>  $drawer */
function rkSaved(array $rows, ?array $phone = null, array $drawer = []): array
{
    $n = 0;
    $items = static function (array $cell) use (&$n): array {
        return array_map(static function (array $item) use (&$n): array {
            return ['id' => 'i'.++$n, ...$item];
        }, $cell);
    };

    return [
        'rows_version' => 1, 'text_size' => true,
        'rows' => array_map(static fn (array $row, int $i): array => ['id' => 'r'.$i, ...$row, 'cells' => array_map($items, $row['cells'])], $rows, array_keys($rows)),
        'phone_row' => ['id' => 'p', 'bg' => 'light', 'cells' => array_map($items, $phone ?? [[['t' => 'burger']], [['t' => 'logo']], []])],
        'drawer' => ['items' => $items($drawer)],
    ];
}

/**
 * The header as it is worked out, and as it is printed: the whole, the phone row and the phone menu.
 *
 * @param  array<string, mixed>  $site  brand, products, quote, floating, barCalls, textSize, atHome
 * @return array{printed: array<string, mixed>, html: string, phone: string, drawer: string, rows: string}
 */
function rkHeader(array $saved, array $menu = [], array $site = []): array
{
    $brand = $site['brand'] ?? ['name' => 'Xưởng Mẫu', 'phone' => RK_CALL];
    $printed = (new RowsHeader(
        new RowsView(new RowsData, $brand, RK_ROLES, 'vi', [], [], []), RK_ROLES, $menu, $menu !== [], '/', '/tim-kiem',
        products: $site['products'] ?? null, quote: $site['quote'] ?? null, floating: $site['floating'] ?? [], barCalls: $site['barCalls'] ?? false,
        textSize: $site['textSize'] ?? false, atHome: $site['atHome'] ?? false,
    ))->print(ChromeRows::header($saved, 'vi', 'vi'), null);
    $html = (string) preg_replace('~>\s*\n\s*<~', '><', view('theme::partials.header', [
        'headerRows' => $printed, 'header' => StorefrontChrome::header($saved, 'vi', 'vi'), 'menu' => $menu, 'mobileMenu' => $menu,
        'brand' => $brand, 'languages' => [], 'search' => '/tim-kiem', 'homeUrl' => '/', 'tokens' => RK_ROLES,
    ])->render());
    [$top, $drawer] = [...explode('<div id="mobile-menu"', $html), ''];
    $phone = (int) strpos($top, ' sf-rw__mob');

    return ['printed' => $printed, 'html' => $html, 'rows' => $phone === 0 ? $top : substr($top, 0, $phone), 'phone' => $phone === 0 ? '' : substr($top, $phone), 'drawer' => $drawer];
}

const RK_ROWS = [['cells' => [[['t' => 'logo']], [], [['t' => 'nav']]]]];

it('opens the phone menu from every saved phone row, and never leaves a phone without a logo or a menu', function (array $phone, bool $logo): void {
    $with = rkHeader(rkSaved(RK_ROWS, $phone), rkMenu(3));
    expect(substr_count($with['phone'], 'data-menu-toggle'))->toBe(1)
        ->and($with['phone'])->toMatch('~sf-rw__side--l"><div class="sf-rw__it"><button type="button" class="sf-burger"~')
        ->and(str_contains($with['phone'], 'sf-rw__logo') || str_contains($with['phone'], 'sf-rw__name'))->toBe($logo);

    // without a menu there is nothing to open
    $without = rkHeader(rkSaved(RK_ROWS, $phone), []);
    expect($without['html'])->not->toContain('data-menu-toggle')->and($without['phone'])->not->toBe('');
})->with([
    'nothing' => [[[], [], []], true],
    'a logo' => [[[], [['t' => 'logo']], []], true],
    'a search button' => [[[], [], [['t' => 'search']]], false],
    'the button itself' => [[[['t' => 'burger']], [['t' => 'logo']], []], true],
]);

it('keeps the phone menu in reach on a screen whose menu has no room', function (): void {
    $row = [['cells' => [[['t' => 'logo']], [['t' => 'text', 'text' => ['vi' => str_repeat('Một câu rất dài ', 9)]]], [['t' => 'nav']]]]];
    $tight = rkHeader(rkSaved($row, [[], [], []]), rkMenu(9));

    expect($tight['printed']['narrow'])->toBeTrue()->and($tight['phone'])->toContain('data-menu-toggle');
});

it('offers a call on a phone wherever a header without rows does', function (): void {
    $calls = static fn (array $header): array => [substr_count($header['phone'], 'href="tel:'), substr_count($header['drawer'], 'href="tel:')];

    // with a menu: in the phone menu, unless a row of a phone, the phone menu or the floating buttons have it
    expect($calls(rkHeader(rkSaved(RK_ROWS), rkMenu(3))))->toBe([0, 1])
        ->and($calls(rkHeader(rkSaved(RK_ROWS, [[], [], [['t' => 'phone']]]), rkMenu(3))))->toBe([1, 0])
        ->and($calls(rkHeader(rkSaved(RK_ROWS, drawer: [['t' => 'phone']]), rkMenu(3))))->toBe([0, 1])
        ->and($calls(rkHeader(rkSaved(RK_ROWS), rkMenu(3), ['floating' => ['phone']])))->toBe([0, 0])
        ->and($calls(rkHeader(rkSaved([['dev' => 'desk', 'cells' => [[['t' => 'phone']], [], []]], ...RK_ROWS]), rkMenu(3))))->toBe([0, 1])
        ->and($calls(rkHeader(rkSaved([['cells' => [[['t' => 'phone']], [], []]], ...RK_ROWS]), rkMenu(3))))->toBe([0, 0]);

    // without one: in the phone row; the website without a number has none
    expect($calls(rkHeader(rkSaved(RK_ROWS))))->toBe([1, 0])
        ->and(rkHeader(rkSaved(RK_ROWS), site: ['brand' => ['name' => 'Xưởng Mẫu']])['html'])->not->toContain('tel:');
});

it('offers the call and the quote button on a computer without a menu, unless a computer shows them already', function (): void {
    $button = ['t' => 'btn', 'text' => ['vi' => 'Gửi yêu cầu'], 'do' => ['k' => 'url', 'url' => 'https://example.com/gui']];
    $row = static fn (array ...$cells): array => [['cells' => $cells]];
    $first = static fn (string $dev): array => ['cells' => [[['t' => 'phone', 'dev' => $dev], [...$button, 'dev' => $dev]], [], []]];
    $desktop = static fn (array $rows): string => rkHeader(rkSaved($rows), site: ['quote' => '/lien-he'])['rows'];
    $quote = 'href="/lien-he"';

    // an item kept for phones, in a row of any kind, does not stand in for them on a computer
    expect($desktop([$first('phone'), ...RK_ROWS]))->toMatch('~sf-rw__main.*href="tel:~s')->toContain($quote)
        ->and($desktop([$first('desk'), ...RK_ROWS]))->not->toMatch('~sf-rw__main.*href="tel:~s')->not->toContain($quote)
        // and so it is in a row with no place for a menu
        ->and($desktop($row([['t' => 'logo']], [], [])))->toContain('href="tel:')->toContain($quote)
        // a button that leads nowhere is not drawn and takes nothing away
        ->and($desktop($row([['t' => 'logo']], [['t' => 'btn', 'text' => ['vi' => 'Hỏng'], 'do' => ['k' => 'page', 'page' => '01JGZZZZZZZZZZZZZZZZZZZZZC']]], [['t' => 'nav']])))->toContain($quote);
});

it('keeps the text size on phones: in the phone menu, or above the rows of a website without one', function (): void {
    $on = ['textSize' => true];
    $size = ['t' => 'size'];
    $menu = rkHeader(rkSaved(RK_ROWS), rkMenu(3), $on);
    $foot = rkHeader(rkSaved(RK_ROWS, drawer: [['t' => 'phone']]), site: $on);
    $none = rkHeader(rkSaved(RK_ROWS), site: $on);

    expect($menu['drawer'])->toContain('data-fs-radio')->and($menu['html'])->not->toContain('data-fs-toggle')
        ->and($foot['drawer'])->toContain('data-fs-radio')
        ->and($none['drawer'])->toBe('')->and($none['rows'])->toMatch('~^.*?sf-rw__dev--phone.*?data-fs-toggle.*?sf-rw__main~s')
        ->and($none['printed']['size'])->toBeTrue()
        // shown on computers alone it stays in the phone menu too; saved for a phone it is there once
        ->and(rkHeader(rkSaved([['dev' => 'desk', 'cells' => [[$size], [], []]], ...RK_ROWS]), rkMenu(3), $on)['drawer'])->toContain('data-fs-radio')
        ->and(rkHeader(rkSaved([['cells' => [[$size], [], []]], ...RK_ROWS]), rkMenu(3), $on)['drawer'])->not->toContain('data-fs-radio')
        ->and(substr_count(rkHeader(rkSaved(RK_ROWS, drawer: [$size]), rkMenu(3), $on)['drawer'], 'data-fs-set'))->toBe(1)
        ->and(rkHeader(rkSaved(RK_ROWS), rkMenu(3))['html'])->not->toContain('data-fs-');
});

it('marks the house on the home page alone, whether or not the menu has a link of its own to it', function (array $menu): void {
    $rows = [['cells' => [[['t' => 'nav', 'home' => true]], [], []]]];
    $house = '~<a class="sf-nav__link" href="/" +aria-current="page"~';

    expect(rkHeader(rkSaved($rows), $menu, ['atHome' => true])['rows'])->toMatch($house)
        ->and(rkHeader(rkSaved($rows), $menu)['rows'])->not->toMatch($house);
})->with([
    'no link of its own' => [[['label' => 'Tin tức', 'url' => '/tin-tuc', 'active' => false, 'children' => []]]],
    'a link of its own' => [[['label' => 'Trang nhà', 'url' => '/', 'active' => false, 'children' => []], ['label' => 'Tin tức', 'url' => '/tin-tuc', 'active' => false, 'children' => []]]],
]);

it('marks the section of the page in the rows, over a picture and under «Thêm» as well', function (): void {
    $menu = [...rkMenu(13), rkLink('Tin tức', '/tin-tuc')];
    $saved = rkSaved([['over' => true, 'cells' => RK_ROWS[0]['cells']]]);
    $crumbs = [['label' => 'Trang chủ', 'href' => '/'], ['label' => 'Tin tức', 'href' => '/tin-tuc'], ['label' => 'Bài viết', 'href' => null]];
    $marked = StorefrontChrome::withTrail(['headerRows' => rkHeader($saved, $menu)['printed'], 'menu' => $menu, 'breadcrumb' => $crumbs], 'mau.test')['headerRows'];
    $nav = static fn (array $row): array => array_values(array_filter(array_merge(...array_column($row['cells'], 'items')), static fn (array $item): bool => isset($item['data']['rwMenu'])))[0]['data']['rwMenu'];

    foreach ([$marked['rows'][0], $marked['over']['row']] as $row) {
        $trail = array_values(array_filter($nav($row), StorefrontChrome::inTrail(...)));
        expect(array_unique(array_column($trail, 'label')))->toBe([__('storefront.fc_more')]);
    }
    $short = rkHeader(rkSaved(RK_ROWS), [rkLink('Tin tức', '/tin-tuc'), rkLink('Dự án', '/du-an')])['printed'];
    $links = $nav(StorefrontChrome::withTrail(['headerRows' => $short, 'breadcrumb' => $crumbs], 'mau.test')['headerRows']['rows'][0]);
    expect(array_map(StorefrontChrome::inTrail(...), $links))->toBe([true, false]);
});

it('counts a link that only opens a large panel in the width of the menu, and keeps it in the row', function (): void {
    $panel = static fn (int $n): array => rkLink('Nhóm sản phẩm lớn '.$n, '#', ['panel' => new HtmlString('<p>Khối '.$n.'</p>')]);
    $menu = [$panel(1), $panel(2), ...rkMenu(7), $panel(3)];
    $html = rkHeader(rkSaved(RK_ROWS), $menu)['rows'];

    expect($html)->toContain('sf-rw__rest')->toContain('Khối 1')->toContain('Khối 2')->toContain('Khối 3')->toContain('href="/muc-7"');
});

it('keeps a large panel’s link in the row when only phones show what is listed below it', function (string $device, bool $alone): void {
    $large = rkLink('Nhóm lớn', '#', ['panel' => new HtmlString('<p>Khối lớn</p>'), 'children' => [rkLink('Mục nhỏ', '/muc-nho', ['device' => $device])]]);
    $html = rkHeader(rkSaved(RK_ROWS), [...rkMenu(12), $large])['rows'];

    // a link below it that a computer shows: a heading with its list under «Thêm»
    expect($html)->toContain('sf-rw__rest')->and(str_contains($html, 'Khối lớn'))->toBe($alone);
})->with(['phones only' => ['phone', true], 'every screen' => ['all', false]]);

it('keeps large panels within reach of a wide screen that has no room for the menu: the phone menu does not list them', function (): void {
    $panel = static fn (int $n): array => rkLink('Nhóm sản phẩm lớn '.$n, '#', ['panel' => new HtmlString('<p>Khối '.$n.'</p>')]);
    ['printed' => $printed, 'rows' => $html] = rkHeader(rkSaved(RK_ROWS), [...array_map($panel, range(1, 9)), ...rkMenu(2)]);
    expect($printed['narrow'])->toBeFalse()->and($printed['wide'])->toBeTrue()
        ->and($html)->toContain('Khối 1')->toContain('Khối 9')->toMatch('~sf-rw__rest.*href="/muc-2"~s');
    // panels alone: no «Thêm» with nothing in it
    expect(rkHeader(rkSaved(RK_ROWS), array_map($panel, range(1, 9)))['rows'])->toContain('Khối 9')->not->toContain('sf-rw__rest');
});

it('keeps the house first in the row, so the words of no other link are hidden', function (int $panels): void {
    $rows = [['cells' => [[['t' => 'nav', 'home' => true], ['t' => 'phone']], [['t' => 'logo']], [['t' => 'text', 'text' => ['vi' => str_repeat('Một câu rất dài ', 7)]]]]]];
    $menu = [...array_map(static fn (int $n): array => rkLink('Nhóm sản phẩm lớn '.$n, '#', ['panel' => new HtmlString('<p>Khối '.$n.'</p>')]), range(1, $panels)), ...rkMenu(5)];
    ['printed' => $printed, 'rows' => $html] = rkHeader(rkSaved($rows), $menu);
    $first = Str::betweenFirst($html, 'sf-rw__nav--home', '</li>');

    expect($printed['narrow'])->toBeFalse()->and($first)->toContain('href="/"')->not->toContain('Khối')
        ->and(Str::before($html, 'sf-rw__rest'))->toContain('Khối 1')->toContain('Khối '.$panels);
})->with([1, 4]);

it('keeps the house first also where the row has room for the links that only open a panel', function (int $letters): void {
    $name = static fn (int $n): string => mb_str_pad('Nhóm '.$n.' ', $letters, 'máy cưa gỗ ');
    $menu = [...array_map(static fn (int $n): array => rkLink($name($n), '#', ['panel' => new HtmlString('<p>Khối '.$n.'</p>')]), range(1, 3)), ...rkMenu(5)];
    $html = rkHeader(rkSaved([['cells' => [[['t' => 'logo']], [], [['t' => 'nav', 'home' => true]]]]]), $menu)['rows'];

    expect(Str::betweenFirst($html, 'sf-rw__nav--home', '</li>'))->toContain('href="/"')->not->toContain('Khối')
        ->and(Str::before($html, 'sf-rw__rest'))->toContain('Khối 1')->toContain('Khối 3');
})->with(range(20, 50, 3));

it('shows a link the menu holds twice twice on a laptop too, in the row or under «Thêm»', function (int $letters): void {
    foreach (range(3, 12) as $before) {
        $twice = rkLink(mb_str_pad('Liên hệ ', $letters, 'với xưởng '), '/lh');
        $menu = [...rkMenu($before), $twice, $twice, rkLink('Mục cuối', '/cuoi')];
        $rows = rkHeader(rkSaved(RK_ROWS), $menu)['printed']['rows'];
        $items = array_merge(...array_column(array_merge(...array_column($rows, 'cells')), 'items'));
        $nav = array_values(array_filter($items, static fn (array $item): bool => isset($item['data']['rwMenu'])))[0]['data']['rwMenu'];
        $shown = [];
        foreach (['sf-rw__xl', 'sf-rw__lg'] as $hidden) {
            foreach ($nav as $link) {
                $class = $link['row_class'] ?? '';
                if (! str_contains($class, $hidden)) {
                    $shown[$hidden] = [...$shown[$hidden] ?? [], ...str_contains($class, 'sf-rw__rest') ? array_column($link['children'], 'url') : [$link['url']]];
                }
            }
        }

        expect($shown)->toBe(['sf-rw__xl' => array_column($menu, 'url'), 'sf-rw__lg' => array_column($menu, 'url')]);
    }
})->with([8, 13, 18, 23]);

it('shows the phone row at every width when the row of the menu has no menu to show', function (): void {
    $rows = [['cells' => [[['t' => 'nav']], [], [['t' => 'search']]]]];
    expect(rkHeader(rkSaved($rows), [], ['brand' => ['name' => 'Xưởng Mẫu']])['printed']['narrow'])->toBeTrue()
        ->and(rkHeader(rkSaved($rows), array_map(static fn (array $link): array => [...$link, 'device' => 'phone'], rkMenu(3)))['printed']['narrow'])->toBeTrue()
        ->and(rkHeader(rkSaved($rows), [rkLink('Chưa có trang', '#')])['printed']['narrow'])->toBeTrue()
        ->and(rkHeader(rkSaved($rows), [rkLink('Chỉ trên điện thoại', '#', ['children' => [rkLink('Mục', '/muc', ['device' => 'phone'])]])])['printed']['narrow'])->toBeTrue()
        ->and(rkHeader(rkSaved($rows), rkMenu(3))['printed']['narrow'])->toBeFalse();
});

it('keeps a row with the logo on a computer when its menu has nothing to show there', function (): void {
    $rows = [['cells' => [[['t' => 'logo']], [['t' => 'text', 'text' => ['vi' => str_repeat('Một câu rất dài ', 12)]]], [['t' => 'nav']]]]];
    ['printed' => $printed, 'rows' => $html] = rkHeader(rkSaved($rows), [rkLink('Chưa có trang', '#')]);

    expect($printed['narrow'])->toBeFalse()->and($html)->not->toContain('<nav');
});

it('leaves the menu less room beside a search box that offers the product groups', function (): void {
    $rows = [['cells' => [[['t' => 'logo']], [], [['t' => 'nav'], ['t' => 'sbox', 'cat' => true]]]]];
    $group = static fn (string $name): array => ['label' => $name, 'url' => '/'.$name, 'active' => false, 'value' => $name];
    $plain = rkHeader(rkSaved($rows), rkMenu(9));
    $groups = rkHeader(rkSaved($rows), rkMenu(9), ['products' => ['url' => '/san-pham', 'items' => [$group('may-cua'), $group('may-tien')], 'below' => []]]);
    $kept = static fn (string $html): int => substr_count(explode('sf-rw__rest', $html)[0], 'href="/muc-');

    expect($plain['rows'])->not->toContain('<select')->and($groups['rows'])->toContain('<select')
        ->and($kept($groups['rows']))->toBeLessThan($kept($plain['rows']))->toBeGreaterThanOrEqual(3);
});

it('shows the phone row at every width when no row has the logo or the menu', function (): void {
    expect(rkHeader(rkSaved([['cells' => [[['t' => 'search']], [], []]]]), rkMenu(3))['printed']['narrow'])->toBeTrue()
        ->and(rkHeader(rkSaved([]), rkMenu(3))['printed']['narrow'])->toBeTrue()
        ->and(rkHeader(rkSaved(RK_ROWS), rkMenu(3))['printed']['narrow'])->toBeFalse();
});

it('prints a heading that moved under «Thêm» as words, its links below it', function (): void {
    $menu = [...rkMenu(12), rkLink('Hỗ trợ', '#', ['children' => [rkLink('Bảo hành', '/bao-hanh')]])];
    $html = rkHeader(rkSaved(RK_ROWS), $menu)['rows'];

    expect($html)->toContain('sf-rw__rest')->not->toContain('href="#"')
        ->toMatch('~<span class="sf-nav__sublink">Hỗ trợ</span>.*?href="/bao-hanh"~s');
});

it('leaves a Zalo that is a phone number to the floating buttons where they have it', function (): void {
    $zalo = static fn (string $account, array $floating): string => rkHeader(
        rkSaved(RK_ROWS, drawer: [['t' => 'social']]), rkMenu(3),
        ['brand' => ['name' => 'Xưởng Mẫu', 'social_links' => ['zalo' => $account]], 'floating' => $floating],
    )['drawer'];

    expect($zalo('0912345678', []))->toContain('https://zalo.me/')
        ->and($zalo('0912345678', ['zalo']))->not->toContain('https://zalo.me/')
        ->and($zalo('https://zalo.me/xuongmau', ['zalo']))->toContain('https://zalo.me/xuongmau');
});
