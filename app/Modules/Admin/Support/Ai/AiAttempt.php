<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/**
 * One attempt at a channel, as AiUsageLedger::settle() records it: counts only (never a prompt, an
 * answer or a customer's name). `ulid` is made when the attempt starts (its time becomes the event's
 * created_at, so a replay of the same attempt is recognised); `book`/`units` are what the website is
 * charged, `holdUlid` the part's hold (ai_usage_holds) the charge is taken from and lets go; `limit` is the subscription's quota of that
 * book; `period` the quota month (Y-m-01). `inputTokens` counts ALL the input tokens of the attempt's
 * calls; `cacheReadTokens` and `cacheWriteTokens` are the part of them read from and written to the
 * prompt cache (never to be added to `inputTokens` again), priced on their own in `costMicroUsd`.
 */
final readonly class AiAttempt
{
    public function __construct(
        public string $ulid,
        public string $requestUlid,
        public int $attempt,
        public string $task,
        public int $channelId,
        public ?int $keyId,
        public string $status,
        public string $period,
        public int $costMicroUsd = 0,
        public ?string $book = null,
        public int $units = 0,
        public ?string $holdUlid = null,
        public ?int $limit = null,
        public ?int $part = null,
        public ?string $errorCode = null,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $images = 0,
        public int $searchCalls = 0,
        public ?int $latencyMs = null,
        public ?int $userId = null,
    ) {}
}
