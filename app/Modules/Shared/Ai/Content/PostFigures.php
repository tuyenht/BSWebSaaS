<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Support\Cast;
use IntlChar;
use Normalizer;

/**
 * Finds what a written text says that a person has to read again: a figure the customer's own texts do not
 * hold, and every certificate or standard. In doubt it marks: a mark costs a glance, an unmarked invention
 * the reader's trust. Deterministic, no AI. Pure and stateless.
 *
 * A certificate or standard is never passed over. One that the material names nowhere is Invented. One that
 * it names is ToCheck: whether the customer has it, wants it or lost it is for a person to say, not for the
 * words around it. A claim with no name («đạt chứng nhận») is ToCheck when the material speaks of any
 * certificate. Only names on the lists below are known.
 *
 * What else is a figure: a price, a percentage, a fraction («1/3», «½», «hai phần ba»), a number with a unit
 * (time and «lần» included), a date, a time of day, a phone number, an e-mail address or website name, a
 * product code (SUS304), any other number in digits; in Vietnamese and English a number in words too, with a
 * unit, percentage or currency behind it or above COUNT_MAX.
 *
 * What is not: a whole number up to COUNT_MAX right before a counting word («3 bước», 3つ), the number of a
 * step or part where a heading has it («Bước 2: …», "Step 2 is" at the start of a line), an item's number at
 * the start of a line, a small number in words with no unit («ba cách») and a few names (B2B, 3D, CO2).
 *
 * How it is compared: by value, however it is written: «1.500.000 đồng» and «1,5 triệu» are one price, «8h»
 * and «8:00» one time of day. A number with a unit needs the same unit in the material, or a bare number of a
 * price list («Giá: 500.000»); a percentage needs a percentage; a number with no unit only its value. A date
 * is one value, the day before the month; a whole date vouches for its own day and month, month or year. No
 * unit is converted («24 tháng», «2 năm»).
 *
 * Not read: Japanese, Chinese and Korean numerals, numbers in words of other languages, «nửa», «gấp đôi»,
 * «vạn», "dozen", «hàng trăm», a month by its name alone, a website name whose
 * ending is also a file's (.ai). The 2 of «3 triệu 2» is read as a figure of its own.
 * Not told apart: «ngày 3/5» and «3/5 khách hàng», the year 2024 and «2024 khách hàng», «8h» as a time or a
 * length of time, a figure the material denies («không giảm 30%»).
 *
 * @phpstan-type Figure array{kind: FigureKind, start: int, length: int, parts: list<array{string, string}>, pattern: string|null, counted: bool, also: list<array{string, string}>}
 * @phpstan-type Known array{values: array<array-key, array<string, true>>, words: string, certified: bool}
 */
final class PostFigures
{
    /** The largest number that a counting word makes a mere count. */
    public const int COUNT_MAX = 20;

    /** The most characters of a figure's words. */
    private const int WORDS_MAX = 60;

    /** What a text is read without: digits of other scripts, full-width letters and signs, squared units («㎡»), the letters of formulas, odd spaces. */
    private const string ODD = '/[\p{Nd}\p{Zs}\x{2011}\x{2044}\x{2103}\x{2109}\x{3300}-\x{33FF}\x{FF01}-\x{FF5E}\x{FFE0}-\x{FFE6}\x{FE6A}\x{066A}\x{1D400}-\x{1D7FF}]/u';

    /** Those of them that Unicode gives no plain form. */
    private const array PLAIN = ["\u{2044}" => '/', "\u{2011}" => '-', "\u{066A}" => '%'];

    /** Stands where blanked() took a figure out. */
    private const string BLANK = '…';

    /** Thousands and up, by how they are written after a number. */
    private const array SCALES = [
        'k' => 1_000, 'nghìn' => 1_000, 'ngàn' => 1_000, 'thousand' => 1_000, '千' => 1_000, '万' => 10_000,
        'triệu' => 1_000_000, 'tr' => 1_000_000, 'million' => 1_000_000, '億' => 100_000_000, '亿' => 100_000_000,
        'tỷ' => 1_000_000_000, 'tỉ' => 1_000_000_000, 'billion' => 1_000_000_000,
    ];

    /** What a number is multiplied by before its scale: «3 trăm nghìn», "3 hundred". */
    private const array TENS = ['trăm' => 100, 'hundred' => 100, 'chục' => 10];

    /** Half of what was said last more: «1 triệu rưỡi», «2 năm rưỡi». */
    private const string HALF = '\s+rưỡi(?![\p{L}\p{M}])';

