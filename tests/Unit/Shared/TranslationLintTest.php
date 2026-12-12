<?php

use App\Modules\Shared\Ai\Content\LintSeverity;
use App\Modules\Shared\Ai\Content\TranslationLint;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;

/*
 * The deterministic translation check: Block rules (empty answer, source-language leftovers, Vietnamese
 * letters in another language, numbers, placeholders, untranslated, a Google title / description over its
 * limit, a brand with no name of its own in the Google title), Warn rules (a short Google title /
 * description), and the guards against blocking a good translation.
 */

/** The codes of the Block issues of one pair. */
function lintBlocks(string $source, ?string $answer, string $to = 'en', ?TranslationContext $context = null, string $from = 'vi'): array
{
    return array_values(array_map(
        fn ($issue) => $issue->code,
        array_filter(TranslationLint::check([$source], [$answer], $from, $to, $context), fn ($issue) => $issue->severity === LintSeverity::Block),
    ));
}

it('blocks no pair of the An Vinh samples with their reference answers', function (): void {
    $data = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/ai-eval/translate/an-vinh.json'), true);
    $context = new TranslationContext('page', true, $data['context']['brand'], null, [9 => [TranslationRole::Title]]);

    foreach ($data['references'] as $to => $answers) {
        $issues = array_filter(TranslationLint::check($data['texts'], $answers, 'vi', $to, $context), fn ($i) => $i->severity === LintSeverity::Block);
        expect(array_map(fn ($i) => $to.'#'.$i->index.' '.$i->code, array_values($issues)))->toBe([]);
    }
});

it('blocks an empty or missing answer to a text, and ignores an empty source', function (): void {
    expect(lintBlocks('Liên hệ', null))->toBe(['empty_answer'])
        ->and(lintBlocks('Liên hệ', '  '))->toBe(['empty_answer'])
        ->and(lintBlocks('  ', null))->toBe([]);
});

it('blocks an answer with leftover Vietnamese sentences, by count and share (or by count alone in ja/zh/ko)', function (): void {
    $source = 'Chúng tôi có đội ngũ kỹ sư giàu kinh nghiệm và máy móc chính xác.';
    expect(lintBlocks($source, $source, 'en'))->toContain('source_language_left')
        ->and(lintBlocks($source, $source, 'ja'))->toContain('source_language_left')
        ->and(lintBlocks('Chúng tôi gia công.', 'We provide services. Chúng tôi có đội ngũ kỹ sư giàu kinh nghiệm.', 'en'))->toContain('source_language_left')
        // a few kept words in a long English sentence: under 20 %, not a leftover sentence (their letters block on their own)
        ->and(lintBlocks('Phở và bánh mì', 'We serve phở, bánh mì and many other dishes made fresh every morning for our guests here', 'en'))->toBe(['vietnamese_letters'])
        // ja/zh/ko: three words are enough whatever the share
        ->and(lintBlocks('Phở và bánh mì', '私たちは phở và bánh mì を提供しています。ご来店をお待ちしております。', 'ja'))->toContain('source_language_left')
        ->and(lintBlocks('Phở và bánh mì', '我们提供 phở và bánh mì。欢迎光临。', 'zh-TW'))->toContain('source_language_left')
        // fewer than three: not a leftover sentence, and a leftover sentence is not counted twice
        ->and(lintBlocks('Chúng tôi gia công chính xác', 'We cung cấp precision machining', 'en'))->toBe(['vietnamese_letters'])
        ->and(lintBlocks('Giờ làm việc và địa chỉ', 'Opening hours and địa chỉ', 'en'))->toBe(['vietnamese_letters'])
        ->and(lintBlocks($source, $source, 'en'))->not->toContain('vietnamese_letters');
});

it('blocks kept Vietnamese terms, names and addresses by their letters only, never as a leftover sentence', function (): void {
    $brand = new TranslationContext('page', false, 'An Vinh');
    expect(lintBlocks('Phở và bánh mì', 'Phở and bánh mì'))->toBe(['vietnamese_letters'])
        ->and(lintBlocks('Công ty TNHH Thương mại và Dịch vụ An Vinh, Nam Từ Liêm, Hà Nội', 'Công ty TNHH Thương mại và Dịch vụ An Vinh, Nam Từ Liêm, Hà Nội', 'en'))->toBe(['vietnamese_letters'])
        ->and(lintBlocks('Hà Nội: 12 Lê Lợi', "Hà Nội: 12 Lê Lợi\nĐà Nẵng: 5 Trần Phú"))->toBe(['vietnamese_letters'])
        ->and(lintBlocks('Công ty TNHH Cơ khí Chính xác An Vinh', 'Công ty TNHH Cơ khí Chính xác An Vinh', 'en', $brand))->toBe(['vietnamese_letters']);
    // the Block replaces the hint: one issue per text
    $codes = array_map(fn ($i) => $i->code, TranslationLint::check(['Phở và bánh mì'], ['Phở and bánh mì'], 'vi', 'en'));
    expect($codes)->toBe(['vietnamese_letters']);
    // words are split at spaces, punctuation and hyphens: one leftover word is no sentence, but its letters block
    expect(lintBlocks('Của hàng', 'Our của-shop', 'en'))->toBe(['vietnamese_letters']);
});

