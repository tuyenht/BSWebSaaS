<?php

use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Theme\Components\ListDisplay;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;

/*
 * A list saved before its settings existed, drawn by the real views before and after it is given them
 * (ListDisplay::begin, the first setting pressed in the page builder): the same cards, columns, parts of a
 * card and «Xem tất cả» button. Every kind of list.
 */

/** @return list<array<string, mixed>> */
function lfsCards(int $n): array
{
    return array_map(static fn (int $i): array => [
        'title' => "Bài số {$i} ạ", 'url' => "/bai-{$i}", 'image' => '', 'srcset' => null, 'icon' => '', 'excerpt' => "Tóm tắt {$i} ế",
        'date' => '01/10/2026', 'datetime' => '2026-10-01', 'label' => 'Tin ngành',
    ], range(1, $n));
}

/**
 * The section as the page draws it: a list of articles or products gets the cards and the plan its component
 * would hand it ($tabs: two sub-categories with these cards each).
 *
 * @param  array<string, mixed>  $props
 */
function lfsDraw(string $type, array $props, bool $tabs = false): string
{
    app()->setLocale('vi');
    if (! in_array($type, ['entry_grid', 'product_grid'], true)) {
        return View::make('theme::sections.'.$type, ['props' => $props, 'branches' => array_map(static fn (int $i): array => [
            'title' => "Chi nhánh {$i}", 'full_name' => "Chi nhánh {$i}", 'role' => '', 'address' => 'Hà Nội', 'image' => '', 'srcset' => null, 'alt' => '', 'area' => '', 'width' => null, 'height' => null,
        ], range(1, 5))])->render();
    }
    $limit = (int) $props['limit'];
    $plan = ListDisplay::plan((string) ListDisplay::kind($type, $props), ($tabs ? ['layout' => 'grid'] : []) + $props, $limit, $limit);
    $plan = ListDisplay::applies($props) ? $plan : null;
    $data = ['props' => $props, 'variant' => $props['variant'] ?? 'list', 'items' => $tabs ? [] : lfsCards($limit), 'display' => $tabs ? null : $plan];
    if ($tabs) {
        $data['tabs'] = array_map(static fn (string $name): array => ['name' => $name, 'items' => lfsCards($limit), 'view_all' => $plan['view_all'] ?? true, 'display' => $plan], ['Một', 'Hai']);
    }

    return View::make('theme::sections.entry_grid', $data)->render();
}

/**
 * What a visitor would miss: cards, columns on a wide screen, category chips, summaries, «Xem tất cả».
 *
 * @return array<string, int|string>
 */
function lfsFacts(string $html): array
{
    expect(preg_match('/<ul class="([^"]*)"/', $html, $list))->toBe(1);
    $lists = max(1, substr_count($html, 'data-sf-tabpanel'));
    $cards = intdiv(substr_count($html, '<li'), $lists);
    $columns = match (true) {
        preg_match('/sf-rail__list--grid sf-rail__list--c(\d)/', $list[1], $m) === 1, preg_match('/sf-grid--(\d)/', $list[1], $m) === 1, preg_match('/--n(\d)/', $list[1], $m) === 1 => min($cards, (int) $m[1]),
        // three across, by their own CSS
        str_contains($list[1], 'sf-branches__list'), str_contains($list[1], 'entry-grid__list') => min($cards, 3),
        default => $list[1],
    };

    return [
        'cards' => $cards,
        'columns' => $columns,
        'chips' => substr_count($html, 'class="sf-card__chip"'),
        'summaries' => substr_count($html, 'class="sf-card__text"') + substr_count($html, 'class="entry-grid__outcome"'),
        'view all' => substr_count($html, 'class="sf-view-all__link"'),
    ];
}

