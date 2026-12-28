<?php

use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use Illuminate\Support\Facades\Log;

/*
 * The translator's one repair call: a first answer with a Block issue (a source-language leftover, a
 * changed number) sends ONLY the failing texts again with what to fix; a repaired text replaces its
 * answer only when it is better; no repair without 5 seconds of budget; never a second repair.
 * The agent is faked: never a real call.
 */

beforeEach(function (): void {
    // phpunit.xml turns the repair off for every other test (their fakes keep the source's words)
    config(['bs-ai.translate.repair' => true, 'bs-ai.translate.timeout' => 20, 'bs-ai.translate.budget' => 25]);
});

it('sends one repair call with only the failing text and what to fix, and uses the repaired answer', function (): void {
    $prompts = [];
    TextTranslationAgent::fake(function (string $prompt) use (&$prompts): array {
        $prompts[] = $prompt;

        return ['translations' => count($prompts) === 1
            ? ['Our machining', 'We cung cấp các dịch vụ của today', 'Contact']
            : ['We machine precisely today']];
    });
    Log::spy();

    $out = (new AnthropicTextTranslator)->translate(['Gia công', 'Chúng tôi gia công chính xác hôm nay', 'Liên hệ'], 'vi', 'en');

    expect($out)->toBe(['Our machining', 'We machine precisely today', 'Contact'])
        ->and($prompts)->toHaveCount(2)
        ->and(json_decode($prompts[1], true))->toBe(['Chúng tôi gia công chính xác hôm nay']);
    TextTranslationAgent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->agent->instructions(), 'failed an automatic check')
        && str_contains((string) $prompt->agent->instructions(), '- 1: Words of the source language remain'));
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context['blocks_first'] === 1
        && $context['blocks_after'] === 0
        && $context['repaired'] === true
        && $context['to'] === 'en'
        && $context['task'] === 'translate'
        && isset($context['lint_version'])
        && ! str_contains(json_encode($context), 'machine'))->once();
});

it('maps the roles of the failing texts to their new positions in the repair call', function (): void {
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls): array {
        return ['translations' => ++$calls === 1 ? ['Fine', 'About us', 'Price 99'] : ['Price 100']];
    });
    $context = new TranslationContext('page', false, null, null, [0 => [TranslationRole::Title], 2 => [TranslationRole::SeoTitle]]);

    $out = (new AnthropicTextTranslator)->translate(['Tốt', 'Giới thiệu', 'Giá 100'], 'vi', 'en', $context);

    expect($out[2])->toBe('Price 100');
    TextTranslationAgent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->agent->instructions(), '- 1: the Google title')
        && ! str_contains((string) $prompt->agent->instructions(), '- 3'));
});

it('keeps the first answer when the repaired one is not better, and never repairs twice', function (): void {
    TextTranslationAgent::fake(fn (): array => ['translations' => ['Price 99']]);

    $out = (new AnthropicTextTranslator)->translate(['Giá 100'], 'vi', 'en');

    expect($out)->toBe(['Price 99']);
    TextTranslationAgent::assertPromptedTimes(2);
});

it('makes no repair call when fewer than 5 seconds of the budget are left', function (): void {
    config(['bs-ai.translate.budget' => 4]);
    TextTranslationAgent::fake(fn (): array => ['translations' => ['Price 99']]);

    expect((new AnthropicTextTranslator)->translate(['Giá 100'], 'vi', 'en'))->toBe(['Price 99']);
    TextTranslationAgent::assertPromptedTimes(1);
});

it('makes no repair call when the first answer has no Block issue', function (): void {
    TextTranslationAgent::fake(fn (): array => ['translations' => ['Price 100']]);

    expect((new AnthropicTextTranslator)->translate(['Giá 100'], 'vi', 'en'))->toBe(['Price 100']);
    TextTranslationAgent::assertPromptedTimes(1);
});

it('keeps the first answers when the repair call itself fails', function (): void {
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls): array {
        if (++$calls === 2) {
            throw new RuntimeException('provider down');
        }

        return ['translations' => ['Price 99']];
    });

    expect((new AnthropicTextTranslator)->translate(['Giá 100'], 'vi', 'en'))->toBe(['Price 99']);
});

