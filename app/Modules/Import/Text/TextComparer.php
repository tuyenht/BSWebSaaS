<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

/**
 * Says what differs between two HTML texts: words added, removed or changed, capitals, blocks moved,
 * headings lost, and facts missing or added (Facts). Markup, styling and picture addresses are not
 * differences.
 *
 * Blocks first: equal blocks are lined up, then words are compared inside what is left. Lining up takes
 * the common start and end; a stretch of up to MAX_WORDS a side is compared exactly (longest common
 * run of items); a longer one is cut at the items that stand once on each side, and what still cannot be
 * cut is shown whole. So the work grows about linearly with the text, never with its square.
 */
final readonly class TextComparer
{
    public const int MAX_BLOCKS = 2000;

    /** The longest stretch, a side, compared item by item. */
    public const int MAX_WORDS = 400;

    public const int MAX_DIFFERENCES = 20;

    public const int MAX_FACTS = 30;

    /** How many new blocks ahead are looked through for the one an old block became. */
    private const int LOOK_AHEAD = 20;

    /** @param list<string> $ownHosts hosts of the old website, whose links are compared by path */
    public static function compare(string $old, string $new, array $ownHosts = []): TextComparison
    {
        $a = PlainBlocks::of($old);
        $b = PlainBlocks::of($new);
        [$missing, $added] = self::facts($a, $b, $ownHosts);
        $oldWords = count(self::words($a->blocks));
        $newWords = count(self::words($b->blocks));

        if (count($a->blocks) > self::MAX_BLOCKS || count($b->blocks) > self::MAX_BLOCKS) {
            return new TextComparison(false, true, $oldWords, $newWords, [], false, $missing, $added);
        }

        $found = self::differences($a->blocks, $b->blocks);

        return new TextComparison(
            $found === [] && $missing === [] && $added === [],
            false,
            $oldWords,
            $newWords,
            array_slice($found, 0, self::MAX_DIFFERENCES),
            count($found) > self::MAX_DIFFERENCES,
            $missing,
            $added,
        );
    }

    /**
     * @param  list<string>  $ownHosts
     * @return array{list<string>, list<string>} missing from the new text, added in it
     */
    private static function facts(PlainBlocks $a, PlainBlocks $b, array $ownHosts): array
    {
        $old = Facts::of($a, $ownHosts);
        $new = Facts::of($b, $ownHosts);
        $missing = array_values(array_diff($old, $new));
        $added = array_values(array_diff($new, $old));
        if ($a->pictures > $b->pictures) {
            array_unshift($missing, 'pictures: '.($a->pictures - $b->pictures));
        } elseif ($b->pictures > $a->pictures) {
            array_unshift($added, 'pictures: '.($b->pictures - $a->pictures));
        }

        return [self::short($missing), self::short($added)];
    }

    /**
     * @param  list<string>  $facts
     * @return list<string>
     */
    private static function short(array $facts): array
    {
        return array_map(
            static fn (string $fact): string => mb_substr($fact, 0, TextDifference::MAX_LENGTH),
            array_slice($facts, 0, self::MAX_FACTS),
        );
    }

    /**
     * @param  array<int, array{kind: string, text: string, words: list<string>}>  $blocks
     * @return list<string>
     */
    private static function words(array $blocks): array
    {
        $words = [];
        foreach ($blocks as $block) {
            foreach ($block['words'] as $word) {
                $words[] = $word;
            }
        }

        return $words;
    }

    /** @param array{kind: string, text: string, words: list<string>} $block */
    private static function key(array $block): string
    {
        return implode("\x1F", $block['words']);
    }

    /**
     * In the order of the old text; it stops looking once there is one more than are listed.
     *
     * @param  list<array{kind: string, text: string, words: list<string>}>  $old
     * @param  list<array{kind: string, text: string, words: list<string>}>  $new
     * @return list<TextDifference>
     */
    private static function differences(array $old, array $new): array
    {
        $oldKeys = array_map(self::key(...), $old);
        $newKeys = array_map(self::key(...), $new);
        $same = self::match($oldKeys, $newKeys);

        /** @var list<array{int, TextDifference}> $found each with its place in the old text */
        $found = [];
        foreach ($same as $i => $j) {
            if ($old[$i]['kind'] === PlainBlocks::HEADING && $new[$j]['kind'] !== PlainBlocks::HEADING) {
                $found[] = [$i, self::difference(TextDifference::HEADING, $old[$i]['text'], $new[$j]['text'])];
            }
        }

        // a block left over on both sides has moved
        $taken = array_flip($same);
        $free = [];
        foreach ($newKeys as $j => $text) {
            if (! isset($taken[$j])) {
                $free[$text][] = $j;
            }
        }
        $moved = [];
        foreach ($oldKeys as $i => $text) {
            if (! isset($same[$i]) && ($free[$text] ?? []) !== []) {
                $j = array_shift($free[$text]);
                $moved[$i] = $j;
                $kind = $old[$i]['kind'] === PlainBlocks::HEADING && $new[$j]['kind'] !== PlainBlocks::HEADING
                    ? TextDifference::HEADING : TextDifference::MOVED;
                $found[] = [$i, self::difference($kind, $old[$i]['text'], $new[$j]['text'])];
            }
        }
        $movedTo = array_flip($moved);

        $i = 0;
        $j = 0;
        $shown = 0;
        foreach ($same + [count($old) => count($new)] as $nextI => $nextJ) {
            $left = [];
            for (; $i < $nextI; $i++) {
                if (! isset($moved[$i])) {
                    $left[$i] = $old[$i];
                }
            }
            $right = [];
            for (; $j < $nextJ; $j++) {
                if (! isset($movedTo[$j])) {
                    $right[] = $new[$j];
                }
            }
            $i = $nextI + 1;
            $j = $nextJ + 1;
            foreach (self::stretch($left, $right) as [$place, $difference]) {
                $found[] = [$place, $difference];
                if (++$shown > self::MAX_DIFFERENCES) {
                    break 2;
                }
            }
        }
        usort($found, static fn (array $x, array $y): int => $x[0] <=> $y[0]);

        return array_column($found, 1);
    }

    /**
     * The differences of one stretch of blocks with no equal block in it.
     *
     * @param  array<int, array{kind: string, text: string, words: list<string>}>  $old  keyed by place in the old text
     * @param  list<array{kind: string, text: string, words: list<string>}>  $new
     * @return iterable<array{int, TextDifference}>
     */
    private static function stretch(array $old, array $new): iterable
    {
        if ($old === [] && $new === []) {
            return;
        }
        $place = array_key_first($old) ?? PHP_INT_MAX;

        $headings = array_filter($old, static fn (array $block): bool => $block['kind'] === PlainBlocks::HEADING);
        $kept = count(array_filter($new, static fn (array $block): bool => $block['kind'] === PlainBlocks::HEADING));
        if ($new !== []) {
            foreach (array_slice($headings, $kept, preserve_keys: true) as $at => $block) {
                yield [$at, self::difference(TextDifference::HEADING, $block['text'], '')];
            }
        }

        foreach (self::segments($old, $new) as [$a, $b]) {
            $same = self::match($a, $b);
            $i = 0;
            $j = 0;
            foreach ($same + [count($a) => count($b)] as $nextI => $nextJ) {
                if ($nextI > $i || $nextJ > $j) {
                    $was = array_slice($a, $i, $nextI - $i);
                    $now = array_slice($b, $j, $nextJ - $j);
                    $kind = match (true) {
                        $was === [] => TextDifference::ADDED,
                        $now === [] => TextDifference::REMOVED,
                        mb_strtolower(implode(' ', $was)) === mb_strtolower(implode(' ', $now)) => TextDifference::LETTER_CASE,
                        default => TextDifference::CHANGED,
                    };
                    yield [$place, self::difference($kind, self::join($was), self::join($now))];
                }
                $i = $nextI + 1;
                $j = $nextJ + 1;
            }
        }
    }

    /**
     * The words to compare with each other. A short stretch is one text on each side, so a block split in
     * two or two joined are no difference. A long one is first cut where an old block and a new one share
     * most of their words, so that an edit in every paragraph is still shown paragraph by paragraph.
     *
     * @param  array<int, array{kind: string, text: string, words: list<string>}>  $old
     * @param  list<array{kind: string, text: string, words: list<string>}>  $new
     * @return iterable<array{list<string>, list<string>}>
     */
    private static function segments(array $old, array $new): iterable
    {
        $a = self::words($old);
        $b = self::words($new);
        if ($a === $b) {
            return;
        }
        if (count($a) <= self::MAX_WORDS && count($b) <= self::MAX_WORDS) {
            yield [$a, $b];

            return;
        }

        $a = [];
        $b = [];
        $j = 0;
        $blocks = array_values($old);
        foreach ($blocks as $at => $block) {
            $best = null;
            $share = 0.5;
            for ($k = $j, $end = min(count($new), $j + self::LOOK_AHEAD); $k < $end; $k++) {
                $score = self::share($block['words'], $new[$k]['words']);
                if ($score > $share) {
                    [$best, $share] = [$k, $score];
                }
            }
            // not the one the next old block is closer to: then this block is the one that is gone
            if ($best === null || (isset($blocks[$at + 1]) && self::share($blocks[$at + 1]['words'], $new[$best]['words']) > $share)) {
                array_push($a, ...$block['words']);

                continue;
            }
            for (; $j < $best; $j++) {
                array_push($b, ...$new[$j]['words']);
            }
            if ($a !== $b) {
                yield [$a, $b];
            }
            $a = [];
            $b = [];
            if ($block['words'] !== $new[$best]['words']) {
                yield [$block['words'], $new[$best]['words']];
            }
            $j = $best + 1;
        }
        for (; $j < count($new); $j++) {
            array_push($b, ...$new[$j]['words']);
        }
        if ($a !== $b) {
            yield [$a, $b];
        }
    }

    /**
     * How much two lists of words have in common, from 0 to 1.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function share(array $a, array $b): float
    {
        $total = count($a) + count($b);
        // too unlike in length to pass, without counting
        if (min(count($a), count($b)) * 4 <= $total) {
            return 0.0;
        }
        $left = array_count_values($a);
        $common = 0;
        foreach ($b as $word) {
            if (($left[$word] ?? 0) > 0) {
                $left[$word]--;
                $common++;
            }
        }

        return 2 * $common / $total;
    }

    /**
     * The items of $a and $b that stand for each other, in order in both.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return array<int, int> place in $a => place in $b, ascending
     */
    private static function match(array $a, array $b): array
    {
        $pairs = [];
        $open = [[0, count($a), 0, count($b)]];
        while ($open !== []) {
            [$i, $endI, $j, $endJ] = array_pop($open);
            while ($i < $endI && $j < $endJ && $a[$i] === $b[$j]) {
                $pairs[$i++] = $j++;
            }
            while ($i < $endI && $j < $endJ && $a[$endI - 1] === $b[$endJ - 1]) {
                $pairs[--$endI] = --$endJ;
            }
            if ($i === $endI || $j === $endJ) {
                continue;
            }
            if ($endI - $i <= self::MAX_WORDS && $endJ - $j <= self::MAX_WORDS) {
                $pairs += self::exact(array_slice($a, $i, $endI - $i), array_slice($b, $j, $endJ - $j), $i, $j);

                continue;
            }
            $anchors = self::anchors($a, $b, $i, $endI, $j, $endJ);
            if ($anchors === []) {
                continue;
            }
            foreach ($anchors as [$x, $y]) {
                $pairs[$x] = $y;
                $open[] = [$i, $x, $j, $y];
                [$i, $j] = [$x + 1, $y + 1];
            }
            $open[] = [$i, $endI, $j, $endJ];
        }
        ksort($pairs);

        return $pairs;
    }

    /**
     * The longest common run of items of two short lists.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return array<int, int>
     */
    private static function exact(array $a, array $b, int $fromA, int $fromB): array
    {
        $n = count($a);
        $m = count($b);
        $length = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $length[$i][$j] = $a[$i] === $b[$j]
                    ? $length[$i + 1][$j + 1] + 1
                    : max($length[$i + 1][$j], $length[$i][$j + 1]);
            }
        }
        $pairs = [];
        for ($i = 0, $j = 0; $i < $n && $j < $m;) {
            if ($a[$i] === $b[$j]) {
                $pairs[$fromA + $i++] = $fromB + $j++;
            } elseif ($length[$i + 1][$j] >= $length[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $pairs;
    }

    /**
     * The items that stand exactly once on each side of a stretch, as many as keep the same order in both.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<array{int, int}>
     */
    private static function anchors(array $a, array $b, int $i, int $endI, int $j, int $endJ): array
    {
        $inA = array_count_values(array_slice($a, $i, $endI - $i));
        $inB = array_count_values(array_slice($b, $j, $endJ - $j));
        $at = [];
        for ($y = $j; $y < $endJ; $y++) {
            $at[$b[$y]] = $y;
        }

        // the longest rising run of places in $b, by patience sorting
        $tops = [];
        $chain = [];
        $links = [];
        for ($x = $i; $x < $endI; $x++) {
            $item = $a[$x];
            if ($inA[$item] !== 1 || ($inB[$item] ?? 0) !== 1) {
                continue;
            }
            $y = $at[$item];
            $low = 0;
            $high = count($tops);
            while ($low < $high) {
                $middle = ($low + $high) >> 1;
                if ($tops[$middle] < $y) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $tops[$low] = $y;
            $links[] = [$x, $y, $low === 0 ? null : $chain[$low - 1]];
            $chain[$low] = count($links) - 1;
        }

        $run = [];
        for ($link = $tops === [] ? null : $chain[count($tops) - 1]; $link !== null; $link = $links[$link][2]) {
            $run[] = [$links[$link][0], $links[$link][1]];
        }

        return array_reverse($run);
    }

    /** @param list<string> $words */
    private static function join(array $words): string
    {
        // enough words to fill what is kept; no space beside a Chinese or Japanese sign
        $text = implode(' ', array_slice($words, 0, TextDifference::MAX_LENGTH));

        return (string) preg_replace('/(?<=[\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}]) | (?=[\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}])/u', '', $text);
    }

    private static function difference(string $kind, string $old, string $new): TextDifference
    {
        return new TextDifference($kind, mb_substr($old, 0, TextDifference::MAX_LENGTH), mb_substr($new, 0, TextDifference::MAX_LENGTH));
    }
}