    /** Units by the name they are compared under; `%` and the currencies stand here too. Upper-case letters alone are held to their case (CASED). */
    private const array UNITS = [
        '%' => ['%', 'phần trăm', 'percent', 'per cent', 'パーセント'],
        '‰' => ['‰', 'phần nghìn', 'phần ngàn'],
        'vnd' => ['đồng', 'đ', '₫', 'vnd', 'vnđ'],
        'usd' => ['$', 'us$', 'usd', 'đô la', 'đô', 'dollars', 'dollar', 'ドル', '美元'],
        'eur' => ['€', 'eur', 'euros', 'euro', 'ユーロ', '欧元'],
        'gbp' => ['£', 'gbp', 'pounds'],
        'jpy' => ['¥', 'yên', 'yen', 'jpy', '円', '日元'],
        'cny' => ['nhân dân tệ', 'tệ', 'cny', 'rmb', '元'],
        'second' => ['giây', 'seconds', 'second', 's', '秒'],
        'minute' => ['phút', 'minutes', 'minute', 'mins', 'min', '分钟', '分'],
        'hour' => ['giờ đồng hồ', 'giờ', 'tiếng', 'h', 'hours', 'hour', 'hrs', '時間', '小时'],
        'day' => ['ngày', 'days', 'day', '日間', '日', '天'],
        'week' => ['tuần', 'weeks', 'week', '週間', '周'],
        'month' => ['tháng', 'months', 'month', 'ヶ月', 'か月', 'カ月', 'ヵ月', '个月', '月'],
        'quarter' => ['quý', 'quarters', 'quarter'],
        'year' => ['năm', 'years', 'year', '年'],
        'age' => ['tuổi', '歳', '岁'],
        'decade' => ['thập kỷ', 'thập niên', 'decades', 'decade'],
        'time' => ['lần', 'times', '回', '次', '倍'],
        'micron' => ['µm', 'μm', 'micron', 'microns', 'micromet'],
        'mm' => ['mm', 'milimet', 'milimét', 'millimeters', 'millimetres', 'ミリ'],
        'cm' => ['cm', 'xentimet', 'centimeters', 'centimetres', 'センチ'],
        'dm' => ['dm'],
        'm' => ['mét', 'm', 'meters', 'metres', 'meter', 'metre', 'メートル', '米'],
        'km' => ['km', 'kilomet', 'kilometers', 'kilometres', 'cây số', 'キロ'],
        'inch' => ['inches', 'inch', '″'],
        'foot' => ['ft', 'feet', 'foot'],
        'm2' => ['m²', 'm2', 'mét vuông', 'sqm', 'square meters', 'square metres', '平方米', '平米'],
        'ha' => ['ha', 'hecta', 'héc-ta', 'hectares', 'hectare'],
        'm3' => ['m³', 'm3', 'mét khối', 'khối', 'cubic meters', 'cubic metres', '立方米'],
        'l' => ['lít', 'l', 'liters', 'litres', 'liter', 'litre', 'リットル', '升'],
        'ml' => ['ml', 'mililit', 'cc', '毫升'],
        'mg' => ['mg', 'miligam', '毫克'],
        'g' => ['gram', 'gam', 'grams', 'g', 'グラム', '克'],
        'kg' => ['kg', 'kilogram', 'kilograms', 'kilôgam', 'ký', 'kí', 'cân', '公斤', '千克'],
        'quintal' => ['tạ'],
        'tonne' => ['tấn', 'tons', 'ton', 'tonnes', 'tonne', 'トン', '吨'],
        'w' => ['W', 'watts', 'watt'],
        'kw' => ['kw'],
        'mw' => ['mw'],
        'kwh' => ['kwh'],
        'hp' => ['hp', 'mã lực'],
        'v' => ['V', 'volts', 'volt', 'vôn'],
        'kv' => ['kv'],
        'a' => ['A', 'amps', 'ampe'],
        'mah' => ['mah'],
        'hz' => ['hz'],
        'khz' => ['khz'],
        'mhz' => ['mhz'],
        'ghz' => ['ghz'],
        'btu' => ['btu'],
        'db' => ['db'],
        'degree' => ['°c', '℃', 'độ c', 'độ', '°', 'degrees', '度'],
        'fahrenheit' => ['°f'],
        'bar' => ['bar'],
        'psi' => ['psi'],
        'pa' => ['pa'],
        'kpa' => ['kpa'],
        'mpa' => ['mpa'],
        'rpm' => ['rpm', 'vòng/phút'],
        'ppm' => ['ppm'],
        'mb' => ['mb'],
        'gb' => ['gb'],
        'tb' => ['tb'],
        'mbps' => ['mbps'],
    ];

    private const array CURRENCIES = ['vnd', 'usd', 'eur', 'gbp', 'jpy', 'cny'];

    /** Units that are one only in this case: "3 a day" holds no ampere. */
    private const array CASED = ['W', 'V', 'A'];

    /** What makes a small number a count, by Vietnamese, English, then Japanese and Chinese. */
    private const string COUNTED = '(?:\s?(?:bước|cách|mục|lý do|lí do|điều|câu|dấu hiệu|loại|nhóm|phần(?!\s(?:mềm|quà))|ý|mẹo|sai lầm|lỗi|tiêu chí|yếu tố|giai đoạn|khâu|nguyên tắc|lưu ý|việc|dạng|kiểu|phương án|lựa chọn|trường hợp|tình huống|nội dung|vấn đề|nguyên nhân|lợi ích|bài học|công nghệ|hình thức|quy tắc|khía cạnh|đặc điểm|gợi ý|thông số|thói quen)(?![\p{L}\p{M}])'
        .'|[\s\-](?:(?:simple|easy|common|key|main|basic|important|quick|practical|good|big|small|clear|different|most)\s){0,2}(?:steps?|ways?|reasons?|things?|questions?|signs?|types?|kinds?|groups?|parts?|tips?|mistakes?|criteria|factors?|stages?|phases?|principles?|options?|cases?|problems?|causes?|benefits?|lessons?|rules?|points?|ideas?|sections?|features?|habits?)(?![\p{L}])'
        .'|\s?(?:つ|個の|ステップ|種類|項目|个|种|步|点|项|条))';

    /** The words that number a step or a part of a text; those of ORDINAL count nothing else. */
    private const string NUMBERED = '(?:bước|mục|phần|cách|mẹo|ý|câu|điều|lý do|lí do|giai đoạn|bài|chương|khâu|step|part|phase|stage|tip|section|chapter|option|method|reason)';

    private const string ORDINAL = '(?:bước|mục|giai đoạn|chương|khâu|step|phase|stage|section|chapter|part)';

    /** A number up to COUNT_MAX, as a step or part has it. */
    private const string PLACE = '(?:0?[1-9]|1\d|20)(?!\d)';

