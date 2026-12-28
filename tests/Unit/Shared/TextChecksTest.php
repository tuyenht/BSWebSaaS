<?php

declare(strict_types=1);

use App\Modules\Shared\Ai\Checks\CheckCode;
use App\Modules\Shared\Ai\Checks\CheckCriterion;
use App\Modules\Shared\Ai\Checks\CheckFinding;
use App\Modules\Shared\Ai\Checks\CheckInput;
use App\Modules\Shared\Ai\Checks\CheckScore;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Checks\TextChecks;
use App\Modules\Shared\Ai\Checks\TextMeasure;

/*
 * The checks of a text that need no model: every rule passing, failing and at its edge, in Vietnamese, English
 * and Japanese, and the score made of the findings alone.
 */

function checkPassage(string $text, PassageKind $kind = PassageKind::Paragraph, int $level = 0, array $links = [], int $pictures = 0): Passage
{
    return new Passage('0', 'mark', $kind, $text, level: $level, links: $links, pictures: $pictures);
}

function checkHeading(string $text, int $level = 2): Passage
{
    return checkPassage($text, PassageKind::Heading, $level);
}

/** @return list<CheckFinding> the findings of these codes alone */
function checkFound(CheckInput $input, CheckCode ...$codes): array
{
    return array_values(array_filter(TextChecks::findings($input), fn (CheckFinding $finding): bool => in_array($finding->code, $codes, true)));
}

/** A sentence of $n words (Latin) without its full stop. */
function checkWords(int $n, string $word = 'gạo'): string
{
    return implode(' ', array_fill(0, $n, $word));
}

it('asks for the whole keyword in the opening and in one heading', function (string $language, string $keyword, string $opening, string $heading, string $near): void {
    $codes = [CheckCode::KeywordNotInOpening, CheckCode::KeywordNotInHeading];
    $good = new CheckInput($language, [checkHeading($heading), checkPassage($opening)], $keyword);
    $bad = new CheckInput($language, [checkHeading($near), checkPassage($near), checkPassage($opening)], $keyword);

    expect(checkFound($good, ...$codes))->toBe([])
        ->and(checkFound($bad, ...$codes))->toEqual([new CheckFinding(CheckCode::KeywordNotInOpening, 1), new CheckFinding(CheckCode::KeywordNotInHeading)]);
})->with([
    'vi, capitals and a comma' => ['vi', 'gia công cơ khí', 'Dịch vụ GIA CÔNG CƠ KHÍ, giao nhanh.', 'Gia công cơ khí là gì?', 'Gia công chi tiết cơ khí'],
    'vi, never without its marks' => ['vi', 'cơ khí', 'Xưởng cơ khí của chúng tôi.', 'Cơ khí', 'Xưởng co khi'],
    'en, not inside a longer word' => ['en', 'art', 'The art of steel.', 'Art', 'Start a party'],
    'en, two spaces and a curly mark' => ['en', "miller's tools", 'Our Miller’s  tools last.', 'Miller’s tools', 'Miller tools'],
    'ja, inside a run of letters' => ['ja', '金属加工', '当社の金属加工は速いです。', '金属加工とは', '金属の加工'],
    'ja, Latin letters beside kanji' => ['ja', 'SUS304', '当社はＳＵＳ３０４を加工します。', 'SUS304の加工', 'SUS3040の加工'],
]);

it('asks nothing about a keyword that is not given', function (?string $keyword): void {
    expect(checkFound(new CheckInput('vi', [checkPassage('Xin chào.')], $keyword), CheckCode::KeywordNotInOpening, CheckCode::KeywordNotInHeading))->toBe([]);
})->with([null, '', ' ', '—']);

it('finds a text without an opening', function (): void {
    expect(checkFound(new CheckInput('vi', [checkHeading('Cơ khí')], 'cơ khí'), CheckCode::KeywordNotInOpening))
        ->toEqual([new CheckFinding(CheckCode::KeywordNotInOpening)]);
});

it('counts a keyword as repeated only above its share, and names the surplus where it stands', function (): void {
    // 200 words, a keyword of two: 2.5% is 5 words, so two times fit (2%) and three do not (3%)
    $text = static fn (int $times): array => [checkPassage(implode(' ', array_fill(0, $times, 'cơ khí')).' '.checkWords(198 - 2 * $times)), checkPassage('cơ khí')];

    expect(checkFound(new CheckInput('vi', $text(1), 'cơ khí'), CheckCode::KeywordRepeated))->toBe([])
        ->and(checkFound(new CheckInput('vi', $text(3), 'cơ khí'), CheckCode::KeywordRepeated))->toEqual([
            new CheckFinding(CheckCode::KeywordRepeated, 0, ['times' => 4, 'extra' => 1, 'share' => 4.0]),
            new CheckFinding(CheckCode::KeywordRepeated, 1, ['times' => 4, 'extra' => 1, 'share' => 4.0]),
        ]);
});

it('holds a keyword at exactly its share for fine', function (): void {
    // 400 words, five times a keyword of two words: 2.5%
    $at = checkPassage(implode(' ', array_fill(0, 5, 'steel parts')).' '.checkWords(390, 'x'));
    $over = checkPassage(implode(' ', array_fill(0, 6, 'steel parts')).' '.checkWords(388, 'x'));

    expect(checkFound(new CheckInput('en', [$at], 'steel parts'), CheckCode::KeywordRepeated))->toBe([])
        ->and(checkFound(new CheckInput('en', [$over], 'steel parts'), CheckCode::KeywordRepeated))->toHaveCount(1);
});

