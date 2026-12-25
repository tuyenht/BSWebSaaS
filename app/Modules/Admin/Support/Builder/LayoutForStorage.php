<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\SectionText;
use App\Modules\Theme\Components\SlideButtons;
use Illuminate\Validation\ValidationException;

/**
 * The editor's block list as it is stored: each formatted-text block names its library pictures by
 * id (EntryProseBody::allForStorage, one lookup for all of them). A picture that is not one of this
 * site's library pictures refuses: saving would drop it. One place for every path that turns the
 * editor's form into a body — saving (EditsBlockList) and the page builder's preview frame
 * (BuilderPreviewController) — so the frame shows exactly what a save would store. An article grid
 * that names its category by key keeps no old slug beside it (the key wins on the page; the slug would
 * only mislead). Each block keeps its
 * block id and source id (BlockIds) when well-formed and loses a malformed one; with $ids, a block
 * with none (or one an earlier block holds) gets a new one. The id a block has only while its form is
 * open (FormBlockIds) is taken off. The items of a block are always a list
 * (BlockLists). Holds no state.
 */
final readonly class LayoutForStorage
{
    /**
     * @param  array<array-key, mixed>  $blocks  the editor's form of the blocks
     * @param  bool  $keepForeign  do not refuse a picture of no library of this site (a layout put back
     *                             to the editor, whose form then leaves such a picture out, as on any load)
     * @param  bool  $ids  give every block a well-formed id (a page body; BlockIds::assign)
     * @return list<array{type: string, props: array<string, mixed>, id?: string, src?: string}>
     *
     * @throws ValidationException when a formatted-text block shows a picture of no library of this site
     */
    public function blocks(array $blocks, bool $keepForeign = false, bool $ids = false): array
    {
        $blocks = FormBlockIds::drop($blocks);
        if (self::tooBig($blocks)) {
            /** @var list<array{type: string, props: array<string, mixed>}> $blocks */
            return $blocks;
        }

        $blocks = BlockLists::blocks($blocks);
        $texts = app(EntryProseBody::class)->allForStorage(array_filter(array_map(self::html(...), $blocks), is_string(...)));
        $foreign = 0;
        foreach ($blocks as $index => $block) {
            if (is_array($block) && (array_key_exists('id', $block) || array_key_exists('src', $block))) {
                $block = BlockIds::keysOf($block) + array_diff_key($block, ['id' => true, 'src' => true]);
                $blocks[$index] = $block;
            }
            $props = is_array($block) ? ($block['props'] ?? null) : null;
            if (isset($texts[$index]) && is_array($block) && is_array($props)) {
                $props['html'] = $texts[$index]['html'];
                $block['props'] = $props;
                $blocks[$index] = $block;
                $foreign += $texts[$index]['foreign'];
            }
            if (is_array($block) && ($block['type'] ?? null) === GridCategoryKey::TYPE && is_array($props)
                && array_key_exists('taxonomy_slug', $props) && GridCategoryKey::of($props['taxonomy_key'] ?? null) !== null) {
                unset($props['taxonomy_slug']);
                $block['props'] = $props;
                $blocks[$index] = $block;
            }
            // the text of «Giới thiệu» and «Văn bản»: cleaned here as the body cast does, and kept in one place
            if (is_array($block) && is_array($props) && SectionText::has($block['type'] ?? null)) {
                $props = SectionText::settle($block['type'], $props);
                if (is_string($props['html'] ?? null)) {
                    $props['html'] = app(RichTextSanitizer::class)->simple($props['html']);
                }
                $block['props'] = $props;
                $blocks[$index] = $block;
            }
            // a slider still in the older shape is saved with each slide holding its own buttons
            if (is_array($block) && ($block['type'] ?? null) === SlideButtons::TYPE && is_array($props) && SlideButtons::hasBand($props)) {
                $block['props'] = SlideButtons::move($props);
                $blocks[$index] = $block;
            }
        }
        if ($foreign > 0 && ! $keepForeign) {
            throw ValidationException::withMessages(['blocks' => __('entries.ed.body_foreign_images', ['n' => $foreign])]);
        }

        if ($ids) {
            $blocks = BlockIds::assign($blocks);
        }

        /** @var list<array{type: string, props: array<string, mixed>, id?: string, src?: string}> $blocks */
        return $blocks;
    }

    /**
     * More blocks, or more formatted text, than a body may hold: no picture is looked up for it, and the
     * rule every road checks its blocks with (ValidPageJson) refuses it.
     *
     * @param  array<array-key, mixed>  $blocks
     */
    private static function tooBig(array $blocks): bool
    {
        return count($blocks) > ValidPageJson::MAX_BLOCKS
            || array_sum(array_map(self::htmlBytes(...), $blocks)) > EntryProseBody::MAX_SENT_BYTES;
    }

    /** The formatted text of a block, or null for any other block. */
    private static function html(mixed $block): ?string
    {
        $props = is_array($block) && ($block['type'] ?? null) === EntryProseBody::TYPE ? ($block['props'] ?? null) : null;
        $html = is_array($props) ? ($props['html'] ?? null) : null;

        return is_string($html) ? $html : null;
    }

    /** How many bytes of formatted text a block holds, of either kind. */
    private static function htmlBytes(mixed $block): int
    {
        $html = is_array($block) && is_array($block['props'] ?? null) ? ($block['props']['html'] ?? null) : null;

        return is_string($html) ? strlen($html) : 0;
    }
}