it('keeps an older list as it is drawn when it is given its settings', function (string $type, array $props, bool $tabs = false): void {
    $props += ['heading' => 'Tiêu đề'];
    if (in_array($type, ['entry_grid', 'product_grid'], true)) {
        $props += ['limit' => 5, 'view_all_label' => 'Xem tất cả', 'view_all_url' => '/tin-tuc'];
    }
    $begun = ListDisplay::begin($type, $props, $tabs);
    $before = lfsFacts(lfsDraw($type, $props, $tabs));

    expect(lfsFacts(lfsDraw($type, $begun, $tabs)))->toBe($before)
        ->and($before['cards'])->toBeGreaterThan(0)
        ->and(array_intersect_key($begun, $props))->toBe($props);
})->with([
    'partner logos' => ['partners', ['logos' => array_fill(0, 9, ['name' => 'Đối tác'])]],
    'people in 3' => ['team', ['variant' => 'grid-3', 'members' => array_fill(0, 7, ['name' => 'An'])]],
    'people in 4' => ['team', ['variant' => 'grid-4', 'members' => array_fill(0, 7, ['name' => 'An'])]],
    'quotes in 2' => ['testimonial', ['variant' => 'grid-2', 'items' => array_fill(0, 5, ['quote' => 'Tốt', 'name' => 'An'])]],
    'quotes in 3' => ['testimonial', ['variant' => 'grid-3', 'items' => array_fill(0, 5, ['quote' => 'Tốt', 'name' => 'An'])]],
    'branches' => ['branches', []],
    'two icon cards' => ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 2, ['title' => 'Một', 'text' => 'A'])]],
    'five icon cards' => ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 5, ['title' => 'Một', 'text' => 'A'])]],
    'eight icon cards' => ['features', ['variant' => 'icon-cards', 'items' => array_fill(0, 8, ['title' => 'Một', 'text' => 'A'])]],
    'products' => ['product_grid', []],
    'products under their names' => ['product_grid', ['variant' => 'overlay']],
    'services' => ['entry_grid', ['variant' => 'icon-cards']],
    'projects' => ['entry_grid', ['variant' => 'project-cards']],
    'news' => ['entry_grid', ['variant' => 'news-cards']],
    'services in tabs' => ['entry_grid', ['variant' => 'icon-cards', 'tabs' => 'auto'], true],
    'projects in tabs' => ['entry_grid', ['variant' => 'project-cards', 'tabs' => 'auto'], true],
    'news in tabs' => ['entry_grid', ['variant' => 'news-cards', 'tabs' => 'auto'], true],
    'news, tabs asked for and not drawn' => ['entry_grid', ['variant' => 'news-cards', 'tabs' => 'auto']],
]);

it('draws a news card’s category and summary as ticked, alone or in tabs', function (bool $tabs): void {
    $facts = fn (array $props): array => array_intersect_key(lfsFacts(lfsDraw('entry_grid', $props + ['variant' => 'news-cards', 'limit' => 3], $tabs)), ['chips' => 0, 'summaries' => 0]);
    $all = $tabs ? 6 : 3;

    expect($facts([]))->toBe(['chips' => $all, 'summaries' => $all])
        ->and($facts(['layout' => 'grid']))->toBe(['chips' => 0, 'summaries' => 0])
        ->and($facts(['layout' => 'grid', 'show_excerpt' => true]))->toBe(['chips' => 0, 'summaries' => $all])
        ->and($facts(['layout' => 'grid', 'show_category' => true]))->toBe(['chips' => $all, 'summaries' => 0]);
})->with([[false], [true]]);

it('saves a tick as on or off and nothing else', function (mixed $value, bool $passes): void {
    seedTenancy();
    $blocks = [['type' => 'entry_grid', 'props' => ['variant' => 'news-cards', 'show_excerpt' => $value]]];

    expect(Validator::make(['blocks' => $blocks], ['blocks' => [app(ValidPageJson::class)]])->passes())->toBe($passes);
})->with([[true, true], [false, true], [null, true], ['1', false], [1, false], ['', false]]);
