<?php

declare(strict_types=1);

use App\Modules\Shared\Ai\Content\PostAnswerReader;
use App\Modules\Shared\Ai\Content\VoiceNotes;
use App\Modules\Shared\Ai\PostWriterAgent;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostStep;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Ai\Writing\PostVoice;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;

/*
 * The manner of writing the AI learns from the website's own posts: the notes that come with an outline say how to
 * write and nothing else, a bad one never costs the outline, and an answer without them is read as it always was.
 */

function vntBrief(?PostVoice $voice = null, array $samples = [], bool $siteVoice = false): PostBrief
{
    return new PostBrief('Chọn thép làm nhà xưởng', PostKind::News, PostAudience::Retail, PostTone::Plain, PostLength::Short, 'vi',
        brand: 'Minh Trí', samples: $samples, siteVoice: $siteVoice, voice: $voice);
}

/** An outline the reader accepts. */
function vntOutline(array $with = []): array
{
    $row = static fn (string $about): array => ['heading' => "Chọn {$about} cho nhà xưởng", 'question' => "Nên chọn {$about} thế nào?", 'points' => ["Cách xem {$about} trước khi đặt"], 'words' => 150, 'part' => 'none'];

    return ['rows' => [$row('loại thép'), $row('độ dày'), $row('lớp sơn'), $row('nơi bán')], ...$with];
}

it('keeps a note that says how to write', function (string $note): void {
    expect(VoiceNotes::read([$note], 'Minh Trí'))->toBe([$note]);
})->with([
    'Xưng «chúng tôi», gọi người đọc là «anh/chị».',
    'Gọi người đọc là Quý khách. Câu ngắn, rõ ý.',
    'Hay dùng tên Minh Trí thay cho «chúng tôi».',
    'Viết tiếng Việt giản dị, ít từ chuyên môn.',
    'Speaks to the reader as "you"; short, warm sentences.',
    '「お客様」と呼びかけ、です・ます調の短い文で書く。',
    '称呼读者为“您”,句子简短。',
    'Giọng văn miền Nam, dí dỏm.',
    'Không viết HOA cả từ. Không dùng Markdown.',
    'Use British English spelling, or US spelling.',
    'Avoid ALL CAPS; put headings in Title Case.',
    '同様の表現を避け、多様な言い回しを使う。',
    '読者様と呼ぶ。',
    '称呼客户先生/女士。',
    '称呼读者为先生或女士。',
]);

it('leaves out a note that holds more than a manner', function (mixed $note): void {
    expect(VoiceNotes::read([$note, 'Câu ngắn, rõ ý.'], 'Minh Trí'))->toBe(['Câu ngắn, rõ ý.']);
})->with([
    'a figure' => 'Mỗi câu dưới 20 chữ.',
    'a bare number' => 'Mở bài bằng câu số 2.',
    'a handle' => 'Kết bài bằng @xuongcokhi.',
    'a price' => 'Hay nhắc giá năm triệu đồng.',
    'a phone number' => 'Kết bài bằng số 0912 345 678.',
    'an e-mail' => 'Kết bài bằng lienhe@example.com.',
    'a link' => 'Mời đọc thêm ở https://example.com/a.',
    'a website' => 'Mời đọc thêm ở example.com/gia.',
    'a person' => 'Hay kể chuyện của anh Nam ở xưởng.',
    'a person first' => 'Nguyễn Văn Nam là người kể chuyện.',
    'another company' => 'Hay so với Hòa Phát khi nói về thép.',
    'a company in capitals' => 'FPT được nhắc ở mỗi bài.',
    'a person behind a short title' => 'Mr. Tuan often tells stories.',
    'a person behind an initial' => 'J. Smith opens with a question.',
    'a person in capitals' => 'Kể chuyện chị HOA.',
    'a company that starts with a country' => 'US Steel is mentioned first.',
    'a company that starts with the brand' => 'Minh Trí Steel hay được nhắc.',
    'a Japanese person' => '田中様に呼びかける文体。',
    'a Japanese person whose name ends like a word' => '本多様に呼びかける文体。',
    'a Chinese person' => '常提到王先生。',
    'a Chinese company' => '常提到大华有限公司。',
    'an AI service' => 'Viết giống như chatgpt.',
    'HTML' => '<b>Câu ngắn</b>',
    'too long' => str_repeat('câu ngắn ', 30),
    'nothing' => '  ',
    'no text' => [['Câu ngắn']],
]);

