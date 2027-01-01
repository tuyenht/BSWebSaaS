<?php

declare(strict_types=1);

namespace App\Modules\Theme\Rendering;

use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\StyleProps;

/**
 * The bar of links to a page's sections («Thanh mục lục», PageFrame): one entry for each block with a
 * name, in the page's order. The name is the block's own short one (nav_label), else its heading. The
 * opening photo or title band, a hidden block and a block left out (nav_hide) have none; the entry of a
 * block shown on some screens only goes with it (StyleProps::hideClass). Pure data, no state, no query.
 */
final class PageContents
{
    /** The start of an anchor made for a block that has none of its own. */
    private const string ANCHOR = 'phan-';

    /**
     * The entries, and the body with an anchor on every block they lead to. Nothing (and the body as it
     * was) under PageFrame::TOC_MIN entries.
     *
     * @param  array<string, mixed>  $body
     * @return array{body: array<string, mixed>, items: list<array{id: string, label: string, class: string}>}
     */
    public static function of(array $body): array
    {
        $blocks = is_array($body['blocks'] ?? null) ? $body['blocks'] : [];
        $taken = [];
        foreach ($blocks as $block) {
            if (is_array($block) && ($anchor = self::anchor($block)) !== null) {
                $taken[$anchor] = true;
            }
        }

        $items = [];
        $seen = [];
        $n = 0;
        foreach (self::entries($blocks) as $key => $entry) {
            if ($entry['hide'] || $entry['label'] === '' || ! is_array($blocks[$key])) {
                continue;
            }
            $id = self::anchor($blocks[$key]);
            if ($id === null || isset($seen[$id])) {
                do {
                    $id = self::ANCHOR.++$n;
                } while (isset($taken[$id]));
                $blocks[$key]['props'] = ['anchor_id' => $id] + (is_array($blocks[$key]['props'] ?? null) ? $blocks[$key]['props'] : []);
            }
            $seen[$id] = true;
            $items[] = ['id' => $id, 'label' => $entry['label'], 'class' => StyleProps::hideClass(is_array($blocks[$key]['props'] ?? null) ? $blocks[$key]['props'] : [])];
        }

        return count($items) < PageFrame::TOC_MIN
            ? ['body' => $body, 'items' => []]
            : ['body' => ['blocks' => $blocks] + $body, 'items' => $items];
    }

    /**
     * Every block that can be an entry, by its place in the list: its heading, its own short name, what
     * the bar prints (empty: nothing to print) and whether it is left out.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, array{heading: string, own: string, label: string, hide: bool}>
     */
    public static function entries(array $blocks): array
    {
        $entries = [];
        $first = true;
        foreach ($blocks as $key => $block) {
            if (! is_array($block) || HiddenBlocks::is($block)) {
                continue;
            }
            $opening = $first && in_array($block['type'] ?? null, PageFrame::OPENINGS, true);
            $first = false;
            if ($opening) {
                continue;
            }
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            $heading = self::text($props['heading'] ?? null);
            $heading = $heading !== '' ? $heading : self::text($props['title'] ?? null);
            $own = mb_substr(self::text($props['nav_label'] ?? null), 0, StyleProps::NAV_LABEL_MAX);
            $entries[$key] = ['heading' => $heading, 'own' => $own, 'label' => $own !== '' ? $own : $heading, 'hide' => ($props['nav_hide'] ?? null) === 'yes'];
        }

        return $entries;
    }

    /** @param  array<array-key, mixed>  $block */
    private static function anchor(array $block): ?string
    {
        $anchor = is_array($block['props'] ?? null) ? ($block['props']['anchor_id'] ?? null) : null;

        return is_string($anchor) && preg_match(StyleProps::ANCHOR_PATTERN, $anchor) === 1 && ! in_array($anchor, StyleProps::LAYOUT_IDS, true) ? $anchor : null;
    }

    /** A heading is plain text (the section escapes it): a «<» in it is a character, never a tag. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : '';
    }
}
