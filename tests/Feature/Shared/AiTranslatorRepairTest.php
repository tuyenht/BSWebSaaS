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
