<?php

use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\Rows\RowsFromToday;
use App\Modules\Theme\Chrome\Rows\SiteFacts;
use App\Modules\Theme\Chrome\Rows\TemplateFitter;
use App\Modules\Theme\Chrome\StorefrontChrome;

/*
 * The header and footer a website has today, written as rows that look like them: always something that
 * can be saved as it is, and nothing the website wrote goes missing without being named.
 */

const TODAY_PAGE = '01JGZZZZZZZZZZZZZZZZZZZZZP';
const TODAY_CONTACT = '01JGZZZZZZZZZZZZZZZZZZZZZC';

/** @return array<string, array<string, mixed>> the company information of a workshop, per language */
function todayCompany(array $more = []): array
{
    $shared = ['phone' => '0900 000 001', 'email' => 'info@example.com'];

    return [
        'vi' => [...$shared, 'address' => 'Số 1, Đường A', 'description' => 'Xưởng cơ khí chính xác.', ...$more],
        'en' => [...$shared, 'address' => '1 A Street', 'description' => 'A precision workshop.', ...$more],
    ];
}

/** What a website of two languages with a main menu, a contact page and a search gets; $with replaces an argument. */
function todayRows(mixed $header, mixed $footer = null, mixed ...$with): array
{
    $with += ['notice' => null, 'site' => todaySite(), 'menus' => ['primary'], 'company' => todayCompany()];

    return RowsFromToday::of(
        $header, $footer, $with['notice'], $with['site'], $with['menus'], 2027, $with['company'],
        $with['pages'] ?? ['/lien-he' => TODAY_PAGE],
        $with['address'] ?? 'https://example.com',
        $with['quote'] ?? ['vi' => 'Liên hệ báo giá', 'en' => 'Request a quote'],
    );
}

function todaySite(mixed ...$with): SiteFacts
{
    return new SiteFacts(...[...['languages' => ['vi', 'en'], 'default' => 'vi', 'contactPage' => TODAY_CONTACT], ...$with]);
}

/** One item in short: kind:pick@screens(words)>what it opens. */
function todayItem(array $item): string
{
    $do = $item['do'] ?? [];

    return $item['t']
        .(isset($item['pick']) ? ":{$item['pick']}" : '')
        .(isset($item['dev']) ? "@{$item['dev']}" : '')
        .(isset($item['text']) ? '('.implode('|', $item['text']).')' : '')
        .(isset($item['ref']) ? '=shared' : '')
        .($do === [] ? '' : '>'.implode(' ', array_filter(array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $do))));
}

/** @return list<list<string>> */
function todayCells(array $row): array
{
    return array_map(static fn (array $cell): array => array_map(todayItem(...), $cell), $row['cells']);
}

/** @return list<string> */
function todayCodes(array $rows): array
{
    return array_column($rows['changes'], 'code');
}

/** Whatever it was made from, it can be saved as it is and every change has a known code. */
function todaySaveable(array $rows, string $default = 'vi'): void
{
    expect(RowsCheck::header($rows['header'], $default))->toBe($rows['header'])
        ->and(RowsCheck::footer($rows['footer'], $default))->toBe($rows['footer'])
        ->and(RowsCheck::copyright(['copyright' => $rows['copyright'], 'credit' => $rows['credit']], $default, 2027))
        ->toBe(['copyright' => $rows['copyright'], 'credit' => $rows['credit']])
        ->and(array_diff(todayCodes($rows), array_keys(RowsFromToday::CHANGES)))->toBe([]);
}

function todayBar(array ...$items): array
{
    return ['top_bar' => ['items' => $items]];
}