    /** What follows the number of a heading: a mark that is no part of a longer number or range, or the end of the line. */
    private const string PLACE_ENDS = '(?=\s*$|\s?[:;?!)(»”]|[.,](?!\d)|\s?[\-–—](?!\s?\d))';

    /** What makes a number larger, right after it. */
    private const string SCALED = '(?:\s?(?:k|nghìn|ngàn|triệu|tr|tỷ|tỉ|trăm|chục|hundred|thousand|million|billion)(?![\p{L}\p{M}\d])|\s?[千万億亿])';

    private const string NUMBER = '(?:\d{1,3}(?:[., ]\d{3})+(?!\d)(?:[.,]\d+)?|\d+(?:[.,]\d+)*)';

    private const string STANDARD = '/(?<![\p{Latin}\d])(?:(?:TCVN|QCVN|QCĐP|TCXDVN|TCXD|TCCS|ISO|IEC|IATF|EN|DIN|JIS|ASTM|ASME|AISI|SAE|ANSI|API|NFPA|GOST|IEEE)[\s\/\-]*){1,4}(?:[A-Z]{1,2}[\s\-]?)?\d+(?:[.:\/\-]\d+)*(?:\/B[A-ZĐ]{1,8})?(?![\p{Latin}\d])/u';

    /** Certificates by name; those that are a word of their own in another case ("reach us") are held to their case. */
    private const string CERTIFICATE = '/(?<![\p{Latin}\d])(?:(?-i:CE|UL|REACH|SOC(?:\s?[123])?)|HACCP|c?GMP|FDA|RoHS|ROHS|VietGAP|VIETGAP|Global\s?G\.?A\.?P|GLOBALGAP|OCOP|FSSC(?:\s?22000)?|BRCGS|BRC|BSCI|SMETA|Sedex|SEDEX|FSC|PEFC|OEKO-?TEX|Oeko-?Tex|GOTS|GRS|Halal|HALAL|Kosher|KOSHER|LEED|SGS|TÜV|Energy Star|CO\/CQ|PCI[\s\-]DSS|ISO|IATF)(?![\p{Latin}\d])/u';

    private const array CASED_NAMES = ['CE', 'UL', 'REACH', 'SOC'];

    /** Any word of a certificate, whichever it is, with the words that claim it. */
    private const string CERTIFIED = '/(?<![\p{L}])(?:(?:được|đã|đạt|có|sở hữu)\s+)?(?:cấp\s+)?(?:giấy\s+)?(?:chứng nhận|chứng chỉ)(?![\p{L}])|(?<![\p{L}])(?:(?:is|are|been|fully)\s+)?certif(?:ied|y|ies|icates?|ications?)(?![\p{L}])|認証|认证|認證/iu';

    private const string EMAIL = '/(?<![\p{L}\d._%+\-])[\p{L}\d._%+\-]+@[\p{L}\d\-]+(?:\.[\p{L}\d\-]+)+/u';

    /** A website's name. The endings after the first few are read in small letters only: «CN.SG» is none. One more short ending belongs to it («.com.ng»). */
    private const string DOMAIN = '/'.PostText::LABELS.'(?:com|vn|net|org|info|biz|io|co|edu|gov|shop|store|online|site|asia|app|dev|jp|cn|uk|eu|xyz|top|(?-i:me|ly|ru|gl|tv|cc|gg|gd|ee|be|to|at|it|id|im|la|ws|page|link|click|live|website|blog|news|tech|cloud|digital|agency|group|company|email|mobi|name|pro|space|fun|club|vip|win|world|today|media|studio|design|kr|tw|hk|sg|my|th|ph|kh|us|ca|au|nz|de|fr|es|nl|ch|se|dk|fi|pl|cz|br|ua|su|tk|ml|cf|gq|pw|st))(?:\.(?-i:[a-z]{2,3})(?![\p{L}\d\-]))?(?![\p{L}\d\-])/iu';

    private const string YEAR = '((?:19|20)\d{2})(?!\d)';

    /** English months, read in the case they are written in: "may" is no month. */
    private const string MONTH = '((?-i:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sept?(?:ember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?))(?![\p{L}])\.?';

    /**
     * Ways to write a date, the longer ones first, by what their groups hold in turn: a day, a month (`n`
     * its English name), a quarter, a year (`s` the mark between them).
     */
    private const array DATES = [
        ['dmy', '~(?<![\d/.\-])(\d{1,2})[/.\-](\d{1,2})[/.\-]'.self::YEAR.'~u'],
        ['ymd', '~(?<!\d)((?:19|20)\d{2})[/\-](\d{1,2})[/\-](\d{1,2})(?!\d)~u'],
        ['dmy', '~(?<![\p{L}\d])(?:ngày\s+)?(\d{1,2})\s+tháng\s+(\d{1,2})(?:\s+năm\s+|\s*[/,]\s*)'.self::YEAR.'~iu'],
        ['dsmy', '~(?<![\d/.\-])(0?[1-9]|[12]\d|3[01])([/.\-])(0?[1-9]|1[0-2])\2(\d{2})(?![/.\-]?\d)~u'],
        ['msdy', '~(?<![\d/.\-])(0?[1-9]|1[0-2])(/)(1[3-9]|2\d|3[01])/(\d{2})(?![/.\-]?\d)~u'],
        ['dmy', '~(?<![\p{L}\d])(?:ngày\s+)?(\d{1,2})\s+tháng\s+(\d{1,2})\s+năm\s+(\d{2})(?!\d)~iu'],
        ['my', '~(?<![\p{L}])tháng\s+(\d{1,2})(?:\s+năm\s+|\s*/\s*)'.self::YEAR.'~iu'],
        ['qy', '~(?<![\p{L}])quý\s+(\d)(?:\s+năm\s+|\s*/\s*)'.self::YEAR.'~iu'],
        ['my', '~(?<![\d/])(0?[1-9]|1[0-2])/'.self::YEAR.'~u'],
        ['dm', '~(?<![\p{L}])ngày\s+(\d{1,2})(?:\s+tháng\s+|/)(\d{1,2})(?![\d/])~iu'],
        ['y', '~(?<![\p{L}])năm\s+'.self::YEAR.'~iu'],
        ['ymd', '~((?:19|20)\d{2})年(\d{1,2})月(\d{1,2})日~u'],
        ['ym', '~((?:19|20)\d{2})年(\d{1,2})月~u'],
        ['y', '~((?:19|20)\d{2})年~u'],
        ['md', '~(?<!\d)(\d{1,2})月(\d{1,2})日~u'],
        ['m', '~(?<!\d)([1-9]|1[0-2])月(?![间間])~u'],
        ['ndy', '~(?<![\p{L}])'.self::MONTH.'\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+'.self::YEAR.'~u'],
        ['dny', '~(?<!\d)(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?'.self::MONTH.',?\s+'.self::YEAR.'~u'],
        ['ny', '~(?<![\p{L}])'.self::MONTH.',?\s+'.self::YEAR.'~u'],
        ['nd', '~(?<![\p{L}])'.self::MONTH.'\s+(\d{1,2})(?:st|nd|rd|th)?(?![\p{L}\d%]|[.,]\d)~u'],
        ['dn', '~(?<![\d.,])(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?'.self::MONTH.'~u'],
    ];

