<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;

/**
 * Reads the choice props of a section at render time (pure, no query). An `enum` prop picks one look
 * from a fixed list: ValidPageJson refuses any other value at save, and here a stored value that is
 * missing or not in the list falls back to the default, so a prop can never select a partial or a
 * class that is not registered. Numbers are clamped the same way.
 *
 * The option lists live here so a block's schema, its component and its view share one list.
 */
final class SectionProps
{
    /** The band behind a section: the page, the card surface, a light tint or the dark colour. */
    public const array BG = ['none', 'surface', 'tint', 'dark'];

    /** The look of an article list; `zigzag` is a row per item with the photo alternating left and right, `job` a card of short facts and a badge (job postings; with `tabs: filter` it adds filter buttons by sub-category). Append-only. */
    public const array ENTRY_GRID_VARIANTS = ['list', 'icon-cards', 'project-cards', 'news-cards', 'zigzag', 'job'];

    /**
     * News tabs of an article list: none (today's look), one tab per published sub-category, or the
     * same tabs with the filter behaviour (it draws like `auto` until the jobs part is built). Append-only.
     */
    public const array ENTRY_GRID_TABS = ['off', 'auto', 'filter'];

    /** The looks that can carry tabs: the card looks (the plain list and the rows have no tab panel). */
    public const array TAB_VARIANTS = ['icon-cards', 'project-cards', 'news-cards'];

    /** The most tabs a block draws, and the fewest it needs (below that the list is drawn plain). */
    public const int TABS_MAX = 3;

    public const int TABS_MIN = 2;

    /** Where a product grid takes its products from: the newest, one category or a hand-picked list. Append-only. */
    public const array PRODUCT_SOURCES = ['latest', 'category', 'picked'];

    /** The order of the newest/category sources. Append-only. */
    public const array PRODUCT_SORTS = ['newest', 'oldest', 'price_asc', 'price_desc', 'featured', 'title'];

    /** What a product grid does with a product that is out of stock. Append-only. */
    public const array PRODUCT_OUT_OF_STOCK = ['show', 'last', 'hide'];

    /** The orders by the price a visitor sees: they say nothing on a website that shows no price. */
    public const array PRICE_SORTS = ['price_asc', 'price_desc'];

    /** The most products a hand-picked list holds. */
    public const int PRODUCT_PICK_MAX = 24;

    /** Where an article grid's posts come from: its category, or a hand-picked list. */
    public const array ENTRY_SOURCES = ['category', 'picked'];

    /** The most posts a hand-picked article grid can hold. */
    public const int ENTRY_PICK_MAX = 12;

    /** The order of an article grid's category. Append-only. */
    public const array ENTRY_SORTS = ['newest', 'oldest', 'title'];

    /** The most of its first items a list block can skip. */
    public const int LIST_OFFSET_MAX = 20;

    /** The list beside the home slider: where it comes from, its side, its small pictures, and how many rows. */
    public const array SLIDER_LISTS = ['none', 'cats', 'menu'];

    public const array SLIDER_LIST_SIDES = ['left', 'right'];

    public const array SLIDER_LIST_ICONS = ['yes', 'no'];

    public const int SLIDER_LIST_ROWS = 9;

    public const int SLIDER_LIST_MIN = 3;

    public const int SLIDER_LIST_MAX = 12;

    /** The most advertising photos beside the home slider. */
    public const int SLIDER_ADS_MAX = 2;

    /** A ulid as the screens print it (26 characters of Crockford base32), either case. */
    public const string ULID_PATTERN = '/^[0-9A-HJKMNP-TV-Z]{26}$/i';

    /** About: the plain text beside a photo, a letter (greeting in bold, the last two paragraphs the signature) or a showcase (a rule under the heading, a dark pill button with an arrow). Append-only. */
    public const array ABOUT_VARIANTS = ['default', 'letter', 'showcase'];

    /** The band behind an about block: the page's own colour, the surface (white) or the tint. Append-only. */
    public const array ABOUT_BG = ['none', 'surface', 'tint'];