it('never calls the opening and one heading a repetition in a short text', function (string $language, string $keyword): void {
    $input = new CheckInput($language, [checkHeading($keyword), checkPassage($keyword)], $keyword);

    expect(checkFound($input, CheckCode::KeywordRepeated, CheckCode::KeywordNotInOpening, CheckCode::KeywordNotInHeading))->toBe([]);
})->with([['vi', 'gia công cơ khí'], ['en', 'steel parts'], ['ja', '金属加工']]);

it('finds a text thin below four fifths of what was asked', function (string $language, string $text): void {
    $input = static fn (int $asked): CheckInput => new CheckInput($language, [checkPassage($text)], asked: $asked);

    expect(checkFound($input(100), CheckCode::TooThin))->toBe([])
        ->and(checkFound($input(101), CheckCode::TooThin))->toEqual([new CheckFinding(CheckCode::TooThin, null, ['words' => 80, 'asked' => 101])])
        ->and(checkFound(new CheckInput($language, [checkPassage($text)]), CheckCode::TooThin))->toBe([]);
})->with([
    'vi' => ['vi', checkWords(80)],
    'en' => ['en', checkWords(80, 'steel')],
    'ja, a character is a word' => ['ja', str_repeat('鉄', 80).'。'],
]);

it('wants a short answer behind every heading of the highest level', function (string $language, callable $text, array $numbers): void {
    [$least, $most, $unit] = $numbers;
    $found = static fn (int $length): array => checkFound(new CheckInput($language, [checkHeading('A'), checkPassage(''), checkPassage($text($length)), checkHeading('B', 3), checkPassage($text(1))]), CheckCode::SectionWithoutAnswer);

    expect($found($least))->toBe([])->and($found($most))->toBe([])
        ->and($found($least - 1))->toEqual([new CheckFinding(CheckCode::SectionWithoutAnswer, 0, [$unit => $least - 1, 'least' => $least, 'most' => $most])])
        ->and($found($most + 1))->toEqual([new CheckFinding(CheckCode::SectionWithoutAnswer, 0, [$unit => $most + 1, 'least' => $least, 'most' => $most])]);
})->with([
    'vi' => ['vi', fn (int $n): string => checkWords($n), [20, 60, 'words']],
    'en' => ['en', fn (int $n): string => checkWords($n, 'steel'), [20, 60, 'words']],
    'ja' => ['ja', fn (int $n): string => str_repeat('鉄', $n), [50, 160, 'characters']],
]);

it('takes a heading, a picture, a table or the end behind a heading for no answer', function (?Passage $next): void {
    $passages = [checkHeading('A'), ...($next === null ? [] : [$next])];

    expect(checkFound(new CheckInput('vi', $passages), CheckCode::SectionWithoutAnswer)[0] ?? null)
        ->toEqual(new CheckFinding(CheckCode::SectionWithoutAnswer, 0, ['words' => 0, 'least' => 20, 'most' => 60]));
})->with([
    'nothing' => [null],
    'a lower heading' => [checkHeading(checkWords(30), 3)],
    'a picture' => [checkPassage('', PassageKind::Picture, pictures: 1)],
    'a table' => [checkPassage(checkWords(30), PassageKind::Table)],
]);

it('measures the title and description for Google', function (string $letter): void {
    $codes = [CheckCode::SeoTitleMissing, CheckCode::SeoTitleTooLong, CheckCode::SeoDescriptionMissing, CheckCode::SeoDescriptionTooLong];
    $found = static fn (?string $title, ?string $description): array => checkFound(new CheckInput('vi', [], seoTitle: $title, seoDescription: $description), ...$codes);

    expect($found(str_repeat($letter, 60), str_repeat($letter, 160)))->toBe([])
        ->and($found(null, null))->toBe([])
        ->and($found(str_repeat($letter, 61), str_repeat($letter, 161)))->toEqual([
            new CheckFinding(CheckCode::SeoTitleTooLong, null, ['characters' => 61, 'most' => 60]),
            new CheckFinding(CheckCode::SeoDescriptionTooLong, null, ['characters' => 161, 'most' => 160]),
        ])
        ->and($found('', "\u{00A0}"))->toEqual([new CheckFinding(CheckCode::SeoTitleMissing), new CheckFinding(CheckCode::SeoDescriptionMissing)]);
})->with(['ệ', 'a', '鉄']);

it('finds a long address and a year in one', function (string $address, array $found): void {
    expect(checkFound(new CheckInput('vi', [], address: $address), CheckCode::AddressTooLong, CheckCode::AddressHoldsYear))->toEqual($found);
})->with([
    'short' => ['gia-cong-co-khi', []],
    'at the edge' => [str_repeat('a', 45), []],
    'over it' => [str_repeat('a', 46), [new CheckFinding(CheckCode::AddressTooLong, null, ['characters' => 46, 'most' => 45])]],
    'a year at the end' => ['bang-gia-2026', [new CheckFinding(CheckCode::AddressHoldsYear, null, ['year' => 2026])]],
    'a year alone' => ['2026', [new CheckFinding(CheckCode::AddressHoldsYear, null, ['year' => 2026])]],
    'a year after a month' => ['tin-tuc-12-2025', [new CheckFinding(CheckCode::AddressHoldsYear, null, ['year' => 2025])]],
    'the name of a standard' => ['chung-nhan-iso-9001-2015', []],
    'a product code' => ['may-cnc-x2026', []],
    'a longer number' => ['don-hang-20261', []],
    'before the years' => ['tu-1975', []],
    'a number of things' => ['khoa-hoc-2000-tu-vung', []],
    'a length of time' => ['2000-nam-lich-su', []],
    'a year behind its word' => ['bang-gia-nam-2026-moi', [new CheckFinding(CheckCode::AddressHoldsYear, null, ['year' => 2026])]],
    'a year before its word' => ['the-2026-year-in-steel', [new CheckFinding(CheckCode::AddressHoldsYear, null, ['year' => 2026])]],
    'a word that only ends like it' => ['cong-ty-vietnam-2026-moi', []],
    'a year at the start' => ['2026-bang-gia', [new CheckFinding(CheckCode::AddressHoldsYear, null, ['year' => 2026])]],
]);