it('puts the tags of the source back on a repaired formatted answer', function (): void {
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls): array {
        return ['translations' => ++$calls === 1 ? ['<p class="a">Price 99</p>'] : ['<p class="b">Price 100</p>']];
    });

    expect((new AnthropicTextTranslator)->translate(['<p class="a">Giá 100</p>'], 'vi', 'en'))->toBe(['<p class="a">Price 100</p>']);
});

it('makes no repair call when the repair setting is off', function (): void {
    config(['bs-ai.translate.repair' => false]);
    TextTranslationAgent::fake(fn (): array => ['translations' => ['Price 99']]);

    expect((new AnthropicTextTranslator)->translate(['Giá 100'], 'vi', 'en'))->toBe(['Price 99']);
    TextTranslationAgent::assertPromptedTimes(1);
});

it('keeps the first answer when the repaired one is blank, even if the first has Block issues', function (): void {
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls): array {
        return ['translations' => ++$calls === 1 ? ['Chúng tôi cung cấp các dịch vụ price 99'] : ['  ']];
    });

    $out = (new AnthropicTextTranslator)->translate(['Chúng tôi cung cấp các dịch vụ giá 100'], 'vi', 'en');

    expect($out)->toBe(['Chúng tôi cung cấp các dịch vụ price 99']);
    TextTranslationAgent::assertPromptedTimes(2);
});

it('repairs an English Google title and description once: the exact count, the limit and the brand to leave out', function (): void {
    $title = 'Periodic Occupational Safety Training | Cơ Khí Chính Xác An Vinh';   // 64 characters
    $description = str_repeat('Safety training for every workshop team, every year. ', 3).'Book a course today.';   // 179
    $prompts = [];
    TextTranslationAgent::fake(function (string $prompt) use (&$prompts, $title, $description): array {
        $prompts[] = $prompt;

        return ['translations' => count($prompts) === 1
            ? ['Periodic Safety Training', $title, $description]
            : ['Periodic Occupational Safety Training', 'Yearly safety training for every workshop team: machines, fire and first aid.']];
    });
    $context = new TranslationContext('page', false, 'Cơ Khí Chính Xác An Vinh', null, [0 => [TranslationRole::Title], 1 => [TranslationRole::SeoTitle], 2 => [TranslationRole::SeoDescription]]);

    $out = (new AnthropicTextTranslator)->translate(['Huấn luyện an toàn định kỳ', 'Huấn luyện an toàn định kỳ | Cơ Khí Chính Xác An Vinh', 'Huấn luyện an toàn lao động định kỳ cho mọi tổ đội xưởng.'], 'vi', 'en', $context);

    expect(mb_strlen($title))->toBe(64)->and(mb_strlen($description))->toBe(179)
        ->and($prompts)->toHaveCount(2)
        ->and(json_decode($prompts[1], true))->toBe(['Huấn luyện an toàn định kỳ | Cơ Khí Chính Xác An Vinh', 'Huấn luyện an toàn lao động định kỳ cho mọi tổ đội xưởng.'])
        ->and($out)->toBe(['Periodic Safety Training', 'Periodic Occupational Safety Training', 'Yearly safety training for every workshop team: machines, fire and first aid.']);
    // the first call already states the limits and the brand rule; the repair call lists what to fix
    TextTranslationAgent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->agent->instructions(), 'at most 60 characters, counting everything')
        && str_contains((string) $prompt->agent->instructions(), 'leave the brand out of the Google title and the Google description'));
    TextTranslationAgent::assertPrompted(function ($prompt): bool {
        $instructions = (string) $prompt->agent->instructions();

        return str_contains($instructions, 'failed an automatic check')
            && str_contains($instructions, 'The Google title has 64 characters, counting every letter, space and punctuation mark: write at most 60.')
            && str_contains($instructions, 'leave "Cơ Khí Chính Xác An Vinh" out of the Google title, whatever its accents.')
            && str_contains($instructions, '- 2: The Google description has 179 characters, counting every letter, space and punctuation mark: write at most 160.');
    });
});

it('keeps a repaired answer that only holds a Vietnamese place name, over a first answer with an untranslated sentence', function (): void {
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls): array {
        return ['translations' => ++$calls === 1
            ? ['We provide services. Chúng tôi có đội ngũ kỹ sư giàu kinh nghiệm.']
            : ['Our team in Hà Nội has experienced engineers.']];
    });

    $out = (new AnthropicTextTranslator)->translate(['Chúng tôi có đội ngũ kỹ sư giàu kinh nghiệm tại Hà Nội.'], 'vi', 'en');

    expect($out)->toBe(['Our team in Hà Nội has experienced engineers.'])->and($calls)->toBe(2);
});

