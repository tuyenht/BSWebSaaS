<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use Normalizer;

/**
 * Finds the figures of a written text that the customer's own texts do not hold: an invented price,
 * year or standard is a false claim about the customer. Deterministic, no AI. Pure and stateless.
 *
 * What is a figure: a price, a percentage, a number with a unit (time and «lần» included), a year or a
 * date, a time of day, a standard's number, a certificate's name or the claim of being certified, a phone
 * number, an e-mail address or website name, a product code (SUS304), and any other number in digits. In
 * Vietnamese and English a number in words is one too when a unit, a percentage or a currency follows
 * it («hai năm», "fifty percent") or when it is above COUNT_MAX.
 *
 * What is not: a whole number up to COUNT_MAX right before a counting word («3 bước», "5 common
 * mistakes", 3つ), the number of a step or part («Bước 2», "Step 2"), an item's number at the start
 * of a line («1. »), a number in words with no unit («ba cách»), one single thing in words («một năm»)
 * and a few names that hold a digit (B2B, 3D, CO2).
 *
 * How it is compared: by value, however it is written: «1.500.000 đồng», «1,5 triệu» and "1,500,000 VND"
 * are one price, «24h» and «24 giờ» one amount. A percentage needs the same percentage, a number with a
 * unit or a currency the same one, or a bare number of a table or price list («Giá: 500.000»); «4 người»
 * in the material never vouches for «4 năm». A number with no unit needs only its value. One unit is not
 * converted to another («24 tháng» and «2 năm» are two figures: the person who reads decides).
 *
 * Not read: Japanese, Chinese and Korean numerals, numbers in words of other languages, «nửa», «gấp đôi».
 */
final class PostFigures
{
    /** The largest number that a counting word makes a mere count. */
    public const int COUNT_MAX = 20;

    /** The most characters of a figure's words. */
    private const int WORDS_MAX = 60;

    /** Characters read as another one, one for one, so a place in the text stays the same place. */
    private const array SAME = [
        '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
        '％' => '%', '．' => '.', '，' => ',', '：' => ':', '／' => '/',
        "\u{00A0}" => ' ', "\u{2007}" => ' ', "\u{2009}" => ' ', "\u{202F}" => ' ', "\u{3000}" => ' ', "\u{2011}" => '-',
    ];

    /** Thousands and up, by how they are written after a number. */
    private const array SCALES = [
        'k' => 1_000, 'nghìn' => 1_000, 'ngàn' => 1_000, 'thousand' => 1_000, '千' => 1_000, '万' => 10_000,
        'triệu' => 1_000_000, 'tr' => 1_000_000, 'million' => 1_000_000, '億' => 100_000_000, '亿' => 100_000_000,
        'tỷ' => 1_000_000_000, 'tỉ' => 1_000_000_000, 'billion' => 1_000_000_000,
    ];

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
    private const string COUNTED = '(?:\s?(?:bước|cách|mục|lý do|lí do|điều|câu|dấu hiệu|loại|nhóm|phần|ý|mẹo|sai lầm|lỗi|tiêu chí|yếu tố|giai đoạn|khâu|nguyên tắc|lưu ý|việc|dạng|kiểu|phương án|lựa chọn|trường hợp|tình huống|nội dung|vấn đề|nguyên nhân|lợi ích|bài học|công nghệ|hình thức|quy tắc|khía cạnh|đặc điểm|gợi ý|thông số|thói quen)(?![\p{L}\p{M}])'
        .'|[\s\-](?:(?:simple|easy|common|key|main|basic|important|quick|practical|good|big|small|clear|different|most)\s){0,2}(?:steps?|ways?|reasons?|things?|questions?|signs?|types?|kinds?|groups?|parts?|tips?|mistakes?|criteria|factors?|stages?|phases?|principles?|options?|cases?|problems?|causes?|benefits?|lessons?|rules?|points?|ideas?|sections?|features?|habits?)(?![\p{L}])'
        .'|\s?(?:つ|個の|ステップ|種類|項目|个|种|步|点|项|条))';

