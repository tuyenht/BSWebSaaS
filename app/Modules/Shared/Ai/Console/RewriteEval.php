<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Console;

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiProviderCall;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\AnthropicTextEditor;
use App\Modules\Shared\Ai\Editing\EditedPassage;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\Passage;
use App\Modules\Shared\Ai\Editing\PassageKind;
use App\Modules\Shared\Ai\Editing\TextEditorException;
use App\Modules\Shared\Support\Cast;
use JsonException;

/**
 * What `ai:eval rewrite` does with one instruction on one sample text: carries it out as a job would and says
 * what it took: the passages edited, unchanged and refused, the calls, tokens and US dollars, the AI words a
 * customer would have paid, the figures to read again. No website, no quota, nothing stored; no text is given
 * back.
 *
 * @phpstan-type Run array{model: string, text: string, instruction: string, edited: int, unchanged: int, refused: int, calls: int, input: int, output: int, micro_usd: int, words: int, figures: int, failed: string}
 */
final class RewriteEval
{
    public const array HEAD = ['Model', 'Text', 'Instruction', 'Edited / unchanged / refused', 'Calls', 'Tokens in', 'Tokens out', 'Cost (USD)', 'AI words charged', 'Figures to read again', 'Failed'];

    /** @return Run */
    public static function run(string $name, EditRequest $request, string $model, bool $repair): array
    {
        $meter = new AiUsageMeter;
        $run = ['model' => $model, 'text' => $name, 'instruction' => $request->instruction->value, 'edited' => 0, 'unchanged' => 0, 'refused' => count($request->asked()), 'words' => 0, 'figures' => 0, 'failed' => ''];
        try {
            $edited = (new AnthropicTextEditor(edits: true, checks: false, model: $model, repair: $repair))->edit($request, $meter);
            $run = [...$run,
                'edited' => count(array_unique(array_map(static fn (EditedPassage $passage): int => $passage->number, $edited->edits))),
                'unchanged' => count($edited->unchanged),
                'refused' => count($edited->left),
                'words' => AiGateway::editCost($request, $edited->edits),
                'figures' => array_sum(array_map(static fn (EditedPassage $passage): int => count($passage->toRead) + count($passage->lost), $edited->edits)),
            ];
        } catch (TextEditorException $e) {
            $run['failed'] = $e->failure->value.($e->fault === null ? '' : ' ('.$e->fault->value.')');
        }

        return [...$run,
            'calls' => $meter->calls(), 'input' => $meter->inputTokens(), 'output' => $meter->outputTokens(),
            'micro_usd' => AiGateway::modelCostMicroUsd($model, $meter->inputTokens(), $meter->outputTokens(), $meter->cacheReadTokens(), $meter->cacheWriteTokens(), AiProviderCall::providerOf(AiTask::Rewrite->value)),
        ];
    }

    /**
     * One line of the table, under HEAD.
     *
     * @param  Run  $run
     * @return list<string>
     */
    public static function line(array $run): array
    {
        return [
            $run['model'], $run['text'], $run['instruction'], $run['edited'].' / '.$run['unchanged'].' / '.$run['refused'], (string) $run['calls'], (string) $run['input'], (string) $run['output'],
            number_format($run['micro_usd'] / 1_000_000, 4), (string) $run['words'], (string) $run['figures'], $run['failed'],
        ];
    }

    /**
     * The runs of each model and instruction added up, as runs again: `text` counts them, `failed` the failures.
     *
     * @param  list<Run>  $runs
     * @return list<Run>
     */
    public static function totals(array $runs): array
    {
        $groups = [];
        foreach ($runs as $run) {
            $groups[$run['model'].' '.$run['instruction']][] = $run;
        }
        $totals = [];
        foreach ($groups as $group) {
            $sum = static fn (string $key): int => array_sum(array_map(static fn (int|string $value): int => (int) $value, array_column($group, $key)));
            $failed = count(array_filter($group, static fn (array $run): bool => $run['failed'] !== ''));
            $totals[] = [
                'model' => $group[0]['model'], 'text' => 'all '.count($group), 'instruction' => $group[0]['instruction'],
                'edited' => $sum('edited'), 'unchanged' => $sum('unchanged'), 'refused' => $sum('refused'), 'calls' => $sum('calls'), 'input' => $sum('input'),
                'output' => $sum('output'), 'micro_usd' => $sum('micro_usd'), 'words' => $sum('words'), 'figures' => $sum('figures'), 'failed' => $failed === 0 ? '' : (string) $failed,
            ];
        }

        return $totals;
    }

    /**
     * The edits of a folder's sample files, by file name; a file that holds none stands with an empty list.
     *
     * @return array<string, list<EditRequest>>
     */
    public static function samples(string $dir): array
    {
        $samples = [];
        foreach (glob(rtrim($dir, '/').'/*.json') ?: [] as $file) {
            try {
                $data = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $data = null;
            }
            $samples[basename($file, '.json')] = self::requests(Cast::arr($data));
        }

        return $samples;
    }

    /**
     * @param  array<string, mixed>  $data  a language, `passages` (each a kind and a text, numbered from 1) and `edits`
     * @return list<EditRequest>
     */
    private static function requests(array $data): array
    {
        $passages = [];
        foreach (array_values(Cast::arr($data['passages'] ?? null)) as $i => $passage) {
            $passage = Cast::arr($passage);
            $passages[] = new Passage($i + 1, Cast::string($passage['text'] ?? null), PassageKind::tryFrom(Cast::string($passage['kind'] ?? null)) ?? PassageKind::Text);
        }
        $requests = [];
        foreach (Cast::arr($data['edits'] ?? null) as $edit) {
            $edit = Cast::arr($edit);
            $instruction = EditInstruction::tryFrom(Cast::string($edit['instruction'] ?? null));
            if ($instruction === null || $passages === []) {
                continue;
            }
            $requests[] = new EditRequest(
                instruction: $instruction,
                passages: $passages,
                language: Cast::string($data['language'] ?? null),
                change: array_values(array_filter(Cast::arr($edit['change'] ?? null), is_int(...))),
                words: Cast::int($edit['words'] ?? null),
                keyword: Cast::string($edit['keyword'] ?? null),
                questions: Cast::strings($edit['questions'] ?? null),
                sources: Cast::strings($edit['sources'] ?? null),
                material: Cast::string($data['material'] ?? null),
                brand: Cast::stringOrNull($data['brand'] ?? null),
            );
        }

        return $requests;
    }
}
