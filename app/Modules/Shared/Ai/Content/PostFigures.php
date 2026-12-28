<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Support\Cast;
use IntlChar;
use Normalizer;
use RuntimeException;

/**
 * Finds what a written text says that a person has to read again: every certificate or standard, and every
 * figure that the customer's own texts do not hold. Deterministic, no AI. Pure and stateless.
 *
 * A mark is a help for the reader and nothing else: it refuses no answer and starts no call. So a figure
 * goes unmarked only when the material holds its value and its unit in a reading there is no doubt about; a
 * spelling not known here, or one that may mean two things, is marked. A text that cannot be read is marked
 * from its start.
 *
 * A certificate or standard is never passed over: whether the customer has it, wants it or lost it is for a
 * person to say. Only names on the lists below are known.
 *
 * What else is a figure: a price, a percentage, a fraction («1/3», «½», «hai phần ba»), a number with a unit
 * (time and «lần» included), a date, a time of day, a phone number, an e-mail address or website name, a
 * product code (SUS304), any other number in digits; in Vietnamese and English a number in words too, with a
 * unit, percentage or currency behind it or above COUNT_MAX.
 *
 * What is not: a whole number up to COUNT_MAX right before a counting word («3 bước», 3つ), the number of a
 * step or part where a heading has it («Bước 2: …», "Step 2 is" at the start of a line), an item's number at
 * the start of a line, a small number in words with no unit («ba cách») and a few names (B2B, 3D, CO2). Of
 * these the counts are found too when asked for (unsupported(), $counts), as far as they are surely one: «một»
 * and «không» never are, «năm» and «chín» only before a counting word. With them a date with a month or quarter
 * in words is a figure («ngày 5 tháng chín»), and «thứ 7» is no other seven. Any other day, month or quarter in
 * words is told by names(): the words may mean something else.
 *
 * How it is compared: by value, however it is written: «1.500.000 đồng» and «1,5 triệu» are one price, «8h»
 * and «8:00» one time of day. A unit needs the same unit; none is converted («24 tháng», «2 năm»). A number
 * with no unit needs another with none («5 nhà máy» is not held by «5 năm»), whatever word follows. A price of
 * 1.000 đồng or more may stand without its currency in a price list («Giá: 500.000») or before what it buys
 * («2 triệu một bộ»). A date is one value, the day before the month; a whole date vouches for its own day and
 * month, month or year. Two numbers beside a slash are a month and year only behind «tháng» or «quý»; with a
 * unit or word behind they are two figures when no fraction is written so («12/24V», not «3/4 inch»).
 *
 * Not read: Japanese, Chinese and Korean numerals, numbers in words of other languages, «nửa», «gấp đôi»,
 * «vạn», "dozen", «hàng trăm», a month by its name alone, a website name whose ending is also a file's (.ai).
 * A number partly in digits and partly in words is one only after «trăm» («3 trăm năm mươi nghìn»); the 24 of
 * «năm 24» is a year only before a mark or the line's end; the «3/5» of «3/5 tại Huế» is a share and no day.
 * Not told apart: «500 khách» and «500 cửa hàng», the year 2024 and «2024 khách hàng», «8h» as a time or a
 * length of time, a figure the material denies («không giảm 30%»), a count or year at the end of a line and a
 * price («Đã phục vụ: 10.000» holds «10.000 đồng»). Out of a text the customer changed, blanked() does not know
 * a figure of the AI again when its value reads otherwise there: «24 tháng» made «2 năm», «tháng 5/2024» made
 * «5/24», «12/24 tháng» made «12/24», «SUS304» made «SUS 304» or «inox 304».
 *
 * @phpstan-type Figure array{kind: FigureKind, start: int, length: int, parts: list<array{string, string}>, pattern: string|null, counted: bool, count: bool, also: list<array{string, string}>}
 * @phpstan-type Known array{values: array<array-key, array<string, true>>, words: string, read: bool}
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

    /** Thousands and up, by how they are written after a number; «m» and «b» only behind a currency ("$3M"). */
    private const array SCALES = [
        'k' => 1_000, 'nghìn' => 1_000, 'ngàn' => 1_000, 'thousand' => 1_000, '千' => 1_000, '万' => 10_000,
        'triệu' => 1_000_000, 'tr' => 1_000_000, 'million' => 1_000_000, '億' => 100_000_000, '亿' => 100_000_000,
        'tỷ' => 1_000_000_000, 'tỉ' => 1_000_000_000, 'billion' => 1_000_000_000,
        'm' => 1_000_000, 'mn' => 1_000_000, 'b' => 1_000_000_000, 'bn' => 1_000_000_000,
    ];

    /** What a number is multiplied by before its scale: «3 trăm nghìn», "3 hundred". */
    private const array TENS = ['trăm' => 100, 'hundred' => 100, 'chục' => 10];

    /** Half of what was said last more: «1 triệu rưỡi», «2 năm rưỡi», "2 and a half". */
    private const string HALF = '\s+(?:rưỡi|and\s+a\s+half)(?![\p{L}\p{M}])';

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

    /** What follows a «ba» that is no three: father, a rucksack, a cut of pork, a cart. */
    private const string NO_THREE = '\s(?:mẹ|má|lô|rọi|gác)(?![\p{L}\p{M}])';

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

    private const string FAMILY = '(?:TCVN|QCVN|QCĐP|TCXDVN|TCXD|TCCS|ISO|IEC|IATF|EN|DIN|JIS|ASTM|ASME|AISI|SAE|ANSI|API|NFPA|GOST|IEEE)';

    private const string STANDARD = '/(?<![\p{sc:Latin}\d])(?:'.self::FAMILY.'[\s\/\-]*){1,4}(?:[A-Z]{1,2}[\s\-]?)?\d{1,8}+(?:[.:\/\-]\d{1,8}+){0,7}(?:\/B[A-ZĐ]{1,8})?(?![\p{sc:Latin}\d])/u';

    /** What stands between CO and CQ, the papers of origin and quality that go together: «CO, CQ», «CO/CQ», «CO và CQ». */
    private const string BESIDE = '(?:\s*[,\/&+\-–]\s*|\s+(?:(?:và|and)\s+)?)';

    /** Certificates by name; those that are a word of their own in another case ("reach us") are held to their case. */
    private const string CERTIFICATE = '/(?<![\p{sc:Latin}\d])(?:(?-i:CE|UL|REACH|SOC(?:\s?[123])?)|HACCP|c?GMP|FDA|RoHS|ROHS|VietGAP|VIETGAP|Global\s?G\.?A\.?P|GLOBALGAP|OCOP|FSSC(?:\s?22000)?|BRCGS|BRC|BSCI|SMETA|Sedex|SEDEX|FSC|PEFC|OEKO-?TEX|Oeko-?Tex|GOTS|GRS|Halal|HALAL|Kosher|KOSHER|LEED|SGS|TÜV|Energy Star|C\/?O'.self::BESIDE.'C\/?Q|C\/?Q'.self::BESIDE.'C\/?O|PCI[\s\-]DSS|ISO|IATF)(?![\p{sc:Latin}\d])/u';

    /** A claim of a certificate, whichever it is. */
    private const string CERTIFIED = '/(?<![\p{L}])(?:(?:được|đã|đạt|có|sở hữu)\s+)?(?:cấp\s+)?(?:giấy\s+)?(?:chứng nhận|chứng chỉ)(?![\p{L}])|(?<![\p{L}])(?:(?:is|are|been|fully)\s+)?certif(?:ied|y|ies|icates?|ications?)(?![\p{L}])|認証|认证|認證/iu';

    private const string EMAIL = '/(?<![\p{L}\d._%+\-])[\p{L}\d._%+\-]+@[\p{L}\d\-]+(?:\.[\p{L}\d\-]+)+/u';

    /** A website's name. The endings after the first few are read in small letters only: «CN.SG» is none. One more short ending belongs to it («.com.ng»). */
    private const string DOMAIN = '/'.PostText::LABELS.'(?:com|vn|net|org|info|biz|io|co|edu|gov|shop|store|online|site|asia|app|dev|jp|cn|uk|eu|xyz|top|(?-i:me|ly|ru|gl|tv|cc|gg|gd|ee|be|to|at|it|id|im|la|ws|page|link|click|live|website|blog|news|tech|cloud|digital|agency|group|company|email|mobi|name|pro|space|fun|club|vip|win|world|today|media|studio|design|kr|tw|hk|sg|my|th|ph|kh|us|ca|au|nz|de|fr|es|nl|ch|se|dk|fi|pl|cz|br|ua|su|tk|ml|cf|gq|pw|st))(?:\.(?-i:[a-z]{2,3})(?![\p{L}\d\-]))?(?![\p{L}\d\-])/iu';

    private const string YEAR = '((?:19|20)\d{2})(?!\d)';

    /** The same, or its last two digits. */
    private const string SHORT_YEAR = '((?:19|20)\d{2}|\d{2})(?!\d)';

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
        ['my', '~(?<![\p{L}])tháng\s+(\d{1,2})(?:\s+năm\s+|\s*/\s*)'.self::SHORT_YEAR.'~iu'],
        ['qy', '~(?<![\p{L}])quý\s+(\d)(?:\s+năm\s+|\s*/\s*)'.self::SHORT_YEAR.'~iu'],
        ['my', '~(?<![\d/])(0?[1-9]|1[0-2])/'.self::YEAR.'~u'],
        ['dm', '~(?<![\p{L}])ngày\s+(\d{1,2})(?:\s+tháng\s+|/)(\d{1,2})(?![\d/])~iu'],
        ['y', '~(?<![\p{L}])năm\s+'.self::YEAR.'~iu'],
        ['y', '~(?<![\p{L}])(?<!mỗi\s|một\s|hàng\s|hằng\s|\d\s)năm\h+(\d{2})(?=\h*(?:$|[;:!?)]|[.,](?!\d)))~imu'],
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

    /**
     * The dates of DATES that may have words in them, and the day of the week before a date. No other words leave
     * no doubt that a day, a month or a quarter is named, so no others are figures: names() tells of them.
     */
    private const array CALENDAR = [
        ['w', '~(?<![\p{L}\p{M}\d])thứ\s+(hai|ba|tư|năm|sáu|bảy|bẩy)(?=,?\s+ngày\s+(?:(?:mùng|mồng)\s+)?'.self::DAY_SAID.')~iu'],
        ['dmy', '~(?<![\p{L}\p{M}\d])(?:ngày|mùng|mồng)\s+('.self::DAY_SAID.')(?:\s+tháng\s+|/(?='.self::MONTH_SAID.'(?![\d/])))('.self::MONTH_SAID.')(?|\s+năm\s+'.self::SHORT_YEAR.'|\s*[/,]\s*'.self::YEAR.'|(?![\d/]))~iu'],
        ['dmy', '~(?<![\p{L}\p{M}\d.,/])('.self::DAY_BARE.')\s+tháng\s+(?!một|năm\s+(?:tới|này|nay|sau|trước)(?![\p{L}\p{M}])|(?:giêng|chạp)\s+và\s+(?:giêng|chạp|hai)(?![\p{L}\p{M}])|'.self::MONTHS_LISTED.')('.self::MONTH_SAID.')(?|'.self::YEAR_BEHIND.'|(?:'.SpokenNumbers::DAYS_END.'|(?=\s+(?:âm|dương|tại|này|tới|là|năm\s+(?:nay|sau|tới|ngoái|trước))(?![\p{L}\p{M}]))))~iu'],
        // a feast or an opening is on a day, unless what follows is measured, priced or counted («khai trương 3 tháng
        // 5 triệu»); and no length of time ends in «giêng» or «chạp»
        ['dmy', '~(?<=lễ\s|dịp\s|khánh\s|trương\s)('.self::DAY_BARE.')\s+tháng\s+(?!'.self::MONTHS_LISTED.')('.self::MONTH_SAID.')(?|'.self::YEAR_BEHIND.'|(?![\d/]))'.self::MEASURES_NOTHING.'~iu'],
        ['dm', '~(?<=lễ\s|dịp\s|khánh\s|trương\s)(0?[1-9]|[12]\d|3[01])/(0?[1-9]|1[0-2])(?![\d/]|[.,]\d|\s+giá(?![\p{L}\p{M}]))'.self::MEASURES_NOTHING.'~iu'],
        ['dm', '~(?<![\p{L}\p{M}\d.,/])('.self::DAY_BARE.')\s+tháng\s+(giêng|chạp)(?![\p{L}\p{M}]|\s+và\s+(?:giêng|chạp|hai)(?![\p{L}\p{M}]))~iu'],
        ['my', '~(?<![\p{L}\p{M}])tháng\s+(?|('.self::MONTH_SAID.')(?:\s+năm\s+|\s*/\s*)'.self::SHORT_YEAR.'|(giêng|chạp)(?![\p{L}\p{M}]))~iu'],
        ['qy', '~(?<![\p{L}\p{M}])quý\s+(?|('.self::MONTH_SAID.')(?:\s+năm\s+|\s*/\s*)'.self::SHORT_YEAR.'|(i{1,3}|iv)(?![\p{L}\p{M}]))~iu'],
    ];

    /** What is counted a day, or counted at an opening. */
    private const string THINGS = '\s+(?:buổi|bữa|ca|cữ|lần|lượt|chuyến|suất|đơn|khách|người|viên|phần|cái|chiếc|bộ|hộp|gói|cốc|ly)(?![\p{L}\p{M}])';

    /**
     * «2 tháng 11, 12» and «3 tháng 10, 11 và 12» are months where the list ends or goes on, or one of these words
     * follows, or «trong» stands before; with any other word («2 tháng 9, 10 khách», «30 tháng 6, 8h») it is a day, and a number of its own.
     */
    private const string MONTHS_LISTED = '(?<=(?<!\d)[23]\stháng\s|hai\stháng\s|ba\stháng\s)\d{1,2}(?:,|\s+và(?=\s))\s*(?:0?[1-9]|1[0-2])(?![\d%]|[.,:\/]\d|\s*(?:[\-–—\x7E]|(?:đến|tới)\s)\s*\d)(?:'.SpokenNumbers::DAYS_END.'|(?<=trong\s[23]\stháng\s\d\svà\s\d|trong\s[23]\stháng\s\d,\s\d|trong\s[23]\stháng\s\d{2}\svà\s\d{2}|trong\s[23]\stháng\s\d{2},\s\d{2}|trong\s[23]\stháng\s\d\svà\s\d{2}|trong\s[23]\stháng\s\d,\s\d{2})|(?=(?:,|\s+và)\s+\d|\s+(?:cho|để|với|khi|thì|là|được|sẽ|đều|này|tới|sau|của|tại|ở|giảm|giá|cuối|năm\s+(?:nay|sau|tới|trước|ngoái|\d{4}))(?![\p{L}\p{M}])))';

    /** Behind a month that is one; UNIT stands for unitPattern(), and the year may follow («30 tháng 4 năm nay»). */
    private const string MEASURES_NOTHING = '(?:(?=\s+(?:năm|giờ\s+vàng|ngày\s+(?:nào|này|mai))(?![\p{L}\p{M}]))|(?!'.self::SCALED.'|'.self::COUNTED.'|\s?%|UNIT))';

    /** A day of the month with no «ngày» before it: in words only from ten on, as «ba tháng» is a length of time. */
    private const string DAY_BARE = '(?:(?:0?[1-9]|[12]\d|3[01])|'.SpokenNumbers::BELOW_HUNDRED.')';

    private const string YEAR_BEHIND = '\s+năm\s+'.self::SHORT_YEAR.'|\s*[/,]\s*'.self::YEAR;

    private const string DAY_SAID = '(?:'.SpokenNumbers::DAY.'|'.SpokenNumbers::DIGITS.')';

    private const string MONTH_SAID = '(?:'.SpokenNumbers::MONTH.'|'.SpokenNumbers::DIGITS.')';

    /** «3/4», «15/3», «24/7», «12/24»: a fraction, a day and month or two sizes, by what stands behind it. */
    private const string PAIR = '(?<![\p{L}\d\/]|\d[.,])(?<first>\d{1,3})\/(?<second>\d{1,3})(?![\d\/]|[.,]\d)';

    /** A share in words, by its two numbers; «phần trăm» is a percentage and no share. */
    private const string SHARE = '/(?<![\p{L}])(?:(một|hai|ba|bốn|năm|sáu|bảy|tám|chín)\s+phần\s+(hai|ba|bốn|tư|năm|sáu|bảy|tám|chín|mười)(?![\p{L}\p{M}])|(one|two|three|four|five|six|seven|eight|nine|an?(?=\s\p{L}+\sof(?![\p{L}])))[\s\-](half|third|quarter|fourth|fifth|sixth|eighth|tenth)s?(?![\p{L}]))/iu';

    private const array SHARES = ['half' => 2, 'third' => 3, 'quarter' => 4, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'eighth' => 8, 'tenth' => 10, 'mười' => 10, 'a' => 1, 'an' => 1];

    /** A phone number: 0 or an international prefix with 8 digits or more, or a 1800/1900 line. */
    private const string PHONE = '/(?<![\d.,])(?:\+\d{1,3}|\(?0)[\s.\-]?\d(?:[\s.\-()]{0,2}\d){7,10}(?!\d)|(?<!\d)1[89]00[\s.\-]?(?!(?:19|20)\d{2}(?!\d))\d(?:[\s.\-]?\d){3,5}(?!\d)/u';

    private const string CLOCK = '/(?<![\d:.,])([01]?\d|2[0-4])(?:\s?h\s?|:|\s?giờ\s)([0-5]\d)(?:\s?phút(?![\p{L}\p{M}]))?(?![\d:]|\s?(?:phút|giây))/iu';

    private const string CODE = '/(?<![\p{L}\d])(?!(?:US|USD|EUR|VND)\d|(?:[mck]?m|dm)[23](?![\p{L}\d]))[A-Za-z]{1,8}-?\d+[A-Za-z]{0,3}(?![\p{L}])/u';

    /** Names that hold a digit and state no figure. */
    private const string NAMES = '/(?<![\p{L}\d])(?:B2B|B2C|C2C|D2C|O2O|2D|3D|4D|5S|4G|5G|4K|8K|4P|7P|5W1H|CO2|SO2|NO2|H2O|H2|O2|N2|A3|A4|A5|MP3|MP4|(?<!\d\s)(?:[mck]?m|dm)[23])(?![\p{L}\d])/u';

    /** A number with no word behind it, as a price list has it. */
    private const string ALONE = '';

    /** A number bound to a word that is no unit («4 người»). */
    private const string BOUND = '~';

    /** A number before one of what it buys («2 triệu một bộ»), or before the end of its range. */
    private const string EACH = '/';

    /** A day and month, or a year. */
    private const string DATE = 'date';

    /**
     * What a date or a day only seems to hold: the number in «thứ hai», «mùng năm» or «tháng chín», which other words
     * may mean as a count, and the length of time in «30 tháng 4». A material holds a figure by it, but not surely
     * (unsupported(), $sure).
     */
    private const string SAID = '?';

    private const string SAID_MONTHS = 'month?';

    /** The day of «ngày 20 tháng này»: may be said as «20 tháng này», never a length of time for sure. */
    private const string SAID_NEAR = 'near?';

    /** A day or a month of «2 tháng 11 và 12», which may be either: holds loosely, never for sure. */
    private const string SAID_LISTED = 'list?';

    /** Hours written «8h» or «8 giờ»: a length of time, or the time of day 8:00. */
    private const string HOURS = 'h';

    /**
     * What a person has to read again in $texts, whose own material is $material, or what known() read of it for the
     * same $counts: each once per text, in the
     * order they stand. With $counts the small counts and the dates with words in them as well, for a text
     * made from another; with $sure those too that the material holds by a date alone (SAID).
     *
     * @param  string|Known  $material
     * @param  list<string>  $texts
     * @return list<PostFigure>
     */
    public static function unsupported(string|array $material, array $texts, bool $counts = false, bool $sure = false): array
    {
        $known = is_array($material) ? $material : self::known($material, $counts);
        $found = [];
        foreach ($texts as $place => $text) {
            $text = self::composed($text);
            if (! $counts && ! self::mayHold($text)) {
                continue;
            }
            $chars = mb_str_split($text);
            $figures = self::figures($text, $counts);
            if ($figures === null) {
                $found[] = new PostFigure(FigureKind::Number, trim(implode('', array_slice($chars, 0, self::WORDS_MAX))), $place);

                continue;
            }
            $seen = [];
            foreach ($figures as $figure) {
                if (($figure['counted'] && ! ($counts && $figure['count'])) || self::holds($figure, $known, $sure)) {
                    continue;
                }
                $words = trim(implode('', array_slice($chars, $figure['start'], min($figure['length'], self::WORDS_MAX))));
                if (! isset($seen[$words])) {
                    $seen[$words] = true;
                    $found[] = new PostFigure($figure['kind'], $words, $place);
                }
            }
        }

        return $found;
    }

    /**
     * The days, ranks, months and quarters that $from has in words, and names more often than $in does, in words
     * or digits; a date in digits names its day and its month. «mọi thứ hai bên cần» is among them: whether it means a day is for a person.
     *
     * @return list<string> the words as they stand in $from
     */
    public static function names(string $from, string $in): array
    {
        [$had, $has] = [self::namings($from), self::namings($in)];
        $words = [];
        foreach (SpokenNumbers::names(self::composed($from)) as $name) {
            if (! $name['digits'] && ($had[$name['name']] ?? 0) > ($has[$name['name']] ?? 0)) {
                $words[mb_strtolower($name['words'])] ??= $name['words'];
            }
        }

        return array_values($words);
    }

    /** @return array<string, int> how often a text names each day, month and quarter («month 9»); a date of day and month counts once, however often it is said */
    private static function namings(string $text): array
    {
        $text = self::composed($text);
        $names = array_count_values(array_column(SpokenNumbers::names($text), 'name'));
        $dates = [];
        foreach (self::figures($text, true) ?? [] as $figure) {
            $held = [];
            $date = null;
            foreach ([...$figure['parts'], ...$figure['also']] as [$value, $unit]) {
                if ($unit === self::DATE && preg_match('~\A(?:(\d+)/(\d+)|month (\d+)\z)~', $value, $m) === 1) {
                    $held[] = 'month '.($m[3] ?? $m[2]);
                    if (! isset($m[3])) {
                        $held[] = 'date '.$m[1];
                        $date = "{$m[1]}/{$m[2]}";
                    }
                }
            }
            if ($held !== []) {
                // «ngày» may stand before a date and be no part of it
                $said = SpokenNumbers::names(mb_substr($text, max(0, $figure['start'] - 5), $figure['length'] + min(5, $figure['start'])));
                $again = $date !== null && isset($dates[$date]);
                foreach (array_unique($held) as $name) {
                    $names[$name] = ($names[$name] ?? 0) + ($again ? 0 : 1) - (in_array($name, array_column($said, 'name'), true) ? 1 : 0);
                }
                $dates[$date ?? ''] = true;
            }
        }

        return $names;
    }

    /**
     * $text with every figure, count and number word blanked whose value $written has, whatever unit or word
     * stands behind either: «1,5 triệu đồng» of the AI is not the customer's own once «đồng» is gone. What is
     * left of a text the customer changed is the customer's own. An address with a path stays: an answer has
     * none but the customer's. So does a certificate, which vouches for nothing.
     */
    public static function blanked(string $text, string $written): string
    {
        $text = self::composed($text);
        $chars = mb_str_split($text);
        $known = self::known($written);
        $figures = self::figures($text);
        if ($figures === null || ! $known['read']) {
            return self::BLANK;
        }
        $kept = '';
        $from = 0;
        foreach ($figures as $figure) {
            $end = $figure['start'] + $figure['length'];
            if (! self::hasValue($figure, $known) || ($figure['kind'] === FigureKind::Contact && preg_match('~\A[/?#:][\p{L}\d]~u', implode('', array_slice($chars, $end, 2))) === 1)) {
                continue;
            }
            $kept .= implode('', array_slice($chars, $from, $figure['start'] - $from)).self::BLANK;
            $from = $end;
        }

        return $kept.implode('', array_slice($chars, $from));
    }

    /**
     * What a material holds: its values, each with the units it stands with, and its words; and whether it could be read.
     *
     * @return Known
     */
    public static function known(string $material, bool $named = false): array
    {
        $material = self::composed($material);
        $figures = self::figures($material, $named);
        $values = [];
        foreach ($figures ?? [] as $figure) {
            foreach ([...$figure['parts'], ...$figure['also']] as [$value, $unit]) {
                $values[$value][$unit] = true;
            }
        }

        $plain = self::read($material)[0];
        if ($named) {
            foreach (SpokenNumbers::names($plain) as ['name' => $name, 'digits' => $digits, 'number' => $inWords]) {
                [$kind, $number] = explode(' ', $name);
                if (! $digits || $kind === 'day' || $kind === 'date') {
                    $values[$name] = [self::BOUND => true, self::DATE => true];
                }
                if ($inWords) {
                    $values[$number][self::SAID] = true; // «thứ hai đến thứ sáu» holds the 6 of «thứ 2 – 6»
                }
            }
            // and «ngày 10 đến 20 tháng này» holds «10 đến 20 tháng này»
            preg_match_all('/(?<![\p{L}\p{M}\d])(?:ngày|mùng|mồng)\s+(\d{1,2})(?:(?:\s*[\-–—,]\s*|\s+(?:đến|tới|và)\s+)(?:hết\s+)?(?:(?:ngày|mùng|mồng)\s+)?(\d{1,2}))?\s+tháng\s+(?:này|sau|tới|trước)(?![\p{L}\p{M}])/iu', $plain, $near);
            foreach (array_filter([...$near[1], ...$near[2]]) as $day) {
                $values[(int) $day][self::SAID_NEAR] = true;
            }
            $left = $plain; // «30 tháng tư» may be a date or a length of time, «ngày 30 tháng tư» is the date alone
            foreach (self::take($left, '/(?<![\p{L}\p{M}\d.,\/])((?:ngày|mùng|mồng)\s+|)('.self::DAY_SAID.')\s+tháng\s+('.self::MONTH_SAID.')/iu') as [, $m]) {
                foreach (self::date('dm', [$m[0], $m[2], $m[3]]) as [$value, $unit]) {
                    $values[$value][$unit] = true;
                }
                if ($m[1] === '') {
                    $values[SpokenNumbers::number($m[2])][self::SAID_MONTHS] = true;
                }
            }
            // «2 tháng 11 và 12» may be two months or a day and a number, whichever the words around it say: both are held
            preg_match_all('/(?<![\p{L}\p{M}\d.,\/])(2|3|hai|ba)\s+tháng\s+(1[0-2]|0?[1-9])(?:,\s*|\s+và\s+)(1[0-2]|0?[1-9])(?![\p{L}\p{M}\d%]|[.,:\/]\d)/iu', $plain, $listed, PREG_SET_ORDER);
            foreach ($listed as [$all, $count, $first, $second]) {
                foreach (self::date('dm', [$all, $count, $first]) as [$value]) {
                    $values[$value][self::SAID_LISTED] = true;
                }
                $values[SpokenNumbers::number($count)][self::SAID_MONTHS] = true;
                foreach ([(int) $first, (int) $second] as $month) {
                    $values[$month][self::SAID_LISTED] = $values['month '.$month][self::SAID_LISTED] = true;
                }
            }
            $left = $plain; // «5 tháng chín» holds the 9 of «5 tháng 9», «trong tháng ba người» may be three men
            foreach (self::take($left, '/(?|\d\s+tháng\s+('.SpokenNumbers::MONTH.')|tháng\s+('.SpokenNumbers::MONTH.')(?=\s+(?:bên|người)(?![\p{L}\p{M}])))/iu') as [, $m]) {
                $values[SpokenNumbers::number($m[1])][self::SAID] = true;
            }
        }

        return ['values' => $values, 'words' => $plain, 'read' => $figures !== null];
    }

    /**
     * Whether what is known has a figure's name or a value of it, with any unit: «20-30%» for «30%», a whole
     * date for its year.
     *
     * @param  Figure  $figure
     * @param  Known  $known
     */
    private static function hasValue(array $figure, array $known): bool
    {
        foreach ([...$figure['parts'], ...$figure['also']] as [$value]) {
            if (isset($known['values'][$value])) {
                return true;
            }
        }

        return self::holds($figure, $known);
    }

    /**
     * Whether what is known holds a figure, by its name or every value of it with its unit. Nothing holds a
     * certificate or standard: it has neither. With $sure nothing is held by SAID, but the «30 tháng» of «30 tháng 4»
     * itself.
     *
     * @param  Figure  $figure
     * @param  Known  $known
     */
    private static function holds(array $figure, array $known, bool $sure = false): bool
    {
        if ($figure['pattern'] !== null) {
            // a name too long for a pattern is held by nothing
            return @preg_match($figure['pattern'], $known['words']) === 1;
        }
        foreach ($figure['parts'] as [$value, $unit]) {
            $units = $known['values'][$value] ?? [];
            $large = (float) $value >= 1_000;
            $holds = isset($units[$unit]) || match ($unit) {
                self::ALONE, self::BOUND, self::EACH => (! $sure && (isset($units[self::SAID]) || isset($units[self::SAID_LISTED]))) || isset($units[self::ALONE]) || isset($units[self::BOUND]) || isset($units[self::EACH])
                    // «từ 2015» is a year, «3/5» by itself a day; a word behind «3/5» makes it a share
                    || (isset($units[self::DATE]) && ($unit !== self::BOUND || ctype_digit($value)))
                    || ($unit !== self::BOUND && $large && isset($units['vnd'])),
                self::HOURS => isset($units['hour']),
                self::DATE => ! $sure && (isset($units[self::SAID]) || isset($units[self::SAID_LISTED])),
                'month' => ! $sure && (isset($units[self::SAID_MONTHS]) || isset($units[self::SAID_NEAR])),
                self::SAID_MONTHS => isset($units['month']),
                self::SAID => array_intersect_key($units, [self::ALONE => 1, self::BOUND => 1, self::EACH => 1, self::DATE => 1]) !== [] || (! $sure && isset($units[self::SAID_LISTED])),
                'vnd' => $large && isset($units[self::ALONE]),
                default => false,
            };
            // «mùng 5» may be said as «sáng 5», «sản phẩm thứ 20» as «sản phẩm số 20», «ngày 20 tháng này» as «20 tháng này»; a day of the week is by its name alone
            if (! $holds && ! $sure && preg_match('/\A(?:date (\d+)|day ([89]|\d\d))\z/', $value, $m) === 1) {
                $holds = array_intersect_key($known['values'][$m[2] ?? $m[1]] ?? [], [self::ALONE => 1, self::BOUND => 1, self::EACH => 1, self::SAID => 1, self::SAID_LISTED => 1, 'month' => 1, self::SAID_MONTHS => 1]) !== [];
            }
            if (! $holds) {
                return false;
            }
        }

        return $figure['parts'] !== [];
    }

    /**
     * Whether a text has anything a figure is made of: a digit, a number or share in words, an e-mail or website
     * address, a certificate. A cheap look, as reading a text for figures costs the same however short it is.
     */
    private static function mayHold(string $text): bool
    {
        $plain = self::read($text)[0];
        foreach (['/\p{N}|@|[\p{L}\d]\.\p{L}/u', self::CERTIFICATE, self::CERTIFIED, self::SHARE] as $pattern) {
            // a pattern that gives up says nothing: the text is read in full
            if (preg_match($pattern, $plain) !== 0) {
                return true;
            }
        }
        try {
            return SpokenNumbers::in($plain) !== [];
        } catch (RuntimeException) {
            return true;
        }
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
        foreach (mb_str_split(PostText::dotted($text)) as $i => $char) {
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
     * from the ones after it, so a phone number is never read as an amount. With $named the dates with words in
     * them too, and «thứ 7» by its name. Null when a pattern gave up.
     *
     * @return list<Figure>|null
     */
    private static function figures(string $text, bool $named = false): ?array
    {
        try {
            return self::inOrder($text, $named);
        } catch (RuntimeException) {
            return null;
        }
    }

    /** @return list<Figure> */
    private static function inOrder(string $text, bool $named): array
    {
        [$text, $places] = self::read($text);
        $left = $text;
        $found = [];
        $add = static function (FigureKind $kind, int $offset, string $words, array $parts, ?string $pattern = null, bool $counted = false, array $also = [], bool $count = false) use (&$found, $places): void {
            /**
             * @var list<array{string, string}> $parts
             * @var list<array{string, string}> $also
             */
            $start = $places[$offset];
            $found[$offset] = ['kind' => $kind, 'start' => $start, 'length' => $places[$offset + strlen($words) - 1] + 1 - $start, 'parts' => $parts, 'pattern' => $pattern, 'counted' => $counted, 'count' => $count, 'also' => $also];
        };
        $unit = self::unitPattern();

        foreach ([self::EMAIL, self::DOMAIN] as $pattern) {
            foreach (self::take($left, $pattern) as [$offset, $m]) {
                $name = preg_replace('/\Awww\./i', '', $m[0]) ?? $m[0];
                $name = preg_quote($name, '~').'(?![\p{L}\d\-@]|[._][\p{L}\d])~iu';
                // a mailbox behind a slash is one of two, a website may be a page of the one before it
                $add(FigureKind::Contact, $offset, $m[0], [], '~(?:'.($pattern === self::EMAIL ? '(?<=/)|' : '').PostText::ADDRESS_BEGINS.')'.$name);
            }
        }
        foreach ($named ? [...self::CALENDAR, ...self::DATES] : self::DATES as [$order, $pattern]) {
            foreach (self::take($left, str_replace('UNIT', $unit, $pattern)) as [$offset, $m]) {
                $dates = self::date($order, $m);
                if ($named && $order === 'qy') {
                    $dates[] = self::date('q', $m)[0];
                }
                if ($named && $order[0] === 'd' && preg_match('/\A(?:ngày\s+)?\d/iu', $m[0]) !== 1) {
                    $dates[] = [(string) SpokenNumbers::number($m[1]), self::SAID]; // «từ mồng ba đến mồng năm tháng giêng»
                }
                $add(FigureKind::Year, $offset, $m[0], array_slice($dates, 0, 1), also: $dates);
            }
        }
        foreach (self::take($left, self::PHONE) as [$offset, $m]) {
            $digits = (string) preg_replace('/\D+/', '', $m[0]);
            $add(FigureKind::Phone, $offset, $m[0], [['phone '.(preg_replace('/\A(?:84|0)(?=\d{8})/', '', $digits) ?? $digits), self::BOUND]]);
        }
        foreach ([self::STANDARD, self::CERTIFICATE, self::CERTIFIED] as $pattern) {
            foreach (self::take($left, $pattern) as [$offset, $m]) {
                $add($pattern === self::STANDARD ? FigureKind::Standard : FigureKind::Certificate, $offset, $m[0], []);
            }
        }
        self::take($left, self::NAMES);
        foreach (self::take($left, self::CLOCK) as [$offset, $m]) {
            // a material's «8:00» may be written «8h», its «8:30» «8 giờ rưỡi»
            $add(FigureKind::Amount, $offset, $m[0], [['at '.(int) $m[1].':'.$m[2], self::BOUND]], null, false, $m[2] === '00' || $m[2] === '30' ? [[(int) $m[1].($m[2] === '30' ? '.5' : ''), self::HOURS]] : []);
        }
        if ($named) {
            self::named($left, $unit, $add);
        }
        // a step's or part's own number and a line's own «2. » are places, not figures; a number that counts,
        // measures or prices something is one, whatever stands before it («mỗi phần 35k», «cách 2 ngày»)
        self::take($left, '/(?<!mỗi\s)(?<!một\s)(?<!each\s)(?<!every\s)(?<!per\s)(?<![\p{L}])'.self::NUMBERED.'\s'.self::PLACE.self::PLACE_ENDS
            .'|(?:^\s*'.self::ORDINAL.'\s|(?:ステップ|步骤)\s?)'.self::PLACE.'(?![%\/]|\s%|[.,]\d|\s?[\-–—]\s?\d)(?!'.self::SCALED.'|'.$unit.')'
            .'|第\s?'.self::PLACE.'\s?(?:章|步|部分|节|節|条|項|项|点|課|课|ステップ)'
            .'|^\s*\d{1,2}[.)](?=\s)/imu');
        // «tháng 5» the month; «mỗi tháng 5 khách» and «24 tháng 12 ngày» are not
        foreach (self::take($left, '/(?<!mỗi\s)(?<!một\s)(?<!hàng\s)(?<!hằng\s)(?<!\d\s)(?<![\p{L}])tháng\s+(0?[1-9]|1[0-2])(?![%\/\d]|\s%|[.,]\d)(?!'.self::SCALED.'|'.self::COUNTED.'|'.$unit.')/iu') as [$offset, $m]) {
            $add(FigureKind::Year, $offset, $m[0], self::date('m', $m));
        }
        $pairs = $left;
        foreach (self::take($left, '/'.self::PAIR.'(?:'.$unit.')?/iu') as [$offset, $m]) {
            [$first, $second] = [(int) $m['first'], (int) $m['second']];
            $own = self::unitName($m['unit'] ?? '') ?? self::noUnit($pairs, $offset + strlen($m[0]));
            // a word makes «3/5» a share; «20/11 tại Huế» and «3/5 đến 5/5» are none and stay days
            $own = $own === self::EACH || ($own === self::BOUND && $first >= $second) ? self::ALONE : $own;
            // no share is written «12/24»: two figures, where something is measured or counted
            $two = $own !== self::ALONE && $first > 1 && $second > $first && $second % $first === 0;
            $add($own === self::ALONE || $own === self::BOUND ? FigureKind::Number : FigureKind::Amount, $offset, $m[0], $two ? [[(string) $first, $own], [(string) $second, $own]] : [["{$first}/{$second}", $own]],
                also: $own === self::ALONE ? [["{$first}/{$second}", self::DATE]] : []);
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
        self::digits($left, $unit, $add, $named);
        foreach ($named ? self::take($text, SpokenNumbers::SPOKEN) : [] as [$offset, $m]) {
            $left = substr_replace($left, str_repeat("\x01", strlen($m[0])), $offset, strlen($m[0]));
        }
        self::words($left, $unit, $add, $named);
        ksort($found);

        return array_values($found);
    }

    /**
     * The days of the week, the ranks, the days of a month by themselves and the quarters in digits, and the months that need more than their number, by their
     * name. The number alone is kept for the material: «thứ 2 đến thứ 6» holds the 6 of «thứ 2 – 6 hằng tuần».
     *
     * @param  callable(FigureKind, int, string, list<array{string, string}>, string|null, bool, list<array{string, string}>=, bool=): void  $add
     */
    private static function named(string &$left, string $unit, callable $add): void
    {
        $day = '(?:0?[1-9]|[1-9]\d)(?![\d%]|[.,:\/]\d)';
        $date = '(?:0?[1-9]|[12]\d|3[01])(?![\d%]|[.,:\/]\d)';
        $ends = '(?:'.SpokenNumbers::DAYS_END.'|(?=\s+(?:Tết|âm|dương|tại|ở|này|tới|là|của|sắp|sau|trước|tháng\s+(?:này|sau|tới|trước))(?![\p{L}\p{M}])))';
        // «ngày 2 buổi», «ngày 2-3 lần», «trong ngày 5 tấn» are no day of the month; any other wording is read as one: at worst a hint too many
        $first = '(?:'.$ends.'|(?!'.self::COUNTED.'|'.self::SCALED.'|\s*(?:'.str_replace('?<unit>', '?:', $unit).')|'.self::THINGS.'))'
            .'(?!\s*(?:[\-–—~]|(?:đến|tới)\s)\s*\d++(?!'.$ends.'))';
        $dates = '(?:'.SpokenNumbers::DAYS_BETWEEN.$date.$ends.')*';
        foreach ([
            'day ' => '(?<![\p{L}\d])thứ\s+'.$day.'(?:'.SpokenNumbers::DAYS_BETWEEN.$day.SpokenNumbers::DAYS_END.')*',
            'date ' => '(?<![\p{L}\d])(?:(?:mùng|mồng)\s+'.$date.'|(?<!mỗi\s)(?<!một\s)(?<!(?<!giao\s|nhận\s|trả\s|đặt\s|gửi\s|lấy\s|cửa\s)hàng\s)(?<!hằng\s)(?<!\d\s)ngày\s+'.$date.$first.')'.$dates,
        ] as $kind => $pattern) {
            foreach (self::take($left, '/'.$pattern.'/iu') as [$offset, $m]) {
                preg_match_all('/\d+/', $m[0], $days);
                $numbers = array_map(static fn (string $number): string => self::value($number), $days[0]);
                $add(FigureKind::Number, $offset, $m[0], array_map(static fn (string $number): array => [$kind.$number, self::BOUND], $numbers), null, false, array_map(static fn (string $number): array => [$number, self::SAID], $numbers));
            }
        }
        $once = '(?<!mỗi\s)(?<!một\s)(?<!hàng\s)(?<!hằng\s)(?<!\d\s)(?<![\p{L}\d])';
        $month = '(?:0?[1-9]|1[0-2])(?![\d%]|[.,:\/]\d)';
        foreach (self::take($left, '/'.$once.'tháng\s+'.$month.'(?:'.SpokenNumbers::DAYS_BETWEEN.$month.SpokenNumbers::DAYS_END.')+/iu') as [$offset, $m]) {
            preg_match_all('/\d+/', $m[0], $months);
            $numbers = array_map(static fn (string $number): string => self::value($number), $months[0]);
            $add(FigureKind::Year, $offset, $m[0], array_map(static fn (string $number): array => ['month '.$number, self::DATE], $numbers), null, false, array_map(static fn (string $number): array => [$number, self::SAID], $numbers));
        }
        foreach (self::take($left, '/'.$once.'quý\s+([1-4])(?![\d\/%]|[.,]\d)(?!\s+lần(?![\p{L}\p{M}]))/iu') as [$offset, $m]) {
            $add(FigureKind::Year, $offset, $m[0], self::date('q', $m), null, false, [[$m[1], self::SAID]]);
        }
        foreach (self::take($left, '/'.$once.'tháng\s+(0?[1-9]|1[0-2])(?=\s+năm\s+(?:nay|ngoái|trước|sau|tới)(?![\p{L}\p{M}]))/iu') as [$offset, $m]) {
            $add(FigureKind::Year, $offset, $m[0], self::date('m', $m), null, false);
        }
    }

    /**
     * The dates that a date holds, itself first: a whole one its day and month, its month and its year too.
     *
     * @param  array<array-key, string>  $groups  the match of a pattern of DATES or CALENDAR
     * @return list<array{string, string}>
     */
    private static function date(string $order, array $groups): array
    {
        $of = ['w' => 0, 'd' => 0, 'm' => 0, 'q' => 0, 'y' => 0];
        foreach (str_split($order) as $i => $name) {
            $group = $groups[$i + 1] ?? '';
            if ($name === 'n') {
                $of['m'] = intdiv((int) strpos('JanFebMarAprMayJunJulAugSepOctNovDec', substr($group, 0, 3)), 3) + 1;
            } elseif ($group !== '') {
                // «3/5/24» is of this century, «3/5/98» of the last
                $of[$name] = SpokenNumbers::number($group) + ($name !== 'y' || strlen($group) > 2 ? 0 : ((int) $group < 50 ? 2_000 : 1_900));
            }
        }
        ['d' => $day, 'm' => $month, 'q' => $quarter, 'y' => $year] = $of;
        // «05/13/2026» can only have its month first
        if ($month > 12 && $day <= 12) {
            [$day, $month] = [$month, $day];
        }
        $behind = $year > 0 ? "/{$year}" : '';

        return array_map(static fn (string $date): array => [$date, self::DATE], array_values(array_unique([
            ...($of['w'] > 0 ? ["day {$of['w']}"] : []),
            ...($day > 0 ? ["{$day}/{$month}{$behind}", "{$day}/{$month}"] : []),
            ...($quarter > 0 ? ["quarter {$quarter}{$behind}"] : []),
            ...($month > 0 ? ["month {$month}{$behind}", "month {$month}"] : []),
            ...($year > 0 ? [(string) $year] : []),
        ])));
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
            if (preg_match('/\A(\d+)(\.5)?\z/', $value, $m) === 1 && (int) $m[1] <= 24) {
                $also[] = ["at {$m[1]}:".(isset($m[2]) ? '30' : '00'), self::BOUND];
            }
        }

        return [self::HOURS, $also];
    }

    /**
     * Numbers in digits, with the currency before them, the second number of a range or the others of a
     * measure («120 x 60 cm»), what multiplies them or follows as a part of them («3 trăm nghìn tỷ», «3tr5»,
     * «3 triệu 4», «1 triệu 200 nghìn», «1 triệu rưỡi», "2 and a half million", "$3M") and the unit.
     *
     * @param  callable(FigureKind, int, string, list<array{string, string}>, string|null, bool, list<array{string, string}>=, bool=): void  $add
     */
    private static function digits(string &$left, string $unit, callable $add, bool $named): void
    {
        $word = '(?:k|nghìn|ngàn|triệu|tr|tỷ|tỉ|thousand|million|billion)(?![\p{L}\d])|[千万億亿]';
        $scale = '(?<scale>'.$word.'|(?(<before>)[mb]n?(?![\p{L}\d])|(?!))|(?:triệu|tr|tỷ|tỉ)(?=\d{1,3}(?![\p{L}\d])))'
            // a number apart from its scale belongs to it only where nothing else can be counted by it
            .'(?<rest>(?<=triệu|tr|tỷ|tỉ)\d{1,3}|(?<=triệu|tỷ|tỉ|nghìn|ngàn)\s\d{1,3}(?=\h*(?:\R|\z|[;:!?)]|[.,](?!\d))|\s(?:một|mỗi)\s))?'
            .'(?<smaller>(?:(?<=tỷ|tỉ)\s\d{1,3}\s?triệu(?![\p{L}\d]))?(?:(?<=triệu|tr|tỷ|tỉ)\s\d{1,3}(?:\străm)?\s?(?:nghìn|ngàn|k)(?![\p{L}\d]))?)(?:\s?(?<over>'.$word.'))?';
        $pattern = '/(?:(?<before>US\$|[$€£¥₫]|(?<![\p{L}])(?:USD|EUR|VNĐ|VND))\s?)?(?<!\d)(?<!\d[.,])(?<first>'.self::NUMBER.')'
            .'(?<others>\s?(?:-|–|—|~|〜|(?<=\s)(?:đến|tới|to)(?=\s))\s?'.self::NUMBER.'|(?:\s?[x×]\s?'.self::NUMBER.'){1,3})?'
            .'(?<and>'.self::HALF.')?(?:\s?(?<tens>trăm|chục|hundred)(?![\p{L}\p{M}\d])(?:(?<fifty>'.self::HALF.')|(?<spoken>(?<=trăm)\s'.SpokenNumbers::BELOW_HUNDRED.'))?)?(?:\s?'.$scale.')?(?<half>'.self::HALF.')?(?:'.$unit.')?(?<more>'.self::HALF.')?/iu';
        $text = $left;
        $month = -1; // where the month of a «30 tháng 4» stands
        foreach (self::take($left, $pattern) as [$offset, $m]) {
            $after = $offset + strlen($m[0]);
            $tens = self::TENS[mb_strtolower($m['tens'] ?? '')] ?? 1;
            $scale = self::SCALES[mb_strtolower($m['scale'] ?? '')] ?? 1;
            // «5 nghìn tỷ»: the second scale multiplies the first
            $over = self::SCALES[mb_strtolower($m['over'] ?? '')] ?? 1;
            $last = $over > 1 ? $over : $scale;
            $scale *= $over;
            $rest = trim($m['rest'] ?? '');
            preg_match_all('/(\d+)(\străm)?\s?(\p{L}+)/iu', $m['smaller'] ?? '', $smaller, PREG_SET_ORDER);
            $more = (($m['and'] ?? '').($m['fifty'] ?? '') === '' ? 0 : $tens * $scale / 2) + (($m['half'] ?? '').($m['more'] ?? '') === '' ? 0 : $last / 2) + (int) $rest * $scale / 10 ** strlen($rest)
                + array_sum(array_map(static fn (array $part): int => (int) $part[1] * ($part[2] === '' ? 1 : 100) * (self::SCALES[mb_strtolower($part[3])] ?? 0), $smaller))
                + (SpokenNumbers::value(explode(' ', trim(mb_strtolower($m['spoken'] ?? '')))) ?? 0) * $scale;
            $name = self::unitName($m['unit'] ?? '') ?? self::unitName($m['before'] ?? '');
            preg_match_all('/'.self::NUMBER.'/u', $m['others'] ?? '', $others);
            $numbers = [$m['first'], ...$others[0]];
            $own = $name ?? self::noUnit($text, $after);
            $values = array_map(static fn (string $n): string => self::value($n, $tens * $scale), $numbers);
            if ($more > 0) {
                $values[] = self::plain((float) array_pop($values) + $more);
            }
            $also = [];
            if ($name === 'hour') {
                [$own, $also] = self::hours($values, $m['unit'] ?? '');
            }
            if ($named && $name === 'month' && preg_match('/\A\d{1,2}(?:\s?(?:-|–|—|đến|tới)\s?\d{1,2})?\s+tháng\z/iu', $m[0]) === 1 && self::isDated($text, $after, $unit)) {
                $own = self::SAID_MONTHS;
                $month = $after + (int) strspn($text, " \t\r\n", $after);
            }
            // «30-4» runs backwards, «2-9» stands behind a feast: a day and month, and no range; so may be the 10 of «10-12/9»
            if ($named && $name === null && $scale === 1 && $tens === 1 && ($offset === $month || (preg_match('/\A(0?[1-9]|[12]\d|3[01])(?:\s?[\-–]\s?(0?[1-9]|1[0-2]))?\z/u', $m[0], $pair) === 1
                && (isset($pair[2]) ? (int) $pair[1] > (int) $pair[2] || preg_match('/(?:lễ|dịp|mừng|khánh)\s\z/iu', substr($text, 0, $offset)) === 1 : preg_match('/\G\s?(?:[\-–—]|đến\s|tới\s)\s?\x01/u', $text, offset: $after) === 1)))) {
                $own = self::SAID;
            }
            $parts = array_map(static fn (string $value): array => [$value, $own], $values);
            $isYear = $tens * $scale === 1 && $name === null && array_filter($numbers, static fn (string $n): bool => preg_match('/\A(?:19|20)\d{2}\z/', $n) !== 1) === [];
            if ($isYear) {
                $also = array_map(static fn (string $value): array => [$value, self::DATE], $values);
            }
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
            $add($kind, $offset, rtrim($m[0]), $parts, null, $counted, $also, $counted);
        }
    }

    /**
     * Numbers in Vietnamese or English words.
     *
     * @param  callable(FigureKind, int, string, list<array{string, string}>, string|null, bool, list<array{string, string}>=, bool=): void  $add
     */
    private static function words(string $left, string $unit, callable $add, bool $named): void
    {
        foreach (SpokenNumbers::in($left, $named) as ['words' => $spoken, 'start' => $from, 'end' => $end, 'years' => $isYears]) {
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
            if ($named && $name === 'month' && $value >= 10 && $value <= 31 && (self::isDated($left, $end, $unit) || preg_match('/\G\s+\x01/', $left, offset: $end) === 1)) {
                $name = self::SAID_MONTHS;
            }
            $figure = $states ? $value > 0 : ($name !== null ? $value > 1 : $value > self::COUNT_MAX);
            // below that it is a count or an article: kept for the material, never a figure of an answer
            [$own, $also] = $name === 'hour' ? self::hours([self::plain($value)], $written) : [$name ?? ($value < 1_000 ? self::BOUND : self::noUnit($left, $end)), []];
            // the «ten» of «{{ten_khach}}» is no ten
            $inName = ($from > 0 && in_array($left[$from - 1], ['_', '{'], true)) || in_array($left[$end] ?? '', ['_', '}'], true);
            $count = ! $figure && $name === null && $value >= 2 && ! $inName && (preg_match('/\G'.self::COUNTED.'/iu', $left, offset: $end) === 1
                || ! ($spoken === ['năm'] || $spoken === ['chín'] || ($spoken === ['ba'] && preg_match('/\G'.self::NO_THREE.'/iu', $left, offset: $end) === 1)));
            $add($kind, $from, substr($left, $from, $end - $from), [[self::plain($value), $own]], null, ! $figure, $also, $count);
        }
    }

    /** Whether a month follows the «30 tháng» that ends at $after: then it may be a day of that month. */
    private static function isDated(string $text, int $after, string $unit): bool
    {
        return preg_match('/\G\s+(?!'.self::MONTHS_LISTED.'|một|tư\s+(?:vấn|nhân|duy|liệu|cách|thế|pháp)(?![\p{L}\p{M}]))'.self::MONTH_SAID.str_replace('UNIT', $unit, self::MEASURES_NOTHING).'/iu', $text, offset: $after) === 1;
    }

    /** ALONE, EACH before one of what a price buys or the end of a range («2 triệu đến 3 triệu đồng»), or BOUND to another word that follows the number that ends at $end. */
    private static function noUnit(string $text, int $end): string
    {
        // what was taken out was a word («1.500 chứng nhận»)
        return preg_match('/\G\s?(?:(?<each>(?:một|mỗi|per|each|an?)\s|(?:đến|tới|to)\s\d)|[\p{L}\x01])/iu', $text, $m, 0, $end) !== 1 ? self::ALONE : (isset($m['each']) ? self::EACH : self::BOUND);
    }

    /** A unit after a number, by its name in the pattern `unit`: letters end at a letter or digit, signs and Japanese or Chinese ones anywhere. */
    private static function unitPattern(): string
    {
        // the same for every text and every site: built once, as a check reads thousands of passages
        static $pattern = null;
        if (is_string($pattern)) {
            return $pattern;
        }
        $spelled = array_merge(...array_values(self::UNITS));
        usort($spelled, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $quoted = static fn (array $units): string => implode('|', array_map(static fn (string $unit): string => match (true) {
            in_array($unit, self::CASED, true) => '(?-i:'.$unit.')',
            // «năm đồng nghiệp» are five colleagues, not five đồng
            $unit === 'đồng' => 'đồng(?!\s(?:nghiệp|đội|hồ|phục|minh|chí|hương|xu|bằng|tác giả)(?![\p{L}\p{M}]))',
            default => str_replace(' ', '\s', preg_quote($unit, '/')),
        }, array_filter($units, is_string(...))));
        $letters = array_filter($spelled, static fn (string $unit): bool => preg_match('/[\p{sc:Latin}\d]\z/u', $unit) === 1);

        return $pattern = '\s?(?<unit>(?:'.$quoted($letters).')(?![\p{L}\p{M}\d²³])|'.$quoted(array_diff($spelled, $letters)).')';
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

    /** The pattern that finds the same code in a text, spaces, hyphens and case aside. */
    private static function sameName(string $name): string
    {
        preg_match_all('/\p{L}+|\d+|[^\p{L}\d\s\-]/u', $name, $parts);

        return '/(?<![\p{sc:Latin}\d])'.implode('[\s\-]*', array_map(static fn (string $part): string => preg_quote($part, '/'), $parts[0])).'(?![\p{sc:Latin}\d])/iu';
    }

    /** A number as its value times $scale: thousands marks dropped, the decimals after a point, no idle zeros. */
    private static function value(string $number, int|float $scale = 1): string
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
     *
     * @return list<array{int, array<array-key, string>}>
     *
     * @throws RuntimeException when the pattern gives up on the text
     */
    private static function take(string &$left, string $pattern): array
    {
        $taken = [];
        if (preg_match_all($pattern, $left, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException(preg_last_error_msg());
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