it('does not count the brand, a name inside a sentence, tags or addresses as leftovers', function (): void {
    $brand = new TranslationContext('page', false, 'Bảo Sơn Ánh', 'Bảo Sơn Ánh');
    expect(lintBlocks('Công ty Bảo Sơn Ánh', 'Bảo Sơn Ánh company', 'en', $brand))->toBe([])
        ->and(lintBlocks('Văn phòng ở Đường Nguyễn Huệ', 'Office on Đường Nguyễn Huệ street', 'en'))->toBe(['vietnamese_letters'])
        ->and(lintBlocks('Xem <a href="/giới-thiệu-ơ">thêm</a>', 'See <a href="/giới-thiệu-ơ">more</a> at https://x.vn/đồ-gá', 'en'))->toBe([]);
});

it('counts the letters French and Portuguese share with Vietnamese as theirs, but not the Vietnamese-only ones', function (): void {
    expect(lintBlocks('Chúng tôi ở gần đây', 'Nous sommes côté près de être là', 'fr'))->toBe([])
        ->and(lintBlocks('Chúng tôi ở gần đây', 'Nous của được những', 'fr'))->toBe(['source_language_left']);
});

it('treats 1.000.000 đ and 1,000,000 VND as the same number, and a date written in words as the same date', function (): void {
    expect(lintBlocks('Giá 1.000.000 đ', 'Price 1,000,000 VND', 'en'))->toBe([])
        ->and(lintBlocks('Giá 1 000 000 đ', 'Price 1,000,000 VND', 'en'))->toBe([])
        ->and(lintBlocks('Cập nhật 07/12/2026', 'Updated December 7, 2026', 'en'))->toBe([])
        ->and(lintBlocks('Cập nhật 2026-12-07', 'Updated 07/12/2026', 'en'))->toBe([])
        ->and(lintBlocks('Dung sai ±0,005 mm', 'Tolerance ±0.005 mm', 'en'))->toBe([])
        ->and(lintBlocks('Phòng 007', 'Room 7', 'en'))->toBe([]);
});

it('blocks a figure of three digits or more that changed, was lost or was added', function (): void {
    $issues = TranslationLint::check(['Giá 1.500.000 đ'], ['Price 1,200,000 VND'], 'vi', 'en');

    expect($issues)->toHaveCount(1)
        ->and($issues[0]->code)->toBe('numbers_differ')
        ->and($issues[0]->severity)->toBe(LintSeverity::Block)
        ->and($issues[0]->detail)->toContain('1500000')->toContain('1200000');
    expect(lintBlocks('Từ năm 2026', 'Since 2025'))->toBe(['numbers_differ'])
        ->and(lintBlocks('Gồm 600 trạm', 'Includes stations'))->toBe(['numbers_differ'])
        ->and(lintBlocks('Gồm trạm', 'Includes 600 stations'))->toBe(['numbers_differ']);
});

it('only warns when 1-2 digit numbers are only lost or only added (weekdays, months, ordinals), and normalises times', function (): void {
    foreach ([['Thứ 2 - Thứ 6: 8h00 - 17h30', 'Monday - Friday: 8:00 AM - 5:30 PM'], ['tháng 12', 'December'], ['Lần thứ 2', 'the second time'], ['Gồm 6 trạm', 'Includes stations'], ['Gồm trạm', 'Includes 6 stations']] as [$source, $answer]) {
        $issues = TranslationLint::check([$source], [$answer], 'vi', 'en');
        expect(array_filter($issues, fn ($i) => $i->severity === LintSeverity::Block))->toBe([]);
    }
    expect(array_map(fn ($i) => $i->code, TranslationLint::check(['tháng 12'], ['December'], 'vi', 'en')))->toContain('small_numbers_differ')
        ->and(lintBlocks('Mở cửa 8h00 - 17h30', 'Open 08:00 - 17:30'))->toBe([])
        ->and(lintBlocks('Mở cửa 5h chiều', 'Open at 5 PM'))->toBe([])
        ->and(lintBlocks('Hotline 1900 1234', 'Hotline 1900 1234'))->toBe([]);
});

