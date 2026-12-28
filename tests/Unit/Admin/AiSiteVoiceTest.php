<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Ai\AiSiteVoice;
use Carbon\CarbonImmutable;

/*
 * The website's stored notes are held to what a note may hold at every read, whatever wrote them: what can be told
 * for certain is refused, and no word is taken for a name.
 */

it('leaves out a stored note that holds what a note may not', function (string $note): void {
    expect(AiSiteVoice::notes(['notes' => [$note, 'Câu ngắn, rõ ý.']]))->toBe(['Câu ngắn, rõ ý.']);
})->with([
    'a phone number' => 'Kết bài: gọi 0912 345 678.',
    'a phone number in wide digits' => '電話は０９０にかける。',
    'a price' => 'Nhắc giá thép 15.000 đồng một ký.',
    'a price in words' => 'Hay nhắc giá năm triệu đồng.',
    'a price in words without its currency' => 'Nhắc giá năm triệu.',
    'a share in words' => 'Giảm một phần ba giá.',
    'a percentage in words' => 'Giảm ba mươi phần trăm.',
    'a larger count in words' => 'Mỗi câu dưới ba mươi chữ.',
    'a figure' => 'Mỗi câu dưới 20 chữ.',
    'an e-mail' => 'Gửi thư về lienhe@example.com.',
    'a handle' => 'Kết bài bằng @xuongcokhi.',
    'a handle with a wide sign' => '最后写＠gongchang。',
    'a link' => 'Mời đọc thêm ở https://example.com/a.',
    'a website' => 'End with example.com.',
    'a numbered standard' => 'Đạt chứng nhận ISO 9001.',
    'an AI service' => 'Viết như ChatGPT.',
    'HTML' => '<b>Câu ngắn</b>',
    'Markdown' => 'Viết **đậm** ý chính.',
    'over the limit' => str_repeat('a', AiSiteVoice::NOTE_CHARS + 1),
    'nothing' => '  ',
    'nothing to see' => "\u{200B}\u{00A0}",
]);

it('keeps an ordinary note, whatever its words and capitals', function (string $note): void {
    expect(AiSiteVoice::notes(['notes' => [$note]]))->toBe([$note]);
})->with([
    'Xưng «chúng tôi», gọi người đọc là «anh/chị».',
    'Gọi người đọc là Quý khách. Câu ngắn, rõ ý.',
    'Viết theo giọng Hà Nội.',
    'Giọng văn miền Nam, dí dỏm.',
    'Không viết HOA cả từ. Không dùng Markdown.',
    'Hay dùng tên Minh Trí thay cho «chúng tôi».',
    'Mỗi đoạn hai câu, mở bài bằng một câu hỏi.',
    'Viết tắt ISO thì giải thích ở lần đầu.',
    'Use the Oxford comma.',
    'Use British English spelling, or US spelling.',
    'Avoid ALL CAPS; put headings in Title Case.',
    'Two short paragraphs per section.',
    'お子様向けに書く。',
    'お子様にもわかる言葉で書く。',
    '奥様方に話しかける口調。',
    '神様のような敬語は使わない。',
    '「お客様」と呼びかけ、です・ます調の短い文で書く。',
    '季節の話題から始める。',
    '称呼读者为“您”，句子简短。',
    '称呼客户先生/女士。',
    '描写味道和香气。',
    '偶尔开个小玩笑。',
]);

it('keeps the notes on one line, up to the most there may be', function (): void {
    $many = array_map(static fn (int $i): string => 'câu ngắn '.str_repeat('a', $i), range(1, AiSiteVoice::NOTES + 2));

    expect(AiSiteVoice::notes(['notes' => ["Câu ngắn,\n rõ ý.", 7, ['Câu dài.'], 'Câu ngắn.']]))->toBe(['Câu ngắn, rõ ý.', 'Câu ngắn.'])
        ->and(AiSiteVoice::notes(['notes' => $many]))->toBe(array_slice($many, 0, AiSiteVoice::NOTES))
        ->and(AiSiteVoice::notes(['notes' => 'Câu ngắn.']))->toBe([])
        ->and(AiSiteVoice::notes(null))->toBe([]);
});

it('reads a row written before anything could be learned', function (): void {
    $old = ['on' => true, 'notes' => ['Câu ngắn.'], 'from' => [], 'made_at' => null, 'made_by' => null];

    expect([AiSiteVoice::sources($old), AiSiteVoice::learned($old), AiSiteVoice::run($old)])->toBe([[], null, null])
        ->and([AiSiteVoice::sources(null), AiSiteVoice::learned(null), AiSiteVoice::run(null)])->toBe([[], null, null]);
});

it('takes of the stored sources names of posts alone, each once, up to the most there may be', function (): void {
    $ulids = array_map(static fn (int $i): string => '01JZZZZZZZZZZZZZZZZZZZZZZ'.$i, range(1, 7));

    expect(AiSiteVoice::sources(['from' => [$ulids[0], $ulids[0], 7, "' or 1=1", ...$ulids]]))->toBe(array_slice($ulids, 0, AiSiteVoice::SOURCES))
        ->and(AiSiteVoice::sources(['from' => $ulids[0]]))->toBe([]);
});

it('reads a learning as failed once its time is over, or when it cannot tell', function (?string $at, string $state, string $reason): void {
    CarbonImmutable::setTestNow('2026-05-01 12:00:00');
    $run = AiSiteVoice::run(['run' => ['id' => 'R', 'state' => 'learning', 'at' => $at, 'by' => 7, 'posts' => ['A', 3]]]);
    CarbonImmutable::setTestNow();

    expect($run)->toMatchArray(['id' => 'R', 'state' => $state, 'reason' => $reason, 'by' => 7, 'posts' => ['A'], 'asked' => false]);
})->with([
    'just started' => ['2026-05-01T12:00:00+00:00', 'learning', ''],
    'at its last second' => ['2026-05-01T11:30:00+00:00', 'learning', ''],
    'over' => ['2026-05-01T11:29:59+00:00', 'failed', 'fault'],
    'no start' => [null, 'failed', 'fault'],
    'a start that is no time' => ['hôm qua', 'failed', 'fault'],
]);

it('takes no choices for learned when there are none', function (): void {
    expect(AiSiteVoice::learned(['learned' => ['manner' => [], 'posts' => 2, 'at' => 'x']]))->toBeNull()
        ->and(AiSiteVoice::learned(['learned' => 'lists.often']))->toBeNull()
        ->and(AiSiteVoice::learned(['learned' => ['manner' => ['lists.often', 7], 'posts' => 2, 'at' => 'x']]))->toBe(['manner' => ['lists.often'], 'posts' => 2, 'at' => 'x']);
});
