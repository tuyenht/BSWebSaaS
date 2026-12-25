<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\Support\TextKeys;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ScriptSigns;
use Normalizer;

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

    /** 1 half of the day, 2 hour, 3 minutes, 4 seconds, 5 half of the day after them; «Tỉ lệ 1:50» is no time. */
    private const string TIME = '/(?:(午[前後]|[上下]午) ?+|(?<![\d:.,\/])(?<!t[ỉỷ] lệ )(?<!t[ỉỷ] lệ: ))([01]?\d|2[0-4])(?::|h| giờ |[時时] ?|[点點] ?)([0-5]\d)'
        .'(?::([0-5]\d))?+(?: ?+([ap])\.?+m(?![\p{sc:Latin}\p{N}]))?+(?![\d:\p{sc:Latin}])/iu';

    /** An hour alone, with its half of the day: 1 half, 2 hour, 3 half past; or 4 hour, 5 half. */
    private const string HOUR = '/(午[前後]|[上下]午) ?+(\d|1[0-2])[時时点點](半)?+(?![間间\d])'
        .'|(?<![\d:.,\/\p{L}])(0?[1-9]|1[0-2]) ?+([ap])\.?+m(?![\p{sc:Latin}\p{N}])/iu';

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

    /** 1800 or 1900 and four or six digits; «1900-2000» are two years, «1700 1800 1900 2000» are sizes. */
    private const string SERVICE = '(?<!\d)(?<!\d[.,])(?<!(?<!1[89]00[ .\-])[1-9]\d00[ \-])1[89]00(?:[ .]?\d{4}|-(?!'.self::YEAR.'(?!\d))\d{4}|[ .\-]?\d{3}[ .\-]?\d{3}'
        .'|[ .\-]?\d{2}[ .\-]\d{2}[ .\-]\d{2}|[ .\-]?\d{4}[ .\-]\d{2})(?!\d|[.,]\d|[ \-](?!1[89]00)\d{4}(?!\d))';

    /** «7.5 KW 3» is not a code «KW 3». */
    private const string CODE = '/(?<![A-Za-z0-9À-ỹ])(?!(?<=\d )(?:KWH|KW|KVA|KV|KN|HP|HZ|KG|MM|CM|KM|VDC|VAC|VA|NM|GB|TB|MB|KB|V|W|A|M|N|K) )'
        .'(?:[A-Z]{2,10}+(?:[ \-\/][A-Z]{1,4}+)?+[ \-]?+[A-Z]?+|[A-Z])\d{1,8}+(?:[:.\-][A-Z0-9]{1,8}+){0,6}+(?![A-Za-z0-9])/u';

    private const string CURRENCY_CODES = 'USD|EUR|VND|VNĐ|JPY|CNY|RMB';

    /** Units read whatever their capitals: in the spelling as written if it is listed, else in the first one listed. */
    private const array UNITS = [
        'kWh', 'kW', 'kVA', 'MW', 'mW', 'HP', 'mAh', 'kHz', 'MHz', 'GHz', 'Hz', 'mm2', 'mm', 'cm2', 'cm3', 'cm', 'km2', 'km',
        'm2', 'm3', 'µm', 'inch', 'kg', 'mg', 'tấn', 'lít', 'ml', '°C', '°F', 'bar', 'MPa', 'mPa', 'kPa', 'Pa', 'psi', 'rpm', 'dB',
        'VDC', 'VAC', 'kV', 'kVAr', 'MVA', 'Wh', 'MWh', 'kN', 'kNm', 'kgf', 'mbar', 'kcal', 'KB', 'MB', 'Mb', 'GB', 'Gb', 'TB', 'Mbps', 'Gbps',
        'ppm', 'dpi', 'lux', 'cc', 'cfm', 'ft', 'lbs', 'pcs', 'tr',
        'năm', 'tháng', 'tuần', 'ngày', 'giờ', 'phút', 'giây', 'đồng', 'đ', 'VNĐ', 'VND', 'USD', 'EUR', 'JPY', 'CNY', 'RMB',
    ];

    /** Short units, only as written here: «5 a» is no unit, and «Nm» is not «nm». */
    private const string LETTER_UNITS = 'W|V|A|m|g|l|L|h|N|k|K|Nm|nm|VA|Ah|mA|mV|Ω|mΩ|kΩ|MΩ|µF|μF|nF|pF';

    /** Any other letters are a unit when they stand against the digits («6205-2RS»), but not the x of «100x 200». */
    private const string UNKNOWN_UNIT = '[A-Za-zΩµμ]{1,10}+(?![\p{sc:Latin}\p{N}Ωµμ])(?!(?<=[xX]) \d)';

    /**
     * Where a dash is a minus: at the start, after a space (but «10 -20» is a range) or a sign that opens or
     * joins, and after the few Chinese and Japanese words that no range and no code ends with.
     */
    private const string MINUS = '(?:(?<![^\s(\[|:=<>≤≥~～〜\/,;+、。「『【・])(?<!\d )|(?<=\A["\']|[\s(]["\'])|(?<=[温溫]度|[気气]温|氣溫|最低|最高|低至|[至到は]))-';

    /** Chinese and Japanese units, which may be followed by another sign. */
    private const string SIGN_UNITS = '円|元|年|月|日(?!本)|号|號|時間|時|小时|小時|时(?!间)|分鐘|分钟|分|秒|か月|ヶ月|カ月|ケ月|个月|個月|週間|周|天|歳|人|名|台|件|個|个|本|枚|回|度|階|层|倍|点'
        .'|公斤|千克|公里|厘米|毫米|平方米|千瓦|吨|噸|トン|米|キロ|グラム|メートル|センチ|ミリ|リットル|ボルト|ワット|坪';

    private const string SCALE = '(?i:triệu|tỷ|tỉ|nghìn|ngàn|million|billion)(?![\p{sc:Latin}\p{N}])|(?:[百万萬億亿兆]|千(?![克瓦米])){1,2}+';

    private const array DONG = ['đồng', 'đ', 'vnđ', 'vnd', '₫'];

    private const array CURRENCY = ['$' => 'USD', 'US$' => 'USD', '€' => 'EUR', '£' => 'GBP', '￥' => '¥'];

    /** The same unit in another sign. */
    private const array ONE_FORM = ['²' => '2', '³' => '3', '㎡' => 'm2', '℃' => '°C', '℉' => '°F', '％' => '%', 'μ' => 'µ'];

    /**
     * @param  TextKeys  $keys  the same for two texts whose facts are compared by key
     * @param  list<string>  $ownHosts  hosts of the old website: a link to one of them is its path alone
     * @return array<int, string> each fact once, under its key
     */
    public static function of(PlainBlocks $text, TextKeys $keys, array $ownHosts = []): array
    {
        $facts = [];
        // full-width letters and digits, as Japanese and Chinese texts have them, and units drawn as one sign (㎜)
        $rest = (string) preg_replace_callback(
            '/[\x{3300}-\x{33FF}]/u',
            static fn (array $sign): string => Cast::string(Normalizer::normalize($sign[0], Normalizer::FORM_KC)),
            mb_convert_kana($text->lines, 'as', 'UTF-8'),
        );

        $rest = self::take(self::EMAIL, $rest, $keys, $facts, static fn (array $m): string => 'email: '.strtolower($m[0]));
        $rest = self::take(self::DATE_YEAR_FIRST, $rest, $keys, $facts, static fn (array $m): ?string => self::date($m[4], $m[3], $m[1]));
        $rest = self::take(self::DATE, $rest, $keys, $facts, static fn (array $m): ?string => self::date($m[1], $m[3], $m[4]));
        $rest = self::take(self::DATE_IN_WORDS, $rest, $keys, $facts, static fn (array $m): ?string => ($m['y1'] ?? '') !== ''
            ? self::date($m['d1'] ?? '', $m['m1'] ?? '', $m['y1'])
            : self::date($m['d2'] ?? '', $m['m2'] ?? '', $m['y2'] ?? ''));
        $rest = self::take(self::MONTH, $rest, $keys, $facts, static fn (array $m): ?string => self::date('', $m[1].$m[2], $m[3]));
        $rest = self::take(self::TIME, $rest, $keys, $facts, static fn (array $m): string => self::time($m[2], $m[3], $m[4] ?? '', $m[1].($m[5] ?? '')));
        $rest = self::take(self::HOUR, $rest, $keys, $facts, static fn (array $m): string => self::time($m[2].($m[4] ?? ''), ($m[3] ?? '') === '' ? '00' : '30', '', $m[1].($m[5] ?? '')));
        $rest = self::take(self::PHONE, $rest, $keys, $facts, static fn (array $m): string => 'phone: '.self::phone($m[0]));
        $rest = self::take('/'.self::SERVICE.'(?! ?(?:'.self::units().'|vòng))/u', $rest, $keys, $facts, static fn (array $m): string => 'phone: '.self::phone($m[0]));
        $rest = self::take(self::CODE, $rest, $keys, $facts, static fn (array $m): ?string => preg_match('/\A(?:'.self::CURRENCY_CODES.')[ \-]?\d/u', $m[0]) === 1
            // a currency before an amount is not a code
            ? null
            : 'code: '.str_replace(' ', '', (string) preg_replace('/(?<=[A-Z])-(?=\d)/', '', $m[0])));
        self::take(self::numbers(), $rest, $keys, $facts, self::number(...));

        $seen = [];
        foreach ($text->links as $href) {
            // a link left open stands in every later block: each is read once
            $key = $keys->of($href);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $link = self::link(trim($href), $ownHosts);
            if ($link !== null) {
                $facts[$keys->of($link)] = $link;
            }
        }

        return $facts;
    }

    /**
     * Records the fact each match is and blanks it, so that the next pattern does not read it again; a match
     * that is none (null) stays.
     *
     * @param  array<int, string>  $facts
     * @param  callable(array<int|string, string>): ?string  $fact
     */
    private static function take(string $pattern, string $text, TextKeys $keys, array &$facts, callable $fact): string
    {
        return preg_replace_callback($pattern, static function (array $m) use ($keys, &$facts, $fact): string {
            $found = $fact($m);
            if ($found === null) {
                return $m[0];
            }
            $facts[$keys->of($found)] = $found;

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

    /** By the 24 hours of the day; $half says which half it is in («PM», «午後»), when the text does. */
    private static function time(string $hour, string $minutes, string $seconds, string $half): string
    {
        $at = (int) $hour;
        if ($at < 12 && in_array($half, ['p', 'P', '午後', '下午'], true)) {
            $at += 12;
        } elseif ($at === 12 && in_array($half, ['a', 'A', '午前', '上午'], true)) {
            $at = 0;
        }

        return 'time: '.$at.':'.$minutes.($seconds === '' ? '' : ':'.$seconds);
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
        // «100mmx200mm»: the x between two sizes belongs to neither
        return '(?:%|‰|₫|(?:(?i:'.implode('|', self::UNITS).')|m²|m³|㎡|cm²|cm³|mm²|km²|μm|℃|℉|°|'.self::LETTER_UNITS.')(?!(?!x\d)[\p{sc:Latin}\p{N}Ω])|'.self::SIGN_UNITS.')';
    }

    /**
     * 1 currency before, 2 minus or plus-minus, 3 digits, 4 scale, 5 unit, 6 a unit not known here, 7 what the
     * amount is counted by («đ/m2», «triệu/tháng»); after digits alone («15/QĐ») that is not read.
     */
    private static function numbers(): string
    {
        return '/(?:(US\$|[$€£¥￥₫]|(?<![\p{L}\p{N}])(?:'.self::CURRENCY_CODES.')) ?)?+((?:±|\+\/?-) ?+|'.self::MINUS.')?+'
            .'(\d{1,3}+(?:(?:\.\d{3}(?!\d))++|(?: \d{3}(?!\d)){1,4}+|(?:,\d{3}(?!\d)){2,}+)(?:[.,]\d++)?+|\d++(?:[.,]\d++)*+(?:[\/:]\d++(?:[.,]\d++)?+)*+)'
            .'(?: ?('.self::SCALE.'))?+(?: ?('.self::units().')|('.self::UNKNOWN_UNIT.'))?+'
            .'(?:(?(1)|(?(4)|(?(5)|(?(6)|(?!)))))\/(\p{sc:Latin}{1,10}+[23²³]?+|['.ScriptSigns::HAN.']))?+/u';
    }

    /** @param array<int|string, string> $m */
    private static function number(array $m): string
    {
        $scale = mb_strtolower($m[4] ?? '');
        $unit = self::unit(($m[5] ?? '').($m[6] ?? ''));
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

        $sign = in_array($m[2], ['', '-'], true) ? $m[2] : '±';

        return 'number: '.$sign.str_replace(' ', '.', $digits).$scale.$unit.(($m[7] ?? '') === '' ? '' : '/'.strtr(mb_strtolower($m[7]), self::ONE_FORM));
    }

    private static function unit(string $written): string
    {
        if ($written === '') {
            return '';
        }
        $written = strtr($written, self::ONE_FORM);
        $small = mb_strtolower($written);
        if (in_array($small, self::DONG, true)) {
            return '₫';
        }
        if (mb_strlen($written) === 1 || in_array($written, self::UNITS, true)) {
            return $written;
        }
        foreach (self::UNITS as $unit) {
            if (mb_strtolower($unit) === $small) {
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
