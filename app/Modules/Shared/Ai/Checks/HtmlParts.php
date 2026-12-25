<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * Cuts an HTML text into its top-level pieces without changing a byte: every piece is named by where it starts
 * and ends, so that one can be replaced and the rest stays as it is. One pass over the text, no DOM (which
 * would write the text anew).
 *
 * It reads well-formed text, which is what the sanitizer and the editor write. At the first thing a browser
 * would have to repair (an element not closed or closed twice, a block inside a paragraph, a comment, a script)
 * the cutting stops: from the top-level element that holds it to the end is one piece, not sound.
 */
final class HtmlParts
{
    /** The elements a text passage may be or hold. */
    public const array TEXT = ['p' => true, 'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true, 'ul' => true, 'ol' => true, 'blockquote' => true];

    public const array INLINE = ['strong' => true, 'em' => true, 'b' => true, 'i' => true, 'u' => true, 's' => true, 'sub' => true, 'sup' => true, 'a' => true, 'span' => true, 'br' => true];

    /** Inline elements that hold no words: a loose one opens no piece of its own. */
    private const array INLINE_MEDIA = ['img' => true];

    private const array EMPTY = ['br' => true, 'hr' => true, 'img' => true, 'wbr' => true, 'input' => true, 'source' => true, 'track' => true, 'col' => true, 'embed' => true, 'area' => true];

    /** Elements a browser closes an open paragraph for. */
    private const array CLOSES_PARAGRAPH = self::TEXT + ['div' => true, 'table' => true, 'figure' => true, 'hr' => true, 'section' => true, 'article' => true, 'pre' => true, 'form' => true, 'details' => true];

    /** Elements whose inside is not read as markup. */
    private const array RAW = ['script' => true, 'style' => true, 'textarea' => true, 'title' => true, 'template' => true, 'xmp' => true, 'noembed' => true, 'noframes' => true, 'noscript' => true, 'plaintext' => true, 'svg' => true, 'math' => true, 'select' => true];

    private const string TAG = '~\G<(/?)([a-z][a-z0-9-]*+)((?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+)>~i';

    private const string ATTRIBUTE = '~([^\s=/"\'<>]++)(?:\s*+=\s*+("[^"]*+"|\'[^\']*+\'|[^\s"\'<>]++))?+~';

    /** Around a tag in the reading a mark is made of, so that «&lt;b&gt;» is never taken for «<b>». */
    private const array FENCE = ["\x01", "\x02"];

    /** @return list<HtmlPart> */
    public static function of(string $html): array
    {
        $parts = [];
        $length = strlen($html);
        $at = 0;
        /** @var list<string> $stack the elements open here, outermost first */
        $stack = [];
        $paragraphs = 0;
        $piece = null;
        while (true) {
            $next = strpos($html, '<', $at);
            $words = substr($html, $at, ($next === false ? $length : $next) - $at);
            if ($piece === null && ($lead = strspn($words, " \t\r\n\f")) < strlen($words)) {
                $piece = self::piece('', $at + $lead);
            }
            if ($piece !== null) {
                $piece['text'] .= strtr($words, "\r\n", '  ');
                $piece['content'] .= $words;
            }
            if ($next === false) {
                break;
            }
            $sign = $html[$next + 1] ?? '';
            if (! ctype_alpha($sign) && $sign !== '/' && $sign !== '!' && $sign !== '?') {
                $piece ??= self::piece('', $next);
                $piece['text'] .= '&lt;';
                $piece['content'] .= '&lt;';
                $at = $next + 1;

                continue;
            }

            $tag = [];
            if (preg_match(self::TAG, $html, $tag, 0, $next) !== 1) {
                return self::broken($parts, $piece, $html, $next);
            }
            $at = $next + strlen($tag[0]);
            $name = strtolower($tag[2]);
            $closing = $tag[1] === '/';
            if (isset(self::RAW[$name]) || (end($stack) === 'iframe' && ! ($closing && $name === 'iframe'))
                || (! $closing && $paragraphs > 0 && isset(self::CLOSES_PARAGRAPH[$name]))) {
                return self::broken($parts, $piece, $html, $next);
            }

            if ($closing) {
                if ($piece === null || array_pop($stack) !== $name) {
                    return self::broken($parts, $piece, $html, $next);
                }
                $paragraphs -= $name === 'p' ? 1 : 0;
                self::note($piece, $name, null);
                if ($stack === [] && $piece['tag'] !== '') {
                    $parts[] = self::part($piece, $next, $at);
                    $piece = null;
                }

                continue;
            }

            $attributes = self::attributes($tag[3]);
            $loose = isset(self::INLINE[$name]) || isset(self::INLINE_MEDIA[$name]);
            if ($stack === [] && ! $loose) {
                if ($piece !== null) {
                    $parts[] = self::part($piece, $next, $next);
                }
                $piece = self::piece($name, $next, $at);
                self::note($piece, $name, $attributes, false);
            } else {
                $piece ??= self::piece('', $next);
                self::note($piece, $name, $attributes);
            }
            if (! isset(self::EMPTY[$name])) {
                $stack[] = $name;
                $paragraphs += $name === 'p' ? 1 : 0;
            } elseif ($stack === [] && $piece['tag'] !== '') {
                $parts[] = self::part($piece, $at, $at);
                $piece = null;
            }
        }

        if ($stack !== []) {
            return self::broken($parts, $piece, $html, $length);
        }
        if ($piece !== null) {
            $parts[] = self::part($piece, $length, $length);
        }

        return $parts;
    }

    /**
     * The rest of a text from the open piece on (or from $at), as one piece that is not sound.
     *
     * @param  list<HtmlPart>  $parts
     * @param  array{tag: string, start: int, from: int, holds: array<string, true>, links: list<string>, pictures: int, text: string, content: string}|null  $piece
     * @return list<HtmlPart>
     */
    private static function broken(array $parts, ?array $piece, string $html, int $at): array
    {
        $start = $piece['start'] ?? $at;
        $rest = substr($html, $start);
        $parts[] = new HtmlPart('', $start, strlen($html), $start, strlen($html), false, [], [], 0, self::lines(strip_tags(str_replace('<', ' <', $rest))), Passage::markOf('', $rest));

        return $parts;
    }

    /** @return array{tag: string, start: int, from: int, holds: array<string, true>, links: list<string>, pictures: int, text: string, content: string} */
    private static function piece(string $tag, int $start, ?int $from = null): array
    {
        return ['tag' => $tag, 'start' => $start, 'from' => $from ?? $start, 'holds' => [], 'links' => [], 'pictures' => 0, 'text' => '', 'content' => ''];
    }

    /**
     * Adds one tag to the open piece: a closing one with $attributes null.
     *
     * @param  array{tag: string, start: int, from: int, holds: array<string, true>, links: list<string>, pictures: int, text: string, content: string}  $piece
     * @param  array<string, string>|null  $attributes
     */
    private static function note(array &$piece, string $name, ?array $attributes, bool $inside = true): void
    {
        if ($name === 'br' || (! isset(self::INLINE[$name]) && ! isset(self::INLINE_MEDIA[$name]))) {
            $piece['text'] .= "\n";
        }
        $content = $attributes === null ? '/'.$name : $name;
        if ($attributes !== null) {
            if ($inside) {
                $piece['holds'][$name] = true;
            }
            if ($name === 'a' && isset($attributes['href'])) {
                $piece['links'][] = $attributes['href'];
            }
            $piece['pictures'] += $name === 'img' ? 1 : 0;
            ksort($attributes);
            foreach ($attributes as $attribute => $value) {
                $content .= ' '.$attribute.'='.($attribute === 'style' ? rtrim((string) preg_replace('/\s*+([:;])\s*+/', '$1', $value), '; ') : $value);
            }
        }
        $piece['content'] .= self::FENCE[0].$content.self::FENCE[1];
    }

    /** @param  array{tag: string, start: int, from: int, holds: array<string, true>, links: list<string>, pictures: int, text: string, content: string}  $piece */
    private static function part(array $piece, int $to, int $end): HtmlPart
    {
        $content = html_entity_decode($piece['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return new HtmlPart(
            $piece['tag'], $piece['start'], $end, $piece['from'], $to, true, $piece['holds'], $piece['links'], $piece['pictures'],
            self::lines($piece['text']),
            Passage::markOf($piece['tag'], trim(preg_replace('/[ \t\r\n]++/', ' ', $content) ?? $content)),
        );
    }

    /**
     * The attributes of a tag, their values as a browser reads them; the first of a name counts.
     *
     * @return array<string, string>
     */
    private static function attributes(string $raw): array
    {
        if (trim($raw, " \t\r\n\f/") === '') {
            return [];
        }
        preg_match_all(self::ATTRIBUTE, $raw, $found, PREG_SET_ORDER);
        $attributes = [];
        foreach ($found as $one) {
            $value = $one[2] ?? '';
            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $value = substr($value, 1, -1);
            }
            $attributes[strtolower($one[1])] ??= html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $attributes;
    }

    /** Words with their entities read, runs of spaces as one, no blank line. */
    private static function lines(string $text): string
    {
        $text = mb_scrub(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
        $text = preg_replace(['/[^\S\n]++/u', '/ ?\n[ \n]*+/'], [' ', "\n"], $text) ?? $text;

        return trim($text);
    }
}
