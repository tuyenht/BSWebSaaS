<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Shared\Support\SafeLink;

/**
 * Resolves the "display" group of a list block (SectionProps::LIST_DISPLAY) into what the view
 * draws: grid or slider, columns, the phone's behaviour, the rotation interval, the arrows and the
 * "view all" button. Pure: no query, no request state.
 *
 * A block saved before the group existed has no `layout` key; it gets null here and renders exactly
 * as it always did. A stored value that is not in its list reads as `auto`.
 */
final class ListDisplay
{
    /** The most items a slider draws, whatever the block's limit. */
    public const int SLIDER_MAX = 24;

    /** The most items a list block may ask for (when saving and when drawing). */
    public const int LIMIT_MAX = 50;

    /** The fewest items a list block may ask for. */
    public const int LIMIT_MIN = 1;

    /** Logos in view at once on a phone's partner slider (sf-rail.css): from one more on, it slides. */
    public const int PHONE_LOGOS = 2;

    /** The shortest rotation, in seconds. */
    public const int MIN_SECONDS = 3;

    /**
     * What `auto` means for each kind of list: columns across on a wide screen (a grid may take another
     * number when this one leaves one card alone in the last row: gridColumns()); `fit` = the most
     * items a grid holds before `auto` turns it into a slider (the product kinds hold two rows
     * instead: see plan()); `seconds` = rotation of a slider;
     * `arrows` = the arrows' own default; `advance` = what `auto` moves by (a whole view unless the
     * kind says `item`: a strip of logos changing all at once is hard on the eye).
     */
    public const array AUTO = [
        'product-overlay' => ['columns' => 3, 'seconds' => 5, 'arrows' => 'auto'],
        'product' => ['columns' => 4, 'seconds' => 5, 'arrows' => 'auto'],
        'icon' => ['columns' => 4, 'fit' => PHP_INT_MAX, 'seconds' => 5, 'arrows' => 'auto'],
        'project' => ['columns' => 4, 'fit' => 4, 'seconds' => 5, 'arrows' => 'always'],
        'news' => ['columns' => 3, 'fit' => PHP_INT_MAX, 'seconds' => 5, 'arrows' => 'auto'],
        'partners' => ['columns' => 6, 'fit' => 6, 'seconds' => 3, 'arrows' => 'always', 'advance' => 'item'],
        'testimonial' => ['columns' => 3, 'fit' => 3, 'seconds' => 8, 'arrows' => 'auto'],
        'team' => ['columns' => 4, 'fit' => PHP_INT_MAX, 'seconds' => 5, 'arrows' => 'auto'],
        'branches' => ['columns' => 3, 'fit' => PHP_INT_MAX, 'seconds' => 5, 'arrows' => 'auto'],
    ];

    /** The card looks of an article list and the kind of list each is; its other looks have no rail. */
    public const array ENTRY_KINDS = ['icon-cards' => 'icon', 'project-cards' => 'project', 'news-cards' => 'news'];

    /** The looks that are only a number of columns: read while the block has no group, `columns` after. */
    public const array COLUMN_LOOKS = [
        'team' => ['grid-3' => '3', 'grid-4' => '4'],
        'testimonial' => ['grid-2' => '2', 'grid-3' => '3'],
    ];

    /**
     * The `sizes` of a card photo in a list drawn from a plan(): what the rail's CSS gives each card
     * (`.sf-rail__list`: 1.5rem gap, `columns` across from 1024px, two across from 640px, and on a phone
     * the swipe row shows 1.25 cards, `two` shows two, `one` one, `slider` three; the page container is
     * 80rem with 2rem side padding, 1.5rem from 640px, 1rem on a phone). From 1024px the answer follows
     * the window rather than the container, so a block set to the full width is not given a small file.
     *
     * @param  array{columns: int, mobile: string}  $plan
     */
    public static function cardSizes(array $plan): string
    {
        $columns = max(1, $plan['columns']);
        $gaps = 1.5 * ($columns - 1);
        $rem = static fn (float $n): string => rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
        $desktop = $columns === 1 ? 'calc(100vw - 4rem)' : sprintf('calc((100vw - %srem) / %d)', $rem(4 + $gaps), $columns);
        $phone = match ($plan['mobile']) {
            'one' => 'calc(100vw - 2rem)',
            'two' => 'calc((100vw - 3rem) / 2)',
            'slider' => 'calc((100vw - 4rem) / 3)',
            default => 'calc((100vw - 2.25rem) / 1.25)',
        };

        // No cap for a wide screen: a block set to the full width (.sf-s--w-full) grows with the window.
        return sprintf('(min-width:1024px) %s, (min-width:640px) calc((100vw - 4.5rem) / 2), %s', $desktop, $phone);
    }

