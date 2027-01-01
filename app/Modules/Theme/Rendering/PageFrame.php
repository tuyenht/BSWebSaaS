<?php

declare(strict_types=1);

namespace App\Modules\Theme\Rendering;

use App\Modules\Shared\Support\Cast;

/**
 * «Khung trang»: what stands around the content of one page — the header, the footer, a bar of links to
 * the page's sections and a side column. One choice per page, the same in every language, kept in the
 * page's `meta.frame` with only what differs from the website's own frame, so a page that follows the
 * website stores nothing. Any value the lists below do not hold reads as the website's.
 *
 * It chooses whether and how the website's header and footer are drawn; what they hold is set in one
 * place only (the «Đầu trang & chân trang» screen).
 *
 * @phpstan-type Frame array{head: string, foot: string, toc: bool, side: string, side_from: string}
 */
final class PageFrame
{
    /** Where the page keeps it, inside `meta`. */
    public const string META_KEY = 'frame';

    /** The website's · transparent over the first photo · logo and phone only · shown once the visitor scrolls · none. */
    public const array HEADS = ['site', 'over', 'mini', 'scroll', 'none'];

    /** The website's · one line with the company's details · none. */
    public const array FOOTS = ['site', 'mini', 'none'];

    public const array SIDES = ['none', 'left', 'right'];

    /** The pages of the same group · the website's own side column. */
    public const array SIDE_SOURCES = ['group', 'shared'];

    /** The place in the page the side column's blocks are drawn in (PageRenderer's slots). */
    public const string SIDE_SLOT = 'page_side';

    /** @var Frame */
    public const array SITE = ['head' => 'site', 'foot' => 'site', 'toc' => false, 'side' => 'none', 'side_from' => 'group'];

    /** The ready-made choices: each the website's frame with these parts changed. */
    public const array PRESETS = [
        'site' => [],
        'over' => ['head' => 'over'],
        'ads' => ['head' => 'mini', 'foot' => 'mini'],
        'blank' => ['head' => 'none', 'foot' => 'none'],
        'one' => ['toc' => true],
        'side' => ['side' => 'right'],
    ];

    /** The frame that matches none of the ready-made ones. */
    public const string CUSTOM = 'custom';

    /** The parts that stand beside or above the text: a page drawn with a table of contents of its own has neither. */
    private const array BESIDE = ['toc' => false, 'side' => 'none'];

    /** The blocks an opening photo or title band can be: none of them is an entry of the contents bar. */
    public const array OPENINGS = ['hero', 'hero_slider', 'page_header'];

    /** The blocks a transparent header can lie over. */
    private const array UNDER_HEADER = ['hero', 'hero_slider', 'page_header', 'cta'];

    /** The contents bar appears from this many sections with a name; fewer need no list of them. */
    public const int TOC_MIN = 3;

    /**
     * A frame with every part, from anything stored or sent.
     *
     * @return Frame
     */
    public static function read(mixed $value): array
    {
        $given = is_array($value) ? $value : [];
        $pick = static function (string $key, array $options) use ($given): string {
            $value = $given[$key] ?? null;

            return is_string($value) && in_array($value, $options, true) ? $value : (string) self::SITE[$key];
        };

        return [
            'head' => $pick('head', self::HEADS),
            'foot' => $pick('foot', self::FOOTS),
            'toc' => ($given['toc'] ?? false) === true,
            'side' => $pick('side', self::SIDES),
            'side_from' => $pick('side_from', self::SIDE_SOURCES),
        ];
    }

    /**
     * The values of the header or the footer a visitor's page is drawn with, in the lists' order
     * (config storefront.page_frame): one it cannot draw yet shows the website's, and is not offered.
     *
     * @return list<string>
     */
    public static function drawn(string $part): array
    {
        return array_values(array_intersect($part === 'head' ? self::HEADS : self::FOOTS, Cast::strings(config('storefront.page_frame.'.$part))));
    }

    /**
     * The same frame with the website's own header or footer in place of one it cannot draw yet.
     *
     * @param  Frame  $frame
     * @return Frame
     */
    public static function asDrawn(array $frame): array
    {
        foreach (['head', 'foot'] as $part) {
            if (! in_array($frame[$part], self::drawn($part), true)) {
                $frame[$part] = self::SITE[$part];
            }
        }

        return $frame;
    }

    /**
     * The same frame on the layout with a table of contents of its own (a legal text).
     *
     * @param  Frame  $frame
     * @return Frame
     */
    public static function withoutBeside(array $frame): array
    {
        return self::read(self::BESIDE + $frame);
    }

    /**
     * The frame a page's `meta` holds. The home page always keeps a footer (it carries the company's
     * details), whatever was stored before the page became the home page.
     *
     * @return Frame
     */
    public static function ofMeta(mixed $meta, bool $home = false): array
    {
        $frame = self::read(is_array($meta) ? ($meta[self::META_KEY] ?? null) : null);

        return $home ? self::forHome($frame) : $frame;
    }

    /**
     * @param  Frame  $frame
     * @return Frame
     */
    public static function forHome(array $frame): array
    {
        return $frame['foot'] === 'none' ? ['foot' => self::SITE['foot']] + $frame : $frame;
    }

    /**
     * `meta` with this frame in it: only the parts that differ from the website's, and no key at all for
     * a page that follows the website.
     *
     * @param  array<array-key, mixed>  $meta
     * @param  Frame  $frame
     * @return array<array-key, mixed>
     */
    public static function intoMeta(array $meta, array $frame): array
    {
        unset($meta[self::META_KEY]);
        $own = self::stored($frame);

        return $own === [] ? $meta : $meta + [self::META_KEY => $own];
    }

    /**
     * The parts of a frame that differ from the website's. Where the side column reads from means
     * nothing without one.
     *
     * @param  Frame  $frame
     * @return array<string, string|bool>
     */
    public static function stored(array $frame): array
    {
        $own = array_filter($frame, static fn (string|bool $value, string $key): bool => $value !== self::SITE[$key], ARRAY_FILTER_USE_BOTH);
        if ($frame['side'] === 'none') {
            unset($own['side_from']);
        }

        return $own;
    }

    /**
     * The frame a ready-made choice gives; the source of the side column stays as it was.
     *
     * @param  Frame  $from
     * @return Frame|null null for a name that is none of them
     */
    public static function preset(string $name, array $from = self::SITE): ?array
    {
        return isset(self::PRESETS[$name]) ? self::read(self::PRESETS[$name] + ['side_from' => $from['side_from']]) : null;
    }

    /**
     * The ready-made choice a frame is, or CUSTOM.
     *
     * @param  Frame  $frame
     */
    public static function presetOf(array $frame): string
    {
        foreach (array_keys(self::PRESETS) as $name) {
            if (array_diff_key(self::read(self::PRESETS[$name]), ['side_from' => true]) === array_diff_key($frame, ['side_from' => true])) {
                return $name;
            }
        }

        return self::CUSTOM;
    }

    /**
     * Whether a transparent header can lie over this block when it leads the page: a wide photo or band,
     * not a slider with a list or advertising photos beside it (the header would cross the columns).
     *
     * @param  array<array-key, mixed>|null  $block
     */
    public static function liesUnder(?array $block): bool
    {
        if ($block === null || ! in_array($block['type'] ?? null, self::UNDER_HEADER, true)) {
            return false;
        }
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];

        return in_array($props['cat_from'] ?? 'none', ['none', '', null], true) && in_array($props['ads'] ?? [], [[], null], true);
    }
}
