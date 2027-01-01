<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;

/**
 * The groups of a block's fields in the full-screen builder's properties panel (board 27): each group
 * has an icon, a label and a one-line summary read when it is closed. Presentation only: the fields
 * themselves (inputs, wire:model, validation) are drawn by block-form as before, in groups.
 *
 * A field's group (board 27's rule, first hit wins): the home slider's cat (the list beside it) · ads · side · more (the wording the board marks as extra,
 * EXTRA) · btn · contact (a contact block's Zalo and hours) · media · src · list · contact (an address,
 * phone, email or map anywhere) · text · more. The src rule comes before list so a grid's hand-picked
 * keys stay with its source. Groups follow the order their first field has in the schema, «Tùy chọn
 * thêm» always last; a product grid's source fields are asked source first, then what narrows it, in
 * what order and how many. A «Danh sách» group holding one list is named after it. A field the present source has no use for (idle())
 * is not one of its group's fields, and a group left without any is no group.
 *
 * Summaries read the block's own props and the grid's category list, which the form's category field
 * reads anyway (CategoryPicker's memo): no query of their own.
 */
final class FieldGroups
{
    /** Each group's icon (the admin's inline Remix set). */
    public const array ICONS = [
        'cat' => 'ri-layout-left-2',
        'ads' => 'ri-layout-right-2',
        'side' => 'ri-bar-chart-box',
        'btn' => 'ri-cursor',
        'contact' => 'ri-map-pin',
        'media' => 'ri-image',
        'show' => 'ri-eye',
        'src' => 'ri-database-2',
        'list' => 'ri-list-check',
        'text' => 'ri-text',
        'more' => 'ri-more',
    ];

    /** The props that say where a block's content comes from. */
    private const array SOURCE = ['taxonomy_key', 'taxonomy_slug', 'limit', 'sort', 'form_key', 'source', 'product_keys', 'entry_keys', 'offset', 'include_children', 'has_cover', 'featured_only', 'on_sale_only', 'out_of_stock'];

    /** Wording the page has a default for (or does without): board 27's «more» fields. */
    private const array EXTRA = ['address_label', 'phone_label', 'email_label', 'zalo_label', 'link_label', 'count_label', 'empty_text'];

    /** The order a product grid asks its source in, as an article grid does. */
    private const array PRODUCT_SOURCE_ORDER = ['source', 'taxonomy_key', 'product_keys', 'featured_only', 'on_sale_only', 'out_of_stock', 'sort', 'limit', 'offset'];

    /** The props of a place to reach someone. */
    private const array CONTACT = ['address', 'phone', 'email', 'map_embed'];

    /** A summary longer than this is cut, with «…». */
    private const int TITLE_CHARS = 34;

    private const int ADDRESS_CHARS = 30;

    /**
     * Whether the content form draws this prop: not a look (StyleProps, the section heading's decoration
     * and alignment, list display: all on «Trình bày», board 27), not its place in the page's contents bar (the «Khung trang» card),
     * not a background video (kept as saved), not an article grid's old slug (its category is picked), not a
     * tick of what a card shows (the panel's own group, LookRows::ticks) nor a list's filter (the form under a row has none),
     * not a choice of the picture's box (LookRows::framed: drawn under the picture).
     *
     * @param  array<array-key, mixed>  $spec
     */
    public static function drawn(string $type, string $prop, array $spec): bool
    {
        return ! in_array($spec['group'] ?? null, ['style', 'heading', 'display', 'frame'], true)
            && ! in_array($spec['type'] ?? null, ['video', 'bool'], true)
            && ! ($type === GridCategoryKey::TYPE && $prop === 'taxonomy_slug')
            && ! LookRows::framed($type, $prop);
    }

    /**
     * Whether the builder's panel draws this prop on «Nội dung»: a drawn prop that is not one of the
     * choices of «Trình bày» (LookRows), or a list's filter. The form under a block's row has no tabs and draws them all.
     *
     * @param  array<array-key, mixed>  $spec
     */
    public static function onContent(string $type, string $prop, array $spec): bool
    {
        return (self::drawn($type, $prop, $spec) || self::filters($prop, $spec)) && ! LookRows::holds($type, $prop, $spec);
    }

