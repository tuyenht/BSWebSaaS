<?php

namespace App\Modules\Admin\Support;

/**
 * A long list's HTML made smaller for each Livewire answer, with the same page drawn from it:
 *
 *  - a run of white space between two tags becomes one character (a line break when the run held
 *    one), which the browser draws exactly as the run; never inside <pre>, <textarea>, <script> or
 *    <style>, never inside a tag, and text with words in it is left as it is;
 *  - an icon drawn more than once (the admin icon's one-path <svg>) keeps its own <svg> with every
 *    attribute and points at one copy of its path (<use href="#…">), the copies kept once in a
 *    hidden <svg> at the end of the list. The path takes the colours and line of its own icon, as
 *    it did inside it. An icon inside a wire:ignore element stays whole and is not counted: the
 *    page keeps that element from an earlier answer (a screen's guide is printed on the first one
 *    only), so it must not point at a copy a later answer may no longer send; the same holds for an
 *    icon inside an island (@island), which a later answer may skip. An icon inside a
 *    <template> always points at a copy, even when it is drawn once: the browser keeps what it drew
 *    from a template (x-if, x-for, x-teleport) across later answers, and every answer that still
 *    holds the template sends that copy again, however often the icon shows elsewhere.
 *
 * Only what comes before the list's menu kit (ListMenuKit::html(), the last part of the list) is
 * changed: the kit is copied into the rows' menus as it is.
 */
final class CompactListHtml
{
    public static function apply(string $html): string
    {
        // a Livewire component inside the list is drawn on its own later, its icons pointing at copies
        // this list may no longer hold: such a list is sent as it is
        $components = preg_match_all('/\swire:id="/', $html);
        if ($components === false || $components > 1) {
            return $html;
        }
        $kitAt = strpos($html, '<template data-lm-kit=');
        $close = strrpos($html, '</');
        if ($close === false) {
            return $html;
        }
        $cut = $kitAt === false ? $close : $kitAt;
        $head = self::space(substr($html, 0, $cut));
        [$head, $sprite] = self::icons($head);

        return $head.$sprite.substr($html, $cut);
    }

    private static function space(string $html): string
    {
        return preg_replace_callback(
            '/<(pre|textarea|script|style)\b.*?<\/\1\s*>|<!--.*?-->|<(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>|[^<]++/si',
            static function (array $m): string {
                $part = $m[0];
                if ($part[0] === '<') {
                    return ($m[1] ?? '') !== '' || str_starts_with($part, '<!--') ? $part : self::tag($part);
                }
                if (strlen($part) < 2 || trim($part, " \t\n\r\f") !== '') {
                    return $part;
                }

                return str_contains($part, "\n") ? "\n" : ' ';
            },
            $html,
        ) ?? $html;
    }

    /** Inside a tag: one space between its attributes, and one between the names of a class. */
    private static function tag(string $tag): string
    {
        return preg_replace_callback('/(?<=\s)(class=")([^"]*)"|"[^"]*+"|\'[^\']*+\'|\s{2,}/',
            static fn (array $m): string => match (true) {
                isset($m[2]) => $m[1].trim(preg_replace('/\s+/', ' ', $m[2]) ?? $m[2]).'"',
                $m[0][0] === '"' || $m[0][0] === "'" => $m[0],
                default => ' ',
            }, $tag) ?? $tag;
    }

