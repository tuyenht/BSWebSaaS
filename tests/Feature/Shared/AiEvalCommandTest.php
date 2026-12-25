<?php

use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\Console\RewriteEval;
use App\Modules\Shared\Ai\Console\WritePostEval;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditLimits;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\PostWriterAgent;
use App\Modules\Shared\Ai\TextEditorAgent;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostTone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * `php artisan ai:eval translate` (AI P0): the An Vinh samples (tests/Fixtures/ai-eval/translate,
 * vi → en/ja/zh) through each model, with the score, cost and latency printed per model and language.
 * `ai:eval write_post` writes a post for each brief of made-up companies;
 * `ai:eval rewrite` carries out the edits of texts of made-up companies. The agent is faked: never a real call.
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
function aieFakePosts(string $text, ?string $broken = null, ArrayObject $calls = new ArrayObject): void
{
    PostWriterAgent::fake(function (string $prompt, $attachments, $provider, string $model) use ($text, $broken, $calls) {
        $calls[] = $model;
        $sent = json_decode($prompt, true);
        $answer = match (true) {
            isset($sent['digest']) && ! isset($sent['section']) => ['titles' => ['Bake bread at home', 'Bread without a machine', 'Your first loaf'], 'excerpt' => 'How to bake a first loaf at home with what is in the kitchen.'],
            isset($sent['section']) => ['blocks' => $sent['section']['heading'] === $broken ? [] : [['kind' => 'paragraph', 'text' => $text]]],
            default => ['rows' => array_map(static fn (int $i): array => ['heading' => "Part {$i} of baking", 'question' => 'What should be done first here?', 'points' => [], 'words' => 50, 'part' => 'none'], [1, 2, 3])],
        };

        return new StructuredTextResponse($answer, (string) json_encode($answer), new TextUsage(1_000, 100), new Meta('anthropic', $model));
    });
}

/** @return array{int, string} */
function aieWritePost(array $options = ['--force' => true], ?callable $run = null): array
{
    $dir = sys_get_temp_dir().'/ai-eval-write-post-'.getmypid();
    File::ensureDirectoryExists($dir);
    File::put($dir.'/bread.json', (string) json_encode(['topic' => 'Baking bread', 'kind' => 'social', 'language' => 'en', 'length' => 'short', 'extras' => []]));
    File::put($dir.'/broken.json', '{"topic": ""}');
    try {
        $options = ['task' => 'write_post', '--fixtures' => $dir, '--model' => ['claude-sonnet-5-5'], ...$options];

        return $run === null ? [Artisan::call('ai:eval', $options), Artisan::output()] : [$run($options), ''];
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
        ->and($out)->toContain('1 brief(s) × 1 model(s) × 1 run(s) = 1 post(s), at most 28 paid provider calls. Models: claude-sonnet-5-5.')
        ->and($out)->toContain('broken: no brief in the file, skipped.')
        ->and($out)->not->toContain('knead');
});

it('goes on after a row that fails, names it, and counts the repair and the figures left', function (): void {
    aieFakePosts(trim(str_repeat('knead the dough well ', 10)).' for 12 minutes', 'Part 2 of baking');
    [$code, $out] = aieWritePost();

    // each step once, the row that is refused twice
    expect($code)->toBe(0)->and($out)->toMatch('/\|\s*86 \/ 150\s*\|\s*6\s*\|\s*1\s*\|[^\n]*\|\s*2\s*\|\s*row 2 unusable\s*\|/');
});

it('asks before it pays for posts, and starts nothing on a no or where nobody can answer', function (): void {
    aieFakePosts(trim(str_repeat('knead the dough well ', 10)));

    [$code, $out] = aieWritePost(['--no-interaction' => true]);
    expect($code)->toBe(1)->and($out)->toContain('at most 28 paid')->toContain('Nothing was written and nothing paid for.')->toContain('--force');
    aieWritePost(['--repeat' => 3, '--no-repair' => true], fn (array $options): int => $this->artisan('ai:eval', $options)
        ->expectsOutputToContain('= 3 post(s), at most 42 paid')->expectsConfirmation('Start?', 'no')->assertExitCode(1)->run());
    PostWriterAgent::assertNeverPrompted();

    aieWritePost([], fn (array $options): int => $this->artisan('ai:eval', $options)->expectsConfirmation('Start?', 'yes')->assertExitCode(0)->run());
    PostWriterAgent::assertPromptedTimes(5);
});

it('prints a post before the next one starts, so a run that stops keeps what was paid for', function (): void {
    $calls = new ArrayObject;
    aieFakePosts(trim(str_repeat('knead the dough well ', 10)), calls: $calls);
    // the calls made so far, noted at each line of a post
    $output = new class($calls) extends BufferedOutput
    {
        /** @var list<int> */
        public array $made = [];

        public function __construct(private readonly ArrayObject $calls)
        {
            parent::__construct();
        }

        protected function doWrite(string $message, bool $newline): void
        {
            if (str_starts_with($message, '| claude')) {
                $this->made[] = count($this->calls);
            }
        }
    };
    aieWritePost([], fn (array $options): int => Artisan::call('ai:eval', [...$options, '--force' => true, '--repeat' => 2], $output));

    expect($output->made)->toBe([5, 10]);
});

