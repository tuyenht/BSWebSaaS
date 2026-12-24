<?php

use App\Modules\Admin\Support\Ai\MailAnswerLanguage;

/*
 * Whether the AI's answer for an automatic mail is still in the source language, judged on the message as a
 * whole. An honest translation must never be refused: asking again gives the same answer. So a message too
 * short to tell is kept, and the member reads the copy.
 */

const MAL_NAMES = ['Bảo Sơn', 'Bao Son Mechanical', 'Công ty cổ phần đầu tư và phát triển Bảo Sơn'];

const MAL_VI = '<p>Chào {customer_name}, cảm ơn bạn đã liên hệ. Chúng tôi đã nhận được lời nhắn và sẽ trả lời trong hai ngày làm việc.</p>';
const MAL_EN = '<p>Hello {customer_name}, thank you for contacting us. We received your message and will reply within two working days.</p>';
const MAL_JA = '<p>{customer_name}様、お問い合わせありがとうございます。内容を確認のうえ、二営業日以内にご返信いたします。</p>';
const MAL_ZH = '<p>{customer_name}，您好！我们已收到您的留言，将在两个工作日内尽快回复您。感谢您的支持。</p>';

/** @param array{string, string} $source
 * @param  array{string, string}  $answer */
function malUntranslated(string $from, string $to, array $source, array $answer): bool
{
    return MailAnswerLanguage::untranslated(
        ['subject' => $source[0], 'body' => $source[1]],
        ['subject' => $answer[0], 'body' => $answer[1]],
        $from, $to, MAL_NAMES,
    );
}

it('keeps an honest translation between every two languages', function (string $from, string $to): void {
    $mails = [
        'vi' => ['Cảm ơn {customer_name}', MAL_VI],
        'en' => ['Thank you {customer_name}', MAL_EN],
        'ja' => ['お問い合わせありがとうございます', MAL_JA],
        'zh' => ['感谢您的留言', MAL_ZH],
    ];

    expect(malUntranslated($from, $to, $mails[$from], $mails[$to]))->toBeFalse()
        // and refuses the same mail sent back as it was
        ->and(malUntranslated($from, $to, $mails[$from], $mails[$from]))->toBeTrue()
        // the subject alone was left as it was: the member reads and saves the copy
        ->and(malUntranslated($from, $to, $mails[$from], [$mails[$from][0], $mails[$to][1]]))->toBeFalse()
        // the subject alone was translated: the message is still in the source language
        ->and(malUntranslated($from, $to, $mails[$from], [$mails[$to][0], $mails[$from][1]]))->toBeTrue();
})->with([
    ['vi', 'en'], ['vi', 'ja'], ['vi', 'zh'],
    ['en', 'vi'], ['en', 'ja'], ['en', 'zh'],
    ['ja', 'vi'], ['ja', 'en'], ['ja', 'zh'],
    ['zh', 'vi'], ['zh', 'en'], ['zh', 'ja'],
]);

it('refuses an answer still in the source language', function (string $from, string $to, string $source, string $answer): void {
    expect(malUntranslated($from, $to, ['', $source], ['', $answer]))->toBeTrue();
})->with([
    'one word changed, vi > en' => ['vi', 'en', MAL_VI, str_replace('Chào', 'Dear', MAL_VI)],
    'some words changed in several places, vi > en' => ['vi', 'en', MAL_VI, str_replace(['Chào', 'hai ngày', 'lời nhắn'], ['Dear', 'two days', 'message'], MAL_VI)],
    'half of it translated, vi > en' => ['vi', 'en', MAL_VI, '<p>Hello {customer_name}, thank you for contacting us. Chúng tôi đã nhận được lời nhắn và sẽ trả lời trong hai ngày làm việc.</p>'],
    'all capitals, vi > en' => ['vi', 'en', 'CẢM ƠN QUÝ KHÁCH ĐÃ LIÊN HỆ VỚI CHÚNG TÔI', 'CẢM ƠN QUÝ KHÁCH ĐÃ LIÊN HỆ VỚI CHÚNG TÔI'],
    'another case, vi > en' => ['vi', 'en', 'Cam on quy khach da lien he voi chung toi', 'Cam On Quy Khach Da Lien He Voi Chung Toi'],
    'every word capitalized, vi > ja' => ['vi', 'ja', 'Cảm Ơn Quý Khách Đã Liên Hệ', 'Cảm Ơn Quý Khách Đã Liên Hệ'],
    'another language with other letters, vi > zh' => ['vi', 'zh', MAL_VI, MAL_EN],
    'a few words, en > ja' => ['en', 'ja', 'Thank you for contacting us', 'Thank you for contacting us'],
    'one word changed, en > ja' => ['en', 'ja', MAL_EN, str_replace('Hello', 'Hi', MAL_EN)],
    'one word changed, en > vi' => ['en', 'vi', MAL_EN, str_replace('Hello', 'Chào', MAL_EN)],
    'one character changed, ja > en' => ['ja', 'en', MAL_JA, str_replace('二', '三', MAL_JA)],
    'one character changed, ja > zh' => ['ja', 'zh', MAL_JA, str_replace('二', '三', MAL_JA)],
    'other punctuation, zh > ja' => ['zh', 'ja', MAL_ZH, str_replace(['，', '。'], ['、', '. '], MAL_ZH)],
    'another language with the same letters, zh > vi' => ['zh', 'vi', MAL_ZH, MAL_JA],
    'the words of a text gone, its variables left' => ['vi', 'en', 'Cảm ơn {customer_name}', '{customer_name}'],
]);

