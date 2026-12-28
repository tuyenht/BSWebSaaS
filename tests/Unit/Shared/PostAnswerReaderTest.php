<?php

use App\Modules\Shared\Ai\Content\PostAnswerReader;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostLink;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostTone;

/* What is accepted of a post writer's answer and what is refused: shape, plain text, language, sources. */

const PAR_TEXT = 'Chọn đúng loại thép giúp chi tiết bền hơn và dễ gia công hơn trong xưởng của bạn.';

/** @param  list<PostExtra>  $extras */
function parBrief(array $extras = [], string $language = 'vi', array $links = []): PostBrief
{
    return new PostBrief('Chọn thép cho chi tiết máy', PostKind::Guide, PostAudience::Retail, PostTone::Plain, PostLength::Short, $language, extras: $extras, links: $links);
}

/** @return array<string, mixed> */
function parRow(int $words, string $part = 'none', array $with = []): array
{
    return ['heading' => 'Chọn thép thế nào', 'question' => 'Nên chọn loại thép nào?', 'points' => ['Độ cứng của thép'], 'words' => $words, 'part' => $part, ...$with];
}

/** @return list<string> */
function parOutlineProblems(array $answer, ?PostBrief $brief = null): array
{
    return PostAnswerReader::outline($brief ?? parBrief(), $answer)->problems;
}

/** The reading of a section's blocks for a row of $words words that carries $extra. */
function parSection(array $blocks, ?PostExtra $extra = null, int $words = 20, ?PostBrief $brief = null)
{
    $brief ??= parBrief($extra === null ? [] : [$extra]);

    return PostAnswerReader::section($brief, new PostOutline([new PostOutlineRow('Mục', '', [], $words, $extra)]), 0, ['blocks' => $blocks]);
}

it('accepts an outline of three to twelve rows and fits their words to the length asked', function (): void {
    $reading = PostAnswerReader::outline(parBrief(), ['rows' => [parRow(100), parRow(100), parRow(200)]]);

    expect($reading->problems)->toBe([])
        ->and(array_map(static fn (PostOutlineRow $row): int => $row->words, $reading->value->outline->rows))->toBe([150, 150, 300])
        ->and($reading->value->outline->rows[0]->points)->toBe(['Độ cứng của thép']);
});

it('refuses an outline of any other shape', function (mixed $answer): void {
    $reading = PostAnswerReader::outline(parBrief(), $answer);

    expect($reading->value)->toBeNull()->and($reading->problems)->not->toBe([]);
})->with([
    'nothing' => [[]],
    'another field beside' => [['rows' => [parRow(200), parRow(200), parRow(200)], 'note' => 'x']],
    'no list' => [['rows' => ['a' => parRow(200), 'b' => parRow(200), 'c' => parRow(200)]]],
    'a text' => [['rows' => 'three rows']],
    'two rows' => [['rows' => [parRow(300), parRow(300)]]],
    'thirteen rows' => [['rows' => array_fill(0, 13, parRow(46))]],
    'a row with a field more' => [['rows' => [parRow(200), parRow(200), parRow(200, with: ['html' => ''])]]],
    'words as a text' => [['rows' => [parRow(200), parRow(200), parRow(200, with: ['words' => '200'])]]],
    'no words' => [['rows' => [parRow(200), parRow(200), parRow(0)]]],
    'an empty heading' => [['rows' => [parRow(200), parRow(200), parRow(200, with: ['heading' => ' '])]]],
    'a row of content with no question' => [['rows' => [parRow(200), parRow(200), parRow(200, with: ['question' => ''])]]],
    'too many points' => [['rows' => [parRow(200), parRow(200), parRow(200, with: ['points' => array_fill(0, 11, 'Độ cứng')])]]],
    'an unknown part' => [['rows' => [parRow(200), parRow(200), parRow(200, 'video')]]],
    'a part not ticked' => [['rows' => [parRow(200), parRow(200), parRow(200, 'faq')]]],
]);