it('writes the rows that sum a post up after the others, with the post in short', function (): void {
    $rows = [];
    $text = str_repeat('Knead the dough well, let it rest and bake it until the crust is brown and hard all over. ', 6);
    PostWriterAgent::fake(function (string $prompt) use (&$rows, $text): array {
        $sent = json_decode($prompt, true);
        if (isset($sent['section'])) {
            $sums = $sent['section']['part'] === PostExtra::Summary->value;
            $rows[] = [$sums, str_contains($sent['digest'] ?? '', 'Knead the dough')];

            return ['blocks' => [$sums ? ['kind' => 'summary', 'items' => [$text]] : ['kind' => 'paragraph', 'text' => $text]]];
        }

        return isset($sent['digest'])
            ? ['titles' => ['Bake bread at home', 'Bread without a machine', 'Your first loaf'], 'excerpt' => 'How to bake a first loaf at home with what is in the kitchen.']
            : ['rows' => array_map(static fn (string $part): array => ['heading' => 'Baking the bread', 'question' => 'What should be done first here?', 'points' => [], 'words' => 50, 'part' => $part], [PostExtra::Summary->value, 'none', 'none'])];
    });
    $brief = new PostBrief('Baking bread', PostKind::Guide, PostAudience::Retail, PostTone::Plain, PostLength::Short, 'en', extras: [PostExtra::Summary]);
    $line = WritePostEval::run('bread', $brief, 'claude-sonnet-5-5', false);

    expect($rows)->toBe([[false, false], [false, false], [true, true]])->and(end($line))->toBe('');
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

/** @return array{int, string} */
function aieRewrite(array $options = ['--force' => true], ?callable $run = null): array
{
    $dir = sys_get_temp_dir().'/ai-eval-rewrite-'.getmypid();
    $text = 'Good bread is made with flour, water and salt in our shop every day.';
    File::ensureDirectoryExists($dir);
    File::put($dir.'/bread.json', (string) json_encode(['language' => 'en', 'passages' => [['kind' => 'text', 'text' => $text], ['kind' => 'text', 'text' => $text]], 'edits' => [['instruction' => 'polish'], ['instruction' => 'rhythm', 'change' => [2]]]]));
    File::put($dir.'/broken.json', '{"passages": []}');
    try {
        $options = ['task' => 'rewrite', '--fixtures' => $dir, '--model' => ['claude-sonnet-5-5'], ...$options];

        return $run === null ? [Artisan::call('ai:eval', $options), Artisan::output()] : [$run($options), ''];
    } finally {
        File::deleteDirectory($dir);
    }
}

it('carries out each edit and prints its tokens, cost, words and refusals, and the sums for each instruction, before the job is switched on', function (): void {
    TextEditorAgent::fake(function (string $prompt, $attachments, $provider, string $model) {
        $answer = ['passages' => array_map(static fn (int $n): array => ['number' => $n, 'unchanged' => false, 'text' => $n === 2 ? 'So **good**' : 'Every day our shop makes good bread from flour, water and salt.'], json_decode($prompt, true)['change'])];

        return new StructuredTextResponse($answer, (string) json_encode($answer), new TextUsage(1_000, 100), new Meta('anthropic', $model));
    });
    [$code, $out] = aieRewrite();

    // a passage of 12 words for 72; the other is refused, repaired once and left; two calls at 2 and 10 USD per million
    expect(config('bs-ai.rewrite.enabled'))->toBeFalse()
        ->and($code)->toBe(0)
        ->and($out)->toContain('2 edit(s) × 1 model(s) × 1 run(s) = 2, at most 4 paid provider calls. Models: claude-sonnet-5-5.')
        ->and($out)->toContain('broken: no edit in the file, skipped.')
        ->and($out)->toContain('| claude-sonnet-5-5 | bread | polish | 1 / 0 / 1 | 2 | 2000 | 200 | 0.0060 | 72 | 0 |  |')
        ->and($out)->toContain('| claude-sonnet-5-5 | bread | rhythm | 0 / 0 / 1 | 2 | 2000 | 200 | 0.0060 | 0 | 0 | unusable |')
        ->and($out)->toMatch('/\|\s*all 1\s*\|\s*rhythm\s*\|\s*0 \/ 0 \/ 1\s*\|[^\n]*\|\s*1\s*\|/')
        ->and($out)->not->toContain('flour');
});

it('asks before it pays for edits, and calls nothing on a no, where nobody can answer or without a key', function (): void {
    TextEditorAgent::fake();
    [$code, $out] = aieRewrite(['--no-interaction' => true]);
    expect($code)->toBe(1)->and($out)->toContain('Nothing was edited and nothing paid for.')->toContain('--force');
    aieRewrite(['--repeat' => 3, '--no-repair' => true], fn (array $options): int => $this->artisan('ai:eval', $options)
        ->expectsOutputToContain('= 6, at most 6 paid')->expectsConfirmation('Start?', 'no')->assertExitCode(1)->run());

    config(['ai.providers.anthropic.key' => '']);
    expect(aieRewrite()[0])->toBe(1);
    TextEditorAgent::assertNeverPrompted();
});

it('holds ten texts to edit in three languages, with every instruction, none of them over a limit', function (): void {
    $samples = RewriteEval::samples(base_path('tests/Fixtures/ai-eval/rewrite'));
    $edits = array_merge(...array_values($samples));
    $limits = EditLimits::configured(AiTask::Rewrite);

    expect($samples)->toHaveCount(10)
        ->and(array_map(static fn (EditRequest $edit): ?string => $edit->fault($limits)?->value, $edits))->each->toBeNull()
        ->and(array_diff(array_column(EditInstruction::cases(), 'value'), array_map(static fn (EditRequest $edit): string => $edit->instruction->value, $edits)))->toBe([])
        ->and(array_count_values(array_map(static fn (array $of): string => $of[0]->language, array_values($samples))))->toBe(['vi' => 7, 'en' => 2, 'ja' => 1]);
});