    /**
     * Whether a prop is a switch that narrows what a list block shows.
     *
     * @param  array<array-key, mixed>  $spec
     */
    public static function filters(string $prop, array $spec): bool
    {
        return ($spec['type'] ?? null) === 'bool' && in_array($prop, self::SOURCE, true);
    }

    /** @param  array<array-key, mixed>  $spec */
    public static function of(string $type, string $prop, array $spec): string
    {
        $kind = $spec['type'] ?? 'text';

        return match (true) {
            self::filters($prop, $spec) => 'src',
            $kind === 'bool' => 'show',
            $type === SliderListPicker::TYPE && str_starts_with($prop, 'cat_') => 'cat',
            $type === SliderListPicker::TYPE && $prop === 'ads' => 'ads',
            in_array($prop, ['side', 'side_items'], true) => 'side',
            in_array($prop, self::EXTRA, true) => 'more',
            preg_match('/^(cta|button|view_all)/', $prop) === 1 => 'btn',
            $type === 'contact' && in_array($prop, ['zalo', 'hours'], true) => 'contact',
            in_array($kind, ['image', 'video'], true) || $prop === 'image_alt' || ($type === 'video' && $prop === 'url') => 'media',
            in_array($prop, self::SOURCE, true) => 'src',
            $kind === 'list' => 'list',
            in_array($prop, self::CONTACT, true) => 'contact',
            in_array($kind, ['text', 'textarea', 'html'], true) => 'text',
            default => 'more',
        };
    }

    /**
     * Whether a prop does nothing under the block's present source, so the form leaves it out
     * (ProductPicker, EntryPicker, SliderListPicker).
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function idle(string $type, string $prop, array $props): bool
    {
        return ProductPicker::idle($type, $prop, $props) || EntryPicker::idle($type, $prop, $props) || SliderListPicker::idle($type, $prop, $props);
    }

    /**
     * The block's drawn props in groups, in the order of each group's first prop («more» last), with
     * the label, icon and closed summary of each. One group or none: the form draws its fields flat.
     * `props`: the group's fields that are not idle (a hand-picked list's keys stay among them under another
     * source, where the form draws nothing for them); `places`: those and the idle ones, which the form walks
     * so that a field coming or going with the source keeps every other field in its place.
     *
     * @param  array{type: string, props?: array<array-key, mixed>}  $block
     * @param  array<array-key, mixed>  $schema
     * @return list<array{key: string, label: string, icon: string, props: list<string>, places: list<string>, summary: string}>
     */
    public static function build(array $block, array $schema, string $locale): array
    {
        $type = $block['type'];
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        $by = [];
        $ticks = array_column(LookRows::ticks($type, $schema, $props), 'prop');
        foreach ($schema as $prop => $spec) {
            $prop = (string) $prop;
            $spec = is_array($spec) ? $spec : [];
            if (self::onContent($type, $prop, $spec) || in_array($prop, $ticks, true)) {
                $by[self::of($type, $prop, $spec)][] = $prop;
            }
        }
        if ($type === 'product_grid' && isset($by['src'])) {
            usort($by['src'], static fn (string $a, string $b): int => array_search($a, self::PRODUCT_SOURCE_ORDER, true) <=> array_search($b, self::PRODUCT_SOURCE_ORDER, true));
        }
        if (isset($by['more'])) {
            $more = $by['more'];
            unset($by['more']);
            $by['more'] = $more;
        }

        $groups = [];
        foreach ($by as $key => $places) {
            $members = array_values(array_filter($places, static fn (string $prop): bool => ! self::idle($type, $prop, $props)));
            if ($members === []) {
                continue;
            }
            $groups[] = [
                'key' => $key,
                'label' => $key === 'list' && count($members) === 1
                    ? PropLabel::for($members[0], $type)
                    : Cast::string(__('entries.grp.'.$key)),
                'icon' => self::ICONS[$key] ?? self::ICONS['more'],
                'props' => $members,
                'places' => $places,
                'summary' => self::summary($key, $type, $members, $props, $schema, $locale),
            ];
        }

        return $groups;
    }

