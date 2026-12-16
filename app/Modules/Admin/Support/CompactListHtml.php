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
 *    only), so it must not point at a copy a later answer may no longer send.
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
        $counts = [];
        foreach ($parts as [$part, $open]) {
            if ($open && preg_match_all($pattern, $part, $all) > 0) {
                foreach ($all[2] as $d) {
                    $counts[$d] = ($counts[$d] ?? 0) + 1;
                }
            }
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
     * The HTML cut at each element Livewire's morph leaves alone (wire:ignore, wire:ignore.children;
     * not wire:ignore.self, whose children are redrawn), from its start tag to its end tag.
     *
     * @return list<array{0: string, 1: bool}> each part and whether a later answer redraws it
     */
    private static function ignored(string $html): array
    {
        if (! str_contains($html, 'wire:ignore')) {
            return [[$html, true]];
        }
        $attrs = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>';
        $found = preg_match_all('/\swire:ignore(?!\.self\b)[\s=>\/.]/', $html, $hits, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            return [[$html, false]];
        }
        // each one's start tag: the nearest "<" before it, whose tag (a quoted value read whole) holds it;
        // anything else (the words in a quoted value or in text) leaves every icon of the list as it is
        $starts = [];
        foreach ($hits[0] as [, $hit]) {
            $from = strrpos($html, '<', $hit - strlen($html));
            if ($from === false || preg_match('/\G<([a-z][a-z0-9-]*)(?=[\s>\/])'.$attrs.'/i', $html, $m, 0, $from) !== 1
                || $from + strlen($m[0]) <= $hit) {
                return [[$html, false]];
            }
            $starts[] = [$from, $m[1]];
        }
        $parts = [];
        $at = 0;
        foreach ($starts as [$from, $name]) {
            if ($from < $at) {
                continue; // inside an element already left alone
            }
            // its end tag: the same name's start and end tags counted from it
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
            $parts[] = [substr($html, $at, $from - $at), true];
            $parts[] = [substr($html, $from, $end - $from), false];
            $at = $end;
        }
        $parts[] = [substr($html, $at), true];

        return $parts;
    }
}
