<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A layout the browser sends back (the builder's frame draws one; «Hoàn tác» / «Làm lại» put one back):
 * taken only as a save would store it — a JSON list of objects, of each only its type and props, plain
 * text fields as lines, its block id and source id when well-formed (BlockIds), the pictures this
 * website's library pictures (LayoutForStorage), and what a save
 * checks (ValidPageJson: the kinds, their fields, links, the most blocks and bytes, shared blocks of this
 * website, a shared block the entry stores now kept allowed once gone).
 */
final readonly class ClientLayout
{
    public function __construct(private LayoutForStorage $layout, private ComponentRegistry $registry) {}

    /**
     * A layout «Hoàn tác» / «Làm lại» puts back into the editor: the editor's own form as the browser
     * kept it, taken as the editor holds a layout, not as a save stores one. A step may hold a field
     * still being typed (a half-typed phone, an anchor with no letter yet, a shared block deleted
     * meanwhile, a pasted outside picture); refusing it would lose the step and every step before it.
     * Only the shape is checked: a JSON list of objects, of each only its type (a kind a page may
     * hold), its props (an object) and whether it is hidden from visitors, the most blocks and shared blocks, the body's byte ceiling; the
     * pictures become this website's library pictures where they are one. What a save checks besides
     * (links, numbers, references, outside pictures) the save still refuses, as for the same values
     * typed. Null when the shape is wrong.
     *
     * @return list<array{type: string, props: array<string, mixed>, id?: string, src?: string}>|null
     */
    public function restorable(string $raw): ?array
    {
        $decoded = json_decode($raw, true, 64);
        if (! is_array($decoded) || ! array_is_list($decoded) || count($decoded) > ValidPageJson::MAX_BLOCKS) {
            return null;
        }
        $blocks = [];
        foreach ($decoded as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            $props = is_array($block) ? ($block['props'] ?? []) : null;
            if (! is_string($type) || ! $this->registry->has($type) || $this->registry->slotOnly($type) || ! is_array($props)) {
                return null;
            }
            if (HiddenBlocks::malformed($block)) {
                return null;
            }
            $blocks[] = BlockIds::keysOf($block) + ['type' => $type, 'props' => $props];
        }
        if (count(array_filter($blocks, BlockReference::is(...))) > BlockReference::LIST_MAX) {
            return null;
        }
        $stored = $this->layout->blocks(PlainText::linesIn($blocks), keepForeign: true);
        $json = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false || strlen($json) > ValidPageJson::MAX_BYTES ? null : $stored;
    }

    /**
     * The layout as a save would store it, or null when a save would refuse it.
     *
     * @return list<array{type: string, props: array<string, mixed>, id?: string, src?: string}>|null
     */
    public function stored(string $raw, string $entryUlid): ?array
    {
        $decoded = json_decode($raw, true, 64);
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            return null;
        }
        // only what a block is (its type and props, its well-formed block and source ids, whether it is
        // hidden: a value that says neither is left for the rule to refuse): nothing else of the client's is taken
        $blocks = [];
        foreach ($decoded as $block) {
            if (! is_array($block)) {
                return null;
            }
            $blocks[] = BlockIds::keysOf($block) + ['type' => $block['type'] ?? null, 'props' => $block['props'] ?? null]
                + (HiddenBlocks::malformed($block) ? [HiddenBlocks::KEY => $block[HiddenBlocks::KEY]] : []);
        }
        try {
            $stored = $this->layout->blocks(PlainText::linesIn($blocks));
        } catch (ValidationException) {
            return null;
        }
        $rule = app(ValidPageJson::class)->keeping(EntryContentRules::storedRefs($entryUlid));

        return Validator::make(['blocks' => $stored], ['blocks' => [$rule]])->fails() ? null : $stored;
    }
}
