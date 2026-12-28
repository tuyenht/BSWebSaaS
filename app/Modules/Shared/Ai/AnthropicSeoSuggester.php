<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Content\SeoPairLint;
use App\Modules\Shared\Contracts\SeoSuggester;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The SeoSuggester through the Laravel AI SDK (laravel/ai → Anthropic, config/bs-ai.php `seo_pair`):
 * one call (SeoPairAgent), its answer cleaned (SeoPair::clean) and checked (SeoPairLint). An answer that
 * fails, or is not a title and a description, gets ONE repair call naming what to fix, inside the time
 * left in the budget; one that still fails is no answer. A call that throws is not tried again here (the
 * person asks again). At most two calls, `budget` seconds for both; every call that answered goes to the
 * caller's AiUsageMeter. Logs hold counts, never the texts. Bound by SharedServiceProvider only while the
 * provider's key is set (configured()). Holds no state.
 */
final readonly class AnthropicSeoSuggester implements SeoSuggester
{
    /** Seconds that must be left in the budget for the repair call. */
    private const int REPAIR_MIN_SECONDS = 3;

    /** Whether the provider this suggester calls has a key. */
    public static function configured(): bool
    {
        $provider = Cast::string(config('bs-ai.seo_pair.provider'), 'anthropic');

        return trim(Cast::string(config("ai.providers.{$provider}.key"))) !== '';
    }

    public function suggest(SeoSource $source, string $language, ?AiUsageMeter $meter = null): ?SeoPair
    {
        $budget = max(1, Cast::int(config('bs-ai.seo_pair.budget'), 12));
        $timeout = min($budget, max(1, Cast::int(config('bs-ai.seo_pair.timeout'), 10)));
        $started = microtime(true);
        $earlier = null;
        $problems = [];
        for ($call = 1; $call <= 2; $call++) {
            $left = (int) floor($budget - (microtime(true) - $started));
            if ($call === 2 && ($left < self::REPAIR_MIN_SECONDS || config('bs-ai.seo_pair.repair', true) === false)) {
                break;
            }
            try {
                $earlier = self::ask($source, $language, $call === 1 ? $timeout : min($timeout, $left), $earlier, $problems, $meter);
            } catch (Throwable $e) {
                Log::warning('AI search title suggestion failed', ['language' => $language, 'call' => $call, 'error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);

                return null;
            }
            $problems = $earlier === null ? ['Answer with a title and a description, both text.'] : SeoPairLint::problems($source, $earlier, $language);
            Log::info('AI search title suggestion checked', ['task' => 'seo_pair', 'language' => $language, 'call' => $call, 'problems' => count($problems)]);
            if ($problems === []) {
                return $earlier;
            }
        }

        return null;
    }

    /**
     * One call; null when the answer is not two strings. Its tokens go to $meter either way.
     *
     * @param  list<string>  $problems  a repair call: what to fix in $earlier
     */
    private static function ask(SeoSource $source, string $language, int $timeout, ?SeoPair $earlier, array $problems, ?AiUsageMeter $meter): ?SeoPair
    {
        $payload = $source->payload();
        if ($earlier !== null) {
            $payload['earlier_answer'] = ['title' => $earlier->title, 'description' => $earlier->description];
        }
        $response = (new SeoPairAgent($source->kind, $language, $problems))->prompt(
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            provider: Cast::string(config('bs-ai.seo_pair.provider'), 'anthropic'),
            model: Cast::string(config('bs-ai.seo_pair.model'), 'claude-haiku-4-5'),
            timeout: $timeout,
        );
        $meter?->add($response->usage->inputTokens, $response->usage->outputTokens, $response->usage->cacheReadInputTokens ?? 0, $response->usage->cacheWriteInputTokens ?? 0);
        $title = $response->structured['title'] ?? null;
        $description = $response->structured['description'] ?? null;

        return is_string($title) && is_string($description) ? SeoPair::clean($title, $description) : null;
    }
}