    /**
     * Whether the block carries the group at all (a block saved before it did not).
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function applies(array $props): bool
    {
        return array_key_exists('layout', $props);
    }

    /**
     * The kind of list (AUTO) a block draws with these props, or null when it draws none with a rail.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function kind(string $type, array $props): ?string
    {
        return match ($type) {
            'partners', 'testimonial', 'team', 'branches' => $type,
            'product_grid' => SectionProps::choice($props, 'variant', SectionProps::PRODUCT_GRID_VARIANTS) === 'overlay' ? 'product-overlay' : 'product',
            'entry_grid' => self::ENTRY_KINDS[SectionProps::choice($props, 'variant', SectionProps::ENTRY_GRID_VARIANTS)] ?? null,
            'features' => SectionProps::choice($props, 'variant', SectionProps::FEATURES_VARIANTS) === 'icon-cards' ? 'icon' : null,
            default => null,
        };
    }

    /**
     * The parts a news card draws: each as saved, or, for a block that says nothing, both in a list saved
     * before the group and neither in one that has it.
     *
     * @param  array<array-key, mixed>  $props
     * @return array{show_category: bool, show_excerpt: bool}
     */
    public static function newsCard(array $props): array
    {
        $silent = ! self::applies($props);

        return [
            'show_category' => is_bool($props['show_category'] ?? null) ? $props['show_category'] : $silent,
            'show_excerpt' => is_bool($props['show_excerpt'] ?? null) ? $props['show_excerpt'] : $silent,
        ];
    }

    /**
     * «Hiện trên mỗi thẻ»: for each look of a list block, the parts of a card it can tick, in the panel's
     * order, each with what the page draws for a block that does not say. A look that is not here (the job
     * list, the alternating rows) has none.
     */
    private const array CARD_PARTS = [
        'product_grid' => [
            'grid' => ['show_image' => true, 'show_price' => true, 'show_compare' => true, 'show_badge' => false, 'show_stock' => true],
            // the photo is the card itself
            'overlay' => ['show_price' => true, 'show_compare' => true, 'show_badge' => false, 'show_stock' => true],
        ],
        'entry_grid' => [
            'list' => ['show_image' => true, 'show_category' => true, 'show_excerpt' => true],
            // an icon, not a photo
            'icon-cards' => ['show_excerpt' => true, 'show_more' => true],
            'project-cards' => ['show_image' => true, 'show_excerpt' => true, 'show_more' => false],
            'news-cards' => ['show_image' => true, 'show_category' => true, 'show_date' => true, 'show_excerpt' => true, 'show_more' => true],
        ],
    ];

    /**
     * The parts a card of this block draws: each as saved, else as the page draws a block that says
     * nothing (for a news card's category and excerpt, newsCard() says). A part only narrows what the card
     * holds: what the website hides for every product stays hidden whatever is saved.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<string, bool>
     */
    public static function cardParts(string $type, array $props): array
    {
        $variants = match ($type) {
            'product_grid' => SectionProps::PRODUCT_GRID_VARIANTS,
            'entry_grid' => SectionProps::ENTRY_GRID_VARIANTS,
            default => null,
        };
        if ($variants === null) {
            return [];
        }
        $variant = SectionProps::choice($props, 'variant', $variants);
        $parts = self::CARD_PARTS[$type][$variant] ?? [];
        foreach ($parts as $part => $drawn) {
            $parts[$part] = is_bool($props[$part] ?? null) ? $props[$part] : $drawn;
        }
        if (! ($parts['show_price'] ?? true)) {
            unset($parts['show_compare']); // the earlier price stands beside the price or not at all
        }

        return $variant === 'news-cards' ? array_replace($parts, self::newsCard($props)) : $parts;
    }