it('wants exactly one row for each ticked part, and content beside them', function (): void {
    $brief = parBrief([PostExtra::Questions, PostExtra::Table, PostExtra::ShortAnswer]);
    $rows = [parRow(200), parRow(200, 'tbl'), parRow(200, 'faq')];

    expect(parOutlineProblems(['rows' => $rows], $brief))->toBe([])
        ->and(parOutlineProblems(['rows' => [$rows[0], $rows[0], $rows[1]]], $brief))->toBe(['Exactly one row must have the part "faq"; 0 have.'])
        ->and(parOutlineProblems(['rows' => [...$rows, $rows[2]]], $brief))->toBe(['Exactly one row must have the part "faq"; 2 have.'])
        // the short answer opens other rows: it is no row of its own
        ->and(parOutlineProblems(['rows' => [...$rows, parRow(100, 'def')]], $brief))->toBe(['No row may have the part "def".']);

    $parts = parBrief([PostExtra::Questions, PostExtra::Summary, PostExtra::KeyPoints]);
    expect(parOutlineProblems(['rows' => [parRow(200, 'faq'), parRow(200, 'tldr'), parRow(200, 'take')]], $parts))->toBe(['At least one row must hold the content itself (part "none").']);
});

it('accepts each kind of block with its own fields and gives them back typed', function (PostExtra $extra, array $block): void {
    $reading = parSection([$block, ['kind' => 'paragraph', 'text' => PAR_TEXT]], $extra);

    expect($reading->problems)->toBe([])
        ->and($reading->value->blocks[0]->toStorage())->toBe($block)
        ->and($reading->figures)->toBe([]);
})->with([
    'table' => [PostExtra::Table, ['kind' => 'table', 'head' => ['Loại thép', 'Hợp với'], 'rows' => [['Thép tấm', 'Khung máy'], ['Thép ống', '']]]],
    'checklist' => [PostExtra::Checklist, ['kind' => 'checklist', 'items' => ['Đo lại bề mặt', 'Lau sạch dầu']]],
    'questions' => [PostExtra::Questions, ['kind' => 'questions', 'pairs' => [['question' => 'Có cần sơn không?', 'answer' => 'Nên sơn khi đặt ngoài trời.']]]],
    'summary' => [PostExtra::Summary, ['kind' => 'summary', 'items' => ['Chọn theo tải trọng.']]],
    'key points' => [PostExtra::KeyPoints, ['kind' => 'key_points', 'items' => ['Chọn theo tải trọng.']]],
    'call to action' => [PostExtra::CallToAction, ['kind' => 'call_to_action', 'text' => 'Gửi bản vẽ để được tư vấn.']],
]);

it('refuses a section of any other shape', function (array $blocks): void {
    $reading = parSection($blocks, PostExtra::Table);

    expect($reading->value)->toBeNull()->and($reading->problems)->not->toBe([]);
})->with([
    'no blocks' => [[]],
    'a kind that does not exist' => [[['kind' => 'html', 'text' => PAR_TEXT]]],
    'a kind not ticked' => [[['kind' => 'table', 'head' => ['A', 'B'], 'rows' => [['a', 'b']]], ['kind' => 'checklist', 'items' => [PAR_TEXT]]]],
    'the field of another kind' => [[['kind' => 'paragraph', 'items' => [PAR_TEXT]]]],
    'a field more' => [[['kind' => 'table', 'head' => ['A', 'B'], 'rows' => [['a', 'b']]], ['kind' => 'paragraph', 'text' => PAR_TEXT, 'style' => 'x']]],
    'the ticked part missing' => [[['kind' => 'paragraph', 'text' => PAR_TEXT]]],
    'a table of one column' => [[['kind' => 'table', 'head' => ['A'], 'rows' => [['a']]], ['kind' => 'paragraph', 'text' => PAR_TEXT]]],
    'a row with a cell missing' => [[['kind' => 'table', 'head' => ['A', 'B'], 'rows' => [['a']]], ['kind' => 'paragraph', 'text' => PAR_TEXT]]],
    'a nested value' => [[['kind' => 'paragraph', 'text' => ['a' => PAR_TEXT]]]],
]);

it('refuses a section far from the words planned, but not one a little off', function (int $words, bool $accepted): void {
    $text = implode(' ', array_fill(0, $words, 'thép'));
    $blocks = array_map(static fn (string $part): array => ['kind' => 'paragraph', 'text' => $part], str_split($text.' ', 1998));

    expect(parSection(array_map(static fn (array $block): array => ['kind' => 'paragraph', 'text' => trim($block['text'])], $blocks), words: 100)->problems === [])->toBe($accepted);
})->with([[39, false], [40, true], [240, true], [241, false]]);

