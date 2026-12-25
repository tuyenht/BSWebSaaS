<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Support\TextKeys;
use App\Modules\Shared\Support\ScriptSigns;

/**
 * Says what differs between two HTML texts: words added, removed or changed, capitals, blocks moved,
 * headings lost, and facts missing or added (Facts). Markup, styling and picture addresses are not
 * differences.
 *
 * Blocks first: equal blocks are lined up, then words are compared inside what is left. Lining up takes
 * the common start and end; a stretch of up to MAX_WORDS a side is compared exactly (longest common
 * run of items); a longer one is cut at the items that stand once on each side, then at the blocks that
 * share most of their words, and what still cannot be cut is shown whole. All of it together may take
 * MAX_WORK steps; once they are spent, the stretches that are left are shown whole.
 *
 * @phpstan-type Block array{kind: string, text: string, words: list<string>}
 * @phpstan-type Side array{words: list<string>, keys: list<int>, blockOf: list<int>, starts: list<int>, blocks: list<Block>, places: list<int>}
 * @phpstan-type Piece array{int, int, list<int>}
 */
final readonly class TextComparer
{
    public const int MAX_BLOCKS = 2000;

    /** The longest stretch, a side, compared item by item. */
    public const int MAX_WORDS = 400;

    public const int MAX_DIFFERENCES = 20;

    public const int MAX_FACTS = 30;

    /** Pairs of items compared in one call: about 30 stretches of the longest kind, or a second. */
    private const int MAX_WORK = 5_000_000;

    /** How many new blocks ahead are looked through for the one an old block became. */
    private const int LOOK_AHEAD = 20;

    /** @param list<string> $ownHosts hosts of the old website, whose links are compared by path */
    public static function compare(string $old, string $new, array $ownHosts = []): TextComparison
    {
        $a = PlainBlocks::of($old);
        if ($a instanceof OldHtmlLimit) {
            return TextComparison::notRead($a);
        }
        $b = PlainBlocks::of($new);
        if ($b instanceof OldHtmlLimit) {
            return TextComparison::notRead($b);
        }
        $keys = new TextKeys;
        [$missing, $added] = self::facts($a, $b, $keys, $ownHosts);
        $words = static fn (PlainBlocks $text): int => array_sum(array_map(static fn (array $block): int => count($block['words']), $text->blocks));
        $tooLong = count($a->blocks) > self::MAX_BLOCKS || count($b->blocks) > self::MAX_BLOCKS;
        $found = $tooLong ? [] : self::differences($a->blocks, $b->blocks, $keys);

        return new TextComparison(
            ! $tooLong && $found === [] && $missing === [] && $added === [],
            $tooLong,
            $words($a),
            $words($b),
            array_slice($found, 0, self::MAX_DIFFERENCES),
            count($found) > self::MAX_DIFFERENCES,
            self::short($missing),
            self::short($added),
            max(count($missing), count($added)) > self::MAX_FACTS,
        );
    }

    /**
     * @param  list<string>  $ownHosts
     * @return array{list<string>, list<string>} missing from the new text, added in it
     */
    private static function facts(PlainBlocks $a, PlainBlocks $b, TextKeys $keys, array $ownHosts): array
    {
        $old = Facts::of($a, $keys, $ownHosts);
        $new = Facts::of($b, $keys, $ownHosts);
        $missing = array_values(array_diff_key($old, $new));
        $added = array_values(array_diff_key($new, $old));
        foreach (['players' => $a->players - $b->players, 'pictures' => $a->pictures - $b->pictures] as $what => $lost) {
            if ($lost > 0) {
                array_unshift($missing, $what.': '.$lost);
            } elseif ($lost < 0) {
                array_unshift($added, $what.': '.-$lost);
            }
        }

        return [$missing, $added];
    }

    /**
     * @param  list<string>  $facts
     * @return list<string>
     */
    private static function short(array $facts): array
    {
        return array_map(
            TextDifference::short(...),
            array_slice($facts, 0, self::MAX_FACTS),
        );
    }

    /**
     * @param  list<Block>  $blocks
     * @return list<int>
     */
    private static function keys(array $blocks, TextKeys $keys): array
    {
        return array_map(static fn (array $block): int => $keys->of(implode("\x1F", $block['words'])), $blocks);
    }

    /**
     * In the order of the texts: what stands only in the new one is at its place between the others. It
     * stops looking once there is one more than are listed.
     *
     * @param  list<Block>  $old
     * @param  list<Block>  $new
     * @return list<TextDifference>
     */
    private static function differences(array $old, array $new, TextKeys $keys): array
    {
        $work = self::MAX_WORK;
        $oldKeys = self::keys($old, $keys);
        $newKeys = self::keys($new, $keys);
        $same = self::align($oldKeys, $newKeys, $work);

        /** @var list<array{int, TextDifference}> $found each with its place: twice the one of an old block, odd between two */
        $found = [];
        foreach ($same as $i => $j) {
            if ($old[$i]['kind'] === PlainBlocks::HEADING && $new[$j]['kind'] !== PlainBlocks::HEADING) {
                $found[] = [2 * $i, self::difference(TextDifference::HEADING, $old[$i]['text'], $new[$j]['text'])];
            }
        }

        // a block has moved when it is left over once on both sides; of several alike nobody can say which
        $freeOld = array_diff_key($oldKeys, $same);
        $freeNew = array_diff_key($newKeys, array_flip($same));
        $timesOld = array_count_values($freeOld);
        $timesNew = array_count_values($freeNew);
        $newAt = array_flip($freeNew);
        $moved = [];
        foreach ($freeOld as $i => $text) {
            if ($timesOld[$text] === 1 && ($timesNew[$text] ?? 0) === 1) {
                $j = $newAt[$text];
                $moved[$i] = $j;
                $kind = $old[$i]['kind'] === PlainBlocks::HEADING && $new[$j]['kind'] !== PlainBlocks::HEADING
                    ? TextDifference::HEADING : TextDifference::MOVED;
                $found[] = [2 * $i, self::difference($kind, $old[$i]['text'], $new[$j]['text'])];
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
                    $right[$j] = $new[$j];
                }
            }
            $i = $nextI + 1;
            $j = $nextJ + 1;
            if ($left === [] && $right === []) {
                continue;
            }
            foreach (self::stretch(self::side($left, $keys), self::side($right, $keys), 2 * $nextI - 1, $work) as [$place, $difference]) {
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
     * Blocks as one run of words: `keys` stand for the words, `blockOf` says which block a word is in, `starts`
     * where each block starts (and, last, where the run ends), `places` where each block stands in its text.
     *
     * @param  array<int, Block>  $blocks
     * @return Side
     */
    private static function side(array $blocks, TextKeys $keys): array
    {
        $words = [];
        $blockOf = [];
        $starts = [0];
        $at = 0;
        foreach ($blocks as $block) {
            foreach ($block['words'] as $word) {
                $words[] = $word;
                $blockOf[] = $at;
            }
            $starts[] = count($words);
            $at++;
        }

        return [
            'words' => $words, 'keys' => array_map($keys->of(...), $words), 'blockOf' => $blockOf,
            'starts' => $starts, 'blocks' => array_values($blocks), 'places' => array_keys($blocks),
        ];
    }

    /**
     * The differences of one stretch of blocks with no equal block in it. It is one text on each side, so a
     * block split in two or two joined are no difference.
     *
     * @param  Side  $old
     * @param  Side  $new
     * @param  int  $before  the place of a difference that stands before every old block of the stretch
     * @return iterable<array{int, TextDifference}>
     */
    private static function stretch(array $old, array $new, int $before, int &$work): iterable
    {
        $same = self::align($old['keys'], $new['keys'], $work, $old, $new);
        $lost = self::lostHeadings($old, $new, $same);

        $place = $old['places'] === [] ? $before : 2 * $old['places'][0] - 1;
        $i = 0;
        $j = 0;
        foreach ($same + [count($old['words']) => count($new['words'])] as $nextI => $nextJ) {
            if ($nextI > $i || $nextJ > $j) {
                foreach (self::parts($old, $new, $i, $nextI, $j, $nextJ) as [$fromA, $toA, $fromB, $toB]) {
                    $at = match (true) {
                        $toA > $fromA => 2 * $old['places'][$old['blockOf'][$fromA]],
                        $fromA > 0 => 2 * $old['places'][$old['blockOf'][$fromA - 1]] + 1,
                        default => $place,
                    };
                    foreach ($lost as $block => $text) {
                        if (2 * $old['places'][$block] <= $at) {
                            unset($lost[$block]);
                            yield [$place = max($place, 2 * $old['places'][$block]), self::difference(TextDifference::HEADING, $text, '')];
                        }
                    }
                    $place = max($place, $at);
                    yield [$place, self::changed($old, $new, $fromA, $toA, $fromB, $toB)];
                }
            }
            $i = $nextI + 1;
            $j = $nextJ + 1;
        }
        foreach ($lost as $block => $text) {
            yield [max($place, 2 * $old['places'][$block]), self::difference(TextDifference::HEADING, $text, '')];
        }
    }

    /**
     * The old headings whose words are still there, most of them, but in no heading.
     *
     * @param  Side  $old
     * @param  Side  $new
     * @param  array<int, int>  $same
     * @return array<int, string> number of the block => its text
     */
    private static function lostHeadings(array $old, array $new, array $same): array
    {
        $lost = [];
        foreach ($old['blocks'] as $at => $block) {
            if ($block['kind'] !== PlainBlocks::HEADING) {
                continue;
            }
            $kept = 0;
            for ($word = $old['starts'][$at]; $word < $old['starts'][$at + 1]; $word++) {
                if (! isset($same[$word])) {
                    continue;
                }
                if ($new['blocks'][$new['blockOf'][$same[$word]]]['kind'] === PlainBlocks::HEADING) {
                    continue 2;
                }
                $kept++;
            }
            if ($kept * 2 >= count($block['words'])) {
                $lost[$at] = $block['text'];
            }
        }

        return $lost;
    }

    /**
     * One stretch of changed words, in two when it is the end or the start of a block next to blocks that are
     * whole on one side only: those were added or removed, not changed.
     *
     * @param  Side  $old
     * @param  Side  $new
     * @return list<array{int, int, int, int}> from and to in the old words, from and to in the new ones
     */
    private static function parts(array $old, array $new, int $fromA, int $toA, int $fromB, int $toB): array
    {
        $cutA = self::wholeFrom($old, $fromA, $toA);
        $cutB = self::wholeFrom($new, $fromB, $toB);
        if ($toA > $fromA && $toB > $fromB) {
            if ($cutA !== null && $cutB === null && ! self::isWhole($new, $fromB, $toB)) {
                [$cut, $wholeLast] = $cutA;

                return $wholeLast
                    ? [[$fromA, $cut, $fromB, $toB], [$cut, $toA, $toB, $toB]]
                    : [[$fromA, $cut, $fromB, $fromB], [$cut, $toA, $fromB, $toB]];
            }
            if ($cutB !== null && $cutA === null && ! self::isWhole($old, $fromA, $toA)) {
                [$cut, $wholeLast] = $cutB;

                return $wholeLast
                    ? [[$fromA, $toA, $fromB, $cut], [$toA, $toA, $cut, $toB]]
                    : [[$fromA, $fromA, $fromB, $cut], [$fromA, $toA, $cut, $toB]];
            }
        }

        return [[$fromA, $toA, $fromB, $toB]];
    }

    /**
     * Where a run of words turns from a part of a block into whole blocks (true) or back (false); null when
     * it does neither, or both.
     *
     * @param  Side  $side
     * @return array{int, bool}|null
     */
    private static function wholeFrom(array $side, int $from, int $to): ?array
    {
        if ($to <= $from) {
            return null;
        }
        [$first, $last] = [$side['blockOf'][$from], $side['blockOf'][$to - 1]];
        $startsWhole = $side['starts'][$first] === $from;
        if ($first === $last || $startsWhole === ($side['starts'][$last + 1] === $to)) {
            return null;
        }

        return $startsWhole ? [$side['starts'][$last], false] : [$side['starts'][$first + 1], true];
    }

    /** @param Side $side */
    private static function isWhole(array $side, int $from, int $to): bool
    {
        return $to > $from && $side['starts'][$side['blockOf'][$from]] === $from && $side['starts'][$side['blockOf'][$to - 1] + 1] === $to;
    }

    /**
     * @param  Side  $old
     * @param  Side  $new
     */
    private static function changed(array $old, array $new, int $fromA, int $toA, int $fromB, int $toB): TextDifference
    {
        $was = array_slice($old['words'], $fromA, $toA - $fromA);
        $now = array_slice($new['words'], $fromB, $toB - $fromB);
        $kind = match (true) {
            $was === [] => TextDifference::ADDED,
            $now === [] => TextDifference::REMOVED,
            self::isHeading($old, $fromA, $toA) && ! self::hasHeading($new, $fromB, $toB) => TextDifference::HEADING,
            mb_strtolower(implode(' ', $was)) === mb_strtolower(implode(' ', $now)) => TextDifference::LETTER_CASE,
            default => TextDifference::CHANGED,
        };

        return self::difference($kind, self::join($was), self::join($now));
    }

    /**
     * Whether the words are one whole heading.
     *
     * @param  Side  $side
     */
    private static function isHeading(array $side, int $from, int $to): bool
    {
        $block = $side['blockOf'][$from];

        return $side['blocks'][$block]['kind'] === PlainBlocks::HEADING && $block === $side['blockOf'][$to - 1] && self::isWhole($side, $from, $to);
    }

    /** @param Side $side */
    private static function hasHeading(array $side, int $from, int $to): bool
    {
        for ($block = $side['blockOf'][$from]; $block <= $side['blockOf'][$to - 1]; $block++) {
            if ($side['blocks'][$block]['kind'] === PlainBlocks::HEADING) {
                return true;
            }
        }

        return false;
    }

    /**
     * The items of $a and $b that stand for each other, in order in both. With the two sides given, a stretch
     * too long to compare and with nothing that stands once is cut at their blocks.
     *
     * @param  list<int>  $a
     * @param  list<int>  $b
     * @param  int  $work  the steps that may still be taken
     * @param  Side|null  $old
     * @param  Side|null  $new
     * @return array<int, int> place in $a => place in $b, ascending
     */
    private static function align(array $a, array $b, int &$work, ?array $old = null, ?array $new = null): array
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
            $short = $endI - $i <= self::MAX_WORDS && $endJ - $j <= self::MAX_WORDS;
            $steps = $short ? ($endI - $i) * ($endJ - $j) : $endI - $i + $endJ - $j;
            if ($steps > $work) {
                continue;
            }
            $work -= $steps;
            if ($short) {
                $pairs += self::exact(array_slice($a, $i, $endI - $i), array_slice($b, $j, $endJ - $j), $i, $j);

                continue;
            }
            $anchors = self::anchors($a, $b, $i, $endI, $j, $endJ);
            if ($anchors === []) {
                if ($old !== null && $new !== null) {
                    $cuts = self::cuts($old, $new, $i, $endI, $j, $endJ, $work);
                    // one stretch is the same one again
                    if (count($cuts) > 1) {
                        array_push($open, ...$cuts);
                    }
                }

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
     * A stretch cut where an old block and a new one share most of their words, so that an edit in every
     * paragraph is still shown paragraph by paragraph. As many blocks on both sides: each with the one in its
     * place, unless looking ahead finds more than one block more in common (one was added, another removed).
     *
     * @param  Side  $old
     * @param  Side  $new
     * @return list<array{int, int, int, int}> from and to in the old words, from and to in the new ones
     */
    private static function cuts(array $old, array $new, int $i, int $endI, int $j, int $endJ, int &$work): array
    {
        $was = self::pieces($old, $i, $endI);
        $now = self::pieces($new, $j, $endJ);
        [$pairs, $common] = self::pairsAhead($was, $now, $work);
        if (count($was) === count($now)) {
            [$inPlace, $commonInPlace] = self::pairsInPlace($was, $now, $work);
            if ($common <= $commonInPlace + 1.0) {
                $pairs = $inPlace;
            }
        }
        $cuts = [];
        foreach ($pairs as $at => $best) {
            [$from, $to] = $was[$at];
            [$start, $stop] = $now[$best];
            if ($from > $i || $start > $j) {
                $cuts[] = [$i, $from, $j, $start];
            }
            $cuts[] = [$from, $to, $start, $stop];
            [$i, $j] = [$to, $stop];
        }
        if ($endI > $i || $endJ > $j) {
            $cuts[] = [$i, $endI, $j, $endJ];
        }

        return $cuts;
    }

    /**
     * @param  list<Piece>  $was
     * @param  list<Piece>  $now
     * @return array{array<int, int>, float} the pairs, ascending, and what they have in common, in blocks
     */
    private static function pairsInPlace(array $was, array $now, int &$work): array
    {
        $pairs = [];
        $common = 0.0;
        foreach ($was as $at => [, , $words]) {
            $share = self::share($words, $now[$at][2], $work);
            if ($share > 0.5) {
                $pairs[$at] = $at;
                $common += $share;
            }
        }

        return [$pairs, $common];
    }

    /**
     * @param  list<Piece>  $was
     * @param  list<Piece>  $now
     * @return array{array<int, int>, float} the pairs, ascending, and what they have in common, in blocks
     */
    private static function pairsAhead(array $was, array $now, int &$work): array
    {
        $pairs = [];
        $common = 0.0;
        $next = 0;
        foreach ($was as $at => [, , $words]) {
            $best = null;
            $share = 0.5;
            for ($k = $next, $end = min(count($now), $next + self::LOOK_AHEAD); $k < $end && $share < 1.0; $k++) {
                $score = self::share($words, $now[$k][2], $work);
                if ($score > $share) {
                    [$best, $share] = [$k, $score];
                }
            }
            // not the one the next old block is closer to: then this block is the one that is gone
            if ($best === null || (isset($was[$at + 1]) && self::share($was[$at + 1][2], $now[$best][2], $work) > $share)) {
                continue;
            }
            $pairs[$at] = $best;
            $common += $share;
            $next = $best + 1;
        }

        return [$pairs, $common];
    }

    /**
     * The blocks, whole or in part, that a run of words is made of.
     *
     * @param  Side  $side
     * @return list<Piece> from, to, the keys of the words
     */
    private static function pieces(array $side, int $from, int $end): array
    {
        $pieces = [];
        while ($from < $end) {
            $to = min($end, $side['starts'][$side['blockOf'][$from] + 1]);
            $pieces[] = [$from, $to, array_slice($side['keys'], $from, $to - $from)];
            $from = $to;
        }

        return $pieces;
    }

    /**
     * How much two lists of words have in common, from 0 to 1.
     *
     * @param  list<int>  $a
     * @param  list<int>  $b
     */
    private static function share(array $a, array $b, int &$work): float
    {
        $total = count($a) + count($b);
        // counting a word takes about an eighth of the time of comparing a pair
        $steps = intdiv($total, 8) + 1;
        // too unlike in length to pass, without counting
        if (min(count($a), count($b)) * 4 <= $total || $steps > $work) {
            return 0.0;
        }
        $work -= $steps;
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
     * The longest common run of items of two short lists.
     *
     * @param  list<int>  $a
     * @param  list<int>  $b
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
     * @param  list<int>  $a
     * @param  list<int>  $b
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
        // enough words to fill what is listed and to tell that there are more; no space beside a Chinese or Japanese sign
        $text = implode(' ', array_slice($words, 0, TextDifference::MAX_LENGTH + 1));

        return (string) preg_replace('/(?<=['.ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\x{30FC}]) | (?=['.ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\x{30FC}])/u', '', $text);
    }

    private static function difference(string $kind, string $old, string $new): TextDifference
    {
        return new TextDifference($kind, TextDifference::short($old), TextDifference::short($new));
    }
}