    /**
     * The settings of the group that change something on the page with these props (whether the block's
     * schema has them or not). Those of a row that scrolls count wherever the row does: on a wide screen,
     * or only on a tablet or a phone. How many items are drawn is the most the block may draw.
     *
     * @param  array<array-key, mixed>  $props
     * @param  bool  $tabs  whether the page draws the block's tabs (asked for, and enough sub-categories have posts)
     * @return list<string>
     */
    public static function settings(string $type, array $props, bool $tabs = false): array
    {
        $kind = self::kind($type, $props);
        // the button is drawn only with its words and a link
        $button = SectionProps::text($props, 'view_all_label') !== '' && self::hasViewAllLink($props) ? ['view_all'] : [];
        if ($kind === null) {
            // the alternating rows are always one column of rows: only the button counts
            return $type === 'entry_grid' && ($props['variant'] ?? null) === 'zigzag' ? $button : [];
        }
        // every tab is a grid, whatever the layout says
        if ($tabs && self::applies($props)) {
            $props = ['layout' => 'grid'] + $props;
        }

        $count = self::most($type, $props);
        $own = match (true) {
            $tabs => ['columns', 'mobile'],
            // a list of logos saved before the group wraps freely: only another layout changes it
            $kind === 'partners' && ! self::applies($props) => ['layout'],
            default => ['layout', 'columns', 'mobile'],
        };

        return [...$own, ...self::scrolling($kind, $props, $count), ...$button];
    }

    /**
     * Whether the "view all" button has a link: a chosen one (`view_all_url_do`, which then counts alone, as
     * in ButtonLink::of), else a plain address the page draws. A chosen page or file counts once named: its address is
     * looked up only when the page is drawn. The panel and the checklist before publishing both ask here.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function hasViewAllLink(array $props): bool
    {
        $do = $props['view_all_url'.ButtonLink::SUFFIX] ?? null;
        if (! is_array($do)) {
            $url = $props['view_all_url'] ?? null;

            return SafeLink::href($url) !== null || ButtonLink::viewAllDirect($url) !== null;
        }

        return match ($do['k'] ?? null) {
            'page' => is_string($do['page'] ?? null) && $do['page'] !== '',
            'file' => ButtonLink::fileRef($do) !== null,
            default => ButtonLink::fromValue($do) !== null,
        };
    }

    /**
     * What a block saved before the group is given with its first setting, so that the page keeps what it
     * has drawn so far: the grid with its columns on a wide screen and on a phone, the "view all" button and
     * the parts of a news card. No setting draws three things of the older lists, which change with the first
     * one: a tablet's three or four columns become two, a short last row is centred, and the space between
     * some cards goes from 2rem to 1.5rem. Partner logos get nothing: no setting draws a row that wraps
     * freely, and the only one offered to them (settings()) asks for another layout.
     *
     * @param  array<array-key, mixed>  $props
     * @param  bool  $tabs  whether the page draws the block's tabs
     * @return array<array-key, mixed>
     */
    public static function begin(string $type, array $props, bool $tabs = false): array
    {
        $kind = self::kind($type, $props);
        if (self::applies($props) || $kind === 'partners') {
            return $props;
        }

        $items = self::most($type, $props);
        $columns = match (true) {
            isset(self::COLUMN_LOOKS[$type]) => self::COLUMN_LOOKS[$type][SectionProps::choice($props, 'variant', array_keys(self::COLUMN_LOOKS[$type]))],
            $kind === 'product' => '3',
            $kind === 'news' && ! $tabs => '4',
            $type === 'features' && $kind !== null => match (true) {
                $items <= 2 => '2',
                self::fourAcross($items) => '4',
                default => '3',
            },
            $kind === null => 'auto',
            // `auto` may take another number for a short last row
            default => (string) self::AUTO[$kind]['columns'],
        };
        $mobile = match (true) {
            $kind === null => 'auto',
            $kind === 'team' && $items > 1 => 'two',
            default => 'one',
        };
        $drawn = ['layout' => 'grid', 'columns' => $columns, 'mobile' => $mobile];
        if (in_array($type, ['entry_grid', 'product_grid'], true)) {
            $drawn['view_all'] = $kind === 'product' ? 'hide' : 'show';
        }
        if ($kind === 'news') {
            $drawn += self::newsCard($props);
        }

        return array_merge($props, $drawn);
    }