it('opens a row of content with the short answer when it is ticked, and no other row', function (): void {
    $brief = parBrief([PostExtra::ShortAnswer, PostExtra::KeyPoints]);
    $definition = ['kind' => 'definition', 'text' => 'Thép tốt là thép hợp với tải trọng của chi tiết.'];
    $text = ['kind' => 'paragraph', 'text' => PAR_TEXT];

    expect(parSection([$definition, $text], brief: $brief)->problems)->toBe([])
        ->and(parSection([$text, $definition], brief: $brief)->problems)->toBe(['The section must open with a "definition" block, the short answer.'])
        ->and(parSection([$definition, $text])->value)->toBeNull()
        ->and(parSection([['kind' => 'key_points', 'items' => [PAR_TEXT]], $definition], PostExtra::KeyPoints, brief: $brief)->value)->toBeNull();
});

it('lists only the sources the customer gave, as the customer wrote them, each once', function (): void {
    $brief = parBrief([PostExtra::Sources], links: [new PostLink('https://Example.com/thep', 'Bài về thép')]);
    $sources = static fn (string ...$urls): array => [['kind' => 'sources', 'links' => array_map(static fn (string $url): array => ['title' => 'A guide to steel', 'url' => $url], array_values($urls))]];
    $read = static fn (array $blocks) => parSection($blocks, PostExtra::Sources, brief: $brief);

    expect($read($sources('https://example.com/thep', 'https://EXAMPLE.com/thep#muc-2'))->value->blocks[0]->links)->toEqual([new PostLink('https://Example.com/thep', 'A guide to steel')])
        ->and($read($sources('https://example.com/khac'))->value)->toBeNull()
        ->and($read($sources('https://example.com/thep', 'https://other.test'))->value)->toBeNull()
        ->and($read($sources('javascript:alert(1)'))->value)->toBeNull()
        ->and($read([...$sources('https://example.com/thep'), ['kind' => 'paragraph', 'text' => PAR_TEXT]])->value)->toBeNull();
});

it('refuses three titles that are not three, and an excerpt a post cannot store', function (): void {
    $brief = parBrief();
    $outline = new PostOutline([new PostOutlineRow('Mục', '', [], 100)]);
    $titles = ['Chọn thép cho chi tiết máy', 'Thép nào hợp với chi tiết của bạn', 'Cách chọn thép không phải làm lại'];
    $read = static fn (array $titles, string $excerpt = PAR_TEXT) => PostAnswerReader::finish($brief, $outline, ['titles' => $titles, 'excerpt' => $excerpt]);
    $long = static fn (int $count): string => rtrim(mb_substr(str_repeat('thép tốt và bền ', 40), 0, $count - 1)).'.';

    expect($read($titles)->value->titles)->toBe($titles)
        ->and($read($titles)->value->excerpt)->toBe(PAR_TEXT)
        ->and($read([$titles[0], $titles[1]])->value)->toBeNull()
        ->and($read([...$titles, 'Một tựa đề nữa cho bài'])->value)->toBeNull()
        ->and($read([$titles[0], $titles[1], mb_strtoupper($titles[0])])->value)->toBeNull()
        ->and($read([$titles[0], $titles[1], 'Thép'])->value)->toBeNull()
        ->and($read($titles, 'Bài về thép.')->value)->toBeNull()
        ->and(mb_strlen($long(255)))->toBe(255)
        ->and($read($titles, $long(255))->problems)->toBe([])
        ->and($read($titles, $long(255).'.')->value)->toBeNull()
        ->and(PostAnswerReader::finish($brief, $outline, ['titles' => $titles, 'excerpt' => PAR_TEXT, 'seo' => 'x'])->value)->toBeNull();
});

it('tells a text over its length its length, whatever else it holds', function (): void {
    expect(parSection([['kind' => 'paragraph', 'text' => str_repeat('[a ', 700).'https://example.com/x']])->problems)
        ->toBe(['Block 1 has 2121 characters: write at most 2000.']);
});

