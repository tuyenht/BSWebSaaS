<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Content\PostAnswerReader;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostReading;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefFault;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostBriefProblem;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostStep;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\PostWriterFailure;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\PostWriter;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The PostWriter through the Laravel AI SDK (laravel/ai → Anthropic, config/bs-ai.php `write_post`).
 * What is sent is held to PostBriefLimits first: a brief over a limit is refused before any call. A step
 * is one call (PostWriterAgent), its answer read by PostAnswerReader. An answer that is refused, or holds
 * a figure the customer's texts do not, gets ONE repair call naming what to fix, inside the time left in
 * the budget. Then: an accepted answer is returned, of two the one with fewer such figures, those that
 * are left beside it; with none accepted the step fails (Unusable). A certificate the customer names is
 * handed on to be checked and starts no repair (FigureDoubt). A call that throws is not sent again:
 * the step fails (Provider), unless an accepted answer is already there. Every call that answered goes to
 * the caller's AiUsageMeter. Logs hold counts and the provider's error, never the texts. Holds no state.
 */
final readonly class AnthropicPostWriter implements PostWriter
{
    /** Seconds that must be left in the budget for the repair call. */
    private const int REPAIR_MIN_SECONDS = 20;

    /**
     * @param  string|null  $model  the model to call, null for the configured one (`ai:eval` names others)
     * @param  bool|null  $repair  whether a repair call may follow, null for the configuration's word
     */
    public function __construct(private ?string $model = null, private ?bool $repair = null) {}

    /** Whether posts may be written: the job is switched on and the provider it calls has a key. */
    public static function configured(): bool
    {
        return config('bs-ai.write_post.enabled') === true && self::hasKey();
    }

    /** Whether the provider this writer calls has a key, the switch aside: `ai:eval` measures before it is turned on. */
    public static function hasKey(): bool
    {
        $provider = Cast::string(config('bs-ai.write_post.provider'), 'anthropic');

        return trim(Cast::string(config("ai.providers.{$provider}.key"))) !== '';
    }

    public function outline(PostBrief $brief, ?AiUsageMeter $meter = null): WrittenOutline
    {
        self::refuse(PostBriefLimits::configured()->problem($brief));

        return $this->write(
            PostStep::Outline,
            new PostWriterAgent(PostStep::Outline, $brief, guide: self::guide()),
            ['customer' => $brief->payload()],
            static fn (array $answer): PostReading => PostAnswerReader::outline($brief, $answer),
            $meter,
        );
    }

    public function section(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious = '', string $digest = '', string $replaced = '', ?AiUsageMeter $meter = null): WrittenSection
    {
        $limits = PostBriefLimits::configured();
        self::refuse($limits->problem($brief) ?? $limits->outlineProblem($brief, $outline) ?? $limits->previousProblem($endOfPrevious)
            ?? ($digest === '' ? null : $limits->digestProblem($digest)) ?? $limits->replacedProblem($replaced));
        $row = $outline->rows[$index] ?? null;
        if ($row === null) {
            throw new PostWriterException(PostWriterFailure::Refused, new PostBriefProblem('outline.row', PostBriefFault::Invalid, row: $index));
        }
        $payload = ['customer' => $brief->payload(), 'outline' => $outline->payload(), 'section' => $row->payload()];
        // what the answer may take a figure from is the brief alone: the reader is given none of these
        $payload += array_filter(
            ['previous_section_end' => $endOfPrevious, 'digest' => $digest, 'replaced_text' => $replaced],
            static fn (string $text): bool => trim($text) !== '',
        );

        return $this->write(
            PostStep::Section,
            new PostWriterAgent(PostStep::Section, $brief, $row, self::guide()),
            $payload,
            static fn (array $answer): PostReading => PostAnswerReader::section($brief, $outline, $index, $answer),
            $meter,
        );
    }

    public function finish(PostBrief $brief, PostOutline $outline, string $digest, ?AiUsageMeter $meter = null): WrittenFinish
    {
        $limits = PostBriefLimits::configured();
        self::refuse($limits->problem($brief) ?? $limits->outlineProblem($brief, $outline) ?? $limits->digestProblem($digest));

        return $this->write(
            PostStep::Finish,
            new PostWriterAgent(PostStep::Finish, $brief, guide: self::guide()),
            ['customer' => $brief->payload(), 'digest' => $digest],
            static fn (array $answer): PostReading => PostAnswerReader::finish($brief, $outline, $answer),
            $meter,
        );
    }

    /**
     * The step's call and its one repair.
     *
     * @template T of object
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(array<array-key, mixed>): PostReading<T>  $read
     * @return T
     */
    private function write(PostStep $step, PostWriterAgent $agent, array $payload, Closure $read, ?AiUsageMeter $meter): object
    {
        $budget = max(1, Cast::int(config('bs-ai.write_post.budget'), 150));
        $timeout = min($budget, max(1, Cast::int(config('bs-ai.write_post.timeout'), 90)));
        $repair = $this->repair ?? config('bs-ai.write_post.repair', true) !== false;
        $started = microtime(true);
        $best = null;
        $failure = PostWriterFailure::Unusable;
        for ($call = 1; $call <= 2; $call++) {
            $left = (int) floor($budget - (microtime(true) - $started));
            if ($call === 2 && (! $repair || $left < self::REPAIR_MIN_SECONDS)) {
                break;
            }
            try {
                $answer = $this->ask($agent, $payload, $call === 1 ? $timeout : min($timeout, $left), $meter);
            } catch (Throwable $e) {
                Log::warning('AI post writing failed', ['step' => $step->value, 'call' => $call, 'error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);
                $failure = PostWriterFailure::Provider;

                break;
            }
            $reading = $read($answer);
            Log::info('AI post writing checked', ['task' => 'write_post', 'step' => $step->value, 'call' => $call, 'problems' => count($reading->problems), 'figures' => count($reading->figures)]);
            $invented = $reading->invented();
            if ($reading->value !== null && ($best === null || count($invented) <= count($best->invented()))) {
                $best = $reading;
            }
            if ($reading->value !== null && $invented === []) {
                break;
            }
            $payload['earlier_answer'] = $answer;
            $payload['fix'] = $reading->value === null ? $reading->problems : self::figuresToFix($invented);
        }

        return $best->value ?? throw new PostWriterException($failure);
    }

    /**
     * One call; its answer as it came ([] when it is no JSON object). Its tokens go to $meter either way.
     *
     * @param  array<string, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function ask(PostWriterAgent $agent, array $payload, int $timeout, ?AiUsageMeter $meter): array
    {
        $response = $agent->prompt(
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            provider: Cast::string(config('bs-ai.write_post.provider'), 'anthropic'),
            model: $this->model ?? Cast::string(config('bs-ai.write_post.model'), 'claude-sonnet-5-5'),
            timeout: $timeout,
        );
        $meter?->add($response->usage->inputTokens, $response->usage->outputTokens, $response->usage->cacheReadInputTokens ?? 0, $response->usage->cacheWriteInputTokens ?? 0);

        return Cast::arr($response->structured ?? null);
    }

    /**
     * @param  list<PostFigure>  $figures
     * @return list<string>
     */
    private static function figuresToFix(array $figures): array
    {
        $words = array_values(array_unique(array_map(static fn (PostFigure $figure): string => $figure->words, $figures)));

        return array_map(static fn (string $figure): string => 'Not in the customer\'s material, say it without this figure or name: '.$figure, $words);
    }

    private static function guide(): ?WritingGuide
    {
        return app(CurrentWritingGuide::class)->get();
    }

    private static function refuse(?PostBriefProblem $problem): void
    {
        if ($problem !== null) {
            throw new PostWriterException(PostWriterFailure::Refused, $problem);
        }
    }
}
