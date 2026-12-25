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
    'a Japanese person' => '田中様に呼びかける文体。',
    'a Chinese company' => '常提到大华有限公司。',
    'an AI service' => 'Viết giống như chatgpt.',
    'HTML' => '<b>Câu ngắn</b>',
    'too long' => str_repeat('câu ngắn ', 30),
    'nothing' => '  ',
    'no text' => [['Câu ngắn']],
]);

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
