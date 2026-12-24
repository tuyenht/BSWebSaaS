<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

/**
 * The buttons of the home slider («Băng chuyển ảnh», hero_slider): each slide holds its own two
 * buttons (`slides[n].cta_label` / `cta_url` and `cta2_label` / `cta2_url`, each link with its typed
 * value `<prop>_do`, ButtonLink). A slide whose button label is blank has no such button.
 *
 * An older block kept one pair of buttons for the whole band, at the top of its props. The page never
 * reads them. move() gives every slide the band's button fields it does not hold yet (board 27
 * `slMig`) and drops the band's own; a link moves with its typed value as one, so a slide that holds
 * either part of a link keeps its own. The page, shared-block and category-band editors (on opening,
 * saving and previewing), a restored version, the block slots and a content pack run it. A copy of a
 * stored body (a duplicate, an AI translation, a pending change put live) is taken as it is, and
 * relies on cms:slider-slide-buttons having run.
 */
final class SlideButtons
{
    public const string TYPE = 'hero_slider';

    /** The most bytes move() adds to one slider (the band's fields times its slides): as much as a whole page body may hold. */
    public const int MAX_COPIED_BYTES = 262_144;

    /** The band's button fields an older block holds, in groups that move together (a link with its typed value). */
    private const array GROUPS = [
        ['cta_label'],
        ['cta_url', 'cta_url'.ButtonLink::SUFFIX],
        ['cta2_label'],
        ['cta2_url', 'cta2_url'.ButtonLink::SUFFIX],
    ];

    /**
     * Whether a block's props still hold a button of the band (the older shape).
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function hasBand(array $props): bool
    {
        foreach (self::GROUPS as $group) {
            foreach ($group as $key) {
                if (array_key_exists($key, $props)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether giving each slide its copy of the band's button fields would add more than
     * MAX_COPIED_BYTES: a few long values times very many slides, which only a made-up request sends.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function tooLargeToMove(array $props): bool
    {
        $slides = is_array($props['slides'] ?? null) ? count($props['slides']) : 0;
        $band = array_intersect_key($props, array_flip(array_merge(...self::GROUPS)));

        return $band !== [] && $slides * strlen(serialize($band)) > self::MAX_COPIED_BYTES;
    }

    /**
     * $props with the band's buttons moved onto each slide that holds none of its own (a field at a
     * time; a link and its typed value together) and the band's own fields dropped. Props with no
     * band button come back as they were, so a second run changes nothing. So do props too large to
     * copy (tooLargeToMove): the check of what is stored (ValidPageJson) refuses them.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    public static function move(array $props): array
    {
        if (! self::hasBand($props) || self::tooLargeToMove($props)) {
            return $props;
        }

        $slides = is_array($props['slides'] ?? null) ? $props['slides'] : [];
        foreach ($slides as $n => $slide) {
            if (! is_array($slide)) {
                continue;
            }
            foreach (self::GROUPS as $group) {
                if (self::holdsAny($slide, $group)) {
                    continue;
                }
                foreach ($group as $key) {
                    if (array_key_exists($key, $props)) {
                        $slide[$key] = $props[$key];
                    }
                }
            }
            $slides[$n] = $slide;
        }
        if (array_key_exists('slides', $props)) {
            $props['slides'] = $slides;
        }
        foreach (self::GROUPS as $group) {
            foreach ($group as $key) {
                unset($props[$key]);
            }
        }

        return $props;
    }

    /**
     * $value with every slider's buttons lifted back onto the band, as a body saved before they moved to
     * the slides held them: per button group the value most slides hold (the first on a tie) becomes the
     * band's and leaves the slides that hold it. $rank picks the next most common distinct value instead
     * (0 = the most common; past the last one, the last), so a caller can try every value a slide holds.
     * Anything that is no slider comes back as it was. Only used to recognise a stored content-pack hash
     * taken in that older shape.
     */
    public static function liftToBand(mixed $value, int $rank = 0): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $child) {
            $value[$key] = self::liftToBand($child, $rank);
        }
        if (($value['type'] ?? null) !== self::TYPE || ! is_array($value['props'] ?? null) || ! is_array($value['props']['slides'] ?? null)) {
            return $value;
        }

        $props = $value['props'];
        $slides = $props['slides'];
        foreach (self::GROUPS as $group) {
            $tally = [];
            $first = [];
            foreach ($slides as $slide) {
                if (! is_array($slide) || ! self::holdsAny($slide, $group)) {
                    continue;
                }
                $held = array_intersect_key($slide, array_flip($group));
                $id = json_encode($held);
                $tally[$id] = ($tally[$id] ?? 0) + 1;
                $first[$id] ??= $held;
            }
            if ($tally === []) {
                continue;
            }
            arsort($tally);
            $ids = array_keys($tally);
            $band = $first[$ids[min($rank, count($ids) - 1)]];
            foreach ($slides as $n => $slide) {
                if (is_array($slide) && self::holdsAny($slide, $group) && array_intersect_key($slide, array_flip($group)) === $band) {
                    $slides[$n] = array_diff_key($slide, $band);
                }
            }
            $props = $band + $props;
        }
        $props['slides'] = $slides;
        $value['props'] = $props;

        return $value;
    }

    /**
     * A block list with every slider's buttons moved (move()), and how many blocks changed.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array{blocks: array<array-key, mixed>, moved: int}
     */
    public static function moveAll(array $blocks): array
    {
        $moved = 0;
        foreach ($blocks as $i => $block) {
            if (is_array($block) && ($block['type'] ?? null) === self::TYPE && is_array($block['props'] ?? null) && self::hasBand($block['props'])) {
                if (self::tooLargeToMove($block['props'])) {
                    continue;
                }
                $block['props'] = self::move($block['props']);
                $blocks[$i] = $block;
                $moved++;
            }
        }

        return ['blocks' => $blocks, 'moved' => $moved];
    }

    /**
     * The two buttons slide $slide shows, from its own fields: each its label and the props its link is
     * read from (ButtonLink::of).
     *
     * @param  array<array-key, mixed>  $slide
     * @return array{cta: array{label: string, link: array{href: string, blank: bool, download: bool}|null}, cta2: array{label: string, link: array{href: string, blank: bool, download: bool}|null}}
     */
    public static function forSlide(array $slide): array
    {
        $button = static fn (string $name): array => [
            'label' => SectionProps::text($slide, $name.'_label'),
            'link' => ButtonLink::of($slide, $name.'_url'),
        ];

        return ['cta' => $button('cta'), 'cta2' => $button('cta2')];
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @param  list<string>  $keys
     */
    private static function holdsAny(array $item, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $item)) {
                return true;
            }
        }

        return false;
    }
}
