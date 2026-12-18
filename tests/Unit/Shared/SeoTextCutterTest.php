<?php

use App\Modules\Shared\Ai\Content\SeoTextCutter;
use App\Modules\Shared\Ai\Content\TranslationLint;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;

/*
 * Shortening a translated Google title or description still over its limit, without an AI call: at a
 * title separator, a sentence end or a word boundary, never inside a word, never past the limit, with
 * no ellipsis and no dangling linking word.
 */

function cutTitle(string $text, string $language = 'en'): string
{
    return SeoTextCutter::fit($text, TranslationRules::range(TranslationRules::TITLE_RANGE, $language), $language, true);
}

function cutDescription(string $text, string $language = 'en'): string
{
    return SeoTextCutter::fit($text, TranslationRules::range(TranslationRules::DESCRIPTION_RANGE, $language), $language, false);
}

it('leaves a text exactly at its limit as it is', function (): void {
    $title = str_repeat('x', 59).'y';
    $description = str_repeat('Safety training ', 10);   // 160 with its last space

    expect(cutTitle($title))->toBe($title)
        ->and(cutDescription($description))->toBe($description);
});

it('cuts a description one character over its limit at the last word boundary', function (): void {
    $description = str_repeat('Safety training ', 10).'X';   // 161

    expect(mb_strlen($description))->toBe(161)
        ->and(cutDescription($description))->toBe(rtrim(str_repeat('Safety training ', 10)));
});

it('cuts at the last sentence end within the limit when what stays is long enough', function (): void {
    $description = 'Yearly safety training for every workshop team, with machines, fire drills and first aid. Book a course for your whole team today and get a certificate for each worker.';

    expect(mb_strlen($description))->toBeGreaterThan(160)
        ->and(cutDescription($description))->toBe('Yearly safety training for every workshop team, with machines, fire drills and first aid.');
});

it('cuts at a word boundary when the only sentence end leaves less than the shortest length', function (): void {
    $description = 'Training. Yearly safety training for every workshop team with machines fire drills and first aid and a certificate for each worker of the team and the whole region';
    $out = cutDescription($description);

    expect(mb_strlen($description))->toBe(163)
        ->and($out)->toBe('Training. Yearly safety training for every workshop team with machines fire drills and first aid and a certificate for each worker of the team and the whole');
});

it('never ends on a comma, a dash or a linking word, and adds no ellipsis', function (): void {
    $out = cutTitle('Safety training for every workshop team in the region, and the');   // 62

    expect($out)->toBe('Safety training for every workshop team in the region')
        ->and(SeoTextCutter::fit('Safety training for workshop teams, and the rest of the year', [10, 40], 'en', false))->toBe('Safety training for workshop teams')
        ->and($out)->not->toContain('…');
});

it('cuts a title at its separator first, when the part before it is long enough', function (): void {
    expect(cutTitle('Periodic Occupational Safety Training | Cơ Khí Chính Xác An Vinh'))->toBe('Periodic Occupational Safety Training')
        ->and(cutTitle('Periodic Occupational Safety Training: Courses for Every Workshop Team'))->toBe('Periodic Occupational Safety Training')
        // the part before the separator is under the shortest length: a word cut instead
        ->and(cutTitle('Training | Periodic Occupational Safety Courses For Every Workshop Team'))->toBe('Training | Periodic Occupational Safety Courses For Every');
});

it('cuts a word with no space in it at the limit rather than leave it over', function (): void {
    expect(cutTitle(str_repeat('a', 70)))->toBe(str_repeat('a', 60));
});

it('never cuts inside an emoji sequence or between a letter and a mark that stays separate', function (): void {
    // the man-ZWJ-woman sequence straddles the limit: it goes whole (the word-boundary cut ends before it)
    expect(cutDescription(str_repeat('f', 159)."\u{1F468}\u{200D}\u{1F469}".'tail'))->toBe(str_repeat('f', 159))
        // a Latin letter with a combining mark NFC has no single character for stays one character (the character cut: no word end inside the limit)
        ->and(cutTitle(str_repeat('a', 59).'q'."\u{0301}".'tail'))->toBe(str_repeat('a', 59));
});

it('counts Vietnamese letters as one character each, even when they arrive decomposed', function (): void {
    $decomposed = (string) Normalizer::normalize('Đào tạo an toàn lao động định kỳ cho mọi tổ đội xưởng cơ khí và', Normalizer::FORM_D);
    $out = cutTitle($decomposed, 'vi');

    expect(strlen($decomposed))->toBeGreaterThan(strlen((string) Normalizer::normalize($decomposed, Normalizer::FORM_C)))
        ->and($out)->toBe('Đào tạo an toàn lao động định kỳ cho mọi tổ đội xưởng cơ khí')
        ->and(TranslationLint::length($out))->toBeLessThanOrEqual(60);
});

it('keeps Japanese and Chinese within their half limit at a word end', function (): void {
    $ja = '定期的な労働安全研修、すべての工場チームのための機械と火災と応急手当の講習';   // 37
    $zh = '专业机械加工服务为各类工厂提供高精度零件定制和快速交付以及完善的售后支持服务';   // 38

    expect(cutTitle($ja, 'ja'))->toBe('定期的な労働安全研修、すべての工場チームのための機械と火災と')
        ->and(mb_strlen(cutTitle($zh, 'zh')))->toBeLessThanOrEqual(30)->toBeGreaterThanOrEqual(15)
        ->and(cutTitle(str_repeat('安', 40), 'ja'))->toBe(str_repeat('安', 30));
});

