<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiEvalRun;
use App\Modules\Admin\Models\Ai\AiModel;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiTaskRoute;
use App\Modules\Shared\Ai\AiProviderCall;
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
     * @param  Collection<int, AiTaskRoute>  $routes  the platform's default routes, in order, each with its model when the read is for the routes tab
     * @param  array<int, int>  $keys  provider id → keys in use
     * @param  Collection<int, AiEvalRun>  $evals  the newest of each channel and task
     * @param  list<int>  $callable  the ids of the providers with a stored key a call may use
     */
    public function __construct(
        public Collection $providers,
        public Collection $channels,
        public Collection $prices,
        public Collection $next,
        public Collection $routes,
        public array $keys,
        public Collection $evals,
        public array $callable,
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
     * The route of a job as its card shows it (a job of several tasks shows its first task's). The name is
     * the model's own, so a model whose channels are all retired keeps it.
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
                'model' => $step->model->display_name ?? '—',
                'provider' => $channel === null ? '—' : ($this->providers->firstWhere('id', $channel->provider_id)->name ?? '—'),
                'runs' => $running->isNotEmpty(),
                'eval' => $channel === null ? null : $this->evals->first(fn (AiEvalRun $e): bool => $e->channel_id === $channel->id && $e->task === $task),
            ];
        }

        return $steps;
    }

    /** Of a job's tasks that have a route, the fewest providers that can run one; null when none has a route. */
    public function providersRunning(string $job): ?int
    {
        $counts = array_filter(array_map($this->providersOfTask(...), AiConsoleData::JOBS[$job]), is_int(...));

        return $counts === [] ? null : min($counts);
    }

    /** Whether every task of every job has a route that can run. */
    public function everyJobRuns(): bool
    {
        foreach (array_merge(...array_values(AiConsoleData::JOBS)) as $task) {
            if (($this->providersOfTask($task) ?? 0) === 0) {
                return false;
            }
        }

        return true;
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

    /** Whether a running provider has a daily ceiling. */
    public function hasCeiling(): bool
    {
        return $this->providers->contains(fn (AiProvider $provider): bool => $provider->status === 'active' && $provider->daily_budget_micro_usd !== null);
    }

    /** The first running provider without a daily ceiling: while there is one, dailyBudget() is null. */
    public function withoutCeiling(): ?AiProvider
    {
        return $this->providers->first(fn (AiProvider $provider): bool => $provider->status === 'active' && $provider->daily_budget_micro_usd === null);
    }

    /**
     * Whether the calls of $provider go on with another one while it is stopped by its ceiling. A call names a
     * driver and has no other to turn to, but the running providers of one driver share their keys (StoredAiKeys):
     * one that has a usable key and is below its own ceiling takes them.
     *
     * @param  array<int, array{spent: int, state: 'near'|'reached'|null}>  $today  AiConsoleData::today()
     */
    public function anotherTakesCallsOf(AiProvider $provider, array $today): bool
    {
        return AiProviderCall::takesStoredKey($provider->driver) && $this->providers->contains(fn (AiProvider $other): bool => $other->id !== $provider->id
            && $other->driver === $provider->driver && $other->status === 'active' && in_array($other->id, $this->callable, true)
            && ($today[$other->id]['state'] ?? null) !== 'reached');
    }

    /** Whether AI has cost money this month with no provider entered. */
    public function ranWithoutProvider(int $monthCost): bool
    {
        return $monthCost > 0 && $this->providers->isEmpty();
    }

    public function dataCommitted(AiProvider $provider): bool
    {
        return $provider->no_training && $provider->dpa_signed_at !== null;
    }

    /**
     * What needs attention. A job without a route is not a fault: calls do not run from these routes yet, so
     * only a route that was entered and cannot run, or hangs on one provider, is named.
     *
     * @param  int  $monthCost  what the AI has cost this month: with no provider entered it is the server's
     *                          own connection that runs
     * @return list<array{kind: 'no_provider'|'data'|'data_running'|'no_route'|'one_provider'|'price', subject: string, channel: int|null}>
     */
    public function attention(int $monthCost = 0): array
    {
        $items = [];
        if ($this->ranWithoutProvider($monthCost)) {
            $items[] = ['kind' => 'no_provider', 'subject' => '', 'channel' => null];
        }
        foreach ($this->providers as $provider) {
            if (! $this->dataCommitted($provider)) {
                $items[] = ['kind' => $provider->status === 'paused' ? 'data' : 'data_running', 'subject' => $provider->name, 'channel' => null];
            }
        }
        $running = [];
        foreach (array_keys(AiConsoleData::JOBS) as $job) {
            $running[$job] = $this->providersRunning($job);
        }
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

    /**
     * The running providers near their daily ceiling or at it, in the shape of attention(), which does not hold them:
     * it is asked without the day's cost.
     *
     * @param  array<int, array{spent: int, state: 'near'|'reached'|null}>  $today  AiConsoleData::today()
     * @return list<array{kind: 'ceiling_near'|'ceiling_reached', subject: string, channel: null, provider: int}>
     */
    public function ceilingAttention(array $today): array
    {
        $items = [];
        foreach ($this->providers->where('status', 'active') as $provider) {
            $state = $today[$provider->id]['state'] ?? null;
            if ($state !== null) {
                $items[] = ['kind' => $state === 'near' ? 'ceiling_near' : 'ceiling_reached', 'subject' => $provider->name, 'channel' => null, 'provider' => $provider->id];
            }
        }

        return $items;
    }

    /** How many providers can run a task; null when it has no route. */
    private function providersOfTask(string $task): ?int
    {
        $models = $this->routes->where('task', $task)->pluck('model_id')->all();

        return $models === [] ? null : $this->channels->filter(fn (AiModelChannel $c): bool => in_array($c->model_id, $models, true) && $this->runs($c))
            ->unique('provider_id')->count();
    }

    private function runs(AiModelChannel $channel): bool
    {
        return $channel->status === 'active' && $channel->model?->status === 'active'
            && $this->providers->firstWhere('id', $channel->provider_id)?->status === 'active';
    }
}
