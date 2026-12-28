<?php

use App\Modules\Admin\Support\Ai\MailAnswerLanguage;

/*
 * Whether the AI's answer for an automatic mail is still in the source language. The copy is used without
 * anyone reading it first, but an honest translation must not be refused either: asking again gives the same
 * answer, and refusals pause the website's AI. So a message too short, or too full of names, to tell is kept.
 */

const MAL_NAMES = ['Bảo Sơn', 'Bao Son Mechanical', 'Công ty cổ phần đầu tư và phát triển Bảo Sơn'];

const MAL_VI = '<p>Chào {customer_name}, cảm ơn bạn đã liên hệ. Chúng tôi đã nhận được lời nhắn và sẽ trả lời trong hai ngày làm việc.</p>';
const MAL_EN = '<p>Hello {customer_name}, thank you for contacting us. We received your message and will reply within two working days.</p>';
const MAL_JA = '<p>{customer_name}様、お問い合わせありがとうございます。内容を確認のうえ、二営業日以内にご返信いたします。</p>';
const MAL_ZH = '<p>{customer_name}，您好！我们已收到您的留言，将在两个工作日内尽快回复您。感谢您的支持。</p>';

/** What a mail may hold that the website did not enter as its own: two addresses, a company, products. */
const MAL_ADDRESS = 'số 12 đường Lê Lợi, phường Bến Nghé, quận 1, thành phố Hồ Chí Minh';
const MAL_WORKSHOP = 'lô C5 đường số 7, khu công nghiệp Tân Bình, phường Tây Thạnh, quận Tân Phú';
const MAL_COMPANY = 'Công ty trách nhiệm hữu hạn một thành viên thương mại và dịch vụ kỹ thuật Minh Phát';
const MAL_PRODUCTS = 'CNC Vertical Machining Center VMC 850 Pro with automatic tool changer and coolant pump, Fanuc Oi MF Plus controller, BT40 spindle, Renishaw OMP40 probe';

/** Five sentences of a mail in each language, the same ones in the same order. */
const MAL_SENTENCES = [
    'vi' => ['Cảm ơn bạn đã liên hệ với chúng tôi.', 'Chúng tôi đã nhận được lời nhắn của bạn.', 'Nhân viên sẽ gọi lại trong hai ngày làm việc.', 'Nếu cần gấp, bạn vui lòng gọi số đường dây nóng.', 'Rất mong được phục vụ bạn trong thời gian tới.'],
    'en' => ['Thank you for contacting us.', 'We have received your message.', 'Our staff will call back within two working days.', 'If it is urgent, please call our hotline.', 'We look forward to serving you soon.'],
    'ja' => ['お問い合わせありがとうございます。', 'メッセージを受け取りました。', '二営業日以内に担当者がご連絡いたします。', 'お急ぎの場合はお電話ください。', '今後ともよろしくお願いいたします。'],
    'zh' => ['感谢您联系我们。', '我们已收到您的留言。', '工作人员将在两个工作日内回电。', '如有急事，请拨打热线。', '期待为您服务。'],
];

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
        // the subject alone was left as it was: short, it may be a name or a word both languages use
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

it('refuses a Vietnamese mail with most of its sentences left, whatever the language asked for', function (string $to): void {
    $mail = static fn (int $translated): bool => malUntranslated('vi', $to,
        ['Cảm ơn {customer_name}', implode(' ', MAL_SENTENCES['vi'])],
        [MAL_SENTENCES[$to][0], implode(' ', [...array_slice(MAL_SENTENCES[$to], 0, $translated), ...array_slice(MAL_SENTENCES['vi'], $translated)])],
    );

    expect($mail(0))->toBeTrue()
        ->and($mail(1))->toBeTrue()
        ->and($mail(2))->toBeTrue()
        // one short sentence left, and none
        ->and($mail(4))->toBeFalse()
        ->and($mail(5))->toBeFalse();
})->with(['en', 'ja', 'zh']);

it('refuses a short body left as it was under a translated subject, vi > ja', function (): void {
    expect(malUntranslated('vi', 'ja',
        ['Cảm ơn bạn đã liên hệ với xưởng', 'Chúng tôi sẽ trả lời bạn sớm nhất'],
        ['お問い合わせありがとうございます', 'Chúng tôi sẽ trả lời bạn sớm nhất'],
    ))->toBeTrue();
});