    /** «3/4» or «15/3»: a fraction or a day and month, one value either way. */
    private const string PAIR = '~(?<![\p{L}\d/]|\d[.,])(0?[1-9]|[12]\d|3[01])/(0?[1-9]|1[0-2])(?![\d/]|[.,]\d)~u';

    /** A share in words, by its two numbers; «phần trăm» is a percentage and no share. */
    private const string SHARE = '/(?<![\p{L}])(?:(một|hai|ba|bốn|năm|sáu|bảy|tám|chín)\s+phần\s+(hai|ba|bốn|tư|năm|sáu|bảy|tám|chín|mười)(?![\p{L}\p{M}])|(one|two|three|four|five|six|seven|eight|nine|an?(?=\s\p{L}+\sof(?![\p{L}])))[\s\-](half|third|quarter|fourth|fifth|sixth|eighth|tenth)s?(?![\p{L}]))/iu';

    private const array SHARES = ['half' => 2, 'third' => 3, 'quarter' => 4, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'eighth' => 8, 'tenth' => 10, 'mười' => 10, 'a' => 1, 'an' => 1];

    /** A phone number: 0 or an international prefix with 8 digits or more, or a 1800/1900 line. */
    private const string PHONE = '/(?<![\d.,])(?:\+\d{1,3}|\(?0)[\s.\-]?\d(?:[\s.\-()]{0,2}\d){7,10}(?!\d)|(?<!\d)1[89]00[\s.\-]?(?!(?:19|20)\d{2}(?!\d))\d(?:[\s.\-]?\d){3,5}(?!\d)/u';

    private const string CLOCK = '/(?<![\d:.,])([01]?\d|2[0-4])(?:\s?h\s?|:|\s?giờ\s)([0-5]\d)(?![\d:]|\s?(?:phút|giây))/iu';

    private const string CODE = '/(?<![\p{L}\d])(?!(?:US|USD|EUR|VND)\d|(?:[mck]?m|dm)[23](?![\p{L}\d]))[A-Za-z]{1,8}-?\d+[A-Za-z]{0,3}(?![\p{L}])/u';

    /** Names that hold a digit and state no figure. */
    private const string NAMES = '/(?<![\p{L}\d])(?:B2B|B2C|C2C|D2C|O2O|2D|3D|4D|5S|4G|5G|4K|8K|4P|7P|5W1H|CO2|SO2|NO2|H2O|H2|O2|N2|A3|A4|A5|MP3|MP4|(?<!\d\s)(?:[mck]?m|dm)[23])(?![\p{L}\d])/u';

    /** A number a list or table shows alone: it vouches for any unit. */
    private const string ALONE = '';

    /** Hours written «8h» or «8 giờ»: a length of time, or the time of day 8:00. */
    private const string HOURS = 'h';

    /** A number bound to a word that is no unit («4 người»): it vouches for its value only. */
    private const string BOUND = '~';

    /**
     * What a person has to read again in $texts, whose own material is $material: each once per text, in the
     * order they stand.
     *
     * @param  list<string>  $texts
     * @return list<PostFigure>
     */
    public static function unsupported(string $material, array $texts): array
    {
        $known = self::known($material);
        $found = [];
        foreach ($texts as $place => $text) {
            $text = self::composed($text);
            $seen = [];
            foreach (self::figures($text) as $figure) {
                $why = $figure['counted'] ? null : self::doubt($figure, $known);
                $words = $why === null ? '' : trim(mb_substr(mb_substr($text, $figure['start'], $figure['length']), 0, self::WORDS_MAX));
                if ($why !== null && ! isset($seen[$words])) {
                    $seen[$words] = true;
                    $found[] = new PostFigure($figure['kind'], $words, $place, $why);
                }
            }
        }

        return $found;
    }