it('blocks a time, percentage or small number that was changed', function (): void {
    expect(lintBlocks('Mở cửa 8h00', 'Open from 9:00 AM'))->toContain('times_differ')
        ->and(lintBlocks('Giảm 30%', '50% off'))->toContain('numbers_differ')
        ->and(lintBlocks('Giảm 30%', '30 percent off'))->toBe([])
        ->and(lintBlocks('Bảo hành 12 tháng', '24-month warranty'))->toContain('numbers_differ')
        ->and(lintBlocks('Nhịp chuyền giảm từ 60 xuống 28 giây', 'Cycle time fell from 60 to 82 seconds'))->toContain('numbers_differ');
});

it('blocks a placeholder the answer holds and the source lacks, and keeps one both hold', function (): void {
    expect(lintBlocks('Xem thêm', 'See [more…]'))->toBe(['placeholder_left'])
        ->and(lintBlocks('Xem thêm', 'See {{ more }}'))->toBe(['placeholder_left'])
        ->and(lintBlocks('Xin chào {{ name }}', 'Hello {{ name }}'))->toBe([])
        ->and(lintBlocks('Xem [1]', 'See [1]'))->toBe([]);
});

it('blocks a title, excerpt or Google text left unchanged at any length, but not the brand', function (): void {
    $title = new TranslationContext('page', true, 'Cơ Khí Chính Xác An Vinh', roles: [0 => [TranslationRole::Title]]);

    expect(lintBlocks('Giới thiệu', 'Giới thiệu', 'en', $title))->toContain('untranslated')
        ->and(lintBlocks('Gia công chính xác', 'Gia công chính xác', 'en', $title))->toContain('untranslated')
        ->and(lintBlocks('Giới thiệu', 'About Us', 'en', $title))->toBe([])
        ->and(lintBlocks('Cơ Khí Chính Xác An Vinh', 'Cơ Khí Chính Xác An Vinh', 'en', $title))->toBe([])
        // a proper name (every word capitalized) kept as it is is only a hint
        ->and(lintBlocks('Nguyễn Văn An', 'Nguyễn Văn An', 'en', $title))->not->toContain('untranslated')
        // body text (no role): a bare label kept is only a hint
        ->and(lintBlocks('Công ty TNHH Cơ khí Chính xác An Vinh', 'Công ty TNHH Cơ khí Chính xác An Vinh', 'en', new TranslationContext('page', true, null)))->not->toContain('untranslated');
});