it('passes plain text only', function (string $text, ?string $flaw): void {
    expect(PostText::flaw($text))->toBe($flaw)
        ->and(parSection([['kind' => 'paragraph', 'text' => PAR_TEXT.' '.$text]])->value === null)->toBe($flaw !== null);
})->with([
    'a tag' => ['Xem <b>ngay</b>', 'HTML'],
    'an address with a full-width dot' => ['Xem evil-site．com/x', 'a link'],
    'an address with an ideographic dot' => ['Xem evil-site。com/x', 'a link'],
    'an address with a half-width ideographic dot' => ['Xem evil-site｡com/x', 'a link'],
    'an address with ideographic dots in a row' => ['a。b。com/x', 'a link'],
    'an address with two endings' => ['Xem evil。com。vn/x', 'a link'],
    'an address with ideographic dots behind www' => ['Xem www。evil。com', 'a link'],
    'an address with one behind WWW in capitals' => ['Xem WWW｡Evil｡Com', 'a link'],
    'an address with two endings of a country' => ['Xem evil。co。uk/x', 'a link'],
    'a short address with an ideographic dot' => ['Xem youtu。be/x', 'a link'],
    'a sentence that ends in www' => ['ホスト名は www。次にドメイン名', null],
    'a Chinese sentence that ends in www' => ['前缀是 www。其次是域名', null],
    'a Japanese sentence before a Latin word' => ['使用できます。Web/モバイル', null],
    'a Japanese sentence between two names' => ['対応OSはiOS。Android/Windowsにも対応します', null],
    'a Chinese sentence between two names' => ['我们用SQL。Python/Java都可以', null],
    'a sentence between two abbreviations' => ['支持PDF。CAD/CAM一体', null],
    'a sentence before a word that only begins as an ending' => ['支持PDF。compact/slim都有', null],
    'a sentence before an ending in capitals' => ['开发用SQL。IO/CPU都快', null],
    'a script' => ['<script>alert(1)</script>', 'HTML'],
    'a tag behind an invisible character' => ["<\u{200B}b>", 'HTML'],
    'a script behind control characters' => ["<\x01script>alert(1)<\x01/script>", 'HTML'],
    'a script behind a joiner' => ["<\u{200D}script>", 'HTML'],
    'an entity composed by cleaning' => ["&#60\u{037E}b", 'HTML'],
    'a link behind a control character' => ["Xem http\x01s://example.com", 'a link'],
    'a script address behind one' => ["java\x01script:alert(1)", 'a link'],
    'a shortened link' => ['Xem bit.ly/thep-re', 'a link'],
    'a chat link' => ['Nhắn zalo.me/xuong', 'a link'],
    'a link of one letter' => ['Xem t.me/a', 'a link'],
    'a link of any ending' => ['Xem evil.ru/a', 'a link'],
    'a link with a question' => ['Xem evil.ru?a=1', 'a link'],
    'a link with a port' => ['Xem evil.ru:8080', 'a link'],
    'a mail link' => ['mailto:a@example.com', 'a link'],
    'a call link' => ['tel:0912345678', 'a link'],
    'a city' => ['Giao ở TP.HCM/Bình Dương', null],
    'a library' => ['Viết bằng Node.js/React', null],
    'and so on' => ['Thép, nhôm, v.v/đồng', null],
    'decimals' => ['Dày 1.5/2.5 mm', null],
    'a file' => ['Gửi tệp ban-ve.pdf/dwg', null],
    'a colon' => ['Lưu ý:đo trước khi cắt', null],
    'an entity' => ['Thép &amp; gỗ', 'HTML'],
    'a link' => ['Xem https://example.com', 'a link'],
    'www' => ['Xem www.example.com', 'a link'],
    'a path' => ['Xem example.com/thep', 'a link'],
    'a script address' => ['javascript:alert(1)', 'a link'],
    'bold' => ['Rất **bền** nhé', 'Markdown marks'],
    'italic' => ['Rất *bền* nhé', 'Markdown marks'],
    'code' => ['Dùng `x`', 'Markdown marks'],
    'a Markdown link' => ['[thép](x)', 'Markdown marks'],
    'a blank' => ['Gọi {{phone}}', 'a blank to fill in'],
    'a blank in brackets' => ['Gọi [số điện thoại]', 'a blank to fill in'],
    'a comparison' => ['Khi x < y thì tốt', null],
    'a multiplication' => ['a * b * c', null],
    'a company' => ['Phòng R&D; xưởng A&B', null],
    'snake case' => ['tệp ban_ve_moi', null],
]);

