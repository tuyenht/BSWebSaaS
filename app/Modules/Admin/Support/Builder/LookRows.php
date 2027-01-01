<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\HeroSliderComponent;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Components\StyleProps;

/**
 * The choices of a block's own schema that the page builder's panel draws on «Trình bày» (board 27),
 * beside the look every block shares (StyleProps): «Kiểu bố cục» as buttons at the top, the block's
 * presentation choices, and how a list is laid out (the schema's `display` group). A choice that has no
 * effect with the present ones (ListDisplay::settings) is not offered; its saved value stays. A saved value
 * that is no longer listed is never shown as another one: none is chosen, and a note says so (a save
 * refuses it, so its choice is offered even where it has no effect). FieldGroups leaves these props
 * out of the panel's «Nội dung», but for the ticks of what a card shows, which are a group there.
 * Presentation only, no query of its own (ListCount, when the host asks for the state of the list);
 * Editor::setBlockChoice and setBlockTick write a choice.
 *
 * @phpstan-type Tick array{prop: string, label: string, on: bool}
 * @phpstan-type Row array{prop: string, label: string, options: list<array{value: string, label: string}>, now: string|null, note: string}
 */
final class LookRows
{
    /** The kinds whose layouts are their number of columns. */
    private const array COLUMN_LAYOUTS = ['gallery', 'faq'];

    /** The choices about how a kind looks, not what it says. */
    private const array LOOKS = [
        'about' => ['image_focus'],
        'cta' => ['button2_tone'],
        'gallery' => ['caption_style'],
        'faq' => ['style'],
        'video' => ['player_width'],
        'page_header' => ['overlay', 'pattern', 'mark'],
        'columns' => ['ratio'],
        'hero_slider' => ['cat_side', 'cat_icon'],
    ];

    /** How dark the layer over a page title band's photo can be made, in percent (board 27). */
    private const array DARKNESS = [55, 60, 70, 80];

    /** Choices drawn as buttons in the picture's own box on «Nội dung», written like a choice of «Trình bày». */
    private const array FRAME = [
        'about' => ['image_ratio', 'image_corner'],
    ];

    /** Kinds that «Tràn viền» does not make wider, or whose words keep a narrower column than «Chuẩn» gives. */
    private const array OWN_WIDTH = ['hero_slider', 'cta', 'consult', 'recent_posts', 'category_list', 'file_card', 'form', 'richtext_html'];

    /** The settings of a row that scrolls. */
    private const array SCROLLING = ['autoplay', 'arrows', 'advance', 'loop'];

