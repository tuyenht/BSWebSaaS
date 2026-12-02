<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Validation\ValidPageJson;
use Illuminate\Validation\ValidationException;

/**
 * The editor's block list as it is stored: each formatted-text block names its library pictures by
 * id (EntryProseBody::forStorage). A picture that is not one of this site's library pictures refuses:
 * saving would drop it. One place for every path that turns the editor's form into a body — saving
 * (EditsBlockList) and the page builder's preview frame (BuilderPreviewController) — so the frame
 * shows exactly what a save would store. Holds no state.
 */
final readonly class LayoutForStorage
{
    /**
     * @param  array<array-key, mixed>  $blocks  the editor's form of the blocks
     * @param  bool  $keepForeign  do not refuse a picture of no library of this site (a layout put back
     *                             to the editor, whose form then leaves such a picture out, as on any load)
     * @return list<array{type: string, props: array<string, mixed>}>
     *
     * @throws ValidationException when a formatted-text block shows a picture of no library of this site
     */
    public function blocks(array $blocks, bool $keepForeign = false): array
    {
        if (self::tooBig($blocks)) {
            /** @var list<array{type: string, props: array<string, mixed>}> $blocks */
            return $blocks;
        }

        $prose = app(EntryProseBody::class);
        $foreign = 0;
        foreach ($blocks as $index => $block) {
            $html = self::html($block);
            if ($html !== null && is_array($block) && is_array($block['props'])) {
                $stored = $prose->forStorage($html);
                $props = $block['props'];
                $props['html'] = $stored['html'];
                $block['props'] = $props;
                $blocks[$index] = $block;
                $foreign += $stored['foreign'];
            }
        }
        if ($foreign > 0 && ! $keepForeign) {
            throw ValidationException::withMessages(['blocks' => __('entries.ed.body_foreign_images', ['n' => $foreign])]);
        }

        /** @var list<array{type: string, props: array<string, mixed>}> $blocks */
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
            || array_sum(array_map(static fn (mixed $block): int => strlen(self::html($block) ?? ''), $blocks)) > EntryProseBody::MAX_SENT_BYTES;
    }

    /** The formatted text of a block, or null for any other block. */
    private static function html(mixed $block): ?string
    {
        $props = is_array($block) && ($block['type'] ?? null) === EntryProseBody::TYPE ? ($block['props'] ?? null) : null;
        $html = is_array($props) ? ($props['html'] ?? null) : null;

        return is_string($html) ? $html : null;
    }
}
