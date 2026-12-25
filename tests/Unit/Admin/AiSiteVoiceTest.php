<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Ai\AiSiteVoice;

/*
 * The website's stored notes are held to what a note may say at every read, whatever wrote them.
 */

it('leaves out a stored note that says more than how to write', function (string $note): void {
    expect(AiSiteVoice::notes(['notes' => [$note, 'Câu ngắn, rõ ý.']], 'Minh Trí'))->toBe(['Câu ngắn, rõ ý.']);
})->with([
    'a person and a phone number' => 'Kết bài: gọi 0912 345 678 gặp anh Nam.',
    'a person' => 'Hay kể chuyện của anh Nam ở xưởng.',
    'a price' => 'Nhắc giá thép 15.000 đồng một ký.',
    'an e-mail' => 'Gửi thư về lienhe@example.com.',
    'a link' => 'Mời đọc thêm ở https://example.com/a.',
    'another company' => 'Hay so với Hòa Phát.',
    'a certificate' => 'Đạt chứng nhận ISO 9001.',
    'an AI service' => 'Viết như ChatGPT.',
    'HTML' => '<b>Câu ngắn</b>',
    'over the limit' => str_repeat('a', AiSiteVoice::NOTE_CHARS + 1),
    'nothing' => '  ',
]);

it('keeps the notes on the manner, the website\'s own name in them too, up to the most there may be', function (): void {
    $many = array_map(static fn (int $i): string => 'câu ngắn '.str_repeat('a', $i), range(1, AiSiteVoice::NOTES + 2));

    expect(AiSiteVoice::notes(['notes' => ['Hay dùng tên Minh Trí.', 7, 'Câu ngắn.']], 'Minh Trí'))->toBe(['Hay dùng tên Minh Trí.', 'Câu ngắn.'])
        ->and(AiSiteVoice::notes(['notes' => ['Hay dùng tên Minh Trí.']]))->toBe([])
        ->and(AiSiteVoice::notes(['notes' => $many]))->toBe(array_slice($many, 0, AiSiteVoice::NOTES))
        ->and(AiSiteVoice::notes(null))->toBe([]);
});
