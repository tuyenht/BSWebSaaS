<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiEvalRun;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use App\Modules\Admin\Models\Ai\AiUsageDaily;
use App\Modules\Admin\Models\Ai\AiUsageMonthly;
use App\Modules\Admin\Support\Ai\AiProviderSpend;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the «Điều phối AI» screen reads: the AI catalog (providers, channels, dated prices, routes, eval
 * scores) and the month's cost. Platform tables, so the caller has asked AiConsoleAccess first. A key is
 * never read, only counted.
 *
 * The month is the calendar month AI is metered by (AiQuotaBook::TIMEZONE). Its total is the exact sum
 * of the customers' months. The split comes from the daily rollup, whose days are UTC days, so the
 * month's first hours stand in the month before: what the split cannot place gets a line of its own.
 */
final readonly class AiConsoleData
{
    /**
     * The screen's jobs → the stored tasks each one covers. Short texts share one card.
     *
     * @var array<string, non-empty-list<string>>
     */
    public const array JOBS = [
        'translate' => ['translate'],
        'seo' => ['seo_pair'],
        'label' => ['label', 'rewrite', 'email_template'],
        'post' => ['write_post'],
        'research' => ['research'],
        'image' => ['image_generate'],
    ];

    public const string BY_PROVIDER = 'provider';

    public const string BY_JOB = 'job';

    /** A line of the split: a provider or a job by its name. */
    public const string NAMED = 'named';

    /** The calls recorded without a channel or a stored key still kept: whose they were is not known for certain. */
    public const string SHARED = 'shared';

    /** What the month's total holds beyond the lines above it. */
    public const string REST = 'rest';

    public function __construct(private BoundedRead $bounded, private AiProviderSpend $spend) {}

    /** @param  bool  $forRoutes  read the routes' model names and eval scores too */
    public function catalog(bool $forRoutes = false): AiConsoleCatalog
    {
        return $this->bounded->run(function () use ($forRoutes): AiConsoleCatalog {
            $now = now();
            [$keys, $callable] = $this->keysInUse();
            $price = ['channel_id', ...array_values(AiPriceEditor::COLUMNS), 'effective_from'];
            $channels = AiModelChannel::query()->with('model:id,display_name,lab,capabilities,quality_tier,status')
                ->where('status', '<>', 'retired')->orderBy('id')->get(['id', 'ulid', 'model_id', 'provider_id', 'model_ref', 'status']);

            return new AiConsoleCatalog(
                AiProvider::query()->where('status', '<>', 'retired')->orderBy('id')
                    ->get(['id', 'ulid', 'name', 'vendor', 'driver', 'status', 'no_training', 'dpa_signed_at', 'daily_budget_micro_usd']),
                $channels,
                AiModelPrice::query()->selectRaw('DISTINCT ON (channel_id) '.implode(', ', $price))
                    ->where('effective_from', '<=', $now)->orderBy('channel_id')->orderByDesc('effective_from')->get()->keyBy('channel_id'),
                AiModelPrice::query()->selectRaw('DISTINCT ON (channel_id) '.implode(', ', $price))
                    ->where('effective_from', '>', $now)
                    // one that is corrected begins too, for a second: what comes is its correction
                    ->whereNotExists(fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('1')->from('ai_model_prices as later')
                        ->whereColumn('later.channel_id', 'ai_model_prices.channel_id')->whereColumn('later.effective_from', '>', 'ai_model_prices.effective_from')
                        ->whereRaw('later.effective_from <= ai_model_prices.effective_from + make_interval(secs => ?)', [AiPriceEditor::CORRECTS_AFTER_SECONDS]))
                    ->orderBy('channel_id')->orderBy('effective_from')->get()->keyBy('channel_id'),
                AiTaskRoute::query()->when($forRoutes, fn (Builder $q): Builder => $q->with('model:id,display_name'))
                    ->whereNull('plan_id')->orderBy('task')->orderBy('position')->get(['task', 'position', 'model_id']),
                $keys,
                $forRoutes
                    ? AiEvalRun::query()->selectRaw('DISTINCT ON (channel_id, task) channel_id, task, score_bp, cost_micro_usd, latency_p50_ms')
                        ->orderBy('channel_id')->orderBy('task')->orderByDesc('created_at')->orderByDesc('id')->get()
                    : new Collection,
                $callable,
            );
        });
    }

    /** What the AI has cost this month, in micro-USD at list prices. */
    public function monthCost(): int
    {
        return $this->bounded->run(fn (): int => Cast::int(AiUsageMonthly::query()
            ->where('period', $this->month()->toDateString())->sum('cost_micro_usd')));
    }

    /**
     * The month's cost split by provider or by job, dearest first, nothing that cost nothing. While the
     * lines come to less than $total (monthCost()), a last REST line holds the difference; when they come
     * to more (a call settled between the two reads), there is none. A NAMED line's key is a provider's
     * name or a key of JOBS.
     *
     * @return list<array{kind: self::NAMED|self::SHARED|self::REST, key: string, micro: int}>
     */
    public function monthSplit(string $by, int $total): array
    {
        $month = $this->month();
        $split = $this->bounded->run(function () use ($by, $month): array {
            $rows = AiUsageDaily::query()->toBase()
                ->whereBetween('day', [$month->toDateString(), $month->endOfMonth()->toDateString()]);

            return $by === self::BY_JOB ? $this->byJob($rows) : $this->byProvider($rows);
        });
        $split = array_values(array_filter($split, fn (array $line): bool => $line['micro'] > 0));
        usort($split, fn (array $a, array $b): int => $b['micro'] <=> $a['micro']);
        $rest = $total - array_sum(array_column($split, 'micro'));
        if ($rest > 0) {
            $split[] = ['kind' => self::REST, 'key' => '', 'micro' => $rest];
        }

        return $split;
    }

    /**
     * What each provider of $catalog has cost this UTC day and how it stands to its daily ceiling: null while it has
     * none or is below 80% of it. One query.
     *
     * @return array<int, array{spent: int, state: 'near'|'reached'|null}> by provider id
     */
    public function today(AiConsoleCatalog $catalog): array
    {
        $spent = $this->spend->on(AiProviderSpend::day(), array_values($catalog->providers->map(static fn (AiProvider $provider): int => $provider->id)->all()));
        $today = [];
        foreach ($catalog->providers as $provider) {
            $cost = $spent[$provider->id] ?? 0;
            $ceiling = $provider->daily_budget_micro_usd;
            $today[$provider->id] = ['spent' => $cost, 'state' => match (true) {
                $ceiling === null => null,
                AiProviderSpend::reached($cost, $ceiling) => 'reached',
                AiProviderSpend::near($cost, $ceiling) => 'near',
                default => null,
            }];
        }

        return $today;
    }

    /** The day of the month it is, where the month is metered. */
    public function dayOfMonth(): int
    {
        return CarbonImmutable::now(AiQuotaBook::TIMEZONE)->day;
    }

    private function month(): CarbonImmutable
    {
        return CarbonImmutable::now(AiQuotaBook::TIMEZONE)->startOfMonth();
    }

    /** @return list<array{kind: self::NAMED, key: string, micro: int}> */
    private function byJob(QueryBuilder $rows): array
    {
        $sums = [];
        foreach ($rows->groupBy('task')->selectRaw('task, sum(cost_micro_usd) AS micro')->get() as $row) {
            $job = self::jobOf(Cast::string($row->task));
            $sums[$job] = ($sums[$job] ?? 0) + Cast::int($row->micro);
        }

        return array_map(fn (string $job, int $micro): array => ['kind' => self::NAMED, 'key' => $job, 'micro' => $micro], array_keys($sums), $sums);
    }

    /**
     * Whose a call is comes from the same place as for the daily ceiling (AiProviderSpend::withProvider()). No call's
     * cost is dropped: one on the shared connection that names no stored key still kept is on the SHARED line, and one
     * whose channel is gone from the catalog is left to the REST line.
     *
     * @return list<array{kind: self::NAMED|self::SHARED, key: string, micro: int}>
     */
    private function byProvider(QueryBuilder $rows): array
    {
        $lines = [];
        $shared = 'p.name IS NULL AND ai_usage_daily.channel_id = '.AiQuotaBook::ENV_CHANNEL;
        AiProviderSpend::withProvider($rows)
            ->leftJoin('ai_providers as p', 'p.id', '=', DB::raw(AiProviderSpend::PROVIDER))
            // a provider has one line, whether its cost names a channel or only its key
            ->groupBy('p.name')->groupByRaw($shared)
            ->selectRaw("p.name AS name, {$shared} AS shared, sum(cost_micro_usd) AS micro");
        foreach ($rows->get() as $row) {
            if ($row->name !== null) {
                $lines[] = ['kind' => self::NAMED, 'key' => Cast::string($row->name), 'micro' => Cast::int($row->micro)];
            } elseif ($row->shared) {
                $lines[] = ['kind' => self::SHARED, 'key' => '', 'micro' => Cast::int($row->micro)];
            }
        }

        return $lines;
    }

    /** The job a stored task belongs to; the task itself when no job covers it. */
    public static function jobOf(string $task): string
    {
        foreach (self::JOBS as $job => $tasks) {
            if (in_array($task, $tasks, true)) {
                return $job;
            }
        }

        return $task;
    }

    /** @return array{array<int, int>, list<int>} provider id → keys in use, and the providers of which a call may use one */
    private function keysInUse(): array
    {
        $counts = $callable = [];
        $rows = DB::table('ai_provider_keys as k')->where('k.status', 'active')
            ->leftJoinSub(StoredAiKeys::usable(AiProviderKey::query()->select('id')), 'u', 'u.id', '=', 'k.id')
            ->groupBy('k.provider_id')->selectRaw('k.provider_id, count(k.id) AS n, count(u.id) AS usable')->get();
        foreach ($rows as $row) {
            $provider = Cast::int($row->provider_id);
            $counts[$provider] = Cast::int($row->n);
            if (Cast::int($row->usable) > 0) {
                $callable[] = $provider;
            }
        }

        return [$counts, $callable];
    }
}
