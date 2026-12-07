<?php

use App\Modules\Shared\Ai\Content\LintSeverity;
use App\Modules\Shared\Ai\Content\TranslationLint;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;

/*
 * The deterministic translation check: Block rules (empty answer, source-language leftovers, numbers,
 * placeholders, untranslated), Warn rules (Google title / description length), and the guards against
 * blocking a good translation.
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

it('blocks an answer that still holds two Vietnamese words, and one that holds a single one is let through', function (): void {
    expect(lintBlocks('Chúng tôi gia công chính xác', 'We cung cấp precision machining', 'en'))->toBe([])
        ->and(lintBlocks('Chúng tôi gia công chính xác', 'We gia công chính precision machining', 'en'))->toBe(['source_language_left'])
        // a word with ơ left in English, twice
        ->and(lintBlocks('Thời gian giờ làm việc', 'Opening giờ and thời gian', 'en'))->toBe(['source_language_left']);
});

it('does not count the brand, a name inside a sentence, tags or addresses as leftovers', function (): void {
    $brand = new TranslationContext('page', false, 'Bảo Sơn Ánh', 'Bảo Sơn Ánh');
    expect(lintBlocks('Công ty Bảo Sơn Ánh', 'Bảo Sơn Ánh company', 'en', $brand))->toBe([])
        ->and(lintBlocks('Văn phòng ở Đường Nguyễn Huệ', 'Office on Đường Nguyễn Huệ street', 'en'))->toBe([])
        ->and(lintBlocks('Xem <a href="/giới-thiệu-ơ">thêm</a>', 'See <a href="/giới-thiệu-ơ">more</a> at https://x.vn/đồ-gá', 'en'))->toBe([]);
});

it('counts the letters French and Portuguese share with Vietnamese as theirs, but not the Vietnamese-only ones', function (): void {
    expect(lintBlocks('Chúng tôi ở gần đây', 'Nous sommes côté près de être là', 'fr'))->toBe([])
        ->and(lintBlocks('Chúng tôi ở gần đây', 'Nous sommes ở gần đây', 'fr'))->toBe(['source_language_left']);
});

it('treats 1.000.000 đ and 1,000,000 VND as the same number, and a date written in words as the same date', function (): void {
    expect(lintBlocks('Giá 1.000.000 đ', 'Price 1,000,000 VND', 'en'))->toBe([])
        ->and(lintBlocks('Giá 1 000 000 đ', 'Price 1,000,000 VND', 'en'))->toBe([])
        ->and(lintBlocks('Cập nhật 07/12/2026', 'Updated December 7, 2026', 'en'))->toBe([])
        ->and(lintBlocks('Cập nhật 2026-12-07', 'Updated 07/12/2026', 'en'))->toBe([])
        ->and(lintBlocks('Dung sai ±0,005 mm', 'Tolerance ±0.005 mm', 'en'))->toBe([])
        ->and(lintBlocks('Phòng 007', 'Room 7', 'en'))->toBe([]);
});

it('blocks a number that changed, was lost or was added', function (): void {
    $issues = TranslationLint::check(['Nhịp chuyền giảm từ 60 xuống 28 giây'], ['Cycle time fell from 60 to 82 seconds'], 'vi', 'en');

    expect($issues)->toHaveCount(1)
        ->and($issues[0]->code)->toBe('numbers_differ')
        ->and($issues[0]->severity)->toBe(LintSeverity::Block)
        ->and($issues[0]->detail)->toContain('28')->toContain('82');
    expect(lintBlocks('Gồm 6 trạm', 'Includes stations'))->toBe(['numbers_differ'])
        ->and(lintBlocks('Gồm trạm', 'Includes 6 stations'))->toBe(['numbers_differ']);
});

it('blocks a placeholder the answer holds and the source lacks, and keeps one both hold', function (): void {
    expect(lintBlocks('Xem thêm', 'See [more…]'))->toBe(['placeholder_left'])
        ->and(lintBlocks('Xem thêm', 'See {{ more }}'))->toBe(['placeholder_left'])
        ->and(lintBlocks('Xin chào {{ name }}', 'Hello {{ name }}'))->toBe([])
        ->and(lintBlocks('Xem [1]', 'See [1]'))->toBe([]);
});

it('blocks an answer identical to a source of three words or more that has Vietnamese letters', function (): void {
    expect(lintBlocks('Gia công chính xác', 'Gia công chính xác'))->toContain('untranslated')
        // two words, a name, or a source with no Vietnamese letter: left alone
        ->and(lintBlocks('Gia công', 'Gia công'))->not->toContain('untranslated')
        ->and(lintBlocks('CNC machining center', 'CNC machining center'))->toBe([])
        ->and(lintBlocks('Cơ Khí Chính Xác An Vinh', 'Cơ Khí Chính Xác An Vinh', 'en', new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh')))->toBe([]);
});

it('warns, never blocks, on the length of a Google title and description, by role and language', function (): void {
    $context = new TranslationContext('page', false, null, null, [0 => [TranslationRole::SeoTitle], 1 => [TranslationRole::SeoDescription]]);
    $issues = TranslationLint::check(['Tiêu đề', 'Mô tả'], ['Short', str_repeat('word ', 40)], 'vi', 'en', $context);

    expect(array_map(fn ($i) => [$i->index, $i->code, $i->severity], $issues))->toBe([
        [0, 'seo_title_length', LintSeverity::Warn],
        [1, 'seo_description_length', LintSeverity::Warn],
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
