<?php

use App\Modules\Shared\Ai\Console\WritePostEval;
use App\Modules\Shared\Ai\PostWriterAgent;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;

/*
 * `php artisan ai:eval translate` (AI P0): the An Vinh samples (tests/Fixtures/ai-eval/translate,
 * vi → en/ja/zh) through each model, with the score, cost and latency printed per model and language.
 * `ai:eval write_post` writes a post for each brief of made-up companies. The agent is faked: never a real call.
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

/** An outline, a section and titles in order, by what the step was sent; $broken refuses the rows whose heading it is. */
function aieFakePosts(string $text, ?string $broken = null): void
{
    PostWriterAgent::fake(function (string $prompt, $attachments, $provider, string $model) use ($text, $broken) {
        $sent = json_decode($prompt, true);
        $answer = match (true) {
            isset($sent['digest']) => ['titles' => ['Bake bread at home', 'Bread without a machine', 'Your first loaf'], 'excerpt' => 'How to bake a first loaf at home with what is in the kitchen.'],
            isset($sent['section']) => ['blocks' => $sent['section']['heading'] === $broken ? [] : [['kind' => 'paragraph', 'text' => $text]]],
            default => ['rows' => array_map(static fn (int $i): array => ['heading' => "Part {$i} of baking", 'question' => 'What should be done first here?', 'points' => [], 'words' => 50, 'part' => 'none'], [1, 2, 3])],
        };

        return new StructuredTextResponse($answer, (string) json_encode($answer), new TextUsage(1_000, 100), new Meta('anthropic', $model));
    });
}

/** @return array{int, string} */
function aieWritePost(array $options = []): array
{
    $dir = sys_get_temp_dir().'/ai-eval-write-post-'.getmypid();
    File::ensureDirectoryExists($dir);
    File::put($dir.'/bread.json', (string) json_encode(['topic' => 'Baking bread', 'kind' => 'social', 'language' => 'en', 'length' => 'short', 'extras' => []]));
    File::put($dir.'/broken.json', '{"topic": ""}');
    try {
        return [Artisan::call('ai:eval', ['task' => 'write_post', '--fixtures' => $dir, '--model' => ['claude-sonnet-5-5'], ...$options]), Artisan::output()];
    } finally {
        File::deleteDirectory($dir);
    }
}

it('writes a whole post for each brief and prints its words, tokens, cost and failed steps, before the job is switched on', function (): void {
    $text = trim(str_repeat('knead the dough well ', 10));
    aieFakePosts($text);
    [$code, $out] = aieWritePost();

    // 5 calls: 5,000 tokens in at 2 USD and 500 out at 10 USD per million
    expect(config('bs-ai.write_post.enabled'))->toBeFalse()
        ->and($code)->toBe(0)
        ->and($out)->toMatch('/claude-sonnet-5-5\s*\|\s*bread\s*\|\s*120 \/ 150\s*\|\s*5\s*\|\s*0\s*\|\s*5000 \(0\)\s*\|\s*500\s*\|\s*0\.0150\s*\|\s*0\s*\|\s*\|/')
        ->and($out)->toContain('broken: no brief in the file, skipped.')
        ->and($out)->not->toContain('knead');
});

it('goes on after a row that fails, names it, and counts the repair and the figures left', function (): void {
    aieFakePosts(trim(str_repeat('knead the dough well ', 10)).' for 12 minutes', 'Part 2 of baking');
    [$code, $out] = aieWritePost();

    // the outline and the titles once, each of the three rows twice
    expect($code)->toBe(0)->and($out)->toMatch('/\|\s*86 \/ 150\s*\|\s*8\s*\|\s*3\s*\|[^\n]*\|\s*2\s*\|\s*row 2 unusable\s*\|/');
});

it('asks a provider for no post without its key', function (): void {
    config(['ai.providers.anthropic.key' => '']);
    PostWriterAgent::fake();

    expect(aieWritePost()[0])->toBe(1);
    PostWriterAgent::assertNeverPrompted();
});

it('holds ten briefs the writer would take, of several kinds, one of them in English', function (): void {
    $briefs = WritePostEval::briefs(base_path('tests/Fixtures/ai-eval/write_post'));
    $limits = PostBriefLimits::configured();

    expect($briefs)->toHaveCount(10)
        ->and(array_map(static fn ($brief): ?object => $brief === null ? new stdClass : $limits->problem($brief), $briefs))->each->toBeNull()
        ->and(array_unique(array_map(static fn ($brief): string => $brief->kind->value, array_values($briefs))))->toHaveCount(8)
        ->and(array_count_values(array_map(static fn ($brief): string => $brief->language, array_values($briefs))))->toBe(['vi' => 9, 'en' => 1]);
});
