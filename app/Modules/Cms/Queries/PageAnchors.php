<?php

declare(strict_types=1);

namespace App\Modules\Cms\Queries;

use App\Modules\Cms\Support\AnchorHost;
use App\Modules\Cms\Support\LayoutSlotBlocks;
use App\Modules\Cms\Support\ReusableBlockExpander;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Rendering\ArticleToc;
use App\Modules\Theme\Rendering\LayoutSlots;

/**
 * Whether a link to a place (#anchor) leads somewhere on the page as visitors get it: the one answer of
 * «Kiểm tra trước khi đăng» and of the button's own panel. A place is an anchor of the page's blocks, of a
 * published shared block in it (this language, else the default one: ReusableBlockExpander), of the
 * blocks a post's layout puts beside and below it, an id the layout prints, or a heading of the table of
 * contents (known by its prefix alone: the headings get their ids when the page is drawn). `#top` is the
 * top of any page.
 *
 * The page's own blocks answer without a query; the shared blocks, then the layout's slots, are read only
 * when a link is still without a place. Not known here: the rows of «Danh sách bài» in its alternating
 * look, whose ids come from the posts listed.
 */
final readonly class PageAnchors
{
    public function __construct(private ReusableBlockExpander $expander, private LayoutSlotBlocks $slots) {}

    /**
     * Those of $wanted (anchors without `#`) that lead nowhere on the page of $blocks in $locale.
     *
     * @param  list<string>  $wanted
     * @param  array<array-key, mixed>  $blocks
     * @return list<string>
     */
    public function missing(array $wanted, array $blocks, string $locale, AnchorHost $host): array
    {
        $blocks = array_values(array_filter($blocks, is_array(...)));
        $printed = [...StyleProps::LAYOUT_IDS, ...($host->post ? ArticleToc::LAYOUT_IDS : [])];
        $left = array_filter(array_unique($wanted), static fn (string $anchor): bool => strtolower($anchor) !== 'top'
            && ! in_array($anchor, $printed, true)
            && ! ($host->contents && str_starts_with($anchor, ArticleToc::PREFIX)));
        $left = array_diff($left, self::of($blocks));

        if ($left !== [] && BlockReference::ulids($blocks) !== []) {
            $left = array_diff($left, self::of($this->expander->expand(['blocks' => $blocks], [], $locale)['body']['blocks'] ?? []));
        }
        if ($left !== [] && $host->post) {
            foreach ($this->expander->expand(['blocks' => $blocks], $this->slotBlocks($locale, $host), $locale)['slots'] as $list) {
                $left = array_diff($left, self::of($list));
            }
        }

        return array_values($left);
    }

    /** @return array<string, list<array<array-key, mixed>>> */
    private function slotBlocks(string $locale, AnchorHost $host): array
    {
        $category = $host->category();
        $found = [];
        foreach (LayoutSlots::POST_SLOTS as $slot) {
            $found[$slot] = array_values(array_filter($this->slots->blocks($slot, $locale, $category), is_array(...)));
        }

        return array_filter($found);
    }

    /**
     * The anchors these blocks print as their ids (StyleProps::wrapper): a malformed one prints none.
     *
     * @return list<string>
     */
    private static function of(mixed $blocks): array
    {
        $anchors = [];
        foreach (is_array($blocks) ? $blocks : [] as $block) {
            $anchor = is_array($block) && is_array($block['props'] ?? null) ? ($block['props']['anchor_id'] ?? null) : null;
            if (is_string($anchor) && preg_match(StyleProps::ANCHOR_PATTERN, $anchor) === 1) {
                $anchors[] = $anchor;
            }
        }

        return $anchors;
    }
}
