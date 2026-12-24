<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;

/**
 * The choices of a block's own schema that the page builder's panel draws on «Trình bày» (board 27),
 * beside the look every block shares (StyleProps): «Kiểu bố cục» as buttons at the top, the block's
 * presentation choices, and how a list is laid out (the schema's `display` group). A choice that has no
 * effect with the present ones is not offered; its saved value stays. FieldGroups leaves these props
 * out of the panel's «Nội dung». Presentation only, no query; Editor::setBlockChoice writes a choice.
 *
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
    ];

    /** The settings of a row that scrolls. */
    private const array SCROLLING = ['autoplay', 'arrows', 'advance', 'loop'];

    /** The order the panel shows the `display` group in. */
    private const array DISPLAY = ['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'advance', 'loop', 'view_all'];

    /** The looks of an article list whose cards can scroll in a row. */
    private const array ENTRY_RAILS = ['icon-cards', 'project-cards', 'news-cards'];

    /**
     * Whether this prop is chosen on «Trình bày» through Editor::setBlockChoice.
     *
     * @param  array<array-key, mixed>  $spec
     */
    public static function holds(string $type, string $prop, array $spec): bool
    {
        return ($spec['type'] ?? null) === 'enum' && (
            ($spec['group'] ?? null) === 'display'
            || $prop === self::layoutProp($type)
            || in_array($prop, self::LOOKS[$type] ?? [], true)
        );
    }

    /**
     * «Kiểu bố cục» of the block, or null for a kind with one layout.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return Row|null
     */
    public static function layout(string $type, array $schema, array $props): ?array
    {
        $prop = self::layoutProp($type);
        $spec = $schema[$prop] ?? null;
        if (! is_array($spec) || ! self::holds($type, $prop, $spec)) {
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
        $rows = [];
        foreach (self::LOOKS[$type] ?? [] as $prop) {
            $spec = $schema[$prop] ?? null;
            // the second button's colour: only the card layout draws it, and only with a second button
            $idle = $prop === 'button2_tone'
                && (($props['variant'] ?? null) !== 'card' || trim(Cast::string($props['button2_label'] ?? '')) === '');
            if (is_array($spec) && ! $idle) {
                $rows[] = self::row($prop, $spec, $props);
            }
        }

        return $rows;
    }

    /**
     * How the block's list is laid out. A block saved before these settings existed shows none chosen;
     * the first choice turns them on.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return list<Row>
     */
    public static function display(string $type, array $schema, array $props): array
    {
        $rows = [];
        foreach (self::DISPLAY as $prop) {
            $spec = $schema[$prop] ?? null;
            if (! is_array($spec) || ($spec['group'] ?? null) !== 'display' || ! self::works($type, $prop, $props)) {
                continue;
            }
            $row = self::row($prop, $spec, $props);
            $row['label'] = Cast::string(__('entries.disp.'.$prop));
            foreach ($row['options'] as $k => $option) {
                $row['options'][$k]['label'] = Cast::string(__('entries.disp_'.$prop.'.'.$option['value']));
            }
            if (! ListDisplay::applies($props)) {
                $row['now'] = null;
            } elseif ($prop === 'advance' && ! array_key_exists('advance', $props)) {
                $row['now'] = 'item'; // what a block saved without it does (ListDisplay::plan)
            }
            $row['note'] = $prop === 'mobile' ? Cast::string(__('entries.disp_mobile_note')) : '';
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param  array<array-key, mixed>  $props */
    private static function works(string $type, string $prop, array $props): bool
    {
        $variant = $props['variant'] ?? null;
        if ($type === 'features' && $variant !== 'icon-cards') {
            return false;
        }
        if ($type === 'entry_grid' && ! in_array($variant, self::ENTRY_RAILS, true)) {
            return $variant === 'zigzag' && $prop === 'view_all';
        }
        if (! in_array($prop, self::SCROLLING, true)) {
            return true;
        }
        $layout = SectionProps::choice($props, 'layout', SectionProps::LIST_LAYOUT['layout']['options']);

        return match ($layout) {
            'slider' => true,
            // a grid on a wide screen never runs by itself; only the logos do, on a phone
            'slider_small' => $prop !== 'autoplay'
                || ($type === 'partners' && SectionProps::choice($props, 'mobile', SectionProps::LIST_LAYOUT['mobile']['options']) === 'auto'),
            default => false,
        };
    }

    private static function layoutProp(string $type): string
    {
        return in_array($type, self::COLUMN_LAYOUTS, true) ? 'columns' : 'variant';
    }

    /**
     * @param  array<array-key, mixed>  $spec
     * @param  array<array-key, mixed>  $props
     * @return Row
     */
    private static function row(string $prop, array $spec, array $props): array
    {
        $values = array_values(array_filter(is_array($spec['options'] ?? null) ? $spec['options'] : [], is_string(...)));
        $saved = $props[$prop] ?? null;
        $default = is_string($spec['default'] ?? null) ? $spec['default'] : ($values[0] ?? null);

        return [
            'prop' => $prop,
            'label' => PropLabel::for($prop),
            'options' => array_map(static fn (string $value): array => [
                'value' => $value,
                'label' => Cast::string(__('entries.opt_'.$prop.'_'.$value)),
            ], $values),
            'now' => is_string($saved) && in_array($saved, $values, true) ? $saved : $default,
            'note' => '',
        ];
    }
}
