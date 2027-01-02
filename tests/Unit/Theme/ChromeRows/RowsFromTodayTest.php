<?php

use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\RowOptions;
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

/** @return array<string, mixed> what was stored, by its place, of the changes of one code */
function todayWas(array $rows, string $code): array
{
    return array_column(array_filter($rows['changes'], static fn (array $c): bool => $c['code'] === $code), 'was', 'at');
}

/** Whatever it was made from, its rows can be saved as they are and every change has a known code. */
function todaySaveable(array $rows, string $default = 'vi'): void
{
    expect(RowsCheck::header($rows['header'], $default))->toBe($rows['header'])
        ->and(RowsCheck::footer(array_diff_key($rows['footer'], ['columns_fallback' => true]), $default))->toBe(array_diff_key($rows['footer'], ['columns_fallback' => true]))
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
    'the company phone' => [['kind' => 'phone', 'text' => '0911 222 333', 'value' => '0911222333'], ['phone'], ['top_bar_unused']],
    'the company email' => [['kind' => 'email', 'sync' => true], ['email'], []],
    'the company address' => [['kind' => 'address', 'text' => 'Chỗ cũ'], ['address'], ['top_bar_unused']],
    'the words of the company itself' => [['kind' => 'phone', 'text' => '0900 000 001', 'value' => '0900000001'], ['phone'], []],
    'a mailbox kept beside the company one' => [['kind' => 'email', 'sync' => true, 'value' => 'kho@example.com'], ['email'], ['top_bar_unused']],
    'a number with a name kept beside the same one' => [['kind' => 'phone', 'sync' => true, 'value' => '0900 000 001 (anh Nam)'], ['phone'], ['top_bar_unused']],
    'an address of a page kept with a phone number' => [['kind' => 'phone', 'sync' => true, 'url' => '/lien-he'], ['phone'], ['top_bar_unused']],
    'taken from a company that has none yet' => [['kind' => 'phone', 'sync' => true], ['phone'], [], ['company' => []]],
    // words of its own
    'a label before the number' => [['kind' => 'phone', 'text' => ['vi' => 'Gọi: 0911 222 333', 'en' => 'Call: 0911 222 333']], ['link(Gọi: 0900 000 001|Call: 0900 000 001)>tel'], ['top_bar_fixed']],
    'words without a number' => [['kind' => 'phone', 'text' => 'Gọi tư vấn', 'sync' => true], ['link(Gọi tư vấn)>tel'], []],
    'words without a number, and a number it does not call' => [['kind' => 'phone', 'text' => 'Gọi tư vấn', 'value' => '0911222333'], ['link(Gọi tư vấn)>tel'], ['top_bar_unused']],
    'a number of its own' => [['kind' => 'phone', 'text' => 'Kho: 0911 222 333', 'value' => '0911 222 333', 'sync' => false], ['link(Kho: 0911 222 333)>tel 0911 222 333'], []],
    'a mailbox of its own' => [['kind' => 'email', 'text' => 'Viết cho kho', 'value' => 'kho@example.com', 'sync' => false], ['link(Viết cho kho)>mail kho@example.com'], []],
    'its own number while the company has none' => [['kind' => 'phone', 'text' => '0911 222 333', 'value' => '0911222333'], ['link(0911 222 333)>tel 0911222333'], ['top_bar_fixed'], ['company' => []]],
    'a number only the old bar can dial' => [['kind' => 'phone', 'text' => 'Tổng đài 1022', 'value' => '1022', 'sync' => false], ['text(Tổng đài 1022)'], ['top_bar_no_call', 'top_bar_icon']],
    'a number nobody can dial' => [['kind' => 'phone', 'text' => 'Hỏi bảo vệ', 'value' => 'x', 'sync' => false], ['text(Hỏi bảo vệ)'], ['top_bar_icon']],
    'an address of its own' => [['kind' => 'address', 'text' => ['vi' => 'Cổng sau', 'en' => 'Back gate'], 'sync' => false], ['text(Cổng sau|Back gate)'], ['top_bar_icon']],
    'a label before the address' => [['kind' => 'address', 'text' => 'Địa chỉ: chỗ cũ'], ['text(Địa chỉ: Số 1, Đường A|Địa chỉ: 1 A Street)'], ['top_bar_fixed', 'top_bar_icon']],
    // links
    'a link to a page' => [['kind' => 'link', 'text' => 'Liên hệ', 'url' => '/lien-he'], ['link(Liên hệ)>page '.TODAY_PAGE], ['top_bar_icon']],
    'a link to an inside address that is no page' => [['kind' => 'link', 'text' => 'Sản phẩm', 'url' => '/sản-phẩm?a=1'], ['link(Sản phẩm)>url https://example.com/s%E1%BA%A3n-ph%E1%BA%A9m?a=1'], ['top_bar_address', 'top_bar_icon']],
    'an inside address of a website whose own ends in a slash' => [['kind' => 'link', 'text' => 'Sản phẩm', 'url' => '/san-pham'], ['link(Sản phẩm)>url https://example.com/san-pham'], ['top_bar_address', 'top_bar_icon'], ['address' => 'https://example.com/']],
    'a link to another website' => [['kind' => 'link', 'text' => 'Tài liệu', 'url' => 'https://example.org/a'], ['link(Tài liệu)>url https://example.org/a'], ['top_bar_icon']],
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
    'words with marks and spaces nobody sees' => [['kind' => 'email', 'text' => ['vi' => "Viết\u{200F}  thư", 'en' => ' '], 'value' => 'kho@example.com', 'sync' => false], ['link(Viết thư)>mail kho@example.com'], ['words_tidied', 'words_tidied']],
    'something that is no words' => [['kind' => 'email', 'sync' => true, 'text' => ['vi' => 5]], ['email'], ['not_words']],
    'no text and no language' => [['kind' => 'email', 'sync' => true, 'text' => 7], ['email'], ['not_words']],
    'words longer than a link may have' => [['kind' => 'phone', 'text' => trim(str_repeat('dài ', 40)), 'value' => '0911222333', 'sync' => false], [], ['top_bar_left_out']],
]);

