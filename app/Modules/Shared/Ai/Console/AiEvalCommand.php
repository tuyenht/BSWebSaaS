<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Console;

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiProviderCall;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AnthropicPostWriter;
use App\Modules\Shared\Ai\AnthropicTextEditor;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Ai\TranslationScore;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use JsonException;
use Symfony\Component\Console\Exception\MissingInputException;
use Throwable;

/**
 * `php artisan ai:eval translate [--model=…]* [--fixtures=dir]`: runs a job's fixed samples
 * (tests/Fixtures/ai-eval/<job>/*.json, e.g. An Vinh's pages vi → en/ja/zh) through each model and
 * prints, per model and language, the quality score (TranslationScore, 0–100), the cost from the
 * tokens used (AiGateway::modelCostMicroUsd, USD) and the time the call took. It is how a model earns the
 * place of a job's main model (docs/notes/ai-platform.md §2.4): quality first, then cost.
 *
 * Calls the provider for real (one call per model and language, through AiGateway::probe: no website,
 * no quota); run it on the server through a `server-task` issue. Tests fake the agent. Prints no
 * key and no sample text. A sample file may say what its texts are (`context`: the kind of page, a
 * navigation page, the brand and the places of the page titles in `texts`, from 0), sent as the
 * website's editor sends it (TranslationContext). Each answer is checked by TranslationLint (rules
 * version printed) and a blocked one gets the same single repair call as the website's translator:
 * the table shows the Block issues of the first answers and after repair, and, with `--repeat=N`,
 * how many of the N runs gave the sample's expected label for its navigation page title. The results are
 * printed, not stored (P1 keeps them in `ai_eval_runs`).
 *
 * `php artisan ai:eval write_post`: writes a whole post for each brief of made-up companies and prints its
 * words, tokens, cost and failed steps (WritePostEval), each run's line as it ends, so a run that stops
 * keeps what was paid for. It needs the provider's key but not the job's switch: the job is measured before it
 * is switched on. A post is 5 to 28 provider calls, so it says how many posts and calls it is about to pay for
 * and asks first; `--force` starts without asking, and without it a run nobody can answer does not start.
 *
 * `php artisan ai:eval rewrite`: carries out the edits named in each sample text (made-up companies) and prints for
 * each its tokens, its cost, the AI words it would be charged and the passages refused, then the same added up
 * for each instruction (RewriteEval). It needs the key, not the switch, and asks first as `write_post` does.
 */
