<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Chrome\Printing\Arrangement;
use App\Modules\Theme\Chrome\Printing\RowItems;
use App\Modules\Theme\Chrome\Printing\RowTones;
use App\Modules\Theme\Chrome\Rows\ChromeItem;
use App\Modules\Theme\Chrome\Rows\ChromeNotice;
use App\Modules\Theme\Chrome\Rows\ChromeRow;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\StorefrontChrome;

/**
 * The saved header rows turned into what theme::partials.rows.header prints: the notice, the rows with
 * their cells on the left, in the middle and on the right, the phone row that stands in for the rows
 * with the logo or the menu, and what the phone menu holds under its links. An item the website has
 * nothing for is left out, then an empty cell, then an empty row. What a header shares with a footer
 * comes from RowsView::item(). Pure: everything is given to it.
 *
 * @phpstan-type HeaderItem array{view: string, dev: string, bar: bool, data: array<string, mixed>}
 * @phpstan-type HeaderCell array{at: string, items: list<HeaderItem>}
 * @phpstan-type HeaderRow array{style: string, height: string, dev: string, main: bool, sticky: bool, bar: bool, middle: string, cells: list<HeaderCell>}
 * @phpstan-type HeaderLook array{row: HeaderRow, phone: HeaderRow|null}
 */
