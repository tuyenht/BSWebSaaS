<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * The provider calls one running part made and the tokens they used, added up: the first call, a
 * retry and a repair call all count (the provider bills each). The translator adds every call it can
 * read the usage of (an answer in the wrong shape included); a call that threw before it answered
 * reports nothing, so nothing is added for it. AiGateway::settle() records the sum and its cost.
 *
 * AiProviderCall tells it of each call as it is sent, one that will fail included, and with which stored key:
 * the numbers of the key and of its provider, never the key itself nor its label.
 *
 * The input tokens are ALL of a call's input tokens (laravel/ai's TextUsage::$inputTokens); the cache
 * read and cache write tokens are the part of them Anthropic read from or wrote to the prompt cache,
 * kept apart because each is priced on its own (AiGateway::costMicroUsd()).
 *
 * One part's object (AiSlot::$usage), never shared between requests.
 */
final class AiUsageMeter
{
    private int $calls = 0;

    private int $input = 0;

    private int $output = 0;

    private int $cacheRead = 0;

    private int $cacheWrite = 0;

    /** @var array<int, true> the stored keys the calls were sent with; 0 is the server configuration's */
    private array $keys = [];

    /** @var array<int, true> the providers those stored keys belong to */
    private array $providers = [];

    /** One more provider call is sent, with a stored key and its provider, or (null) the server configuration's key. */
    public function sent(?int $keyId, ?int $providerId): void
    {
        $this->keys[$keyId ?? 0] = true;
        if ($providerId !== null) {
            $this->providers[$providerId] = true;
        }
    }

    /** Whether a provider call was sent, answered or not. */
    public function wasSent(): bool
    {
        return $this->keys !== [];
    }

    /** Whether a call was sent with the server configuration's key. */
    public function usedServerKey(): bool
    {
        return isset($this->keys[0]);
    }

    /** The stored key every call was sent with; null when they differ, or the server configuration's was used. */
    public function keyId(): ?int
    {
        return count($this->keys) === 1 ? (array_key_first($this->keys) ?: null) : null;
    }

    /** @return list<int> the providers of the stored keys the calls were sent with, each once */
    public function providerIds(): array
    {
        return array_keys($this->providers);
    }

    /**
     * One more provider call answered, with the tokens it used (a negative count is read as 0):
     * $inputTokens all of them, $cacheReadTokens and $cacheWriteTokens the part read from and written
     * to the prompt cache.
     */
    public function add(int $inputTokens, int $outputTokens, int $cacheReadTokens = 0, int $cacheWriteTokens = 0): void
    {
        $this->calls++;
        $this->input += max(0, $inputTokens);
        $this->output += max(0, $outputTokens);
        $this->cacheRead += max(0, $cacheReadTokens);
        $this->cacheWrite += max(0, $cacheWriteTokens);
    }

    /** How many provider calls answered. */
    public function calls(): int
    {
        return $this->calls;
    }

    public function inputTokens(): int
    {
        return $this->input;
    }

    public function outputTokens(): int
    {
        return $this->output;
    }

    /** Of the input tokens, those read from the prompt cache. */
    public function cacheReadTokens(): int
    {
        return $this->cacheRead;
    }

    /** Of the input tokens, those written to the prompt cache. */
    public function cacheWriteTokens(): int
    {
        return $this->cacheWrite;
    }
}