    /**
     * The settings of a row that scrolls that have an effect in this list of at most $count items. A row
     * chosen outright has them all while it has no card yet.
     *
     * @param  array<array-key, mixed>  $props
     * @return list<string>
     */
    private static function scrolling(string $kind, array $props, int $count): array
    {
        if ($count === 0 && in_array($props['layout'] ?? null, ['slider', 'slider_small'], true)) {
            $count = self::SLIDER_MAX;
        }
        $plan = self::plan($kind, ['autoplay' => '5'] + $props, $count, $count);
        // nothing runs past the edge: no more cards than the narrowest screen holds
        if ($plan === null || $plan['shown'] <= (in_array($plan['mobile'], ['two', 'slider'], true) ? 2 : 1)) {
            return [];
        }

        return [
            ...($plan['interval'] > 0 ? ['autoplay'] : []),
            ...($plan['scrolls'] || $plan['mobile'] === 'swipe' ? ['arrows'] : []),
            // a phone's swipe row shows one whole card at a time: a view is a card there
            ...($plan['scrolls'] ? ['advance'] : []),
            ...($plan['scrolls'] || $plan['mobile'] === 'swipe' ? ['loop'] : []),
        ];
    }

    /**
     * The most items the block may draw: its own items that hold what a card needs, read as its view reads
     * them (a name of spaces is no name; a team and the quotes stop at SectionProps::MAX_ITEMS), its limit, or
     * no bound (the site's branches).
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function most(string $type, array $props): int
    {
        $pickedList = match ($type) {
            'product_grid' => SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES) === 'picked' ? 'product_keys' : null,
            'entry_grid' => SectionProps::choice($props, 'source', SectionProps::ENTRY_SOURCES) === 'picked' ? 'entry_keys' : null,
            default => null,
        };
        $says = static fn (string $field): \Closure => static fn (array $item): bool => SectionProps::text($item, $field) !== '';

        return match (true) {
            $type === 'partners' => count(array_filter(SectionProps::items($props, 'logos', PHP_INT_MAX), static fn (array $logo): bool => ! in_array($logo['image_url'] ?? null, [null, '', 0], true) || SectionProps::text($logo, 'name') !== '')),
            $type === 'team' => count(array_filter(SectionProps::items($props, 'members'), $says('name'))),
            $type === 'testimonial' => count(array_filter(SectionProps::items($props, 'items'), $says('quote'))),
            // every item is a card
            $type === 'features' => is_array($props['items'] ?? null) ? count($props['items']) : 0,
            $pickedList !== null => is_array($props[$pickedList] ?? null) ? count($props[$pickedList]) : 0,
            $type === 'branches' => PHP_INT_MAX,
            default => SectionProps::clampInt($props, 'limit', self::LIMIT_MIN, self::LIMIT_MAX, 6),
        };
    }

    /**
     * @param  array<array-key, mixed>  $props
     * @param  int  $found  the rows read (a query reads one more than $limit to learn whether more exist)
     * @param  int  $limit  the block's limit (a static list passes its own length)
     * @return array{layout: string, columns: int, mobile: string, interval: int, arrows: string, loop: bool, advance: string, view_all: bool, shown: int, class: string, scrolls: bool, bar: string}|null
     */
    public static function plan(string $kind, array $props, int $found, int $limit): ?array
    {
        if (! self::applies($props) || ! isset(self::AUTO[$kind])) {
            return null;
        }

        $auto = self::AUTO[$kind];
        $count = min($found, $limit);

        $chosen = SectionProps::choice($props, 'columns', SectionProps::LIST_DISPLAY['columns']['options']);
        $columns = $chosen === 'auto' ? $auto['columns'] : (int) $chosen;

        $layout = SectionProps::choice($props, 'layout', SectionProps::LIST_DISPLAY['layout']['options']);
        if ($layout === 'auto') {
            $layout = $count > self::fit($kind, $props) ? 'slider' : 'grid';
        }
        if ($chosen === 'auto' && $layout === 'grid') {
            $columns = self::gridColumns($kind, $count);
        }

        // Partner logos are a slider on a phone (PHONE_LOGOS in view, rotating) whatever the wide layout is;
        // the other kinds are a swipe row, or one column for one or two items.
        $mobile = SectionProps::choice($props, 'mobile', SectionProps::LIST_DISPLAY['mobile']['options']);
        if ($mobile === 'auto') {
            $mobile = $kind === 'partners' ? 'slider' : ($count <= 2 ? 'one' : 'swipe');
        }

        $seconds = SectionProps::choice($props, 'autoplay', SectionProps::LIST_DISPLAY['autoplay']['options']);
        $seconds = match ($seconds) {
            'auto' => $auto['seconds'],
            'off' => 0,
            default => max(self::MIN_SECONDS, (int) $seconds),
        };

        $arrows = SectionProps::choice($props, 'arrows', SectionProps::LIST_DISPLAY['arrows']['options']);
        $arrows = $arrows === 'auto' ? $auto['arrows'] : $arrows;

        // A block saved before `advance` existed has no key and moves one card, as it always did.
        $advance = SectionProps::choice($props, 'advance', SectionProps::LIST_DISPLAY['advance']['options'], 'item');
        $advance = $advance === 'auto' ? ($auto['advance'] ?? 'view') : $advance;

        $shown = $layout === 'slider' ? min($count, self::SLIDER_MAX) : $count;
        $viewAll = SectionProps::choice($props, 'view_all', SectionProps::LIST_DISPLAY['view_all']['options']);
        $more = $found > $limit || $shown < $count;
        $wideRotates = $layout === 'slider' && $shown > $columns;
        $phoneRotates = $mobile === 'slider' && $shown > self::PHONE_LOGOS;
        // Where the Pause button's room is kept: always, or only on the widths where the list rotates.
        $bar = match (true) {
            $wideRotates && ($mobile === 'swipe' || ($mobile === 'slider' && ! $phoneRotates)) => 'wide',
            $wideRotates => '',
            $phoneRotates => 'phone',
            default => '',
        };

        return [
            'layout' => $layout,
            'columns' => $columns,
            'mobile' => $mobile,
            // A grid never rotates, and neither does a one-page slider; a phone's swipe row never does
            // (the script enforces that too, since the phone is a width, not a markup choice). A
            // partner grid still rotates on a phone, where it is a slider. `slider_small` is a grid on a
            // wide screen and never rotates on a tablet either (the script holds that rule).
            'interval' => $wideRotates || $phoneRotates ? $seconds * 1000 : 0,
            'arrows' => $arrows,
            'advance' => $advance,
            // Every kind of list goes round unless the block says `off` (the script loops only a row that scrolls).
            'loop' => SectionProps::choice($props, 'loop', SectionProps::LIST_DISPLAY['loop']['options']) !== 'off',
            'view_all' => $viewAll === 'show' || ($viewAll === 'auto' && $more),
            'shown' => $shown,
            'scrolls' => $layout === 'slider' || $layout === 'slider_small' || $mobile === 'slider',
            'bar' => $bar,
            'class' => sprintf('sf-rail__list sf-rail__list--%s sf-rail__list--c%d sf-rail__list--m-%s', $layout, $columns, $mobile)
                .($kind === 'partners' && $layout === 'grid' && self::tabletLogos($count, $columns) === 4 ? ' sf-rail__list--t4' : ''),
        ];
    }