it('writes the top bar item by item', function (array $item, array $expected, array $changes, array $with = []) {
    $rows = todayRows(todayBar($item), null, ...$with);

    todaySaveable($rows);
    expect($rows['header']['rows'])->toHaveCount(2)
        ->and($rows['header']['rows'][0]['bg'])->toBe('dark')
        ->and(todayCells($rows['header']['rows'][0]))->toBe([$expected, [], ['lang']])
        ->and(array_values(array_diff(todayCodes($rows), ['top_bar_colour', 'footer_menu_area'])))->toBe($changes);
})->with([
    // follows the company
    'the company phone' => [['kind' => 'phone', 'text' => '0911 222 333', 'value' => '0911222333'], ['phone'], []],
    'the company email' => [['kind' => 'email', 'sync' => true], ['email'], []],
    'the company address' => [['kind' => 'address', 'text' => 'Chỗ cũ'], ['address'], []],
    'taken from a company that has none yet' => [['kind' => 'phone', 'sync' => true], ['phone'], [], ['company' => []]],
    // words of its own
    'a label before the number' => [['kind' => 'phone', 'text' => ['vi' => 'Gọi: 0911 222 333', 'en' => 'Call: 0911 222 333']], ['link(Gọi: 0900 000 001|Call: 0900 000 001)>tel'], ['top_bar_fixed']],
    'words without a number' => [['kind' => 'phone', 'text' => 'Gọi tư vấn', 'sync' => true], ['link(Gọi tư vấn)>tel'], []],
    'a number of its own' => [['kind' => 'phone', 'text' => 'Kho: 0911 222 333', 'value' => '0911 222 333', 'sync' => false], ['link(Kho: 0911 222 333)>tel 0911 222 333'], []],
    'a mailbox of its own' => [['kind' => 'email', 'text' => 'Viết cho kho', 'value' => 'kho@example.com', 'sync' => false], ['link(Viết cho kho)>mail kho@example.com'], []],
    'its own number while the company has none' => [['kind' => 'phone', 'text' => '0911 222 333', 'value' => '0911222333'], ['link(0911 222 333)>tel 0911222333'], ['top_bar_fixed'], ['company' => []]],
    'a number only the old bar can dial' => [['kind' => 'phone', 'text' => 'Tổng đài 1022', 'value' => '1022', 'sync' => false], ['text(Tổng đài 1022)'], ['top_bar_no_call']],
    'a number nobody can dial' => [['kind' => 'phone', 'text' => 'Hỏi bảo vệ', 'value' => 'x', 'sync' => false], ['text(Hỏi bảo vệ)'], []],
    'an address of its own' => [['kind' => 'address', 'text' => ['vi' => 'Cổng sau', 'en' => 'Back gate'], 'sync' => false], ['text(Cổng sau|Back gate)'], []],
    'a label before the address' => [['kind' => 'address', 'text' => 'Địa chỉ: chỗ cũ'], ['text(Địa chỉ: Số 1, Đường A|Địa chỉ: 1 A Street)'], ['top_bar_fixed']],
    // links
    'a link to a page' => [['kind' => 'link', 'text' => 'Liên hệ', 'url' => '/lien-he'], ['link(Liên hệ)>page '.TODAY_PAGE], []],
    'a link to an inside address that is no page' => [['kind' => 'link', 'text' => 'Sản phẩm', 'url' => '/sản-phẩm?a=1'], ['link(Sản phẩm)>url https://example.com/s%E1%BA%A3n-ph%E1%BA%A9m?a=1'], ['top_bar_address']],
    'a link to another website' => [['kind' => 'link', 'text' => 'Tài liệu', 'url' => 'https://example.org/a'], ['link(Tài liệu)>url https://example.org/a'], []],
    'an unsafe link' => [['kind' => 'link', 'text' => 'Xấu', 'url' => 'javascript:x'], [], ['top_bar_not_shown']],
    'an inside address of a website whose own is not known' => [['kind' => 'link', 'text' => 'Sản phẩm', 'url' => '/san-pham'], [], ['top_bar_left_out'], ['address' => '']],
    // screens
    'an item without words' => [['kind' => 'email', 'from' => 'sm'], [], ['top_bar_not_shown']],
    'from sm' => [['kind' => 'email', 'sync' => true, 'from' => 'sm'], ['email@desk'], ['top_bar_wide']],
    'from md' => [['kind' => 'email', 'sync' => true, 'from' => 'md'], ['email@desk'], ['top_bar_wide']],
    'from lg' => [['kind' => 'email', 'sync' => true, 'from' => 'lg'], ['email@desk'], ['top_bar_wide']],
    'from lg, and on a phone' => [['kind' => 'email', 'sync' => true, 'from' => 'lg', 'phone_only_below' => 'sm'], ['email'], ['top_bar_gap']],
    'from md, and below it' => [['kind' => 'email', 'sync' => true, 'from' => 'md', 'phone_only_below' => 'md'], ['email'], []],
    // words no row can hold
    'words in the second language only' => [['kind' => 'address', 'text' => ['en' => 'Back gate'], 'sync' => false], [], ['top_bar_left_out']],
    'words longer than a link may have' => [['kind' => 'phone', 'text' => str_repeat('dài ', 40), 'value' => '0911222333', 'sync' => false], [], ['top_bar_left_out']],
]);

