<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The subscription's AI ledger (ai_usage_monthly, pooled across the customer's websites), the running
 * parts' holds (ai_usage_holds) and the website's AI log (ai_usage_events), written only through the
 * database functions of migrations 2108_01_01_000100 / 000200, and 2204_01_01_000200 for the platform's own
 * calls. Each but that last one takes the website from the tenant context (never a parameter) and refuses
 * without one, so it must run inside Tenancy::enter.
 *
 *  - hold(): holds units of a book for one running part, as one row that expires, only while used +
 *    live holds + units ≤ limit; the units left, or null when they do not fit (nothing held). It
 *    COMMITS AT ONCE on its own connection (CONNECTION, its own transaction and SET LOCAL of the
 *    current website), so every worker sees the hold while the part's AI call runs and the request's
 *    transaction locks nothing for it.
 *  - refusedByExpiry(): whether a hold refused now is refused only for the lots that run out before it ends.
 *  - release(): lets a hold go, on the same connection (committed at once); the units let go.
 *  - pool(): what the subscription used of a book in a month and what its live holds hold.
 *  - settle(): records one attempt — its event, its cost, its units (taken from its hold, which goes)
 *    and the day's rollup — all or nothing, in the CALLER's transaction (its own savepoint: a refusal
 *    rolls back only that call, and the request's transaction goes on); a replay of the same attempt
 *    changes nothing (`duplicate`).
 *  - settlePlatform(): records one attempt of the platform itself, which belongs to no website and counts
 *    against no customer's units; the database refuses it inside a website's context. The one call here
 *    that runs outside Tenancy::enter. The caller has checked the member's right.
 *
 * Holds no state.
 */
final readonly class AiUsageLedger
{
    public const array BOOKS = ['words', 'images'];

    /** The connection holds are committed on (config/database.php): app_user, beside the request's. */
    public const string CONNECTION = 'pgsql_ledger';

    /** How long a hold or a release waits for a lock before it gives up (the caller refuses as busy). */
    private const string LOCK_TIMEOUT = '3s';

    public function hold(string $holdUlid, string $period, string $book, int $units, int $limit, int $seconds): ?int
    {
        $left = $this->apart(static fn (Connection $db): mixed => $db->scalar(
            'select public.ai_usage_hold(?, ?::date, ?, ?::bigint, ?::bigint, ?::integer)',
            [$holdUlid, $period, $book, $units, $limit, $seconds],
        ));

        return $left === null ? null : Cast::int($left);
    }

    /**
     * Whether $units do not fit now only because ai_usage_hold() leaves out the lots that run out within
     * $seconds: with them they fit, without them they do not, not even once every other part lets go of
     * what it holds (then waiting helps, and the refusal says so). All of it comes from ONE statement, so
     * units another part let go since the refusal never pass for expiring ones. For the words of a refusal
     * only: it takes no lock and decides no hold.
     */
    public function refusedByExpiry(string $period, string $book, int $units, int $limit, int $seconds): bool
    {
        // ai_credit_lots has no row-level security: the customer is the current website's, never a parameter
        $row = (array) $this->run(fn (): mixed => DB::selectOne(
            'select p.used, p.held, p.from_lots, p.lots_left, ('
            .'select coalesce(sum(l.units_left), 0) from public.ai_credit_lots l '
            .'where l.tenant_id = (select s.tenant_id from public.sites s where s.id = ?) and l.book = ? and l.units_left > 0 '
            .'and l.expires_at > clock_timestamp() and l.expires_at <= clock_timestamp() + make_interval(secs => ?::integer)) as ending '
            .'from public.ai_usage_pool(?::date, ?) as p',
            [app(CurrentSite::class)->id(), $book, $seconds, $period, $book],
        ));
        $left = max(0, $limit - (Cast::int($row['used'] ?? null) - Cast::int($row['from_lots'] ?? null)))
            + Cast::int($row['lots_left'] ?? null);

        return $units <= $left - Cast::int($row['held'] ?? null) && $units > $left - Cast::int($row['ending'] ?? null);
    }

    /** $siteId: the hold's website when the tenant context is already gone (a release after rollback). */
    public function release(string $holdUlid, ?int $siteId = null): int
    {
        return Cast::int($this->apart(static fn (Connection $db): mixed => $db->scalar('select public.ai_usage_release(?)', [$holdUlid]), $siteId));
    }

    /** @return array{used: int, held: int} */
    public function pool(string $period, string $book): array
    {
        $row = (array) $this->run(fn (): mixed => DB::selectOne('select used, held from public.ai_usage_pool(?::date, ?)', [$period, $book]));

        return ['used' => Cast::int($row['used'] ?? null), 'held' => Cast::int($row['held'] ?? null)];
    }

    public function settle(AiAttempt $a): AiSettlement
    {
        $row = $this->run(fn (): mixed => DB::selectOne(
            'select outcome, used, held from public.ai_usage_settle('
            .'p_ulid => ?, p_request_ulid => ?, p_attempt => ?::smallint, p_part => ?::smallint, p_task => ?, '
            .'p_channel_id => ?::bigint, p_key_id => ?::bigint, p_status => ?, p_error_code => ?, '
            .'p_input_tokens => ?::integer, p_output_tokens => ?::integer, p_cache_read_tokens => ?::integer, '
            .'p_cache_write_tokens => ?::integer, p_images => ?::smallint, p_search_calls => ?::smallint, '
            .'p_cost_micro_usd => ?::bigint, p_book => ?, p_units => ?::integer, p_hold_ulid => ?, '
            .'p_limit => ?::bigint, p_period => ?::date, p_latency_ms => ?::integer, p_user_id => ?::bigint)',
            [
                $a->ulid, $a->requestUlid, $a->attempt, $a->part, $a->task,
                $a->channelId, $a->keyId, $a->status, $a->errorCode,
                $a->inputTokens, $a->outputTokens, $a->cacheReadTokens,
                $a->cacheWriteTokens, $a->images, $a->searchCalls,
                $a->costMicroUsd, $a->book, $a->units, $a->holdUlid,
                $a->limit, $a->period, $a->latencyMs, $a->userId,
            ],
        ));
        $row = (array) $row;

        return new AiSettlement(Cast::string($row['outcome'] ?? null), Cast::int($row['used'] ?? null), Cast::int($row['held'] ?? null));
    }

    /** True when recorded, false when this attempt already was (nothing is added twice). */
    public function settlePlatform(AiAttempt $a): bool
    {
        if ($a->units !== 0 || $a->book !== null || $a->holdUlid !== null) {
            throw new LogicException('An AI call of the platform charges no units.');
        }

        return $this->run(fn (): mixed => DB::scalar(
            'select public.ai_usage_settle_platform('
            .'p_ulid => ?, p_request_ulid => ?, p_attempt => ?::smallint, p_task => ?, p_channel_id => ?::bigint, '
            .'p_key_id => ?::bigint, p_status => ?, p_error_code => ?, p_input_tokens => ?::integer, '
            .'p_output_tokens => ?::integer, p_cache_read_tokens => ?::integer, p_cache_write_tokens => ?::integer, '
            .'p_cost_micro_usd => ?::bigint, p_period => ?::date, p_latency_ms => ?::integer, p_user_id => ?::bigint)',
            [
                $a->ulid, $a->requestUlid, $a->attempt, $a->task, $a->channelId,
                $a->keyId, $a->status, $a->errorCode, $a->inputTokens,
                $a->outputTokens, $a->cacheReadTokens, $a->cacheWriteTokens,
                $a->costMicroUsd, $a->period, $a->latencyMs, $a->userId,
            ],
        )) === 'settled';
    }

    /** In the caller's transaction, in a savepoint of its own. */
    private function run(callable $write): mixed
    {
        try {
            return DB::transaction(fn (): mixed => $write());
        } catch (QueryException $e) {
            throw self::refusal($e);
        }
    }

    /**
     * In a transaction of its own on CONNECTION, committed when $write returns, inside the current
     * website's context (SET LOCAL, as Tenancy::enter does). Never nested in another transaction of
     * that connection: the hold must be visible to every worker before the AI call starts.
     *
     * $siteId names the website when the current tenant context is gone (only a release of that
     * website's own hold uses it); it must match the context when there is one.
     *
     * @param  callable(Connection): mixed  $write
     */
    private function apart(callable $write, ?int $siteId = null): mixed
    {
        $current = app(CurrentSite::class);
        if ($current->hasId()) {
            if ($siteId !== null && $siteId !== $current->id()) {
                throw new LogicException('An AI hold is let go only inside its own website\'s context.');
            }
            $siteId = $current->id();
        }
        if ($siteId === null) {
            throw new AiUsageRefused('context', 'AI usage is recorded only inside a website context.');
        }
        $db = DB::connection(self::CONNECTION);
        if ($db->transactionLevel() > 0) {
            throw new LogicException('An AI hold commits on its own: its connection is already in a transaction.');
        }
        try {
            return $db->transaction(static function () use ($db, $siteId, $write): mixed {
                $db->statement("set local lock_timeout = '".self::LOCK_TIMEOUT."'");
                $db->select('select set_config(?, ?, true)', ['app.current_site_id', (string) $siteId]);

                return $write($db);
            });
        } catch (QueryException $e) {
            throw self::refusal($e);
        }
    }

    /** The ledger's refusal, or $e itself when it is not one. */
    private static function refusal(QueryException $e): QueryException|AiUsageRefused
    {
        $state = Cast::string($e->errorInfo[0] ?? null);
        $refusal = match ($state) {
            'AIQTA' => ['quota', 'The AI units would pass the subscription\'s monthly limit.'],
            'AIHLD' => ['held', 'More AI units released than were held.'],
            'AIEXP' => ['expired', 'The AI hold ran out before its units were charged.'],
            'AINOS' => ['context', 'AI usage is recorded only inside a website context.'],
            'AIPLT' => ['context', 'AI usage of the platform is never recorded inside a website context.'],
            '22023', '23514' => ['input', "The AI usage values were refused ({$state})."],
            default => null,
        };

        return $refusal === null ? $e : new AiUsageRefused($refusal[0], $refusal[1]);
    }
}
