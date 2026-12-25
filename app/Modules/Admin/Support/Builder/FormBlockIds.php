<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Support\BlockIds;

/**
 * The blocks of a form whose saved layout carries no block ids (a shared block, a category band): each
 * one is known by an id of its own for as long as the form is open, so words being written stay in their
 * block whatever an answer did to the list (admin-area-words.js). A key apart from the stored `id`: a
 * layout that does hold ids keeps them as they are. It is never stored: LayoutForStorage takes it off
 * whatever leaves the form (a save, a copy, the preview), and the form's hash does not count it.
 *
 * Holds no state.
 */
final class FormBlockIds
{
    public const string KEY = 'form_id';

    /**
     * The blocks, each with an id no earlier block holds: its own, else a new one.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    public static function give(array $blocks): array
    {
        $taken = [];
        foreach ($blocks as $key => $block) {
            if (! is_array($block)) {
                continue;
            }
            $id = BlockIds::valid($block[self::KEY] ?? null);
            if ($id === null || isset($taken[$id])) {
                $id = BlockIds::fresh();
                $block[self::KEY] = $id;
                $blocks[$key] = $block;
            }
            $taken[$id] = true;
        }

        return $blocks;
    }

    /**
     * The blocks as they are without it, everything else in its place.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    public static function drop(array $blocks): array
    {
        return array_map(static fn (mixed $block): mixed => is_array($block) ? array_diff_key($block, [self::KEY => true]) : $block, $blocks);
    }
}