    /** The order the panel shows the `display` group in. */
    private const array DISPLAY = ['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'advance', 'loop', 'view_all'];

    /**
     * Whether «Chuẩn» and «Tràn viền» differ for this block only on a page wider than the desktop preview.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function widerOnly(string $type, array $props): bool
    {
        return match ($type) {
            'video', 'faq' => ! self::ownColumn($type, $props),
            'hero_slider' => HeroSliderComponent::hasColumns($props),
            default => ! in_array($type, self::OWN_WIDTH, true),
        };
    }

    /**
     * Whether a player or a list of questions keeps all it shows in a column of its own, in the middle: the
     * standard player and the questions that fold do. A heading at the left stands at the edge of the block's
     * width, and a long line under the player fills it.
     *
     * @param  array<array-key, mixed>  $props
     */
    private static function ownColumn(string $type, array $props): bool
    {
        if (($props['heading_align'] ?? null) === 'left' && SectionProps::text($props, 'heading') !== '') {
            return false;
        }

        return match ($type) {
            'video' => ($props['player_width'] ?? null) !== 'wide' && SectionProps::text($props, 'caption') === '',
            'faq' => ($props['style'] ?? null) !== 'open',
            default => false,
        };
    }

    /**
     * Whether a choice of the look every block shares does nothing on this block, so the panel does not offer
     * it: the boxes of a side column fill their column and paint a ground of their own, the plain call to
     * action has no column to widen, the image slider is edge to edge unless something stands beside it, a player and questions may keep a column
     * of their own (ownColumn), and some kinds and layouts align all of their words themselves. One the block
     * already holds stays offered beside the default, so it can be taken back. $value '' asks about the whole
     * row.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function idle(string $type, string $prop, string $value, array $props): bool
    {
        $does = match ($prop) {
            'scheme', 'bg_image' => ! in_array($type, ['consult', 'category_list', 'file_card'], true),
            'width' => match ($type) {
                'consult', 'recent_posts', 'category_list', 'file_card' => false,
                'cta' => SectionProps::choice($props, 'variant', SectionProps::CTA_VARIANTS) !== 'default'
                    || (SectionProps::choice($props, 'side', SectionProps::CTA_SIDES) === 'stats'
                        && SectionProps::statEntries($props, 'side_items', SectionProps::CTA_SIDE_MAX_ITEMS) !== []),
                'hero_slider' => $value !== 'full' || HeroSliderComponent::hasColumns($props),
                'faq', 'video' => $value !== 'full' || ! self::ownColumn($type, $props),
                default => true,
            },
            'align' => match ($type) {
                'page_header', 'hero_slider', 'cta', 'stats', 'partners', 'quick_links', 'team', 'video' => false,
                'features' => ! in_array($props['variant'] ?? null, ['top-rule', 'icon-cards'], true),
                'entry_grid' => ($props['variant'] ?? null) !== 'icon-cards',
                default => true,
            },
            default => true,
        };
        $held = $props[$prop] ?? null;

        return ! $does && ($held === null || ! in_array($value, ['', $held, StyleProps::SCHEMA[$prop]['default'] ?? null], true));
    }

    /**
     * Whether the block's heading stands at the left while no alignment is chosen: the plain list of posts or
     * products, drawn without tabs.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function headingLeft(string $type, array $props, bool $tabs): bool
    {
        return ! $tabs && match ($type) {
            'entry_grid' => SectionProps::choice($props, 'variant', SectionProps::ENTRY_GRID_VARIANTS) === 'list',
            'product_grid' => SectionProps::choice($props, 'variant', SectionProps::PRODUCT_GRID_VARIANTS) === 'grid',
            default => false,
        };
    }

    /**
     * Whether a member gave this block an edge that shows its corners: a colour set other than the page's own,
     * a photo or a shadow. A ground the block's kind or an older layout paints is not looked at, so the panel's
     * line about corners has to be true on those blocks too.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function edgeChosen(array $props): bool
    {
        return SectionProps::choice($props, 'shadow', StyleProps::SHADOW) === 'soft'
            || match (SectionProps::choice($props, 'bg', StyleProps::BG)) {
                'image' => ! in_array($props['bg_image'] ?? null, [null, ''], true),
                'scheme' => SectionProps::choice($props, 'scheme', StyleProps::SCHEMES) !== 'light',
                default => false,
            };
    }

    /**
     * Whether every colour set looks the same on this block now: its own photos lie behind all of its words.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function photoBehind(string $type, array $props): bool
    {
        $has = static fn (mixed $of): bool => is_array($of) && ! in_array($of['image_url'] ?? null, [null, ''], true);
        $slides = is_array($props['slides'] ?? null) ? $props['slides'] : [];

        return match ($type) {
            'page_header' => $has($props),
            'hero_slider' => $slides !== [] && array_all($slides, $has),
            default => false,
        };
    }

    /**
     * Whether this prop is on «Trình bày»: a choice made through Editor::setBlockChoice.
     *
     * @param  array<array-key, mixed>  $spec
     */
    public static function holds(string $type, string $prop, array $spec): bool
    {
        if (self::isDarkness($type, $prop)) {
            return true;
        }

        return ($spec['type'] ?? null) === 'enum' && (
            ($spec['group'] ?? null) === 'display'
            || $prop === self::layoutProp($type)
            || in_array($prop, self::LOOKS[$type] ?? [], true)
        );
    }

    /** Whether this prop is one of the choices of the picture's box (builder/picture-frame). */
    public static function framed(string $type, string $prop): bool
    {
        return in_array($prop, self::FRAME[$type] ?? [], true);
    }

    /**
     * The rows of the picture's box, in its order.
     *
     * @param  array<array-key, mixed>  $schema  the kind's fields
     * @param  array<array-key, mixed>  $props
     * @return list<Row>
     */
    public static function frame(string $type, array $schema, array $props): array
    {
        $rows = [];
        foreach (self::FRAME[$type] ?? [] as $prop) {
            if (is_array($schema[$prop] ?? null)) {
                $rows[] = self::row($prop, $schema[$prop], $props);
            }
        }

        return $rows;
    }

    /**
     * What the block keeps for a choice made here, or null for one that is not offered: the word itself,
     * and a number for the darkness of a page title band.
     *
     * @param  array<array-key, mixed>  $spec
     */
    public static function kept(string $type, string $prop, array $spec, string $value): int|string|null
    {
        if (! self::holds($type, $prop, $spec) && ! self::framed($type, $prop)) {
            return null;
        }
        if (self::isDarkness($type, $prop)) {
            return in_array($value, array_map(strval(...), self::DARKNESS), true) ? (int) $value : null;
        }

        return in_array($value, self::values($spec), true) ? $value : null;
    }

    /** Whether this is how dark the layer over a page title band's photo is: a number, offered in steps. */
    private static function isDarkness(string $type, string $prop): bool
    {
        return $type === 'page_header' && $prop === 'overlay';
    }

    /**
     * The darkness of a page title band as a choice. What the page draws is the chosen one, a percentage
     * saved between two steps included, which then stands among them.
     *
     * @param  array<array-key, mixed>  $props
     * @return Row
     */
    private static function darkness(array $props): array
    {
        $drawn = SectionProps::clampInt($props, 'overlay', 55, 80, 60);
        $steps = array_unique([...self::DARKNESS, $drawn]);
        sort($steps);

        return [
            'prop' => 'overlay',
            'label' => Cast::string(__('entries.look_overlay')),
            'options' => array_map(static fn (int $step): array => ['value' => (string) $step, 'label' => $step.'%'], $steps),
            'now' => (string) $drawn,
            'note' => Cast::string(__('entries.pb.overlay_note')),
        ];
    }

    /**
     * The choice the block holds or its kind defaults to, or null: none for a setting of a list saved
     * before its settings existed, nor for a saved value that is not listed. What the panel shows as
     * chosen where this is null: row() and display().
     *
     * @param  array<array-key, mixed>  $spec
     * @param  array<array-key, mixed>  $props
     */
    public static function now(string $prop, array $spec, array $props): ?string
    {
        $saved = $props[$prop] ?? null;
        if (self::unlisted($prop, $spec, $props)) {
            return null;
        }
        if (($spec['group'] ?? null) === 'display') {
            if (! ListDisplay::applies($props)) {
                return null;
            }
            if ($prop === 'advance' && ! array_key_exists('advance', $props)) {
                return 'item'; // what a block saved without it does (ListDisplay::plan)
            }
        }

        return is_string($saved) ? $saved : (is_string($spec['default'] ?? null) ? $spec['default'] : (self::values($spec)[0] ?? null));
    }

    /**
     * «Kiểu bố cục» of the block, or null for a kind with one layout, or whose layouts are a number of
     * columns once the list's own «Số cột» has taken over.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return Row|null
     */
    public static function layout(string $type, array $schema, array $props): ?array
    {
        $prop = self::layoutProp($type);
        $spec = $schema[$prop] ?? null;
        if (! is_array($spec) || ! self::holds($type, $prop, $spec)
            || (isset(ListDisplay::COLUMN_LOOKS[$type]) && ListDisplay::applies($props) && ! self::unlisted($prop, $spec, $props))) {
            return null;
        }
        $row = self::row($prop, $spec, $props);
        $row['label'] = PropLabel::for('variant');
        foreach ($row['options'] as $k => $option) {
            $id = 'entries.layout_'.$type.'.'.$option['value'];
            $own = Cast::string(__($id));
            $row['options'][$k]['label'] = $own !== $id ? $own : $option['label'];
        }

        return $row;
    }

    /**
     * The presentation choices of the block's kind.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return list<Row>
     */
    public static function choices(string $type, array $schema, array $props): array
    {
        if ($type === 'columns') {
            return self::columns($schema, $props);
        }
        $rows = [];
        foreach (self::LOOKS[$type] ?? [] as $prop) {
            $spec = $schema[$prop] ?? null;
            if (is_array($spec) && self::isDarkness($type, $prop)) {
                $rows[] = self::darkness($props);

                continue;
            }
            // the second button's colour: only the card layout draws it, and only with a second button
            $idle = $prop === 'button2_tone'
                && (($props['variant'] ?? null) !== 'card' || trim(Cast::string($props['button2_label'] ?? '')) === '');
            // the thin lines are drawn on a plain band, never over a photo; once on, they can be turned off
            $idle = $idle || ($prop === 'pattern' && ($props['pattern'] ?? null) !== 'on' && self::photoBehind($type, $props));
            // the home slider's choices about its list, only while it has one that uses them
            $idle = $idle || SliderListPicker::idle($type, $prop, $props);
            if (is_array($spec) && (! $idle || self::unlisted($prop, $spec, $props))) {
                $rows[] = self::row($prop, $spec, $props);
            }
        }

        return $rows;
    }

    /**
     * «Bố cục cột»: the share of two columns (three and four always share evenly), and how they stack.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return list<Row>
     */
    private static function columns(array $schema, array $props): array
    {
        $spec = $schema['ratio'] ?? null;
        $share = ColumnsParts::count($props) === 2 && is_array($spec)
            ? self::row('ratio', $spec, $props)
            : self::line('ratio', 'entries.prop.ratio', Cast::string(__('entries.pb.col_even')));

        return [$share, self::line('phone', 'entries.pb.col_phone_label', Cast::string(__('entries.pb.col_phone')))];
    }

    /**
     * How the block's list is laid out. A block saved before these settings existed shows as chosen what
     * the page draws for it (ListDisplay::begin), none where no choice draws that; the first choice turns
     * them on.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @param  bool  $tabs  whether the page draws the block's tabs (EntryGridComponent::drawsTabs)
     * @param  (\Closure(): int)|null  $count  the items the page draws (ListCount): given, the rows also say
     *                                         what the list is now, and offer only the settings of a row
     *                                         that scrolls that work there
     * @return list<Row>
     */
    public static function display(string $type, array $schema, array $props, bool $tabs = false, ?\Closure $count = null): array
    {
        $rows = [];
        $works = ListDisplay::settings($type, $props, $tabs);
        $drawn = ListDisplay::applies($props) ? null : ListDisplay::begin($type, $props, $tabs);
        foreach (self::DISPLAY as $prop) {
            $spec = $schema[$prop] ?? null;
            if (! is_array($spec) || ($spec['group'] ?? null) !== 'display'
                || ! (in_array($prop, $works, true) || self::unlisted($prop, $spec, $props))) {
                continue;
            }
            $row = self::row($prop, $spec, $props);
            $row['label'] = Cast::string(__('entries.disp.'.$prop));
            if ($drawn !== null) {
                $row['now'] = self::unlisted($prop, $spec, $props) ? null : (is_string($drawn[$prop] ?? null) ? $drawn[$prop] : null);
            }
            foreach ($row['options'] as $k => $option) {
                $row['options'][$k]['label'] = Cast::string(__('entries.disp_'.$prop.'.'.$option['value']));
            }
            if ($prop === 'mobile' && $row['note'] === '') {
                $row['note'] = Cast::string(__('entries.disp_mobile_note'));
            }
            $rows[] = $row;
        }

        if ($count === null) {
            return $rows;
        }
        if (! $tabs && self::narrowed($type, $props) && $count() === 0) {
            return [self::line('state', 'entries.disp_state_empty', Cast::string(__('entries.disp_state_empty_note'))), ...$rows];
        }

        return self::stated($type, $props, $rows, $count);
    }

    /**
     * Whether a list has a source and one of its filters is on: with nothing to draw, the filters are why.
     *
     * @param  array<array-key, mixed>  $props
     */
    private static function narrowed(string $type, array $props): bool
    {
        $category = ($props['taxonomy_key'] ?? '') !== '' || ($props['taxonomy_slug'] ?? '') !== '';

        return match ($type) {
            'entry_grid' => $category && ($props['has_cover'] ?? null) === true && ! EntryPicker::idle($type, 'has_cover', $props),
            'product_grid' => ($category || SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES) !== 'category')
                && ((($props['featured_only'] ?? null) === true && ! ProductPicker::idle($type, 'featured_only', $props))
                    || (($props['on_sale_only'] ?? null) === true && ! ProductPicker::idle($type, 'on_sale_only', $props))
                    || ProductGridComponent::soldOut($props) === 'hide'),
            default => false,
        };
    }