it('counts the links to the same website', function (): void {
    $links = ['/dich-vu', 'https://Shop.example/a?b', 'http://shop.example', 'gioi-thieu', '#muc-2', '//other.example/x', 'https://other.example/', 'mailto:a@shop.example', 'tel:0900', ''];
    $passages = [checkPassage('a', links: $links), checkPassage('b', links: ['/lien-he'])];

    expect(TextChecks::innerLinks($passages, ['shop.example']))->toBe(5)
        ->and(TextChecks::innerLinks($passages, []))->toBe(3)
        ->and(checkFound(new CheckInput('vi', $passages, innerLinks: 0), CheckCode::NoInnerLink))->toEqual([new CheckFinding(CheckCode::NoInnerLink)])
        ->and(checkFound(new CheckInput('vi', $passages, innerLinks: 1), CheckCode::NoInnerLink))->toBe([])
        ->and(checkFound(new CheckInput('vi', $passages), CheckCode::NoInnerLink))->toBe([]);
});

it('names the passages with figures the material does not hold', function (string $language, string $material, string $held, string $added): void {
    $passages = [checkPassage($held), checkPassage($added)];
    $found = static fn (?string $material): array => checkFound(new CheckInput($language, $passages, material: $material), CheckCode::FigureWithoutSource);

    expect($found($material))->toEqual([new CheckFinding(CheckCode::FigureWithoutSource, 1, ['figures' => 2])])
        ->and($found($material."\n".$added))->toBe([])
        ->and($found(null))->toBe([]);
})->with([
    'vi' => ['vi', 'Bảo hành 24 tháng.', 'Chúng tôi bảo hành 24 tháng.', 'Giảm 30% cho đơn từ 500 kg.'],
    'en' => ['en', 'A warranty of 24 months.', 'We give 24 months.', 'Save 30% on orders of 500 kg.'],
    'ja' => ['ja', '保証は24ヶ月です。', '24ヶ月の保証。', '30%引き、500kgから。'],
]);

it('finds long sentences and long paragraphs', function (string $language, callable $text, string $stop, int $sentence, int $paragraph, string $unit): void {
    $found = static fn (CheckCode $code, string $text, PassageKind $kind = PassageKind::Paragraph): array => checkFound(new CheckInput($language, [checkPassage($text, $kind)]), $code);

    // the mark that ends a sentence is no part of its length
    expect($found(CheckCode::LongSentence, $text($sentence).$stop.$text($sentence).$stop))->toBe([])
        ->and($found(CheckCode::LongSentence, $text($sentence + 1).$stop.$text(9).$stop."\n".$text($sentence + 3)))
        ->toEqual([new CheckFinding(CheckCode::LongSentence, 0, ['sentences' => 2, $unit => $sentence + 3, 'most' => $sentence])])
        ->and($found(CheckCode::LongParagraph, $text($paragraph)."\n".$text($paragraph)))->toBe([])
        ->and($found(CheckCode::LongParagraph, $text($paragraph)."\n".$text($paragraph + 1), PassageKind::List))
        ->toEqual([new CheckFinding(CheckCode::LongParagraph, 0, ['paragraphs' => 1, $unit => $paragraph + 1, 'most' => $paragraph])]);
    foreach ([PassageKind::Table, PassageKind::Heading, PassageKind::Label, PassageKind::Other] as $kind) {
        expect([...$found(CheckCode::LongSentence, $text($paragraph + 9), $kind), ...$found(CheckCode::LongParagraph, $text($paragraph + 9), $kind)])->toBe([]);
    }
})->with([
    'vi' => ['vi', fn (int $n): string => checkWords($n), '. ', 30, 60, 'words'],
    'en' => ['en', fn (int $n): string => checkWords($n, 'steel'), '! ', 30, 60, 'words'],
    'ja' => ['ja', fn (int $n): string => str_repeat('鉄', $n), '。', 80, 160, 'characters'],
    'zh' => ['zh-CN', fn (int $n): string => str_repeat('铁', $n), '。', 80, 160, 'characters'],
]);

it('ends a sentence where a reader does', function (string $text, array $sentences): void {
    expect(array_map(trim(...), TextMeasure::sentences($text)))->toBe($sentences);
})->with([
    'marks and brackets' => ['Anh nói: “Được!” Rồi đi… Thật?', ['Anh nói: “Được', 'Rồi đi', 'Thật']],
    'a decimal and an address' => ['Dày 3.5 mm. Xem abc.vn/a nhé', ['Dày 3.5 mm', 'Xem abc.vn/a nhé']],
    'full width' => ['速いです。「安い！」と言う？はい', ['速いです', '「安い', 'と言う', 'はい']],
    'narrow marks in Japanese' => ['安い!早い!うまい?はい', ['安い', '早い', 'うまい', 'はい']],
    'marks alone' => ['... — !!', []],
    'nothing' => ['', []],
]);

