<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Chrome\Printing\Arrangement;
use App\Modules\Theme\Chrome\Printing\RowItems;
use App\Modules\Theme\Chrome\Printing\RowTones;
use App\Modules\Theme\Chrome\Rows\ChromeDraft;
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
 * Whatever was saved, a visitor keeps what a header without rows gives: a button that opens the phone menu,
 * a logo on a phone, a way to call and the text size. What is missing is added as it is printed.
 *
 * @phpstan-type HeaderItem array{view: string, dev: string, bar: bool, data: array<string, mixed>, mark?: string}
 * @phpstan-type HeaderCell array{at: string, items: list<HeaderItem>, mark?: string}
 * @phpstan-type HeaderRow array{style: string, height: string, dev: string, main: bool, sticky: bool, bar: bool, middle: string, cells: list<HeaderCell>, mark?: string}
 * @phpstan-type HeaderGroup array{label: string, url: string, active: bool, value: string|null}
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

    /** The button that opens the codes of the apps. */
    private const int ICON_BUTTON = 44;

    private const array LOGO_HEIGHTS = ['s' => 36, 'm' => 48, 'l' => 64];

    private const array PICTURE_HEIGHTS = ['s' => 32, 'm' => 48, 'l' => 64];

    private const array BOX_WIDTHS = ['s' => 240, 'm' => 352, 'l' => 480];

    /** The same with the choice of a product group before the field (.sf-rw__sbox--cat). */
    private const array GROUP_BOX_WIDTHS = ['s' => 448, 'm' => 480, 'l' => 608];

    /**
     * @param  array<string, string>  $roles  the website's colours (ThemeResolver::cssVariables)
     * @param  array<array-key, mixed>  $menu  the main menu
     * @param  bool  $hasMenu  the main or the phone menu has links
     * @param  string  $home  the address of the home page
     * @param  string|null  $search  the search page; null = the website's search is off
     * @param  array{url: string, items: list<HeaderGroup>, below: list<HeaderGroup>}|null  $products  the product list and its groups (DrawerProducts::groups)
     * @param  string|null  $quote  the contact page for the button of a header without a menu
     * @param  list<string>  $floating  what the floating contact buttons already offer
     * @param  bool  $barCalls  the bar at the foot of a phone carries the call
     * @param  bool  $textSize  the website offers the text size on phones
     * @param  bool  $atHome  the page is the home page
     * @param  bool  $marked  each row, cell and item names its place (RowMark): the admin's preview of a draft, never a visitor's page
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
        private bool $atHome = false,
        private bool $marked = false,
    ) {}

    /**
     * `wide`: the menu needs a screen of 1280px, and the phone row stays up to there; `narrow`: it has no room
     * there either, or no row shows the logo or the menu, and the phone row stays at every width. `over`: the last
     * printed row and the phone row as they are drawn over the page's first picture (null = that row is not to lie there). `drawerLanguages`:
     * the phone menu lists the languages the way it does on a website without rows. `size`: the text size is offered
     * somewhere, so a page opens in the one the visitor chose.
     *
     * @return array{notice: array{style: string, text: string, to: array<string, mixed>|null, mark?: string}|null, rows: list<HeaderRow>, phone: HeaderRow|null, drawer: list<HeaderItem>, drawerLanguages: bool, wide: bool, narrow: bool, over: HeaderLook|null, sticky: bool, opens: bool, panel: bool, size: bool}
     */
    public function print(ChromeRows $rows, ?ChromeNotice $notice): array
    {
        $drawer = array_values(array_filter(array_map(fn (ChromeItem $item): ?array => $this->markedItem($item, ChromeDraft::DRAWER, 0, $this->item($item, 'drawer', 'light', false, false, $rows)), $rows->drawer)));
        $opens = $this->hasMenu || $drawer !== [];
        $phoneRow = $this->phoneRow($rows, $opens);
        $desktop = $this->desktop($rows);
        if ($this->textSize && ! in_array(ItemType::TextSize, array_column([...self::on('phone', [...$rows->rows, ...array_filter([$phoneRow])]), ...$rows->drawer], 'type'), true)) {
            $size = self::made(ItemType::TextSize);
            if ($opens) {
                $drawer[] = $this->item($size, 'drawer', 'light', false, false, $rows);
            } else {
                // without a phone menu: a line of its own above the others, as in a header without rows
                array_unshift($desktop, new ChromeRow('', 'soft', 's', 'phone', false, false, '', '', [[], [], [$size]]));
            }
        }
        if ($opens && ! $this->callsOnPhone($rows, $phoneRow)) {
            $drawer[] = $this->item(self::made(ItemType::Phone, pick: 'main'), 'drawer', 'light', false, false, $rows);
        }
        $drawer = array_values(array_filter($drawer));
        $printed = [];
        $over = $last = null;
        $from = 'lg';
        $leads = false;
        foreach ($desktop as $row) {
            [$one, $fits, $has] = $this->row($row, 'header', $rows, $opens);
            $leads = $leads || $has;
            if ($one !== null) {
                $printed[] = $one;
                $last = $row;
                $from = ! $one['main'] || $fits === 'lg' || $from === null ? $from : $fits;
            }
        }
        if ($last !== null && $last->over) {
            // a logo may be wider over the picture (on a plate): the menu changes at one width on every page
            [$over, $fits] = $this->row(self::overPicture($last), 'header', $rows, $opens);
            $from = $over === null || ! $over['main'] || $fits === 'lg' || $from === null ? $from : $fits;
        }
        $phone = $phoneRow === null ? null : $this->row($phoneRow, 'phone', $rows, $opens)[0];
        if ($over !== null) {
            $over = ['row' => $over, 'phone' => $phoneRow === null || $phone === null ? null : $this->row(self::overPicture($phoneRow), 'phone', $rows, $opens)[0]];
        }
        $all = [...$printed, ...($phone === null ? [] : [$phone])];
        $views = array_column([...array_merge(...array_column(array_merge(...array_column($all, 'cells')), 'items')), ...$drawer], 'view');

        return [
            'notice' => $notice === null ? null : ['style' => RowTones::style($notice->bg, $this->roles), 'text' => $notice->text, 'to' => $this->opens($notice), ...RowMark::of($this->marked, RowMark::NOTICE)],
            'rows' => $printed,
            'phone' => $phone,
            'drawer' => $drawer,
            'drawerLanguages' => in_array('theme::partials.drawer-langs', array_column($drawer, 'view'), true),
            'wide' => $from !== 'lg',
            'narrow' => $phone !== null && ($from === null || ! $leads),
            'over' => $over,
            'sticky' => in_array(true, array_column($all, 'sticky'), true),
            'opens' => $opens,
            'panel' => $this->search !== null && in_array('theme::partials.sf-search-button', $views, true),
            'size' => array_intersect($views, ['theme::partials.rows.items.size', 'theme::partials.drawer-size']) !== [],
        ];
    }

    /**
     * @param  HeaderItem|null  $printed
     * @return HeaderItem|null
     */
    private function markedItem(ChromeItem $item, string $row, int $cell, ?array $printed): ?array
    {
        return $printed === null ? null : [...$printed, ...RowMark::of($this->marked, $row, $cell, $item->id)];
    }

    /** The same row in the colours it has over a picture. */
    private static function overPicture(ChromeRow $row): ChromeRow
    {
        return new ChromeRow($row->id, 'over', $row->height, $row->dev, $row->sticky, true, $row->columns, $row->titles, $row->cells);
    }

    /** @param  list<list<ChromeItem>>  $cells */
    private static function withCells(ChromeRow $row, array $cells): ChromeRow
    {
        return new ChromeRow($row->id, $row->bg, $row->height, $row->dev, $row->sticky, $row->over, $row->columns, $row->titles, $cells);
    }

    /**
     * The phone row with what a phone cannot do without: the logo where it would be empty, the menu button on
     * the left wherever there is a phone menu, and the call on the right where there is none and nothing else calls.
     */
    private function phoneRow(ChromeRows $rows, bool $opens): ?ChromeRow
    {
        $row = $rows->phoneRow;
        if ($row === null) {
            return null;
        }
        [$left, $middle, $right] = array_pad($row->cells, 3, []);
        if ($this->row($row, 'phone', $rows, $opens)[0] === null) {
            $middle = [self::made(ItemType::Logo)];
        }
        if ($opens && ! in_array(ItemType::Burger, array_column(self::on('phone', [$row]), 'type'), true)) {
            array_unshift($left, self::made(ItemType::Burger));
        }
        if (! $opens && ! $this->callsOnPhone($rows, $row)) {
            $right[] = self::made(ItemType::Phone, pick: 'main');
        }

        return self::withCells($row, [$left, $middle, $right]);
    }

    /**
     * The saved rows. On a website without any menu the call and the quote button stand where the menu would;
     * with no place kept for a menu they stand at the end of the row with the logo.
     *
     * @return list<ChromeRow>
     */
    private function desktop(ChromeRows $rows): array
    {
        $items = self::on('desk', $rows->rows);
        $out = $rows->rows;
        if ($this->hasMenu || in_array(ItemType::Nav, array_column($items, 'type'), true) || $this->calls($items)) {
            return $out;
        }
        foreach ($out as $at => $row) {
            if (in_array(ItemType::Logo, array_column(self::on('desk', [$row]), 'type'), true)) {
                [$left, $middle, $right] = array_pad($row->cells, 3, []);
                $out[$at] = self::withCells($row, [$left, $middle, [...$right, self::made(ItemType::Nav)]]);
                break;
            }
        }

        return $out;
    }

    /** Whether a phone has a way to call: the floating buttons, an item of a row it shows, or one of its menu. */
    private function callsOnPhone(ChromeRows $rows, ?ChromeRow $phoneRow): bool
    {
        return in_array('phone', $this->floating, true)
            || $this->calls([...self::on('phone', [...$rows->rows, ...array_filter([$phoneRow])]), ...$rows->drawer]);
    }

    /**
     * Whether one of these items calls the company: its numbers, or a button or link that dials.
     *
     * @param  list<ChromeItem>  $items
     */
    private function calls(array $items): bool
    {
        foreach ($items as $item) {
            $data = in_array($item->type, [ItemType::Phone, ItemType::Button, ItemType::Link], true) ? $this->view->item($item, 'light', false, false, false) : null;
            if ($data !== null && ($item->type === ItemType::Phone || str_starts_with(Cast::string(Cast::arr($data['rwTo'] ?? null)['href'] ?? null), 'tel:'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The items a computer (`desk`) or a phone shows.
     *
     * @param  list<ChromeRow>  $rows
     * @return list<ChromeItem>
     */
    private static function on(string $device, array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            foreach (in_array($row->dev, ['all', $device], true) ? array_merge(...$row->cells) : [] as $item) {
                if (in_array($item->dev, ['all', $device], true)) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /** @return array{0: HeaderRow|null, 1: 'lg'|'xl'|null, 2: bool} the row, the screen from which it stands on one line (null = none), and whether the logo, the menu or what stands for it is in it */
    private function row(ChromeRow $row, string $place, ChromeRows $rows, bool $opens): array
    {
        $dark = RowTones::for($row->bg, $this->roles)['dark'];
        $main = $place === 'header' && self::holds([$row], ItemType::Logo, ItemType::Nav);
        $cells = [];
        $widths = [0.0, 0.0, 0.0];
        $logo = $leads = false;
        $nav = null;
        foreach ($row->cells as $index => $stored) {
            $items = [];
            foreach ($stored as $item) {
                // an item no screen shows is left out: a row with the logo or the menu is for computers only
                if (! RowsNeeds::shown($row, $item) || ($item->type === ItemType::Burger && ! $opens)) {
                    continue;
                }
                $one = $this->markedItem($item, $row->id, $index, $this->item($item, $place, $row->bg, $dark, $index === 2, $rows));
                if ($one === null) {
                    continue;
                }
                $leads = $leads || $item->type === ItemType::Logo || $item->type === ItemType::Nav;
                $logo = $logo || ($index === 1 && $item->type === ItemType::Logo);
                $cuts = $nav === null && isset($one['data']['rwMenu']);
                if ($cuts) {
                    $nav = ['cell' => $index, 'at' => count($cells), 'item' => count($items), 'data' => $one['data']];
                }
                $widths[$index] += ($cuts ? 0 : $this->width($item, $one)) + ($items === [] ? 0 : self::ITEM_GAP);
                $items[] = [...$one, 'dev' => $main || $place === 'phone' ? 'all' : $item->dev];
            }
            if ($items !== []) {
                $cells[] = ['at' => self::SIDES[$index] ?? 'r', 'items' => $items, ...RowMark::of($this->marked, $row->id, $index)];
            }
        }
        if ($cells === []) {
            return [null, 'lg', false];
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
                if ($cut[$screen] === null && $screen === 'xl') {
                    // the phone menu lists no large panel: a wide screen keeps the panels' links, on a second line if need be
                    $cut[$screen] = self::onlyPanels($data);
                }
                $fits[$screen] = $cut[$screen] !== null;
                $wide[$screen][$index] += $cut[$screen] === null ? 0 : self::menuWidth($cut[$screen], $data);
            }
            $data['rwMenu'] = self::menus($cut['lg'], $cut['xl'] ?? $cut['lg']) ?? $data['rwMenu'];
            $items = $cells[$at]['items'];
            array_splice($items, $place, 1, [[...$items[$place], 'data' => $data]]);
            array_splice($cells, $at, 1, [[...$cells[$at], 'items' => $items]]);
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
            ...RowMark::of($this->marked, $row->id),
        ], $fits['lg'] ? 'lg' : ($fits['xl'] || $nav === null ? 'xl' : null), $leads];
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
        $links = self::links($data);
        if (self::menuWidth($links, $data) <= $room) {
            return $links;
        }
        for ($keep = count($links) - 1; $keep >= self::house($data); $keep--) {
            [$row, $rest] = self::split($links, $keep);
            if (count($row) < self::LINKS) {
                break;
            }
            if ($rest !== [] && self::menuWidth($cut = [...$row, self::more($rest)], $data) <= $room) {
                return $cut;
            }
        }

        return null;
    }

    /**
     * A menu with no room for its first links, when some of them only open a large panel: those, with all
     * others under «Thêm»; null = the menu has no such link.
     *
     * @param  array<string, mixed>  $data  the menu item's (see nav())
     * @return list<array<string, mixed>>|null
     */
    private static function onlyPanels(array $data): ?array
    {
        $links = self::links($data);
        if (! array_any($links, self::opensPanelAlone(...))) {
            return null;
        }
        [$row, $rest] = self::split($links, self::house($data));

        return $rest === [] ? $row : [...$row, self::more($rest)];
    }

    /**
     * How many links stay in the row whatever happens: the house, drawn without its words, is always its first.
     *
     * @param  array<string, mixed>  $data  the menu item's (see nav())
     */
    private static function house(array $data): int
    {
        return ($data['rwHome'] ?? false) === true ? 1 : 0;
    }

    /**
     * Whether a computer shows nothing of this link but its large panel: it has no page, and no link below it that leads anywhere there.
     *
     * @param  array<string, mixed>  $link
     */
    private static function opensPanelAlone(array $link): bool
    {
        return ($link['url'] ?? '#') === '#' && ! self::leadsBelow($link);
    }

    /**
     * The links of the menu a computer shows.
     *
     * @param  array<string, mixed>  $data  the menu item's (see nav())
     * @return list<array<string, mixed>>
     */
    private static function links(array $data): array
    {
        $links = [];
        foreach (Cast::arr($data['rwMenu'] ?? null) as $link) {
            $link = Cast::arr($link);
            if (self::leads($link)) {
                $links[] = $link;
            }
        }

        return $links;
    }

    /**
     * Whether a computer shows something behind this link: a page, a large panel, or a link below it that does.
     *
     * @param  array<string, mixed>  $link
     */
    private static function leads(array $link): bool
    {
        return ($link['device'] ?? 'all') !== 'phone'
            && (($link['url'] ?? '#') !== '#' || ! empty($link['panel']) || self::leadsBelow($link));
    }

    /** @param  array<string, mixed>  $link */
    private static function leadsBelow(array $link): bool
    {
        return array_any(Cast::arr($link['children'] ?? null), static fn (mixed $below): bool => self::leads(Cast::arr($below)));
    }

    /**
     * The first links and every one that is nothing but its large panel; then those for the list under «Thêm».
     *
     * @param  list<array<string, mixed>>  $links
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function split(array $links, int $keep): array
    {
        $row = $rest = [];
        foreach ($links as $at => $link) {
            if ($at < $keep || self::opensPanelAlone($link)) {
                $row[] = $link;
            } else {
                // in the list a heading without a page is words, never a link that leads nowhere
                $rest[] = ($link['url'] ?? '#') === '#' ? [...$link, 'heading' => true] : $link;
            }
        }

        return [$row, $rest];
    }

    /**
     * @param  list<array<string, mixed>>  $rest
     * @return array<string, mixed>
     */
    private static function more(array $rest): array
    {
        return ['label' => Cast::string(__('storefront.fc_more')), 'url' => '#', 'children' => $rest, 'row_class' => 'sf-rw__rest'];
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
            // each link of the laptop's row counts once: a menu may hold the same link twice
            $at = array_search($link, $laptop, true);
            if ($at === false) {
                $link['row_class'] = 'sf-rw__xl';
            } else {
                unset($laptop[$at]);
            }
            $menu[] = $link;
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

        // a link that only opens a large panel is as wide as one with a list
        $links = array_map(static fn (array $link): array => empty($link['children']) && ! empty($link['panel']) ? [...$link, 'children' => [true]] : $link, $links);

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
            ItemType::SearchBox => $this->search === null ? null : ['rwAction' => $this->search, 'rwId' => 'sf-search-'.$place, 'rwSize' => $item->size ?? 'm', 'rwGroups' => $place === 'drawer' ? null : $this->searchGroups($item)],
            ItemType::Categories => $this->products === null ? null : ['rwProducts' => $this->products, 'rwEnd' => $end],
            ItemType::TextSize => [],
            ItemType::Phone => $this->phones($item, $place, $bg, $dark, $end),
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
                // only the main number is what the floating buttons and the bar offer
                $one = array_column(Cast::arr($data['rwPhones'] ?? null), 'key') === ['main'];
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
            case ItemType::App:
                // an app stands in no other place of a header: its links alone, the codes behind a button
                $data['rwHeader'] = true;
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
     * The one call of the phone row and the phone menu is the main number; only a menu asked for every number
     * lists them. A website without a main number has the numbers the item picks, the first alone in the phone row.
     *
     * @return array<string, mixed>|null
     */
    private function phones(ChromeItem $item, string $place, string $bg, bool $dark, bool $end): ?array
    {
        if ($place === 'phone' || ($place === 'drawer' && $item->pick !== 'all')) {
            $main = $this->view->item(self::made(ItemType::Phone, pick: 'main'), $bg, $dark, false, $end);
            if ($main !== null) {
                return $main;
            }
        }
        $data = $this->view->item($item, $bg, $dark, false, $end);
        if ($data !== null && $place === 'phone') {
            $data['rwPhones'] = array_slice(Cast::arr($data['rwPhones']), 0, 1);
        }

        return $data;
    }

    /**
     * The product groups a search box lets a visitor choose: those with a page in the page's language, and the
     * ones further down for a search already kept to one of them. The phone menu is too narrow for the choice.
     *
     * @return array{items: list<HeaderGroup>, below: list<HeaderGroup>}|null null = no choice
     */
    private function searchGroups(ChromeItem $item): ?array
    {
        if (! $item->byCategory || $this->products === null) {
            return null;
        }
        $items = self::named($this->products['items']);

        return $items === [] ? null : ['items' => $items, 'below' => self::named($this->products['below'])];
    }

    /**
     * @param  list<HeaderGroup>  $groups
     * @return list<HeaderGroup>
     */
    private static function named(array $groups): array
    {
        return array_values(array_filter($groups, static fn (array $group): bool => $group['value'] !== null));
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
                ['label' => $own ? $first['label'] : Cast::string(__('storefront.home')), 'url' => $this->home, 'active' => $this->atHome, 'children' => [], 'icon' => 'home'],
                ...($own ? array_slice($menu, 1) : $menu),
            ];
        }

        $data = ['rwMenu' => $menu, 'rwLook' => $item->style ?? 'plain', 'rwHome' => $item->home];

        // every link may be one only phones show: a computer then has no menu to draw
        return self::links($data) === [] ? null : $data;
    }

    /** @return array<string, mixed>|null a header without any menu keeps its call and its quote button, unless its rows have them */
    private function withoutMenu(ChromeRows $rows): ?array
    {
        $call = $this->hasMenu ? null : $this->call();
        $desk = self::on('desk', $rows->rows);
        $shown = $call === null || $this->calls(array_values(array_filter($desk, static fn (ChromeItem $item): bool => $item->type === ItemType::Phone))) ? null : $call;
        $button = array_filter($desk, fn (ChromeItem $item): bool => $item->type === ItemType::Button && $this->view->item($item, 'light', false, false, false) !== null);
        $to = $this->hasMenu || $button !== [] ? null : $this->quote ?? $call['href'] ?? null;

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
            ItemType::SearchBox => (float) (($data['rwGroups'] ?? null) === null ? self::BOX_WIDTHS : self::GROUP_BOX_WIDTHS)[$item->size ?? 'm'],
            ItemType::TextSize => 150.0,
            ItemType::Categories => 180.0,
            ItemType::Cart => 0.0,
            ItemType::App => $this->appsWidth(array_values(Cast::arr($data['rwApps'] ?? null))),
            ItemType::Button => $words($item->text) + self::BUTTON + ($item->icon === null ? 0 : self::ICON),
            ItemType::Language => match (true) {
                count(Cast::arr($data['languages'] ?? null)) > Arrangement::LANGUAGES_IN_ROW || $item->style === 'list' => 130.0,
                default => 38.0 * count(Cast::arr($data['languages'] ?? null)),
            },
            ItemType::Social => array_sum(array_map(static fn (mixed $page): float => $item->style === 'name' ? 14 + $words(Cast::arr($page)['label'] ?? null) : 40.0, Cast::arr($data['rwSocials'] ?? null))),
            ItemType::Phone => $this->phonesWidth(array_values(Cast::arr($data['rwPhones'] ?? null)), $item->style ?? 'auto'),
            ItemType::Menu => array_sum(array_map(static fn (mixed $link): float => 16 + $words(Cast::arr($link)['label'] ?? null), Cast::arr($data['rwLinks'] ?? null))),
            ItemType::Image => array_sum(array_map(static function (mixed $picture) use ($item): float {
                $picture = Cast::arr($picture);
                $height = self::PICTURE_HEIGHTS[$item->size ?? 'm'];

                return 16 + (is_int($picture['width'] ?? null) && is_int($picture['height'] ?? null) ? $height * $picture['width'] / $picture['height'] : $height * 2.5);
            }, Cast::arr($data['rwPictures'] ?? null))),
            default => self::ICON + $words($data['rwText'] ?? null),
        };
    }

    /**
     * Each store's link in the row and the button that opens their codes.
     *
     * @param  list<mixed>  $apps
     */
    private function appsWidth(array $apps): float
    {
        $links = array_sum(array_map(static fn (mixed $app): float => self::ICON + self::CHAR * mb_strlen(Cast::string(Cast::arr($app)['name'] ?? null)), $apps));

        return $links + self::ITEM_GAP * count($apps) + self::ICON_BUTTON;
    }

    /**
     * The numbers a header row shows, as Arrangement lays them out: a name above its number is as wide as the
     * longer of the two; the button that opens the rest stands beside them.
     *
     * @param  list<mixed>  $phones
     */
    private function phonesWidth(array $phones, string $look): float
    {
        $words = static fn (mixed $text): float => self::CHAR * mb_strlen(Cast::string($text));
        $set = Arrangement::phones(count($phones), true, array_filter(array_column($phones, 'label')) !== [], $look);
        // a number on a button has its padding and border round it; «+n» has the arrow of its list where a number has its icon
        $around = $set['look'] === 'btn' ? self::BUTTON : self::ICON;
        $width = 0.0;
        foreach (array_slice($phones, 0, $set['shown']) as $phone) {
            $phone = Cast::arr($phone);
            // beside its number a name ends in a colon and a space
            $label = $words(($phone['label'] ?? null) === null || $set['look'] === 'two' ? ($phone['label'] ?? null) : Cast::string($phone['label']).': ');
            $number = $words($phone['number'] ?? null);
            $width += $around + ($set['look'] === 'two' ? max($label, $number) : $label + $number);
        }
        $rest = count($phones) - $set['shown'];
        if ($rest < 1) {
            return $width;
        }
        $more = $words(__('storefront.phones_more', ['count' => $rest]));

        return $width + self::ITEM_GAP + $around + match ($set['look']) {
            'btn' => self::ICON + $more,
            'two' => max($words(__('storefront.phones_other')), $more),
            default => $more,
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
