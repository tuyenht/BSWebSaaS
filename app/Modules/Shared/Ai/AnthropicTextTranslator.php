<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The TextTranslator through the Laravel AI SDK (laravel/ai → Anthropic, config/bs-ai.php `translate`):
 * every text of one job in ONE call (TextTranslationAgent, structured output: one string per text, in
 * order). Bound by SharedServiceProvider only while the provider's key is set (configured()). The
 * caller's TranslationContext goes into the agent's instructions, with the usual labels (WebLabels) of
 * a navigation page's title; the user message stays the plain list of texts. A formatted text's
 * answer gets its source's tags back, but for the values of its alt, title and aria-label attributes
 * (TranslatedMarkup).
 *
 * All or nothing: an answer that is not one string per text (a list too short or too long, a value
 * that is not text) is no answer, so a caller never stores half a page or texts on the wrong fields.
 * A failed or unusable call is tried once more when the time left in the budget still holds a whole
 * call (`timeout` per call, `budget` for both); after that every text comes back null (untranslated)
 * and the failure is logged without the texts. Holds no state (safe as a per-call binding under Octane).
 */
final readonly class AnthropicTextTranslator implements TextTranslator
{
    /** Whether the provider this translator calls has a key: AI translation is on only then. */
    public static function configured(): bool
    {
        $provider = Cast::string(config('bs-ai.translate.provider'), 'anthropic');

        return trim(Cast::string(config("ai.providers.{$provider}.key"))) !== '';
    }

    public function translate(array $texts, string $from, string $to, ?TranslationContext $context = null): array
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
                $answer = $this->ask($texts, $from, $to, $timeout, $context);
                if ($answer !== null) {
                    return $answer;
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
     * One call: the translations in order, or null when the answer is not exactly one string per text.
     *
     * @param  list<string>  $texts
     * @return list<string|null>|null
     */
    private function ask(array $texts, string $from, string $to, int $timeout, ?TranslationContext $context): ?array
    {
        return self::once($texts, $from, $to, Cast::string(config('bs-ai.translate.model'), 'claude-haiku-4-5'), $timeout, $context)['answers'];
    }

    /**
     * One call with $model, and the tokens it used (read by `ai:eval` through AiGateway::probe() to
     * compare models; the website's path goes through translate()). The answers are null when the answer
     * is not exactly one string per text. An error of the call is thrown to the caller.
     *
     * @param  list<string>  $texts
     * @return array{answers: list<string|null>|null, input: int, output: int}
     */
    public static function once(array $texts, string $from, string $to, string $model, int $timeout, ?TranslationContext $context = null): array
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
        $response = (new TextTranslationAgent($from, $to, $context, $labels))->prompt(
            (string) json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            provider: Cast::string(config('bs-ai.translate.provider'), 'anthropic'),
            model: $model,
            timeout: $timeout,
        );
        $usage = ['input' => max(0, $response->usage->inputTokens), 'output' => max(0, $response->usage->outputTokens)];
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
