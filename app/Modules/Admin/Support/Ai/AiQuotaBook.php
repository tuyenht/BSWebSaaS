<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiHold;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Shared\Contracts\AiUsageBook on the database ledger (AiUsageLedger): the AI quota of the current
 * website's subscription, pooled across its websites (owner decision 1, issue #1260), month by
 * calendar month in Asia/Ho_Chi_Minh (owner decision 9; the month is stored as its first day, every
 * time column in UTC).
 *
 * The provider and model of a call come from the server configuration (config/bs-ai.php). Its attempt is
 * recorded on the console's channel of that model and provider and with the stored key it used, as
 * AiGateway::settle() names them; on ENV_CHANNEL when the channel is not known for certain, and with no key
 * for the server configuration's; with the tokens of every provider call (the prompt cache's read and written
 * ones apart) and their cost at the model's list prices (StoredModelPrices, through
 * Shared\Ai\AiGateway::costMicroUsd).
 *
 * A charge is settled against the larger of the allowance the hold was taken with and the allowance
 * as it is when the part ends (read again from Entitlement, as AiWordQuota::state() reads it): a hold
 * can live for minutes, and an allowance raised meanwhile must pay the part before any credit lot does,
 * while a part started inside the allowance is charged in full even if the allowance dropped or the
 * website went to the trash meanwhile (as before credit lots).
 * A cost recorded on the channel of a provider with a daily ceiling may bring it near or to it: the operator is told
 * (AiProviderSpend::tell) after the commit. While no ceiling is entered nothing is asked for it.
 * Holds no state.
 */
final readonly class AiQuotaBook implements AiUsageBook
{
    /** The quota month's time zone (owner decision 9): the month starts at 00:00 on the 1st here. */
    public const string TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** The channel id of a call whose ai_model_channels row is not known for certain. */
    public const int ENV_CHANNEL = 0;

    /** The Entitlement feature that is each book's monthly allowance. */
    public const array LIMIT_FEATURES = ['words' => AiWordQuota::FEATURE, 'images' => 'ai.images_monthly'];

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

    public function refusedByExpiry(AiHold $hold): bool
    {
        return $this->ledger->refusedByExpiry($hold->period, $hold->book(), $hold->units, $hold->limit, $hold->seconds);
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
        ?int $channelId = null,
        ?int $keyId = null,
    ): ?int {
        $user = $hold->userId ?? Auth::id();
        try {
            $used = $this->ledger->settle(new AiAttempt(
                ulid: Str::upper($attemptUlid),
                requestUlid: Str::upper($hold->ulid),
                attempt: 1,
                task: $hold->task->recordedAs(),
                channelId: $channelId ?? self::ENV_CHANNEL,
                keyId: $keyId,
                status: $status,
                period: $hold->period,
                costMicroUsd: $costMicroUsd,
                book: $hold->book(),
                units: $units,
                holdUlid: $hold->units > 0 ? $hold->ulid : null,
                limit: $units > 0 ? max($hold->limit, $this->limit($hold->book()) ?? 0) : $hold->limit,
                errorCode: $errorCode,
                inputTokens: $inputTokens,
                outputTokens: $outputTokens,
                cacheReadTokens: $cacheReadTokens,
                cacheWriteTokens: $cacheWriteTokens,
                latencyMs: $latencyMs,
                userId: is_int($user) ? $user : null,
            ))->used;
            if ($costMicroUsd > 0 && $channelId !== null && app(StoredAiKeys::class)->capped()) {
                DB::afterCommit(static fn () => app(AiProviderSpend::class)->tell($channelId));
            }

            return $used;
        } catch (AiUsageRefused $e) {
            if ($e->reason === 'expired' || $e->reason === 'quota') {
                return null;
            }

            throw $e;
        }
    }

    /**
     * The customer's monthly allowance of $book now (the current website's pool, never below 0), read
     * in SQL as AiWordQuota::state() reads it, so no value cached earlier in the request is used; null
     * when there is no pool to read (the website went to the trash), never the registry default.
     */
    private function limit(string $book): ?int
    {
        $feature = self::LIMIT_FEATURES[$book] ?? throw new LogicException("No AI allowance for the book {$book}.");
        $entitlement = app(Entitlement::class);
        [$sql, $bindings] = $entitlement->featureValueExpression($feature);
        $lim = ((array) DB::selectOne("SELECT ({$sql}) AS lim", $bindings))['lim'] ?? null;
        if ($lim === null) {
            return null;
        }

        return max(0, Cast::int($entitlement->valueFrom($lim, $feature)));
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
