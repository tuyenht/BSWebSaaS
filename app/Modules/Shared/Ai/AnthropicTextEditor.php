<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditedText;
use App\Modules\Shared\Ai\Editing\EditLimits;
use App\Modules\Shared\Ai\Editing\EditReading;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\EditRequestFault;
use App\Modules\Shared\Ai\Editing\TextAnswerReader;
use App\Modules\Shared\Ai\Editing\TextEditorException;
use App\Modules\Shared\Ai\Editing\TextEditorFailure;
use App\Modules\Shared\Ai\Editing\TextVerdict;
use App\Modules\Shared\Contracts\TextEditor;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The TextEditor through the Laravel AI SDK (laravel/ai → Anthropic): edit() by config/bs-ai.php `rewrite`,
 * check() by `check`, each with its own switch, model and times. A request over EditLimits is refused before any
 * call. What the first answer has right is kept; one repair call, inside the time left in the budget, asks again
 * only for the passages that failed and says why; what fails again is left alone. A call that throws is not
 * sent again. Every call that answered goes to the caller's AiUsageMeter. Logs hold counts and codes, of a call
 * that broke the kind of error and its code: a provider's message may repeat the texts. Holds no state.
 */
final readonly class AnthropicTextEditor implements TextEditor
{
    /** Seconds that must be left in the budget for the repair call. */
    private const int REPAIR_MIN_SECONDS = 20;

    /**
     * @param  bool  $edits  whether edit() may call the provider
     * @param  bool  $checks  whether check() may
     * @param  string|null  $model  the model to call, null for the configured one (`ai:eval` names others)
     * @param  bool|null  $repair  whether a repair call may follow, null for the configuration's word
     */
    public function __construct(private bool $edits, private bool $checks, private ?string $model = null, private ?bool $repair = null) {}

    /** Whether the job (Rewrite or Check) is switched on and the provider it calls has a key. */
    public static function configured(AiTask $task): bool
    {
        return config("bs-ai.{$task->value}.enabled") === true && self::hasKey($task);
    }

    /** Whether the provider of the job has a key, the switch aside: `ai:eval` measures before it is turned on. */
    public static function hasKey(AiTask $task): bool
    {
        $provider = Cast::string(config("bs-ai.{$task->value}.provider"), 'anthropic');

        return trim(Cast::string(config("ai.providers.{$provider}.key"))) !== '';
    }

    public function edit(EditRequest $request, ?AiUsageMeter $meter = null): EditedText
    {
        $task = AiTask::Rewrite;
        self::refuse($this->edits, $request->fault(EditLimits::configured($task)));
        $agent = new TextEditorAgent($request);
        $order = array_keys($request->asked());
        $waiting = $order;
        $payload = $request->payload($waiting);
        $edits = [];
        $unchanged = [];
        $written = 0;
        $failure = TextEditorFailure::Unusable;
        $started = microtime(true);
        for ($call = 1; $call <= 2 && $waiting !== [] && $this->mayCall($task, $call, $started); $call++) {
            $answer = $this->ask($task, $agent, $payload, $call, $started, $meter);
            if ($answer === null) {
                $failure = TextEditorFailure::Provider;

                break;
            }
            $reading = self::read($task, $call, static fn (): EditReading => TextAnswerReader::edits($request, $waiting, $answer, $written));
            if ($reading === null) {
                break;
            }
            Log::info('AI text edit checked', [
                'task' => $task->value, 'instruction' => $request->instruction->value, 'call' => $call, 'edited' => count($reading->edits),
                'unchanged' => count($reading->unchanged), 'refused' => count($reading->problems), 'dropped' => $reading->dropped, 'shape' => $reading->misshapen === null,
            ]);
            $edits += $reading->edits;
            $written += $reading->words;
            $unchanged = [...$unchanged, ...$reading->unchanged];
            $waiting = $reading->misshapen === null ? array_keys($reading->problems) : $waiting;
            $payload = [...$request->payload($waiting), 'earlier_answer' => self::entries($answer, $waiting), 'fix' => $reading->misshapen !== null
                ? [$reading->misshapen]
                : array_map(static fn (int $number, string $problem): string => "Passage {$number} {$problem}", $waiting, $reading->problems)];
        }
        if ($edits === [] && $unchanged === []) {
            throw new TextEditorException($failure);
        }
        $texts = [];
        foreach ($order as $number) {
            array_push($texts, ...($edits[$number] ?? []));
        }

        return new EditedText($texts, $unchanged, $waiting);
    }

    public function check(CheckRequest $request, ?AiUsageMeter $meter = null): TextVerdict
    {
        $task = AiTask::Check;
        self::refuse($this->checks, $request->fault(EditLimits::configured($task)));
        $agent = new TextCheckAgent;
        $payload = $request->payload();
        $failure = TextEditorFailure::Unusable;
        $started = microtime(true);
        for ($call = 1; $call <= 2 && $this->mayCall($task, $call, $started); $call++) {
            $answer = $this->ask($task, $agent, $payload, $call, $started, $meter);
            if ($answer === null) {
                $failure = TextEditorFailure::Provider;

                break;
            }
            $reading = self::read($task, $call, static fn (): object => TextAnswerReader::verdict($request, $answer));
            if ($reading === null) {
                break;
            }
            Log::info('AI text check read', ['task' => $task->value, 'call' => $call, 'problems' => count($reading->problems)]);
            if ($reading->value !== null) {
                return $reading->value;
            }
            $payload = [...$request->payload(), 'earlier_answer' => $answer, 'fix' => $reading->problems];
        }

        throw new TextEditorException($failure);
    }

    /** @throws TextEditorException */
    private static function refuse(bool $on, ?EditRequestFault $fault): void
    {
        if (! $on) {
            throw new TextEditorException(TextEditorFailure::Off);
        }
        if ($fault !== null) {
            throw new TextEditorException(TextEditorFailure::Refused, $fault);
        }
    }

    /** Whether call $call may be made: the first always, the repair when it is on and has time left. */
    private function mayCall(AiTask $task, int $call, float $started): bool
    {
        return $call === 1
            || (($this->repair ?? config("bs-ai.{$task->value}.repair", true) !== false) && self::left($task, $started) >= self::REPAIR_MIN_SECONDS);
    }

    /** Whole seconds left in the job's budget. */
    private static function left(AiTask $task, float $started): int
    {
        return (int) floor(max(1, Cast::int(config("bs-ai.{$task->value}.budget"), 25)) - (microtime(true) - $started));
    }

    /**
     * One call; its answer as it came ([] when it is no JSON object), null when it broke. Its tokens go to $meter
     * once it answered.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function ask(AiTask $task, TextEditorAgent|TextCheckAgent $agent, array $payload, int $call, float $started, ?AiUsageMeter $meter): ?array
    {
        $timeout = max(1, Cast::int(config("bs-ai.{$task->value}.timeout"), 20));
        try {
            $response = $agent->prompt(
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                provider: Cast::string(config("bs-ai.{$task->value}.provider"), 'anthropic'),
                model: $this->model ?? Cast::string(config("bs-ai.{$task->value}.model")),
                timeout: max(1, min($timeout, self::left($task, $started))),
            );
        } catch (Throwable $e) {
            Log::warning('AI text edit failed', ['task' => $task->value, 'call' => $call, 'error' => $e::class, 'code' => $e->getCode()]);

            return null;
        }
        $meter?->add($response->usage->inputTokens, $response->usage->outputTokens, $response->usage->cacheReadInputTokens ?? 0, $response->usage->cacheWriteInputTokens ?? 0);

        return Cast::arr($response->structured ?? null);
    }

    /**
     * An answer that cannot be read through is not passed on, and starts no repair.
     *
     * @template T of object
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private static function read(AiTask $task, int $call, callable $read): ?object
    {
        try {
            return $read();
        } catch (Throwable $e) {
            Log::warning('AI text edit not read', ['task' => $task->value, 'call' => $call, 'error' => $e::class]);

            return null;
        }
    }

    /**
     * What an answer holds for the passages still waiting: the rest of it is taken and need not be paid for again.
     *
     * @param  array<string, mixed>  $answer
     * @param  list<int>  $waiting
     * @return array<string, mixed>
     */
    private static function entries(array $answer, array $waiting): array
    {
        return array_map(static fn (mixed $list): mixed => is_array($list)
            ? array_values(array_filter($list, static fn (mixed $entry): bool => ! is_array($entry) || in_array($entry['number'] ?? null, $waiting, true)))
            : $list, $answer);
    }
}