it('shortens a Google description the repair call left over its limit, with no further call', function (): void {
    $description = 'Periodic occupational safety training for every workshop team: machines, fire drills and first aid, '
        .'run on site by certified trainers, with a certificate for each worker and an annual refresher.';   // 194
    TextTranslationAgent::fake(fn (): array => ['translations' => [$description]]);
    Log::spy();
    $context = new TranslationContext('post', roles: [0 => [TranslationRole::SeoDescription]]);

    $out = (new AnthropicTextTranslator)->translate(['Huấn luyện an toàn lao động định kỳ cho mọi tổ đội xưởng.'], 'vi', 'en', $context);

    expect(mb_strlen($description))->toBe(194)
        ->and($out)->toBe(['Periodic occupational safety training for every workshop team: machines, fire drills and first aid, run on site by certified trainers, with a certificate'])
        ->and(mb_strlen((string) $out[0]))->toBeLessThanOrEqual(160);
    TextTranslationAgent::assertPromptedTimes(2);
    TextTranslationAgent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->agent->instructions(), 'The Google description has 194 characters, counting every letter, space and punctuation mark: write at most 160. Shorten it by at least 34 characters.'));
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'AI translation checked'
        && $context['blocks_first'] === 1
        && $context['blocks_after'] === 1
        && $context['repaired'] === false
        && $context['cut'] === 1
        && ! str_contains((string) json_encode($context), 'safety'))->once();
});

it('shortens a Google title over its limit when no repair call is made', function (): void {
    config(['bs-ai.translate.repair' => false]);
    TextTranslationAgent::fake(fn (): array => ['translations' => ['Periodic Occupational Safety Training | Cơ Khí Chính Xác An Vinh']]);
    $context = new TranslationContext('post', brand: 'Cơ Khí Chính Xác An Vinh', roles: [0 => [TranslationRole::SeoTitle]]);

    expect((new AnthropicTextTranslator)->translate(['Huấn luyện an toàn định kỳ | Cơ Khí Chính Xác An Vinh'], 'vi', 'en', $context))
        ->toBe(['Periodic Occupational Safety Training']);
    TextTranslationAgent::assertPromptedTimes(1);
});

it('still shortens a Google description when the repair call fails, and logs counts only', function (): void {
    $description = 'Periodic occupational safety training for every workshop team: machines, fire drills and first aid, '
        .'run on site by certified trainers, with a certificate for each worker and an annual refresher.';
    $calls = 0;
    TextTranslationAgent::fake(function () use (&$calls, $description): array {
        if (++$calls === 2) {
            throw new RuntimeException('provider down');
        }

        return ['translations' => [$description]];
    });
    Log::spy();
    $context = new TranslationContext('post', roles: [0 => [TranslationRole::SeoDescription]]);

    $out = (new AnthropicTextTranslator)->translate(['Huấn luyện an toàn lao động định kỳ cho mọi tổ đội xưởng.'], 'vi', 'en', $context);

    expect(mb_strlen((string) $out[0]))->toBeLessThanOrEqual(160)->toBeGreaterThan(100);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'AI translation repair failed'
        && $context['cut'] === 1
        && $context['blocks_cut'] === 0
        && ! str_contains((string) json_encode($context), 'certificate'))->once();
});

it('logs the Block count left after the cut', function (): void {
    $description = 'Periodic occupational safety training for every workshop team: 12 machines, fire drills and first aid, '
        .'run on site by certified trainers, with a certificate for each of the 450 workers and an annual refresher.';
    TextTranslationAgent::fake(fn (): array => ['translations' => [$description]]);
    Log::spy();
    $context = new TranslationContext('post', roles: [0 => [TranslationRole::SeoDescription]]);

    (new AnthropicTextTranslator)->translate(['Đào tạo an toàn cho 12 máy và 450 công nhân.'], 'vi', 'en', $context);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'AI translation checked'
        && $context['cut'] === 1
        && is_int($context['blocks_cut']))->once();
});
