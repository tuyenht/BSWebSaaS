<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Events\AiDailyCeilingReached;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What each AI provider has cost today, and how that stands to its daily ceiling
 * (`ai_providers.daily_budget_micro_usd`; null: none).
 *
 * The cost is the ledger's own (`ai_usage_daily`), of the UTC day, over every channel of the provider: a retired
 * one's was real too. What was recorded on the shared connection (AiQuotaBook::ENV_CHANNEL) belongs to no provider
 * and counts toward no ceiling. A call is in the sum once it is settled, so one that still runs is not.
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
            $rows = DB::table('ai_model_channels as c')->join('ai_usage_daily as d', 'd.channel_id', '=', 'c.id')
                ->where('d.day', now('UTC')->toDateString())->whereIn('c.provider_id', $providers)
                ->groupBy('c.provider_id')->selectRaw('c.provider_id, sum(d.cost_micro_usd) as spent')->get();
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
     */
    public static function recorded(?int $channel, int $microUsd): void
    {
        if ($microUsd > 0 && $channel !== null && app(StoredAiKeys::class)->capped()) {
            DB::afterCommit(static fn () => app(self::class)->tell($channel));
        }
    }

    /**
     * A cost on $channel was committed: tells, once each per provider, UTC day and ceiling, that its provider came near
     * its ceiling or reached it (AiDailyCeilingReached): a ceiling raised on the same day stops the AI again when it is
     * reached. Never throws: the attempt is recorded already.
     */
    public function tell(int $channel): void
    {
        try {
            $provider = $this->read(static fn (): ?object => DB::table('ai_model_channels as c')->join('ai_providers as p', 'p.id', '=', 'c.provider_id')
                ->where('c.id', $channel)->whereNotNull('p.daily_budget_micro_usd')->first(['p.id', 'p.name', 'p.daily_budget_micro_usd as ceiling']));
            if ($provider === null) {
                return;
            }
            $id = Cast::int($provider->id);
            $ceiling = Cast::int($provider->ceiling);
            $day = now('UTC')->toDateString();
            $spent = $this->today([$id])[$id] ?? 0;
            $reached = self::reached($spent, $ceiling);
            if (! $reached && ! self::near($spent, $ceiling)) {
                return;
            }
            $first = static fn (string $threshold): bool => Cache::add("ai-ceiling-told:{$id}:{$day}:{$ceiling}:{$threshold}", 1, self::TOLD_SECONDS);
            // a jump past both is told as the second alone
            $near = $first('near');
            if ($reached ? $first('reached') : $near) {
                event(new AiDailyCeilingReached($reached ? 'reached' : 'near', Cast::string($provider->name), $day, $spent, $ceiling));
            }
        } catch (Throwable $e) {
            report($e);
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
