<?php

use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;

/*
 * Which settings of a list block have an effect with its present choices (the page builder offers only
 * those), and what a block saved before the group is given with its first one.
 */

const LDS_SCROLL = ['autoplay', 'arrows', 'advance', 'loop'];

/** @return list<array<string, string>> $n logos, people or quotes that are drawn */
function ldsCards(int $n): array
{
    return array_fill(0, $n, ['name' => 'An', 'quote' => 'Tốt']);
}

/** The settings of a row that scrolls among those that have an effect. */
function ldsScroll(string $type, array $props, bool $tabs = false): array
{
    return array_values(array_intersect(ListDisplay::settings($type, $props, $tabs), LDS_SCROLL));
}

it('offers the settings of a row that scrolls wherever the page draws one', function (string $type, array $props, array $scroll, bool $tabs = false): void {
    expect(ldsScroll($type, $props, $tabs))->toBe($scroll);
})->with([
    'a slider chosen, no card yet' => ['team', ['layout' => 'slider'], LDS_SCROLL],
    'a slider on narrow screens never runs by itself' => ['team', ['layout' => 'slider_small'], ['arrows', 'advance', 'loop']],
    'auto, quotes that fit' => ['testimonial', ['layout' => 'auto', 'mobile' => 'one', 'items' => ldsCards(3)], []],
    'auto, one quote more' => ['testimonial', ['layout' => 'auto', 'mobile' => 'one', 'items' => ldsCards(4)], LDS_SCROLL],
    'auto, a fourth quote still empty' => ['testimonial', ['layout' => 'auto', 'mobile' => 'one', 'items' => [...ldsCards(3), ['quote' => '']]], []],
    'auto, seven logos' => ['partners', ['layout' => 'auto', 'mobile' => 'two', 'logos' => ldsCards(7)], LDS_SCROLL],
    'auto, six logos are a grid that slides on a phone' => ['partners', ['layout' => 'auto', 'logos' => ldsCards(6)], LDS_SCROLL],
    'auto, two rows of products' => ['product_grid', ['layout' => 'auto', 'mobile' => 'two', 'limit' => 8], []],
    'auto, more than two rows' => ['product_grid', ['layout' => 'auto', 'mobile' => 'two', 'limit' => 9], LDS_SCROLL],
    'auto, products picked by hand' => ['product_grid', ['layout' => 'auto', 'mobile' => 'two', 'limit' => 9, 'source' => 'picked', 'product_keys' => ['A']], []],
    'auto, five projects' => ['entry_grid', ['variant' => 'project-cards', 'layout' => 'auto', 'mobile' => 'one', 'limit' => 5], LDS_SCROLL],
    'two logos fit on a phone' => ['partners', ['layout' => 'grid', 'logos' => ldsCards(2)], []],
    'three logos slide on a phone' => ['partners', ['layout' => 'grid', 'logos' => ldsCards(3)], LDS_SCROLL],
    'a grid of logos slides on a phone' => ['partners', ['layout' => 'grid', 'logos' => ldsCards(9)], LDS_SCROLL],
    'a grid of logos in two columns on a phone never scrolls' => ['partners', ['layout' => 'grid', 'mobile' => 'two', 'logos' => ldsCards(9)], []],
    'a slider of logos all in view on every screen' => ['partners', ['layout' => 'slider', 'logos' => ldsCards(2)], []],
    'a slider of as many cards as columns moves only on narrow screens' => ['team', ['layout' => 'slider', 'columns' => '4', 'members' => ldsCards(4)], ['arrows', 'advance', 'loop']],
    'a slider with one card more runs' => ['team', ['layout' => 'slider', 'columns' => '4', 'members' => ldsCards(5)], LDS_SCROLL],
    'a grid swiped on a phone' => ['team', ['layout' => 'grid', 'members' => ldsCards(3)], ['arrows', 'loop']],
    'a grid everywhere' => ['team', ['layout' => 'grid', 'mobile' => 'two', 'members' => ldsCards(9)], []],
    'tabs are grids' => ['entry_grid', ['variant' => 'news-cards', 'layout' => 'slider', 'mobile' => 'one', 'tabs' => 'filter'], [], true],
    'tabs asked for, the plain list drawn' => ['entry_grid', ['variant' => 'news-cards', 'layout' => 'slider', 'mobile' => 'one', 'tabs' => 'filter'], LDS_SCROLL],
    'saved before the group' => ['partners', ['logos' => ldsCards(9)], []],
]);

it('offers partner logos only what changes the way they are drawn', function (array $props, array $settings): void {
    expect(ListDisplay::settings('partners', $props + ['logos' => ldsCards(9)]))->toBe($settings);
})->with([
    'saved before the group' => [[], ['layout']],
    'a grid follows the columns and the phone choice' => [['layout' => 'grid', 'columns' => '3', 'mobile' => 'two'], ['layout', 'columns', 'mobile']],
    'auto, a slider from seven on' => [['layout' => 'auto'], ['layout', 'columns', 'mobile', ...LDS_SCROLL]],
    'auto, a grid under seven, slid on a phone' => [['layout' => 'auto', 'logos' => ldsCards(6)], ['layout', 'columns', 'mobile', ...LDS_SCROLL]],
    'a slider' => [['layout' => 'slider'], ['layout', 'columns', 'mobile', ...LDS_SCROLL]],
    'a grid on a wide screen only' => [['layout' => 'slider_small'], ['layout', 'columns', 'mobile', ...LDS_SCROLL]],
    'the same, swiped on a phone' => [['layout' => 'slider_small', 'mobile' => 'swipe'], ['layout', 'columns', 'mobile', 'arrows', 'advance', 'loop']],
]);

