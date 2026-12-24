<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiEvalRun;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use App\Modules\Admin\Models\Ai\AiUsageDaily;
use App\Modules\Admin\Models\Ai\AiUsageMonthly;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the «Điều phối AI» screen reads: the AI catalog (providers, channels, dated prices, routes, eval
 * scores) and the month's cost. Platform tables, so the caller has asked AiConsoleAccess first. A key is
 * never read, only counted.
 *
 * The month is the calendar month AI is metered by (AiQuotaBook::TIMEZONE). Its total is the exact sum
 * of the customers' months. The split comes from the daily rollup, whose days are UTC days, so the
 * month's first hours stand in the month before.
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

    public function __construct(private BoundedRead $bounded) {}

    public function catalog(bool $withEvals = false): AiConsoleCatalog
    {
        return $this->bounded->run(function () use ($withEvals): AiConsoleCatalog {
            $now = now();
            $price = ['channel_id', 'input_micro_usd_per_mtok', 'output_micro_usd_per_mtok', 'image_micro_usd', 'search_micro_usd', 'effective_from'];
            $channels = AiModelChannel::query()->with('model:id,display_name,lab,capabilities,quality_tier,status')
                ->where('status', '<>', 'retired')->orderBy('id')->get(['id', 'model_id', 'provider_id', 'model_ref', 'status']);

            return new AiConsoleCatalog(
                AiProvider::query()->where('status', '<>', 'retired')->orderBy('id')
                    ->get(['id', 'name', 'vendor', 'driver', 'status', 'no_training', 'dpa_signed_at', 'daily_budget_micro_usd']),
                $channels,
                AiModelPrice::query()->selectRaw('DISTINCT ON (channel_id) '.implode(', ', $price))
                    ->where('effective_from', '<=', $now)->orderBy('channel_id')->orderByDesc('effective_from')->get()->keyBy('channel_id'),
                AiModelPrice::query()->selectRaw('DISTINCT ON (channel_id) '.implode(', ', $price))
                    ->where('effective_from', '>', $now)->orderBy('channel_id')->orderBy('effective_from')->get()->keyBy('channel_id'),
                AiTaskRoute::query()->whereNull('plan_id')->orderBy('task')->orderBy('position')->get(['task', 'position', 'model_id']),
                $this->activeKeys(),
                $withEvals
                    ? AiEvalRun::query()->selectRaw('DISTINCT ON (channel_id, task) channel_id, task, score_bp, cost_micro_usd, latency_p50_ms')
                        ->orderBy('channel_id')->orderBy('task')->orderByDesc('created_at')->orderByDesc('id')->get()
                    : new Collection,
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
     * The month's cost split by provider or by job, dearest first, nothing that cost nothing.
     *
     * @return list<array{key: string, micro: int}> key: a provider's name, or a key of JOBS
     */
    public function monthSplit(string $by): array
    {
        $month = $this->month();
        /** @var array<string, int> $sums */
        $sums = $this->bounded->run(function () use ($by, $month): array {
            $rows = AiUsageDaily::query()->toBase()
                ->whereBetween('day', [$month->toDateString(), $month->endOfMonth()->toDateString()]);
            $rows = $by === self::BY_JOB
                ? $rows->groupBy('task')->selectRaw('task AS name, sum(cost_micro_usd) AS micro')
                : $rows->join('ai_model_channels as c', 'c.id', '=', 'ai_usage_daily.channel_id')
                    ->join('ai_providers as p', 'p.id', '=', 'c.provider_id')
                    ->groupBy('p.id', 'p.name')->selectRaw('p.name AS name, sum(cost_micro_usd) AS micro');
            $sums = [];
            foreach ($rows->get() as $row) {
                $name = Cast::string($row->name);
                $key = $by === self::BY_JOB ? self::jobOf($name) : $name;
                $sums[$key] = ($sums[$key] ?? 0) + Cast::int($row->micro);
            }

            return $sums;
        });
        arsort($sums);
        $split = [];
        foreach ($sums as $key => $micro) {
            if ($micro > 0) {
                $split[] = ['key' => (string) $key, 'micro' => $micro];
            }
        }

        return $split;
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

    private static function jobOf(string $task): string
    {
        foreach (self::JOBS as $job => $tasks) {
            if (in_array($task, $tasks, true)) {
                return $job;
            }
        }

        return $task;
    }

    /** @return array<int, int> provider id → keys in use */
    private function activeKeys(): array
    {
        $counts = [];
        foreach (DB::table('ai_provider_keys')->where('status', 'active')->groupBy('provider_id')->selectRaw('provider_id, count(id) AS n')->get() as $row) {
            $counts[Cast::int($row->provider_id)] = Cast::int($row->n);
        }

        return $counts;
    }
}
