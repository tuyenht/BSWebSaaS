<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Markdown;

/**
 * Whether a page's HTML is small enough to hand to the parser, judged by one pass over its tags. A long
 * table is fine (many tags, few levels); what costs is nesting: in PHP 8.5, 20,000 nested elements take
 * 0.7 s to parse, and copying 50,000 of them ends the process.
 *
 * The pass only estimates the depth: the parser adds elements nobody wrote (`<table><td>` nests four deep)
 * and ignores some closing tags counted here. So what it takes as closed by its spelling alone is counted
 * too (MAX_DOUBTFUL), and PageDocument measures the real depth before it copies anything.
 *
 * Not counted at all: a formatting tag left open (`<b>`, `<i>`), which the parser opens again in every later
 * paragraph, so the page holds more elements than tags. What keeps those out is that text reaches a page
 * cleaned, every tag closed (RichTextSanitizer), and that embed code is left out of a reading (SiteEmbedCode).
 */
final class PageSize
{
    /** The most tags a page may hold, opening and closing ones together. */
    private const int MAX_TAGS = 100_000;

    /** The most tags that may stand open at once. */
    private const int MAX_OPEN = 2_000;

    /** The most that may stand open once everything taken as closed by its spelling, or as text, is added. */
    private const int MAX_DOUBTFUL = 20_000;

    /** The shapes of a drawing, which close themselves with `/>` there and nowhere else. */
    private const array SHAPES = ['path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'use'];

    private const array VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    /**
     * What stands in a page, read as a browser reads it so that nothing in a comment, a script or an
     * attribute passes for a closing tag: a comment · an element whose content is text (`held`) · a tag
     * (`end`, `name`). Whatever is left open runs to the end of the page, as it does
     * for a browser, so no part is ever read twice.
     */
    private const string PART = '~(?(DEFINE)(?<rest>(?:[\s/]++|[^\s/>][^\s/>=]*+(?:\s*+=\s*+(?:"[^"]*+(?:"|\z)|\'[^\']*+(?:\'|\z)|[^\s>]*+))?+)*+(?:>|\z)))'
        .'<!--(?:-?>|.*?(?:--!?>|\z))|<(?:[!?]|/[^a-z>])[^>]*+(?:>|\z)'
        .'|<(?<raw>script|style|textarea|title|xmp|iframe|noembed|noframes)(?=[\s/>])(?&rest)(?<held>.*?)(?:</\k<raw>(?=[\s/>])(?&rest)|\z)'
        .'|<(?<end>/?)(?<name>[a-z][^\s/>]*+)(?&rest)~is';

    public static function fits(string $html): bool
    {
        if (preg_match_all('~</?[a-z]~i', $html) > self::MAX_TAGS) {
            return false;
        }

        $open = [];
        $depth = 0;
        $doubtful = 0;
        $at = 0;
        while (($found = preg_match(self::PART, $html, $part, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $at)) === 1) {
            $at = $part[0][1] + strlen((string) $part[0][0]);
            $name = strtolower((string) $part['name'][0]);
            if ($name === '') {
                // inside a drawing such an element holds real ones, so what opens in it counts
                $held = (int) preg_match_all('~<[a-z]~i', (string) $part['held'][0]);
                if (($open['svg'] ?? 0) + ($open['math'] ?? 0) > 0) {
                    $depth += $held;
                } else {
                    $doubtful += $held;
                }
            } elseif ($part['end'][0] === '/') {
                if (($open[$name] ?? 0) > 0) {
                    $open[$name]--;
                    $depth--;
                }
            } elseif (($open['svg'] ?? 0) > 0 && in_array($name, self::SHAPES, true) && str_ends_with((string) $part[0][0], '/>')) {
                $doubtful++;
            } elseif (! in_array($name, self::VOID, true)) {
                $open[$name] = ($open[$name] ?? 0) + 1;
                $depth++;
            }
            if ($depth > self::MAX_OPEN || $depth + $doubtful > self::MAX_DOUBTFUL) {
                return false;
            }
        }

        return $found === 0;
    }
}
