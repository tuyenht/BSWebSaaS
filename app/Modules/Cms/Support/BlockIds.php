<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Theme\Components\HiddenBlocks;
use Illuminate\Support\Str;

/**
 * Stable block ids (owner, 03/12/2026, «Mã trang»): every block a page body stores carries an `id` and,
 * when it was made from another language version's block, `src` (that block's id). The storefront
 * ignores both; they let a translated text find its block again after the blocks were moved, and a
 * later paste into a language version change only the blocks made from the same source block.
 *
 * - The shape: lower-case letters, digits, `-` and `_`, 6 to 40 long, starting with a letter or digit.
 *   A new block gets a lower-case ULID (fresh()).
 * - A body saved before ids existed gets them the first time an editor opens it: `l` + 25 hex digits
 *   of a hash of the version ($seed: the entry and the language) and the block's place (legacy()). The
 *   same stored body always gives the same ids, so text copied from an editor that has not saved them
 *   yet still finds its blocks in the stored version.
 * - A malformed id or src is dropped; an id an earlier block already holds is replaced.
 *
 * Holds no state; no query.
 */
final class BlockIds
{
    public const string PATTERN = '/\A[a-z0-9][a-z0-9_-]{5,39}\z/';

    /** A new block's id: a ULID in lower case. */
    public static function fresh(): string
    {
        return strtolower((string) Str::ulid());
    }

    /** $value when it is a well-formed block id, else null. */
    public static function valid(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1 ? $value : null;
    }

    /** The id a block saved without one gets, from its version ($seed) and its place (0-based). */
    public static function legacy(string $seed, int $index): string
    {
        return 'l'.substr(hash('sha256', $seed.'#'.$index), 0, 25);
    }

    /** The seed of one language version of an entry. */
    public static function seed(string $entryUlid, string $locale): string
    {
        return strtoupper($entryUlid).'|'.$locale;
    }

    /**
     * The blocks, each with a well-formed id no earlier block holds (its own, else legacy() by its
     * place when $seed is given, else fresh()) and its src only when well-formed. Anything that is
     * not a block (not an array) is kept as it is; the result is a list.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<mixed>
     */
    public static function assign(array $blocks, ?string $seed = null): array
    {
        $taken = [];
        $place = 0;
        foreach ($blocks as $key => $block) {
            if (! is_array($block)) {
                $place++;

                continue;
            }
            $id = self::valid($block['id'] ?? null);
            if ($id === null || isset($taken[$id])) {
                $id = $seed !== null ? self::legacy($seed, $place) : self::fresh();
                while (isset($taken[$id])) {
                    $id = self::fresh();
                }
            }
            $taken[$id] = true;
            $src = self::valid($block['src'] ?? null);
            unset($block['id'], $block['src']);
            $blocks[$key] = ['id' => $id] + ($src !== null ? ['src' => $src] : []) + $block;
            $place++;
        }

        return array_values($blocks);
    }

    /**
     * A body ({"blocks": […]}) or a block list with no block id or source id: what the page shows, for
     * a comparison that must not count ids given to an older body as a change. Anything else is
     * returned as it is.
     */
    public static function strip(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_key_exists('blocks', $value) && is_array($value['blocks'])) {
            $value['blocks'] = self::strip($value['blocks']);

            return $value;
        }
        foreach ($value as $key => $block) {
            if (is_array($block)) {
                unset($block['id'], $block['src']);
                $value[$key] = $block;
            }
        }

        return $value;
    }

    /**
     * A block with only its own keys the contract allows besides type and props: a well-formed id and
     * src, else none (a caller that needs one runs assign()), and `disabled` while it is hidden from
     * visitors (HiddenBlocks).
     *
     * @param  array<array-key, mixed>  $block
     * @return array{id?: string, src?: string, disabled?: true}
     */
    public static function keysOf(array $block): array
    {
        $id = self::valid($block['id'] ?? null);
        $src = self::valid($block['src'] ?? null);

        return ($id !== null ? ['id' => $id] : []) + ($src !== null ? ['src' => $src] : []) + HiddenBlocks::keyOf($block);
    }
}