it('keeps a short mail with addresses, bank details or product names left as they are', function (string $from, string $to, string $source, string $answer): void {
    foreach ([MAL_ADDRESS, MAL_ADDRESS.'. '.MAL_WORKSHOP, 'Ngân hàng TMCP Ngoại thương Việt Nam, chi nhánh Tân Bình, CÔNG TY TNHH MỘT THÀNH VIÊN CƠ KHÍ MINH PHÁT. '.MAL_ADDRESS, MAL_PRODUCTS, ...($from === 'vi' ? [MAL_COMPANY] : [])] as $same) {
        expect(malUntranslated($from, $to, ['{order_code}', $source.$same], ['{order_code}', $answer.$same]))->toBeFalse();
    }
})->with([
    'vi > en' => ['vi', 'en', 'Cảm ơn bạn. Đơn hàng: ', 'Thank you. Your order: '],
    'vi > ja' => ['vi', 'ja', 'Cảm ơn bạn. Đơn hàng: ', 'ありがとうございます。ご注文：'],
    'vi > zh' => ['vi', 'zh', 'Cảm ơn bạn. Đơn hàng: ', '感谢您。订单：'],
    'en > vi' => ['en', 'vi', 'Thank you. Your order: ', 'Cảm ơn bạn. Đơn hàng: '],
    'en > ja' => ['en', 'ja', 'Thank you. Your order: ', 'ありがとうございます。ご注文：'],
    'en > zh' => ['en', 'zh', 'Thank you. Your order: ', '感谢您。订单：'],
]);

it('keeps a short mail whose company or product names hold words like «không» and «cảm»', function (string $to, string $answer): void {
    foreach ([
        'Bu lông thép không gỉ M8, Đai ốc thép không gỉ M8, Cảm biến tiệm cận, Cảm biến nhiệt độ',
        'Công ty Thép Không Gỉ Minh Phát, đại lý máy nén khí không dầu, cảm biến không dây',
    ] as $same) {
        expect(malUntranslated('vi', $to,
            ['{order_code}', "Chào {customer_name}, đơn hàng {order_code} đã được gửi đi. {$same}."],
            ['{order_code}', "{$answer}{$same}."],
        ))->toBeFalse();
    }
})->with([
    'vi > en' => ['en', 'Hello {customer_name}, your order {order_code} has been shipped. '],
    'vi > ja' => ['ja', '{customer_name}様、ご注文{order_code}を発送いたしました。'],
    'vi > zh' => ['zh', '{customer_name}，您的订单{order_code}已发货。'],
]);

it('refuses a formal mail of which only the greeting was translated', function (string $to, string $greeting): void {
    $rest = 'Đơn hàng {order_code} giao thành công ngày hôm nay, mời quý khách kiểm tra hàng và xác nhận giúp trong hai ngày làm việc. Trân trọng kính chào quý khách.';

    expect(malUntranslated('vi', $to, ['Cảm ơn bạn', "Cảm ơn bạn. {$rest}"], [$greeting, "{$greeting} {$rest}"]))->toBeTrue();
})->with([
    'vi > en' => ['en', 'Thank you.'],
    'vi > ja' => ['ja', 'ありがとうございます。'],
    'vi > zh' => ['zh', '谢谢您。'],
]);

it('keeps a short mail signed with the website\'s own slogan, and refuses it when the slogan is not known', function (): void {
    $slogan = 'Chúng tôi không bán hàng, chúng tôi bán niềm tin';
    $untranslated = static fn (array $names): bool => MailAnswerLanguage::untranslated(
        ['body' => "Chào {customer_name}, đơn hàng {order_code} đã được gửi đi. Trân trọng, Cơ khí Minh Phát. {$slogan}."],
        ['body' => "Hello {customer_name}, your order {order_code} has been shipped. Regards, Cơ khí Minh Phát. {$slogan}."],
        'vi', 'en', $names,
    );

    expect($untranslated([$slogan]))->toBeFalse()->and($untranslated([]))->toBeTrue();
});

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
    'four paints named as the shop names them, vi > en' => ['vi', 'en',
        '<p>Chào {customer_name}, đơn hàng {order_code} đã được gửi đi. Sơn trong nhà Dulux 5L, Sơn trong nhà Jotun 5L, Sơn trong nhà Kova 5L, Sơn trong nhà Nippon 5L</p>',
        '<p>Hello {customer_name}, your order {order_code} has been shipped. Sơn trong nhà Dulux 5L, Sơn trong nhà Jotun 5L, Sơn trong nhà Kova 5L, Sơn trong nhà Nippon 5L</p>'],
    'a button named as it is on the website, vi > en' => ['vi', 'en',
        '<p>Mở mục «Đơn hàng của tôi» để theo dõi.</p>',
        '<p>Open «Đơn hàng của tôi» to follow your order.</p>'],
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
    // the second answer, the same words in no order, takes the longest to compare
    $source = implode(' ', array_map(static fn (int $i): string => 'từ'.chr(97 + $i % 26).chr(97 + intdiv($i, 26) % 26), range(0, 3999)));
    $words = explode(' ', $source);
    shuffle($words);
    $started = hrtime(true);

    expect(malUntranslated('vi', 'en', ['', $source], ['', 'Dear customer '.$source]))->toBeTrue()
        ->and(MailAnswerLanguage::untranslated(['body' => $source], ['body' => implode(' ', $words)], 'vi', 'fr'))->toBeFalse()
        ->and((hrtime(true) - $started) / 1_000_000_000)->toBeLessThan(10.0);
});
