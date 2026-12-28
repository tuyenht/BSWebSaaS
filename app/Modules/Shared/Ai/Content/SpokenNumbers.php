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

    /** What only names a day, a rank, a month or a quarter; Sunday has no number. */
    private const array NAMING = ['giêng' => 1, 'chạp' => 12, 'nhất' => 1, 'nhì' => 2, 'i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4, 'chủ nhật' => 0, 'chúa nhật' => 0, 'cn' => 0];

    /**
     * The number behind «thứ», «tháng» or «quý», when it does not say how much or how often («tháng hai mươi
     * triệu», «tháng hai lần»): of a month or quarter in words, of a day or rank in words, and in digits.
     */
    public const string MONTH = '(?:(?:mười\s+một|mười\s+hai|mười|giêng|chạp|một|hai|ba|bốn|tư|năm|sáu|bảy|bẩy|tám|chín|i{1,3}|iv)'.self::ENDS.')';

    public const string DAY = '(?:(?:'.self::BELOW_HUNDRED.'|nhất|nhì)'.self::ENDS.'|'.self::MONTH.')';

    public const string DIGITS = '\d{1,2}(?![\d%]|[.,]\d)';

    private const string ENDS = '(?![\p{L}\p{M}]|\s+(?:mươi|chục|trăm|rưỡi|nghìn|ngàn|triệu|tỷ|tỉ|lần(?!\s+(?:đầu|thứ))|(?:linh|lẻ|phần)\s+(?:trăm|mười|một|hai|ba|bốn|tư|năm|sáu|bảy|bẩy|tám|chín))(?![\p{L}\p{M}]))';

    /** What stands between the days of «thứ hai, tư và sáu», and what follows one that is surely such a day. */
    public const string DAYS_BETWEEN = '\s*(?:[,&\-–—\/\~〜]|(?:đến|tới|và|hoặc|hay)(?![\p{L}\p{M}]))\s*';

    /** The same between days of a month, where a slash has the month behind it. */
    private const string DATES_BETWEEN = '(?!\s*\/)'.self::DAYS_BETWEEN;

    public const string DAYS_END = '(?=\s*(?:\z|[\r\n;!?)&\-–—\/\~〜\x01]|[.,:](?!\d)|(?:đến|tới|và|hoặc|hay|hằng|hàng|mỗi|trong|từ|lúc)(?![\p{L}\p{M}])))';

    /** The numbers of a name in words, where they count nothing: «đủ thứ hai năm nay», «mỗi tháng hai bên họp» and «thứ bảy, ba người thợ» may. */
    public const string SPOKEN = '/(?<![\p{L}\p{M}\d])(?:(?<!đủ\s)thứ\s+\K'.self::DAY.'(?:'.self::DAYS_BETWEEN.self::DAY.self::DAYS_END.')*|(?<!mỗi\s|hàng\s|hằng\s)(?:tháng|quý)\s+\K'.self::MONTH.'(?:'.self::DAYS_BETWEEN.self::MONTH.self::DAYS_END.')*|(?:mùng|mồng)\s+\K'.self::DAY.'(?:'.self::DATES_BETWEEN.self::DAY.self::DAYS_END.')*|(?<!mỗi\s|một\s|hàng\s|hằng\s)ngày\s+\K(?!một'.self::DAYS_END.')'.self::DAY.self::DAYS_END.'(?:'.self::DATES_BETWEEN.self::DAY.self::DAYS_END.')*)/iu';

    /** The days of the week and the months in English, with a capital: "may" is no month. */
    public const string EN_NAME = '(?-i:(?=[A-Z]))(?i:(Sun|Mon|Tues|Wednes|Thurs|Fri|Satur)days?|(January|February|March|April|May|June|July|August|September|October|November|December))(?![\p{L}\p{M}])';

    /** One day of «Mon-Fri» or «Mon, Tue and Wed»; alone, three letters are no day. */
    public const string EN_SHORT = '(?-i:Sun|Mon|Tues?|Wed|Thu(?:rs?)?|Fri|Sat|SUN|MON|TUE|WED|THU|FRI|SAT)';

    private const array EN_DAYS = ['Sun' => 0, 'Mon' => 2, 'Tues' => 3, 'Wednes' => 4, 'Thurs' => 5, 'Fri' => 6, 'Satur' => 7];

    /** Half of what was said last more, as «rưỡi» is. */
    private const string EN_HALF = '\s+and\s+a\s+half(?![\p{L}\p{M}])';

    /**
     * Every run of number words in a text, with its place in bytes; `years` when the word «năm» behind it is
     * the year. A run may hold no number («hàng trăm»): value() tells. What stands behind «thứ», «tháng» and
     * «quý» is passed over, unless $named: SPOKEN was taken out of the text before.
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
        $runs = '/'.($named ? '' : '(?<!thứ )(?<!tháng )(?<!quý )').'(?<![\p{L}\d])(?<!phần )(?:(?:'.$vi.')(?![\p{L}\p{M}])(?:\s+(?:'.$vi.')(?![\p{L}\p{M}]))*+|(?:(?:half\s+)?an?\s+(?=(?:'.$large.')(?![\p{L}\p{M}])))?(?:'.$en.')(?![\p{L}\p{M}])(?:'.self::EN_HALF.'|(?:\s+and\s+|[\s\-]+)(?:'.$en.')(?![\p{L}\p{M}]))*+)/iu';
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
     * Every place where a text may name a day of the week or a rank («thứ ba»), a day of the month («mùng ba»), a
     * month or a quarter, in words or digits, alone or in a list («thứ hai, tư, sáu»). Which of them it is, or whether it is one at all
     * («mọi thứ hai bên cần»), is not judged: names() is for telling a person.
     *
     * @return list<array{name: string, words: string, digits: bool, number: bool}> «month 9», the words with its whole list, and whether they hold its number in words
     */
    public static function names(string $text): array
    {
        $sunday = '(?:(?:chủ|chúa)\s+nhật|(?-i:CN))(?![\p{L}\p{M}\d])';
        $list = static fn (string $number, string $between): string => $number.'(?:'.$between.$number.')*';
        $names = [];
        // «ngày một đông» and «những ngày năm mới» name no day
        $date = '(?:mùng|mồng|ngày(?!\s+(?:một\s+(?!tháng|hằng|hàng|đến|tới|và|âm|dương)|năm\s+(?:mới|học|nay|hết|cũ|\d))\p{L}?))';
        foreach (['day' => ['thứ', self::DAY], 'date' => [$date, self::DAY], 'month' => ['tháng', self::MONTH], 'quarter' => ['quý', self::MONTH]] as $kind => [$head, $words]) {
            $or = $kind === 'day' ? '|'.$sunday : '';
            // unsupported() lists the whole of a text that a pattern gives up on
            preg_match_all('/(?<![\p{L}\p{M}\d])(?:'.$head.'\s+(?:'.$list($words, $kind === 'date' ? self::DATES_BETWEEN : self::DAYS_BETWEEN).'|'.$list(self::DIGITS, $kind === 'day' ? self::DAYS_BETWEEN : self::DATES_BETWEEN).')'.$or.')/iu', $text, $runs);
            foreach ($runs[0] as $run) {
                preg_match_all('/(?<![\p{L}\p{M}\d])(?:'.$words.'|'.self::DIGITS.$or.')/iu', $run, $numbers);
                foreach ($numbers[0] as $number) {
                    $names[] = ['name' => $kind.' '.self::number($number), 'words' => $run, 'digits' => ctype_digit($number), 'number' => $kind !== 'month' && ! ctype_digit($number)];
                }
            }
        }
        preg_match_all('/(?<![\p{L}\p{M}])'.self::EN_NAME.'/u', $text, $runs, PREG_SET_ORDER);
        foreach ($runs as $run) {
            $month = strpos('JanFebMarAprMayJunJulAugSepOctNovDec', ucfirst(strtolower(substr($run[2] ?? '-', 0, 3))));
            $name = $month === false ? 'day '.(self::EN_DAYS[ucfirst(strtolower($run[1] ?? ''))] ?? 0) : 'month '.(intdiv($month, 3) + 1);
            $names[] = ['name' => $name, 'words' => $run[0], 'digits' => false, 'number' => false];
        }
        $short = self::EN_SHORT.'(?![\p{L}\p{M}])';
        preg_match_all('/(?<![\p{L}\p{M}])(?:'.$short.'|'.self::EN_NAME.')(?:\s*(?:,(?:\s*(?:and|AND)\s)?|[\-–—&\/]|(?:to|TO|and|AND|through|THROUGH)\s)\s*'.$short.')+/u', $text, $lists);
        preg_match_all('/(?<![\p{L}\p{M}])'.$short.'/u', implode("\n", $lists[0]), $runs);
        foreach ($runs[0] as $run) {
            $day = 0;
            foreach (self::EN_DAYS as $head => $number) {
                $day = str_starts_with($head, ucfirst(strtolower($run))) ? $number : $day;
            }
            $names[] = ['name' => 'day '.$day, 'words' => $run, 'digits' => false, 'number' => false];
        }
        preg_match_all('/(?<![\p{L}\p{M}])rằm(?![\p{L}\p{M}])/iu', $text, $runs);
        foreach ($runs[0] as $run) {
            $names[] = ['name' => 'date 15', 'words' => $run, 'digits' => false, 'number' => false];
        }

        return $names;
    }

    /** The number of a day, month or quarter in words or digits: «9», «chín», «giêng», «IV». */
    public static function number(string $words): int
    {
        $words = mb_strtolower((string) preg_replace('/\s+/u', ' ', $words));

        return ctype_digit($words) ? (int) $words : (self::NAMING[$words] ?? (int) self::value(explode(' ', $words)));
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