    /**
     * $text with every figure, count and number word blanked that $written holds: what is left of a text the
     * customer changed is the customer's own. An address with a path stays: an answer has none but the customer's.
     */
    public static function blanked(string $text, string $written): string
    {
        $text = self::composed($text);
        $known = self::known($written);
        $kept = '';
        $from = 0;
        foreach (self::figures($text) as $figure) {
            $end = $figure['start'] + $figure['length'];
            if (self::doubt($figure, $known) === FigureDoubt::Invented || ($figure['kind'] === FigureKind::Contact && preg_match('~\A[/?#:][\p{L}\d]~u', mb_substr($text, $end, 2)) === 1)) {
                continue;
            }
            $kept .= mb_substr($text, $from, $figure['start'] - $from).self::BLANK;
            $from = $end;
        }

        return $kept.mb_substr($text, $from);
    }

    /**
     * What a material holds: its values, each with the units it stands with, its words, and whether it speaks
     * of any certificate.
     *
     * @return Known
     */
    private static function known(string $material): array
    {
        $material = self::composed($material);
        $values = [];
        foreach (self::figures($material) as $figure) {
            foreach ([...$figure['parts'], ...$figure['also']] as [$value, $unit]) {
                $values[$value][$unit] = true;
            }
        }
        $words = self::read($material)[0];

        return ['values' => $values, 'words' => $words, 'certified' => preg_match(self::CERTIFIED, $words) === 1 || preg_match(self::CERTIFICATE.'i', $words) === 1];
    }

    /**
     * Why a figure is to be read again beside what is known, null when that holds it.
     *
     * @param  Figure  $figure
     * @param  Known  $known
     */
    private static function doubt(array $figure, array $known): ?FigureDoubt
    {
        $held = match ($figure['pattern']) {
            null => self::holds($figure['parts'], $known['values']),
            self::CERTIFIED => $known['certified'],
            default => preg_match($figure['pattern'], $known['words']) === 1,
        };

        return match (true) {
            ! $held => FigureDoubt::Invented,
            $figure['kind'] === FigureKind::Certificate, $figure['kind'] === FigureKind::Standard => FigureDoubt::ToCheck,
            default => null,
        };
    }

    /**
     * @param  list<array{string, string}>  $parts
     * @param  array<array-key, array<string, true>>  $index  Known's values
     */
    private static function holds(array $parts, array $index): bool
    {
        foreach ($parts as [$value, $unit]) {
            $units = $index[$value] ?? [];
            $known = match (true) {
                $unit === '%', $unit === '‰' => isset($units[$unit]),
                $unit === self::ALONE, $unit === self::BOUND => $units !== [],
                $unit === self::HOURS => isset($units[self::HOURS]) || isset($units['hour']) || isset($units[self::ALONE]),
                default => isset($units[$unit]) || isset($units[self::ALONE]),
            };
            if (! $known) {
                return false;
            }
        }

        return true;
    }