it('finds phrases that say nothing', function (string $language, string $text, int $count): void {
    expect(checkFound(new CheckInput($language, [checkPassage('A'), checkPassage($text)]), CheckCode::StockPhrase))
        ->toEqual($count === 0 ? [] : [new CheckFinding(CheckCode::StockPhrase, 1, ['phrases' => $count])]);
})->with([
    'vi' => ['vi', 'Trong thời đại hiện nay, không thể phủ nhận vai trò của thép.', 2],
    'vi, plain words' => ['vi', 'Thời đại nào cũng cần thép tốt.', 0],
    'en, a curly mark' => ['en-GB', 'In today’s digital age, look no further.', 2],
    'en, inside a longer word' => ['en', 'It delve intox.', 0],
    'ja has no list' => ['ja', '不可欠です。', 0],
]);

it('leaves a stock phrase that is the keyword itself', function (): void {
    $input = static fn (?string $keyword): CheckInput => new CheckInput('vi', [checkPassage('Giải pháp toàn diện cho kho.')], $keyword);

    expect(checkFound($input('giải pháp toàn diện'), CheckCode::StockPhrase))->toBe([])
        ->and(checkFound($input('kho'), CheckCode::StockPhrase))->toHaveCount(1);
});

it('hears four sentences of one length in a row', function (string $language, callable $sentence, array $even, array $uneven): void {
    $found = static fn (array ...$paragraphs): array => checkFound(new CheckInput($language, array_map(static fn (array $lengths): Passage => checkPassage(implode('', array_map($sentence, $lengths))), $paragraphs)), CheckCode::EvenRhythm);

    expect($found($even))->toEqual([new CheckFinding(CheckCode::EvenRhythm, 0, ['sentences' => 4])])
        ->and($found(array_slice($even, 1)))->toBe([])
        ->and($found($uneven))->toBe([])
        // across paragraphs, named where most of them stand
        ->and($found([$even[0]], array_slice($even, 1)))->toEqual([new CheckFinding(CheckCode::EvenRhythm, 1, ['sentences' => 4])]);
})->with([
    // 11 is a tenth over 10 and 9 a tenth under it; 12 is not
    'vi' => ['vi', fn (int $n): string => checkWords($n).'. ', [9, 11, 10, 9], [9, 12, 9, 11]],
    'en' => ['en', fn (int $n): string => checkWords($n, 'steel').'. ', [18, 22, 20, 19], [18, 23, 18, 20]],
    'ja' => ['ja', fn (int $n): string => str_repeat('鉄', $n).'。', [18, 22, 20, 19], [18, 23, 18, 20]],
]);

it('ends a rhythm at a heading, a list and a very short sentence', function (Passage $between): void {
    $two = checkPassage(checkWords(10).'. '.checkWords(10).'.');

    expect(checkFound(new CheckInput('vi', [$two, $between, $two]), CheckCode::EvenRhythm))->toBe([])
        ->and(checkFound(new CheckInput('vi', [$two, checkPassage(''), $two]), CheckCode::EvenRhythm))->toHaveCount(1);
})->with([
    'a heading' => [checkHeading('A')],
    'a list' => [checkPassage(checkWords(10), PassageKind::List)],
    'a short sentence' => [checkPassage('Vâng.')],
]);

it('wants about one picture for 400 words, and words for the cover', function (int $words, int $wanted): void {
    $found = static fn (?int $pictures): array => checkFound(new CheckInput('vi', [checkPassage(checkWords($words))], pictures: $pictures), CheckCode::TooFewPictures);

    expect($found($wanted))->toBe([])->and($found(null))->toBe([])
        ->and($found($wanted - 1))->toEqual([new CheckFinding(CheckCode::TooFewPictures, null, ['pictures' => $wanted - 1, 'wanted' => $wanted])]);
})->with([[10, 1], [599, 1], [600, 2], [1200, 3]]);

it('wants a description for a cover that is there', function (?string $description, int $count): void {
    expect(checkFound(new CheckInput('vi', [], coverDescription: $description), CheckCode::CoverWithoutDescription))->toHaveCount($count);
})->with([[null, 0], ['', 1], ["\u{200B} ", 1], ['Xưởng tiện', 0]]);

it('scores a text from its findings alone', function (): void {
    $of = static fn (CheckCode $code, int $times): array => array_fill(0, $times, new CheckFinding($code, 0));

    expect(CheckScore::of([]))->toBe(10)
        ->and(CheckScore::of($of(CheckCode::LongSentence, 1)))->toBe(9)
        ->and(CheckScore::of([...$of(CheckCode::FigureWithoutSource, 1), ...$of(CheckCode::StockPhrase, 2)]))->toBe(6)
        ->and(CheckScore::of($of(CheckCode::TooThin, 4)))->toBe(0)
        ->and(CheckScore::byCriterion([...$of(CheckCode::FigureWithoutSource, 1), ...$of(CheckCode::LongSentence, 11), ...$of(CheckCode::TooThin, 1)]))
        ->toBe(['trust' => 8, 'cite' => 10, 'read' => 0, 'fact' => 8, 'aivoice' => 10]);
});

it('has points for every code, and none that cost nothing', function (CheckCode $code): void {
    expect(CheckScore::points($code))->toBeGreaterThan(0);
})->with(CheckCode::cases());

