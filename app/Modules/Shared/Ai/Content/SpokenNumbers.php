<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use RuntimeException;

/** Finds the numbers written in Vietnamese and English words, and what they are worth. Pure and stateless. */
final class SpokenNumbers
{
    /** Vietnamese digits in words. */
    private const array VI_DIGITS = ['không' => 0, 'một' => 1, 'mốt' => 1, 'hai' => 2, 'ba' => 3, 'bốn' => 4, 'tư' => 4, 'năm' => 5, 'lăm' => 5, 'sáu' => 6, 'bảy' => 7, 'bẩy' => 7, 'tám' => 8, 'chín' => 9];

    private const array VI_SCALES = ['nghìn' => 1_000, 'ngàn' => 1_000, 'triệu' => 1_000_000, 'tỷ' => 1_000_000_000, 'tỉ' => 1_000_000_000];

    /** What follows «trăm» up to the next hundred («năm mươi», «linh năm», «mười hai»); a «năm» behind «mươi» is the year. */
    public const string BELOW_HUNDRED = '(?:(?:linh|lẻ)\s(?:một|hai|ba|bốn|tư|năm|sáu|bảy|bẩy|tám|chín)|(?:(?:hai|ba|bốn|năm|sáu|bảy|bẩy|tám|chín)\smươi|mười)(?:\s(?:một|mốt|hai|ba|bốn|tư|lăm|sáu|bảy|bẩy|tám|chín))?)(?![\p{L}\p{M}])';