it('offers «Xem tất cả» once the button has its words and an address', function (string $label, string $url, bool $offered): void {
    $props = ['variant' => 'news-cards', 'view_all_label' => $label, 'view_all_url' => $url];

    expect(in_array('view_all', ListDisplay::settings('entry_grid', $props), true))->toBe($offered)
        ->and(in_array('view_all', ListDisplay::settings('entry_grid', ['variant' => 'zigzag'] + $props), true))->toBe($offered);
})->with([
    ['Xem tất cả', '/tin-tuc', true], ['', '/tin-tuc', false], ['Xem tất cả', '', false], ['Xem tất cả', 'javascript:alert(1)', false],
    ['Xem tất cả', '#bao-gia', true], ['Xem tất cả', 'tel:0915668383', true], ['Xem tất cả', 'mailto:a@b.vn', true],
    ['Xem tất cả', '//evil.example', false], ['Xem tất cả', 'www.example.com', false], ['Xem tất cả', '#', false],
]);

it('offers «Xem tất cả» for a chosen link, which counts alone', function (array $do, bool $offered): void {
    // the panel clears the plain address when a link is chosen; one still there counts for nothing
    foreach ([null, '/tin-tuc'] as $url) {
        $props = ['variant' => 'news-cards', 'view_all_label' => 'Xem tất cả', 'view_all_url' => $url, 'view_all_url_do' => $do];

        expect(in_array('view_all', ListDisplay::settings('entry_grid', $props), true))->toBe($offered);
    }
})->with([
    'a page' => [['k' => 'page', 'page' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], true],
    'no page yet' => [['k' => 'page'], false],
    'a file' => [['k' => 'file', 'media' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], true],
    'a part of the page' => [['k' => 'anchor', 'anchor' => 'bao-gia'], true],
    'a phone' => [['k' => 'tel', 'phone' => '0915668383'], true],
    'nothing yet' => [['k' => 'tel'], false],
]);

it('shows a news card’s category and summary as saved, else as the list has drawn them so far', function (array $props, bool $category, bool $excerpt): void {
    expect(ListDisplay::newsCard($props))->toBe(['show_category' => $category, 'show_excerpt' => $excerpt]);
})->with([
    'before the group' => [[], true, true],
    'with the group' => [['layout' => 'auto'], false, false],
    'one ticked' => [['layout' => 'grid', 'show_excerpt' => true], false, true],
    'one unticked before the group' => [['show_category' => false], false, true],
    'not a tick' => [['layout' => 'grid', 'show_excerpt' => '1'], false, false],
]);

it('keeps the grid an older list has drawn when its first setting is chosen', function (string $type, array $props, string $columns, bool $tabs = false): void {
    $begun = ListDisplay::begin($type, $props, $tabs);

    expect($begun)->toMatchArray(['layout' => 'grid', 'columns' => $columns] + $props)
        ->and(ListDisplay::begin($type, $begun, $tabs))->toBe($begun);
})->with([
    ['team', [], '3'],
    ['team', ['variant' => 'grid-4'], '4'],
    ['testimonial', [], '2'],
    ['testimonial', ['variant' => 'grid-3'], '3'],
    ['entry_grid', ['variant' => 'news-cards'], '4'],
    ['entry_grid', ['variant' => 'news-cards', 'tabs' => 'auto'], 'auto', true],
    'tabs asked for, not drawn' => ['entry_grid', ['variant' => 'news-cards', 'tabs' => 'auto'], '4'],
    ['entry_grid', ['variant' => 'icon-cards'], 'auto'],
    ['product_grid', ['variant' => 'overlay'], 'auto'],
    ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 8, [])], '4'],
    ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 5, [])], '3'],
    ['branches', [], 'auto'],
]);

it('counts the items of a list as its view draws them', function (string $type, array $props, int $drawn): void {
    expect(ListDisplay::most($type, $props))->toBe($drawn);
})->with([
    'a logo named with a space only' => ['partners', ['logos' => [...ldsCards(6), ['name' => ' ']]], 6],
    'a picture and no name' => ['partners', ['logos' => [['image_url' => '/a.webp', 'name' => ' '], ['image_url' => 12], ['image_url' => '', 'name' => '']]], 2],
    'every logo, however many' => ['partners', ['logos' => ldsCards(30)], 30],
    'a member with no name' => ['team', ['members' => [...ldsCards(2), ['name' => "\u{20}\n"], 'x']], 2],
    'a team of more than the view draws' => ['team', ['members' => ldsCards(15)], SectionProps::MAX_ITEMS],
    'an empty quote among the ones the view reads' => ['testimonial', ['items' => [['quote' => ' '], ...ldsCards(13)]], SectionProps::MAX_ITEMS - 1],
    'every feature is a card' => ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 14, [])], 14],
    'nothing saved' => ['team', [], 0],
]);

it('writes nothing for older partner logos: no setting draws a row that wraps freely', function (): void {
    expect(ListDisplay::begin('partners', ['logos' => ldsCards(9)]))->toBe(['logos' => ldsCards(9)]);
});

it('leaves a block that has the group as it is', function (): void {
    expect(ListDisplay::begin('team', ['layout' => 'auto']))->toBe(['layout' => 'auto']);
});