    /** @return array{0: string, 1: string} */
    private static function icons(string $html): array
    {
        $pattern = '/(<svg\b[^>]*>)\s*<path d="([^"]*)"\s*\/>\s*<\/svg>/';
        // the parts a later answer does not redraw are left as they are: [text, may change]
        $parts = self::ignored($html);
        // the templates are read on the whole HTML: a part left alone may sit inside one
        $templates = self::templates($html);
        $counts = [];
        $at = 0;
        foreach ($parts as [$part, $open]) {
            if ($open && preg_match_all($pattern, $part, $all, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($all[2] as $i => [$d]) {
                    // an icon in a template counts as drawn twice: it always points at a copy
                    $counts[$d] = ($counts[$d] ?? 0) + (self::inside($templates, $at + $all[0][$i][1]) ? 2 : 1);
                }
            }
            $at += strlen($part);
        }
        $repeated = array_filter($counts, static fn (int $n): bool => $n > 1);
        if ($repeated === []) {
            return [$html, ''];
        }
        $ids = [];
        foreach (array_keys($repeated) as $d) {
            $ids[$d] = 'lmi-'.substr(md5((string) $d), 0, 10);
        }
        $out = '';
        foreach ($parts as [$part, $open]) {
            $out .= $open ? preg_replace_callback($pattern, static fn (array $m): string => isset($ids[$m[2]])
                ? $m[1].'<use href="#'.$ids[$m[2]].'"/></svg>'
                : $m[0], $part) ?? $part : $part;
        }
        $defs = '';
        foreach ($ids as $d => $id) {
            $defs .= '<path id="'.$id.'" d="'.$d.'"/>';
        }

        return [$out, '<svg aria-hidden="true" focusable="false" width="0" height="0" style="position:absolute" wire:key="lmi-'.md5($defs).'"><defs>'.$defs.'</defs></svg>'];
    }

    /**
     * Where each outermost <template> element of the HTML runs, from its start tag to its end tag (to
     * the end when it has none). Telling a template apart only ever adds copies, so an unusual "<template"
     * (in a quoted value, an unclosed one) costs bytes, never an icon.
     *
     * @return list<array{0: int, 1: int}> each one's start and end offset
     */
    private static function templates(string $html): array
    {
        if (preg_match_all('/<(\/?)template(?=[\s>\/])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i', $html, $tags, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        $ranges = [];
        $depth = 0;
        $from = 0;
        foreach ($tags[0] as $i => [$tag, $at]) {
            if ($tags[1][$i][0] === '') {
                if ($depth++ === 0) {
                    $from = $at;
                }
            } elseif ($depth > 0 && --$depth === 0) {
                $ranges[] = [$from, $at + strlen($tag)];
            }
        }
        if ($depth > 0) {
            $ranges[] = [$from, strlen($html)];
        }

        return $ranges;
    }

    /** @param  list<array{0: int, 1: int}>  $ranges */
    private static function inside(array $ranges, int $at): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($at >= $from && $at < $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The HTML cut at each part Livewire's morph may leave alone: an element marked wire:ignore or
     * wire:ignore.children (not wire:ignore.self, whose children are redrawn), from its start tag to
     * its end tag, and an island (@island), from its start marker to its end marker: a later answer
     * may send an island empty, marked to be skipped, and the page then keeps what it drew before.
     * The text of a <script>, <textarea> or <style> is cut out the same way: it is not drawn.
     *
     * @return list<array{0: string, 1: bool}> each part and whether a later answer redraws it
     */
    private static function ignored(string $html): array
    {
        $starts = [];
        if (preg_match_all('/<!--\[if FRAGMENT:(type=island\|[^\]]*)\]><!\[endif\]-->/', $html, $islands, PREG_OFFSET_CAPTURE) === false) {
            return [[$html, false]];
        }
        foreach ($islands[0] as $i => [, $from]) {
            $starts[] = [$from, null, '/'.preg_quote('<!--[if ENDFRAGMENT:'.$islands[1][$i][0].']><![endif]-->', '/').'/'];
        }
        // the text of a <script>, <textarea> or <style> is not drawn: what looks like an icon there is
        // words a script or a field may use elsewhere, so it stays as it was written
        if (preg_match_all('/<(script|textarea|style)(?=[\s>\/])/i', $html, $raw, PREG_OFFSET_CAPTURE) === false) {
            return [[$html, false]];
        }
        foreach ($raw[0] as $i => [, $from]) {
            $starts[] = [$from, null, '/<\/'.$raw[1][$i][0].'\s*>/i'];
        }
        $attrs = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>';
        if (str_contains($html, 'wire:ignore')) {
            if (preg_match_all('/\swire:ignore(?!\.self\b)[\s=>\/.]/', $html, $hits, PREG_OFFSET_CAPTURE) === false) {
                return [[$html, false]];
            }
            // each one's start tag: the nearest "<" before it, whose tag (a quoted value read whole) holds it;
            // anything else (the words in a quoted value or in text) leaves every icon of the list as it is
            foreach ($hits[0] as [, $hit]) {
                $from = strrpos($html, '<', $hit - strlen($html));
                if ($from === false || preg_match('/\G<([a-z][a-z0-9-]*)(?=[\s>\/])'.$attrs.'/i', $html, $m, 0, $from) !== 1
                    || $from + strlen($m[0]) <= $hit) {
                    return [[$html, false]];
                }
                $starts[] = [$from, $m[1], ''];
            }
        }
        if ($starts === []) {
            return [[$html, true]];
        }
        usort($starts, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $ranges = [];
        $at = 0;
        foreach ($starts as [$from, $name, $marker]) {
            if ($name === null) {
                // an island or a text: to its own end marker or end tag, to the end when it has none
                $end = preg_match($marker, $html, $m, PREG_OFFSET_CAPTURE, $from) === 1 ? $m[0][1] + strlen($m[0][0]) : strlen($html);
            } else {
                // an element: its end tag, the same name's start and end tags counted from it
                $same = '/<(\/?)'.preg_quote($name, '/').'(?=[\s>\/])'.$attrs.'/i';
                $depth = 0;
                $end = strlen($html);
                $pos = $from;
                while (($hit = preg_match($same, $html, $m, PREG_OFFSET_CAPTURE, $pos)) === 1) {
                    $depth += $m[1][0] === '/' ? -1 : (str_ends_with($m[0][0], '/>') ? 0 : 1);
                    $pos = $m[0][1] + strlen($m[0][0]);
                    if ($depth <= 0) {
                        $end = $pos;
                        break;
                    }
                }
                if ($hit === false) {
                    return [[$html, false]];
                }
            }
            $last = array_pop($ranges);
            if ($last !== null && $from < $at) {
                // inside a part already left alone: that part reaches at least as far as this one
                $at = max($at, $end);
                $ranges[] = [$last[0], $at];

                continue;
            }
            if ($last !== null) {
                $ranges[] = $last;
            }
            $ranges[] = [$from, $end];
            $at = $end;
        }
        $parts = [];
        $at = 0;
        foreach ($ranges as [$from, $end]) {
            $parts[] = [substr($html, $at, $from - $at), true];
            $parts[] = [substr($html, $from, $end - $from), false];
            $at = $end;
        }
        $parts[] = [substr($html, $at), true];

        return $parts;
    }
}