it('opens another website in the same tab, as the top bar does', function () {
    $rows = todayRows(todayBar(['kind' => 'link', 'text' => 'Tài liệu', 'url' => 'https://example.org/a']));
    expect($rows['header']['rows'][0]['cells'][0][0]['do']['blank'])->toBeFalse();
});

it('builds the four items shown today and names the ones after them', function () {
    $bar = todayBar(
        ['kind' => 'fax', 'text' => 'Không hiện'],
        ['kind' => 'phone', 'sync' => true],
        ['kind' => 'phone', 'text' => '0911 222 333', 'value' => '0911222333'],
        ['kind' => 'email', 'sync' => true],
        ['kind' => 'address', 'sync' => true],
        ['kind' => 'link', 'text' => 'Thứ năm', 'url' => '/lien-he'],
    );
    $rows = todayRows($bar);

    todaySaveable($rows);
    expect(StorefrontChrome::header($bar, 'vi', 'vi')['top_bar'])->toHaveCount(4)
        // only the first phone follows the company by itself
        ->and(todayCells($rows['header']['rows'][0])[0])->toBe(['phone', 'link(0911 222 333)>tel 0911222333', 'email', 'address'])
        ->and(todayCodes($rows))->toBe(['top_bar_not_shown', 'top_bar_past_fourth', 'top_bar_colour'])
        ->and($rows['changes'][0])->toBe(['code' => 'top_bar_not_shown', 'at' => 'header.top_bar.items.0', 'was' => ['kind' => 'fax', 'text' => 'Không hiện']])
        ->and($rows['changes'][1]['at'])->toBe('header.top_bar.items.5')
        ->and($rows['changes'][1]['was']['text'])->toBe('Thứ năm');
});

