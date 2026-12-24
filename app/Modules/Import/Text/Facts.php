<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\SourceAddress;

/**
 * The things in a text that must not be lost or made up: dates and times, numbers with their unit, phone
 * numbers, e-mail addresses, codes such as «ISO 9001», and where its links lead. Each is one line
 * (`phone: 0901234567`), in one spelling, so that «0901.234.567» and «0901 234 567» are the same fact.
 *
 * What looks like two of them is read in this order: e-mail, date, time, phone, code, number.
 */
final readonly class Facts
{
    private const string EMAIL = '/(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]{1,64}+@[A-Za-z0-9\-]{1,63}+(?:\.[A-Za-z0-9\-]{1,63}+)++/';

    private const string YEAR = '(?:1[5-9]|2[01])\d\d';

    /** After a date and a dash too («01.02.2024-05.02.2024»). */
    private const string DATE = '/(?:(?<![\d.\/\-])|(?<=\d{4}-))(\d{1,2})([\/.\-])(\d{1,2})\2('.self::YEAR.')(?!\d|[.\/]\d)/';

    private const string DATE_YEAR_FIRST = '/(?<![\d.\/\-])('.self::YEAR.')([\/.\-])(\d{1,2})\2(\d{1,2})(?!\d|[.\/\-]\d)/';

    private const string DATE_IN_WORDS = '/(?<!\d)(?:(?<d1>\d{1,2}) tháng (?<m1>\d{1,2}),? năm (?<y1>'.self::YEAR.')'
        .'|(?<y2>'.self::YEAR.')年 ?(?<m2>\d{1,2})月(?: ?(?<d2>\d{1,2}) ?[日号號])?+)(?!\d)/iu';

    private const string MONTH = '/(?<![\d.,\/\-])(?:(\d{1,2})\/|(?<=tháng )(\d{1,2}),? năm )('.self::YEAR.')(?![\d\/])/iu';

    private const string TIME = '/(?<![\d:.,\/])([01]?\d|2[0-4])(?::|[hH]| giờ |時 ?|[点點] ?)([0-5]\d)(?::([0-5]\d))?+(?![\d:\p{Latin}])/u';

    /** At most one separator, with or without a bracket, between two digits of a phone number. */
    private const string BETWEEN = '(?:[ .\-]?\(|\)[ .\-]?|[ .\-])?';

    /**
     * A number with its country, or one that starts with 0, no longer than it can be: 11 digits after 02 (a
     * Vietnamese landline), three or four digits and eight more (Japan, China), otherwise 10.
     */
    private const string PHONE = '/(?:\+\(?84\)?'.self::BETWEEN.'(?:\(?0\)?'.self::BETWEEN.')?(?:2(?:'.self::BETWEEN.'\d){9}|[1-9](?:'.self::BETWEEN.'\d){8})(?!\d)'
        .'|\+\(?81\)?'.self::BETWEEN.'(?:\(?0\)?'.self::BETWEEN.')?(?:[5789]0(?:'.self::BETWEEN.'\d){8}|[1-9](?:'.self::BETWEEN.'\d){8})(?!\d)'
        .'|\+\(?\d(?:'.self::BETWEEN.'\d){7,14}(?!\d|\/\d)'
        .'|(?<!\d)(?<!\d[.,])\(?(?:02(?:'.self::BETWEEN.'\d){9}|0\d{2,3}\)?[ \-]?\d{4}[ \-]?\d{4}|0\d(?:'.self::BETWEEN.'\d){8})(?!\d))/u';

    /** 1800 or 1900 and four or six digits; «1900-2000» are two years. */
    private const string SERVICE = '(?<!\d)(?<!\d[.,])1[89]00(?:[ .]?\d{4}|-(?!'.self::YEAR.'(?!\d))\d{4}|[ .\-]?\d{3}[ .\-]?\d{3}'
        .'|[ .\-]?\d{2}[ .\-]\d{2}[ .\-]\d{2}|[ .\-]?\d{4}[ .\-]\d{2})(?!\d|[.,]\d)';

    /** «7.5 KW 3» is not a code «KW 3». */
    private const string CODE = '/(?<![A-Za-z0-9À-ỹ])(?!(?<=\d )(?:KWH|KW|KVA|HP|HZ|KG|MM|CM|KM|V|W|A|M) )'
        .'(?:[A-Z]{2,10}+(?:[ \-\/][A-Z]{1,4}+)?+[ \-]?+[A-Z]?+|[A-Z])\d{1,8}+(?:[:.\-][A-Z0-9]{1,8}+){0,6}+(?![A-Za-z0-9])/u';

    private const string CURRENCY_CODES = 'USD|EUR|VND|VNĐ|JPY|CNY|RMB';

    /** Units read whatever their capitals, in the spelling they are listed with. */
    private const array UNITS = [
        'kWh', 'kW', 'kVA', 'MW', 'mW', 'HP', 'mAh', 'kHz', 'MHz', 'GHz', 'Hz', 'mm2', 'mm', 'cm2', 'cm3', 'cm', 'km2', 'km',
        'm2', 'm3', 'µm', 'inch', 'kg', 'mg', 'tấn', 'lít', 'ml', '°C', '°F', 'bar', 'MPa', 'kPa', 'Pa', 'psi', 'rpm', 'dB',
        'năm', 'tháng', 'tuần', 'ngày', 'giờ', 'phút', 'giây', 'đồng', 'đ', 'VNĐ', 'VND', 'USD', 'EUR', 'JPY', 'CNY', 'RMB',
    ];

    /** Units of one letter, only as written here: «5 a» is no unit. */
    private const string LETTER_UNITS = 'W|V|A|m|g|l|L|h';

    /** Chinese and Japanese units, which may be followed by another sign. */
    private const string SIGN_UNITS = '円|元|年|月|日(?!本)|号|號|時間|小时|小時|分鐘|分钟|分|秒|か月|ヶ月|カ月|ケ月|个月|個月|週間|周|天|歳|人|名|台|件|個|个|本|枚|回|度|階|层|倍|点'
        .'|公斤|千克|公里|厘米|毫米|平方米|千瓦|吨|噸|トン|米|キロ|グラム|メートル|センチ|ミリ|リットル|ボルト|ワット|坪';

    private const string SCALE = '(?i:triệu|tỷ|tỉ|nghìn|ngàn|million|billion)(?![\p{Latin}\p{N}])|(?:[百万萬億亿兆]|千(?![克瓦米])){1,2}+';

    private const array DONG = ['đồng', 'đ', 'vnđ', 'vnd', '₫'];

    private const array CURRENCY = ['$' => 'USD', 'US$' => 'USD', '€' => 'EUR', '£' => 'GBP', '￥' => '¥'];

    /** The same unit in another sign. */
    private const array ONE_FORM = ['²' => '2', '³' => '3', '㎡' => 'm2', '℃' => '°C', '％' => '%', 'μ' => 'µ'];

    /**
     * @param  list<string>  $ownHosts  hosts of the old website: a link to one of them is its path alone
     * @return list<string> each fact once
     */
    public static function of(PlainBlocks $text, array $ownHosts = []): array
    {
        $facts = [];
        // full-width letters and digits, as Japanese and Chinese texts have them
        $rest = mb_convert_kana($text->lines, 'as', 'UTF-8');

        $rest = self::take(self::EMAIL, $rest, $facts, static fn (array $m): string => 'email: '.strtolower($m[0]));
        $rest = self::take(self::DATE_YEAR_FIRST, $rest, $facts, static fn (array $m): ?string => self::date($m[4], $m[3], $m[1]));
        $rest = self::take(self::DATE, $rest, $facts, static fn (array $m): ?string => self::date($m[1], $m[3], $m[4]));
        $rest = self::take(self::DATE_IN_WORDS, $rest, $facts, static fn (array $m): ?string => ($m['y1'] ?? '') !== ''
            ? self::date($m['d1'] ?? '', $m['m1'] ?? '', $m['y1'])
            : self::date($m['d2'] ?? '', $m['m2'] ?? '', $m['y2'] ?? ''));
        $rest = self::take(self::MONTH, $rest, $facts, static fn (array $m): ?string => self::date('', $m[1].$m[2], $m[3]));
        $rest = self::take(self::TIME, $rest, $facts, static fn (array $m): string => 'time: '.(int) $m[1].':'.$m[2].(isset($m[3]) ? ':'.$m[3] : ''));
        $rest = self::take(self::PHONE, $rest, $facts, static fn (array $m): string => 'phone: '.self::phone($m[0]));
        $rest = self::take('/'.self::SERVICE.'(?! ?(?:'.self::units().'))/u', $rest, $facts, static fn (array $m): string => 'phone: '.self::phone($m[0]));
        $rest = self::take(self::CODE, $rest, $facts, static fn (array $m): ?string => preg_match('/\A(?:'.self::CURRENCY_CODES.')[ \-]?\d/u', $m[0]) === 1
            // a currency before an amount is not a code
            ? null
            : 'code: '.str_replace(' ', '', (string) preg_replace('/(?<=[A-Z])-(?=\d)/', '', $m[0])));
        self::take(self::numbers(), $rest, $facts, self::number(...));

        foreach ($text->links as $href) {
            $link = self::link(trim($href), $ownHosts);
            if ($link !== null) {
                $facts[$link] = true;
            }
        }

        return array_keys($facts);
    }

    /**
     * Records the fact each match is and blanks it, so that the next pattern does not read it again; a match
     * that is none (null) stays.
     *
     * @param  array<string, true>  $facts
     * @param  callable(array<int|string, string>): ?string  $fact
     */
    private static function take(string $pattern, string $text, array &$facts, callable $fact): string
    {
        return preg_replace_callback($pattern, static function (array $m) use (&$facts, $fact): string {
            $found = $fact($m);
            if ($found === null) {
                return $m[0];
            }
            $facts[$found] = true;

            return ' | ';
        }, $text) ?? $text;
    }

    /** Null when there is no such day; the day is empty when only a month is named. */
    private static function date(string $day, string $month, string $year): ?string
    {
        [$d, $m] = [(int) $day, (int) $month];
        if ($m > 12 && $d <= 12) {
            [$d, $m] = [$m, $d];
        }
        if ($m < 1 || $m > 12 || $d > 31 || ($day !== '' && $d < 1)) {
            return null;
        }

        return 'date: '.($day === '' ? '' : $d.'/').$m.'/'.$year;
    }

    /** The digits of a phone number, one with the country code of Vietnam as it is dialled there. */
    private static function phone(string $written): string
    {
        $digits = (string) preg_replace('/\D++/', '', $written);
        if (! str_contains($written, '+')) {
            return $digits;
        }

        return match (substr($digits, 0, 2)) {
            '84' => '0'.ltrim(substr($digits, 2), '0'),
            // a 0 dialled only inside the country
            '81' => '+81'.ltrim(substr($digits, 2), '0'),
            default => '+'.$digits,
        };
    }

    private static function units(): string
    {
        return '(?:%|‰|₫|(?:(?i:'.implode('|', self::UNITS).')|m²|m³|㎡|cm²|cm³|mm²|km²|μm|℃|'.self::LETTER_UNITS.')(?![\p{Latin}\p{N}])|'.self::SIGN_UNITS.')';
    }

    /** 1 currency before, 2 minus, 3 digits, 4 scale, 5 unit, 6 what the unit is counted by («đ/m2»). */
    private static function numbers(): string
    {
        return '/(?:(US\$|[$€£¥￥₫]|(?<![\p{L}\p{N}])(?:'.self::CURRENCY_CODES.')) ?)?+((?<![^\s(\[|])(?<!\d )-)?+'
            .'(\d{1,3}+(?:(?:\.\d{3}(?!\d))++|(?: \d{3}(?!\d)){1,4}+|(?:,\d{3}(?!\d)){2,}+)(?:[.,]\d++)?+|\d++(?:[.,]\d++)*+(?:[\/:]\d++(?:[.,]\d++)?+)*+)'
            .'(?: ?('.self::SCALE.'))?+(?: ?('.self::units().')(?:\/(\p{Latin}{1,10}+[23²³]?+|\p{Han}))?+)?+/u';
    }

    /** @param array<int|string, string> $m */
    private static function number(array $m): string
    {
        $scale = mb_strtolower($m[4] ?? '');
        $unit = self::unit($m[5] ?? '');
        if ($unit === '' && ($m[1] ?? '') !== '') {
            $unit = self::unit(self::CURRENCY[$m[1]] ?? $m[1]);
        }
        $digits = $m[3];
        // separators of thousands: certain with two of them, or in an amount of dong
        if (preg_match('/\A\d{1,3}(?:([. ,])\d{3}(?:\1\d{3})++|[. ]\d{3}(?=\z|,))/', $digits, $whole) === 1
            && (($whole[1] ?? '') !== '' || ($unit === '₫' && $scale === ''))) {
            $digits = str_replace(['.', ' ', ','], '', $whole[0]).substr($digits, strlen($whole[0]));
        }
        // «5 triệu» is said for «5 triệu đồng»
        if ($unit === '₫' && in_array($scale, ['triệu', 'tỷ', 'tỉ', 'nghìn', 'ngàn'], true)) {
            $unit = '';
        }

        return 'number: '.$m[2].str_replace(' ', '.', $digits).$scale.$unit.(($m[6] ?? '') === '' ? '' : '/'.strtr(mb_strtolower($m[6]), self::ONE_FORM));
    }

    private static function unit(string $written): string
    {
        $written = strtr($written, self::ONE_FORM);
        $small = mb_strtolower($written);
        if (in_array($small, self::DONG, true)) {
            return '₫';
        }
        if (in_array($written, self::UNITS, true)) {
            return $written;
        }
        foreach (self::UNITS as $unit) {
            if (mb_strlen($written) > 1 && mb_strtolower($unit) === $small) {
                return $unit;
            }
        }

        return $written;
    }

    /** @param list<string> $ownHosts */
    private static function link(string $href, array $ownHosts): ?string
    {
        if ($href === '' || str_starts_with($href, '#') || stripos($href, 'javascript:') === 0) {
            return null;
        }
        if (stripos($href, 'tel:') === 0) {
            $number = OldHtml::composed(mb_scrub(rawurldecode(substr($href, 4)), 'UTF-8'));

            return 'phone: '.(preg_match('/\A\s*+\+?[\d .()\-]++\z/', $number) === 1 ? self::phone($number) : trim($number));
        }
        if (stripos($href, 'mailto:') === 0) {
            return 'email: '.strtolower(OldHtml::composed(mb_scrub(rawurldecode(explode('?', substr($href, 7))[0]), 'UTF-8')));
        }
        $target = SourceAddress::pathOn($href, $ownHosts);
        if ($target === null && preg_match('~\A(?:https?:)?//(?:www\.)?([^/?#]*+)~i', $href, $m) === 1) {
            $target = mb_strtolower($m[1]).substr($href, strlen($m[0]));
        }
        $target ??= $href;
        $cut = strcspn($target, '?#');
        $path = rtrim(self::decoded(substr($target, 0, $cut)), '/');

        return 'link: '.($path === '' ? '/' : $path).self::decoded(substr($target, $cut));
    }

    /** An address with its letters typed; what means something else once decoded (`%2F` is not «/») stays. */
    private static function decoded(string $part): string
    {
        $typed = (string) preg_replace_callback('/%([0-9A-Fa-f]{2})/', static function (array $m): string {
            $byte = (string) hex2bin($m[1]);

            return str_contains('/?#%', $byte) ? strtoupper($m[0]) : $byte;
        }, $part);

        return OldHtml::composed(mb_scrub($typed, 'UTF-8'));
    }
}
