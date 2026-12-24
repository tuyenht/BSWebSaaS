<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiEvalRun;
use App\Modules\Admin\Models\Ai\AiModel;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use Illuminate\Support\Collection;

/**
 * The AI catalog of one read, and what follows from it: which routes can run, what needs attention.
 * A model can run when it, one of its channels and that channel's provider are all active.
 */
final readonly class AiConsoleCatalog
{
    /**
     * @param  Collection<int, AiProvider>  $providers
     * @param  Collection<int, AiModelChannel>  $channels  each with its model
     * @param  Collection<int|string, AiModelPrice>  $prices  in force now, by channel id
     * @param  Collection<int|string, AiModelPrice>  $next  the nearest dated one to come, by channel id
     * @param  Collection<int, AiTaskRoute>  $routes  the platform's default routes, in order
     * @param  array<int, int>  $keys  provider id → keys in use
     * @param  Collection<int, AiEvalRun>  $evals  the newest of each channel and task
     */
    public function __construct(
        public Collection $providers,
        public Collection $channels,
        public Collection $prices,
        public Collection $next,
        public Collection $routes,
        public array $keys,
        public Collection $evals,
    ) {}

    /** @return Collection<int, AiModelChannel> */
    public function channelsOf(AiProvider $provider): Collection
    {
        return $this->channels->where('provider_id', $provider->id)->filter(fn (AiModelChannel $c): bool => $c->model !== null && $c->model->status !== 'retired')->values();
    }

    /** @return list<string> what the provider's models can do, in AiModel::CAPABILITIES order */
    public function capabilitiesOf(AiProvider $provider): array
    {
        $held = [];
        foreach ($this->channelsOf($provider) as $channel) {
            array_push($held, ...($channel->model?->capabilities() ?? []));
        }

        return array_values(array_intersect(AiModel::CAPABILITIES, $held));
    }

    /**
     * The route of a job as its card shows it (a job of several tasks shows its first task's).
     *
     * @return list<array{model: string, provider: string, runs: bool, eval: AiEvalRun|null}>
     */
    public function route(string $job): array
    {
        $task = AiConsoleData::JOBS[$job][0];
        $steps = [];
        foreach ($this->routes->where('task', $task) as $step) {
            $all = $this->channels->where('model_id', $step->model_id);
            $running = $all->filter(fn (AiModelChannel $c): bool => $this->runs($c));
            $channel = $running->first() ?? $all->first();
            $steps[] = [
                'model' => $channel?->model->display_name ?? '—',
                'provider' => $channel === null ? '—' : ($this->providers->firstWhere('id', $channel->provider_id)->name ?? '—'),
                'runs' => $running->isNotEmpty(),
                'eval' => $channel === null ? null : $this->evals->first(fn (AiEvalRun $e): bool => $e->channel_id === $channel->id && $e->task === $task),
            ];
        }

        return $steps;
    }

    /** How many providers can run a job; of its tasks, the one with the fewest. */
    public function providersRunning(string $job): int
    {
        return min(array_map(function (string $task): int {
            $models = $this->routes->where('task', $task)->pluck('model_id')->all();

            return $this->channels->filter(fn (AiModelChannel $c): bool => in_array($c->model_id, $models, true) && $this->runs($c))
                ->unique('provider_id')->count();
        }, AiConsoleData::JOBS[$job]));
    }

    /** The running providers' daily ceilings together, or null while one of them has none. */
    public function dailyBudget(): ?int
    {
        $running = $this->providers->where('status', 'active');
        if ($running->isEmpty()) {
            return null;
        }
        $sum = 0;
        foreach ($running as $provider) {
            if ($provider->daily_budget_micro_usd === null) {
                return null;
            }
            $sum += $provider->daily_budget_micro_usd;
        }

        return $sum;
    }

    public function dataCommitted(AiProvider $provider): bool
    {
        return $provider->no_training && $provider->dpa_signed_at !== null;
    }

    /** @return list<array{kind: 'data'|'no_route'|'one_provider'|'price', subject: string, channel: int|null}> */
    public function attention(): array
    {
        $items = [];
        foreach ($this->providers as $provider) {
            if ($provider->status === 'paused' && ! $this->dataCommitted($provider)) {
                $items[] = ['kind' => 'data', 'subject' => $provider->name, 'channel' => null];
            }
        }
        $running = array_map($this->providersRunning(...), array_combine(array_keys(AiConsoleData::JOBS), array_keys(AiConsoleData::JOBS)));
        foreach ([0 => 'no_route', 1 => 'one_provider'] as $count => $kind) {
            if ($kind === 'one_provider') {
                foreach ($this->providers as $provider) {
                    foreach ($this->channelsOf($provider) as $channel) {
                        if ($this->next->has($channel->id)) {
                            $items[] = ['kind' => 'price', 'subject' => $channel->model->display_name ?? '', 'channel' => $channel->id];
                        }
                    }
                }
            }
            foreach (array_keys($running, $count, true) as $job) {
                $items[] = ['kind' => $kind, 'subject' => $job, 'channel' => null];
            }
        }

        return $items;
    }

    private function runs(AiModelChannel $channel): bool
    {
        return $channel->status === 'active' && $channel->model?->status === 'active'
            && $this->providers->firstWhere('id', $channel->provider_id)?->status === 'active';
    }
}