final class AiEvalCommand extends Command
{
    /** @var string */
    protected $signature = 'ai:eval {task : the job to evaluate (translate, write_post, rewrite)}
        {--model=* : a model to compare (repeatable); default: the job\'s model and bs-ai.eval.models}
        {--repeat=1 : runs of each sample and language (reports how often the navigation page title is the expected label)}
        {--no-repair : skip the repair call, to see the first answers only}
        {--force : write_post, rewrite: start without asking}
        {--fixtures= : the folder of sample files; default tests/Fixtures/ai-eval/<task>}';

    /** @var string */
    protected $description = 'Score AI models on a job\'s fixed samples: quality, cost and latency';

    public function handle(AiGateway $ai): int
    {
        $task = AiTask::tryFrom(Cast::string($this->argument('task')));
        if ($task === AiTask::WritePost) {
            return $this->writePosts();
        }
        if ($task === AiTask::Rewrite) {
            return $this->rewrite();
        }
        if ($task !== AiTask::Translate) {
            $this->error('Only the translate, write_post and rewrite jobs can be evaluated in this version.');

            return self::INVALID;
        }
        if (! AiGateway::enabled($task)) {
            $this->error('AI translation is off: the provider has no key.');

            return self::FAILURE;
        }
        $dir = Cast::string($this->option('fixtures'));
        $dir = $dir !== '' ? $dir : base_path('tests/Fixtures/ai-eval/'.$task->value);
        $sets = self::sets($dir);
        if ($sets === []) {
            $this->error("No sample file in {$dir}.");

            return self::FAILURE;
        }

        $repeat = max(1, Cast::int($this->option('repeat'), 1));
        $repair = $this->option('no-repair') !== true;
        $timeout = max(1, Cast::int(config('bs-ai.translate.timeout'), 20));
        $rows = [];
        $misses = [];
        foreach ($this->models($task) as $model) {
            $all = ['score' => 0.0, 'texts' => 0, 'cost' => 0.0, 'ms' => 0, 'errors' => 0, 'first' => 0, 'after' => 0];
            foreach ($sets as $set) {
                $titles = $set['context']?->titles() ?? [];
                foreach ($set['references'] as $to => $references) {
                    $score = 0.0;
                    $cost = 0.0;
                    $ms = 0;
                    $first = 0;
                    $after = 0;
                    $hits = 0;
                    $errors = [];
                    for ($run = 0; $run < $repeat; $run++) {
                        $result = $ai->probe($set['texts'], $set['from'], $to, $model, $set['context']);
                        $cost += self::cost($model, $result);
                        $ms += $result['ms'];
                        // what the user gets: the first answers, or the repaired ones when the repair succeeds
                        $final = $result['answers'];
                        if ($result['error'] !== null) {
                            $errors[$result['error']] = $result['error'];
                        } else {
                            try {
                                $lint = AnthropicTextTranslator::repair($set['texts'], $result['answers'], $set['from'], $to, $model, $timeout, $set['context'], $repair);
                                $first += $lint['blocks_first'];
                                $after += $lint['blocks_after'];
                                $cost += self::cost($model, $lint);
                                $final = $lint['answers'];
                            } catch (Throwable $e) {
                                $errors[$e::class] = $e::class;
                            }
                        }
                        foreach ($set['texts'] as $i => $source) {
                            $score += TranslationScore::of($source, $final[$i] ?? null, $references[$i] ?? '');
                        }
                        if ($titles !== []) {
                            $answer = trim($final[$titles[0]] ?? '');
                            if ($answer === trim($references[$titles[0]] ?? "\0")) {
                                $hits++;
                            } else {
                                $key = $model.' · '.$set['from'].' → '.$to;
                                $misses[$key][$answer] = ($misses[$key][$answer] ?? 0) + 1;
                            }
                        }
                    }
                    $count = count($set['texts']) * $repeat;
                    $rows[] = [$model, $set['name'], $set['from'].' → '.$to, number_format($score / max(1, $count), 1), number_format($cost, 4), $ms, implode(', ', $errors), $first.' → '.$after, $titles === [] ? '-' : $hits.'/'.$repeat];
                    $all['score'] += $score;
                    $all['texts'] += $count;
                    $all['cost'] += $cost;
                    $all['ms'] += $ms;
                    $all['errors'] += $errors !== [] ? 1 : 0;
                    $all['first'] += $first;
                    $all['after'] += $after;
                }
            }
            $rows[] = [$model, 'all', '', number_format($all['score'] / max(1, $all['texts']), 1), number_format($all['cost'], 4), $all['ms'], $all['errors'] > 0 ? $all['errors'].' failed' : '', $all['first'].' → '.$all['after'], ''];
        }
        $this->line('Translation rules version '.TranslationRules::VERSION.($repair ? '' : ' (no repair)').', '.$repeat.' run(s) per sample and language.');
        $this->table(['Model', 'Samples', 'Languages', 'Score (final)', 'Cost incl. repair (USD)', 'Latency (ms)', 'Error', 'Blocks (first → final)', 'Nav title (final)'], $rows);
        // the navigation titles that differ from the sample's label, so a reader can tell a wrong label from
        // another usual one (the sample holds one label per language)
        foreach ($misses as $key => $answers) {
            arsort($answers);
            $this->line('Nav title not the sample label, '.$key.': '.implode(', ', array_map(
                // a numeric answer («2024») comes back as an int key
                static fn (int|string $answer, int $times): string => '«'.((string) $answer === '' ? '(empty)' : $answer).'» ×'.$times,
                array_keys($answers),
                $answers,
            )));
        }

        return self::SUCCESS;
    }

    /** `ai:eval write_post`. */
    private function writePosts(): int
    {
        if (! AnthropicPostWriter::hasKey()) {
            $this->error('AI post writing is off: the provider has no key.');

            return self::FAILURE;
        }
        $dir = Cast::string($this->option('fixtures'));
        $dir = $dir !== '' ? $dir : base_path('tests/Fixtures/ai-eval/'.AiTask::WritePost->value);
        $briefs = WritePostEval::briefs($dir);
        foreach (array_keys(array_filter($briefs, is_null(...))) as $name) {
            $this->warn("{$name}: no brief in the file, skipped.");
        }
        $briefs = array_filter($briefs);
        if ($briefs === []) {
            $this->error("No sample file in {$dir}.");

            return self::FAILURE;
        }
        $models = $this->models(AiTask::WritePost);
        $repeat = max(1, Cast::int($this->option('repeat'), 1));
        $repair = $this->option('no-repair') !== true;
        $posts = count($briefs) * count($models) * $repeat;
        $this->line(count($briefs).' brief(s) × '.count($models).' model(s) × '.$repeat." run(s) = {$posts} post(s), at most ".($posts * WritePostEval::mostCalls($repair)).' paid provider calls. Models: '.implode(', ', $models).'.');
        if ($this->option('force') !== true && ! $this->agreed()) {
            $this->error('Nothing was written and nothing paid for. Confirm the question, or add --force.');

            return self::FAILURE;
        }
        $this->line('| '.implode(' | ', WritePostEval::HEAD).' |');
        foreach ($models as $model) {
            foreach ($briefs as $name => $brief) {
                for ($run = 0; $run < $repeat; $run++) {
                    $this->line('| '.implode(' | ', WritePostEval::run((string) $name, $brief, $model, $repair)).' |');
                }
            }
        }

        return self::SUCCESS;
    }

    /** `ai:eval rewrite`. */
    private function rewrite(): int
    {
        if (! AnthropicTextEditor::hasKey(AiTask::Rewrite)) {
            $this->error('AI text editing is off: the provider has no key.');

            return self::FAILURE;
        }
        $dir = Cast::string($this->option('fixtures'));
        $dir = $dir !== '' ? $dir : base_path('tests/Fixtures/ai-eval/'.AiTask::Rewrite->value);
        $samples = RewriteEval::samples($dir);
        foreach (array_keys(array_filter($samples, static fn (array $edits): bool => $edits === [])) as $name) {
            $this->warn("{$name}: no edit in the file, skipped.");
        }
        $edits = array_sum(array_map(count(...), $samples));
        if ($edits === 0) {
            $this->error("No sample file in {$dir}.");

            return self::FAILURE;
        }
        $models = $this->models(AiTask::Rewrite);
        $repeat = max(1, Cast::int($this->option('repeat'), 1));
        $repair = $this->option('no-repair') !== true;
        $all = $edits * count($models) * $repeat;
        $this->line("{$edits} edit(s) × ".count($models)." model(s) × {$repeat} run(s) = {$all}, at most ".($all * ($repair ? 2 : 1)).' paid provider calls. Models: '.implode(', ', $models).'.');
        if ($this->option('force') !== true && ! $this->agreed()) {
            $this->error('Nothing was edited and nothing paid for. Confirm the question, or add --force.');

            return self::FAILURE;
        }
        $runs = [];
        $this->line('| '.implode(' | ', RewriteEval::HEAD).' |');
        foreach ($models as $model) {
            foreach ($samples as $name => $requests) {
                foreach ($requests as $request) {
                    for ($run = 0; $run < $repeat; $run++) {
                        $runs[] = $done = RewriteEval::run((string) $name, $request, $model, $repair);
                        $this->line('| '.implode(' | ', RewriteEval::line($done)).' |');
                    }
                }
            }
        }
        $this->table(RewriteEval::HEAD, array_map(RewriteEval::line(...), RewriteEval::totals($runs)));

        return self::SUCCESS;
    }

    /** Whether a person at the terminal says yes; where nobody can answer the answer is no. */
    private function agreed(): bool
    {
        try {
            return $this->input->isInteractive() && $this->confirm('Start?');
        } catch (MissingInputException) {
            return false;
        }
    }

    /**
     * The models compared: the ones named, else the job's own and bs-ai.eval.models, each once.
     *
     * @return list<string>
     */
    private function models(AiTask $task): array
    {
        $named = array_filter(Cast::strings($this->option('model')), static fn (string $m): bool => trim($m) !== '');
        if ($named === []) {
            $named = [Cast::string(config("bs-ai.{$task->value}.model")), ...explode(',', Cast::string(config('bs-ai.eval.models')))];
        }

        return array_values(array_unique(array_filter(array_map(trim(...), $named), static fn (string $m): bool => $m !== '')));
    }

    /**
     * USD for the tokens of one translate call, priced as the ledger prices it; for the printed table only.
     *
     * @param  array{input: int, output: int, cache_read: int, cache_write: int, ...}  $of
     */
    private static function cost(string $model, array $of): float
    {
        return AiGateway::modelCostMicroUsd($model, $of['input'], $of['output'], $of['cache_read'], $of['cache_write'], AiProviderCall::providerOf(AiTask::Translate->value)) / 1_000_000;
    }

    /**
     * The sample files of a folder, each read and checked: a source language, the texts, and per target
     * language one reference per text. A file that does not hold that is skipped.
     *
     * @return list<array{name: string, from: string, texts: list<string>, references: array<string, list<string>>, context: TranslationContext|null}>
     */
    private static function sets(string $dir): array
    {
        $sets = [];
        foreach (glob(rtrim($dir, '/').'/*.json') ?: [] as $file) {
            try {
                $data = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (! is_array($data)) {
                continue;
            }
            $texts = Cast::strings($data['texts'] ?? null);
            $references = [];
            foreach (is_array($data['references'] ?? null) ? $data['references'] : [] as $to => $list) {
                $list = Cast::strings($list);
                if (is_string($to) && count($list) === count($texts)) {
                    $references[$to] = $list;
                }
            }
            $from = Cast::string($data['from'] ?? null);
            if ($texts === [] || $references === [] || $from === '') {
                continue;
            }
            $sets[] = ['name' => Cast::string($data['name'] ?? null, basename($file, '.json')), 'from' => $from, 'texts' => $texts, 'references' => $references, 'context' => self::sampleContext($data['context'] ?? null, count($texts))];
        }

        return $sets;
    }

    /** A sample file's `context`, or null when it has none. */
    private static function sampleContext(mixed $data, int $count): ?TranslationContext
    {
        if (! is_array($data)) {
            return null;
        }
        $roles = [];
        foreach (Cast::arr($data['titles'] ?? null) as $position) {
            if (is_int($position) && $position >= 0 && $position < $count) {
                $roles[$position] = [TranslationRole::Title];
            }
        }
        $brand = trim(Cast::string($data['brand'] ?? null));

        return new TranslationContext(
            kind: Cast::string($data['kind'] ?? null) === 'post' ? 'post' : 'page',
            navigation: ($data['navigation'] ?? false) === true,
            brand: $brand !== '' ? $brand : null,
            roles: $roles,
        );
    }
}