    /** Where the about photo is cropped when the frame is shorter than the picture. Append-only. */
    public const array ABOUT_IMAGE_FOCUS = ['center', 'top', 'bottom'];

    /** The shape of the about photo's frame; auto = 4:3 on a phone and as tall as the text beside it on a wide screen. */
    public const array ABOUT_IMAGE_RATIOS = ['auto', '4:3', '16:9', '1:1'];

    /** The corners of the about photo, in the order the panel offers them. */
    public const array ABOUT_IMAGE_CORNERS = ['none', 'soft', 'round'];

    /** How many shortcut tiles an about block holds. */
    public const int ABOUT_LINKS_MAX_ITEMS = 4;

    public const array PRODUCT_GRID_VARIANTS = ['grid', 'overlay'];

    /** The CTA looks: today's centered band, the rounded band, text left and buttons right (split), or a dark card inside the page width (card). Append-only. */
    public const array CTA_VARIANTS = ['default', 'rounded', 'split', 'card'];

    /** The second button of the card look: an outline, or the Zalo brand blue. Append-only. */
    public const array CTA_BUTTON2_TONES = ['outline', 'zalo'];

    /** The process looks: white cards with a round number, or grey cards with a big numeral. Append-only. */
    public const array PROCESS_VARIANTS = ['default', 'numeral'];

    /** The block beside a call to action: nothing (today's look) or up to three stats (default variant only). */
    public const array CTA_SIDES = ['none', 'stats'];

    public const int CTA_SIDE_MAX_ITEMS = 3;

    /** Stats look: the plain band, or a card floating up over the band above it. */
    public const array STATS_VARIANTS = ['default', 'floating'];

    /** The title band without a photo: the diagonal pattern on or off; the mark above its title: none or the gold tick. */
    public const array BAND_PATTERNS = ['on', 'off'];

    public const array BAND_MARKS = ['none', 'check'];

    /** What a stat's value means: a counted number, years since a start year, or a year printed as is. Append-only. */
    public const array STAT_KINDS = ['number', 'years', 'year'];

    public const array CONTACT_VARIANTS = ['list', 'cards'];

    /** Append-only. `icon-cards` draws each item as the shared icon card (theme::partials.sf-card). */
    public const array FEATURES_VARIANTS = ['default', 'top-rule', 'icon-head', 'icon-cards'];

    /** The glyphs of the quick-links tiles: keys of theme::partials.sf-icon that suit a link. */
    public const array QUICK_LINK_ICONS = ['link', 'phone', 'email', 'address', 'map', 'building', 'license', 'info', 'document', 'video', 'none'];

    /** Columns on a wide screen; a phone always shows one (gallery two). Stored as the digit string. */
    public const array GALLERY_COLUMNS = ['3', '2', '4', '1'];

    /** Where a gallery picture's caption goes: under the photo, or on it over a dark fade. Append-only. */
    public const array GALLERY_CAPTIONS = ['below', 'overlay'];

    /** How wide a video block's player is: the narrow column, or the page's full content width. Append-only. */
    public const array VIDEO_WIDTHS = ['narrow', 'wide'];

    public const array FAQ_COLUMNS = ['1', '2'];

    /** FAQ looks: folding questions (the default) or open headings with their answers. Append-only. */
    public const array FAQ_STYLES = ['accordion', 'open'];

    /** What a side column's list names: the categories of the page's branch, or the posts of its own category (the current one marked). Append-only. */
    public const array CATEGORY_LIST_SOURCES = ['categories', 'posts'];

    /** Whether the list shows each category's post count. Append-only. */
    public const array CATEGORY_LIST_COUNTS = ['hide', 'show'];

    /** Team: three or four members across on a wide screen (two on a phone). */
    public const array TEAM_VARIANTS = ['grid-3', 'grid-4'];

    /** Testimonials: two or three cards across on a wide screen (one on a phone). */
    public const array TESTIMONIAL_VARIANTS = ['grid-2', 'grid-3'];

    /** Quick links: a 2x2 grid, one row (up to four across), or wrapping pills. */
    public const array QUICK_LINK_VARIANTS = ['grid-2x2', 'row', 'pill'];