it('writes the rest of the header', function (array $header, array $with, array $expected) {
    $rows = todayRows($header, null, ...$with);

    todaySaveable($rows);
    expect(array_map(todayCells(...), $rows['header']['rows']))->toBe($expected['rows'])
        ->and(todayCells($rows['header']['phone_row']))->toBe($expected['phone'])
        ->and(array_map(todayItem(...), $rows['header']['drawer']['items']))->toBe($expected['drawer'] ?? [])
        ->and(todayCodes($rows))->toBe($expected['changes'] ?? []);
})->with([
    'one language: no top bar at all' => [[], ['site' => todaySite(languages: ['vi'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']], 'drawer' => ['phone', 'social'],
    ]],
    'more languages: they stand at the right of the top bar' => [[], [], [
        'rows' => [[[], [], ['lang']], [['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']],
        'drawer' => ['lang', 'phone', 'social'], 'changes' => ['top_bar_colour'],
    ]],
    'search switched off' => [['search' => false], ['site' => todaySite(languages: ['vi'], search: false)], [
        'rows' => [[['logo'], [], ['nav']]], 'phone' => [['burger'], ['logo'], ['phone']], 'drawer' => ['phone', 'social'],
    ]],
    'the look of the phone menu and its products tab are no items' => [['drawer_products' => false, 'drawer_tone' => 'dark', 'drawer_accent' => 'brand'], ['site' => todaySite(languages: ['vi'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']], 'drawer' => ['phone', 'social'],
    ]],
    'the corner set to search' => [['mobile_corner' => 'search'], ['site' => todaySite(languages: ['vi'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search']], 'drawer' => ['phone', 'social'],
    ]],
    'the corner set to the cart' => [['mobile_corner' => 'cart'], ['site' => todaySite(languages: ['vi'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search']], 'drawer' => ['phone', 'social'],
    ]],
    'the corner left empty' => [['mobile_corner' => 'none'], ['site' => todaySite(languages: ['vi'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], []], 'drawer' => ['phone', 'social'],
    ]],
    'the text size in the phone menu' => [['text_size' => true], ['site' => todaySite(languages: ['vi'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']], 'drawer' => ['size', 'phone', 'social'],
    ]],
    'a menu for phones only' => [[], ['site' => todaySite(languages: ['vi']), 'menus' => ['handheld']], [
        'rows' => [[['logo'], [], ['search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']], 'drawer' => ['phone', 'social'],
    ]],
    'no menu: the phone and the quote button' => [[], ['site' => todaySite(languages: ['vi']), 'menus' => []], [
        'rows' => [[['logo'], [], ['search', 'phone', 'btn(Liên hệ báo giá|Request a quote)>page '.TODAY_CONTACT]]],
        'phone' => [['logo'], [], ['search', 'phone', 'btn=shared']],
    ]],
    'no menu and no contact page' => [[], ['site' => todaySite(languages: ['vi'], contactPage: null), 'menus' => []], [
        'rows' => [[['logo'], [], ['search', 'phone']]], 'phone' => [['logo'], [], ['search', 'phone']], 'changes' => ['quote_button'],
    ]],
    'no menu: the text size stays in the top bar' => [['text_size' => true], ['site' => todaySite(languages: ['vi'], search: false, contactPage: null), 'menus' => [], 'company' => []], [
        'rows' => [[[], [], ['size@phone']], [['logo'], [], ['phone']]], 'phone' => [['logo'], [], ['phone']], 'changes' => ['top_bar_colour'],
    ]],
    'a hotline beside the phone' => [[], ['site' => todaySite(languages: ['vi']), 'company' => todayCompany(['hotline' => '1900 1234'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']], 'drawer' => ['phone', 'social'], 'changes' => ['main_phone', 'main_phone'],
    ]],
]);

it('keeps the bar in its place as it was set, and as it is when nothing was', function (array $header, bool $stays) {
    $rows = todayRows($header)['header']['rows'];
    expect($rows[1]['sticky'] ?? false)->toBe($stays)->and($rows[0]['sticky'] ?? false)->toBeFalse()->and($rows[1]['bg'])->toBe('dark');
})->with([[[], true], [['sticky' => true], true], [['sticky' => false], false]]);

it('gives a website that saved nothing what it shows today', function (mixed $header, mixed $footer) {
    $rows = todayRows($header, $footer);

    todaySaveable($rows);
    expect(array_map(todayCells(...), $rows['header']['rows']))->toBe([[['logo'], [], ['nav']]])
        // the plain header stays while the page scrolls, and is dark (.site-header)
        ->and($rows['header']['rows'][0]['sticky'])->toBeTrue()
        ->and($rows['header']['rows'][0]['bg'])->toBe('dark')
        ->and(todayCells($rows['header']['phone_row']))->toBe([['burger'], ['logo'], []])
        ->and($rows['header']['drawer']['items'])->toBe([])
        ->and(array_map(todayCells(...), $rows['footer']['rows']))->toBe([[['logo', 'contact'], ['menu:g1']]])
        ->and($rows['footer']['rows'][0]['cells'][0][1]['show'])->toBe(['name', 'lic', 'address', 'phone', 'email', 'hours'])
        ->and($rows['copyright'])->toBe([])->and($rows['credit'])->toBe([])
        ->and(todayCodes($rows))->toBe(['header_phone_menu']);
})->with([
    'nothing at all' => [null, null],
    'only its places' => [null, ['places_only' => true, 'factories' => [['key' => 'kho', 'title' => 'Kho']]]],
]);

it('gives a new website without a menu or a company something that can be saved', function () {
    $rows = RowsFromToday::of(null, null, null, new SiteFacts(['en'], 'en'), [], 2027);

    todaySaveable($rows, 'en');
    expect(array_map(todayCells(...), $rows['header']['rows']))->toBe([[['logo'], [], []]])
        ->and(todayCells($rows['header']['phone_row']))->toBe([['logo'], [], []])
        ->and(array_map(todayCells(...), $rows['footer']['rows']))->toBe([[['logo', 'contact']]])
        ->and($rows['changes'])->toBe([]);
});

it('writes the footer', function (array $footer, array $with, array $expected, array $changes) {
    $rows = todayRows(null, $footer, ...$with);
    $own = array_values(array_filter($rows['changes'], static fn (array $c): bool => str_starts_with($c['at'], 'footer')));

    todaySaveable($rows);
    expect($rows['footer']['rows'])->toHaveCount(2)
        ->and(array_column($rows['footer']['rows'], 'bg'))->toBe(['dark', 'dark'])
        ->and(array_map(todayCells(...), $rows['footer']['rows']))->toBe($expected)
        ->and(array_values(array_diff(array_column($own, 'code'), ['footer_company_colour'])))->toBe($changes);
})->with(function () {
    $groups = static fn (int $n): array => ['site' => todaySite(menus: array_map(static fn (int $i): string => "g{$i}", range(1, $n)))];
    $alike = ['about' => ['vi' => 'Xưởng cơ khí chính xác.', 'en' => ' A precision  workshop. ']];
    $places = static fn (int $n): array => ['factories' => array_map(static fn (int $i): array => ['key' => "p{$i}", 'title' => "Xưởng {$i}"], range(1, $n))];

    return [
        'the introduction is the short description' => [$alike, [], [[['logo', 'about', 'social']], [['contact']]], []],
        'no introduction: the short description now shows' => [[], [], [[['logo', 'about', 'social']], [['contact']]], ['footer_about_added']],
        'no introduction and no short description' => [[], ['company' => []], [[['logo', 'about', 'social']], [['contact']]], []],
        'an introduction of its own' => [['about' => 'Lời riêng.'], [], [[['logo', 'text(Lời riêng.)', 'social']], [['contact']]], []],
        'an introduction different in one language' => [
            ['about' => ['vi' => 'Xưởng cơ khí chính xác.', 'en' => 'Another one.']], [],
            [[['logo', 'text(Xưởng cơ khí chính xác.|Another one.)', 'social']], [['contact']]], [],
        ],
        'an introduction without words in the default language' => [['about' => ['en' => 'Only here.']], [], [[['logo', 'social']], [['contact']]], ['footer_about_left_out']],
        'a tagline' => [$alike, ['company' => todayCompany(['tagline' => 'Chuẩn từng li'])], [[['logo', 'about', 'social']], [['contact']]], ['footer_tagline']],
        'a menu of its own' => [$alike, $groups(2), [[['logo', 'about', 'social'], ['menu:g1'], ['menu:g2']], [['contact']]], []],
        'more than four groups' => [
            $alike, $groups(6),
            [[['logo', 'about', 'social'], ['menu:g1', 'menu:g2'], ['menu:g3', 'menu:g4'], ['menu:g5'], ['menu:g6']], [['contact']]], ['footer_groups_share'],
        ],
        'the main menu stands in' => [[...$alike, 'columns_fallback' => 'primary'], [], [[['logo', 'about', 'social'], ['menu:g1']], [['contact']]], []],
        'no menu stands in where none does today' => [$alike, [], [[['logo', 'about', 'social']], [['contact']]], []],
        'nothing to stand in' => [[...$alike, 'columns_fallback' => 'primary'], ['menus' => []], [[['logo', 'about', 'social']], [['contact']]], []],
        'the seal of the ministry' => [$alike, ['site' => todaySite(tradeSeal: true)], [[['logo', 'about', 'social']], [['contact', 'bct']]], []],
        'places' => [[...$alike, ...$places(6)], [], [[['logo', 'about', 'social']], [['contact', 'branch']]], []],
        'a seventh place' => [[...$alike, ...$places(7)], [], [[['logo', 'about', 'social']], [['contact', 'branch']]], ['footer_more_places']],
    ];
});

it('shows of the company what the footer shows today, and its places as cards', function () {
    $company = static fn (array $footer): array => todayRows(null, $footer)['footer']['rows'][1]['cells'][0];
    expect($company([])[0]['show'])->toBe(['name', 'lic', 'address', 'phone', 'email', 'hours'])
        ->and($company(['legal' => ['show_contact' => false]])[0]['show'])->toBe(['name', 'lic', 'hours'])
        ->and($company(['factories' => [['title' => 'Kho']]])[1]['sty'])->toBe('card')
        ->and(todayRows(null, [])['footer']['rows'][0]['w'] ?? 'eq')->toBe('eq')
        ->and(todayRows(null, [], site: todaySite(menus: ['a']))['footer']['rows'][0]['w'])->toBe('first');
});

it('names the groups of links that have no room and shows every other one', function () {
    $codes = array_map(static fn (int $i): string => "g{$i}", range(1, 26));
    $rows = todayRows(null, [], site: todaySite(menus: $codes));

    todaySaveable($rows);
    $left = array_values(array_filter($rows['changes'], static fn (array $c): bool => $c['code'] === 'footer_groups_left_out'));
    expect(array_merge(...array_slice(todayCells($rows['footer']['rows'][0]), 1)))->toBe(array_map(static fn (string $c): string => "menu:{$c}", array_slice($codes, 0, 24)))
        ->and($left[0]['was'])->toBe(['g25', 'g26']);
});

it('names a footer menu that shows nowhere today, as it takes the place of the main menu links', function () {
    $rows = todayRows(null, null, site: todaySite(menus: ['a', 'b']));
    expect(todayCells($rows['footer']['rows'][0]))->toBe([['logo', 'contact'], ['menu:a'], ['menu:b']])
        ->and(todayCodes($rows))->toContain('footer_menu_area')
        // without a main menu the plain footer lists nothing
        ->and(todayCells(todayRows(null, null, site: todaySite(menus: ['a']), menus: ['footer'])['footer']['rows'][0]))->toBe([['logo', 'contact']]);
});

it('splits a long introduction at the ends of its sentences, in every language alike', function () {
    $sentence = static fn (string $word, int $times): string => ucfirst(trim(str_repeat("{$word} ", $times))).'.';
    $vi = implode(' ', array_map(static fn (string $word): string => $sentence($word, 20), ['xưởng', 'khuôn', 'tiện', 'phay']));
    $en = $sentence('first', 10).' '.$sentence('TP. second', 10);
    $ja = str_repeat('これは文です。', 50);   // no spaces between its sentences
    $rows = todayRows(null, ['about' => ['vi' => $vi, 'en' => $en, 'ja' => $ja]]);

    todaySaveable($rows);
    $cell = $rows['footer']['rows'][0]['cells'][0];
    $texts = array_column($cell, 'text');
    expect(mb_strlen($vi))->toBeGreaterThan(300)->and(mb_strlen($ja))->toBe(350)
        ->and(array_column($cell, 't'))->toBe(['logo', 'text', 'text', 'social'])
        // every piece speaks every language: one without would show the default language's words
        ->and(array_map(array_keys(...), $texts))->toBe([['vi', 'en', 'ja'], ['vi', 'en', 'ja']])
        ->and(implode(' ', array_column($texts, 'vi')))->toBe($vi)
        ->and(implode(' ', array_column($texts, 'en')))->toBe($en)
        ->and($texts[0]['en'])->toBe($sentence('first', 10))
        ->and(implode('', array_column($texts, 'ja')))->toBe($ja)
        ->and(todayCodes($rows))->not->toContain('footer_about_left_out');
});

it('leaves an introduction out whole, and says so, when it cannot be split without cutting', function (array|string $about) {
    $rows = todayRows(null, ['about' => $about]);
    $left = array_values(array_filter($rows['changes'], static fn (array $c): bool => $c['code'] === 'footer_about_left_out'));

    todaySaveable($rows);
    expect(todayCells($rows['footer']['rows'][0])[0])->toBe(['logo', 'social'])
        ->and($left)->toBe([['code' => 'footer_about_left_out', 'at' => 'footer.about', 'was' => $about]]);
})->with([
    'one sentence past the limit' => [trim(str_repeat('dài ', 90)).'.'],
    'more than the cell holds' => [implode(' ', array_fill(0, 7, trim(str_repeat('dài ', 60)).'.'))],
    'a language with one sentence where another needs two' => [['vi' => implode(' ', array_fill(0, 3, trim(str_repeat('dài ', 40)).'.')), 'en' => 'Just one.']],
]);

it('keeps the last line as it is', function () {
    $footer = ['copyright' => ['holder' => ['vi' => 'Xưởng A', 'en' => 'Workshop A'], 'start_year' => 2010], 'credit' => ['label' => 'Nhà làm web', 'url' => 'https://example.org']];
    $rows = todayRows(null, $footer);
    expect(['copyright' => $rows['copyright'], 'credit' => $rows['credit']])->toBe($footer)->and(todayCodes($rows))->not->toContain('last_line');
});

it('names what the last line can no longer hold, with what it was', function () {
    $long = str_repeat('a', 301);
    $rows = todayRows(null, ['copyright' => ['holder' => $long, 'start_year' => 2031, 'note' => 'cũ'], 'credit' => ['label' => 'Nhà làm web', 'url' => '/gioi-thieu']]);

    todaySaveable($rows);
    $left = array_filter($rows['changes'], static fn (array $c): bool => $c['code'] === 'last_line');
    expect(array_column($left, 'was', 'at'))->toEqual([
        'footer.copyright.note' => 'cũ', 'footer.copyright.start_year' => 2031, 'footer.copyright.holder' => $long, 'footer.credit.url' => '/gioi-thieu',
    ]);
});

it('names a language whose notice would change', function (array $notice, array $expected) {
    $changes = array_values(array_filter(todayRows(null, null, notice: $notice)['changes'], static fn (array $c): bool => str_starts_with($c['at'], 'notice')));
    expect(array_map(static fn (array $c): string => "{$c['code']} {$c['at']}", $changes))->toBe($expected);
})->with([
    'off' => [['on' => false, 'texts' => ['vi' => 'Nghỉ Tết']], []],
    'in every language' => [['on' => true, 'texts' => ['vi' => 'Nghỉ Tết', 'en' => 'Closed']], []],
    'in the default language only' => [['on' => true, 'texts' => ['vi' => 'Nghỉ Tết']], ['notice_language notice.texts.en']],
    'longer than a notice may be' => [['on' => true, 'texts' => ['vi' => str_repeat('a', 301), 'en' => 'Closed']], ['notice_cut notice.texts.vi']],
]);

it('gives two websites their own rows, with every word they saved in them or named', function () {
    $one = [
        'header' => [...todayBar(
            ['kind' => 'address', 'text' => ['vi' => 'Địa chỉ: chỗ cũ', 'en' => 'Address: the old one']],
            ['kind' => 'phone', 'text' => ['vi' => 'Gọi tư vấn', 'en' => 'Talk to us'], 'from' => 'md'],
            ['kind' => 'link', 'text' => ['vi' => 'Báo giá', 'de_x' => 'Angebot'], 'url' => '/bao-gia'],
            ['kind' => 'link', 'text' => 'Hỏng', 'url' => '//x'],
            ['kind' => 'email', 'text' => 'Kho', 'value' => 'kho@example.com', 'sync' => false],
            ['kind' => 'link', 'text' => 'Thứ năm', 'url' => '/lien-he'],
        ), 'text_size' => true],
        'footer' => ['about' => ['vi' => 'Lời riêng của xưởng.', 'en' => 'Our own words.', 'x y' => 'Lạc'], 'copyright' => ['holder' => 'Xưởng A'], 'credit' => ['label' => ['vi' => 'Người làm']]],
    ];
    $two = [
        'header' => todayBar(['kind' => 'phone', 'text' => 'Hotline kỹ thuật', 'value' => '0988 000 000', 'sync' => false]),
        'footer' => ['about' => 'Phòng khám của bác sĩ B.', 'credit' => ['label' => 'B', 'url' => 'https://example.net']],
    ];
    $first = todayRows($one['header'], $one['footer']);
    $second = RowsFromToday::of($two['header'], $two['footer'], null, new SiteFacts(['vi'], 'vi', menus: ['kham']), ['primary', 'footer'], 2027, ['vi' => ['phone' => '028 3000 0000', 'description' => 'Khác.']]);

    $all = static fn (array $rows): string => (string) json_encode($rows, JSON_UNESCAPED_UNICODE);
    foreach ([[$one, $first], [$two, $second]] as [$saved, $rows]) {
        todaySaveable($rows);
        $words = array_column($saved['header']['top_bar']['items'], 'text');
        array_push($words, $saved['footer']['about'], $saved['footer']['copyright']['holder'] ?? [], $saved['footer']['credit']['label']);
        array_walk_recursive($words, static fn (string $word) => expect($all($rows))->toContain($word));
    }
    expect($all($first))->not->toContain('Phòng khám')->not->toContain('0988')
        ->and($all($second))->not->toContain('Xưởng')->not->toContain('kho@example.com')
        ->and(array_column(array_filter($first['changes'], static fn (array $c): bool => $c['code'] === 'language_left_out'), 'was', 'at'))
        ->toBe(['header.top_bar.items.2.text.de_x' => 'Angebot', 'footer.about.x y' => 'Lạc']);
    // the same website always gets the same rows
    expect(todayRows($one['header'], $one['footer']))->toBe($first);
});

it('prints in each language the words the website shows today', function () {
    $header = todayBar(['kind' => 'phone', 'text' => ['vi' => 'Gọi: 0911 222 333', 'en' => 'Call: 0911 222 333']], ['kind' => 'address', 'text' => ['vi' => 'Cổng sau'], 'sync' => false]);
    $rows = todayRows($header)['header'];
    foreach (['vi', 'en'] as $locale) {
        $today = StorefrontChrome::withBusiness(StorefrontChrome::header($header, $locale, 'vi'), todayCompany()[$locale]);
        $next = ChromeRows::header($rows, $locale, 'vi')->rows[0]->cells[0];
        expect(array_column($next, 'text'))->toBe(array_column($today['top_bar'], 'text'));
    }
});

it('gives rows whose ids a template fitted over them does not take', function () {
    $ids = static function (array $value): array {
        $found = [];
        array_walk_recursive($value, static function (mixed $v, int|string $field) use (&$found): void {
            if ($field === 'id') {
                $found[] = $v;
            }
        });

        return $found;
    };
    $rows = todayRows(todayBar(['kind' => 'phone', 'sync' => true]), ['about' => 'Lời riêng.']);
    foreach (['header', 'footer'] as $part) {
        $now = $ids($rows[$part]);
        expect(array_unique($now))->toBe($now)
            ->and(array_intersect($ids(TemplateFitter::$part('company', todaySite(), $rows[$part])), $now))->toBe([])
            // without them it would: both number theirs alike
            ->and(array_intersect($ids(TemplateFitter::$part('company', todaySite())), $now))->not->toBe([]);
    }
});

it('never throws, whatever is stored', function (mixed $header, mixed $footer, mixed $notice) {
    todaySaveable(todayRows($header, $footer, notice: $notice, pages: ['/a' => 'not a ulid'], quote: ['en' => 'No default words']));
    todaySaveable(todayRows($header, $footer, notice: $notice, menus: [], company: ['vi' => ['phone' => ['x'], 'email' => 5, 'description' => null]]));
})->with([
    ['text', 5, true],
    [['top_bar' => 'x', 'sticky' => 'yes', 'mobile_corner' => []], ['about' => 7, 'factories' => 'x', 'legal' => 'x', 'copyright' => 'x', 'credit' => 3], ['on' => true, 'texts' => 'x']],
    [['top_bar' => ['items' => ['x', null, [], ['kind' => []], ['kind' => 'phone', 'text' => [1, 2], 'value' => []], ['kind' => 'link', 'text' => ['vi' => 'A'], 'url' => '/a']]]], ['about' => ['một', 'hai'], 'copyright' => ['start_year' => '2010', 'holder' => ['vi' => 5]], 'credit' => ['label' => ['x' => 'y'], 'url' => []], 'factories' => [1, ['title' => []]]], ['on' => true, 'texts' => [5]]],
]);
