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

    $code = Artisan::call('ai:eval', ['task' => 'translate', '--model' => ['model-good', 'model-bad']]);
    $out = Artisan::output();

    expect($code)->toBe(0)
        ->and($out)->toContain('vi → en')->toContain('vi → ja')->toContain('vi → zh')
        ->and($out)->toMatch('/model-good\s*\|\s*all\s*\|\s*\|\s*100\.0\s*\|\s*0\.0000/')
        ->and($out)->toMatch('/model-bad\s*\|\s*all\s*\|\s*\|\s*0\.0\s*\|/');
    TextTranslationAgent::assertPromptedTimes(6);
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
