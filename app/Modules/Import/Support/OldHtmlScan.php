<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

/**
 * Looks through an HTML text once, before it is parsed, for what would cost the parser too much: elements
 * open at once (each tag may look through all of them), attributes of one tag (each is compared with the
 * others), different names of tags and of attributes (the parser keeps each in a table that never grows, and
 * looks through a part of it for every tag and attribute), formatting left open (`<b>` without its end is
 * opened again, with its attributes, in every later block) and pieces of markup in all, mistakes included,
 * for the parser notes each mistake.
 *
 * It never counts much less than the parser will hold: an end tag closes an element only where the parser is
 * certain to close it too, everything else stays counted as open to the end of the text. So an ordinary slip
 * costs a few places of a limit, and nothing is won by tags that only look closed.
 *
 * @phpstan-type Open array{stack: list<array{name: string, drawn: bool, weight: int, forms: int}>, of: array<string, int>, unsure: int, formatting: int, forms: int}
 */
final readonly class OldHtmlScan
{
    public const int MAX_BYTES = 1_048_576;

    public const int MAX_PIECES = 50_000;

    public const int MAX_OPEN = 500;

    public const int MAX_ATTRIBUTES = 200;

    /** Different names in the whole text: of tags, and as many of attributes. */
    public const int MAX_NAMES = 2_000;

    /** A text may grow a little when it is written out again: signs in it are coded, ends of tags added. */
    public const int MAX_WRITTEN = 2 * self::MAX_BYTES;

    /** Bytes of formatting opened again in later blocks, counted as they are written out. */
    public const int MAX_COPIED = 40_000_000;

    /** What the parser takes for one more copy of an element and of an attribute, beside their letters. */
    private const int ELEMENT_BYTES = 300;

    private const int ATTRIBUTE_BYTES = 150;

    /** One attribute with what stands before it, or the end of the tag. */
    private const string ATTRIBUTE = '~\G([ \t\n\r\f/]*+)(?:(>)|([^ \t\n\r\f/>][^ \t\n\r\f/>=]*+)'
        .'(?:(?![ \t\n\r\f]*+=)|[ \t\n\r\f]*+=[ \t\n\r\f]*+(?:"[^"]*+"|\'[^\']*+\'|([^ \t\n\r\f>"\'][^ \t\n\r\f>]*+)|(?=>))))~';

    /** Elements whose content is text up to their end tag. */
    private const array RAW = ['script' => 1, 'style' => 1, 'title' => 1, 'textarea' => 1, 'xmp' => 1, 'iframe' => 1, 'noembed' => 1, 'noframes' => 1];

    private const array VOID = [
        'area' => 1, 'base' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'hr' => 1, 'img' => 1, 'input' => 1,
        'link' => 1, 'meta' => 1, 'param' => 1, 'source' => 1, 'track' => 1, 'wbr' => 1,
    ];

    /** Left open, these are opened again in the next block. */
    private const array FORMATTING = [
        'a' => 1, 'b' => 1, 'big' => 1, 'code' => 1, 'em' => 1, 'font' => 1, 'i' => 1, 'nobr' => 1,
        's' => 1, 'small' => 1, 'strike' => 1, 'strong' => 1, 'tt' => 1, 'u' => 1,
    ];

    private const array HEADINGS = ['h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1];

    /** Tags that end a drawing or formula they stand in (`font` only sometimes), or start HTML inside it. */
    private const array LEAVES_DRAWING = self::HEADINGS + [
        'b' => 1, 'big' => 1, 'blockquote' => 1, 'body' => 1, 'br' => 1, 'center' => 1, 'code' => 1, 'dd' => 1,
        'div' => 1, 'dl' => 1, 'dt' => 1, 'em' => 1, 'embed' => 1, 'font' => 1, 'head' => 1, 'hr' => 1, 'i' => 1,
        'img' => 1, 'li' => 1, 'listing' => 1, 'menu' => 1, 'meta' => 1, 'nobr' => 1, 'ol' => 1, 'p' => 1,
        'pre' => 1, 'ruby' => 1, 's' => 1, 'small' => 1, 'span' => 1, 'strong' => 1, 'strike' => 1, 'sub' => 1,
        'sup' => 1, 'table' => 1, 'tt' => 1, 'u' => 1, 'ul' => 1, 'var' => 1,
        'foreignobject' => 1, 'desc' => 1, 'title' => 1, 'mi' => 1, 'mo' => 1, 'mn' => 1, 'ms' => 1,
        'mtext' => 1, 'annotation-xml' => 1,
    ];

    /** Tags that end a paragraph they stand in. */
    private const array CLOSES_PARAGRAPH = self::HEADINGS + [
        'address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'center' => 1, 'dd' => 1, 'details' => 1,
        'dialog' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'dt' => 1, 'fieldset' => 1, 'figcaption' => 1,
        'figure' => 1, 'footer' => 1, 'form' => 1, 'header' => 1, 'hgroup' => 1, 'hr' => 1, 'li' => 1,
        'listing' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1, 'p' => 1, 'plaintext' => 1, 'pre' => 1,
        'search' => 1, 'section' => 1, 'summary' => 1, 'table' => 1, 'ul' => 1, 'xmp' => 1,
    ];

    /** Elements whose own end tag may be left out: the end tag of what they stand in ends them too. */
    private const array IMPLIED = ['p' => 1, 'li' => 1, 'dd' => 1, 'dt' => 1, 'option' => 1, 'optgroup' => 1];

    private const array CELLS = ['td' => 1, 'th' => 1];

    /** What the end of a cell certainly ends with it; formatting opened in the cell is not opened again after it. */
    private const array IN_CELL = self::IMPLIED + self::FORMATTING + ['span' => 1];

    private const array SECTIONS = ['tbody' => 1, 'thead' => 1, 'tfoot' => 1];

    /** The end tags that end the cell they stand in, a cell's own among them. */
    private const array ENDS_CELL = self::CELLS + self::SECTIONS + ['tr' => 1, 'table' => 1];

    /** What the end tag of an element ends with it, where that is more than the element. */
    private const array ENDS = [
        'td' => self::IMPLIED, 'th' => self::IMPLIED,
        'tr' => self::IMPLIED + self::CELLS,
        'tbody' => self::IMPLIED + self::CELLS + ['tr' => 1],
        'thead' => self::IMPLIED + self::CELLS + ['tr' => 1],
        'tfoot' => self::IMPLIED + self::CELLS + ['tr' => 1],
        'table' => self::IMPLIED + self::CELLS + self::SECTIONS + ['tr' => 1, 'caption' => 1, 'colgroup' => 1],
        'li' => self::IMPLIED, 'dd' => self::IMPLIED, 'dt' => self::IMPLIED,
        'address' => self::IMPLIED, 'article' => self::IMPLIED, 'aside' => self::IMPLIED, 'blockquote' => self::IMPLIED,
        'center' => self::IMPLIED, 'details' => self::IMPLIED, 'div' => self::IMPLIED, 'dl' => self::IMPLIED,
        'fieldset' => self::IMPLIED, 'figcaption' => self::IMPLIED, 'figure' => self::IMPLIED,
        'footer' => self::IMPLIED, 'header' => self::IMPLIED, 'main' => self::IMPLIED, 'menu' => self::IMPLIED,
        'nav' => self::IMPLIED, 'ol' => self::IMPLIED, 'section' => self::IMPLIED, 'summary' => self::IMPLIED,
        'ul' => self::IMPLIED,
    ];

    /** Where an element may stand without ending anything around it. */
    private const array PLACES = [
        'li' => ['' => 1, 'ul' => 1, 'ol' => 1, 'menu' => 1, 'td' => 1, 'th' => 1],
        'dd' => ['' => 1, 'dl' => 1], 'dt' => ['' => 1, 'dl' => 1],
        'td' => ['tr' => 1], 'th' => ['tr' => 1],
        'tr' => self::SECTIONS + ['table' => 1],
        'tbody' => ['table' => 1], 'thead' => ['table' => 1], 'tfoot' => ['table' => 1],
        'caption' => ['table' => 1], 'colgroup' => ['table' => 1], 'col' => ['table' => 1, 'colgroup' => 1],
        'rb' => ['ruby' => 1], 'rt' => ['ruby' => 1], 'rtc' => ['ruby' => 1], 'rp' => ['ruby' => 1],
    ];

    /** The elements a start tag ends when they are the innermost ones, in this order. */
    private const array REPLACES = [
        'li' => [['li' => 1]],
        'dd' => [['dd' => 1, 'dt' => 1]], 'dt' => [['dd' => 1, 'dt' => 1]],
        'td' => [self::CELLS], 'th' => [self::CELLS],
        'tr' => [self::CELLS + ['caption' => 1, 'colgroup' => 1], ['tr' => 1]],
        'tbody' => [self::CELLS + ['caption' => 1, 'colgroup' => 1], ['tr' => 1], self::SECTIONS],
        'thead' => [self::CELLS + ['caption' => 1, 'colgroup' => 1], ['tr' => 1], self::SECTIONS],
        'tfoot' => [self::CELLS + ['caption' => 1, 'colgroup' => 1], ['tr' => 1], self::SECTIONS],
        'a' => [['a' => 1]], 'nobr' => [['nobr' => 1]], 'button' => [['button' => 1]],
    ];

    /** Parts of a table: each ends the cell before it, with all that is in the cell. */
    private const array TABLE_PARTS = self::CELLS + self::SECTIONS + ['tr' => 1, 'caption' => 1, 'colgroup' => 1, 'col' => 1];

    /** A second one inside the first may end the first. */
    private const array ALONE = ['a' => 1, 'nobr' => 1, 'button' => 1, 'table' => 1];

    /** The limit the text passes, null when it is within all of them. */
    public static function limit(string $html): ?OldHtmlLimit
    {
        // a character written as a number is a mistake too when its end is missing
        $pieces = substr_count($html, '&#');
        $bodyAttributes = 0;
        $tags = [];
        $names = [];
        $copied = 0;
        // `unsure`: the parser may have ended the elements below this place already, so they close only one by one
        $open = ['stack' => [], 'of' => [], 'unsure' => 0, 'formatting' => 0, 'forms' => 0];
        $rawEnd = null;
        $at = 0;
        while (($at = strpos($html, '<', $at)) !== false) {
            if (++$pieces > self::MAX_PIECES) {
                return OldHtmlLimit::Pieces;
            }
            $next = $html[$at + 1] ?? '';
            if ($next === '!' || $next === '?' || ($next === '/' && ! ctype_alpha($html[$at + 2] ?? ''))) {
                if (self::drawings($open) > 0 && substr_compare($html, '<![CDATA[', $at, 9) === 0) {
                    return OldHtmlLimit::Unclear;
                }
                $end = self::afterRemark($html, $at);
                if ($end === null) {
                    return null;
                }
                $at = $end;

                continue;
            }
            $nameAt = $at + ($next === '/' ? 2 : 1);
            if (! ctype_alpha($html[$nameAt] ?? '')) {
                $at++;

                continue;
            }
            $from = $at;
            $at = $nameAt + strcspn($html, " \t\n\r\f/>", $nameAt);
            $name = strtolower(substr($html, $nameAt, $at - $nameAt));
            $tags[$name] = true;
            if (count($tags) > self::MAX_NAMES) {
                return OldHtmlLimit::Pieces;
            }

            $attributes = -1;
            do {
                if (++$attributes > self::MAX_ATTRIBUTES) {
                    return OldHtmlLimit::Attributes;
                }
                if (preg_match(self::ATTRIBUTE, $html, $m, 0, $at) !== 1) {
                    // the text ends inside the tag: the parser drops it
                    return preg_last_error() === PREG_NO_ERROR ? null : OldHtmlLimit::Unclear;
                }
                $at += strlen($m[0]);
                if (($m[3] ?? '') !== '') {
                    $names[strtolower($m[3])] = true;
                    if (count($names) > self::MAX_NAMES) {
                        return OldHtmlLimit::Attributes;
                    }
                }
                $odd = ($m[3] ?? '').($m[4] ?? '');
                $pieces += max(0, substr_count($m[1], '/') - 1)
                    + (strpbrk($odd, '"\'<=`') === false ? 0 : (int) preg_match_all('/["\'<=`]/', $odd));
                if ($pieces > self::MAX_PIECES) {
                    return OldHtmlLimit::Pieces;
                }
            } while (($m[2] ?? '') === '');

            if ($next === '/') {
                if ($name === $rawEnd) {
                    $rawEnd = null;
                } elseif (! self::end($open, $name) && isset(self::FORMATTING[$name])) {
                    // out of order, it makes the parser build up to eight levels anew
                    $copied += 8 * $open['formatting'];
                }
            } elseif (in_array($name, ['html', 'head', 'body'], true)) {
                // there is one such element: it gets the attributes of every such tag
                $bodyAttributes += $attributes;
                if ($bodyAttributes > self::MAX_ATTRIBUTES) {
                    return OldHtmlLimit::Attributes;
                }
                $open['unsure'] = count($open['stack']);
                if ($name === 'html' && self::drawings($open) > 0) {
                    // inside a drawing it is an element like any other
                    self::start($open, $name, false, 0);
                }
            } elseif (self::start($open, $name, str_ends_with($m[1], '/'), self::ELEMENT_BYTES + self::ATTRIBUTE_BYTES * $attributes + self::written(substr($html, $from, $at - $from)))) {
                $end = preg_match('~</'.$name.'(?=[ \t\n\r\f/>])~i', $html, $m, PREG_OFFSET_CAPTURE, $at) === 1 ? $m[0][1] : null;
                $raw = substr($html, $at, ($end ?? strlen($html)) - $at);
                if (self::isUnclear($open, $name, $raw)) {
                    return OldHtmlLimit::Unclear;
                }
                if ($end === null) {
                    return null;
                }
                $at = $end;
                $rawEnd = $name;
            }
            $copied += $open['formatting'];
            if ($copied > self::MAX_COPIED) {
                return OldHtmlLimit::Copied;
            }
            if (count($open['stack']) > self::MAX_OPEN) {
                return OldHtmlLimit::Open;
            }
        }

        return null;
    }

    /** The most bytes these letters take when they are written out again: a lone `&` becomes `&amp;`, a quote `&quot;`. */
    private static function written(string $letters): int
    {
        return strlen($letters) + 5 * (substr_count($letters, '&') + substr_count($letters, '<') + substr_count($letters, '>')
            + substr_count($letters, '"') + substr_count($letters, "\u{A0}"));
    }

    /** The place after a comment, a doctype or the like that starts at $at; null when the text ends inside it. */
    private static function afterRemark(string $html, int $at): ?int
    {
        if (substr_compare($html, '<!--', $at, 4) === 0) {
            return preg_match('~\G<!--(?:-?>|(?:[^-]++|-(?!-!?>))*+--!?>)~', $html, $m, 0, $at) === 1 ? $at + strlen($m[0]) : null;
        }
        $end = strpos($html, '>', $at);

        return $end === false ? null : $end + 1;
    }

    /**
     * Whether tags inside a script, a title or the like may count for the parser, or its end may be elsewhere.
     *
     * @param  Open  $open
     */
    private static function isUnclear(array $open, string $name, string $content): bool
    {
        if (self::drawings($open) + self::choices($open) > 0) {
            return str_contains($content, '<');
        }
        $comment = $name === 'script' ? strpos($content, '<!--') : false;

        return $comment !== false && stripos($content, '<script', $comment) !== false;
    }

    /**
     * @param  Open  $open
     * @return bool whether what follows is text up to the end tag of $name
     */
    private static function start(array &$open, string $name, bool $closed, int $weight): bool
    {
        $drawings = self::drawings($open);
        $choices = self::choices($open);
        $last = count($open['stack']) - 1;
        $inDrawing = $last >= $open['unsure'] && $open['stack'][$last]['drawn'];
        $drawn = $choices === 0 && ($name === 'svg' || $name === 'math' || ($inDrawing && ! isset(self::LEAVES_DRAWING[$name])));
        if ($drawn && $closed) {
            return false;
        }
        if (isset(self::RAW[$name])) {
            if ($name === 'xmp' || $choices > 0) {
                $open['unsure'] = $last + 1;
            }

            return true;
        }
        // these two start HTML inside a drawing and end nothing around them
        $standsInDrawing = $inDrawing && ($name === 'desc' || $name === 'foreignobject');
        if ($choices > 0 || ($drawings > 0 && ! $drawn && ! $standsInDrawing)) {
            $open['unsure'] = $last + 1;
        } elseif ($drawings === 0) {
            self::place($open, $name);
        }
        if (isset(self::VOID[$name]) && ($drawings === 0 || isset(self::LEAVES_DRAWING[$name]))) {
            return false;
        }
        if ($name === 'form') {
            $open['forms']++;
        }
        $weight = ! $drawn && isset(self::FORMATTING[$name]) ? $weight : 0;
        $open['stack'][] = ['name' => $name, 'drawn' => $drawn, 'weight' => $weight, 'forms' => $open['forms']];
        $open['of'][$name] = ($open['of'][$name] ?? 0) + 1;
        $open['formatting'] += $weight;

        return false;
    }

    /**
     * Ends what a start tag certainly ends; where it may end more, what is open is unsure from here on.
     *
     * @param  Open  $open
     */
    private static function place(array &$open, string $name): void
    {
        $inside = self::innermost($open);
        if (isset(self::CLOSES_PARAGRAPH[$name])) {
            if ($inside === 'p') {
                self::cut($open, count($open['stack']) - 1);
            }
            if (($open['of']['p'] ?? 0) > 0) {
                $open['unsure'] = count($open['stack']);
            }
        }
        $through = isset(self::TABLE_PARTS[$name]) ? self::IMPLIED : [];
        $cell = $through === [] ? null : self::cell($open);
        if ($cell !== null) {
            self::cut($open, $cell);
        }
        foreach (self::REPLACES[$name] ?? [] as $names) {
            $last = count($open['stack']) - 1;
            $at = $last;
            while ($at >= $open['unsure'] && isset($through[$open['stack'][$at]['name']])) {
                $at--;
            }
            if ($at >= 0 && ($at === $last || $at >= $open['unsure']) && isset($names[$open['stack'][$at]['name']])) {
                self::cut($open, $at);
            }
        }

        $inside = self::innermost($open);
        $sameKind = (isset(self::HEADINGS[$name]) && isset(self::HEADINGS[$inside]))
            || (($name === 'option' || $name === 'optgroup') && $inside === 'option');
        if ($sameKind && $open['formatting'] === 0) {
            self::cut($open, count($open['stack']) - 1);
        } elseif (isset(self::TABLE_PARTS[$name])
            && (count($open['stack']) <= $open['unsure'] || ! isset(self::PLACES[$name][$inside]))) {
            // outside a table the parser leaves the tag out: neither it nor its end tag closes anything
            $open['unsure'] = count($open['stack']) + 1;
        } elseif ($sameKind
            || (isset(self::PLACES[$name]) && ! isset(self::PLACES[$name][$inside]))
            || (isset(self::ALONE[$name]) && ($open['of'][$name] ?? 0) > 0)) {
            $open['unsure'] = count($open['stack']);
        }
    }

    /**
     * @param  Open  $open
     * @return bool whether the element was certainly closed
     */
    private static function end(array &$open, string $name): bool
    {
        $last = count($open['stack']) - 1;
        $inside = self::innermost($open);
        $form = true;
        if ($name === 'form') {
            // a form inside a form, or an end out of order, and the parser no longer knows which one is open
            $form = $last >= 0 && $open['stack'][$last]['forms'] === $open['forms'];
            $open['forms']++;
        }
        if ($form && ($name === $inside || (isset(self::HEADINGS[$name]) && isset(self::HEADINGS[$inside])))) {
            self::cut($open, $last);

            return true;
        }
        if (isset(self::ENDS[$name]) && self::drawings($open) + self::choices($open) === 0) {
            for ($at = isset(self::ENDS_CELL[$name]) ? self::cell($open) ?? $last : $last; $at >= $open['unsure']; $at--) {
                if ($open['stack'][$at]['name'] === $name) {
                    self::cut($open, $at);

                    return true;
                }
                if (! isset(self::ENDS[$name][$open['stack'][$at]['name']])) {
                    break;
                }
            }
        }
        if ((isset(self::FORMATTING[$name]) || $name === 'span') && self::drawings($open) + self::choices($open) === 0) {
            // crossed with other formatting (`<b><i></b></i>`): it alone is closed, the others are opened again
            for ($at = $last; $at >= $open['unsure']; $at--) {
                $crossed = $open['stack'][$at]['name'];
                if ($crossed === $name) {
                    $open['of'][$name]--;
                    $open['formatting'] -= $open['stack'][$at]['weight'];
                    array_splice($open['stack'], $at, 1);

                    return true;
                }
                if ($crossed !== 'span' && ! isset(self::FORMATTING[$crossed])) {
                    break;
                }
            }
        }
        $open['unsure'] = $last + 1;

        return false;
    }

    /**
     * The place of the innermost cell when nothing is open in it but what its end certainly ends.
     *
     * @param  Open  $open
     */
    private static function cell(array $open): ?int
    {
        for ($at = count($open['stack']) - 1; $at >= $open['unsure']; $at--) {
            $name = $open['stack'][$at]['name'];
            if (isset(self::CELLS[$name])) {
                return $at;
            }
            if (! isset(self::IN_CELL[$name])) {
                return null;
            }
        }

        return null;
    }

    /**
     * Takes off the elements from place $to on.
     *
     * @param  Open  $open
     */
    private static function cut(array &$open, int $to): void
    {
        while (count($open['stack']) > $to && ($gone = array_pop($open['stack'])) !== null) {
            $open['of'][$gone['name']]--;
            $open['formatting'] -= $gone['weight'];
        }
        $open['unsure'] = min($open['unsure'], $to);
    }

    /** @param Open $open */
    private static function innermost(array $open): string
    {
        return $open['stack'] === [] ? '' : $open['stack'][count($open['stack']) - 1]['name'];
    }

    /** @param Open $open */
    private static function drawings(array $open): int
    {
        return ($open['of']['svg'] ?? 0) + ($open['of']['math'] ?? 0);
    }

    /** @param Open $open */
    private static function choices(array $open): int
    {
        return ($open['of']['select'] ?? 0) + ($open['of']['template'] ?? 0);
    }
}