it('opens another website in the same tab, as the top bar does', function () {
    $rows = todayRows(todayBar(['kind' => 'link', 'text' => 'Tài liệu', 'url' => 'https://example.org/a']));
    expect($rows['header']['rows'][0]['cells'][0][0]['do']['blank'])->toBeFalse();
});

it('keeps the picture before a number and a mailbox, and names one that goes with what the item was', function () {
    $link = ['kind' => 'link', 'text' => 'Liên hệ', 'url' => '/lien-he'];
    $rows = todayRows(todayBar(
        ['kind' => 'phone', 'text' => 'Kho', 'value' => '0911 222 333', 'sync' => false],
        ['kind' => 'email', 'text' => 'Kho', 'value' => 'kho@example.com', 'sync' => false],
        $link,
    ));
    expect(array_map(static fn (array $item): ?string => $item['ico'] ?? null, $rows['header']['rows'][0]['cells'][0]))->toBe(['phone', 'email', null])
        ->and(todayWas($rows, 'top_bar_icon'))->toBe(['header.top_bar.items.2' => $link]);
});

it('takes the company information of the default language where a language has none', function () {
    $rows = todayRows(todayBar(['kind' => 'address', 'text' => 'Địa chỉ: chỗ cũ']), ['about' => 'Mô tả.'], company: ['vi' => ['address' => 'Số 1', 'description' => 'Mô tả.']]);
    expect(todayCells($rows['header']['rows'][0])[0])->toBe(['text(Địa chỉ: Số 1)'])
        ->and(todayCells($rows['footer']['rows'][0])[0])->toBe(['logo', 'about', 'social']);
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
        ->and($rows['header']['phone_row']['bg'])->toBe('dark')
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
    'no menu, no contact page and no number to call: no button today either' => [[], ['site' => todaySite(languages: ['vi'], contactPage: null), 'menus' => [], 'company' => []], [
        'rows' => [[['logo'], [], ['search', 'phone']]], 'phone' => [['logo'], [], ['search', 'phone']],
    ]],
    'no menu and a button without words, which no row can hold' => [[], ['site' => todaySite(languages: ['vi']), 'menus' => [], 'company' => [], 'quote' => ['en' => 'Request a quote']], [
        'rows' => [[['logo'], [], ['search', 'phone']]], 'phone' => [['logo'], [], ['search', 'phone']], 'changes' => ['quote_button'],
    ]],
    'no menu: the text size stays in the top bar' => [['text_size' => true], ['site' => todaySite(languages: ['vi'], search: false, contactPage: null), 'menus' => [], 'company' => []], [
        'rows' => [[[], [], ['size@phone']], [['logo'], [], ['phone']]], 'phone' => [['logo'], [], ['phone']], 'changes' => ['top_bar_colour'],
    ]],
    'a hotline beside the phone' => [[], ['site' => todaySite(languages: ['vi']), 'company' => todayCompany(['hotline' => '1900 1234'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']], 'drawer' => ['phone', 'social'], 'changes' => ['main_phone', 'main_phone'],
    ]],
    'a hotline that is the phone' => [[], ['site' => todaySite(languages: ['vi']), 'company' => todayCompany(['hotline' => '0900.000.001'])], [
        'rows' => [[['logo'], [], ['nav', 'search']]], 'phone' => [['burger'], ['logo'], ['search', 'phone']], 'drawer' => ['phone', 'social'],
    ]],
]);

it('names the words of a quote button that goes', function () {
    expect(todayWas(todayRows([], null, site: todaySite(contactPage: null), menus: []), 'quote_button'))->toBe(['header' => ['vi' => 'Liên hệ báo giá', 'en' => 'Request a quote']]);
});

it('names the number a hotline takes the place of, or that none stood there', function (array $company, mixed $was) {
    $rows = todayRows([], null, site: todaySite(), company: $company);
    expect(todayWas($rows, 'main_phone'))->toBe(['header' => $was, 'footer' => $was]);
})->with([
    'another number' => [todayCompany(['hotline' => '1900 1234']), '0900 000 001'],
    'none' => [['vi' => ['hotline' => '1900 1234']], null],
    'in the second language only' => [['vi' => ['phone' => '0900 000 001'], 'en' => ['phone' => '0900 000 002', 'hotline' => '1900 1234']], '0900 000 002'],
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
        ->and($rows['header']['phone_row']['bg'])->toBe('dark')
        ->and(todayCells($rows['header']['phone_row']))->toBe([['burger'], ['logo'], []])
        ->and($rows['header']['drawer']['items'])->toBe([])
        ->and(array_map(todayCells(...), $rows['footer']['rows']))->toBe([[['logo', 'contact'], ['menu:g1']]])
        ->and($rows['footer']['rows'][0]['cells'][0][1]['show'])->toBe(['name', 'lic', 'address', 'phone', 'email', 'hours'])
        ->and($rows['copyright'])->toBe(['align' => 'c'])->and($rows['credit'])->toBe([])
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
        ->and(array_column($own, 'code'))->toBe([...$changes, 'footer_company_colour']);
})->with(function () {
    $groups = static fn (int $n): array => ['site' => todaySite(menus: array_map(static fn (int $i): string => "g{$i}", range(1, $n)))];
    $alike = ['about' => ['vi' => 'Xưởng cơ khí chính xác.', 'en' => 'A precision workshop.']];
    $places = static fn (int $n): array => ['factories' => array_map(static fn (int $i): array => ['key' => "p{$i}", 'title' => "Xưởng {$i}"], range(1, $n))];

    return [
        'the introduction is the short description' => [$alike, [], [[['logo', 'about', 'social']], [['contact']]], []],
        'the same introduction, with spaces nobody sees' => [['about' => ['vi' => 'Xưởng cơ khí chính xác.', 'en' => ' A precision  workshop. ']], [], [[['logo', 'about', 'social']], [['contact']]], ['words_tidied']],
        'an introduction that is no text' => [['about' => 7], ['company' => []], [[['logo', 'about', 'social']], [['contact']]], ['not_words']],
        'no introduction: the short description now shows' => [[], [], [[['logo', 'about', 'social']], [['contact']]], ['footer_about_added']],
        'no introduction and no short description' => [[], ['company' => []], [[['logo', 'about', 'social']], [['contact']]], []],
        'an introduction of its own' => [['about' => 'Lời riêng.'], [], [[['logo', 'text(Lời riêng.)', 'social']], [['contact']]], []],
        'an introduction different in one language' => [
            ['about' => ['vi' => 'Xưởng cơ khí chính xác.', 'en' => 'Another one.']], [],
            [[['logo', 'text(Xưởng cơ khí chính xác.|Another one.)', 'social']], [['contact']]], [],
        ],
        'an introduction without words in the default language' => [['about' => ['en' => 'Only here.']], [], [[['logo', 'social']], [['contact']]], ['footer_about_left_out']],
        'a tagline' => [$alike, ['company' => todayCompany(['tagline' => 'Chuẩn từng li'])], [[['logo', 'about', 'social']], [['contact']]], ['footer_tagline']],
        'a tagline in the second language only' => [$alike, ['company' => [...todayCompany(), 'en' => [...todayCompany()['en'], 'tagline' => 'True to the line']]], [[['logo', 'about', 'social']], [['contact']]], ['footer_tagline']],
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
        'a place with a name in the second language only' => [[...$alike, 'factories' => [['title' => ['en' => 'Warehouse']]]], [], [[['logo', 'about', 'social']], [['contact', 'branch']]], []],
        'a seventh place' => [[...$alike, ...$places(7)], [], [[['logo', 'about', 'social']], [['contact', 'branch']]], ['footer_more_places']],
    ];
});

it('carries the mark the writer stores while the links of the main menu stand in, and only then', function (mixed $footer, array $with, bool $needed) {
    $rows = todayRows(null, $footer, ...$with);

    todaySaveable($rows);
    expect($rows['footer']['columns_fallback'] ?? null)->toBe($needed ? 'primary' : null)
        ->and(array_key_exists('columns_fallback', $rows['footer']))->toBe($needed)
        // stored with the mark, and without the one that says it has no footer, the website has one that lists them
        ->and(StorefrontChrome::footer([...$rows['footer'], 'copyright' => $rows['copyright']], 'vi', 'vi')['columns_fallback'])->toBe($needed ? 'primary' : null);
})->with([
    'no footer saved' => [null, [], true],
    'only its places' => [['places_only' => true], [], true],
    'a footer that lists them' => [['columns_fallback' => 'primary'], [], true],
    'a footer that does not' => [['about' => 'Lời riêng.'], [], false],
    'a footer menu of its own' => [['columns_fallback' => 'primary'], ['site' => todaySite(menus: ['g1'])], false],
    'no footer saved, and a footer menu' => [null, ['site' => todaySite(menus: ['g1'])], false],
    'no main menu' => [null, ['menus' => []], false],
]);

it('names every language of a tagline', function () {
    $company = todayCompany();
    $company['vi']['tagline'] = 'Chuẩn từng li';
    $company['en']['tagline'] = 'True to the line';
    expect(todayWas(todayRows(null, [], company: $company), 'footer_tagline'))->toBe(['footer' => ['vi' => 'Chuẩn từng li', 'en' => 'True to the line']]);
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

it('splits an introduction in any script, at the ends of its sentences', function (string $sentence, int $times, int $pieces, string $space = ' ') {
    $about = implode($space, array_fill(0, $times, $sentence));
    $rows = todayRows(null, ['about' => $about]);

    todaySaveable($rows);
    $texts = array_column(array_column($rows['footer']['rows'][0]['cells'][0], 'text'), 'vi');
    expect(mb_strlen($about))->toBeGreaterThan(300)
        ->and($texts)->toHaveCount($pieces)
        // a line break is one space on the page
        ->and(implode(str_replace("\n", ' ', $space), $texts))->toBe(str_replace("\n", ' ', $about))
        ->and(array_filter($texts, static fn (string $text): bool => ! str_ends_with($text, $sentence)))->toBe([])
        ->and(todayCodes($rows))->not->toContain('footer_about_left_out');
})->with([
    'Korean' => ['저희는 정밀 기계 가공 전문 업체입니다.', 20, 2],
    'Arabic' => ['نحن ورشة دقيقة.', 25, 2],
    'Arabic, asking' => ['هل تبحث عن ورشة؟', 25, 2],
    'Hebrew' => ['אנחנו סדנה מדויקת.', 20, 2],
    'Hindi' => ['हम एक कार्यशाला हैं।', 20, 2],
    'Chinese, without spaces' => ['我们是精密机械加工厂！？', 30, 2, ''],
    'Thai' => ['เราเป็นโรงงาน.', 30, 2],
    'a name in capitals at the end' => ['Xưởng cơ khí chính xác ABC.', 16, 2],
    'lines without a full stop' => ['Gia công chính xác theo bản vẽ', 15, 2, "\n"],
]);

it('splits between words where no sentence ends in time, and keeps every word', function (array $about, int $pieces) {
    $rows = todayRows(null, ['about' => $about]);

    todaySaveable($rows);
    $texts = array_column($rows['footer']['rows'][0]['cells'][0], 'text');
    expect($texts)->toHaveCount($pieces)->and(todayCodes($rows))->not->toContain('footer_about_left_out');
    foreach ($about as $locale => $text) {
        $glue = str_contains($text, ' ') ? ' ' : '';
        expect(implode($glue, array_column($texts, $locale)))->toBe($text)
            ->and(array_filter(array_column($texts, $locale), static fn (string $piece): bool => mb_strlen($piece) > 300))->toBe([]);
    }
})->with([
    'one sentence past the limit' => [['vi' => trim(str_repeat('dài ', 90)).'.'], 2],
    'a language with one sentence where another needs more' => [['vi' => implode(' ', array_fill(0, 3, trim(str_repeat('dài ', 40)).'.')), 'en' => 'Just one.'], 2],
    'a script without spaces or marks' => [['vi' => 'Gia công. Lắp ráp.', 'ja' => str_repeat('精密機械加工', 60), 'th' => str_repeat('เราเป็นโรงงานผลิตชิ้นส่วน', 20)], 2],
]);

it('ends a text inside a sentence only where it has to, and never in the middle of a word', function () {
    $long = trim(str_repeat('dài ', 90)).'.';
    $about = ['vi' => "Câu đầu. {$long} Câu cuối.", 'ja' => str_repeat('精密機械', 40).'。'.str_repeat('加工', 90).'。'];
    $texts = array_column(todayRows(null, ['about' => $about])['footer']['rows'][0]['cells'][0], 'text');
    expect(array_column($texts, 'ja'))->toBe([str_repeat('精密機械', 40).'。', str_repeat('加工', 90).'。'])
        ->and(implode(' ', array_column($texts, 'vi')))->toBe($about['vi'])
        // three texts that end with their sentences, where two would have to cut one
        ->and(array_column(todayRows(null, ['about' => implode(' ', array_fill(0, 3, trim(str_repeat('dài ', 40)).'.'))])['footer']['rows'][0]['cells'][0], 'text'))->toHaveCount(3)
        // 300 characters would end in the middle of 加工
        ->and(array_column(todayRows(null, ['about' => '当'.str_repeat('精密機械加工', 60)])['footer']['rows'][0]['cells'][0], 'text')[0]['vi'])->toEndWith('精密機械')
        // «TP.» stands before a name: a text ends after it no sooner than after any other word
        ->and(array_column(array_column(todayRows(null, ['about' => str_repeat('dài ', 60).'ở TP. '.trim(str_repeat('Xa ', 30))])['footer']['rows'][0]['cells'][0], 'text'), 'vi')[0])->not->toEndWith('TP.');
});

it('ends a text only at a space in a script that spaces its words', function (string $phrase, int $times) {
    // every start point, so that the 300th character falls on each part of the phrase in turn
    foreach (range(0, 12) as $shift) {
        $about = str_repeat('a ', $shift).trim(str_repeat($phrase.' ', $times));
        $texts = array_column(array_column(todayRows(null, ['about' => $about])['footer']['rows'][0]['cells'][0], 'text'), 'vi');

        expect(count($texts))->toBeGreaterThan(1)
            // joined with a space they are the words again, so every text ended where a space stood
            ->and(implode(' ', $texts))->toBe($about);
    }
})->with([
    'Korean after a number' => ['부품 10,000개 생산', 30],
    'Korean after a bracket' => ['(주)대한정밀', 40],
    'Hebrew with a hyphen' => ['בית-מלאכה', 40],
    'Korean with Chinese characters' => ['韓國의', 100],
    'Korean with corner brackets and a comma' => ['대한「정밀」、대한', 40],
    'a degree sign' => ['20ºC/30ºC', 40],
]);

it('reads the lines of an introduction as it does today, and says that they are one', function () {
    $about = "Dòng một\r\nDòng hai\n\nDòng ba";
    $rows = todayRows(null, ['about' => $about]);
    expect(todayCells($rows['footer']['rows'][0])[0])->toBe(['logo', 'text(Dòng một Dòng hai Dòng ba)', 'social'])
        ->and(todayWas($rows, 'words_tidied'))->toBe(['footer.about' => $about]);
});

it('leaves out of an introduction only a language that is not shown, when the others fit without it', function () {
    $vi = trim(str_repeat('dài ', 90)).'.';
    $rows = todayRows(null, ['about' => ['vi' => $vi, 'de' => 'Kurz.']]);
    expect(implode(' ', array_column(array_column($rows['footer']['rows'][0]['cells'][0], 'text'), 'vi')))->toBe($vi)
        ->and(todayWas($rows, 'language_left_out'))->toBe(['footer.about.de' => 'Kurz.'])
        ->and(todayCodes($rows))->not->toContain('footer_about_left_out');
});

it('leaves an introduction out whole, and says so, when no texts can hold it in every language', function (array|string $about) {
    $rows = todayRows(null, ['about' => $about]);

    todaySaveable($rows);
    expect(todayCells($rows['footer']['rows'][0])[0])->toBe(['logo', 'social'])
        ->and(todayWas($rows, 'footer_about_left_out'))->toBe(['footer.about' => $about])
        ->and(todayCodes($rows))->not->toContain('language_left_out');
})->with([
    'more than the cell holds' => [implode(' ', array_fill(0, 7, trim(str_repeat('dài ', 60)).'.'))],
    'one word past the limit' => [str_repeat('a', 301)],
    'a language with one word where another needs two texts' => [['vi' => trim(str_repeat('dài ', 90)), 'en' => 'Workshop']],
]);

it('names the languages past the most a text may have, and keeps the default one', function () {
    $about = [];
    foreach (range(1, RowOptions::LANGUAGES) as $i) {
        $about['x'.chr(96 + intdiv($i, 26) + 1).chr(97 + $i % 26)] = "Lời {$i}";
    }
    $about['vi'] = 'Lời riêng.';
    $rows = todayRows(null, ['about' => $about]);

    todaySaveable($rows);
    $text = $rows['footer']['rows'][0]['cells'][0][1]['text'];
    expect($text)->toHaveCount(RowOptions::LANGUAGES)->and($text['vi'])->toBe('Lời riêng.')
        ->and(array_values(todayWas($rows, 'language_left_out')))->toBe(['Lời '.RowOptions::LANGUAGES]);
});

it('keeps the last line as it is, in the middle as it stands today', function () {
    $footer = ['copyright' => ['holder' => ['vi' => 'Xưởng A', 'en' => 'Workshop A'], 'start_year' => 2010], 'credit' => ['label' => 'Nhà làm web', 'url' => 'https://example.org']];
    $rows = todayRows(null, $footer);
    expect(['copyright' => $rows['copyright'], 'credit' => $rows['credit']])->toBe([...$footer, 'copyright' => [...$footer['copyright'], 'align' => 'c']])
        ->and(todayCodes($rows))->not->toContain('last_line')->not->toContain('words_tidied')
        ->and(ChromeRows::footer([...$rows['footer'], 'copyright' => $rows['copyright']], 'vi', 'vi')->copyright->align)->toBe('c');
});

it('names everything stored with the last line that it does not hold to the letter', function (array $footer, array $gone, array $tidied = []) {
    $rows = todayRows(null, $footer);

    todaySaveable($rows);
    expect(todayWas($rows, 'last_line'))->toBe($gone)->and(todayWas($rows, 'words_tidied'))->toBe($tidied)
        ->and($rows['copyright']['align'])->toBe('c');
})->with([
    'nothing' => [['copyright' => ['holder' => null, 'start_year' => null], 'credit' => null], []],
    'an address of the website itself, without a name' => [['credit' => ['url' => '/gioi-thieu']], ['footer.credit.url' => '/gioi-thieu']],
    'no web address, and a name of spaces' => [['credit' => ['label' => '  ', 'url' => 'www.example.org']], ['footer.credit.url' => 'www.example.org'], ['footer.credit.label' => '  ']],
    'marks and spaces nobody sees' => [['copyright' => ['holder' => "A\u{200F}B  C"]], [], ['footer.copyright.holder' => "A\u{200F}B  C"]],
    'an empty language' => [['copyright' => ['holder' => ['vi' => 'A', 'en' => '']]], [], ['footer.copyright.holder.en' => '']],
    'a look it does not have today' => [
        ['copyright' => ['align' => 'l', 'bg' => 'hot', 'links' => 'g1']],
        ['footer.copyright.align' => 'l', 'footer.copyright.bg' => 'hot', 'footer.copyright.links' => 'g1'],
    ],
    'no list at all' => [['copyright' => 'Xưởng A', 'credit' => 3], ['footer.copyright' => 'Xưởng A', 'footer.credit' => 3]],
]);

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
