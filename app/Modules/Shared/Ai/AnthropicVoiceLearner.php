<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\PostWriterFailure;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Contracts\VoiceLearner;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The VoiceLearner through the Laravel AI SDK (laravel/ai → Anthropic, config/bs-ai.php `learn_voice`). Of an answer
 * only what stands in the closed list for the language is taken (VoiceManner::read). Logs hold counts and codes,
 * never a text. Holds no state.
 */
final readonly class AnthropicVoiceLearner implements VoiceLearner
{
    /** @param  bool  $on  whether learn() may call the provider */
    public function __construct(private bool $on) {}

    /** Whether the job is switched on and the provider it calls has a key. */
    public static function configured(): bool
    {
        $provider = Cast::string(config('bs-ai.learn_voice.provider'), 'anthropic');

        return config('bs-ai.learn_voice.enabled') === true && trim(Cast::string(config("ai.providers.{$provider}.key"))) !== '';
    }

    public function learn(array $texts, string $language, ?AiUsageMeter $meter = null): array
    {
        if (! $this->on) {
            throw new PostWriterException(PostWriterFailure::Off);
        }
        if ($texts === []) {
            throw new PostWriterException(PostWriterFailure::Refused);
        }
        try {
            $response = new VoiceLearnAgent($language)->prompt(
                json_encode(['voice_samples' => $texts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                provider: Cast::string(config('bs-ai.learn_voice.provider'), 'anthropic'),
                model: Cast::string(config('bs-ai.learn_voice.model')),
                timeout: max(1, Cast::int(config('bs-ai.learn_voice.timeout'), 40)),
            );
        } catch (Throwable $e) {
            Log::warning('AI voice learning failed', ['error' => $e::class, 'code' => $e->getCode()]);

            throw new PostWriterException(PostWriterFailure::Provider);
        }
        $meter?->add($response->usage->inputTokens, $response->usage->outputTokens, $response->usage->cacheReadInputTokens ?? 0, $response->usage->cacheWriteInputTokens ?? 0);
        $manner = self::chosen($response->structured ?? null, $language);
        Log::info('AI voice learning read', ['posts' => count($texts), 'choices' => count($manner)]);

        return $manner === [] ? throw new PostWriterException(PostWriterFailure::Unusable) : $manner;
    }

    /**
     * The choices of an answer: each field's own alone, one of the closed list for $language.
     *
     * @return list<VoiceManner>
     */
    public static function chosen(mixed $answer, string $language): array
    {
        $own = array_filter(
            Cast::arr(Cast::arr($answer)['voice'] ?? null),
            static fn (mixed $code, int|string $axis): bool => is_string($code) && VoiceManner::tryFrom($code)?->axis() === $axis,
            ARRAY_FILTER_USE_BOTH,
        );

        return VoiceManner::read($own, $language);
    }
}