it('refuses Markdown that opens a line', function (string $text): void {
    expect(PostText::flaw($text))->toBe('Markdown marks');
})->with(['# Tiêu đề', '- mục', '* mục', '> trích', "a\n| a | b |", "a\n---"]);

it('hands on one clean line in composed letters', function (): void {
    expect(PostText::clean("  The\u{0301}p\u{200B}\n tốt\x07 "))->toBe('Thép tốt');
});

it('refuses an answer in another language than the one asked', function (string $language, string $text, bool $wrong): void {
    expect(PostText::wrongLanguage([$text], $language))->toBe($wrong);
})->with([
    'Vietnamese' => ['vi', PAR_TEXT, false],
    'English for Vietnamese' => ['vi', 'The right steel makes a part last longer and easier to cut.', true],
    'English' => ['en', 'The right steel makes a part last longer and easier to cut.', false],
    'Vietnamese for English' => ['en', PAR_TEXT, true],
    'Vietnamese for French' => ['fr', PAR_TEXT, true],
    'French' => ['fr', "L'acier choisi rend la pièce plus durable et facile à usiner.", false],
    'Japanese' => ['ja', '適切な鋼材を選ぶと部品が長持ちします。', false],
    'Chinese for Japanese' => ['ja', '选择合适的钢材可以延长零件寿命', true],
    'Chinese' => ['zh', '选择合适的钢材可以延长零件寿命', false],
    'Japanese for Chinese' => ['zh', '適切な鋼材を選ぶと部品が長持ちします。', true],
    'Korean' => ['ko', '알맞은 강재를 고르면 부품이 오래 가고 가공도 한결 쉬워집니다', false],
    'English with names and streets' => ['en', 'Bao Son Company makes precision parts for factories in Hà Nội, Bình Dương and Đồng Nai, and its workshop stands on Phạm Văn Đồng street near the city.', false],
    'Vietnamese clauses in an English answer' => ['en', 'Chọn đúng loại thép giúp chi tiết bền hơn trong xưởng. Then cut the part.', true],
    'too short to tell' => ['vi', 'Precision CNC', false],
]);

it('refuses a text that names an AI service or speaks as one, unless the customer writes about it', function (string $text, string $material, bool $named): void {
    expect(PostText::namesService($text, $material))->toBe($named);
})->with([
    ['Bài này do Claude viết', '', true], ['Dùng ChatGPT để hỏi', '', true], ['Dùng ChatGPT để hỏi', 'Cách dùng chatgpt trong xưởng', false],
    ['As an AI, I cannot say', '', true], ['Tôi là mô hình ngôn ngữ lớn', '', true], ['Trí tuệ nhân tạo trong xưởng', '', false],
    ['Minh Trí là một trợ lý AI giúp cửa hàng trả lời khách.', '', false], ['Our product is built as an AI model for shops', '', false], ['I am an AI engineer in Hanoi', '', false],
    ['Tôi là một trợ lý AI', '', true], ["I'm just an AI assistant", '', true], ['Là một mô hình ngôn ngữ, tôi không biết', '', true],
    ['Với tư cách là một AI, chúng tôi không thể nói giá', '', true], ['Là một mô hình ngôn ngữ, chúng tôi không thể biết giá', '', true], ['Là một trợ lý AI được huấn luyện để hỗ trợ, chúng tôi không thể', '', true],
    ['As an AI, we cannot give prices', '', true], ['As an AI language model, our knowledge ends here', '', true], ['As a large language model trained to help, I cannot', '', true], ['As an AI trained to help you, we cannot', '', true],
    ['Với tư cách là một trợ lý AI, chúng tôi trả lời khách ngay', 'Minh Trí là một trợ lý AI cho cửa hàng', false], ['As an AI assistant for shops, we answer at night', 'Our product is an AI assistant', false],
    ['We are an AI and data company in Hanoi', '', false], ['We are an AI, cloud and data company', '', false], ['We are an AI chatbot company', '', false], ['We are an AI model and data company', '', false],
    ['We are an AI and we cannot say', '', true], ['We are an AI, and cannot say', '', true], ["We're an AI, our knowledge ends here", '', true], ['We are an AI.', '', true], ['We are an AI language model', '', true], ['We are an AI assistant, we cannot tell your company', '', true],
    ['We are an AI, so we cannot tell prices', '', true], ['We are an AI and therefore cannot tell prices', '', true], ['We are an AI and do not know prices', '', true], ["We are an AI and don't know prices", '', true],
    ["We are an AI and can't tell prices", '', true], ['We are an AI and will not tell prices', '', true], ['We are an AI language model trained by a team in Hanoi', '', true], ['We are an AI language model and data company', '', false], ['We are a large language model company', '', false], ['We are a large language model research and consulting company', '', false], ['We are a language modeling company', '', false],
    ["We are a language model and cannot tell your company's prices", '', true], ['We are a large language model here to help your business', '', true],
    ['As an AI company, we help shops', '', false], ['As an AI chatbot company, we help shops', '', false], ['Là một công ty AI, chúng tôi giúp cửa hàng', '', false], ['Đây là một trợ lý AI, chúng tôi dùng nó mỗi ngày', '', false],
    ['Tôi là một trợ lý AI của cửa hàng', 'Minh Trí là một trợ lý AI cho cửa hàng', false], ['Tôi là ChatGPT', 'Minh Trí là một trợ lý AI', true],
]);

