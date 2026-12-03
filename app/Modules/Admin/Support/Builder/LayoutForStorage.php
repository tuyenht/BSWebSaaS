<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Support\GridCategoryKey;
use Illuminate\Validation\ValidationException;

/**
 * The editor's block list as it is stored: each formatted-text block names its library pictures by
 * id (EntryProseBody::forStorage). A picture that is not one of this site's library pictures refuses:
 * saving would drop it. One place for every path that turns the editor's form into a body — saving
 * (EditsBlockList) and the page builder's preview frame (BuilderPreviewController) — so the frame
 * shows exactly what a save would store. An article grid that names its category by key keeps no
 * old slug beside it (the key wins on the page; the slug would only mislead). Holds no state.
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
        $prose = app(EntryProseBody::class);
        $foreign = 0;
        foreach ($blocks as $index => $block) {
            $props = is_array($block) ? ($block['props'] ?? null) : null;
            if (is_array($block) && ($block['type'] ?? null) === EntryProseBody::TYPE && is_array($props) && is_string($props['html'] ?? null)) {
                $stored = $prose->forStorage($props['html']);
                $props['html'] = $stored['html'];
                $block['props'] = $props;
                $blocks[$index] = $block;
                $foreign += $stored['foreign'];
            }
            if (is_array($block) && ($block['type'] ?? null) === GridCategoryKey::TYPE && is_array($props)
                && array_key_exists('taxonomy_slug', $props) && GridCategoryKey::of($props['taxonomy_key'] ?? null) !== null) {
                unset($props['taxonomy_slug']);
                $block['props'] = $props;
                $blocks[$index] = $block;
            }
        }
        if ($foreign > 0 && ! $keepForeign) {
            throw ValidationException::withMessages(['blocks' => __('entries.ed.body_foreign_images', ['n' => $foreign])]);
        }

        /** @var list<array{type: string, props: array<string, mixed>}> $blocks */
        return $blocks;
    }
}
