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
 * that paid, as long as that key is kept. One that names none, a call with the server configuration's key that no
 * single provider can be told for (StoredModelPrices::channel()), counts toward no ceiling: a provider of several of
 * one driver, or with an address of its own, has a ceiling that holds only for calls made with its stored keys.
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

    public function __construct(private BoundedRead $bounded) {}

    /**
     * Read under a time limit, in a transaction or savepoint of its own: one that fails leaves the caller's usable.
     *
     * @param  list<int>  $providers
     * @return array<int, int> provider id → micro-USD; one that cost nothing is left out
     */
    public function today(array $providers): array
    {
        return $providers === [] ? [] : $this->read(static function () use ($providers): array {
            $spent = [];
            $rows = DB::table('ai_usage_daily as d')->leftJoin('ai_model_channels as c', 'c.id', '=', 'd.channel_id')
                ->leftJoin('ai_provider_keys as k', static fn (JoinClause $join): JoinClause => $join->on('k.id', '=', 'd.key_id')->where('d.channel_id', AiQuotaBook::ENV_CHANNEL))
                ->where('d.day', now('UTC')->toDateString())->whereIn(DB::raw('coalesce(c.provider_id, k.provider_id)'), $providers)
                ->groupByRaw('coalesce(c.provider_id, k.provider_id)')->selectRaw('coalesce(c.provider_id, k.provider_id) as provider_id, sum(d.cost_micro_usd) as spent')->get();
            foreach ($rows as $row) {
                $spent[Cast::int($row->provider_id)] = Cast::int($row->spent);
            }

            return $spent;
        });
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
                $this->notice($id, Cast::string($provider->name), $this->today([$id])[$id] ?? 0, Cast::int($provider->ceiling));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A call or a page found these providers stopped by their ceiling: tells it after the commit, unless it was told.
     * No settle may follow that could: none has a cost while they are stopped.
     *
     * @param  list<array{id: int, name: string, spent: int, ceiling: int}>  $providers
     */
    public function stopped(array $providers): void
    {
        if ($providers === []) {
            return;
        }
        DB::afterCommit(function () use ($providers): void {
            try {
                foreach ($providers as $provider) {
                    $this->notice(...$provider);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function notice(int $id, string $name, int $spent, int $ceiling): void
    {
        $reached = self::reached($spent, $ceiling);
        if ($ceiling === 0 || (! $reached && ! self::near($spent, $ceiling))) {
            return;
        }
        $day = now('UTC')->toDateString();
        $first = static fn (string $threshold): bool => Cache::add("ai-ceiling-told:{$id}:{$day}:{$ceiling}:{$threshold}", 1, self::TOLD_SECONDS);
        // a jump past both is told as the second alone
        $near = $first('near');
        if ($reached ? $first('reached') : $near) {
            event(new AiDailyCeilingReached($reached ? 'reached' : 'near', $name, $day, $spent, $ceiling));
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