it('counts words as the AI word book does', function (): void {
    expect(PostText::words('Thép tốt - bền, 5 mm!'))->toBe(5)->and(PostText::words('鋼材を選ぶ'))->toBe(5)->and(PostText::words(' … '))->toBe(0);
});

it('refuses a whole answer for its language or for naming an AI service, and reads a source\'s own title in any language', function (): void {
    $english = 'The right steel makes a part last longer and easier to cut in your workshop, from the first piece to the last.';

    expect(parSection([['kind' => 'paragraph', 'text' => $english]])->problems)->toBe(['The answer is not in the language asked for.'])
        ->and(parSection([['kind' => 'paragraph', 'text' => PAR_TEXT.' Theo ChatGPT.']])->problems)->toBe(['The answer names an AI service or speaks as an AI: write as the website.'])
        ->and(parOutlineProblems(['rows' => array_fill(0, 3, parRow(200, with: ['heading' => 'Choosing steel for a part', 'question' => 'Which steel should be chosen?', 'points' => []]))]))->toBe(['The answer is not in the language asked for.'])
        ->and(parSection([['kind' => 'sources', 'links' => [['title' => $english, 'url' => 'https://example.com']]]], PostExtra::Sources, brief: parBrief([PostExtra::Sources], links: [new PostLink('https://example.com')]))->problems)->toBe([]);
});

it('takes an address only as the customer gave it, in the notes, the outline or a link', function (string $text, bool $taken): void {
    $brief = new PostBrief('Chọn thép', PostKind::Guide, PostAudience::Retail, PostTone::Plain, PostLength::Short, 'vi',
        notes: 'Nhắn zalo.me/xuong hoặc xem https://vidu.vn/bao-gia.', links: [new PostLink('https://example.com/thep')], references: ['Theo evil.ru/a thì thép tốt.']);
    $outline = new PostOutline([new PostOutlineRow('Mục', '', [], 20, own: ['Đặt lịch ở lich.example.org/dat'])]);

    expect(PostAnswerReader::section($brief, $outline, 0, ['blocks' => [['kind' => 'paragraph', 'text' => PAR_TEXT.' '.$text]]])->value !== null)->toBe($taken);
})->with([
    'as given' => ['Nhắn zalo.me/xuong nhé.', true],
    'at the end of a sentence' => ['Xem https://vidu.vn/bao-gia.', true],
    'without its scheme' => ['Xem vidu.vn/bao-gia', true],
    'a link of the brief' => ['Xem example.com/thep', true],
    'from the outline' => ['Đặt ở lich.example.org/dat', true],
    'another path' => ['Nhắn zalo.me/khac', false],
    'a longer path' => ['Nhắn zalo.me/xuong/khac', false],
    'the beginning of a path' => ['Nhắn zalo.me/xuo', false],
    'another host before it' => ['Nhắn zalo.me.evil.ru/xuong', false],
    'the end of a host' => ['Xem du.vn/bao-gia', false],
    'the end of a longer name' => ['Xem khac_vidu.vn/bao-gia', false],
    'after a bullet with no space' => ['-evil.ru/a', false],
    'from a pasted reference' => ['Xem evil.ru/a', false],
]);