final readonly class RowsHeader
{
    private const array SIDES = ['l', 'm', 'r'];

    /** What a row has for its cells on a laptop of 1024px and on a screen of 1280px, a scroll bar taken off. */
    private const array ROOM = ['lg' => 940, 'xl' => 1200];

    /** So many links of the menu stay in the row at least; with room for fewer, the phone row takes over. */
    private const int LINKS = 3;

    /** A letter of the menu, in pixels, and a capital one (measured in the storefront's font). */
    private const array LETTER = ['plain' => 7.7, 'caps' => 9.2];

    /** The arrow of a link with a list stands this much closer to its word than in the plain header. */
    private const int ARROW = 12;

    /** And a link is this much narrower than it is counted there. */
    private const int LINK = 2;

    private const int GAP = 24;

    private const int ITEM_GAP = 16;

    /** The width of a character, of an icon with its gap and of a button's padding, in a row's letters. */
    private const float CHAR = 7.5;

    private const int ICON = 24;

    private const int BUTTON = 34;

    private const array LOGO_HEIGHTS = ['s' => 36, 'm' => 48, 'l' => 64];

    private const array PICTURE_HEIGHTS = ['s' => 32, 'm' => 48, 'l' => 64];

    private const array BOX_WIDTHS = ['s' => 240, 'm' => 352, 'l' => 480];

    /**
     * @param  array<string, string>  $roles  the website's colours (ThemeResolver::cssVariables)
     * @param  array<array-key, mixed>  $menu  the main menu
     * @param  bool  $hasMenu  the main or the phone menu has links
     * @param  string  $home  the address of the home page
     * @param  string|null  $search  the search page; null = the website's search is off
     * @param  array{url: string, items: list<array<string, mixed>>}|null  $products  the product list and its groups
     * @param  string|null  $quote  the contact page for the button of a header without a menu
     * @param  list<string>  $floating  what the floating contact buttons already offer
     * @param  bool  $barCalls  the bar at the foot of a phone carries the call
     * @param  bool  $textSize  the website offers the text size in its phone menu
     */
    public function __construct(
        private RowsView $view,
        private array $roles,
        private array $menu = [],
        private bool $hasMenu = false,
        private string $home = '/',
        private ?string $search = null,
        private ?array $products = null,
        private ?string $quote = null,
        private array $floating = [],
        private bool $barCalls = false,
        private bool $textSize = false,
    ) {}

    /**
     * `wide`: the menu needs a screen of 1280px, and the phone row stays up to there; `narrow`: it has no room
     * there either, and the phone row stays at every width. `over`: the last row and the phone row as they are
     * drawn over the page's first picture (null = the saved header asks for no such row). `drawerLanguages`:
     * the phone menu lists the languages the way it does on a website without rows. `size`: the text size is offered
     * somewhere, so a page opens in the one the visitor chose.
     *
     * @return array{notice: array{style: string, text: string, to: array<string, mixed>|null}|null, rows: list<HeaderRow>, phone: HeaderRow|null, drawer: list<HeaderItem>, drawerLanguages: bool, wide: bool, narrow: bool, over: HeaderLook|null, sticky: bool, opens: bool, panel: bool, size: bool}
     */
    public function print(ChromeRows $rows, ?ChromeNotice $notice): array
    {
        $drawer = $this->drawer($rows);
        $opens = $this->hasMenu || $drawer !== [];
        $printed = [];
        $over = null;
        $from = 'lg';
        foreach ($rows->rows as $row) {
            [$one, $fits] = $this->row($row, 'header', $rows, $opens);
            if ($one !== null) {
                $printed[] = $one;
                // a logo may be wider over the picture (on a plate): the menu changes at one width on every page
                [$over, $also] = $row->over ? $this->row(self::overPicture($row), 'header', $rows, $opens) : [null, 'lg'];
                foreach ($one['main'] ? [$fits, $also] : [] as $screen) {
                    $from = $screen === 'lg' || $from === null ? $from : $screen;
                }
            }
        }
        $phone = $rows->phoneRow === null ? null : $this->row($rows->phoneRow, 'phone', $rows, $opens)[0];
        if ($over !== null) {
            $over = ['row' => $over, 'phone' => $phone === null ? null : $this->row(self::overPicture($rows->phoneRow), 'phone', $rows, $opens)[0]];
        }
        $all = [...$printed, ...($phone === null ? [] : [$phone])];
        $views = array_column([...array_merge(...array_column(array_merge(...array_column($all, 'cells')), 'items')), ...$drawer], 'view');

        return [
            'notice' => $notice === null ? null : ['style' => RowTones::style($notice->bg, $this->roles), 'text' => $notice->text, 'to' => $this->opens($notice)],
            'rows' => $printed,
            'phone' => $phone,
            'drawer' => $drawer,
            'drawerLanguages' => in_array('theme::partials.drawer-langs', array_column($drawer, 'view'), true),
            'wide' => $from !== 'lg',
            'narrow' => $from === null && $phone !== null,
            'over' => $over,
            'sticky' => in_array(true, array_column($all, 'sticky'), true),
            'opens' => $opens,
            'panel' => $this->search !== null && in_array('theme::partials.sf-search-button', $views, true),
            'size' => array_intersect($views, ['theme::partials.rows.items.size', 'theme::partials.drawer-size']) !== [],
        ];
    }

    /** The same row in the colours it has over a picture. */
    private static function overPicture(ChromeRow $row): ChromeRow
    {
        return new ChromeRow($row->id, 'over', $row->height, $row->dev, $row->sticky, true, $row->columns, $row->titles, $row->cells);
    }

    /** @return array{0: HeaderRow|null, 1: 'lg'|'xl'|null} the row, and the screen from which it stands on one line (null = none) */
    private function row(ChromeRow $row, string $place, ChromeRows $rows, bool $opens): array
    {
        $dark = RowTones::for($row->bg, $this->roles)['dark'];
        $main = $place === 'header' && self::holds([$row], ItemType::Logo, ItemType::Nav);
        $cells = [];
        $widths = [0.0, 0.0, 0.0];
        $logo = false;
        $nav = null;
        foreach ($row->cells as $index => $stored) {
            $items = [];
            foreach ($stored as $item) {
                // an item no screen shows is left out: a row with the logo or the menu is for computers only
                if (! RowsNeeds::shown($row, $item) || ($item->type === ItemType::Burger && ! $opens)) {
                    continue;
                }
                $one = $this->item($item, $place, $row->bg, $dark, $index === 2, $rows);
                if ($one === null) {
                    continue;
                }
                $logo = $logo || ($index === 1 && $item->type === ItemType::Logo);
                $cuts = $nav === null && isset($one['data']['rwMenu']);
                if ($cuts) {
                    $nav = ['cell' => $index, 'at' => count($cells), 'item' => count($items), 'data' => $one['data']];
                }
                $widths[$index] += ($cuts ? 0 : $this->width($item, $one)) + ($items === [] ? 0 : self::ITEM_GAP);
                $items[] = [...$one, 'dev' => $main || $place === 'phone' ? 'all' : $item->dev];
            }
            if ($items !== []) {
                $cells[] = ['at' => self::SIDES[$index] ?? 'r', 'items' => $items];
            }
        }
        if ($cells === []) {
            return [null, 'lg'];
        }

        // the menu takes the room the other items leave it, screen by screen
        $gaps = self::GAP * (count($cells) - 1);
        $wide = ['lg' => $widths, 'xl' => $widths];
        $fits = ['lg' => true, 'xl' => true];
        if ($nav !== null) {
            ['cell' => $index, 'at' => $at, 'item' => $place, 'data' => $data] = $nav;
            $cut = ['lg' => null, 'xl' => null];
            foreach (self::ROOM as $screen => $room) {
                // a logo in the middle stays there: each side has half of what it leaves
                $left = ! $logo ? $room - array_sum($widths) - $gaps : match ($index) {
                    1 => $room - 2 * max($widths[0], $widths[2]) - 2 * self::GAP - $widths[1],
                    default => ($room - $widths[1]) / 2 - self::GAP - $widths[$index],
                };
                $cut[$screen] = self::fit($data, $left);
                $fits[$screen] = $cut[$screen] !== null;
                $wide[$screen][$index] += $cut[$screen] === null ? 0 : self::menuWidth($cut[$screen], $data);
            }
            $data['rwMenu'] = self::menus($cut['lg'], $cut['xl'] ?? $cut['lg']) ?? $data['rwMenu'];
            $items = $cells[$at]['items'];
            array_splice($items, $place, 1, [[...$items[$place], 'data' => $data]]);
            array_splice($cells, $at, 1, [['at' => $cells[$at]['at'], 'items' => $items]]);
        }
        foreach (self::ROOM as $screen => $room) {
            $fits[$screen] = $fits[$screen] && ($nav !== null || array_sum($widths) + $gaps <= $room);
        }

        $items = array_merge(...array_column($cells, 'items'));
        $devs = array_unique(array_column($items, 'dev'));
        $sides = static fn (string $screen): bool => 2 * max($wide[$screen][0], $wide[$screen][2]) + $wide[$screen][1] + 2 * self::GAP <= self::ROOM[$screen];

        return [[
            'style' => RowTones::style($row->bg, $this->roles),
            'height' => $row->height,
            'dev' => match (true) {
                $main || $place === 'phone' => 'all',
                $row->dev !== 'all' => $row->dev,
                default => count($devs) === 1 ? $devs[0] : 'all',
            },
            'main' => $main,
            'sticky' => $row->sticky,
            'bar' => array_filter($items, static fn (array $item): bool => ! $item['bar'] && $item['dev'] !== 'desk') === [],
            // the middle stands in the true middle from the width where both sides leave it room; a logo always does
            'middle' => match (true) {
                $wide['xl'][1] <= 0.0 => '',
                $logo || $place === 'phone' => 'all',
                $sides('lg') && $sides('xl') => 'lg',
                $sides('xl') => 'xl',
                default => '',
            },
            'cells' => $cells,
        ], $fits['lg'] ? 'lg' : ($fits['xl'] || $nav === null ? 'xl' : null)];
    }

    /**
     * The links that stand on one line of this width, the rest under «Thêm» as the last item; null = there is
     * not even room for the first few. A large panel opens from the row only: an item that is nothing but its
     * panel keeps its place.
     *
     * @param  array<string, mixed>  $data  the menu item's (see nav())
     * @return list<array<string, mixed>>|null
     */
    private static function fit(array $data, float $room): ?array
    {
        $links = [];
        foreach (Cast::arr($data['rwMenu'] ?? null) as $link) {
            $link = Cast::arr($link);
            if (($link['device'] ?? 'all') !== 'phone' && (($link['url'] ?? '#') !== '#' || ! empty($link['children']) || ! empty($link['panel']))) {
                $links[] = $link;
            }
        }
        if (self::menuWidth($links, $data) <= $room) {
            return $links;
        }
        for ($keep = count($links) - 1; $keep >= self::LINKS; $keep--) {
            $row = $rest = [];
            foreach ($links as $at => $link) {
                if ($at < $keep || (($link['url'] ?? '#') === '#' && empty($link['children']))) {
                    $row[] = $link;
                } else {
                    $rest[] = $link;
                }
            }
            $row[] = ['label' => Cast::string(__('storefront.fc_more')), 'url' => '#', 'children' => $rest, 'row_class' => 'sf-rw__rest'];
            if ($rest !== [] && self::menuWidth($row, $data) <= $room) {
                return $row;
            }
        }

        return null;
    }

    /**
     * One menu for both screens: a link or a «Thêm» that only one of them has is hidden on the other, so each
     * link is there once, for the eye and for a screen reader.
     *
     * @param  list<array<string, mixed>>|null  $laptop
     * @param  list<array<string, mixed>>|null  $screen  never shorter than the laptop's
     * @return list<array<string, mixed>>|null
     */
    private static function menus(?array $laptop, ?array $screen): ?array
    {
        if ($laptop === null || $screen === null || $laptop === $screen) {
            return $screen;
        }
        $more = static fn (array $link): bool => ($link['row_class'] ?? null) === 'sf-rw__rest';
        $menu = [];
        foreach ($screen as $link) {
            if ($more($link)) {
                continue;
            }
            $menu[] = in_array($link, $laptop, true) ? $link : [...$link, 'row_class' => 'sf-rw__xl'];
        }
        foreach (array_filter($laptop, $more) as $link) {
            $menu[] = [...$link, 'row_class' => 'sf-rw__rest sf-rw__lg'];
        }
        foreach (array_filter($screen, $more) as $link) {
            $menu[] = [...$link, 'row_class' => 'sf-rw__rest sf-rw__xl'];
        }

        return $menu;
    }

    /**
     * @param  list<array<string, mixed>>  $links
     * @param  array<string, mixed>  $data  the menu item's (see nav())
     */
    private static function menuWidth(array $links, array $data): float
    {
        if (($data['rwHome'] ?? false) === true && $links !== []) {
            // the house is drawn without its name
            $links[0] = [...$links[0], 'label' => ''];
        }

        $letters = array_sum(array_map(static fn (array $link): int => mb_strlen(Cast::string($link['label'] ?? null)), $links));
        $arrows = count(array_filter($links, static fn (array $link): bool => ! empty($link['children']) && ($link['url'] ?? '#') !== '#'));

        return StorefrontChrome::menuWidth($links) + $letters * (self::LETTER[($data['rwLook'] ?? null) === 'caps' ? 'caps' : 'plain'] - self::CHAR) - self::ARROW * $arrows - self::LINK * count($links);
    }

    /**
     * @param  string  $place  header, phone (the phone row) or drawer
     * @return HeaderItem|null null = the website has nothing for it, or it is not drawn here
     */
    private function item(ChromeItem $item, string $place, string $bg, bool $dark, bool $end, ChromeRows $rows): ?array
    {
        $view = 'theme::partials.rows.items.'.$item->type->value;
        $data = match ($item->type) {
            ItemType::Nav => $this->nav($item),
            ItemType::Burger => [],
            ItemType::Search => $this->search === null ? null : ['href' => $this->search, 'place' => $end ? 'corner' : 'desk'],
            ItemType::SearchBox => $this->search === null ? null : ['rwAction' => $this->search, 'rwId' => 'sf-search-'.$place, 'rwSize' => $item->size ?? 'm'],
            ItemType::Categories => $this->products === null ? null : ['rwProducts' => $this->products, 'rwEnd' => $end],
            ItemType::TextSize => [],
            default => $this->view->item($item, $bg, $dark, false, $end),
        };
        if ($item->type === ItemType::Nav && $data === null) {
            $data = $this->withoutMenu($rows);
            $view = 'theme::partials.rows.items.nomenu';
        }
        if ($data === null) {
            return null;
        }

        $bar = false;
        switch ($item->type) {
            case ItemType::Search:
                $view = 'theme::partials.sf-search-button';
                break;
            case ItemType::Logo:
            case ItemType::Image:
                $data['rwLazy'] = false;
                break;
            case ItemType::Menu:
                // in the header a group of links always runs along the row
                $data['rwLook'] = 'row';
                if (($data['rwLinks'] ?? []) === []) {
                    return null;
                }
                break;
            case ItemType::Phone:
                $data['rwHeader'] = $place === 'header';
                $one = count(Cast::arr($data['rwPhones'] ?? null)) === 1;
                // the call is offered once: where the floating buttons or the bar at the foot of a phone have it, it steps aside
                $bar = $this->barCalls && ($one || $place === 'phone');
                if ($place === 'drawer' && $one && in_array('phone', $this->floating, true)) {
                    return null;
                }
                if ($place === 'phone' || ($place === 'drawer' && $one)) {
                    $view = 'theme::partials.rows.items.call';
                    $data['rwIcon'] = $place === 'phone';
                }
                break;
            case ItemType::Language:
                if ($place === 'drawer' && ($item->style ?? 'auto') === 'auto') {
                    $view = 'theme::partials.drawer-langs';
                }
                $data['rwSpot'] = $place === 'drawer' ? 'wide' : $place;
                break;
            case ItemType::TextSize:
                $view = $place === 'drawer' ? 'theme::partials.drawer-size' : $view;
                break;
            case ItemType::Social:
                if ($place === 'drawer' && in_array('zalo', $this->floating, true)) {
                    $data['rwSocials'] = array_values(array_filter(Cast::arr($data['rwSocials'] ?? null), static fn (mixed $page): bool => ! is_array($page) || $page['network'] !== 'zalo' || ! $page['phone']));
                    if ($data['rwSocials'] === []) {
                        return null;
                    }
                }
                break;
            default:
        }

        return ['view' => $view, 'dev' => $item->dev, 'bar' => $bar, 'data' => $data];
    }

    /**
     * What the phone menu holds under its links: the saved items, then the text size a website already offers
     * there, unless the header has it as an item.
     *
     * @return list<HeaderItem>
     */
    private function drawer(ChromeRows $rows): array
    {
        $items = [];
        foreach ($rows->drawer as $item) {
            $items[] = $this->item($item, 'drawer', 'light', false, false, $rows);
        }
        if ($this->textSize && $this->hasMenu && ! self::holds($rows->rows, ItemType::TextSize) && ! in_array(ItemType::TextSize, array_column($rows->drawer, 'type'), true)) {
            $items[] = ['view' => 'theme::partials.drawer-size', 'dev' => 'all', 'bar' => false, 'data' => []];
        }

        return array_values(array_filter($items));
    }

    /** @return array<string, mixed>|null the main menu; the home page as its first item, a house with its name for screen readers */
    private function nav(ChromeItem $item): ?array
    {
        $menu = array_values($this->menu);
        if ($menu === []) {
            return null;
        }
        if ($item->home) {
            $first = Cast::arr($menu[0]);
            $own = ($first['url'] ?? null) === $this->home && empty($first['children']);
            $menu = [
                ['label' => $own ? $first['label'] : Cast::string(__('storefront.home')), 'url' => $this->home, 'active' => $own && ! empty($first['active']), 'children' => [], 'icon' => 'home'],
                ...($own ? array_slice($menu, 1) : $menu),
            ];
        }

        return ['rwMenu' => $menu, 'rwLook' => $item->style ?? 'plain', 'rwHome' => $item->home];
    }

    /** @return array<string, mixed>|null a header without any menu keeps its call and its quote button, unless its rows have them */
    private function withoutMenu(ChromeRows $rows): ?array
    {
        $call = $this->hasMenu ? null : $this->call();
        $shown = $call === null || self::holds($rows->rows, ItemType::Phone) ? null : $call;
        $to = $this->hasMenu || self::holds($rows->rows, ItemType::Button) ? null : $this->quote ?? $call['href'] ?? null;

        return $shown === null && $to === null ? null : ['rwCall' => $shown, 'rwQuote' => $to];
    }

    /** @return array{number: string, href: string}|null the company's main number */
    private function call(): ?array
    {
        $phones = $this->view->item(self::made(ItemType::Phone, pick: 'main'), 'light', false, false, false)['rwPhones'] ?? null;
        $first = is_array($phones) ? Cast::arr($phones[0] ?? null) : [];

        return $first === [] ? null : ['number' => Cast::string($first['number'] ?? null), 'href' => Cast::string($first['href'] ?? null)];
    }

    /** @return array<string, mixed>|null where the notice leads; null = only words, also when its page is gone */
    private function opens(ChromeNotice $notice): ?array
    {
        $link = $notice->do === null ? null : $this->view->item(self::made(ItemType::Link, text: $notice->text, do: $notice->do), $notice->bg, false, false, false);

        return $link === null ? null : Cast::arr($link['rwTo'] ?? null);
    }

    /** @param  array<string, mixed>|null  $do */
    private static function made(ItemType $type, string $pick = '', ?string $text = null, ?array $do = null): ChromeItem
    {
        return new ChromeItem('', $type, 'all', null, null, $text, $do, null, $pick, [], [], false, false);
    }

    /**
     * Whether some screen shows an item of these kinds.
     *
     * @param  list<ChromeRow>  $rows
     */
    private static function holds(array $rows, ItemType ...$types): bool
    {
        foreach ($rows as $row) {
            foreach (array_merge(...$row->cells) as $item) {
                if (in_array($item->type, $types, true) && RowsNeeds::shown($row, $item)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * About how wide an item is on one line, worked out from its words: it decides from which screen the
     * menu is shown and the middle cell stands in the true middle. Never exact, so a row still wraps.
     *
     * @param  HeaderItem  $one
     */
    private function width(ChromeItem $item, array $one): float
    {
        $data = $one['data'];
        $words = static fn (mixed $text): float => self::CHAR * mb_strlen(Cast::string($text));

        return match ($item->type) {
            ItemType::Logo => $this->logoWidth($item, $data),
            // without a menu: the call and the button that stand there
            ItemType::Nav => isset($data['rwMenu']) ? self::menuWidth(array_map(Cast::arr(...), array_values(Cast::arr($data['rwMenu']))), $data) : 280.0,
            ItemType::Search => 44.0,
            ItemType::Burger => 52.0,
            ItemType::SearchBox => (float) self::BOX_WIDTHS[$item->size ?? 'm'],
            ItemType::TextSize => 150.0,
            ItemType::Categories => 180.0,
            ItemType::Cart, ItemType::App => 0.0,
            ItemType::Button => $words($item->text) + self::BUTTON + ($item->icon === null ? 0 : self::ICON),
            ItemType::Language => match (true) {
                count(Cast::arr($data['languages'] ?? null)) > Arrangement::LANGUAGES_IN_ROW || $item->style === 'list' => 130.0,
                default => 38.0 * count(Cast::arr($data['languages'] ?? null)),
            },
            ItemType::Social => array_sum(array_map(static fn (mixed $page): float => $item->style === 'name' ? 14 + $words(Cast::arr($page)['label'] ?? null) : 40.0, Cast::arr($data['rwSocials'] ?? null))),
            ItemType::Phone => array_sum(array_map(
                static fn (mixed $phone): float => self::ICON + $words(Cast::arr($phone)['number'] ?? null) + ($item->style === 'two' ? 0 : $words(Cast::arr($phone)['label'] ?? null)),
                array_slice(Cast::arr($data['rwPhones'] ?? null), 0, Arrangement::HEADER_PHONES),
            )),
            ItemType::Menu => array_sum(array_map(static fn (mixed $link): float => 16 + $words(Cast::arr($link)['label'] ?? null), Cast::arr($data['rwLinks'] ?? null))),
            ItemType::Image => array_sum(array_map(static function (mixed $picture) use ($item): float {
                $picture = Cast::arr($picture);
                $height = self::PICTURE_HEIGHTS[$item->size ?? 'm'];

                return 16 + (is_int($picture['width'] ?? null) && is_int($picture['height'] ?? null) ? $height * $picture['width'] / $picture['height'] : $height * 2.5);
            }, Cast::arr($data['rwPictures'] ?? null))),
            default => self::ICON + $words($data['rwText'] ?? null),
        };
    }

    /** @param  array<string, mixed>  $data */
    private function logoWidth(ChromeItem $item, array $data): float
    {
        $brand = Cast::arr($data['rwBrand'] ?? null);
        $logo = RowItems::logo($brand, ($data['rwDark'] ?? false) === true);
        $size = $item->size ?? 'm';
        if ($logo === null) {
            return 1.5 * self::CHAR * mb_strlen(Cast::string($brand['name'] ?? null));
        }

        return ($logo['plate'] === null ? 0 : 20) + self::LOGO_HEIGHTS[$size] * max(1, (int) $logo['width']) / max(1, (int) $logo['height']);
    }
}