it('leaves out a note that opens a sentence with a name the posts hold', function (string $note, string $sample): void {
    expect(VoiceNotes::read([$note, 'Câu ngắn, rõ ý.'], 'Minh Trí', ['Bài mở đầu.', $sample]))->toBe(['Câu ngắn, rõ ý.']);
})->with([
    'a company' => ['Vingroup được nhắc ở đầu bài.', 'Khu đô thị do Vingroup làm chủ đầu tư.'],
    'a person' => ['Lan thường mở bài bằng câu hỏi.', 'Xưởng của chị Lan ở Củ Chi.'],
    'a person in the second sentence' => ['Gọi người đọc là Bạn. Tuấn hay kể chuyện.', 'Theo anh Tuấn, sơn phải khô.'],
    'a name behind a colon' => ['Lan hay kể chuyện.', 'Tác giả: Lan'],
    'a name in capitals' => ['Vingroup được nhắc ở đầu bài.', 'Dự án của VINGROUP'],
    'a name behind the brand' => ['Steel hay được nhắc.', 'Minh Trí Steel nhận gia công.'],
    'behind Mr.' => ['Tuan often tells stories.', 'Mr. Tuan, our foreman, says many people buy too much steel.'],
    'behind Dr.' => ['Smith opens with a question.', 'We asked Dr. Smith about it.'],
    'behind KS.' => ['Tuấn hay kể chuyện.', 'Theo KS. Tuấn, sơn phải khô.'],
    'behind ThS.' => ['Lan mở bài bằng câu hỏi.', 'Bài do ThS. Lan viết.'],
    'behind TP.' => ['Vinh được nhắc ở đầu bài.', 'Kho hàng ở TP. Vinh mở cửa cả tuần.'],
    'behind PGS.TS.' => ['Lan mở bài bằng câu hỏi.', 'Bài do PGS.TS. Lan viết.'],
    'behind Th.S.' => ['Lan mở bài bằng câu hỏi.', 'Bài do Th.S. Lan viết.'],
    'behind an initial' => ['Smith opens with a question.', 'We asked J. Smith about it.'],
    'behind an abbreviation not known as a title' => ['Bình hay kể chuyện.', 'Theo Kts. Bình, sơn phải khô.'],
    'a title and a common word' => ['Hoa mở bài bằng câu hỏi.', 'Hôm qua chị Hoa trồng hoa. Vườn hoa rộng, hoa đẹp.'],
    'a post and a common word' => ['Bình hay kể chuyện.', 'Giám đốc Bình uống trà. Cái bình cũ, bình mới, bình to.'],
    'a short title and a common word' => ['Mai hay kể chuyện.', 'Bài do ThS. Mai viết. Ngày mai nghỉ, mai lại học, mai thi.'],
    'a full name and a common word' => ['An hay kể chuyện.', 'Cảm ơn Cao Thị An. Làm việc an toàn là an tâm, an lòng.'],
    'a full name on a line of its own' => ['Nam hay kể chuyện.', "Nguyễn Văn Nam\nThép nam châm, nam nữ đều dùng."],
    'more often a name than a word' => ['Lan hay kể chuyện.', 'Khách hỏi Lan về giá. Cuối tuần Lan bận. Vườn có hoa lan.'],
    'a title in a heading in title case' => ['Smith opens with a question.', 'Ask Dr. Smith About Steel Prices'],
    'a list of names' => ['Pomina hay được nhắc.', 'Hòa Phát, Việt Nhật, Pomina'],
    'a Chinese person before a word of manner' => ['王强的故事放在开头。', '师傅王强说,很多客户买多了。'],
    'letters written apart' => [Normalizer::normalize('Tuấn hay kể chuyện.', Normalizer::FORM_D), 'Theo anh Tuấn, sơn phải khô.'],
    'a Japanese person' => ['山田は短い文で書く。', '工場長の山田が答えます。'],
    'a Japanese company in Katakana' => ['トヨタの話から始める。', '今年はトヨタに納めました。'],
    'Chinese companies' => ['常提到华为和小米。', '我们为华为供货。'],
]);

it('keeps a note on the manner whose words the posts hold too', function (string $note, string $sample): void {
    expect(VoiceNotes::read([$note], 'Minh Trí', [$sample]))->toBe([$note]);
})->with([
    'a word at the start of a sentence' => ['Câu ngắn, rõ ý.', "Thép tốt. Câu chuyện bắt đầu ở xưởng.\nCâu hỏi hay gặp"],
    'a word in small letters' => ['Mở bài bằng câu hỏi.', 'Xưởng mở cửa cả tuần.'],
    'a word of the brand' => ['Minh họa bằng ví dụ gần gũi.', 'Thép do Minh Trí cung cấp.'],
    'a word of address' => ['Bạn là cách gọi người đọc.', 'Chúc Bạn một ngày vui.'],
    'a language' => ['Việt hóa từ chuyên môn.', 'Tài liệu tiếng Việt có sẵn.'],
    'Japanese' => ['「お客様」と呼びかけ、短い文章で丁寧に書く。', 'お客様へ。文章は丁寧に読みます。'],
    'Chinese' => ['称呼读者为“您”,句子简短。', '读者来信:句子简短,称呼亲切。'],
    'a sentence behind a short name' => ['Bài viết ngắn gọn.', 'Tuần này xưởng đón chị Lan. Bài viết sau sẽ kể tiếp, mời đọc bài sau.'],
    'a word the post writes small as often' => ['Use short sentences.', 'We use steel. How to Use Steel'],
    'a mark between Japanese words' => ['短く、多く書かない。', '一日、多くの鉄骨を運びます。'],
    'a heading in title case' => ['Short sentences, one idea each.', "Keep It Short: Use One Plan\nOur team keeps two brands."],
    'a Vietnamese heading in title case' => ['Hỏi người đọc một câu ở đầu bài.', "Câu Hỏi Thường Gặp\nXưởng mở cửa cả tuần."],
]);