it('writes for a customer whose own product is an AI assistant', function (): void {
    $brief = new PostBrief('Minh Trí, trợ lý AI cho cửa hàng', PostKind::Guide, PostAudience::Retail, PostTone::Plain, PostLength::Short, 'vi');
    $text = 'Minh Trí là một trợ lý AI giúp cửa hàng trả lời khách ngay cả khi bạn đang bận việc khác.';

    expect(parSection([['kind' => 'paragraph', 'text' => $text]], brief: $brief)->problems)->toBe([])
        ->and(parSection([['kind' => 'paragraph', 'text' => $text.' Theo ChatGPT.']], brief: $brief)->value)->toBeNull();
});

it('takes an English post with the Vietnamese names of the customer, not one left in Vietnamese', function (string $text, bool $taken): void {
    $brief = new PostBrief('Bún chả, phở bò, bánh mì and nem rán for visitors', PostKind::Guide, PostAudience::Retail, PostTone::Plain, PostLength::Short, 'en',
        notes: 'Quán ở 12 Nguyễn Văn Cừ, Long Biên, Hà Nội. Có cà phê sữa đá. '.PAR_TEXT, brand: 'Bảo Sơn');

    expect(parSection([['kind' => 'paragraph', 'text' => $text]], brief: $brief)->problems === [])->toBe($taken);
})->with([
    'dishes' => ['Bún chả, phở bò, bánh mì and nem rán are the dishes our visitors order most often when they come to eat.', true],
    'an address' => ['Visit Bảo Sơn at 12 Nguyễn Văn Cừ, Long Biên, Hà Nội for a cup of cà phê sữa đá or a bowl of phở bò.', true],
    'the notes copied' => [PAR_TEXT, false],
]);

it('accepts no outline that the next step then refuses, and none that is far from the length', function (): void {
    mt_srand(20_261_224);
    $limits = new PostBriefLimits;
    $accepted = 0;
    for ($i = 0; $i < 600; $i++) {
        $kind = PostKind::cases()[mt_rand(0, count(PostKind::cases()) - 1)];
        $brief = new PostBrief('Chọn thép', $kind, PostAudience::Retail, PostTone::Plain, PostLength::cases()[mt_rand(0, 2)], 'vi');
        $most = [30, 300, 2_000, 10_000][mt_rand(0, 3)];
        $reading = PostAnswerReader::outline($brief, ['rows' => array_map(static fn (): array => parRow(mt_rand(1, $most)), range(1, mt_rand(3, 12)))]);
        if ($reading->value === null) {
            continue;
        }
        $accepted++;
        expect($limits->outlineProblem($brief, $reading->value->outline))->toBeNull()
            ->and($reading->value->outline->fits($brief->words()))->toBeTrue();
    }
    expect($accepted)->toBeGreaterThan(400);
});

it('fits a row outside the bounds of a row, though the words together fit', function (): void {
    $outline = PostAnswerReader::outline(parBrief(), ['rows' => [parRow(300), parRow(295), parRow(5)]])->value->outline;

    expect((new PostBriefLimits)->outlineProblem(parBrief(), $outline))->toBeNull()->and($outline->rows[2]->words)->toBe(20);
});

it('refuses a word count that is no plan, and does not fail on it', function (int|float $words): void {
    expect(parOutlineProblems(['rows' => [parRow(200), parRow(200), ['words' => $words, ...array_diff_key(parRow(1), ['words' => 1])]]]))
        ->toBe(['Row 3: `words` must be a whole number from 1 to 10000.']);
})->with([PHP_INT_MAX, 1e17, 10_001, 0, -5]);

