<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Content\LintIssue;
use App\Modules\Shared\Ai\Content\SeoTextCutter;
use App\Modules\Shared\Ai\Content\TranslationLint;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The TextTranslator through the Laravel AI SDK (laravel/ai → Anthropic, config/bs-ai.php `translate`):
 * every text of one job in ONE call (TextTranslationAgent, structured output: one string per text, in
 * order). Bound by SharedServiceProvider only while the provider may be called (configured()). The
 * caller's TranslationContext goes into the agent's instructions, with the usual labels (WebLabels) of
 * a navigation page's title; the user message stays the plain list of texts. A formatted text's
 * answer gets its source's tags back, but for the values of its alt, title and aria-label attributes
 * (TranslatedMarkup).
 *
 * All or nothing: an answer that is not one string per text (a list too short or too long, a value
 * that is not text) is no answer, so a caller never stores half a page or texts on the wrong fields.
 * A failed or unusable call is tried once more when the time left in the budget still holds a whole
 * call (`timeout` per call, `budget` for both); after that every text comes back null (untranslated)
 * and the failure is logged without the texts. A successful answer is checked (TranslationLint); when
 * a text fails a Block rule, ONE repair call sends only the failing texts with what to fix, inside the
 * time left (at least 5 seconds), and a repaired text replaces its answer only when it has fewer Block
 * issues. A Google title or description still over its limit after that (or with no repair) is then
 * shortened without another call (SeoTextCutter), so none comes back over it. The log line of each check
 * holds counts only. Every call that answered (the first, a retry,
 * the repair call), an answer in the wrong shape included, is added to the caller's AiUsageMeter with
 * the tokens it used: the provider bills each one. Holds no state (safe as a per-call binding under Octane).
 * Every call carries the house writing guide when one is set (CurrentWritingGuide: one read per request or
 * job); its tokens, read from the prompt cache after the first call, count in the call's input tokens.
 */