    /**
     * The wording the page prints while an extra field is left empty, in the language being edited, or
     * null where the page prints nothing of its own.
     *
     * @param  array{type: string, props?: array<array-key, mixed>}  $block
     */
    public static function placeholder(array $block, string $prop, string $locale): ?string
    {
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        // an older slider saved without its number of rows draws this many
        if ($prop === 'cat_max') {
            return (string) SectionProps::SLIDER_LIST_ROWS;
        }
        $variant = $props['variant'] ?? null;
        $key = match ($prop) {
            // only the card look prints a title over an address, a number or an email
            'address_label' => $variant === 'cards' ? 'storefront.contact_address' : null,
            'phone_label' => $variant === 'cards' ? 'storefront.contact_phone' : null,
            'email_label' => $variant === 'cards' ? 'storefront.contact_email' : null,
            'zalo_label' => $variant === 'cards' ? 'storefront.contact_zalo_cta' : null,
            'link_label' => $variant === 'job' ? 'storefront.job_detail' : 'storefront.view_detail',
            'empty_text' => $variant === 'job' ? 'storefront.no_jobs' : null,
            default => null,
        };
        if ($key === null) {
            return $prop === 'zalo_label' ? 'Zalo' : null;
        }

        return Cast::string(__($key, [], $locale));
    }

    /**
     * @param  list<string>  $members
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     */
    private static function summary(string $key, string $type, array $members, array $props, array $schema, string $locale): string
    {
        $count = Cast::string(__('entries.grp.n_items', ['n' => count($members)]));
        $text = static fn (string $prop): string => is_string($props[$prop] ?? null) ? trim($props[$prop]) : '';

        switch ($key) {
            case 'cat':
                return self::sideList($props);
            case 'ads':
                $ads = is_array($props['ads'] ?? null) ? count($props['ads']) : 0;

                return Cast::string($ads > 0 ? __('entries.grp.ads_n', ['n' => $ads]) : __('entries.grp.ads_none'));
            case 'text':
                $title = $text('heading') !== '' ? $text('heading') : $text('title');

                return $title !== '' ? self::cut($title, self::TITLE_CHARS) : $count;
            case 'show':
                $on = array_column(array_filter(LookRows::ticks($type, $schema, $props), static fn (array $tick): bool => $tick['on']), 'label');

                return $on !== [] ? implode(', ', $on) : Cast::string(__('entries.grp.show_none'));
            case 'media':
                $image = false;
                foreach ($members as $prop) {
                    $spec = $schema[$prop] ?? null;
                    $image = $image || (is_array($spec) && ($spec['type'] ?? null) === 'image' && ! in_array($props[$prop] ?? null, [null, '', 0], true));
                }
                $line = Cast::string(__($image ? 'entries.grp.has_image' : 'entries.grp.no_image'));

                return $type === 'video' && $text('url') !== '' ? $line.' · '.Cast::string(__('entries.grp.has_video')) : $line;
            case 'btn':
                $labels = [];
                foreach ($members as $prop) {
                    if (str_ends_with($prop, '_label') && $text($prop) !== '') {
                        $labels[] = $text($prop);
                    }
                }

                return $labels !== [] ? implode(' · ', $labels) : Cast::string(__('entries.grp.no_button'));
            case 'list':
                $items = 0;
                foreach ($members as $prop) {
                    $items += is_array($props[$prop] ?? null) ? count($props[$prop]) : 0;
                }

                return Cast::string(__('entries.grp.n_items', ['n' => $items]));
            case 'src':
                return isset(CategoryPicker::VOCABULARIES[$type]) ? self::source($type, $props, $schema, $locale) : $count;
            case 'contact':
                $phone = (string) preg_replace('/^tel:/i', '', $text('phone'));
                $address = (string) preg_replace('/\s+/u', ' ', $text('address'));

                return match (true) {
                    trim($phone) !== '' => trim($phone),
                    $address !== '' => self::cut($address, self::ADDRESS_CHARS),
                    default => $count,
                };
            default:
                return $count;
        }
    }