    /** A step's or part's own number. */
    private const string NUMBERED = '(?:(?<![\p{L}])(?:bước|mục|phần|cách|mẹo|ý|câu|điều|lý do|giai đoạn|bài|chương|khâu|step|part|tip|section|chapter|option|method|reason)\s|ステップ\s?|步骤\s?|第\s?)';

    private const string NUMBER = '(?:\d{1,3}(?:[., ]\d{3})+(?!\d)(?:[.,]\d+)?|\d+(?:[.,]\d+)*)';

    private const string STANDARD = '/(?<![\p{L}\d])(?:(?:TCVN|QCVN|QCĐP|TCXDVN|TCXD|TCCS|ISO|IEC|IATF|EN|DIN|JIS|ASTM|ASME|AISI|SAE|ANSI|API|NFPA|GOST|IEEE)[\s\/\-]*)+(?:[A-Z]{1,2}[\s\-]?)?\d+(?:[.:\/\-]\d+)*(?:\/B[A-ZĐ]{1,8})?(?![\p{L}\d])/u';

    private const string CERTIFICATE = '/(?<![\p{L}\d])(?:HACCP|c?GMP|CE|FDA|RoHS|VietGAP|GlobalG\.?A\.?P|OCOP|FSSC(?:\s?22000)?|BRCGS|BRC|Halal|Kosher|LEED|SGS|TÜV|Energy Star|CO\/CQ|UL|ISO)(?![\p{L}\d])/u';

    /** The claim of holding a certificate, whichever it is. */
    private const string CERTIFIED = '/(?<![\p{L}])(?:được|đã|đạt)\s+(?:cấp\s+)?(?:giấy\s+)?(?:chứng nhận|chứng chỉ)(?![\p{L}])|(?<![\p{L}])(?:is|are|been|fully)\s+certified(?![\p{L}])|(?<![\p{L}])certified\s+(?:by|to)(?![\p{L}])|認証を?(?:取得|受け)|(?:通过|获得)\p{Han}{0,8}(?:认证|認證)/iu';

    private const string CERTIFIED_IN_MATERIAL = '/chứng nhận|chứng chỉ|certifi|認証|认证|認證/iu';

    private const string EMAIL = '/[\p{L}\d._%+\-]+@[\p{L}\d\-]+(?:\.[\p{L}\d\-]+)+/u';

    private const string DOMAIN = '/(?<![\p{L}\d@.\-])(?:[a-z0-9\-]+\.)+(?:com|vn|net|org|info|biz|io|co|edu|gov|shop|store|online|site|asia|app|dev|jp|cn|uk|eu|xyz|top)(?![\p{L}\d\-])/iu';

    /** Dates written with separators or in words, and a month with its year. */
    private const string DATE = '~(?<![\d/.\-])\d{1,2}[/.\-]\d{1,2}[/.\-](?:19|20)\d{2}(?!\d)|(?<!\d)(?:19|20)\d{2}[/\-]\d{1,2}[/\-]\d{1,2}(?!\d)|(?<![\d/])(?:0?[1-9]|1[0-2])/(?:19|20)\d{2}(?!\d)'
        .'|(?<![\p{L}])(?:ngày\s+\d{1,2}\s+tháng\s+\d{1,2}(?:\s+năm\s+\d{4})?|tháng\s+\d{1,2}(?:\s+năm\s+|\s*/\s*)\d{4}|quý\s+\d\s+năm\s+\d{4}|năm\s+(?:19|20)\d{2})(?!\d)'
        .'|(?:19|20)\d{2}年(?:\d{1,2}月(?:\d{1,2}日)?)?~iu';

    /** A phone number: 0 or an international prefix with 8 digits or more, or a 1800/1900 line. */
    private const string PHONE = '/(?<![\d.,])(?:\+\d{1,3}|\(?0)[\s.\-]?\d(?:[\s.\-()]{0,2}\d){7,10}(?!\d)|(?<!\d)1[89]00[\s.\-]?(?!(?:19|20)\d{2}(?!\d))\d(?:[\s.\-]?\d){3,5}(?!\d)/u';

