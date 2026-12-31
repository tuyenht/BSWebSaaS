<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Events\AiDailyCeilingReached;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What each AI provider has cost today, and how that stands to its daily ceiling
 * (`ai_providers.daily_budget_micro_usd`; null: none).
 *
 * The cost is the ledger's own (`ai_usage_daily`), of the UTC day, over every channel of the provider: a retired
 * one's was real too. A cost on the shared connection (AiQuotaBook::ENV_CHANNEL) counts when it names the stored key
 * that paid, as long as that key is kept: deleting it takes that cost out of the day. One that names none counts
 * toward no ceiling: a call with the server configuration's key counts only while its driver has one provider entered,
 * without an address of its own, and exactly one channel for the job's model there (StoredModelPrices::channel()).
 * A call is in the sum once it is settled, so one that still runs is not.
 *
 * The operator is told near a ceiling and at it, once each per provider, UTC day and ceiling (AiDailyCeilingReached):
 * by the cost that got there (tell()), or by the first call or page that finds the provider stopped (stopped()), as
 * when the ceiling was entered below what the day has cost already. A ceiling of 0 is never told: it is no limit
 * that was come near, a person turned the provider's calls off.
 *
 * Holds no state.
 */
final readonly class AiProviderSpend
{
    /** A call waits no longer than this for the sum; shorter than PostgreSQL's deadlock_timeout (1 s). */
    private const int READ_MILLISECONDS = 500;

    /** Longer than the day a mark is for. */
    private const int TOLD_SECONDS = 172_800;

    /** The provider id of a row of `ai_usage_daily` after withProvider(); null: not known. */
    public const string PROVIDER = 'coalesce(c.provider_id, k.provider_id)';

    public function __construct(private BoundedRead $bounded) {}

    /** The day of the ledger that runs now. Whoever tells of a cost reads the day once, for the sum and the notice. */
    public static function day(): string
    {
        return now('UTC')->toDateString();
    }

    /**
     * Read under a time limit, in a transaction or savepoint of its own: one that fails leaves the caller's usable.
     *
     * @param  list<int>  $providers
     * @param  string  $day  day()
     * @return array<int, int> provider id → micro-USD; one that cost nothing is left out
     */
    public function on(string $day, array $providers): array
    {
        return $providers === [] ? [] : $this->read(static function () use ($day, $providers): array {
            $spent = [];
            $rows = self::withProvider(DB::table('ai_usage_daily')->where('day', $day))
                ->whereIn(DB::raw(self::PROVIDER), $providers)
                ->groupByRaw(self::PROVIDER)->selectRaw(self::PROVIDER.' as provider_id, sum(cost_micro_usd) as spent')->get();
            foreach ($rows as $row) {
                $spent[Cast::int($row->provider_id)] = Cast::int($row->spent);
            }

            return $spent;
        });
    }

    /**
     * Joins to rows of `ai_usage_daily` what PROVIDER needs: the provider of the row's channel or, on the shared
     * connection, of the stored key that paid. No row is dropped nor comes twice.
     */
    public static function withProvider(Builder $daily): Builder
    {
        return $daily->leftJoin('ai_model_channels as c', 'c.id', '=', 'ai_usage_daily.channel_id')
            ->leftJoin('ai_provider_keys as k', static fn (JoinClause $join): JoinClause => $join
                ->on('k.id', '=', 'ai_usage_daily.key_id')->where('ai_usage_daily.channel_id', AiQuotaBook::ENV_CHANNEL));
    }

    /** A ceiling of 0 is reached before anything is spent. */
    public static function reached(int $spent, int $ceiling): bool
    {
        return $spent >= $ceiling;
    }

    /** 80% of the ceiling or more, the ceiling itself included. */
    public static function near(int $spent, int $ceiling): bool
    {
        return $spent >= $ceiling - intdiv($ceiling, 5);
    }

    /**
     * Whoever writes a cost to the ledger calls this with it: once it is committed, tell() looks whether the operator
     * is to be told. While no provider asked for a key in this request or job has a ceiling, nothing is asked.
     *
     * @param  int|null  $channel  the channel it is recorded on; null: the shared connection
     * @param  int|null  $key  the stored key that paid; null: the server configuration's, or more than one
     */
    public static function recorded(?int $channel, ?int $key, int $microUsd): void
    {
        if ($microUsd > 0 && ($channel !== null || $key !== null) && app(StoredAiKeys::class)->capped()) {
            DB::afterCommit(static fn () => app(self::class)->tell($channel, $key));
        }
    }

    /**
     * A cost was committed on $channel, or on the shared connection with $key: tells that its provider came near its
     * ceiling or reached it. Never throws: the attempt is recorded already.
     */
    public function tell(?int $channel, ?int $key): void
    {
        try {
            $provider = $this->read(static fn (): ?object => DB::table('ai_providers')->whereNotNull('daily_budget_micro_usd')
                ->where('id', static fn (Builder $of): Builder => $channel !== null
                    ? $of->select('provider_id')->from('ai_model_channels')->where('id', $channel)
                    : $of->select('provider_id')->from('ai_provider_keys')->where('id', $key))
                ->first(['id', 'name', 'daily_budget_micro_usd as ceiling']));
            if ($provider !== null) {
                $id = Cast::int($provider->id);
                $day = self::day();
                $this->notice($day, $id, Cast::string($provider->name), $this->on($day, [$id])[$id] ?? 0, Cast::int($provider->ceiling));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A call or a page found these providers stopped by their ceiling: tells it after the commit, unless it was told.
     * No settle may follow that could: none has a cost while they are stopped.
     *
     * @param  string  $day  the day of the costs, which the commit may come after
     * @param  list<array{id: int, name: string, spent: int, ceiling: int}>  $providers
     */
    public function stopped(string $day, array $providers): void
    {
        if ($providers === []) {
            return;
        }
        DB::afterCommit(function () use ($day, $providers): void {
            try {
                foreach ($providers as $provider) {
                    $this->notice($day, ...$provider);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function notice(string $day, int $id, string $name, int $spent, int $ceiling): void
    {
        $reached = self::reached($spent, $ceiling);
        if ($ceiling === 0 || (! $reached && ! self::near($spent, $ceiling))) {
            return;
        }
        $mark = static fn (string $threshold): string => "ai-ceiling-told:{$id}:{$day}:{$ceiling}:{$threshold}";
        $first = static fn (string $threshold): bool => Cache::add($mark($threshold), 1, self::TOLD_SECONDS);
        // a jump past both is told as the second alone
        $near = $first('near');
        $now = $reached ? 'reached' : 'near';
        if ($reached ? $first('reached') : $near) {
            try {
                event(new AiDailyCeilingReached($now, $name, $day, $spent, $ceiling));
            } catch (Throwable $e) {
                // nobody was told: the next call or page that finds it tries again
                Cache::forget($mark($now));

                throw $e;
            }
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function read(Closure $read): mixed
    {
        return DB::transactionLevel() > 0 ? $this->bounded->within($read, self::READ_MILLISECONDS) : $this->bounded->run($read, self::READ_MILLISECONDS);
    }
}