    /**
     * Where the list beside the home slider comes from, a menu by its name.
     *
     * @param  array<array-key, mixed>  $props
     */
    private static function sideList(array $props): string
    {
        $from = SliderListPicker::from($props);
        if ($from !== 'menu') {
            return Cast::string(__('entries.opt_cat_from_'.$from));
        }
        $key = $props['cat_menu'] ?? null;
        if (! is_string($key) || $key === '') {
            return Cast::string(__('entries.grp.menu_unset'));
        }
        $menu = array_find(app(SliderListPicker::class)->menus([['type' => SliderListPicker::TYPE, 'props' => $props]]), static fn (array $menu): bool => $menu['key'] === $key);

        return Cast::string($menu !== null ? __('entries.grp.menu_named', ['name' => $menu['name']]) : __('entries.grp.menu_gone'));
    }

    /**
     * A data grid's source: «{category} · {N} bài · {order}», or «Chọn tay · N sản phẩm» for a hand-
     * picked list; the category named in the language being edited.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     */
    private static function source(string $type, array $props, array $schema, string $locale): string
    {
        $products = $type !== GridCategoryKey::TYPE;
        $unit = $products ? 'entries.grp.n_products' : 'entries.grp.n_posts';
        if (! $products && EntryGridComponent::picked($props)) {
            $picked = is_array($props['entry_keys'] ?? null) ? count($props['entry_keys']) : 0;

            return Cast::string(__('entries.opt_entry_source_picked')).' · '.Cast::string(__($unit, ['n' => $picked]));
        }
        $from = $products && in_array($props['source'] ?? null, SectionProps::PRODUCT_SOURCES, true) ? $props['source'] : 'latest';
        if ($products && $from === 'picked') {
            $picked = is_array($props['product_keys'] ?? null) ? count($props['product_keys']) : 0;

            return Cast::string(__('entries.grp.picked')).' · '.Cast::string(__($unit, ['n' => $picked]));
        }

        $spec = $schema['limit'] ?? null;
        $default = is_array($spec) && is_int($spec['default'] ?? null) ? $spec['default'] : 6;
        $limit = is_numeric($props['limit'] ?? null)
            ? min(ListDisplay::LIMIT_MAX, max(ListDisplay::LIMIT_MIN, Cast::int($props['limit'])))
            : $default;
        $sort = SectionProps::choice($props, 'sort', $products ? SectionProps::PRODUCT_SORTS : SectionProps::ENTRY_SORTS);
        if (in_array($sort, SectionProps::PRICE_SORTS, true) && ! app(CatalogMode::class)->showsPrice()) {
            $sort = 'newest'; // as the page draws it
        }

        return implode(' · ', [
            $products && $from === 'latest' ? Cast::string(__('entries.grp.latest')) : self::category($type, $props, $locale),
            Cast::string(__($unit, ['n' => $limit])),
            Cast::string(__('entries.grp.sort_'.$sort)),
        ]);
    }

    /** @param  array<array-key, mixed>  $props */
    private static function category(string $type, array $props, string $locale): string
    {
        $key = $props['taxonomy_key'] ?? null;
        if (is_string($key) && $key !== '') {
            $chosen = CategoryPicker::chosen(app(CategoryPicker::class)->options($type, $locale), $key);

            return $chosen !== null
                ? (string) preg_replace('/^(— )+/u', '', $chosen['label'])
                : Cast::string(__('entries.cat_pick_gone'));
        }
        $slug = $type === GridCategoryKey::TYPE && is_string($props['taxonomy_slug'] ?? null) ? trim($props['taxonomy_slug']) : '';
        if ($slug !== '') {
            return $slug;
        }

        return Cast::string(__($type === GridCategoryKey::TYPE ? 'entries.grp.no_category' : 'entries.grp.no_product_category'));
    }

    private static function cut(string $text, int $chars): string
    {
        return mb_strlen($text) > $chars ? rtrim(mb_substr($text, 0, $chars - 1)).'…' : $text;
    }
}