    private const array EN_DIGITS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19,
        'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
    ];

    private const array EN_SCALES = ['thousand' => 1_000, 'million' => 1_000_000, 'billion' => 1_000_000_000];

    /** The numbers that name a month in words, the longer first; «giêng» and «chạp» are the first and the last. */
    private const array MONTHS = ['mười một' => 11, 'mười hai' => 12, 'mười' => 10, 'giêng' => 1, 'chạp' => 12, 'một' => 1, 'hai' => 2, 'ba' => 3, 'tư' => 4, 'năm' => 5, 'sáu' => 6, 'bảy' => 7, 'bẩy' => 7, 'tám' => 8, 'chín' => 9];

    /** Those that name a quarter, in words or as «quý III». */
    private const array QUARTERS = ['iii' => 3, 'ii' => 2, 'iv' => 4, 'i' => 1, 'một' => 1, 'hai' => 2, 'ba' => 3, 'tư' => 4, 'bốn' => 4];

    /** What stands between the days of «thứ hai, tư và sáu», and what may follow one that has no «thứ» of its own. */
    public const string DAYS_BETWEEN = '\s*(?:[,&\-–—]|(?:đến|tới|và|hoặc|hay)(?![\p{L}\p{M}]))\s*';

    public const string DAYS_END = '(?=\s*(?:\z|[\r\n;!?)&\-–—\x01]|[.,:](?!\d)|(?:đến|tới|và|hoặc|hay|hằng|hàng|mỗi|trong|từ|lúc)(?![\p{L}\p{M}])))';

    /** The day before a month: «ngày 5», «mồng một», «ngày hai mươi mốt». */
    public const string DAY_OF_MONTH = '(?<![\p{L}\d])(?:ngày|mùng|mồng)\s+(?:\d{1,2}\s+|(?:(?:một|mốt|hai|ba|bốn|tư|năm|lăm|sáu|bảy|bẩy|tám|chín|mười|mươi)\s+){1,3})';

    /** Half of what was said last more, as «rưỡi» is. */
    private const string EN_HALF = '\s+and\s+a\s+half(?![\p{L}\p{M}])';

    /**
     * Every run of number words in a text, with its place in bytes; `years` when the word «năm» behind it is
     * the year. A run may hold no number («hàng trăm»): value() tells. What stands behind «thứ», «tháng» and
     * «quý» is passed over, unless $named: names() was asked for the days, months and quarters before.
     *
     * @return list<array{words: list<string>, start: int, end: int, years: bool}>
     *
     * @throws RuntimeException when the text cannot be read
     */
    public static function in(string $text, bool $named = false): array
    {
        $vi = implode('|', [...array_keys(self::VI_DIGITS), 'mười', 'mươi', 'chục', 'trăm', 'linh', 'lẻ', 'rưỡi', ...array_keys(self::VI_SCALES)]);
        $large = implode('|', ['hundred', ...array_keys(self::EN_SCALES)]);
        $en = implode('|', [...array_keys(self::EN_DIGITS), $large]);
        // «thứ ba», «tháng hai» name a day and a month; the «trăm» of «phần trăm» is the unit's
        $runs = '/(?<![\p{L}\d])'.($named ? '' : '(?<!thứ )(?<!tháng )(?<!quý )').'(?<!phần )(?:(?:'.$vi.')(?![\p{L}\p{M}])(?:\s+(?:'.$vi.')(?![\p{L}\p{M}]))*+|(?:(?:half\s+)?an?\s+(?=(?:'.$large.')(?![\p{L}\p{M}])))?(?:'.$en.')(?![\p{L}\p{M}])(?:'.self::EN_HALF.'|(?:\s+and\s+|[\s\-]+)(?:'.$en.')(?![\p{L}\p{M}]))*+)/iu';
        if (preg_match_all($runs, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException(preg_last_error_msg());
        }
        $found = [];
        foreach ($matches[0] as [$run, $start]) {
            preg_match_all('/[\p{L}\p{M}]+/u', $run, $tokens, PREG_OFFSET_CAPTURE);
            $words = array_map(static fn (array $token): array => [mb_strtolower($token[0]), $start + $token[1], strlen($token[0])], $tokens[0]);
            foreach (self::segments($words) as [$segment, $years]) {
                $last = $segment[count($segment) - 1];
                $found[] = ['words' => array_column($segment, 0), 'start' => $segment[0][1], 'end' => $last[1] + $last[2], 'years' => $years];
            }
        }

        return $found;
    }

    /**
     * The number of every day of the week, month and quarter named in Vietnamese words («thứ bảy», «thứ hai,
     * tư, sáu», «tháng mười một», «quý II»), with the place of its words in bytes. «lần thứ hai» is read as
     * one. No name: a word that begins something else («mỗi tháng hai lần», «cả tháng tư vấn», «thứ ba mẹ
     * cần»), «mọi thứ» and its like, a length of time («ba tháng một kỳ») and time passing («theo tháng năm»).
     *
     * @return list<array{int, int, int}> start, end, number
     *
     * @throws RuntimeException when the text cannot be read
     */
    public static function names(string $text): array
    {
        $not = static fn (string $words): string => '(?!\s+(?:'.$words.')(?![\p{L}\p{M}]))';
        $words = static fn (array $of): string => '(?>'.strtr(implode('|', array_keys($of)), [
            'ba|' => 'ba(?!'.PostFigures::NO_THREE.')|',
            'tư' => 'tư'.$not('vấn|nhân|duy|liệu|cách|pháp'),
            'năm' => 'năm'.$not('nay|ngoái|sinh|trôi|qua|(?:19|20)\d{2}'),
        ]).')(?![\p{L}\p{M}])'.$not('mươi|chục|trăm|linh|lẻ|rưỡi|phần|lần|bên(?!\s(?:em|mình|tôi|anh|chúng))|người|'.implode('|', array_keys(self::VI_SCALES)));
        $day = $words(array_diff_key(self::MONTHS, ['giêng' => 0, 'chạp' => 0, 'một' => 0]));
        $month = $words(self::MONTHS);
        $number = '\d\s|rưỡi\s|mười\s|mươi\s|'.implode('\s|', array_keys(self::VI_DIGITS)).'\s';
        $once = '(?<!mỗi\s|hàng\s|hằng\s|vài\s|mấy\s|nhiều\s|'.$number.')(?<![\p{L}\d])';
        $patterns = [
            [self::MONTHS, '/(?<!mọi\s|những\s|đủ\s|nhiều\s|trăm\s|một\s)(?<![\p{L}\d])thứ\s+(?:'.$day.'|\d(?!\d))(?:'.self::DAYS_BETWEEN.'(?:'.$day.'|\d(?!\d))'.self::DAYS_END.')*/iu', '/(?<![\p{L}\p{M}])'.$day.'/iu'],
            // behind a number it is the month of a day where a date says so, or where nothing else follows
            [self::MONTHS, '/(?:'.self::DAY_OF_MONTH.'|'.$once.'(?!(?<=ngày\s|ngày,\s|những\s|bao\s|theo\s|cùng\s|với\s)tháng\s+năm))tháng\s+\K'.$month.'|(?<='.$number.')tháng\s+\K'.$month.self::DAYS_END.'/iu', null],
            [self::QUARTERS, '/'.$once.'quý\s+\K'.$words(self::QUARTERS).'/iu', null],
        ];
        $names = [];
        foreach ($patterns as [$values, $pattern, $each]) {
            foreach (self::matches($pattern, $text) as [$found, $start]) {
                foreach ($each === null ? [[$found, 0]] : self::matches($each, $found) as [$word, $at]) {
                    $names[$start + $at] = [$start + $at, $start + $at + strlen($word), $values[mb_strtolower((string) preg_replace('/\s+/u', ' ', $word))]];
                }
            }
        }
        ksort($names);

        return array_values($names);
    }

    /**
     * @return list<array{string, int}>
     *
     * @throws RuntimeException when the pattern gives up on the text
     */
    private static function matches(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        return $matches[0];
    }

    /**
     * The value of number words, null when they hold no digit («trăm», «triệu» alone); «triệu rưỡi» is one
     * and a half. A scale behind a smaller one multiplies all before it («năm nghìn hai trăm tỷ»). A last digit
     * with no «linh» counts the tenths of what stands before it («ba triệu tư», «trăm hai nghìn»).
     *
     * @param  list<string>  $words
     */
    public static function value(array $words): ?float
    {
        $total = 0.0;
        $group = 0.0;
        $digit = null;
        $last = 1;
        $said = false;
        foreach ($words as $i => $word) {
            $scale = self::VI_SCALES[$word] ?? self::EN_SCALES[$word] ?? null;
            if ($scale !== null) {
                $of = $group + ($digit ?? 0);
                $total = $total > 0 && $total < $scale ? ($total + $of) * $scale : $total + ($of > 0 ? $of : 1.0) * $scale;
                $group = 0.0;
                $digit = null;
                $last = $scale;
            } elseif ($word === 'trăm' || $word === 'hundred') {
                $group = $word === 'trăm' ? $group + ($digit ?? 1) * 100 : max(1.0, $group + ($digit ?? 0)) * 100;
                $digit = null;
                $last = 100;
            } elseif ($word === 'mươi' || $word === 'chục') {
                $group += ($digit ?? 1) * 10;
                $digit = null;
                $last = $word === 'chục' ? 10 : $last;
            } elseif ($word === 'mười') {
                $group += 10;
                $said = true;
            } elseif ($word === 'rưỡi' || $word === 'half') {
                // «hai trăm rưỡi nghìn»: the fifty is multiplied too
                $group += $last <= 100 ? $last / 2 : 0;
                $total += $last > 100 ? $last / 2 : 0;
                $said = $said || $last > 1 || $word === 'half';
            } elseif ($word === 'a' || $word === 'an') {
                // the «a» of "and a half" and "half a million" is no one
                $digit = $i === 0 ? 1 : $digit;
                $said = true;
            } elseif (isset(self::VI_DIGITS[$word])) {
                $scales = array_keys(self::VI_SCALES);
                $before = $words[$i - 1] ?? null;
                $next = $words[$i + 1] ?? null;
                $tenths = $before === 'trăm' ? $next === null || in_array($next, $scales, true) : $next === null && in_array($before, $scales, true);
                $digit = self::VI_DIGITS[$word] * ($tenths ? intdiv($last, 10) : 1);
                $said = true;
            } elseif (isset(self::EN_DIGITS[$word])) {
                $digit = ($digit ?? 0) >= 20 && self::EN_DIGITS[$word] < 10 ? $digit + self::EN_DIGITS[$word] : self::EN_DIGITS[$word];
                $said = true;
            }
        }

        return $said ? $total + $group + ($digit ?? 0) : null;
    }

    /**
     * A run of number words cut where «năm» means a year: after a number («hai mươi năm», five in that place
     * is «lăm») but «linh», unless a word that multiplies follows («hai trăm năm mươi»). A «năm» before another number
     * («mỗi năm hai lần») is a year too, and stands for nothing here. The «một» of «hai triệu một bộ» is a
     * number of its own.
     *
     * @param  list<array{string, int, int}>  $words
     * @return list<array{non-empty-list<array{string, int, int}>, bool}>
     */
    private static function segments(array $words): array
    {
        $multiplies = ['mươi', 'chục', 'trăm', ...array_keys(self::VI_SCALES)];
        $segments = [];
        $segment = [];
        foreach ($words as $i => $word) {
            $next = $words[$i + 1][0] ?? null;
            if ($word[0] === 'năm' && ! in_array($next, $multiplies, true) && ! in_array($words[$i - 1][0] ?? null, ['linh', 'lẻ'], true) && ($segment !== [] || $next !== null)) {
                if ($segment !== []) {
                    $segments[] = [$segment, true];
                }
                $segment = [];
                // «năm năm»: the first is the number, the second the year
                if ($segments === [] && $next === 'năm') {
                    $segment = [$word];
                }

                continue;
            }
            if ($word[0] === 'một' && $next === null && in_array($words[$i - 1][0] ?? null, ['rưỡi', ...array_diff($multiplies, ['mươi'])], true) && $segment !== []) {
                $segments[] = [$segment, false];
                $segment = [];
            }
            $segment[] = $word;
        }
        if ($segment !== []) {
            $segments[] = [$segment, false];
        }

        return $segments;
    }
}