    /**
     * The most items a list with the layout `auto` keeps as a grid: a product grid holds two rows of its columns.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function fit(string $kind, array $props): int
    {
        $columns = SectionProps::choice($props, 'columns', SectionProps::LIST_DISPLAY['columns']['options']);

        return self::AUTO[$kind]['fit'] ?? 2 * ($columns === 'auto' ? self::AUTO[$kind]['columns'] : (int) $columns);
    }

    /**
     * The columns of a grid whose block leaves them to `auto`. Partner logos follow how many there are. The
     * other kinds keep their own number unless it leaves one card alone in the last row and another number does
     * not: three and four stand in for each other; the long words of a quote or a branch take two instead.
     */
    private static function gridColumns(string $kind, int $count): int
    {
        if ($kind === 'partners') {
            return match (true) {
                $count > 0 && $count < 6 => $count,
                $count === 0, $count === 6, $count > 10 => 6,
                default => $count < 9 ? 4 : 5,
            };
        }

        $own = self::AUTO[$kind]['columns'];
        $other = in_array($kind, ['testimonial', 'branches'], true) ? 2 : 7 - $own;

        return $count > $own && $count % $own === 1 && $count % $other !== 1 ? $other : $own;
    }

    /** Whether a features grid (two and three items aside) stands four across: whole rows of four, or three would leave one alone. */
    public static function fourAcross(int $count): bool
    {
        return $count % 4 === 0 || ($count > 3 && $count % 3 === 1 && $count % 4 !== 1);
    }

    /** Partner logos side by side on a tablet, in a grid (sf-rail.css): four for four or eight where a computer shows that many, else three. */
    public static function tabletLogos(int $count, int $columns): int
    {
        return in_array($count, [4, 8], true) && $columns >= 4 ? 4 : 3;
    }
}