    /** A text in whole letters: one pasted from a Mac may hold its accents apart from them. */
    private static function composed(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /**
     * A text without its ODD characters, and for each byte of it the character of the text it stands for: a
     * plain form may be longer («㎡», m2).
     *
     * @return array{string, list<int>}
     */
    private static function read(string $text): array
    {
        $plain = '';
        $places = [];
        foreach (mb_str_split($text) as $i => $char) {
            if (strlen($char) > 1 && preg_match(self::ODD, $char) === 1) {
                $digit = IntlChar::charDigitValue($char);
                $char = self::PLAIN[$char] ?? ($digit >= 0 ? (string) $digit : Cast::string(Normalizer::normalize($char, Normalizer::FORM_KC)));
            }
            $plain .= $char;
            for ($byte = strlen($char); $byte > 0; $byte--) {
                $places[] = $i;
            }
        }

        return [$plain, $places];
    }

    /**
     * Every figure of a text, in order: what it is, where (in characters), its values with their units,
     * or the pattern that finds the same name in the material. Each kind takes its part of the text away
     * from the ones after it, so a phone number is never read as an amount.
     *
     * @return list<Figure>
     */
    private static function figures(string $text): array
    {
        [$text, $places] = self::read($text);
        $left = $text;
        $found = [];
        $add = static function (FigureKind $kind, int $offset, string $words, array $parts, ?string $pattern = null, bool $counted = false, array $also = []) use (&$found, $places): void {
            /**
             * @var list<array{string, string}> $parts
             * @var list<array{string, string}> $also
             */
            $start = $places[$offset];
            $found[$offset] = ['kind' => $kind, 'start' => $start, 'length' => $places[$offset + strlen($words) - 1] + 1 - $start, 'parts' => $parts, 'pattern' => $pattern, 'counted' => $counted, 'also' => $also];
        };
        $unit = self::unitPattern();

        foreach ([self::EMAIL, self::DOMAIN] as $pattern) {
            foreach (self::take($left, $pattern) as [$offset, $m]) {
                $name = preg_replace('/\Awww\./i', '', $m[0]) ?? $m[0];
                $add(FigureKind::Contact, $offset, $m[0], [], '~'.PostText::ADDRESS_BEGINS.preg_quote($name, '~').'(?![\p{L}\d\-_@]|\.[\p{L}\d])~iu');
            }
        }
        foreach (self::DATES as [$order, $pattern]) {
            foreach (self::take($left, $pattern) as [$offset, $m]) {
                [$value, $within] = self::date($order, $m);
                $add(FigureKind::Year, $offset, $m[0], [[$value, self::BOUND]], null, false, array_map(static fn (string $part): array => [$part, self::BOUND], $within));
            }
        }
        foreach (self::take($left, self::PHONE) as [$offset, $m]) {
            $digits = (string) preg_replace('/\D+/', '', $m[0]);
            $add(FigureKind::Phone, $offset, $m[0], [['phone '.(preg_replace('/\A(?:84|0)(?=\d{8})/', '', $digits) ?? $digits), self::BOUND]]);
        }
        foreach ([[FigureKind::Standard, self::STANDARD], [FigureKind::Certificate, self::CERTIFICATE]] as [$kind, $pattern]) {
            foreach (self::take($left, $pattern) as [$offset, $m]) {
                $add($kind, $offset, $m[0], [], self::sameName($m[0], in_array(rtrim($m[0], ' 123'), self::CASED_NAMES, true)));
            }
        }
        foreach (self::take($left, self::CERTIFIED) as [$offset, $m]) {
            $add(FigureKind::Certificate, $offset, $m[0], [], self::CERTIFIED);
        }
        self::take($left, self::NAMES);
        foreach (self::take($left, self::CLOCK) as [$offset, $m]) {
            // a material's «8:00» may be written «8h»
            $add(FigureKind::Amount, $offset, $m[0], [['at '.(int) $m[1].':'.$m[2], self::BOUND]], null, false, $m[2] === '00' ? [[(string) (int) $m[1], self::HOURS]] : []);
        }
        // a step's or part's own number and a line's own «2. » are places, not figures; a number that counts,
        // measures or prices something is one, whatever stands before it («mỗi phần 35k», «cách 2 ngày»)
        self::take($left, '/(?<!mỗi\s)(?<!một\s)(?<!each\s)(?<!every\s)(?<!per\s)(?<![\p{L}])'.self::NUMBERED.'\s'.self::PLACE.self::PLACE_ENDS
            .'|(?:^\s*'.self::ORDINAL.'\s|(?:ステップ|步骤)\s?)'.self::PLACE.'(?![%\/]|\s%|[.,]\d|\s?[\-–—]\s?\d)(?!'.self::SCALED.'|'.$unit.')'
            .'|第\s?'.self::PLACE.'\s?(?:章|步|部分|节|節|条|項|项|点|課|课|ステップ)'
            .'|^\s*\d{1,2}[.)](?=\s)/imu');
        // «tháng 5» the month; «mỗi tháng 5 khách» and «24 tháng 12 ngày» are not
        foreach (self::take($left, '/(?<!mỗi\s)(?<!một\s)(?<!hàng\s)(?<!hằng\s)(?<!\d\s)(?<![\p{L}])tháng\s+(0?[1-9]|1[0-2])(?![%\/\d]|\s%|[.,]\d)(?!'.self::SCALED.'|'.self::COUNTED.'|'.$unit.')/iu') as [$offset, $m]) {
            $add(FigureKind::Year, $offset, $m[0], [[self::date('m', $m)[0], self::BOUND]]);
        }
        foreach (self::take($left, self::PAIR) as [$offset, $m]) {
            $add(FigureKind::Number, $offset, $m[0], [[(int) $m[1].'/'.(int) $m[2], self::BOUND]]);
        }
        foreach (self::take($left, '/(?:(?<![\d.,])\d{1,3}\s?)?[\x{BC}-\x{BE}\x{2150}-\x{215E}]/u') as [$offset, $m]) {
            $whole = (string) preg_replace('/\D+/u', '', $m[0]);
            $share = strtr(Cast::string(Normalizer::normalize(mb_substr($m[0], -1), Normalizer::FORM_KC)), self::PLAIN);
            $add(FigureKind::Number, $offset, $m[0], [[ltrim($whole.' '.$share), self::BOUND]]);
        }
        foreach (self::take($left, self::SHARE) as [$offset, $m]) {
            [$of, $in] = array_map(static fn (string $word): int => self::SHARES[$word] ?? (int) SpokenNumbers::value([$word]), array_map(mb_strtolower(...), array_slice(array_values(array_filter($m, static fn (string $group): bool => $group !== '')), 1, 2)));
            $add(FigureKind::Number, $offset, $m[0], [[$of.'/'.$in, self::BOUND]]);
        }
        foreach (self::take($left, self::CODE) as [$offset, $m]) {
            // «m2», «24h» and the like start with their number: a unit alone is no code
            $add(FigureKind::Number, $offset, $m[0], [], self::sameName($m[0]));
        }
        self::digits($left, $unit, $add);
        self::words($left, $unit, $add);
        ksort($found);

        return array_values($found);
    }

    /**
     * A date as the one value it is compared by, and the dates it holds: a whole one its day and month, its
     * month and its year.
     *
     * @param  array<array-key, string>  $groups  the match of a pattern of DATES
     * @return array{string, list<string>}
     */
    private static function date(string $order, array $groups): array
    {
        $of = ['d' => 0, 'm' => 0, 'q' => 0, 'y' => 0];
        foreach (str_split($order) as $i => $name) {
            $group = $groups[$i + 1] ?? '';
            if ($name === 'n') {
                $of['m'] = intdiv((int) strpos('JanFebMarAprMayJunJulAugSepOctNovDec', substr($group, 0, 3)), 3) + 1;
            } else {
                // «3/5/24» is of this century, «3/5/98» of the last
                $of[$name] = (int) $group + ($name !== 'y' || strlen($group) > 2 ? 0 : ((int) $group < 50 ? 2_000 : 1_900));
            }
        }
        ['d' => $day, 'm' => $month, 'q' => $quarter, 'y' => $year] = $of;
        // «05/13/2026» can only have its month first
        if ($month > 12 && $day <= 12) {
            [$day, $month] = [$month, $day];
        }
        $of = [];
        if ($day > 0) {
            $of[] = $year > 0 ? "{$day}/{$month}/{$year}" : '';
            $of[] = "{$day}/{$month}";
        }
        if ($quarter > 0) {
            $of[] = "quarter {$quarter}/{$year}";
        }
        if ($month > 0) {
            $of[] = $year > 0 ? "month {$month}/{$year}" : '';
            $of[] = "month {$month}";
        }
        $of[] = $year > 0 ? (string) $year : '';
        $of = array_values(array_filter($of, static fn (string $value): bool => $value !== ''));

        return [$of[0] ?? '', array_slice($of, 1)];
    }

    /**
     * «8h» and «8 giờ» as the unit they are compared under, and what a material's holds beside: as many
     * hours, and that time of day. Any other way to write hours is a length of time alone.
     *
     * @param  list<string>  $values
     * @return array{string, list<array{string, string}>}
     */
    private static function hours(array $values, string $written): array
    {
        if (preg_match('/\A(?:h|giờ)\z/iu', $written) !== 1) {
            return ['hour', []];
        }
        $also = [];
        foreach ($values as $value) {
            $also[] = [$value, 'hour'];
            if (ctype_digit($value) && (int) $value <= 24) {
                $also[] = ["at {$value}:00", self::BOUND];
            }
        }

        return [self::HOURS, $also];
    }

    /**
     * Numbers in digits, with the currency before them, the second number of a range, what multiplies them
     * («3 trăm nghìn», «3tr5», «1 triệu rưỡi») and the unit.
     *
     * @param  callable(FigureKind, int, string, list<array{string, string}>, string|null, bool, list<array{string, string}>=): void  $add
     */
    private static function digits(string &$left, string $unit, callable $add): void
    {
        $scale = '(?<scale>(?:k|nghìn|ngàn|triệu|tr|tỷ|tỉ|thousand|million|billion)(?![\p{L}\d])|(?:triệu|tr|tỷ|tỉ)(?=\d{1,3}(?![\p{L}\d]))|[千万億亿])(?<rest>(?<=triệu|tr|tỷ|tỉ)\d{1,3})?';
        $pattern = '/(?:(?<before>US\$|[$€£¥₫]|(?<![\p{L}])(?:USD|EUR|VNĐ|VND))\s?)?(?<!\d)(?<!\d[.,])(?<first>'.self::NUMBER.')'
            .'(?:\s?(?:-|–|—|~|〜|(?<=\s)(?:đến|tới|to)(?=\s))\s?(?<second>'.self::NUMBER.'))?'
            .'(?:\s?(?<tens>trăm|chục|hundred)(?![\p{L}\p{M}\d])(?<fifty>'.self::HALF.')?)?(?:\s?'.$scale.')?(?<half>'.self::HALF.')?(?:'.$unit.')?(?<more>'.self::HALF.')?/iu';
        $text = $left;
        foreach (self::take($left, $pattern) as [$offset, $m]) {
            $after = $offset + strlen($m[0]);
            $tens = self::TENS[mb_strtolower($m['tens'] ?? '')] ?? 1;
            $scale = self::SCALES[mb_strtolower($m['scale'] ?? '')] ?? 1;
            $rest = $m['rest'] ?? '';
            $more = (($m['fifty'] ?? '') === '' ? 0 : $tens * $scale / 2) + (($m['half'] ?? '').($m['more'] ?? '') === '' ? 0 : $scale / 2) + (int) $rest * $scale / 10 ** strlen($rest);
            $name = self::unitName($m['unit'] ?? '') ?? self::unitName($m['before'] ?? '');
            $numbers = array_values(array_filter([$m['first'], $m['second'] ?? ''], static fn (string $n): bool => $n !== ''));
            // «120 x 60 cm»: a measure, not a word the number belongs to; what was taken out was a word («10 chứng nhận»)
            $alone = preg_match('/\G\s?(?![x×]\s?\d)[\p{L}\x01'.self::BLANK.']/iu', $text, offset: $after) !== 1;
            $own = $name ?? ($alone ? self::ALONE : self::BOUND);
            $values = array_map(static fn (string $n): string => self::value($n, $tens * $scale), $numbers);
            if ($more > 0) {
                $values[] = self::plain((float) array_pop($values) + $more);
            }
            $also = [];
            if ($name === 'hour') {
                [$own, $also] = self::hours($values, $m['unit'] ?? '');
            }
            $parts = array_map(static fn (string $value): array => [$value, $own], $values);
            // «10 500» may be one number or two, unless something measures or multiplies it: a material holds both readings
            foreach ($name === null && $tens * $scale === 1 ? $numbers : [] as $number) {
                foreach (str_contains($number, ' ') ? explode(' ', $number) : [] as $piece) {
                    $also[] = [self::value($piece), self::ALONE];
                }
            }
            $isYear = $tens * $scale === 1 && $name === null && array_filter($numbers, static fn (string $n): bool => preg_match('/\A(?:19|20)\d{2}\z/', $n) !== 1) === [];
            $kind = match (true) {
                $name === '%', $name === '‰' => FigureKind::Percentage,
                in_array($name, self::CURRENCIES, true) => FigureKind::Price,
                $name !== null => FigureKind::Amount,
                $scale > 1 => FigureKind::Price,
                $isYear => FigureKind::Year,
                default => FigureKind::Number,
            };
            $counted = $name === null && $tens * $scale === 1 && array_filter($parts, static fn (array $part): bool => ! ctype_digit($part[0]) || (int) $part[0] > self::COUNT_MAX) === []
                && preg_match('/\G'.self::COUNTED.'/iu', $text, offset: $after) === 1;
            $add($kind, $offset, rtrim($m[0]), $parts, null, $counted, $also);
        }
    }

    /**
     * Numbers in Vietnamese or English words.
     *
     * @param  callable(FigureKind, int, string, list<array{string, string}>, string|null, bool, list<array{string, string}>=): void  $add
     */
    private static function words(string $left, string $unit, callable $add): void
    {
        foreach (SpokenNumbers::in($left) as ['words' => $spoken, 'start' => $from, 'end' => $end, 'years' => $isYears]) {
            $name = null;
            $written = '';
            if ($isYears) {
                $name = 'year';
                $end += preg_match('/\G\s+năm/iu', $left, $m, 0, $end) === 1 ? strlen($m[0]) : 0;
            } elseif (preg_match('/\G(?:'.$unit.')/iu', $left, $m, 0, $end) === 1) {
                $written = $m['unit'];
                $name = self::unitName($written);
                $end += $name === null ? 0 : strlen($m[0]);
            }
            $value = SpokenNumbers::value($spoken);
            if ($value !== null && $name !== null && preg_match('/\G'.self::HALF.'/iu', $left, $m, 0, $end) === 1) {
                $value += 0.5;
                $end += strlen($m[0]);
            }
            $states = $name === '%' || in_array($name, self::CURRENCIES, true);
            if ($value === null && ! ($states && $name === '%')) {
                continue; // «hàng trăm», «vài nghìn»: no number is said
            }
            $value ??= SpokenNumbers::value(['một', ...$spoken]) ?? 0.0;
            // «năm tháng» is the passing of time, not five months; «tư» alone is no four («đầu tư lần đầu»)
            if (($spoken === ['năm'] && $name === 'month') || $spoken === ['tư']) {
                continue;
            }
            $kind = match (true) {
                $name === '%', $name === '‰' => FigureKind::Percentage,
                in_array($name, self::CURRENCIES, true) => FigureKind::Price,
                $name !== null => FigureKind::Amount,
                default => FigureKind::Number,
            };
            $figure = $states ? $value > 0 : ($name !== null ? $value > 1 : $value > self::COUNT_MAX);
            // below that it is a count or an article: kept for the material, never a figure of an answer
            [$own, $also] = $name === 'hour' ? self::hours([self::plain($value)], $written) : [$name ?? self::BOUND, []];
            $add($kind, $from, substr($left, $from, $end - $from), [[self::plain($value), $own]], null, ! $figure, $also);
        }
    }

    /** A unit after a number, by its name in the pattern `unit`: letters end at a letter or digit, signs and Japanese or Chinese ones anywhere. */
    private static function unitPattern(): string
    {
        $spelled = array_merge(...array_values(self::UNITS));
        usort($spelled, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $quoted = static fn (array $units): string => implode('|', array_map(static fn (string $unit): string => match (true) {
            in_array($unit, self::CASED, true) => '(?-i:'.$unit.')',
            // «năm đồng nghiệp» are five colleagues, not five đồng
            $unit === 'đồng' => 'đồng(?!\s(?:nghiệp|đội|hồ|phục|minh|chí|hương|xu|bằng|tác giả)(?![\p{L}\p{M}]))',
            default => str_replace(' ', '\s', preg_quote($unit, '/')),
        }, array_filter($units, is_string(...))));
        $letters = array_filter($spelled, static fn (string $unit): bool => preg_match('/[\p{Latin}\d]\z/u', $unit) === 1);

        return '\s?(?<unit>(?:'.$quoted($letters).')(?![\p{L}\p{M}\d²³])|'.$quoted(array_diff($spelled, $letters)).')';
    }

    /** The name a written unit is compared under, null for none. */
    private static function unitName(string $written): ?string
    {
        $written = (string) preg_replace('/\s/u', ' ', $written);
        if ($written === '') {
            return null;
        }
        foreach (self::UNITS as $name => $spelled) {
            foreach ($spelled as $unit) {
                if (in_array($unit, self::CASED, true) ? $unit === $written : $unit === mb_strtolower($written)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /** The pattern that finds the same standard, certificate or code in a text, spaces and hyphens aside, and its case unless $cased; «ISO 9001» stands in «ISO 9001:2015», not the other way. */
    private static function sameName(string $name, bool $cased = false): string
    {
        preg_match_all('/\p{L}+|\d+|[^\p{L}\d\s\-]/u', $name, $parts);

        return '/(?<![\p{Latin}\d])'.implode('[\s\-]*', array_map(static fn (string $part): string => preg_quote($part, '/'), $parts[0])).'(?![\p{Latin}\d])/u'.($cased ? '' : 'i');
    }

    /** A number as its value times $scale: thousands marks dropped, the decimals after a point, no idle zeros. */
    private static function value(string $number, int $scale = 1): string
    {
        $whole = $number;
        $part = '';
        if (preg_match('/\A[1-9]\d{0,2}([., ])\d{3}(?:\1\d{3})*\z/', $number) !== 1 && preg_match('/\A(.*)[.,](\d+)\z/', $number, $m) === 1) {
            [, $whole, $part] = $m;
        }
        $whole = ltrim((string) preg_replace('/\D+/', '', $whole), '0');
        $part = rtrim($part, '0');
        $value = ($whole === '' ? '0' : $whole).($part === '' ? '' : '.'.$part);

        return $scale === 1 ? $value : self::plain((float) $value * $scale);
    }

    private static function plain(float $value): string
    {
        return rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
    }

    /**
     * Every match of $pattern, with its place in bytes, taken out of $left: a filler of the same length
     * stays, so the places of what is left do not move.
     *
     * @return list<array{int, array<array-key, string>}>
     */
    private static function take(string &$left, string $pattern): array
    {
        $taken = [];
        if (preg_match_all($pattern, $left, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $kept = '';
        $from = 0;
        foreach ($matches as $match) {
            [$words, $offset] = $match[0];
            if ($words === '') {
                continue;
            }
            $taken[] = [$offset, array_map(static fn (array $group): string => $group[0], $match)];
            $kept .= substr($left, $from, $offset - $from).str_repeat("\x01", strlen($words));
            $from = $offset + strlen($words);
        }
        $left = $kept.substr($left, $from);

        return $taken;
    }
}