    /**
     * The "display" group of every list block (articles, products, partners, testimonials, team,
     * features, branches): how the items are laid out, how many across, what a phone does, whether it
     * rotates by itself, the arrows, and whether a row that scrolls goes round (`loop`: `auto` = past
     * the last card a swipe, an arrow or the rotation runs on into the first; `off` = it stops at the ends).
     * `layout: slider_small` = a grid on a wide screen (1024px and up) and a row that scrolls below it (the
     * phone still follows `mobile`). `advance` = how far an arrow or the rotation moves: `item` one card,
     * `view` every card in view at once (8 cards four across = two views); a block saved without the key
     * moves one card, as it did before the key existed. Every value is stored as a string; the list order is
     * append-only (a stored value is never renamed). `auto` is the block type's own rule, read from
     * the table in ListDisplay. The editor offers no control for the group yet (group `display`).
     * A block whose items are typed by hand has no page to lead to, so it takes this group alone.
     */
    public const array LIST_LAYOUT = [
        'layout' => ['type' => 'enum', 'options' => ['auto', 'grid', 'slider', 'slider_small'], 'default' => 'auto', 'group' => 'display'],
        'columns' => ['type' => 'enum', 'options' => ['auto', '2', '3', '4'], 'default' => 'auto', 'group' => 'display'],
        'mobile' => ['type' => 'enum', 'options' => ['auto', 'swipe', 'two', 'one'], 'default' => 'auto', 'group' => 'display'],
        'autoplay' => ['type' => 'enum', 'options' => ['auto', 'off', '3', '5', '8'], 'default' => 'auto', 'group' => 'display'],
        'arrows' => ['type' => 'enum', 'options' => ['auto', 'always', 'none'], 'default' => 'auto', 'group' => 'display'],
        'loop' => ['type' => 'enum', 'options' => ['auto', 'off'], 'default' => 'auto', 'group' => 'display'],
        'advance' => ['type' => 'enum', 'options' => ['auto', 'item', 'view'], 'default' => 'auto', 'group' => 'display'],
    ];

    /**
     * The group of a list read from the site's own content (articles, products): LIST_LAYOUT plus the
     * "view all" button that leads to the full list.
     */
    public const array LIST_DISPLAY = self::LIST_LAYOUT + [
        'view_all' => ['type' => 'enum', 'options' => ['auto', 'show', 'hide'], 'default' => 'auto', 'group' => 'display'],
    ];

    /** Where a form block's map comes from: its own address (`embed`) or the site's branches (`branches`). Append-only. */
    public const array MAP_SOURCES = ['embed', 'branches'];

    /** How many columns a `columns` block has; a part set in a higher column is drawn in the last one. */
    public const array COLUMNS_COUNTS = ['2', '3', '4'];

    /** The column a part of a `columns` block stands in. */
    public const array COLUMNS_PLACES = ['1', '2', '3', '4'];

    /** What a part of a `columns` block is. Append-only; `text` is the default. */
    public const array COLUMNS_KINDS = ['heading', 'text', 'button', 'image', 'icon_box', 'divider', 'spacer'];

    /**
     * The fields each kind of part is drawn from (ItemFields).
     *
     * @var array<string, list<string>>
     */
    public const array COLUMNS_FIELDS = [
        'heading' => ['text', 'level'],
        'text' => ['text'],
        'button' => ['label', 'url', 'style'],
        'image' => ['image', 'alt', 'url'],
        'icon_box' => ['icon', 'title', 'text'],
        'divider' => [],
        'spacer' => ['size'],
    ];

    /** The heading level of a heading part (never h1: the page has its own). Default h3. */
    public const array COLUMNS_LEVELS = ['h2', 'h3', 'h4'];

    /** The height of a spacer part. Default m. */
    public const array COLUMNS_SIZES = ['s', 'm', 'l'];

    /** The looks of a button part: filled in the brand colour, or an outline. Append-only. */
    public const array COLUMNS_STYLES = ['solid', 'outline'];