    private const string CLOCK = '/(?<![\d:.,])([01]?\d|2[0-4])(?:\s?h\s?|:|\s?giờ\s)([0-5]\d)(?![\d:]|\s?(?:phút|giây))/iu';

    private const string CODE = '/(?<![\p{L}\d])(?!(?:US|USD|EUR|VND)\d)[A-Za-z]{1,8}-?\d+[A-Za-z]{0,3}(?![\p{L}])/u';

    /** Names that hold a digit and state no figure. */
    private const string NAMES = '/(?<![\p{L}\d])(?:B2B|B2C|C2C|D2C|O2O|2D|3D|4D|5S|4G|5G|4K|8K|4P|7P|5W1H|CO2|SO2|NO2|H2O|H2|O2|N2|A3|A4|A5|MP3|MP4|(?:[mck]?m|dm)[23])(?![\p{L}\d])/u';

    /** Vietnamese digits in words. */
    private const array VI_DIGITS = ['không' => 0, 'một' => 1, 'mốt' => 1, 'hai' => 2, 'ba' => 3, 'bốn' => 4, 'tư' => 4, 'năm' => 5, 'lăm' => 5, 'sáu' => 6, 'bảy' => 7, 'bẩy' => 7, 'tám' => 8, 'chín' => 9];

    private const array VI_SCALES = ['nghìn' => 1_000, 'ngàn' => 1_000, 'triệu' => 1_000_000, 'tỷ' => 1_000_000_000, 'tỉ' => 1_000_000_000];

