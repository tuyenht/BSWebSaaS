<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\ListDisplay;

/**
 * The choices of a block's own schema that the page builder's panel draws on «Trình bày» (board 27),
 * beside the look every block shares (StyleProps): «Kiểu bố cục» as buttons at the top, the block's
 * presentation choices, and how a list is laid out (the schema's `display` group). A choice that has no
 * effect with the present ones (ListDisplay::settings) is not offered; its saved value stays. A saved value
 * that is no longer listed is never shown as another one: none is chosen, and a note says so (a save
 * refuses it, so its choice is offered even where it has no effect). FieldGroups leaves these props
 * out of the panel's «Nội dung», but for the ticks of what a card shows, which are a group there.
 * Presentation only, no query; Editor::setBlockChoice and setBlockTick write a choice.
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
    ];

    /** The order the panel shows the `display` group in. */
    private const array DISPLAY = ['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'advance', 'loop', 'view_all'];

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
     * The choice shown as chosen, or null: none is on a list saved before its settings existed, nor for
     * a saved value that is not listed.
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
        $rows = [];
        foreach (self::LOOKS[$type] ?? [] as $prop) {
            $spec = $schema[$prop] ?? null;
            // the second button's colour: only the card layout draws it, and only with a second button
            $idle = $prop === 'button2_tone'
                && (($props['variant'] ?? null) !== 'card' || trim(Cast::string($props['button2_label'] ?? '')) === '');
            if (is_array($spec) && (! $idle || self::unlisted($prop, $spec, $props))) {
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
     * @param  bool  $tabs  whether the page draws the block's tabs (EntryGridComponent::drawsTabs)
     * @return list<Row>
     */
    public static function display(string $type, array $schema, array $props, bool $tabs = false): array
    {
        $rows = [];
        $works = ListDisplay::settings($type, $props, $tabs);
        foreach (self::DISPLAY as $prop) {
            $spec = $schema[$prop] ?? null;
            if (! is_array($spec) || ($spec['group'] ?? null) !== 'display'
                || ! (in_array($prop, $works, true) || self::unlisted($prop, $spec, $props))) {
                continue;
            }
            $row = self::row($prop, $spec, $props);
            $row['label'] = Cast::string(__('entries.disp.'.$prop));
            foreach ($row['options'] as $k => $option) {
                $row['options'][$k]['label'] = Cast::string(__('entries.disp_'.$prop.'.'.$option['value']));
            }
            if ($prop === 'mobile' && $row['note'] === '') {
                $row['note'] = Cast::string(__('entries.disp_mobile_note'));
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * «Hiện trên mỗi thẻ»: what each card of the list shows, ticked as the page draws it now. Only news cards
     * have such parts so far.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $props
     * @return list<Tick>
     */
    public static function ticks(string $type, array $schema, array $props): array
    {
        $ticks = [];
        if (ListDisplay::kind($type, $props) === 'news') {
            foreach (ListDisplay::newsCard($props) as $prop => $on) {
                if (isset($schema[$prop])) {
                    $ticks[] = ['prop' => $prop, 'label' => PropLabel::for($prop), 'on' => $on];
                }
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
        return ($props[$prop] ?? null) !== null && ! in_array($props[$prop], self::values($spec), true);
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
     * @param  array<array-key, mixed>  $spec
     * @param  array<array-key, mixed>  $props
     * @return Row
     */
    private static function row(string $prop, array $spec, array $props): array
    {
        return [
            'prop' => $prop,
            'label' => PropLabel::for($prop),
            'options' => array_map(static fn (string $value): array => [
                'value' => $value,
                'label' => Cast::string(__('entries.opt_'.$prop.'_'.$value)),
            ], self::values($spec)),
            'now' => self::now($prop, $spec, $props),
            'note' => self::unlisted($prop, $spec, $props) ? Cast::string(__('entries.pb.choice_unlisted')) : '',
        ];
    }
}
