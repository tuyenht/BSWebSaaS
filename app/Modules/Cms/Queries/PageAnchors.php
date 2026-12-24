<?php

declare(strict_types=1);

namespace App\Modules\Cms\Queries;

use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\AnchorHost;
use App\Modules\Cms\Support\LayoutSlotBlocks;
use App\Modules\Cms\Support\ReusableBlockExpander;
use App\Modules\Forms\Components\FormComponent;
use App\Modules\Forms\Models\Form;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Rendering\ArticleToc;
use App\Modules\Theme\Rendering\LayoutSlots;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Whether a link to a place (#anchor) leads somewhere on the page as visitors get it: the one answer of
 * «Kiểm tra trước khi đăng» and of the button's own panel. A place is an anchor of the page's blocks, of a
 * published shared block in it (this language, else the default one: ReusableBlockExpander), of the
 * blocks a post's layout puts beside and below it, an id the layout prints, or a heading of the table of
 * contents (known by its prefix: the headings get their ids when the page is drawn). `#top` is the top of
 * any page. Any other address counts only when the whole of it is a valid place name
 * (StyleProps::ANCHOR_PATTERN), whatever it starts with.
 *
 * The page's own blocks answer without a query; the shared blocks, then the layout's slots, are read only
 * when a link is still without a place. So are the ids two blocks print from what they show, one query
 * each: a form's (from its key; one that is switched off is not drawn, so it prints none) and the rows of
 * «Danh sách bài» in its alternating look (the slugs of the posts listed: any published post of this website
 * in this language counts).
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
        $wanted = array_filter(array_unique($wanted), static fn (string $anchor): bool => strtolower($anchor) !== 'top');
        $names = array_filter($wanted, static fn (string $anchor): bool => preg_match(StyleProps::ANCHOR_PATTERN, $anchor) === 1);
        $left = array_filter($names, static fn (string $anchor): bool => ! in_array($anchor, $printed, true)
            && ! ($host->contents && str_starts_with($anchor, ArticleToc::PREFIX)));
        $left = array_diff($left, self::of($blocks));

        $drawn = $blocks;
        if ($left !== [] && BlockReference::ulids($blocks) !== []) {
            $expanded = $this->expander->expand(['blocks' => $blocks], [], $locale)['body']['blocks'] ?? [];
            $drawn = is_array($expanded) ? array_values(array_filter($expanded, is_array(...))) : [];
            $left = array_diff($left, self::of($drawn));
        }
        if ($left !== [] && $host->post) {
            foreach ($this->expander->expand(['blocks' => $blocks], $this->slotBlocks($locale, $host), $locale)['slots'] as $list) {
                $left = array_diff($left, self::of($list));
                $drawn = [...$drawn, ...$list];
            }
        }
        if (array_filter($left, static fn (string $anchor): bool => str_starts_with($anchor, FormComponent::ID_PREFIX)) !== []) {
            $left = array_diff($left, self::formIds($drawn));
        }
        if ($left !== [] && self::hasZigzag($drawn)) {
            $left = array_diff($left, self::postSlugs(array_values($left), $locale));
        }

        return array_values(array_diff($wanted, array_diff($names, $left)));
    }

    /**
     * The name of the shared block of $blocks that holds each of these anchors in $locale (the first that
     * does, as the page is drawn). One query for the names.
     *
     * @param  list<string>  $anchors
     * @param  array<array-key, mixed>  $blocks
     * @return array<string, string> anchor → name
     */
    public function sharedNames(array $anchors, array $blocks, string $locale): array
    {
        $ulids = $anchors === [] ? [] : BlockReference::ulids(array_values($blocks));
        if ($ulids !== []) {
            // all the bodies in one read (none when missing() has read them), then each block's own from those
            $this->expander->expand(['blocks' => array_values($blocks)], [], $locale);
        }
        $holders = [];
        foreach ($ulids as $ulid) {
            $inside = $this->expander->expand(['blocks' => [['type' => BlockReference::TYPE, 'props' => ['block' => $ulid]]]], [], $locale)['body']['blocks'] ?? [];
            foreach (array_intersect($anchors, self::of($inside)) as $anchor) {
                $holders[$anchor] ??= $ulid;
            }
        }
        if ($holders === []) {
            return [];
        }
        $names = [];
        foreach (ContentBlock::query()->whereIn('ulid', array_values(array_unique($holders)))->get(['ulid', 'name']) as $block) {
            $names[strtoupper($block->ulid)] = $block->name;
        }

        return array_filter(array_map(static fn (string $ulid): string => $names[$ulid] ?? '', $holders), static fn (string $name): bool => $name !== '');
    }

    /**
     * The ids the form blocks print (sections/form): the form's own, a number after it from the second copy.
     * A form that is switched off or gone is not drawn: no id, and no number taken. One query for the forms.
     * (The id of a key with a dash holds «_», which no place name does: missing() never asks for it.)
     *
     * @param  list<array<array-key, mixed>>  $blocks
     * @return list<string>
     */
    private static function formIds(array $blocks): array
    {
        $keys = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'form') {
                $key = is_array($block['props'] ?? null) ? Cast::string($block['props']['form_key'] ?? '') : '';
                $keys[] = $key !== '' ? $key : FormComponent::DEFAULT_KEY;
            }
        }
        $active = $keys === [] ? [] : Form::query()->whereIn('key', array_values(array_unique($keys)))->where('status', 'active')
            ->pluck('key')->map(Cast::string(...))->all();

        $ids = [];
        $copies = [];
        foreach ($keys as $key) {
            if (! in_array($key, $active, true)) {
                continue;
            }
            $base = FormComponent::domId($key);
            $copies[$base] = ($copies[$base] ?? 0) + 1;
            $ids[] = $copies[$base] > 1 ? $base.'--'.$copies[$base] : $base;
        }

        return $ids;
    }

    /** @param  list<array<array-key, mixed>>  $blocks */
    private static function hasZigzag(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'entry_grid' && is_array($block['props'] ?? null) && ($block['props']['variant'] ?? null) === 'zigzag') {
                return true;
            }
        }

        return false;
    }

    /**
     * Which of these are the slug of a published post of this website in $locale: the id of that post's row
     * (sections/entry_grid). No more than one list of posts holds.
     *
     * @param  list<string>  $wanted
     * @return list<string>
     */
    private static function postSlugs(array $wanted, string $locale): array
    {
        return array_values(array_map(Cast::string(...), EntryTranslation::query()
            ->join('entries', function (JoinClause $join): void {
                $join->on('entries.site_id', '=', 'entry_translations.site_id')->on('entries.id', '=', 'entry_translations.entry_id');
            })
            ->where('entries.type', 'post')
            ->where('entries.status', 'published')
            ->whereNull('entries.deleted_at')
            ->where('entry_translations.locale', $locale)
            // read as text: the comparison the (site_id, locale, (slug::text)) index serves under RLS
            ->whereIn(DB::raw('entry_translations.slug::text'), $wanted)
            ->limit(ListDisplay::LIMIT_MAX)
            ->pluck('entry_translations.slug')
            ->all()));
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
