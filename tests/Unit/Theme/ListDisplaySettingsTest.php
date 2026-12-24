<?php

use App\Modules\Theme\Components\ListDisplay;

/*
 * Which settings of a list block have an effect with its present choices (the page builder offers only
 * those), and what a block saved before the group is given with its first one.
 */

const LDS_SCROLL = ['autoplay', 'arrows', 'advance', 'loop'];

/** The settings of a row that scrolls among those that have an effect. */
function ldsScroll(string $type, array $props): array
{
    return array_values(array_intersect(ListDisplay::settings($type, $props), LDS_SCROLL));
}

it('offers the settings of a row that scrolls wherever the page draws one', function (string $type, array $props, array $scroll): void {
    expect(ldsScroll($type, $props))->toBe($scroll);
})->with([
    'a slider chosen, no card yet' => ['team', ['layout' => 'slider'], LDS_SCROLL],
    'a slider on narrow screens never runs by itself' => ['team', ['layout' => 'slider_small'], ['arrows', 'advance', 'loop']],
    'auto, quotes that fit' => ['testimonial', ['layout' => 'auto', 'mobile' => 'one', 'items' => array_fill(0, 3, [])], []],
    'auto, one quote more' => ['testimonial', ['layout' => 'auto', 'mobile' => 'one', 'items' => array_fill(0, 4, [])], LDS_SCROLL],
    'auto, seven logos' => ['partners', ['layout' => 'auto', 'mobile' => 'two', 'logos' => array_fill(0, 7, [])], LDS_SCROLL],
    'auto, two rows of products' => ['product_grid', ['layout' => 'auto', 'mobile' => 'two', 'limit' => 8], []],
    'auto, more than two rows' => ['product_grid', ['layout' => 'auto', 'mobile' => 'two', 'limit' => 9], LDS_SCROLL],
    'auto, products picked by hand' => ['product_grid', ['layout' => 'auto', 'mobile' => 'two', 'limit' => 9, 'source' => 'picked', 'product_keys' => ['A']], []],
    'auto, five projects' => ['entry_grid', ['variant' => 'project-cards', 'layout' => 'auto', 'mobile' => 'one', 'limit' => 5], LDS_SCROLL],
    'a grid of logos runs on a phone' => ['partners', ['layout' => 'grid', 'logos' => array_fill(0, 4, [])], LDS_SCROLL],
    'a grid swiped on a phone' => ['team', ['layout' => 'grid', 'members' => array_fill(0, 3, [])], ['arrows', 'loop']],
    'a grid everywhere' => ['team', ['layout' => 'grid', 'mobile' => 'two', 'members' => array_fill(0, 9, [])], []],
    'tabs are grids' => ['entry_grid', ['variant' => 'news-cards', 'layout' => 'slider', 'mobile' => 'one', 'tabs' => 'filter'], []],
    'saved before the group' => ['partners', ['logos' => array_fill(0, 9, [])], []],
]);

it('keeps the grid an older list has drawn when its first setting is chosen', function (string $type, array $props, string $columns): void {
    $begun = ListDisplay::begin($type, $props);

    expect($begun)->toMatchArray(['layout' => 'grid', 'columns' => $columns] + $props)
        ->and(ListDisplay::begin($type, $begun))->toBe($begun);
})->with([
    ['team', [], '3'],
    ['team', ['variant' => 'grid-4'], '4'],
    ['testimonial', [], '2'],
    ['testimonial', ['variant' => 'grid-3'], '3'],
    ['entry_grid', ['variant' => 'news-cards'], '4'],
    ['entry_grid', ['variant' => 'news-cards', 'tabs' => 'auto'], 'auto'],
    ['entry_grid', ['variant' => 'icon-cards'], 'auto'],
    ['product_grid', ['variant' => 'overlay'], 'auto'],
    ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 8, [])], '4'],
    ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 5, [])], '3'],
    ['branches', [], 'auto'],
]);

it('leaves a block that has the group as it is', function (): void {
    expect(ListDisplay::begin('team', ['layout' => 'auto']))->toBe(['layout' => 'auto']);
});
