<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiHold;
use App\Modules\Shared\Contracts\AiUsageBook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared\Contracts\AiUsageBook on the database ledger (AiUsageLedger): the AI quota of the current
 * website's subscription, pooled across its websites (owner decision 1, issue #1260), month by
 * calendar month in Asia/Ho_Chi_Minh (owner decision 9; the month is stored as its first day, every
 * time column in UTC).
 *
 * P0's provider and model still come from `.env` (config/bs-ai.php): no catalog channel or key row
 * stands behind the call yet, so its attempts are recorded on channel ENV_CHANNEL with no key, with
 * the tokens of every provider call (the prompt cache's read and written ones apart) and their cost at
 * the model's list prices (config bs-ai.prices, Shared\Ai\AiGateway::costMicroUsd). The console's channels replace it when routing moves to the
 * tables. Holds no state.
 */
final readonly class AiQuotaBook implements AiUsageBook
{
    /** The quota month's time zone (owner decision 9): the month starts at 00:00 on the 1st here. */
    public const string TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** The channel id of a call through the `.env` provider (no ai_model_channels row). */
    public const int ENV_CHANNEL = 0;

    public function __construct(private AiUsageLedger $ledger) {}

    public function period(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfMonth()->toDateString();
    }

    public function pool(string $book, string $period): array
    {
        return $this->ledger->pool($period, $book);
    }

    public function hold(AiHold $hold): ?int
    {
        return $this->ledger->hold($hold->ulid, $hold->period, $hold->book(), $hold->units, $hold->limit, $hold->seconds);
    }

    public function settle(
        AiHold $hold,
        string $attemptUlid,
        string $status,
        int $units,
        ?string $errorCode = null,
        ?int $latencyMs = null,
        int $inputTokens = 0,
        int $outputTokens = 0,
        int $costMicroUsd = 0,
        int $cacheReadTokens = 0,
        int $cacheWriteTokens = 0,
    ): ?int {
        $user = Auth::id();
        try {
            return $this->ledger->settle(new AiAttempt(
                ulid: Str::upper($attemptUlid),
                requestUlid: Str::upper($hold->ulid),
                attempt: 1,
                task: $hold->task->value,
                channelId: self::ENV_CHANNEL,
                keyId: null,
                status: $status,
                period: $hold->period,
                costMicroUsd: $costMicroUsd,
                book: $hold->book(),
                units: $units,
                holdUlid: $hold->ulid,
                limit: $hold->limit,
                errorCode: $errorCode,
                inputTokens: $inputTokens,
                outputTokens: $outputTokens,
                cacheReadTokens: $cacheReadTokens,
                cacheWriteTokens: $cacheWriteTokens,
                latencyMs: $latencyMs,
                userId: is_int($user) ? $user : null,
            ))->used;
        } catch (AiUsageRefused $e) {
            if ($e->reason === 'expired' || $e->reason === 'quota') {
                return null;
            }

            throw $e;
        }
    }

    public function release(AiHold $hold): void
    {
        try {
            $this->ledger->release($hold->ulid, $hold->siteId);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