it('loses one ordinary note on the manner at most beside a post on everyday work', function (string $post, array $notes): void {
    $lost = array_filter($notes, static fn (string $note): bool => VoiceNotes::read([$note], 'Minh Trí', [$post]) === []);

    expect(count($lost))->toBeLessThanOrEqual(1, implode(' | ', $lost));
})->with([
    'English' => [
        "How to Choose the Right Steel for Your Workshop\nA workshop needs a strong frame that is easy to put up. We usually tell customers to start with the load of the roof.\nAsk Before You Buy\nMr. Tuan, our foreman, says many people buy too much steel. Send us your drawings and we will answer the same day.\nKeep It Short: Use One Plan\nOur team in Cu Chi keeps two brands in stock.",
        ['Short sentences, one idea each.', 'Use plain words and explain technical terms.', 'Use lists for steps.', 'Choose active verbs over passive ones.', 'Before a long list, say why it matters.', 'Ask the reader a question in each section.', 'Keep paragraphs short.', 'End with a gentle invitation.'],
    ],
    'Japanese' => [
        "工場に合う鉄骨の選び方\n工場には丈夫で組み立てやすい鉄骨が必要です。職人の田中によると、計算せずに買いすぎるお客様が多いそうです。\n専門的な内容も、わかりやすく説明します。身近な例を使ってご紹介します。お気軽にお問い合わせください。",
        ['専門用語はわかりやすく説明する。', '身近な例を使う。', '職人の話を交える。', '結論を先に述べる。', '手順は箇条書きにする。', '親しみやすい言葉を選ぶ。', '見出しは疑問形にする。'],
    ],
    'Chinese' => [
        "如何为厂房选择钢材\n师傅王强说,很多客户因为没有仔细计算而买多了。把图纸发给我们,当天就能得到答复。\n我们会用通俗易懂的语言介绍每个步骤,并举生活中的例子。欢迎随时联系我们,也欢迎来工厂参观。",
        ['结尾温和地邀请读者联系。', '多用生活中的例子。', '步骤用列表写。', '语言通俗易懂。', '介绍步骤时逐条说明。', '讲师傅的故事来说明道理。', '用词朴实,不堆砌辞藻。'],
    ],
]);

it('reads long posts in a time that grows with their length alone', function (string $part): void {
    $read = static fn (int $times): array => VoiceNotes::read(['Câu ngắn, rõ ý.'], 'Minh Trí', array_fill(0, 3, str_repeat($part, $times)));
    $start = hrtime(true);

    expect($read(20_000))->toBe(['Câu ngắn, rõ ý.'])
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(5.0);
})->with(['dots' => '.', 'marks' => '."', 'capitals' => 'Ab ', 'one long word' => 'Aa', 'Han' => '山田', 'spaces' => ' .  ', 'lines' => "Ab\n",
    'titles' => 'Mr. ', 'titles without a space' => 'Mr.', 'names' => 'anh Lan ', 'family names' => 'Nguyễn ', 'initials' => 'A.B.C.D. ']);

it('keeps eight notes and eighty words at most, each note once', function (): void {
    $note = static fn (int $i): string => 'câu ngắn '.str_repeat('a', $i + 1);
    $long = static fn (int $i): string => trim(str_repeat('rõ ', 29)).' '.str_repeat('b', $i + 1);

    expect(VoiceNotes::read(array_map($note, range(1, 12))))->toHaveCount(PostVoice::NOTES)
        ->and(VoiceNotes::read([$note(1), $note(1)]))->toBe([$note(1)])
        // the third would pass eighty words; a short one after it still fits
        ->and(VoiceNotes::read([$long(1), $long(2), $long(3), $note(1)]))->toBe([$long(1), $long(2), $note(1)]);
});

