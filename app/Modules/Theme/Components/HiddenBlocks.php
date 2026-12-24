<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Shared\Support\BuilderPreview;

/**
 * A block kept in its list but not shown to visitors («Ẩn / hiện với khách» in the page builder):
 * `{"type": …, "props": …, "disabled": true}`. The key is stored only while the block is hidden and
 * only as true, so a list with nothing hidden is stored exactly as before; any other value is refused
 * (malformed(), ValidPageJson, SanitizedPageBody). A shared block's reference is hidden the same way.
 *
 * The one place that decides what a visitor gets: every road that takes a block list out of the editor
 * (the page, its structured data, its link anchors, the pages a form is shown on, the text an AI reads
 * to describe the page …) passes it through visible() or body() before it reads anything else, so what
 * leads the page is worked out from what is shown. The editor's own roads (the media and shared blocks
 * a body uses, translation, revisions, copying) read the whole list.
 *
 * The page builder's preview frame alone draws hidden blocks (drawn()), marked and dimmed.
 *
 * Pure data, no state; no query.
 */
final class HiddenBlocks
{
    public const string KEY = 'disabled';

    public static function is(mixed $block): bool
    {
        return is_array($block) && ($block[self::KEY] ?? null) === true;
    }

    /** Whether the block carries the key with a value that is neither hidden nor absent. */
    public static function malformed(mixed $block): bool
    {
        return is_array($block) && array_key_exists(self::KEY, $block) && $block[self::KEY] !== true;
    }

    /**
     * The key as a block stores it: `disabled: true` for a hidden block, nothing for a shown one.
     *
     * @param  array<array-key, mixed>  $block
     * @return array{disabled?: true}
     */
    public static function keyOf(array $block): array
    {
        return self::is($block) ? [self::KEY => true] : [];
    }

    /**
     * The blocks a visitor gets, in order: the hidden ones left out.
     *
     * @template T
     *
     * @param  array<array-key, T>  $blocks
     * @return list<T>
     */
    public static function visible(array $blocks): array
    {
        return array_values(array_filter($blocks, static fn (mixed $block): bool => ! self::is($block)));
    }

    /** Whether any block of the list is hidden. */
    public static function any(mixed $blocks): bool
    {
        return is_array($blocks) && array_any($blocks, self::is(...));
    }

    /**
     * The whole list with nothing marked hidden: what a comparison of the blocks' own content reads.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<mixed>
     */
    public static function unmarked(array $blocks): array
    {
        return array_values(array_map(static fn (mixed $block): mixed => is_array($block) ? array_diff_key($block, [self::KEY => true]) : $block, $blocks));
    }

    /**
     * A body ({"blocks": […]}) as a visitor gets it; one with nothing hidden is returned as it is.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function body(array $body): array
    {
        if (is_array($body['blocks'] ?? null) && self::any($body['blocks'])) {
            $body['blocks'] = self::visible($body['blocks']);
        }

        return $body;
    }

    /**
     * A page's own body as it is drawn: what a visitor gets, and in the page builder's preview frame
     * also the hidden blocks, each of which carries its place in the editor's list there.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function drawn(array $body): array
    {
        if (! BuilderPreview::on() || ! is_array($body['blocks'] ?? null)) {
            return self::body($body);
        }
        $body['blocks'] = array_values(array_filter(
            $body['blocks'],
            static fn (mixed $block): bool => ! self::is($block) || (is_array($block) && is_int($block[BuilderPreview::INDEX] ?? null)),
        ));

        return $body;
    }
}