final readonly class AnthropicTextTranslator implements TextTranslator
{
    /** Seconds that must be left in the budget for the repair call. */
    private const REPAIR_MIN_SECONDS = 5;

    /** Whether the provider this translator calls may be called (AiKeySource): AI translation is on only then. */
    public static function configured(): bool
    {
        return AiProviderCall::possible('translate');
    }

    public function translate(array $texts, string $from, string $to, ?TranslationContext $context = null, ?AiUsageMeter $meter = null): array
    {
        $none = array_map(static fn (string $text): ?string => null, $texts);
        if ($texts === [] || $from === $to) {
            return $none;
        }

        $timeout = max(1, Cast::int(config('bs-ai.translate.timeout'), 20));
        $budget = max(0, Cast::int(config('bs-ai.translate.budget'), 25));
        $started = microtime(true);
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $answer = $this->ask($texts, $from, $to, $timeout, $context, $meter);
                if ($answer !== null) {
                    $left = $budget - (microtime(true) - $started);

                    return $this->checked($texts, $answer, $from, $to, $timeout, $left, $context, $meter);
                }
                Log::warning('AI translation answered in the wrong shape', ['from' => $from, 'to' => $to, 'texts' => count($texts), 'attempt' => $attempt]);
            } catch (Throwable $e) {
                Log::warning('AI translation failed', ['from' => $from, 'to' => $to, 'texts' => count($texts), 'attempt' => $attempt, 'error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);
            }
            if (microtime(true) - $started + $timeout > $budget) {
                break;
            }
        }

        return $none;
    }

    /**
     * The answers after the lint check and, when a text is blocked and time allows, one repair call; a
     * Google title or description still over its limit is then shortened (`cut` in the log: how many).
     *
     * @param  list<string>  $texts
     * @param  list<string|null>  $answers
     * @return list<string|null>
     */
    private function checked(array $texts, array $answers, string $from, string $to, int $timeout, float $left, ?TranslationContext $context, ?AiUsageMeter $meter): array
    {
        try {
            $outcome = (int) floor($left) >= self::REPAIR_MIN_SECONDS && config('bs-ai.translate.repair', true) !== false
                ? self::repair($texts, $answers, $from, $to, Cast::string(config('bs-ai.translate.model'), 'claude-haiku-4-5'), min($timeout, (int) floor($left)), $context, meter: $meter)
                : self::unrepaired($texts, $answers, $from, $to, $context);
        } catch (Throwable $e) {
            // the repair call threw before it answered: no usage to read
            $fitted = SeoTextCutter::answers($answers, $to, $context, $texts);
            Log::warning('AI translation repair failed', ['from' => $from, 'to' => $to, 'error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300), 'cut' => $fitted['cut'], 'blocks_cut' => self::blocksAfterCut($texts, $fitted, $from, $to, $context)]);

            return $fitted['answers'];
        }
        if ($outcome['calls'] > 0) {
            $meter?->add($outcome['input'], $outcome['output'], $outcome['cache_read'], $outcome['cache_write']);
        }
        // blocks_after counts the answers as the repair left them, before any shortening
        $fitted = SeoTextCutter::answers($outcome['answers'], $to, $context, $texts);
        Log::info('AI translation checked', ['task' => 'translate', 'to' => $to, 'lint_version' => TranslationRules::VERSION, 'blocks_first' => $outcome['blocks_first'], 'blocks_after' => $outcome['blocks_after'], 'repaired' => $outcome['repaired'], 'cut' => $fitted['cut'], 'blocks_cut' => self::blocksAfterCut($texts, $fitted, $from, $to, $context)]);

        return $fitted['answers'];
    }

    /**
     * How many Block issues the answers still have after the cut (a count only).
     *
     * @param  list<string>  $texts
     * @param  array{answers: list<string|null>, cut: int}  $fitted
     */
    private static function blocksAfterCut(array $texts, array $fitted, string $from, string $to, ?TranslationContext $context): int
    {
        return array_sum(TranslationLint::blockCounts(TranslationLint::check($texts, $fitted['answers'], $from, $to, $context)));
    }

    /**
     * No repair (no time left): the answers as they are, with their Block count.
     *
     * @param  list<string>  $texts
     * @param  list<string|null>  $answers
     * @return array{answers: list<string|null>, blocks_first: int, blocks_after: int, repaired: bool, input: int, output: int, cache_read: int, cache_write: int, calls: int}
     */
    private static function unrepaired(array $texts, array $answers, string $from, string $to, ?TranslationContext $context): array
    {
        $blocks = array_sum(TranslationLint::blockCounts(TranslationLint::check($texts, $answers, $from, $to, $context)));

        return ['answers' => $answers, 'blocks_first' => $blocks, 'blocks_after' => $blocks, 'repaired' => false, 'input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0, 'calls' => 0];
    }

    /**
     * Checks the answers and, when a text has a Block issue, asks ONCE more for only those texts (same
     * model, the context's roles mapped to the new positions, what to fix listed); an answer is replaced
     * only by a repaired one with fewer Block issues ($repair false: only counts). Never a second repair. A failed repair call is thrown
     * to the caller. `calls` is 1 when the repair call answered (its tokens in `input`/`output`, and of
     * the input the prompt cache's in `cache_read`/`cache_write`), else 0. $meter as once() takes it.
     *
     * @param  list<string>  $texts
     * @param  list<string|null>  $answers
     * @return array{answers: list<string|null>, blocks_first: int, blocks_after: int, repaired: bool, input: int, output: int, cache_read: int, cache_write: int, calls: int}
     */
    public static function repair(array $texts, array $answers, string $from, string $to, string $model, int $timeout, ?TranslationContext $context = null, bool $repair = true, ?AiUsageMeter $meter = null): array
    {
        $issues = TranslationLint::check($texts, $answers, $from, $to, $context);
        $counts = TranslationLint::blockCounts($issues);
        $first = array_sum($counts);
        $result = ['answers' => $answers, 'blocks_first' => $first, 'blocks_after' => $first, 'repaired' => false, 'input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0, 'calls' => 0];
        if ($counts === [] || ! $repair) {
            return $result;
        }

        $positions = array_keys($counts);
        $subTexts = [];
        $fixes = [];
        $roles = [];
        foreach ($positions as $new => $old) {
            $subTexts[] = $texts[$old];
            $fixes[$new] = array_map(static fn (LintIssue $issue): string => $issue->detail, array_values(array_filter($issues, static fn (LintIssue $issue): bool => $issue->index === $old && $issue->isBlock())));
            if ($context !== null && isset($context->roles[$old])) {
                $roles[$new] = $context->roles[$old];
            }
        }
        $subContext = $context?->withRoles($roles);
        $call = self::once($subTexts, $from, $to, $model, $timeout, $subContext, $fixes, $meter);
        $result['input'] = $call['input'];
        $result['output'] = $call['output'];
        $result['cache_read'] = $call['cache_read'];
        $result['cache_write'] = $call['cache_write'];
        $result['calls'] = 1;
        if ($call['answers'] === null) {
            return $result;
        }

        $subCounts = TranslationLint::blockCounts(TranslationLint::check($subTexts, $call['answers'], $from, $to, $subContext));
        foreach ($positions as $new => $old) {
            if ($call['answers'][$new] !== null && trim($call['answers'][$new]) !== '' && ($subCounts[$new] ?? 0) < $counts[$old]) {
                $result['answers'][$old] = $call['answers'][$new];
                $result['repaired'] = true;
            }
        }
        $result['answers'] = array_values($result['answers']);
        $result['blocks_after'] = array_sum(TranslationLint::blockCounts(TranslationLint::check($texts, $result['answers'], $from, $to, $context)));

        return $result;
    }

    /**
     * One call: the translations in order, or null when the answer is not exactly one string per text.
     * The call's tokens go to $meter either way.
     *
     * @param  list<string>  $texts
     * @return list<string|null>|null
     */
    private function ask(array $texts, string $from, string $to, int $timeout, ?TranslationContext $context, ?AiUsageMeter $meter): ?array
    {
        $call = self::once($texts, $from, $to, Cast::string(config('bs-ai.translate.model'), 'claude-haiku-4-5'), $timeout, $context, meter: $meter);
        $meter?->add($call['input'], $call['output'], $call['cache_read'], $call['cache_write']);

        return $call['answers'];
    }

    /**
     * One call with $model, and the tokens it used (read by `ai:eval` through AiGateway::probe() to
     * compare models; the website's path goes through translate()). The answers are null when the answer
     * is not exactly one string per text. An error of the call is thrown to the caller. `input` counts
     * all the input tokens; `cache_read` and `cache_write` the part of them Anthropic read from or wrote
     * to the prompt cache (0 when it reports none). $meter learns only that the call was sent: its tokens are the
     * caller's to add.
     *
     * @param  list<string>  $texts
     * @param  array<int, list<string>>  $fixes  a repair call: position → what to fix
     * @return array{answers: list<string|null>|null, input: int, output: int, cache_read: int, cache_write: int}
     */
    public static function once(array $texts, string $from, string $to, string $model, int $timeout, ?TranslationContext $context = null, array $fixes = [], ?AiUsageMeter $meter = null): array
    {
        $labels = [];
        if ($context !== null && $context->navigation) {
            $titles = [];
            foreach ($context->titles() as $position) {
                if (isset($texts[$position])) {
                    $titles[] = $texts[$position];
                }
            }
            $labels = WebLabels::for($titles, $from, $to);
        }
        // the house writing guide, read once per request or job (scoped), whatever the number of calls
        $guide = app(CurrentWritingGuide::class)->get();
        $response = AiProviderCall::send(
            new TextTranslationAgent($from, $to, $context, $labels, $fixes, $guide),
            (string) json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            task: 'translate',
            model: $model,
            timeout: $timeout,
            meter: $meter,
        );
        $usage = [
            'input' => max(0, $response->usage->inputTokens),
            'output' => max(0, $response->usage->outputTokens),
            'cache_read' => max(0, $response->usage->cacheReadInputTokens ?? 0),
            'cache_write' => max(0, $response->usage->cacheWriteInputTokens ?? 0),
        ];
        $list = $response->structured['translations'] ?? null;
        if (! is_array($list) || ! array_is_list($list) || count($list) !== count($texts)) {
            return ['answers' => null, ...$usage];
        }
        $out = [];
        foreach ($list as $i => $value) {
            if (! is_string($value)) {
                return ['answers' => null, ...$usage];
            }
            $out[] = trim($value) === '' ? null : TranslatedMarkup::keep($texts[$i], $value);
        }

        return ['answers' => $out, ...$usage];
    }
}