    /**
     * The rows with what the list is now, after the phone's choice, and only the settings of a row that
     * scrolls that work there. A slider chosen outright says nothing. The page's shared rail (sf-rail.css,
     * sf-slider.js) decides the rest by width:
     * - `auto` that is a slider moves on a computer only when it has more cards than columns, and always on
     *   a tablet and a phone;
     * - partner logos that are a grid slide by themselves on a phone from one more than it holds;
     * - every other grid never runs by itself; the one a phone swipes has arrows there and goes round.
     * A setting with a saved value the schema does not list stays, to be put right.
     *
     * @param  array<array-key, mixed>  $props
     * @param  list<Row>  $rows
     * @param  \Closure(): int  $count
     * @return list<Row>
     */
    private static function stated(string $type, array $props, array $rows, \Closure $count): array
    {
        $kind = ListDisplay::kind($type, $props);
        $choice = SectionProps::choice($props, 'layout', SectionProps::LIST_DISPLAY['layout']['options']);
        // a block saved before the group, tabs (always grids) and a chosen slider have nothing to say
        if ($kind === null || ! ListDisplay::applies($props) || in_array($choice, ['slider', 'slider_small'], true)
            || ! in_array('layout', array_column($rows, 'prop'), true)) {
            return $rows;
        }

        $found = $count();
        $plan = ListDisplay::plan($kind, $props, $found, $found);
        if ($plan === null) {
            return $rows;
        }

        $slides = $plan['layout'] === 'slider';
        [$state, $works] = match (true) {
            $slides => [$plan['shown'] > $plan['columns'] ? 'slides' : 'slides_small', self::SCROLLING],
            $plan['mobile'] === 'slider' && $plan['shown'] > ListDisplay::PHONE_LOGOS => ['phone', self::SCROLLING],
            $plan['mobile'] === 'swipe' && $plan['shown'] > 1 => ['grid_swipe', ['arrows', 'loop']],
            default => ['grid', []],
        };
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['note'] !== ''
            || ! in_array($row['prop'], self::SCROLLING, true) || in_array($row['prop'], $works, true)));

        $at = 0;
        foreach ($rows as $k => $row) {
            if (in_array($row['prop'], ['layout', 'columns', 'mobile'], true)) {
                $at = $k + 1;
            }
        }
        array_splice($rows, $at, 0, [self::line('state', 'entries.disp_state_'.($state === 'grid_swipe' ? 'grid' : $state), Cast::string(__('entries.disp_state_'.$state.'_note', [
            'count' => $found,
            // the most items `auto` keeps as a grid
            'fit' => ListDisplay::fit($kind, $props),
        ])))]);

        return $rows;
    }

    /**
     * «Cỡ logo trên các màn»: how big a partner logo is drawn on each screen and how many stand side by side
     * (sf-rail.css), or null for a list saved before the group, which wraps freely.
     *
     * @param  array<array-key, mixed>  $props
     * @return Row|null
     */
    public static function logoSizes(array $props): ?array
    {
        $count = ListDisplay::most('partners', $props);
        $plan = ListDisplay::plan('partners', $props, $count, $count);
        if ($plan === null) {
            return null;
        }
        $slides = $plan['layout'] === 'slider';
        // a slider is one row on a phone too: its phone choice only says how many are in view
        $phone = match ($plan['mobile']) {
            'swipe' => 'swipe',
            'one' => $slides ? 'slide_one' : 'one',
            'two' => $slides ? 'slide' : 'two',
            default => 'peek',
        };

        return self::line('logo_size', 'entries.disp_logo_size', rtrim(Cast::string(__('entries.disp_logo_size_note', [
            // what «Tự động» gives these logos on a computer
            'auto' => ListDisplay::plan('partners', ['columns' => 'auto'] + $props, $count, $count)['columns'] ?? $plan['columns'],
            'tablet' => Cast::string(__('entries.disp_logo_tablet.'.($plan['layout'] === 'grid' ? 'row' : 'slide'), ['count' => ListDisplay::tabletLogos($count, $plan['columns'])])),
            'phone' => Cast::string(__('entries.disp_logo_phone.'.$phone)),
            // a slider has no last row
            'last' => $slides ? '' : Cast::string(__('entries.disp_logo_last')),
        ]))));
    }

    /**
     * «Hiện trên mỗi thẻ»: what each card of the list shows, ticked as the page draws it now
     * (ListDisplay::cardParts).
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return list<Tick>
     */
    public static function ticks(string $type, array $schema, array $props): array
    {
        $ticks = [];
        foreach (ListDisplay::cardParts($type, $props) as $prop => $on) {
            if (isset($schema[$prop])) {
                $ticks[] = ['prop' => $prop, 'label' => PropLabel::for($prop), 'on' => $on];
            }
        }

        return $ticks;
    }

    /**
     * Whether a value is saved that the schema does not list (ValidPageJson refuses to save it again).
     *
     * @param  array<array-key, mixed>  $spec
     * @param  array<array-key, mixed>  $props
     */
    private static function unlisted(string $prop, array $spec, array $props): bool
    {
        return ($spec['type'] ?? null) === 'enum' && ($props[$prop] ?? null) !== null && ! in_array($props[$prop], self::values($spec), true);
    }

    /**
     * @param  array<array-key, mixed>  $spec
     * @return list<string>
     */
    private static function values(array $spec): array
    {
        return array_values(array_filter(is_array($spec['options'] ?? null) ? $spec['options'] : [], is_string(...)));
    }

    private static function layoutProp(string $type): string
    {
        return in_array($type, self::COLUMN_LAYOUTS, true) ? 'columns' : 'variant';
    }

    /**
     * A row that only says something: no buttons.
     *
     * @return Row
     */
    private static function line(string $prop, string $label, string $note): array
    {
        return ['prop' => $prop, 'label' => Cast::string(__($label)), 'options' => [], 'now' => null, 'note' => $note];
    }

    /**
     * A choice with nothing saved shows «Tự động» as chosen where the row has it (nothing is written:
     * now() still says there is none, so pressing it saves it).
     *
     * @param  array<array-key, mixed>  $spec
     * @param  array<array-key, mixed>  $props
     * @return Row
     */
    private static function row(string $prop, array $spec, array $props): array
    {
        $auto = ($props[$prop] ?? null) === null && in_array('auto', self::values($spec), true) ? 'auto' : null;

        return [
            'prop' => $prop,
            'label' => PropLabel::for($prop),
            'options' => array_map(static fn (string $value): array => [
                'value' => $value,
                'label' => Cast::string(__('entries.opt_'.$prop.'_'.$value)),
            ], self::values($spec)),
            'now' => self::now($prop, $spec, $props) ?? $auto,
            'note' => self::unlisted($prop, $spec, $props) ? Cast::string(__('entries.pb.choice_unlisted')) : '',
        ];
    }
}
