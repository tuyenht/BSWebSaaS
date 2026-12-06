<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Support\Cast;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The subscription's AI ledger (ai_usage_monthly, pooled across the customer's websites) and the
 * website's AI log (ai_usage_events), written only through the database functions of migration
 * 2108_01_01_000100. Each takes the website from the tenant context (never a parameter) and refuses
 * without one, so it must run inside Tenancy::enter. Each call runs in its own savepoint: a refusal
 * rolls back only that call, and the request's transaction goes on.
 *
 *  - hold(): holds units of a book before a call, only while used + held + units ≤ limit; the units
 *    left, or null when they do not fit (nothing held).
 *  - release(): gives held units back (a part that never ran); the units still held.
 *  - settle(): records one attempt — its event, its cost, its units (releasing its hold) and the day's
 *    rollup — all or nothing; a replay of the same attempt changes nothing (`duplicate`).
 *
 * Holds no state.
 */
final readonly class AiUsageLedger
{
    public const array BOOKS = ['words', 'images'];

    public function hold(string $period, string $book, int $units, int $limit): ?int
    {
        $left = $this->run(fn (): mixed => DB::scalar('select public.ai_usage_hold(?::date, ?, ?, ?)', [$period, $book, $units, $limit]));

        return $left === null ? null : Cast::int($left);
    }

    public function release(string $period, string $book, int $units): int
    {
        return Cast::int($this->run(fn (): mixed => DB::scalar('select public.ai_usage_release(?::date, ?, ?)', [$period, $book, $units])));
    }

    public function settle(AiAttempt $a): AiSettlement
    {
        $row = $this->run(fn (): mixed => DB::selectOne(
            'select outcome, used, held from public.ai_usage_settle('
            .'p_ulid => ?, p_request_ulid => ?, p_attempt => ?::smallint, p_part => ?::smallint, p_task => ?, '
            .'p_channel_id => ?::bigint, p_key_id => ?::bigint, p_status => ?, p_error_code => ?, '
            .'p_input_tokens => ?::integer, p_output_tokens => ?::integer, p_cache_read_tokens => ?::integer, '
            .'p_cache_write_tokens => ?::integer, p_images => ?::smallint, p_search_calls => ?::smallint, '
            .'p_cost_micro_usd => ?::bigint, p_book => ?, p_units => ?::integer, p_release_held => ?::integer, '
            .'p_limit => ?::bigint, p_period => ?::date, p_latency_ms => ?::integer, p_user_id => ?::bigint)',
            [
                $a->ulid, $a->requestUlid, $a->attempt, $a->part, $a->task,
                $a->channelId, $a->keyId, $a->status, $a->errorCode,
                $a->inputTokens, $a->outputTokens, $a->cacheReadTokens,
                $a->cacheWriteTokens, $a->images, $a->searchCalls,
                $a->costMicroUsd, $a->book, $a->units, $a->releaseHeld,
                $a->limit, $a->period, $a->latencyMs, $a->userId,
            ],
        ));
        $row = (array) $row;

        return new AiSettlement(Cast::string($row['outcome'] ?? null), Cast::int($row['used'] ?? null), Cast::int($row['held'] ?? null));
    }

    private function run(callable $write): mixed
    {
        try {
            return DB::transaction(fn (): mixed => $write());
        } catch (QueryException $e) {
            $state = Cast::string($e->errorInfo[0] ?? null);
            [$reason, $message] = match ($state) {
                'AIQTA' => ['quota', 'The AI units would pass the subscription\'s monthly limit.'],
                'AIHLD' => ['held', 'More AI units released than were held.'],
                'AINOS' => ['context', 'AI usage is recorded only inside a website context.'],
                '22023', '23514' => ['input', "The AI usage values were refused ({$state})."],
                default => [null, null],
            };
            if ($reason === null) {
                throw $e;
            }

            throw new AiUsageRefused($reason, $message);
        }
    }
}