    private const array EN_WORDS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19,
        'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
    ];

    private const array EN_SCALES = ['thousand' => 1_000, 'million' => 1_000_000, 'billion' => 1_000_000_000];

    /** A number a list or table shows alone: it vouches for any unit. */
    private const string ALONE = '';

    /** A number bound to a word that is no unit («4 người»): it vouches for its value only. */
    private const string BOUND = '~';

    /**
     * The figures of $texts that $material does not hold, each once per text, in the order they stand.
     *
     * @param  list<string>  $texts
     * @return list<PostFigure>
     */
    public static function unsupported(string $material, array $texts): array
    {
        $material = mb_scrub($material, 'UTF-8');
        // a text pasted from a Mac may hold its accents apart from their letters
        $composed = Normalizer::normalize($material, Normalizer::FORM_C);
        $material = strtr(is_string($composed) ? $composed : $material, self::SAME);
        $index = [];
        foreach (self::figures($material) as $figure) {
            foreach ([...$figure['parts'], ...$figure['also']] as [$value, $unit]) {
                $index[$value][$unit] = true;
            }
        }
        $found = [];
        foreach ($texts as $place => $text) {
            $text = mb_scrub($text, 'UTF-8');
            $seen = [];
            foreach (self::figures(strtr($text, self::SAME)) as $figure) {
                if ($figure['counted'] || self::holds($figure, $index, $material)) {
                    continue;
                }
                $words = trim(mb_substr(mb_substr($text, $figure['start'], $figure['length']), 0, self::WORDS_MAX));
                if (! isset($seen[$words])) {
                    $seen[$words] = true;
                    $found[] = new PostFigure($figure['kind'], $words, $place);
                }
            }
        }

        return $found;
    }

    /**
     * @param  array{kind: FigureKind, start: int, length: int, parts: list<array{string, string}>, pattern: string|null, counted: bool, also: list<array{string, string}>}  $figure
     * @param  array<array-key, array<string, true>>  $index  the material's values, each with the units it stands with
     */
    private static function holds(array $figure, array $index, string $material): bool
    {
        if ($figure['pattern'] !== null) {
            return preg_match($figure['pattern'], $material) === 1;
        }
        foreach ($figure['parts'] as [$value, $unit]) {
            $units = $index[$value] ?? [];
            $known = match (true) {
                $unit === '%', $unit === '‰' => isset($units[$unit]),
                $unit === self::ALONE, $unit === self::BOUND => $units !== [],
                default => isset($units[$unit]) || isset($units[self::ALONE]),
            };
            if (! $known) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every figure of a text, in order: what it is, where (in characters), its values with their units,
     * or the pattern that finds the same name in the material. Each kind takes its part of the text away
     * from the ones after it, so a phone number is never read as an amount.
     *
     * @return list<array{kind: FigureKind, start: int, length: int, parts: list<array{string, string}>, pattern: string|null, counted: bool, also: list<array{string, string}>}>
     */
    private static function figures(string $text): array
    {
        $left = $text;
        $found = [];
        $add = static function (FigureKind $kind, int $offset, string $words, array $parts, ?string $pattern = null, bool $counted = false, array $also = []) use (&$found, $text): void {
            /**
             * @var list<array{string, string}> $parts
             * @var list<array{string, string}> $also
             */
            $found[$offset] = ['kind' => $kind, 'start' => mb_strlen(substr($text, 0, $offset)), 'length' => mb_strlen($words), 'parts' => $parts, 'pattern' => $pattern, 'counted' => $counted, 'also' => $also];
        };

        foreach ([self::EMAIL, self::DOMAIN] as $pattern) {
            foreach (self::take($left, $pattern) as [$offset, $m]) {
                $name = preg_replace('/\Awww\./i', '', $m[0]) ?? $m[0];
                $add(FigureKind::Contact, $offset, $m[0], [], '/(?<![\p{L}\d.\-])(?:www\.)?'.preg_quote($name, '/').'(?![\p{L}\d\-])/iu');
            }
        }
        foreach (self::take($left, self::DATE) as [$offset, $m]) {
            preg_match_all('/\d+/', $m[0], $digits);
            $add(FigureKind::Year, $offset, $m[0], array_map(static fn (string $n): array => [self::value($n), self::BOUND], $digits[0]));
        }
        foreach (self::take($left, self::PHONE) as [$offset, $m]) {
            $digits = (string) preg_replace('/\D+/', '', $m[0]);
            $add(FigureKind::Phone, $offset, $m[0], [['phone '.(preg_replace('/\A(?:84|0)(?=\d{8})/', '', $digits) ?? $digits), self::BOUND]]);
        }
        foreach ([[FigureKind::Standard, self::STANDARD], [FigureKind::Certificate, self::CERTIFICATE]] as [$kind, $pattern]) {
            foreach (self::take($left, $pattern) as [$offset, $m]) {
                $add($kind, $offset, $m[0], [], self::sameName($m[0]));
            }
        }
        foreach (self::take($left, self::CERTIFIED) as [$offset, $m]) {
            $add(FigureKind::Certificate, $offset, $m[0], [], self::CERTIFIED_IN_MATERIAL);
        }
        self::take($left, self::NAMES);
        foreach (self::take($left, self::CLOCK) as [$offset, $m]) {
            $add(FigureKind::Amount, $offset, $m[0], [['at '.(int) $m[1].':'.$m[2], self::BOUND]]);
        }
        $unit = self::unitPattern();
        // «Bước 2» and a line's own «2. » are places, not figures; «cách 2 ngày» is one
        self::take($left, '/'.self::NUMBERED.'\d{1,2}(?![\d%]|[.,]\d)(?!'.$unit.')|^\s*\d{1,2}[.)](?=\s)/imu');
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
     * Numbers in digits, with the currency before them, the second number of a range, the scale and the unit.
     *
     * @param  callable(FigureKind, int, string, list<array{string, string}>, string|null, bool, list<array{string, string}>=): void  $add
     */
    private static function digits(string &$left, string $unit, callable $add): void
    {
        $scale = '(?<scale>(?:k|nghìn|ngàn|triệu|tr|tỷ|tỉ|thousand|million|billion)(?![\p{L}\d])|[千万億亿])';
        $pattern = '/(?:(?<before>US\$|[$€£¥₫]|(?<![\p{L}])(?:USD|EUR|VNĐ|VND))\s?)?(?<!\d)(?<!\d[.,])(?<first>'.self::NUMBER.')'
            .'(?:\s?(?:-|–|—|~|〜|(?<=\s)(?:đến|tới|to)(?=\s))\s?(?<second>'.self::NUMBER.'))?'
            .'(?:\s?'.$scale.')?(?:'.$unit.')?/iu';
        $text = $left;
        foreach (self::take($left, $pattern) as [$offset, $m]) {
            $after = substr($text, $offset + strlen($m[0]));
            $times = self::SCALES[mb_strtolower($m['scale'] ?? '')] ?? 1;
            $name = self::unitName($m['unit'] ?? '') ?? self::unitName($m['before'] ?? '');
            $numbers = array_values(array_filter([$m['first'], $m['second'] ?? ''], static fn (string $n): bool => $n !== ''));
            // «120 x 60 cm»: a measure, not a word the number belongs to
            $alone = preg_match('/\A\s?(?![x×]\s?\d)\p{L}/iu', $after) !== 1;
            $own = $name ?? ($alone ? self::ALONE : self::BOUND);
            $parts = array_map(static fn (string $n): array => [self::value($n, $times), $own], $numbers);
            // «10 500» may be one number or two: a material holds both readings
            $also = [];
            foreach ($numbers as $number) {
                foreach (str_contains($number, ' ') ? explode(' ', $number) : [] as $piece) {
                    $also[] = [self::value($piece), self::ALONE];
                }
            }
            $isYear = $times === 1 && $name === null && array_filter($numbers, static fn (string $n): bool => preg_match('/\A(?:19|20)\d{2}\z/', $n) !== 1) === [];
            $kind = match (true) {
                $name === '%', $name === '‰' => FigureKind::Percentage,
                in_array($name, self::CURRENCIES, true) => FigureKind::Price,
                $name !== null => FigureKind::Amount,
                $times > 1 => FigureKind::Price,
                $isYear => FigureKind::Year,
                default => FigureKind::Number,
            };
            $counted = $name === null && $times === 1 && array_filter($parts, static fn (array $part): bool => ! ctype_digit($part[0]) || (int) $part[0] > self::COUNT_MAX) === []
                && preg_match('/\A'.self::COUNTED.'/iu', $after) === 1;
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
        $vi = implode('|', [...array_keys(self::VI_DIGITS), 'mười', 'mươi', 'trăm', 'linh', 'lẻ', 'rưỡi', ...array_keys(self::VI_SCALES)]);
        $en = implode('|', [...array_keys(self::EN_WORDS), 'hundred', ...array_keys(self::EN_SCALES)]);
        // «thứ ba», «tháng hai» name a day and a month; the «trăm» of «phần trăm» is the unit's
        $runs = '/(?<![\p{L}\d])(?<!thứ )(?<!tháng )(?<!quý )(?<!phần )(?:(?:'.$vi.')(?![\p{L}\p{M}])(?:\s+(?:'.$vi.')(?![\p{L}\p{M}]))*+|(?:'.$en.')(?![\p{L}\p{M}])(?:(?:\s+and\s+|[\s\-]+)(?:'.$en.')(?![\p{L}\p{M}]))*+)/iu';
        preg_match_all($runs, $left, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $start]) {
            preg_match_all('/[\p{L}\p{M}]+/u', $run, $tokens, PREG_OFFSET_CAPTURE);
            $list = [];
            foreach ($tokens[0] as [$token, $at]) {
                $list[] = [mb_strtolower($token), $start + $at, strlen($token)];
            }
            foreach (self::segments($list) as [$segment, $isYears]) {
                $last = $segment[count($segment) - 1];
                $from = $segment[0][1];
                $end = $last[1] + $last[2];
                $name = null;
                if ($isYears) {
                    $name = 'year';
                    $end += preg_match('/\G\s+năm/iu', $left, $m, 0, $end) === 1 ? strlen($m[0]) : 0;
                } elseif (preg_match('/\G(?:'.$unit.')/iu', $left, $m, 0, $end) === 1) {
                    $name = self::unitName($m['unit']);
                    $end += $name === null ? 0 : strlen($m[0]);
                }
                $spoken = array_column($segment, 0);
                $value = self::spoken($spoken);
                $states = $name === '%' || in_array($name, self::CURRENCIES, true);
                if ($value === null && ! ($states && $name === '%')) {
                    continue; // «hàng trăm», «vài nghìn»: no number is said
                }
                $value ??= self::spoken(['một', ...$spoken]) ?? 0.0;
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
                $add($kind, $from, substr($left, $from, $end - $from), [[self::plain($value), $name ?? self::BOUND]], null, ! $figure);
            }
        }
    }

    /**
     * A run of number words cut where «năm» means a year: after a number («hai mươi năm», five in that place
     * is «lăm»), unless a word that multiplies follows («hai trăm năm mươi»). A «năm» before another number
     * («mỗi năm hai lần») is a year too, and stands for nothing here.
     *
     * @param  list<array{string, int, int}>  $words
     * @return list<array{non-empty-list<array{string, int, int}>, bool}>
     */
    private static function segments(array $words): array
    {
        $multiplies = ['mươi', 'trăm', ...array_keys(self::VI_SCALES)];
        $segments = [];
        $segment = [];
        foreach ($words as $i => $word) {
            $next = $words[$i + 1][0] ?? null;
            if ($word[0] === 'năm' && ! in_array($next, $multiplies, true) && ($segment !== [] || $next !== null)) {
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
            $segment[] = $word;
        }
        if ($segment !== []) {
            $segments[] = [$segment, false];
        }

        return $segments;
    }

    /**
     * The value of number words, null when they hold no digit («trăm», «triệu» alone).
     *
     * @param  list<string>  $words
     */
    private static function spoken(array $words): ?float
    {
        $total = 0.0;
        $group = 0.0;
        $digit = null;
        $last = 1;
        $said = false;
        foreach ($words as $word) {
            $scale = self::VI_SCALES[$word] ?? self::EN_SCALES[$word] ?? null;
            if ($scale !== null) {
                $total += max(1.0, $group + ($digit ?? 0)) * $scale;
                $group = 0.0;
                $digit = null;
                $last = $scale;
            } elseif ($word === 'trăm' || $word === 'hundred') {
                $group = $word === 'trăm' ? $group + ($digit ?? 1) * 100 : max(1.0, $group + ($digit ?? 0)) * 100;
                $digit = null;
                $last = 100;
            } elseif ($word === 'mươi') {
                $group += ($digit ?? 1) * 10;
                $digit = null;
            } elseif ($word === 'mười') {
                $group += 10;
                $said = true;
            } elseif ($word === 'rưỡi') {
                $total += $last / 2;
            } elseif (isset(self::VI_DIGITS[$word])) {
                $digit = self::VI_DIGITS[$word];
                $said = true;
            } elseif (isset(self::EN_WORDS[$word])) {
                $digit = ($digit ?? 0) >= 20 && self::EN_WORDS[$word] < 10 ? $digit + self::EN_WORDS[$word] : self::EN_WORDS[$word];
                $said = true;
            }
        }

        return $said ? $total + $group + ($digit ?? 0) : null;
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

    /** The pattern that finds the same standard, certificate or code in a text, spaces and hyphens aside; «ISO 9001» stands in «ISO 9001:2015», not the other way. */
    private static function sameName(string $name): string
    {
        preg_match_all('/\p{L}+|\d+|[^\p{L}\d\s\-]/u', $name, $parts);

        return '/(?<![\p{L}\d])'.implode('[\s\-]*', array_map(static fn (string $part): string => preg_quote($part, '/'), $parts[0])).'(?![\p{L}\d])/iu';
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
        foreach ($matches as $match) {
            [$words, $offset] = $match[0];
            if ($words === '') {
                continue;
            }
            $taken[] = [$offset, array_map(static fn (array $group): string => $group[0], $match)];
            $left = substr_replace($left, str_repeat("\x01", strlen($words)), $offset, strlen($words));
        }

        return $taken;
    }
}