it('blocks an answer identical to a source of three words or more that has Vietnamese letters', function (): void {
    expect(lintBlocks('Chúng tôi gia công chính xác của', 'Chúng tôi gia công chính xác của'))->toContain('untranslated')
        // two words, a name, a bare label with few Vietnamese words, or a source with no Vietnamese letter: left alone
        ->and(lintBlocks('Công ty TNHH Cơ khí Chính xác An Vinh', 'Công ty TNHH Cơ khí Chính xác An Vinh'))->not->toContain('untranslated')
        ->and(lintBlocks('Gia công', 'Gia công'))->not->toContain('untranslated')
        ->and(lintBlocks('CNC machining center', 'CNC machining center'))->toBe([])
        ->and(lintBlocks('Cơ Khí Chính Xác An Vinh', 'Cơ Khí Chính Xác An Vinh', 'en', new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh')))->toBe([]);
});

it('warns on a short Google title or description and blocks a long one, by role and language', function (): void {
    $context = new TranslationContext('page', false, null, null, [0 => [TranslationRole::SeoTitle], 1 => [TranslationRole::SeoDescription]]);
    $issues = TranslationLint::check(['Tiêu đề', 'Mô tả'], ['Short', str_repeat('word ', 40)], 'vi', 'en', $context);

    expect(array_map(fn ($i) => [$i->index, $i->code, $i->severity], $issues))->toBe([
        [0, 'seo_title_length', LintSeverity::Warn],
        [1, 'seo_description_too_long', LintSeverity::Block],
    ]);
    // the same 20 characters are a good title in Japanese (half the limits) and a short one in English
    $title = new TranslationContext('page', false, null, null, [0 => [TranslationRole::SeoTitle]]);
    expect(TranslationLint::check(['Tiêu đề'], [str_repeat('あ', 20)], 'vi', 'ja', $title))->toBe([])
        ->and(TranslationLint::check(['Tiêu đề'], [str_repeat('a', 45)], 'vi', 'en', $title))->toBe([]);
});

it('quotes at most 40 characters of the offending token in a detail', function (): void {
    $long = str_repeat('x', 100);
    $issues = TranslationLint::check(['Xin chào'], ['Hello [bad '.$long.']'], 'vi', 'en');

    expect($issues[0]->code)->toBe('placeholder_left')
        ->and(mb_strlen($issues[0]->detail))->toBeLessThan(90)
        ->and($issues[0]->detail)->not->toContain($long);
});

it('keeps no website, brand or customer name in the rule files, and a version', function (): void {
    expect(TranslationRules::VERSION)->not->toBe('');
    foreach (glob(dirname(__DIR__, 3).'/app/Modules/Shared/Ai/Content/*.php') as $file) {
        $code = (string) file_get_contents($file);
        // the rulebook cites its source once (the engine's name); nothing else may be a tenant's
        $code = str_replace('Bảo Sơn Content Engine', '', $code);
        expect($code)->not->toMatch('/An Vinh|Bảo Sơn|baoson|anvinh/iu');
    }
});

it('blocks a Google title over 60 characters and a description over 160, counting every character, and lets the limit itself pass', function (): void {
    $context = new TranslationContext('page', false, null, null, [0 => [TranslationRole::SeoTitle], 1 => [TranslationRole::SeoDescription]]);
    $title = str_repeat('Ab, cd ', 8).'Abcde';               // 61 characters, spaces and commas included
    $description = str_repeat('Abc, def. ', 16).'A';        // 161

    $issues = TranslationLint::check(['Tiêu đề', 'Mô tả'], [$title, $description], 'vi', 'en', $context);
    expect(array_map(fn ($i) => [$i->index, $i->code, $i->severity], $issues))->toBe([
        [0, 'seo_title_too_long', LintSeverity::Block],
        [1, 'seo_description_too_long', LintSeverity::Block],
    ])
        ->and($issues[0]->detail)->toContain('has 61 characters')->toContain('at most 60')
        ->and($issues[1]->detail)->toContain('has 161 characters')->toContain('at most 160');
    // exactly at the limit: no issue; the limits are halved in Japanese, Chinese and Korean
    expect(TranslationLint::check(['Tiêu đề', 'Mô tả'], [mb_substr($title, 0, 60), mb_substr($description, 0, 160)], 'vi', 'en', $context))->toBe([])
        ->and(lintBlocks('Tiêu đề', str_repeat('安', 31), 'ja', new TranslationContext('page', roles: [0 => [TranslationRole::SeoTitle]])))->toBe(['seo_title_too_long'])
        ->and(lintBlocks('Tiêu đề', str_repeat('安', 30), 'ja', new TranslationContext('page', roles: [0 => [TranslationRole::SeoTitle]])))->toBe([])
        // only the Google title and description have a limit
        ->and(lintBlocks('Tiêu đề', $description, 'en', new TranslationContext('page', roles: [0 => [TranslationRole::Title]])))->toBe([]);
});

it('blocks a Google title holding a Vietnamese brand the website has no name for in that language, and nothing else of the brand', function (): void {
    $seo = [0 => [TranslationRole::SeoTitle]];
    $none = new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh', null, $seo);
    expect(lintBlocks('Đào tạo | Cơ Khí Chính Xác An Vinh', 'Training | Cơ Khí Chính Xác An Vinh', 'en', $none))->toBe(['vietnamese_letters', 'brand_in_seo_title'])
        ->and(lintBlocks('Đào tạo | Cơ Khí Chính Xác An Vinh', 'Training', 'en', $none))->toBe([])
        // the website has its own English name: that one is used
        ->and(lintBlocks('Đào tạo | Cơ Khí Chính Xác An Vinh', 'Training | An Vinh Precision', 'en', new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh', 'An Vinh Precision', $seo)))->toBe([])
        // a brand with no Vietnamese letter reads the same in English: it may stay
        ->and(lintBlocks('Đào tạo | BS Tech', 'Training | BS Tech', 'en', new TranslationContext('page', false, 'BS Tech', null, $seo)))->toBe([])
        // the title, the short description and the body keep the brand as it is
        ->and(lintBlocks('Cơ Khí Chính Xác An Vinh tuyển dụng', 'Cơ Khí Chính Xác An Vinh is hiring', 'en', new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh', null, [0 => [TranslationRole::Title]])))->toBe([])
        ->and(lintBlocks('Cơ Khí Chính Xác An Vinh tuyển dụng', 'Cơ Khí Chính Xác An Vinh is hiring', 'en', new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh', null, [0 => [TranslationRole::Excerpt]])))->toBe([])
        ->and(lintBlocks('Cơ Khí Chính Xác An Vinh tuyển dụng', 'We at Cơ Khí Chính Xác An Vinh are hiring', 'en', new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh')))->toBe([])
        // the Google description has no exception for the brand's letters
        ->and(lintBlocks('Mô tả', 'Training by Cơ Khí Chính Xác An Vinh', 'en', new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh', null, [0 => [TranslationRole::SeoDescription]])))->toBe(['vietnamese_letters'])
        // in Vietnamese nothing of this applies
        ->and(lintBlocks('Training | An Vinh', 'Đào tạo | Cơ Khí Chính Xác An Vinh', 'vi', $none, 'en'))->toBe([]);
});

it('blocks every Vietnamese-only letter, capitals included, in a text whose language is not Vietnamese', function (): void {
    $only = 'ăđơưĩũĂĐƠƯĨŨ';
    for ($code = 0x1EA0; $code <= 0x1EF9; $code++) {
        $only .= mb_chr($code);
    }
    foreach (mb_str_split($only) as $letter) {
        foreach (['en', 'de', 'fr', 'ja', 'zh'] as $to) {
            expect(lintBlocks('Xưởng', 'Plant X'.$letter.'Y', $to))->toBe(['vietnamese_letters'], "{$letter} in {$to}");
        }
    }
    // a decomposed letter counts as its composed form
    expect(lintBlocks('Xưởng', "Plant Xu\u{031B}\u{0309}Y", 'en'))->toBe(['vietnamese_letters']);
});

it('counts â ê ô and the acute, grave and tilde vowels only in a word the source holds, and never in a language that writes them', function (): void {
    expect(lintBlocks('Gia công cơ khí', 'Precision công machining', 'en'))->toBe(['vietnamese_letters'])
        ->and(lintBlocks('Gia công chính xác', 'Precision machining xác', 'en'))->toBe(['vietnamese_letters'])
        // the same letters in a word of the answer's own (a loanword, a name) are not Vietnamese
        ->and(lintBlocks('Quán cà phê', 'A café with crêpes in the old town near the river', 'en'))->toBe([])
        ->and(lintBlocks('Quán cà phê', 'Ein Café im Zentrum', 'de'))->toBe([])
        // French, Spanish, Portuguese… write them: only the Vietnamese-only letters count there
        ->and(lintBlocks('Gia công là chính', 'La fête est là, à côté du théâtre', 'fr'))->toBe([])
        ->and(lintBlocks('Gia công', 'Mecanizado de precisión además', 'es'))->toBe([])
        ->and(lintBlocks('Gia công', 'Usinagem de precisão', 'pt'))->toBe([])
        // the Vietnamese-only letters a language writes itself: Romanian ă, Croatian đ
        ->and(lintBlocks('Gia công', 'Prelucrare de precizie în țară', 'ro'))->toBe([])
        ->and(lintBlocks('Gia công', 'Obrada u Đakovu', 'hr'))->toBe([])
        // Japanese and Chinese letters are never Vietnamese
        ->and(lintBlocks('Đào tạo an toàn định kỳ', '定期的な安全研修', 'ja'))->toBe([])
        ->and(lintBlocks('Đào tạo an toàn định kỳ', '定期安全培训', 'zh'))->toBe([])
        ->and(lintBlocks('Đào tạo an toàn định kỳ', '定期安全培训 Hà Nội', 'zh'))->toBe(['vietnamese_letters'])
        ->and(lintBlocks('Gia công', '精密 công', 'ja'))->toBe(['vietnamese_letters']);
});

it('blocks the av1 English Google title and description: too long, the brand with no English name, its letters', function (): void {
    $context = new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh', null, [0 => [TranslationRole::SeoTitle], 1 => [TranslationRole::SeoDescription]]);
    $title = 'Periodic Occupational Safety Training | Cơ Khí Chính Xác An Vinh';
    $description = 'Periodic occupational safety training for workers at precision mechanical workshops: safe operation of CNC machines, fire prevention and first aid, certified every year.';
    $description .= str_repeat('.', 179 - mb_strlen($description));
    expect(mb_strlen($title))->toBe(64)->and(mb_strlen($description))->toBe(179);

    $issues = TranslationLint::check(['Huấn luyện an toàn định kỳ | Cơ Khí Chính Xác An Vinh', 'Huấn luyện an toàn lao động định kỳ'], [$title, $description], 'vi', 'en', $context);

    expect(array_map(fn ($i) => [$i->index, $i->code], array_values(array_filter($issues, fn ($i) => $i->isBlock()))))->toBe([
        [0, 'vietnamese_letters'],
        [0, 'seo_title_too_long'],
        [0, 'brand_in_seo_title'],
        [1, 'seo_description_too_long'],
    ]);
});