it('reads the notes beside an outline, and never fails the outline for them', function (mixed $voice, array $kept): void {
    $brief = vntBrief(new PostVoice(samples: ['Chúng tôi viết câu ngắn.']));
    $reading = PostAnswerReader::outline($brief, vntOutline(['voice' => $voice]));

    expect($reading->problems)->toBe([])
        ->and($reading->value?->voice)->toBe($kept)
        ->and($reading->value?->outline->rows)->toHaveCount(4);
})->with([
    'good and bad' => [['Câu ngắn, rõ ý.', 'Gọi số 0912 345 678.'], ['Câu ngắn, rõ ý.']],
    'a text' => ['Câu ngắn', []],
    'an object' => [['a' => ['b' => 1]], []],
    'nothing' => [null, []],
]);

it('reads the notes of an outline beside the posts they were made from', function (): void {
    $brief = vntBrief(new PostVoice(samples: ['Khu đô thị do Vingroup làm chủ đầu tư.']));
    $reading = PostAnswerReader::outline($brief, vntOutline(['voice' => ['Vingroup được nhắc ở đầu bài.', 'Câu ngắn, rõ ý.']]));

    expect($reading->problems)->toBe([])->and($reading->value?->voice)->toBe(['Câu ngắn, rõ ý.']);
});

it('reads an answer with no notes, and refuses notes nobody asked for, as before', function (): void {
    $learning = vntBrief(new PostVoice(samples: ['Chúng tôi viết câu ngắn.']));

    expect(PostAnswerReader::outline($learning, vntOutline())->value?->voice)->toBe([])
        ->and(PostAnswerReader::outline(vntBrief(), vntOutline())->value)->not->toBeNull()
        ->and(PostAnswerReader::outline(vntBrief(), vntOutline(['voice' => []]))->value)->toBeNull()
        ->and(PostAnswerReader::outline(vntBrief(new PostVoice(siteNotes: ['Câu ngắn.'])), vntOutline(['voice' => []]))->value)->toBeNull()
        ->and(PostAnswerReader::outline($learning, vntOutline(['more' => []]))->value)->toBeNull();
});

it('stores the choices of a manner only when made, and never what was read for a call', function (): void {
    $plain = vntBrief(new PostVoice(notes: ['Câu ngắn.']))->toStorage();
    $made = vntBrief(new PostVoice(notes: ['Câu ngắn.']), ['01JZZZZZZZZZZZZZZZZZZZZZZZ'], true)->toStorage();

    expect($plain)->not->toHaveKeys(['samples'])->not->toHaveKeys(['site_voice'])->not->toHaveKeys(['voice'])
        ->and(PostBrief::fromStorage($plain))->toEqual(vntBrief())
        ->and(PostBrief::fromStorage($made))->toEqual(vntBrief(null, ['01JZZZZZZZZZZZZZZZZZZZZZZZ'], true))
        ->and(fn () => PostBrief::fromStorage([...$plain, 'other' => 1]))->toThrow(PostStorageException::class)
        ->and(fn () => PostBrief::fromStorage([...$plain, 'samples' => [1]]))->toThrow(PostStorageException::class)
        ->and((new PostBriefLimits)->problem(vntBrief(null, ['a', 'b', 'c', 'd']))?->field)->toBe('samples');
});

it('asks for notes with the outline alone, and only when there are posts to learn from', function (): void {
    $fields = static fn (PostStep $step, ?PostVoice $voice): array => array_keys((new PostWriterAgent($step, vntBrief($voice)))->schema(new JsonSchemaTypeFactory));
    $learning = new PostVoice(samples: ['Chúng tôi viết câu ngắn.']);

    expect($fields(PostStep::Outline, $learning))->toBe(['rows', 'voice'])
        ->and($fields(PostStep::Outline, null))->toBe(['rows'])
        ->and($fields(PostStep::Outline, new PostVoice(siteNotes: ['Câu ngắn.'])))->toBe(['rows'])
        ->and($fields(PostStep::Section, $learning))->toBe(['blocks']);
});

it('writes no word of a sample or a note into the instructions, and keeps the shared part the same', function (PostStep $step): void {
    $voice = new PostVoice(['MAU-BAI-VIET'], ['GHI-CHU-BAI'], ['GHI-CHU-WEBSITE']);
    $agent = new PostWriterAgent($step, vntBrief($voice));
    $shared = new ReflectionMethod(PostWriterAgent::class, 'sharedPart');

    expect($agent->instructions())->not->toContain('MAU-BAI-VIET')->not->toContain('GHI-CHU-BAI')->not->toContain('GHI-CHU-WEBSITE')
        ->toContain('"voice_notes" before "website_voice"')
        ->and($shared->invoke($agent))->toBe($shared->invoke(new PostWriterAgent($step, vntBrief())))
        ->and((new PostWriterAgent($step, vntBrief()))->instructions())->not->toContain('voice_');
})->with([PostStep::Outline, PostStep::Section, PostStep::Finish]);