it('gives one text the same findings and score every time', function (): void {
    $input = new CheckInput('vi', [checkHeading('Thép'), checkPassage(checkWords(70).' 30%.')], 'inox', 900, 'T', str_repeat('m', 170), 'gia-2026', 0, '', 0, '');
    $first = TextChecks::findings($input);

    expect(TextChecks::findings($input))->toEqual($first)->and(count($first))->toBeGreaterThan(9)
        ->and(CheckScore::of(TextChecks::findings($input)))->toBe(CheckScore::of($first))
        ->and(array_column(CheckCriterion::cases(), 'value'))->toBe(['intent', 'trust', 'cite', 'read', 'struct', 'fact', 'aivoice']);
});

it('reads broken text and an empty one without failing', function (): void {
    expect(TextChecks::findings(new CheckInput('vi', [checkPassage("Th\xE9p tốt.")], "th\xE9p")))->toBeArray()
        ->and(TextChecks::findings(new CheckInput('vi', [])))->toBe([]);
});

it('stays quick on a text of 262,144 bytes', function (string $text): void {
    $start = hrtime(true);
    TextChecks::findings(new CheckInput('vi', [checkPassage(substr(str_repeat($text, (int) ceil(262_144 / strlen($text))), 0, 262_144))], 'cơ khí', 900));

    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with([
    'prose' => ['Xưởng cơ khí của chúng tôi nhận tiện, phay và hàn theo bản vẽ. '],
    'dots' => ['.'], 'dots and letters' => ['.a'], 'brackets' => ['.)'], 'spaces' => [' '], 'one word' => ['a'], 'full-width stops' => ['。'],
]);

it('leaves the keyword of the opening and of one heading when it names the surplus', function (): void {
    $input = new CheckInput('vi', [checkPassage('Cơ khí và cơ khí.'), checkHeading('Cơ khí')], 'cơ khí');

    expect(checkFound($input, CheckCode::KeywordRepeated))->toEqual([new CheckFinding(CheckCode::KeywordRepeated, 0, ['times' => 3, 'extra' => 1, 'share' => 85.7])]);
});

it('counts no invisible character and a letter with its marks as one', function (): void {
    $passages = [checkHeading("cơ\u{200B} khí"), checkPassage("Xưởng cơ kh\u{00AD}í.")];
    // «ệ» in three code points
    $title = str_repeat("e\u{0323}\u{0302}", 60);

    expect(checkFound(new CheckInput('vi', $passages, 'cơ khí', seoTitle: $title), CheckCode::KeywordNotInOpening, CheckCode::KeywordNotInHeading, CheckCode::SeoTitleTooLong))->toBe([]);
});

it('finds a Korean phrase with a particle written onto it', function (): void {
    $input = new CheckInput('ko', [checkHeading('금속 가공은'), checkPassage('SUS304를 쓰는 금속 가공을 합니다.')], '금속 가공');

    expect(checkFound($input, CheckCode::KeywordNotInOpening, CheckCode::KeywordNotInHeading))->toBe([])
        ->and(TextMeasure::times('sus304', TextMeasure::plain('SUS304를')))->toBe(1)
        ->and(TextMeasure::times('art', 'arts'))->toBe(0);
});

it('reads figures that are written without a digit', function (string $text): void {
    $found = checkFound(new CheckInput('en', [checkPassage($text)], material: 'Steel.'), CheckCode::FigureWithoutSource);

    expect($found)->toHaveCount(1);
})->with([
    'number words' => ['We have thirty workers.'],
    'a share' => ['It saves a third of the cost.'],
    'a certificate' => ['We hold HACCP.'],
    'a claim of one' => ['We are certified.'],
    'a website' => ['See example.com today.'],
]);

it('stays quick on many short passages with a material to hold them against', function (string $text, int $times): void {
    $passages = array_fill(0, $times, checkPassage($text));
    $start = hrtime(true);
    TextChecks::findings(new CheckInput('vi', $passages, material: 'Bảo hành 24 tháng.'));

    // looking for every kind of figure in each, or putting the units together anew each time, takes three times as long
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(6.0);
})->with(['no figure in any' => ['a', 32_768], 'a figure in each' => ['1', 16_384], 'a number word in each' => ['Một xưởng nhỏ', 16_384]]);

it('takes the years out of an address and cuts it between two words', function (string $address, string $short): void {
    expect(TextChecks::shortAddress($address))->toBe($short)
        ->and(checkFound(new CheckInput('vi', [], address: $short === '' ? null : $short), CheckCode::AddressTooLong, CheckCode::AddressHoldsYear))->toBe([]);
})->with([
    'nothing against it' => ['gia-thep-hop', 'gia-thep-hop'],
    'a year at its start' => ['2026-gia-thep-hop', 'gia-thep-hop'],
    'a year behind its word' => ['gia-nam-2026-thep-hop', 'gia-nam-thep-hop'],
    'a number in the middle' => ['khoa-hoc-2000-tu-vung', 'khoa-hoc-2000-tu-vung'],
    'two years' => ['gia-thep-2024-2025', 'gia-thep'],
    'a standard keeps its number' => ['iso-9001-2015', 'iso-9001-2015'],
    'too long' => ['kinh-nghiem-chon-thep-hop-cho-nha-xuong-nho-va-vua', 'kinh-nghiem-chon-thep-hop-cho-nha-xuong-nho'],
    'one long word' => [str_repeat('a', 60), str_repeat('a', 45)],
    'a year alone' => ['2026', ''],
]);

it('takes a figure for sourced where its own passage names a link of the customer by its title', function (): void {
    $found = static fn (array $sources): array => array_column(checkFound(new CheckInput('vi', [checkPassage('Theo Báo Cáo Kho Bãi, kho rộng 734 mét.'), checkPassage('Mái dài 52 mét.')], material: 'Kho.', sources: $sources), CheckCode::FigureWithoutSource), 'passage');

    expect($found([]))->toBe([0, 1])->and($found(['Báo cáo kho bãi']))->toBe([1])->and($found(['Báo cáo kho', ' ']))->toBe([1])->and($found(['Bảng giá']))->toBe([0, 1])
        // a mere subject names no source, and half a word is no word
        ->and($found(['Kho']))->toBe([0, 1])->and($found(['Báo cáo']))->toBe([0, 1])->and($found(['cáo kho bã']))->toBe([0, 1]);
});

it('tells the title of a source from a mere subject', function (string $title, string $language, bool $names): void {
    expect(TextChecks::namesSource($title, $language))->toBe($names);
})->with([['Kho', 'vi', false], [' ', 'vi', false], ['Dịch vụ', 'vi', false], ['Bảng giá', 'vi-VN', false], ['Báo cáo kho', 'vi', true], ['Warehouse', 'en', false], ['Warehouse report', 'en', true], ['倉庫', 'ja', false], ['倉庫白書2025', 'ja', true], ['仓库', 'zh', false], ['仓储报告', 'zh', true]]);

it('does not ask for the source of a certificate the customer named', function (string $material, string $text, bool $asks): void {
    $found = checkFound(new CheckInput('vi', [checkPassage($text)], material: $material), CheckCode::FigureWithoutSource);

    expect($found !== [])->toBe($asks);
})->with([
    'the same' => ['Xưởng chúng tôi đạt ISO 9001:2015.', 'Xưởng đạt ISO 9001:2015 từ lâu.', false],
    'claimed in other words' => ['Có giấy chứng nhận HACCP.', 'Xưởng đã được chứng nhận HACCP.', false],
    'another edition' => ['Xưởng đạt ISO 9001:2008.', 'Xưởng đạt ISO 9001:2015.', true],
    'one more than was named' => ['Xưởng đạt ISO 9001:2015.', 'Xưởng đạt ISO 9001:2015 và ISO 14001.', true],
    'none named' => ['Xưởng cơ khí.', 'Xưởng đã được chứng nhận.', true],
    'a product code' => ['Thép SUS304.', 'Dùng thép SUS304.', false],
    'a figure beside it' => ['Xưởng đạt ISO 9001:2015.', 'Xưởng đạt ISO 9001:2015, rộng 734 mét.', true],
    'one the customer has not' => ['Chưa có chứng nhận HACCP.', 'Xưởng được chứng nhận HACCP.', true],
    'a standard the customer has not' => ['Không có ISO 9001:2015.', 'Xưởng đạt ISO 9001:2015.', true],
    'one of two the customer has' => ['Đạt HACCP, chưa có ISO 22000.', 'Xưởng đạt HACCP và ISO 22000.', true],
    'one that neither has' => ['Chưa có chứng nhận HACCP.', 'Xưởng chưa có chứng nhận HACCP.', false],
    'two claimed together' => ['Xưởng có chứng nhận HACCP, ISO 22000.', 'Xưởng có chứng nhận HACCP và ISO 22000.', false],
    'a name with a comma in it' => ['Hàng có đủ CO, CQ.', 'Mỗi lô thép đều có CO, CQ.', false],
]);

it('takes a claim of a certificate for given only for the same thing, and only where both have it or neither does', function (string $language, string $material, string $text, bool $asks): void {
    $found = checkFound(new CheckInput($language, [checkPassage($text)], material: $material), CheckCode::FigureWithoutSource);

    expect($found !== [])->toBe($asks);
})->with([
    'the same words' => ['vi', 'Xưởng được chứng nhận an toàn, có 20 thợ.', 'Gạo của xưởng được chứng nhận an toàn.', false],
    'for no thing said' => ['vi', "Kho rộng\nSản phẩm được chứng nhận hữu cơ.", 'Sản phẩm đã được chứng nhận.', false],
    'there is none' => ['vi', 'Chưa có chứng nhận nào.', 'Sản phẩm đã được chứng nhận.', true],
    'the same words, denied' => ['vi', 'Xưởng chưa được chứng nhận.', 'Xưởng được chứng nhận.', true],
    'denied by two words' => ['vi', 'Xưởng chưa có giấy chứng nhận an toàn.', 'Xưởng có giấy chứng nhận an toàn.', true],
    'denied once, given once' => ['vi', 'Kho không được chứng nhận. Xưởng được chứng nhận.', 'Xưởng được chứng nhận.', false],
    'denied in another line' => ['vi', "Giao hàng tận nơi: không\nĐược chứng nhận an toàn", 'Xưởng được chứng nhận an toàn.', false],
    'denied in both' => ['vi', 'Xưởng chưa được chứng nhận.', 'Xưởng chưa được chứng nhận.', false],
    'denied in the text alone' => ['vi', 'Xưởng được chứng nhận.', 'Xưởng chưa được chứng nhận.', true],
    'a paper of origin' => ['vi', 'Có giấy chứng nhận xuất xứ.', 'Được chứng nhận an toàn bởi Bộ Y tế.', true],
    'another thing' => ['vi', 'Được chứng nhận an toàn lao động.', 'Được chứng nhận an toàn thực phẩm.', true],
    'one of two given' => ['vi', 'Được chứng nhận hữu cơ.', 'Được chứng nhận hữu cơ. Được chứng nhận an toàn.', true],
    'a name further on' => ['vi', 'Có chứng nhận ISO 9001:2015.', 'Được chứng nhận hệ thống quản lý chất lượng ISO 9001:2015.', false],
    'a name of something else' => ['vi', 'Đạt ISO 9001:2015, có giấy chứng nhận xuất xứ.', 'Được chứng nhận an toàn và đạt ISO 9001:2015.', true],
    'a name that no claim is made of' => ['vi', 'Làm theo quy trình HACCP.', 'Được chứng nhận HACCP.', true],
    'the sentence goes on' => ['vi', 'Rau được chứng nhận hữu cơ.', 'Rau được chứng nhận hữu cơ giúp bạn yên tâm.', false],
    'goes on with a second thing' => ['vi', 'Rau được chứng nhận hữu cơ.', 'Rau được chứng nhận hữu cơ và giao nhanh.', false],
    'a longer word' => ['vi', 'Được chứng nhận an.', 'Được chứng nhận anh ninh.', true],
    'by whom' => ['vi', 'Có giấy chứng nhận an toàn thực phẩm.', 'Quán có giấy chứng nhận an toàn thực phẩm do Sở Y tế cấp.', false],
    'another verb' => ['vi', 'Có giấy chứng nhận an toàn thực phẩm.', 'Quán được chứng nhận an toàn thực phẩm.', false],
    'two other verbs' => ['vi', 'Có giấy chứng nhận an toàn thực phẩm.', 'Quán đã được cấp giấy chứng nhận an toàn thực phẩm.', false],
    'a licence to practise' => ['vi', 'Kỹ thuật viên có chứng chỉ hành nghề.', 'Đội ngũ có chứng chỉ hành nghề đầy đủ.', false],
    'the material goes on' => ['vi', 'Kỹ thuật viên có chứng chỉ hành nghề điện.', 'Bác sĩ của phòng khám đều có chứng chỉ hành nghề.', false],
    'a name in the middle' => ['vi', 'Có chứng nhận HACCP.', 'Quy trình được chứng nhận theo tiêu chuẩn HACCP quốc tế.', false],
    'a claim for nothing said clears no other' => ['vi', 'Sản phẩm được chứng nhận.', 'Sản phẩm được chứng nhận an toàn.', true],
    'a second one' => ['vi', 'Được chứng nhận hữu cơ.', 'Được chứng nhận hữu cơ, được chứng nhận xuất xứ.', true],
    'not the only thing' => ['vi', 'Sản phẩm không chỉ được chứng nhận an toàn mà còn rẻ.', 'Sản phẩm được chứng nhận an toàn mà còn rẻ.', false],
    'something else denied' => ['vi', 'Không cần lo, sản phẩm được chứng nhận an toàn', 'Sản phẩm được chứng nhận an toàn.', false],
    'denied in two ways' => ['vi', 'Xưởng chưa có chứng nhận an toàn.', 'Xưởng không có chứng nhận an toàn.', false],
    'never' => ['vi', 'Chưa bao giờ được chứng nhận an toàn.', 'Được chứng nhận an toàn.', true],
    'asked for' => ['vi', 'Xưởng xin chứng nhận hữu cơ.', 'Xưởng có chứng nhận hữu cơ.', true],
    'waited for' => ['vi', 'Chờ được chứng nhận hữu cơ.', 'Rau được chứng nhận hữu cơ.', true],
    'soon' => ['vi', 'Sắp được chứng nhận an toàn.', 'Đã được chứng nhận an toàn.', true],
    'one day' => ['vi', 'Năm sau sẽ được chứng nhận an toàn.', 'Đã được chứng nhận an toàn.', true],
    'its papers under way' => ['vi', 'Đang làm hồ sơ để được chứng nhận an toàn.', 'Xưởng được chứng nhận an toàn.', true],
    'English' => ['en', 'We are certified.', 'We are certified.', false],
    'English, the sentence goes on' => ['en', 'We are fully certified and insured.', 'Our team is fully certified and ready.', false],
    'English, goes on behind the word' => ['en', 'We have an organic certificate.', 'Our organic certificate is on the wall.', false],
    'English, not only' => ['en', 'We are not only certified organic but cheap too.', 'We are certified organic.', false],
    'English, hoped for' => ['en', 'We hope to be certified soon.', 'We are certified.', true],
    'English, applied for' => ['en', 'We are applying for a fire certificate.', 'Ask for our fire certificate.', true],
    'English, denied' => ['en', 'The shop is not certified.', 'A certified shop.', true],
    'English, denied by a short form' => ['en', "We don't have a fire certificate.", 'Ask for our fire certificate.', true],
    'English, another thing' => ['en', 'We hold a fire certificate.', 'We hold a safety certificate.', true],
    'English, the same thing' => ['en', 'We hold a fire certificate.', 'Ask for our fire certificate.', false],
    'English, a name before' => ['en', 'We have a HACCP certificate.', 'We are HACCP certified.', false],
    'Japanese' => ['ja', '当社は有機認証を取得しています。', '有機認証を取得した工場です。', false],
    'Japanese, another thing' => ['ja', '当社は有機認証を取得しています。', '安全認証を取得した工場です。', true],
    'Japanese, denied behind it' => ['ja', '有機認証は取得していません。', '有機認証を取得した工場です。', true],
    'Japanese, a mark beside it' => ['ja', '有機JAS認証を取得済みです。', '有機JAS認証を取得しています。', false],
    'Japanese, more before it' => ['ja', '安全認証を取得。', '当工場は安全認証を取得しています。', false],
    'Japanese, asked for' => ['ja', '有機認証を申請中です。', '有機認証を取得した工場です。', true],
    'Japanese, a name' => ['ja', 'ISO 9001認証を取得。', 'ISO 9001の認証を取得した工場です。', false],
    'Chinese' => ['zh', '工厂已通过安全认证。', '我们已通过安全认证。', false],
    'Chinese, another thing' => ['zh', '工厂已通过有机认证。', '我们已通过安全认证。', true],
    'Chinese, denied' => ['zh', '工厂尚未通过安全认证。', '我们通过安全认证。', true],
    'Chinese, another verb' => ['zh', '产品通过有机认证。', '我们的产品已获得有机认证。', false],
    'Chinese, no verb' => ['zh', '产品通过有机认证。', '本公司有机认证齐全。', false],
    'Chinese, asked for' => ['zh', '正在申请有机认证。', '产品通过有机认证。', true],
    'Chinese, steel that does not rust' => ['zh', '产品通过安全认证。', '不锈钢产品获得安全认证。', false],
]);

it('lets a text put off what the customer has, and none claim what the customer is still waiting for', function (string $language, string $material, string $text, bool $asks): void {
    $found = checkFound(new CheckInput($language, [checkPassage($text)], material: $material), CheckCode::FigureWithoutSource);

    expect($found !== [])->toBe($asks);
})->with([
    'working by it' => ['vi', 'Xưởng đạt ISO 9001:2015.', 'Xưởng đang áp dụng ISO 9001:2015.', false],
    'working by it, says the customer' => ['vi', 'Xưởng đang áp dụng ISO 9001:2015.', 'Xưởng đạt ISO 9001:2015.', false],
    'holding it, says the customer' => ['vi', 'Xưởng đang sở hữu chứng nhận HACCP.', 'Xưởng có chứng nhận HACCP.', false],
    'working by a norm' => ['vi', 'Nhà máy đang hoạt động theo chuẩn GMP, ISO 14001.', 'Nhà máy đạt ISO 14001.', false],
    'the reader is looking for one' => ['vi', 'Xưởng đạt ISO 9001:2015.', 'Nếu bạn đang tìm xưởng may đạt ISO 9001:2015, hãy gọi cho chúng tôi.', false],
    'the reader will be at ease' => ['vi', 'Xưởng đạt ISO 9001:2015.', 'Bạn sẽ yên tâm khi chọn xưởng đạt ISO 9001:2015.', false],
    'the reader will get one' => ['vi', 'Học viên có giấy chứng nhận hoàn thành khóa học.', 'Kết thúc khóa học, bạn sẽ nhận giấy chứng nhận hoàn thành.', false],
    'may we present' => ['vi', 'Xưởng đạt ISO 9001:2015.', 'Xin giới thiệu xưởng may đạt ISO 9001:2015 tại Hà Nội.', false],
    'put off in both' => ['vi', 'Sắp có chứng nhận HACCP.', 'Xưởng sẽ có chứng nhận HACCP.', false],
    'the customer is at its papers' => ['vi', 'Xưởng đang làm hồ sơ ISO 22000.', 'Xưởng đang áp dụng ISO 22000.', true],
    'the customer will have it' => ['vi', 'Sang năm xưởng sẽ được cấp chứng nhận HACCP.', 'Xưởng có chứng nhận HACCP.', true],
    'the customer plans it' => ['vi', 'Xưởng đang có kế hoạch lấy chứng nhận HACCP.', 'Xưởng có chứng nhận HACCP.', true],
    'the customer is after it' => ['vi', 'Xưởng đang theo đuổi chứng nhận HACCP.', 'Xưởng có chứng nhận HACCP.', true],
    'the customer talks to those who give it' => ['vi', 'Xưởng đang làm việc với tổ chức chứng nhận HACCP.', 'Xưởng có chứng nhận HACCP.', true],
    'the customer is being looked at' => ['vi', 'Xưởng đang được đánh giá để nhận chứng nhận HACCP.', 'Xưởng có chứng nhận HACCP.', true],
    'denied in the text alone' => ['vi', 'Xưởng có chứng nhận HACCP.', 'Xưởng không có chứng nhận HACCP.', true],
    'English, the reader will' => ['en', 'We are HACCP certified.', 'You will get goods from a HACCP certified kitchen.', false],
    'English, the customer will' => ['en', 'We will be HACCP certified next year.', 'Our kitchen is HACCP certified.', true],
    'Japanese, planned by the customer' => ['ja', '有機認証を取得予定です。', '有機認証を取得した工場です。', true],
    'Chinese, under way for another thing' => ['zh', '产品通过有机认证。', '我们正在扩大已通过有机认证的产品。', false],
]);

it('stays quick on a material that says one thing over and over in one line', function (string $language, string $claim, string $text): void {
    $start = hrtime(true);
    $found = checkFound(new CheckInput($language, [checkPassage($text)], material: str_repeat($claim, 1500)), CheckCode::FigureWithoutSource);

    expect($found)->toBe([])->and((hrtime(true) - $start) / 1e9)->toBeLessThan(2.0);
})->with([['vi', 'có chứng nhận an toàn ', 'Có chứng nhận an toàn.'], ['ja', '有機認証', '有機認証を取得。']]);

it('gives a criterion no score by code when only the model reads it', function (): void {
    expect(CheckScore::byCriterion([]))->not->toHaveKeys(['intent', 'struct'])
        ->and(CheckScore::of(CheckScore::ofCriterion(CheckCriterion::Intent, [new CheckFinding(CheckCode::QuestionUnanswered), new CheckFinding(CheckCode::PassageStrays), new CheckFinding(CheckCode::LongSentence)])))->toBe(7);
});
