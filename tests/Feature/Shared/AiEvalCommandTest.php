<?php

use App\Modules\Shared\Ai\TextTranslationAgent;
use Illuminate\Support\Facades\Artisan;

/*
 * `php artisan ai:eval translate` (AI P0): the An Vinh samples (tests/Fixtures/ai-eval/translate,
 * vi → en/ja/zh) through each model, with the score, cost and latency printed per model and language.
 * The agent is faked: never a real call.
 */

beforeEach(function (): void {
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
});

/** The fixture's references, by language, in the order the command asks for them. */
function aieReferences(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/ai-eval/translate/an-vinh.json')), true)['references'];
}

it('scores each model on the samples, per language, with its cost and latency', function (): void {
    $refs = array_values(aieReferences());
    $calls = [];
    // model-good answers with the references, model-bad with text that keeps nothing of them
    TextTranslationAgent::fake(function (string $prompt, $attachments, $provider, string $model) use (&$calls, $refs): array {
        $calls[$model] = ($calls[$model] ?? -1) + 1;
        $texts = json_decode($prompt, true);

        return ['translations' => $model === 'model-good' ? $refs[$calls[$model] % 3] : array_map(fn (): string => '#', $texts)];
    });

    $code = Artisan::call('ai:eval', ['task' => 'translate', '--model' => ['model-good', 'model-bad'], '--no-repair' => true]);
    $out = Artisan::output();

    expect($code)->toBe(0)
        ->and($out)->toContain('vi → en')->toContain('vi → ja')->toContain('vi → zh')
        ->and($out)->toMatch('/model-good\s*\|\s*all\s*\|\s*\|\s*100\.0\s*\|\s*0\.0000/')
        ->and($out)->toMatch('/model-bad\s*\|\s*all\s*\|\s*\|\s*0\.0\s*\|/');
    TextTranslationAgent::assertPromptedTimes(6);
});

it('sends the An Vinh sample as one navigation page with a single title, and the preferred label of that title only', function (): void {
    TextTranslationAgent::fake(fn (string $prompt): array => ['translations' => json_decode($prompt, true)]);

    Artisan::call('ai:eval', ['task' => 'translate', '--model' => ['model-a']]);

    TextTranslationAgent::assertPrompted(function ($prompt): bool {
        $instructions = (string) $prompt->agent->instructions();

        return str_contains($instructions, 'into English (en)')
            && str_contains($instructions, 'whose brand is "Cơ Khí Chính Xác An Vinh"')
            && str_contains($instructions, '- 10: the page title;')
            && str_contains($instructions, "This page is one of the website's navigation pages")
            && str_contains($instructions, '- "Giới thiệu" → "About Us"')
            && ! str_contains($instructions, '- 11')
            && ! str_contains($instructions, 'Company Profile')
            && ! str_contains($instructions, '→ "Contact"');
    });
});

it('prints a failed call as an error, not a crash', function (): void {
    TextTranslationAgent::fake(fn (): array => ['translations' => ['too few']]);

    $code = Artisan::call('ai:eval', ['task' => 'translate', '--model' => ['model-a']]);
    expect($code)->toBe(0)->and(Artisan::output())->toContain('shape')->toContain('3 failed');
});

it('refuses a job it cannot evaluate yet, and runs nothing while AI is off', function (): void {
    TextTranslationAgent::fake();

    expect(Artisan::call('ai:eval', ['task' => 'seo_pair']))->toBe(2);

    config(['ai.providers.anthropic.key' => '']);
    expect(Artisan::call('ai:eval', ['task' => 'translate']))->toBe(1);
    TextTranslationAgent::assertNeverPrompted();
});

it('prints the Block issues of the first answers and the final ones after the one repair call, scores the final answers, and counts the navigation title of the final answers', function (): void {
    $refs = aieReferences();
    $call = 0;
    // each run: the first answer of a language leaves a Vietnamese sentence in text 6 once, the repair fixes it
    TextTranslationAgent::fake(function (string $prompt) use (&$call, $refs): array {
        $texts = json_decode($prompt, true);
        $call++;
        if (count($texts) === 1) {
            return ['translations' => [$refs['en'][5]]];
        }
        $answers = $refs['en'];
        if ($call === 1) {
            $answers[5] = 'Chúng tôi cung cấp các dịch vụ gia công của nhà máy';
        }

        return ['translations' => $answers];
    });

    $code = Artisan::call('ai:eval', ['task' => 'translate', '--model' => ['model-a'], '--repeat' => 2]);
    $out = Artisan::output();

    expect($code)->toBe(0)
        ->and($out)->toContain('Translation rules version')->toContain('2 run(s)')->toContain('Blocks (first → final)')->toContain('Score (final)')
        // en: 1 block in the first answers, 0 in the final ones; the score is that of the final answers (all references)
        ->and($out)->toMatch('/vi → en\s*\|\s*100\.0\s*\|[^\n]*\|\s*1 → 0\s*\|\s*2\/2\s*\|/')
        // ja and zh got the English answers: their title misses are listed with the answer and how often; en has none
        ->and($out)->toContain('Nav title not the sample label, model-a · vi → ja: «About Us» ×2')
        ->and($out)->toContain('Nav title not the sample label, model-a · vi → zh: «About Us» ×2')
        ->and($out)->not->toContain('model-a · vi → en:');
});

it('keeps going and records the error when the repair call fails', function (): void {
    $refs = aieReferences();
    TextTranslationAgent::fake(function (string $prompt) use ($refs): array {
        $texts = json_decode($prompt, true);
        if (count($texts) === 1) {
            throw new RuntimeException('provider down');
        }
        $answers = $refs['en'];
        $answers[5] = 'Chúng tôi cung cấp các dịch vụ gia công của nhà máy';

        return ['translations' => $answers];
    });

    $code = Artisan::call('ai:eval', ['task' => 'translate', '--model' => ['model-a']]);
    $out = Artisan::output();

    expect($code)->toBe(0)->and($out)->toContain('RuntimeException')->toContain('vi → ja')->toContain('vi → zh');
});