it('keeps what is rightly the same in both languages, and what is too short to tell', function (string $from, string $to, string $source, string $answer): void {
    expect(malUntranslated($from, $to, ['', $source], ['', $answer]))->toBeFalse();
})->with([
    'the brand and the legal name' => ['vi', 'en', 'Bảo Sơn – Công ty cổ phần đầu tư và phát triển Bảo Sơn', 'Bảo Sơn – Công ty cổ phần đầu tư và phát triển Bảo Sơn'],
    'the brand in the other language' => ['vi', 'en', 'Cơ khí Bảo Sơn', 'Bao Son Mechanical'],
    'a name' => ['vi', 'en', 'Nguyễn Văn An', 'Nguyễn Văn An'],
    'a company not known as the website\'s' => ['vi', 'en', 'Công ty Minh Phát', 'Công ty Minh Phát'],
    'a dish' => ['vi', 'en', 'Phở bò', 'Phở bò'],
    'two words' => ['en', 'ja', 'Thank you', 'Thank you'],
    'a short Japanese subject' => ['ja', 'en', '注文確認メール', '注文確認メール'],
    'a short Chinese one' => ['zh', 'ja', '订单确认', '订单确认'],
    'variables alone' => ['vi', 'en', '{site_name} – {customer_name}', '{site_name} – {customer_name}'],
    'a number' => ['vi', 'en', '1900 1234', '1900 1234'],
    'addresses alone' => ['vi', 'ja', 'https://baoson.example.com/lien-he hotro@baoson.example.com', 'https://baoson.example.com/lien-he hotro@baoson.example.com'],
    'the legal name signing a short mail, vi > en' => ['vi', 'en',
        '<p>Cảm ơn bạn.</p><p>Trân trọng,<br>Công ty cổ phần đầu tư và phát triển Bảo Sơn</p>',
        '<p>Thank you.</p><p>Regards,<br>Công ty cổ phần đầu tư và phát triển Bảo Sơn</p>'],
    'the legal name in capitals right after a Japanese word' => ['vi', 'ja',
        '<p>Trân trọng, CÔNG TY CỔ PHẦN ĐẦU TƯ VÀ PHÁT TRIỂN BẢO SƠN</p>',
        '<p>敬具CÔNG TY CỔ PHẦN ĐẦU TƯ VÀ PHÁT TRIỂN BẢO SƠN</p>'],
    'a street address, vi > en' => ['vi', 'en',
        '<p>Cảm ơn bạn đã nhắn, chúng tôi sẽ trả lời trong hai ngày làm việc. Địa chỉ: số 12 đường Lê Lợi, phường Bến Nghé, quận 1</p>',
        '<p>Thank you for your message, we will reply within two working days. Address: số 12 đường Lê Lợi, phường Bến Nghé, quận 1</p>'],
    'a street address, vi > ja' => ['vi', 'ja',
        '<p>Cảm ơn bạn. Địa chỉ: số 12 đường Lê Lợi, phường Bến Nghé, quận 1</p>',
        '<p>ありがとうございます。住所：số 12 đường Lê Lợi, phường Bến Nghé, quận 1</p>'],
    'a street address, vi > zh' => ['vi', 'zh',
        '<p>Cảm ơn bạn. Địa chỉ: số 12 đường Lê Lợi, phường Bến Nghé, quận 1</p>',
        '<p>感谢您的来信。地址：số 12 đường Lê Lợi, phường Bến Nghé, quận 1</p>'],
    'English product names in a Vietnamese mail' => ['en', 'vi',
        '<p>Your order of the CNC Milling Machine VMC 850 Pro has been shipped today.</p>',
        '<p>Đơn hàng CNC Milling Machine VMC 850 Pro của bạn đã được gửi hôm nay.</p>'],
    'words both Chinese and Japanese write the same' => ['zh', 'ja',
        '<p>东京电力工业株式会社：订单已确认，我们将于明日发货，请注意查收。</p>',
        '<p>東京電力工業株式会社：ご注文を確認しました。明日発送いたしますので、お受け取りください。</p>'],
]);

it('reads a name typed with combining marks, and a «<» of plain text as text', function (): void {
    $source = 'Trân trọng, '.Normalizer::normalize(MAL_NAMES[2], Normalizer::FORM_D);

    expect(malUntranslated('vi', 'en', ['', $source], ['', 'Thank you. Regards, '.Normalizer::normalize(MAL_NAMES[2], Normalizer::FORM_D)]))->toBeFalse()
        ->and(malUntranslated('vi', 'en', ['Giá < 5 triệu và > 3 triệu', MAL_VI], ['Giá < 5 triệu và > 3 triệu', MAL_VI]))->toBeTrue();
});

it('tells the longest mail in a moment', function (): void {
    $source = implode(' ', array_map(static fn (int $i): string => 'từ'.chr(97 + $i % 26).chr(97 + intdiv($i, 26) % 26), range(0, 3999)));
    $words = explode(' ', $source);
    shuffle($words);
    $started = hrtime(true);

    expect(malUntranslated('vi', 'en', ['', $source], ['', 'Dear customer '.$source]))->toBeTrue()
        ->and(MailAnswerLanguage::untranslated(['body' => $source], ['body' => implode(' ', $words)], 'vi', 'fr'))->toBeTrue()
        ->and((hrtime(true) - $started) / 1_000_000_000)->toBeLessThan(10.0);
});