    /** How two columns share the width: evenly, or one twice the other; three and four always share evenly. */
    public const array COLUMNS_RATIOS = ['equal', '1-2', '2-1'];

    /** The most parts one column of a `columns` block holds. */
    public const int COLUMNS_MAX_PARTS = 12;

    /** The most parts a `columns` block holds, over all its columns. */
    public const int COLUMNS_MAX_ITEMS = 48;

    /** The most items a list of a static block holds (the block's own list may set a lower `max`). */
    public const int MAX_ITEMS = 12;

    /**
     * The schema leaf of a choice prop.
     *
     * @param  list<string>  $options
     * @return array{type: 'enum', options: list<string>, default: string}
     */
    public static function enum(array $options): array
    {
        return ['type' => 'enum', 'options' => $options, 'default' => $options[0]];
    }

    /**
     * The stored choice when it is one of $options, else $default.
     *
     * @param  array<array-key, mixed>  $props
     * @param  list<string>  $options
     */
    public static function choice(array $props, string $key, array $options, ?string $default = null): string
    {
        $value = $props[$key] ?? null;

        return is_string($value) && in_array($value, $options, true) ? $value : ($default ?? $options[0]);
    }

    /**
     * How many of its first items a list block skips.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function listOffset(array $props): int
    {
        return self::clampInt($props, 'offset', 0, self::LIST_OFFSET_MAX, 0);
    }

    /**
     * A whole number within [$min, $max]; anything that is not a number gives $default.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function clampInt(array $props, string $key, int $min, int $max, int $default): int
    {
        $value = $props[$key] ?? null;

        return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
    }

    /** The first letter of a name, uppercase: the stand-in for a missing photo. */
    public static function initial(string $name): string
    {
        // Composed first, so a name pasted in decomposed form ("A" + combining accent) keeps its accent.
        $name = trim($name);
        $composed = \Normalizer::normalize($name, \Normalizer::FORM_C);

        return mb_strtoupper(mb_substr(is_string($composed) ? $composed : $name, 0, 1));
    }

    /**
     * A text prop, or $fallback when it is missing or blank.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function text(array $props, string $key, string $fallback = ''): string
    {
        $value = $props[$key] ?? null;

        return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : $fallback;
    }

    /**
     * The fields of one stat (a stats block's item and a call to action's side item share them).
     * `value` of the `years` kind is the start year, of the `year` kind the year itself.
     */
    public const array STAT_ITEM = [
        'kind' => ['type' => 'enum', 'options' => self::STAT_KINDS, 'default' => 'number'],
        'value' => ['type' => 'int', 'min' => 0, 'max' => 999_999_999_999],
        'suffix' => ['type' => 'text'],
        'label' => ['type' => 'text'],
    ];

    /** The unit a `years` stat always prints, whatever unit the item keeps: "7+" years. */
    public const string YEARS_SUFFIX = '+';

    /** The earliest year a `year` / `years` stat accepts. */
    public const int STAT_YEAR_MIN = 1900;

    /**
     * The current year in the site's timezone. A page cache added later must not keep a page across
     * 1 January, because a `years` stat prints this year minus its start year.
     */
    public static function currentYear(): int
    {
        return (int) CarbonImmutable::now(app(SiteTime::class)->zone())->format('Y');
    }