it('shortens only the Google texts among the answers, and counts them', function (): void {
    $long = str_repeat('Safety training ', 12);
    $context = new TranslationContext('post', roles: [0 => [TranslationRole::Title], 1 => [TranslationRole::SeoTitle], 2 => [TranslationRole::SeoDescription]]);

    $out = SeoTextCutter::answers([$long, $long, $long, $long, null], 'en', $context);

    expect($out['cut'])->toBe(2)
        ->and($out['answers'][0])->toBe($long)
        ->and(mb_strlen((string) $out['answers'][1]))->toBeLessThanOrEqual(60)
        ->and(mb_strlen((string) $out['answers'][2]))->toBeLessThanOrEqual(160)
        ->and($out['answers'][3])->toBe($long)
        ->and($out['answers'][4])->toBeNull()
        ->and(SeoTextCutter::answers([$long], 'en', null))->toBe(['answers' => [$long], 'cut' => 0]);
});

it('cuts Thai, written without spaces, at a whole word', function (): void {
    $thai = 'การฝึกอบรมความปลอดภัยในการทำงานประจำปีสำหรับทุกทีมงานในโรงงานเครื่องกลที่มีความแม่นยำสูง';
    $out = cutTitle($thai, 'th');

    expect(TranslationLint::length($thai))->toBeGreaterThan(60)
        ->and(TranslationLint::length($out))->toBeLessThanOrEqual(60)->toBeGreaterThanOrEqual(30)
        ->and($out)->toBe('การฝึกอบรมความปลอดภัยในการทำงานประจำปีสำหรับทุกทีมงานใน')
        ->and(mb_substr($thai, mb_strlen($out), 1))->not->toBe('ท');
});

it('keeps a capitalised or short-form word that only looks like a linking word', function (): void {
    expect(SeoTextCutter::fit('Safety courses for every team that chooses Plan A or Plan B today', [10, 52], 'en', false))->toBe('Safety courses for every team that chooses Plan A')
        ->and(SeoTextCutter::fit('Safety courses for every workshop that wants to Sign In today', [10, 55], 'en', false))->toBe('Safety courses for every workshop that wants to Sign In')
        ->and(SeoTextCutter::fit('Đào tạo an toàn cho mọi tổ đội xưởng và một chiếc bàn là phẳng', [10, 56], 'vi', false))->toBe('Đào tạo an toàn cho mọi tổ đội xưởng và một chiếc bàn là');
});

it('prefers a cut that keeps the figures the source has', function (): void {
    $answer = 'Yearly safety training for every workshop team, with machines, fire drills and first aid. Book 450 courses now and get a certificate for each worker in the whole region today.';
    $source = 'Đào tạo an toàn hằng năm cho mọi tổ đội xưởng, có máy móc, diễn tập cháy và sơ cứu. Đặt 450 khóa ngay và nhận chứng chỉ cho từng công nhân.';
    $range = [70, 160];

    expect(mb_strlen($answer))->toBeGreaterThan(160)
        ->and(SeoTextCutter::fit($answer, $range, 'en', false))->toBe('Yearly safety training for every workshop team, with machines, fire drills and first aid.')
        ->and(SeoTextCutter::fit($answer, $range, 'en', false, $source))->toContain('450');
});

it('keeps the stricter title limit on a text that is both a Google title and description', function (): void {
    $long = str_repeat('Safety training ', 12);
    $context = new TranslationContext('post', roles: [0 => [TranslationRole::SeoTitle, TranslationRole::SeoDescription]]);

    $out = SeoTextCutter::answers([$long], 'en', $context);

    expect($out['cut'])->toBe(1)
        ->and(TranslationLint::length((string) $out['answers'][0]))->toBeLessThanOrEqual(60);
});

it('drops trailing linking words from a Title Case title, whatever their capital', function (): void {
    expect(SeoTextCutter::fit('Best Safety Training Courses For Every Workshop Team In The City Of Hanoi', [30, 60], 'en', true))
        ->toBe('Best Safety Training Courses For Every Workshop Team');
});

it('cuts Thai the same way whether the language code carries a region or not', function (): void {
    $thai = 'บริการ ABC การฝึกอบรมความปลอดภัยในการทำงานประจำปีสำหรับทุกทีมงานในโรงงานเครื่องกลที่มีความแม่นยำสูง';

    expect(SeoTextCutter::fit($thai, [30, 60], 'th-TH', true))->toBe(SeoTextCutter::fit($thai, [30, 60], 'th', true))
        ->and(TranslationLint::length(SeoTextCutter::fit($thai, [30, 60], 'th-TH', true)))->toBeGreaterThanOrEqual(30);
});

it('keeps a lone capital that names a variant in a Title Case or all-caps title', function (): void {
    expect(SeoTextCutter::fit('Compare Pricing Options Between Every Tier With Plan A Tomorrowland', [30, 60], 'en', true))->toEndWith('With Plan A')
        ->and(SeoTextCutter::fit('COMPARE PRICING OPTIONS BETWEEN EVERY TIER WITH PLAN A TOMORROWLAND', [30, 60], 'en', true))->toEndWith('WITH PLAN A');
});

it('drops a capitalised one-letter linking word that names no variant', function (): void {
    expect(SeoTextCutter::fit('Best Safety Training Courses For Every Workshop Team And A Visit Tomorrow', [30, 60], 'en', true))->toBe('Best Safety Training Courses For Every Workshop Team')
        ->and(SeoTextCutter::fit('COMPARAR PRECIOS DE SERVICIOS PROFESIONALES DE LIMPIEZA Y MANTENIMIENTO', [30, 60], 'es', true))->toEndWith('LIMPIEZA');
});
