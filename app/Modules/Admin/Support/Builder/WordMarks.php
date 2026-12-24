<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Theme\Components\ComponentRegistry;

/**
 * Says, in the builder's preview frame only, which words of the page are the block's own: after each
 * plain-text value of the page's blocks (PageTexts) stands a mark no one sees, naming the field it was
 * drawn from (`plans.0.name`). The frame's script takes every mark out of the page before it is used and
 * keeps the names (sf-builder-bridge.js), so only words a field was really drawn as can be typed in where
 * they stand. What the theme says by itself (a missing price's «Liên hệ», «Xem chi tiết», the label of a
 * form's field), a post's title or a shared block's words carry none and are never offered. The marks are
 * put on the unsaved blocks of BuilderPreviewController alone: nothing stored or shown to a visitor
 * passes here.
 *
 * A mark is an invisible separator, the field's name as variation selectors (one for each half byte), and
 * a separator again: no font draws them and they take no room. It stands right after the last character
 * that shows, before any space or line end the value ends in, so a value drawn line by line has the same
 * lines as on the website. Separators already in the posted blocks are taken out first: a mark in a
 * block's own words is always one put here. A map block's heading id is made from its words, so in this
 * frame it may differ from the website's; it is still one of its kind and what refers to it agrees.
 */
final readonly class WordMarks
{
    private const string EDGE = "\u{2063}";

    public function __construct(private ComponentRegistry $registry) {}

    /**
     * @param  list<array<array-key, mixed>>  $blocks
     * @return list<array<array-key, mixed>>
     */
    public function put(array $blocks): array
    {
        array_walk_recursive($blocks, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = str_replace(self::EDGE, '', $value);
            }
        });
        $texts = [];
        foreach ($blocks as $i => $block) {
            $type = $block['type'] ?? null;
            if (! is_string($type) || ! $this->registry->has($type) || ! is_array($block['props'] ?? null)) {
                continue;
            }
            $texts[$type] ??= PageTexts::of([$type => $this->registry->schemaFor($type)])[$type] ?? [];
            $block['props'] = self::walk($block['props'], $texts[$type], '', '');
            $blocks[$i] = $block;
        }

        return $blocks;
    }

    /** The mark of the field at $path (sf-builder-bridge.js reads it back). */
    public static function of(string $path): string
    {
        $mark = '';
        foreach (str_split(bin2hex($path)) as $half) {
            $mark .= mb_chr(0xFE00 + (int) hexdec($half), 'UTF-8');
        }

        return self::EDGE.$mark.self::EDGE;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $texts
     * @return array<array-key, mixed>
     */
    private static function walk(array $values, array $texts, string $path, string $field): array
    {
        foreach ($values as $key => $value) {
            $at = $path === '' ? (string) $key : $path.'.'.$key;
            $of = $field === '' ? (string) $key : $field.'.'.(is_int($key) ? '*' : $key);
            if (is_array($value)) {
                $values[$key] = self::walk($value, $texts, $at, $of);
            } elseif (is_string($value) && in_array($of, $texts, true) && preg_match('/\A.*[^\s\p{Z}]/su', $value, $shown) === 1) {
                $values[$key] = $shown[0].self::of($at).substr($value, strlen($shown[0]));
            }
        }

        return $values;
    }
}