    /**
     * The stats to draw from a list prop, in order, each as {value, number, suffix, label, count, length}:
     * `number` prints the value with thousands separators and counts up (`count`); `years` prints
     * this year minus the start year with the unit locked to "+" ("7+": at least that many years), and
     * `year` the year itself, plain with no unit; neither counts up.
     * A unit that starts with a letter (m², tấn) gets a no-break space before it, in place of any space
     * typed before it; `+`, `%` and other signs stay against the number. `length` is how wide the number and its unit print, in digits
     * (a unit character counts 0.6, 5 at the least): the view shrinks a long number to fit its cell.
     * `at` is the item's place in the list, for the page builder.
     * This year is read (a settings query on a first use) only when an item is a year kind, so a block
     * of plain numbers costs nothing extra. An item with an unknown kind is a number; a year outside
     * 1900…this year, or an item with neither a number nor a label, is left out.
     *
     * @param  array<array-key, mixed>  $props
     * @return list<array{value: int|null, number: string, suffix: string, label: string, count: bool, length: int, at: int}>
     */
    public static function statEntries(array $props, string $key, int $max): array
    {
        $stats = [];
        $year = null;
        foreach (self::items($props, $key, $max) as $at => $item) {
            $kind = self::choice($item, 'kind', self::STAT_KINDS);
            $value = self::statNumber($item['value'] ?? null);
            $label = self::text($item, 'label');

            if ($kind !== 'number') {
                $year ??= self::currentYear();
                if ($value === null || $value < self::STAT_YEAR_MIN || $value > $year) {
                    continue;
                }
                $number = (string) ($kind === 'years' ? $year - $value : $value);
                $suffix = $kind === 'years' ? self::YEARS_SUFFIX : '';
                $stats[] = ['value' => $value, 'number' => $number, 'suffix' => $suffix, 'label' => $label, 'count' => false, 'length' => self::statLength($number, $suffix), 'at' => $at];

                continue;
            }

            if ($value === null && $label === '') {
                continue;
            }
            $number = $value === null ? '' : number_format($value, 0, ',', '.');
            // the editor's own space before a unit (" m²", saved by older blocks) gives way to the rule's
            $suffix = $value === null ? '' : mb_substr((string) preg_replace('/\A[\s\x{00A0}]+/u', '', self::text($item, 'suffix')), 0, 8);
            $suffix = preg_match('/\A\p{L}/u', $suffix) === 1 ? "\u{00A0}".$suffix : $suffix;
            $stats[] = [
                'value' => $value,
                'number' => $number,
                'suffix' => $suffix,
                'label' => $label,
                'count' => $value !== null,
                'length' => self::statLength($number, $suffix),
                'at' => $at,
            ];
        }

        return $stats;
    }

    private static function statLength(string $number, string $suffix): int
    {
        return max(5, (int) ceil(mb_strlen($number) + 0.6 * mb_strlen($suffix)));
    }

    /** The most numbers a stats block shows. */
    public const int STATS_MAX_ITEMS = 8;

    /**
     * The number of a stats item: a whole number from 0 to 999 999 999 999, typed as an int or as digits
     * (leading zeros allowed, as the save check accepts them), or null. The view and the page's
     * count-up flag both read it, so the script loads only when a number is actually shown.
     */
    public static function statNumber(mixed $raw): ?int
    {
        if (is_string($raw) && preg_match('/\A\d{1,15}\z/', trim($raw)) === 1) {
            $raw = (int) trim($raw);
        }

        return is_int($raw) && $raw >= 0 && $raw <= 999_999_999_999 ? $raw : null;
    }

    /**
     * The first $max entries of a list prop that are objects, re-indexed; anything else is dropped.
     *
     * @param  array<array-key, mixed>  $props
     * @return list<array<array-key, mixed>>
     */
    public static function items(array $props, string $key, int $max = self::MAX_ITEMS): array
    {
        $value = $props[$key] ?? null;

        return is_array($value) ? array_slice(array_values(array_filter($value, is_array(...))), 0, $max) : [];
    }

    /**
     * A price in whole dong as printed in Vietnamese ("1.500.000 ₫", the space is a no-break one), or
     * null when the price is unset or not above zero — the view then says "Liên hệ". Only an integer
     * or a string of digits counts; there is no float anywhere on the way.
     */
    public static function price(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/\A\d{1,15}\z/', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? number_format($value, 0, ',', '.')."\u{A0}₫" : null;
    }

    /**
     * The non-blank lines of a textarea prop, trimmed, at most $max of them.
     *
     * @return list<string>
     */
    public static function lines(mixed $value, int $max = self::MAX_ITEMS): array
    {
        if (! is_string($value)) {
            return [];
        }

        $lines = array_filter(array_map(trim(...), preg_split('/\R/u', $value) ?: []), static fn (string $line): bool => $line !== '');

        return array_slice(array_values($lines), 0, $max);
    }
}