it('lets no figure of the AI\'s outline vouch for itself when the customer edits beside it', function (): void {
    $row = static fn (string $heading, array $points): PostOutline => new PostOutline([new PostOutlineRow($heading, '', $points, 20)]);
    $written = $row('Vì sao chọn thép', ['Tiết kiệm 30% chi phí']);
    $left = static fn (PostOutline $now, string $text): array => array_column(PostAnswerReader::section(parBrief(), PostOutline::edited($written, $now), 0,
        ['blocks' => [['kind' => 'paragraph', 'text' => PAR_TEXT.' '.$text]]])->figures, 'words');

    expect($left($row('Thép nào bền', ['Tiết kiệm 30% chi phí']), 'Tiết kiệm 30%.'))->toBe(['30%'])
        ->and($left($row('Vì sao chọn thép', ['Tiết kiệm 30% chi phí, giao trong 48 giờ']), 'Tiết kiệm 30%, giao trong 48 giờ.'))->toBe(['30%'])
        ->and($left($row('Vì sao chọn thép', ['Tiết kiệm 30% chi phí tại 10 nhà máy']), 'Có 10 nhà máy, 10 năm kinh nghiệm, kho 10 tấn.'))->toBe(['10 năm', '10 tấn'])
        ->and($left($row('Vì sao chọn thép', ['Tiết kiệm 25% chi phí']), 'Tiết kiệm 25%.'))->toBe([])
        ->and($left($row('Giao trong 48 giờ', []), 'Giao trong 48 giờ.'))->toBe([]);
});

it('lets no count of the AI\'s outline vouch when the customer adds words to it', function (string $written, string $now, string $text, string $marked): void {
    $row = static fn (string $heading): PostOutline => new PostOutline([new PostOutlineRow($heading, '', [], 20)]);
    $figures = PostAnswerReader::section(parBrief(), PostOutline::edited($row($written), $row($now)), 0, ['blocks' => [['kind' => 'paragraph', 'text' => PAR_TEXT.' '.$text]]])->figures;

    expect(array_column($figures, 'words'))->toBe([$marked]);
})->with([
    ['15 sai lầm khi chọn thép', '15 sai lầm hay gặp khi chọn thép', 'Công ty có 15 nhà máy.', '15'],
    ['5 lý do chọn thép', '5 lý do chọn thép tấm', 'Công ty có 5 nhà máy.', '5'],
    ['Mười nhà máy trên cả nước', 'Mười nhà máy khắp cả nước', 'Công ty có 10 nhà máy.', '10'],
]);

it('marks a number both the AI and the customer wrote', function (): void {
    $row = static fn (array $points): PostOutline => new PostOutline([new PostOutlineRow('Vì sao chọn thép', '', $points, 20), new PostOutlineRow('Cắt thép', '', [], 20)]);
    $edited = PostOutline::edited($row(['5 lý do chọn thép']), $row(['5 lý do chọn thép', 'Công ty có 5 nhà máy']));
    // it is still known after the outline was stored
    $outline = PostOutline::fromStorage(json_decode((string) json_encode($edited->toStorage()), true));
    $section = PostAnswerReader::section(parBrief(), $outline, 1, ['blocks' => [['kind' => 'paragraph', 'text' => PAR_TEXT.' Công ty có 5 nhà máy, bảo hành 5 năm.']]]);
    $finish = PostAnswerReader::finish(parBrief(), $outline, ['titles' => ['Chọn thép cho chi tiết máy', 'Cách chọn thép bền cho xưởng', 'Công ty có 5 nhà máy thép'], 'excerpt' => PAR_TEXT]);

    expect(array_column($section->figures, 'words'))->toBe(['5', '5 năm'])
        ->and(array_column($finish->figures, 'words'))->toBe(['5']);
});

it('marks a certificate of the outline, whoever wrote it', function (string $written, string $now): void {
    $row = static fn (string $point): PostOutline => new PostOutline([new PostOutlineRow('Vì sao chọn thép', '', [$point], 20)]);
    $reading = PostAnswerReader::section(parBrief(), PostOutline::edited($row($written), $row($now)), 0, ['blocks' => [['kind' => 'paragraph', 'text' => PAR_TEXT.' Xưởng đạt chứng nhận ISO 9001.']]]);

    expect(array_column($reading->figures, 'words'))->toBe(['đạt chứng nhận', 'ISO 9001']);
})->with([
    'written by the customer' => ['Tiết kiệm 30% chi phí', 'Tiết kiệm 30% chi phí, chưa có chứng nhận ISO 9001'],
    'written by the AI' => ['Xưởng đạt chứng nhận ISO 9001', 'Xưởng mình đạt chứng nhận ISO 9001'],
]);
