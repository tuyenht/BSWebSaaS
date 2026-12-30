<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Shared\Support\RichTextSanitizer;
use Illuminate\Support\HtmlString;

/**
 * The text of the «Giới thiệu» (`about`) and «Văn bản» (`richtext`) blocks: one formatted text in the
 * `html` prop, of the simple kind (RichTextSanitizer::simple). A block saved before that prop existed
 * holds a list of plain paragraphs (`paragraphs`) instead: it prints as it always did and is read here
 * as the same text formatted. When both are there, `html` counts and the list says nothing. Holds no
 * state; no query.
 */
final class SectionText
{
    /** Block type => whether its old paragraphs read text between two pairs of asterisks as bold. */
    private const array TYPES = ['about' => false, 'richtext' => true];

    /** A tag of cleaned text: a closing slash, its name, ` /` of one that holds nothing. */
    private const string TAG = '~<(/?)([a-z][a-z0-9]*)\b[^>]*?( /)?>~';

    /**
     * A plain text as it is printed: a line break stays a line break and text between two pairs of asterisks
     * is bold when the pair closes in the same line; every piece is escaped, nothing else is read as markup.
     */
    public static function marked(string $text): HtmlString
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            // Only a pair closed inside the line is bold; a lone ** stays as typed.
            $parts = explode('**', $line);
            $closed = count($parts) - (count($parts) % 2 === 0 ? 1 : 0);
            $pieces = '';
            foreach ($parts as $index => $part) {
                if ($index >= $closed && $index > 0) {
                    $pieces .= '**'.e($part);
                } else {
                    $pieces .= $index % 2 === 1 ? '<strong>'.e($part).'</strong>' : e($part);
                }
            }
            $lines[] = $pieces;
        }

        return new HtmlString(implode('<br>', $lines));
    }

    public static function has(mixed $type): bool
    {
        return is_string($type) && isset(self::TYPES[$type]);
    }

    /**
     * The formatted text of a block of one of these types, cleaned or as it was sent when it is already
     * formatted; '' when it has none.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function html(string $type, array $props): string
    {
        if (is_string($props['html'] ?? null)) {
            return $props['html'];
        }
        $html = self::fromParagraphs($props['paragraphs'] ?? null, self::TYPES[$type] ?? false);

        return $html === '' ? '' : app(RichTextSanitizer::class)->simple($html);
    }

    /**
     * The block's props with its text in `html` alone: what an editor shows and what a save stores. A
     * block that has no text of either kind, and any other type of block, stays as it is.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    public static function settle(mixed $type, array $props): array
    {
        if (! self::has($type) || ! is_string($type) || ! array_key_exists('paragraphs', $props)) {
            return $props;
        }
        $props['html'] = self::html($type, $props);
        unset($props['paragraphs']);

        return $props;
    }

    /**
     * settle() for every block of a list; anything that is no block is kept as it is.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $blocks
     * @return array<TKey, mixed>
     */
    public static function settleAll(array $blocks): array
    {
        foreach ($blocks as $i => $block) {
            if (is_array($block) && is_array($block['props'] ?? null) && self::has($block['type'] ?? null)) {
                $block['props'] = self::settle($block['type'], $block['props']);
                $blocks[$i] = $block;
            }
        }

        return $blocks;
    }

    /**
     * Without the paragraphs a formatted text has taken the place of: a list beside an `html` is never
     * read, so it is not kept.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    public static function dropReplaced(mixed $type, array $props): array
    {
        if (self::has($type) && is_string($props['html'] ?? null)) {
            unset($props['paragraphs']);
        }

        return $props;
    }

    /**
     * Plain paragraphs as formatted text: a line break stays one, every piece is escaped, and with $bold
     * the text between two pairs of asterisks closed in the same line is bold. Blank ones are left out.
     */
    public static function fromParagraphs(mixed $paragraphs, bool $bold): string
    {
        $html = '';
        foreach ((array) ($paragraphs ?? []) as $paragraph) {
            if (! is_scalar($paragraph) || trim((string) $paragraph) === '') {
                continue;
            }
            $lines = preg_split('/\R/u', (string) $paragraph) ?: [];
            $html .= '<p>'.implode('<br>', array_map($bold ? self::bold(...) : e(...), $lines)).'</p>';
        }

        return $html;
    }

    /**
     * The elements at the top of a cleaned text, in their order, each whole with what it holds.
     *
     * @return list<array{tag: string, html: string}>
     */
    public static function parts(string $html): array
    {
        preg_match_all(self::TAG, $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $parts = [];
        $depth = 0;
        $from = 0;
        foreach ($tags as $tag) {
            [$whole, $at] = $tag[0];
            $end = $at + strlen($whole);
            if ($tag[1][0] === '/') {
                $depth = max(0, $depth - 1);
                if ($depth === 0) {
                    $parts[] = ['tag' => $tag[2][0], 'html' => substr($html, $from, $end - $from)];
                    $from = $end;
                }
            } elseif (! isset($tag[3])) {
                if ($depth === 0) {
                    self::loose($parts, substr($html, $from, $at - $from));
                    $from = $at;
                }
                $depth++;
            }
        }
        self::loose($parts, substr($html, $from));

        return $parts;
    }

    /**
     * The text as the «Giới thiệu» block prints it: each paragraph at its top with the class of the
     * block's paragraphs. As a letter, the first paragraph is the greeting and, from three elements up,
     * the last two are the signature (name, then title) when both are paragraphs; a blank paragraph is
     * then left out, so it is never taken for one of them.
     *
     * @return array{body: string, signature: string}
     */
    public static function about(string $html, bool $letter): array
    {
        $parts = self::parts($html);
        if ($letter) {
            $parts = array_values(array_filter($parts, static fn (array $part): bool => $part['tag'] !== 'p' || self::shows($part['html'])));
        }
        $signature = '';
        if ($letter && count($parts) >= 3 && $parts[count($parts) - 1]['tag'] === 'p' && $parts[count($parts) - 2]['tag'] === 'p') {
            [$name, $role] = array_splice($parts, -2);
            $signature = self::classed($name['html'], 'about__signer').self::classed($role['html'], 'about__signer-role');
        }

        $body = '';
        $greeted = ! $letter;
        foreach ($parts as $part) {
            if ($part['tag'] !== 'p') {
                $body .= $part['html'];

                continue;
            }
            $body .= self::classed($part['html'], 'about__paragraph'.($greeted ? '' : ' about__paragraph--greeting'));
            $greeted = true;
        }

        return ['body' => $body, 'signature' => $signature];
    }

    /** A cleaned paragraph (it has no attribute of its own) with a class of the block. */
    private static function classed(string $paragraph, string $class): string
    {
        return str_starts_with($paragraph, '<p>') ? '<p class="'.$class.'">'.substr($paragraph, 3) : $paragraph;
    }

    private static function shows(string $html): bool
    {
        return preg_replace('/[\s\x{00A0}\x{200B}]+/u', '', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) !== '';
    }

    /** @param  list<array{tag: string, html: string}>  $parts */
    private static function loose(array &$parts, string $html): void
    {
        if (trim($html) !== '') {
            $parts[] = ['tag' => '', 'html' => $html];
        }
    }

    /** One line of a plain paragraph; only a pair of asterisks closed inside the line is bold. */
    private static function bold(string $line): string
    {
        $pieces = explode('**', $line);
        $closed = count($pieces) - (count($pieces) % 2 === 0 ? 1 : 0);
        $out = '';
        foreach ($pieces as $index => $piece) {
            if ($index >= $closed && $index > 0) {
                $out .= '**'.e($piece);
            } else {
                $out .= $index % 2 === 1 ? '<strong>'.e($piece).'</strong>' : e($piece);
            }
        }

        return $out;
    }
}
