@php
    use App\Modules\Admin\Models\Ai\AiModelPrice;
    use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess as Access;
    use App\Modules\Admin\Support\Ai\Console\AiConsoleData as Data;
    use App\Modules\Admin\Support\Ai\Console\AiMoney;

    $h2 = 'm-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong';
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $head = 'flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-4 py-3';
    $sub = 'm-0 text-small text-text-muted [overflow-wrap:anywhere]';
    $glyph = 'size-[1.15em] shrink-0';
    $icons = [Access::OVERVIEW => 'ri-dashboard-3', Access::PROVIDERS => 'ri-building', Access::MODELS => 'ri-cpu', Access::ROUTES => 'ri-route'];
    $jobIcons = ['translate' => 'ri-translate-2', 'seo' => 'ri-search-eye', 'label' => 'ri-quill-pen', 'post' => 'ri-article', 'research' => 'ri-global', 'image' => 'ri-image-ai'];
    $capIcons = ['text' => 'ri-text', 'text_long' => 'ri-article', 'image_gen' => 'ri-image-ai', 'web_search' => 'ri-global'];
    $attention = $catalog?->attention() ?? [];
    $tabRow = array_map(fn (string $key): array => ['key' => $key, 'label' => __('admin.aic.tab_'.$key), 'icon' => $icons[$key]]
        + ($key === Access::OVERVIEW && $attention !== [] ? ['count' => count($attention)] : []), $tabs);
    $date = fn (?\DateTimeInterface $at): string => $time->forDisplay($at)?->format('d/m/Y') ?? '—';
    $priceText = function (?AiModelPrice $p): string {
        if ($p === null) {
            return '—';
        }
        $parts = [];
        if ($p->input_micro_usd_per_mtok > 0 || $p->output_micro_usd_per_mtok > 0) {
            $parts[] = __('admin.aic.price_tokens', ['in' => AiMoney::exact($p->input_micro_usd_per_mtok), 'out' => AiMoney::exact($p->output_micro_usd_per_mtok)]);
        }
        if ($p->image_micro_usd > 0) {
            $parts[] = __('admin.aic.price_image', ['n' => AiMoney::exact($p->image_micro_usd)]);
        }
        if ($p->search_micro_usd > 0) {
            $parts[] = __('admin.aic.price_search', ['n' => AiMoney::exact($p->search_micro_usd)]);
        }

        return $parts === [] ? '—' : implode(' · ', $parts);
    };
    // the AI may already run on the connection of the server's own settings, with no provider entered here:
    // what it has cost is shown before the first steps are
    $empty = $catalog !== null && $manages && $catalog->providers->isEmpty() && ($tab !== Access::OVERVIEW || $cost === 0);
@endphp
<div class="@container/ai flex flex-col gap-4" x-data
     x-on:aic-focus.window="$nextTick(() => requestAnimationFrame(() => { const at = document.activeElement; if (! at || at === document.body) document.getElementById($event.detail.id)?.focus(); }))">
    @if ($tabs === [])
        <h1 class="sr-only">{{ __('admin.aic.title') }}</h1>
        <div class="flex flex-col items-start gap-3 {{ $card }} px-4 py-5">
            <x-bs-admin::icon name="ri-lock" class="size-[calc(1.75rem+var(--user-text-boost))] text-text-muted" />
            <h2 class="{{ $h2 }}">{{ __('admin.aic.noperm_title') }}</h2>
            <p class="m-0 max-w-[66ch] text-body">{{ __('admin.aic.noperm_text', ['group' => $group]) }}</p>
        </div>
    @else
        <x-bs-admin::screen-head :title="__('admin.aic.title')" :crumb="[['label' => __('admin.aic.title')]]" :desc="__('admin.aic.desc')" />
        <x-bs-admin::count-tabs :tabs="$tabRow" :active="$tab" action="openTab" panel="ai-panel" :label="__('admin.aic.tabs_label')" />

        <p wire:loading.delay wire:target="openTab,splitBy,retry" class="sr-only" role="status">{{ __('admin.aic.loading') }}</p>

        {{-- Dimmed, never hidden, while it reads: the pressed button keeps the focus. The key replaces the content
             of another tab or state whole, so a button that is gone has lost the focus, and aic-focus gives it to the open tab. --}}
        <div id="ai-panel" role="tabpanel" aria-labelledby="ai-panel-tab-{{ $tab }}" class="flex min-w-0 flex-col gap-4 transition-opacity" wire:key="ai-panel-{{ $catalog === null ? 'error' : $tab }}"
             wire:loading.delay.class="opacity-60" wire:target="openTab,splitBy,retry">
            @if ($catalog === null)
                <div class="flex flex-col items-start gap-3 {{ $card }} px-4 py-5" role="alert">
                    <h2 class="{{ $h2 }}">{{ __('admin.aic.error_title') }}</h2>
                    <p class="m-0 max-w-[66ch] text-body">{{ __('admin.aic.error_text') }}</p>
                    <x-bs-admin::button color="primary" wire:click="retry"><x-bs-admin::icon name="ri-refresh" :class="$glyph" />{{ __('admin.aic.retry') }}</x-bs-admin::button>
                </div>
            @elseif ($empty)
                <div class="flex flex-col items-start gap-3 {{ $card }} px-4 py-5">
                    <x-bs-admin::icon name="ri-robot-2" class="size-[calc(1.75rem+var(--user-text-boost))] text-primary-text" />
                    <h2 class="{{ $h2 }}">{{ __('admin.aic.empty_title') }}</h2>
                    <p class="m-0 max-w-[66ch] text-body">{{ __('admin.aic.empty_text') }}</p>
                    <ol class="m-0 flex list-decimal flex-col gap-1.5 ps-5 text-body">
                        @foreach ([1, 2, 3] as $n)
                            <li><b>{{ __('admin.aic.step'.$n) }}</b>{{ __('admin.aic.step'.$n.'_text') }}</li>
                        @endforeach
                    </ol>
                </div>
            @elseif ($tab === Access::OVERVIEW)
                @php
                    $daily = $catalog->dailyBudget();
                    $ceiling = $daily === null ? 0 : $daily * 30;
                    $pct = $ceiling > 0 ? intdiv($cost * 100 + intdiv($ceiling, 2), $ceiling) : 0;
                    $most = max([1, ...array_column($split, 'micro')]);
                @endphp
                <div class="grid grid-cols-1 gap-4 @min-[30rem]/ai:grid-cols-2 @min-[64rem]/ai:grid-cols-4">
                    <div class="flex flex-col gap-1 {{ $card }} p-4">
                        <span class="text-small text-text-muted">{{ __('admin.aic.kpi_cost', ['n' => $day]) }}</span>
                        <span class="text-[calc(1.375rem+var(--user-text-boost))] font-bold leading-tight tabular-nums text-text-strong">{{ AiMoney::usd($cost) }}</span>
                        @if ($ceiling > 0)
                            <span class="text-caption text-text-muted">{{ __('admin.aic.kpi_ceiling', ['amount' => AiMoney::usd($ceiling)]) }}</span>
                            <div class="mt-1 h-2 overflow-hidden rounded bg-surface-hover" role="img" aria-label="{{ __('admin.aic.kpi_meter', ['n' => $pct]) }}">
                                <i @class(['block h-full rounded', 'bg-warning-base' => $pct > 80, 'bg-primary-text' => $pct <= 80]) style="width:{{ min(100, $pct) }}%"></i>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="grid grid-cols-1 items-start gap-4 @min-[64rem]/ai:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                    <section class="{{ $card }}" aria-labelledby="ai-cost-t">
                        <div class="{{ $head }}">
                            <div class="min-w-0 flex-[1_1_13.75rem]">
                                <h2 class="{{ $h2 }}" id="ai-cost-t">{{ __('admin.aic.split_title') }}</h2>
                                <p class="{{ $sub }}">{{ __('admin.aic.split_text') }}</p>
                            </div>
                            <div class="inline-flex flex-wrap rounded border border-border-input" role="group" aria-label="{{ __('admin.aic.split_label') }}">
                                @foreach ([Data::BY_PROVIDER, Data::BY_JOB] as $key)
                                    <button type="button" wire:click="splitBy('{{ $key }}')" aria-pressed="{{ $by === $key ? 'true' : 'false' }}"
                                        @class(['min-h-11 px-3 text-small focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-text', 'bg-primary-soft font-semibold text-primary-text' => $by === $key, 'text-text-strong' => $by !== $key])>{{ __('admin.aic.by_'.$key) }}</button>
                                @endforeach
                            </div>
                        </div>
                        <div class="flex flex-col gap-2.5 p-4">
                            @forelse ($split as $bar)
                                <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2.5 @min-[30rem]/ai:grid-cols-[minmax(7.5rem,11.25rem)_minmax(0,1fr)_minmax(5.5rem,auto)]">
                                    <span class="min-w-0 text-body [overflow-wrap:anywhere]">{{ $bar['kind'] !== Data::NAMED ? __('admin.aic.split_'.$bar['kind']) : ($by === Data::BY_JOB ? __('admin.aic.bar_'.$bar['key']) : $bar['key']) }}</span>
                                    <div class="order-3 col-span-full h-3 overflow-hidden rounded-sm bg-surface-hover @min-[30rem]/ai:order-none @min-[30rem]/ai:col-span-1" aria-hidden="true"><i class="block h-full rounded-sm bg-primary-text" style="width:{{ max(2, intdiv($bar['micro'] * 100, $most)) }}%"></i></div>
                                    <b class="text-end font-semibold tabular-nums text-text-strong">{{ AiMoney::usd($bar['micro']) }}</b>
                                </div>
                            @empty
                                <p class="{{ $sub }}">{{ __('admin.aic.split_none') }}</p>
                            @endforelse
                        </div>
                    </section>
                    <section class="{{ $card }}" aria-labelledby="ai-attn-t">
                        <div class="{{ $head }}">
                            <div class="min-w-0">
                                <h2 class="{{ $h2 }}" id="ai-attn-t">{{ __('admin.aic.attention') }}</h2>
                                @if ($attention !== [])
                                    <p class="{{ $sub }}">{{ __('admin.aic.attention_count', ['n' => count($attention)]) }}</p>
                                @endif
                            </div>
                        </div>
                        <div class="px-4 py-1.5">
                            @if ($attention === [])
                                <p class="{{ $sub }} py-2.5">{{ __('admin.aic.attention_none') }}@if ($catalog->everyJobRuns()) {{ __('admin.aic.attention_none_routes') }}@endif</p>
                            @endif
                            @foreach ($attention as $item)
                                @php
                                    [$icon, $ink, $goes] = match ($item['kind']) {
                                        'data' => ['ri-shield-keyhole', 'text-primary-text', null],
                                        'no_route' => ['ri-route', 'text-danger-text', Access::ROUTES],
                                        'one_provider' => ['ri-git-branch', 'text-warning-text', Access::ROUTES],
                                        'price' => ['ri-calendar-event', 'text-warning-text', Access::MODELS],
                                    };
                                    $next = $item['channel'] === null ? null : $catalog->next->get($item['channel']);
                                    $name = in_array($item['kind'], ['no_route', 'one_provider'], true) ? __('admin.aic.job_'.$item['subject']) : $item['subject'];
                                @endphp
                                <div class="flex flex-wrap items-start gap-2.5 border-b border-border py-2.5 last:border-b-0">
                                    <x-bs-admin::icon :name="$icon" class="mt-0.5 size-[calc(1.125rem+var(--user-text-boost))] shrink-0 {{ $ink }}" />
                                    <div class="min-w-0 flex-1">
                                        <b class="block text-body text-text-strong">{{ __('admin.aic.attn_'.$item['kind'], ['name' => $name, 'date' => $date($next?->effective_from)]) }}</b>
                                        <p class="{{ $sub }}">{{ $item['kind'] === 'price' ? $priceText($next) : __('admin.aic.attn_'.$item['kind'].'_text') }}</p>
                                    </div>
                                    @if ($goes !== null && in_array($goes, $tabs, true))
                                        <x-bs-admin::button size="sm" color="light" wire:click="openTab('{{ $goes }}')">{{ __('admin.aic.go_'.$goes) }}</x-bs-admin::button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </section>
                </div>
            @elseif ($tab === Access::PROVIDERS)
                @php $cols = '@min-[64rem]/ai:grid @min-[64rem]/ai:grid-cols-[minmax(12.5rem,1fr)_14.375rem_9.375rem_9rem]'; @endphp
                <div class="{{ $card }}">
                    <div class="hidden {{ $cols }} gap-3 rounded-t-md border-b border-border bg-surface-muted px-4 py-2 text-small font-semibold text-text-muted" aria-hidden="true">
                        @foreach (['provider', 'does', 'activity', 'data'] as $key)
                            <div>{{ __('admin.aic.col_'.$key) }}</div>
                        @endforeach
                    </div>
                    @foreach ($catalog->providers as $provider)
                        @php $paused = $provider->status !== 'active'; $ok = $catalog->dataCommitted($provider); @endphp
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-border px-4 py-3 last:border-b-0 {{ $cols }}" wire:key="provider-{{ $provider->id }}">
                            <div class="min-w-0 basis-full">
                                <div class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $provider->name }}</div>
                                <p class="{{ $sub }}">{{ __('admin.aic.kind_'.str_replace('-', '_', $provider->driver)) }} · {{ __('admin.aic.models_keys', ['models' => $catalog->channelsOf($provider)->count(), 'keys' => $catalog->keys[$provider->id] ?? 0]) }}</p>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                @foreach ($catalog->capabilitiesOf($provider) as $cap)
                                    <x-bs-admin::badge color="secondary" soft pill><x-bs-admin::icon :name="$capIcons[$cap]" />{{ __('admin.aic.cap_'.$cap) }}</x-bs-admin::badge>
                                @endforeach
                            </div>
                            <div>
                                <x-bs-admin::badge :color="$paused ? 'secondary' : 'success'" soft pill><x-bs-admin::icon :name="$paused ? 'ri-pause-circle' : 'ri-checkbox-circle'" />{{ __($paused ? 'admin.aic.paused' : 'admin.aic.running') }}</x-bs-admin::badge>
                            </div>
                            <div><x-bs-admin::badge :color="$ok ? 'success' : 'warning'" soft pill><x-bs-admin::icon :name="$ok ? 'ri-shield-check' : 'ri-shield-keyhole'" />{{ __($ok ? 'admin.aic.data_ok' : 'admin.aic.data_missing') }}</x-bs-admin::badge></div>
                        </div>
                    @endforeach
                </div>
                <p class="m-0 flex items-start gap-1.5 rounded border border-dashed border-border-strong px-3 py-2 text-caption text-text-muted"><x-bs-admin::icon name="ri-information" :class="$glyph" />{{ __('admin.aic.keys_note') }}</p>
            @elseif ($tab === Access::MODELS)
                <div class="{{ $card }}">
                    @foreach ($catalog->providers as $provider)
                        <div class="flex flex-wrap items-center gap-2 border-b border-border bg-surface-muted px-4 py-2 font-semibold text-text-strong"><x-bs-admin::icon name="ri-building" :class="$glyph" />{{ $provider->name }}@if ($provider->status !== 'active')<span class="text-small font-normal text-text-muted">· {{ __('admin.aic.group_paused') }}</span>@endif</div>
                        @foreach ($catalog->channelsOf($provider) as $channel)
                            @php $price = $catalog->prices->get($channel->id); $next = $catalog->next->get($channel->id); $high = $channel->model->quality_tier >= 3; @endphp
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-border px-4 py-3 last:border-b-0" wire:key="channel-{{ $channel->id }}">
                                <div class="min-w-0 basis-full @min-[64rem]/ai:flex-1 @min-[64rem]/ai:basis-0">
                                    <div class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $channel->model->display_name }}</div>
                                    <p class="{{ $sub }}">{{ $channel->model_ref }}</p>
                                </div>
                                <div class="flex flex-wrap gap-1 @min-[64rem]/ai:w-[14.375rem]">
                                    @foreach ($channel->model->capabilities() as $cap)
                                        <x-bs-admin::badge color="secondary" soft pill><x-bs-admin::icon :name="$capIcons[$cap]" />{{ __('admin.aic.cap_'.$cap) }}</x-bs-admin::badge>
                                    @endforeach
                                </div>
                                <div class="@min-[64rem]/ai:w-[9.375rem]"><x-bs-admin::badge :color="$high ? 'primary' : 'info'" soft pill>{{ __($high ? 'admin.aic.tier_high' : 'admin.aic.tier_even') }}</x-bs-admin::badge></div>
                                <div class="min-w-0 flex-[1_1_15rem] tabular-nums">{{ $priceText($price) }}@if ($price !== null)<p class="{{ $sub }}">{{ __('admin.aic.price_from', ['date' => $date($price->effective_from)]) }}</p>@endif</div>
                                @if ($next !== null)
                                    <x-bs-admin::badge color="warning" soft pill><x-bs-admin::icon name="ri-calendar-event" />{{ __('admin.aic.price_next', ['date' => $date($next->effective_from)]) }}</x-bs-admin::badge>
                                @endif
                            </div>
                        @endforeach
                    @endforeach
                </div>
                <p class="m-0 flex items-start gap-1.5 rounded border border-dashed border-border-strong px-3 py-2 text-caption text-text-muted"><x-bs-admin::icon name="ri-information" :class="$glyph" />{{ __('admin.aic.price_note') }}</p>
            @else
                <div class="grid grid-cols-1 gap-4 @min-[64rem]/ai:grid-cols-2">
                    @foreach (array_keys(Data::JOBS) as $job)
                        <section class="{{ $card }}" aria-labelledby="ai-job-{{ $job }}">
                            <div class="{{ $head }}">
                                <div class="min-w-0 flex-[1_1_13.75rem]">
                                    <h2 class="m-0 flex items-center gap-1.5 text-[calc(0.9375rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong" id="ai-job-{{ $job }}"><x-bs-admin::icon :name="$jobIcons[$job]" :class="$glyph" />{{ __('admin.aic.job_'.$job) }}</h2>
                                    {{-- only the jobs whose button exists today --}}
                                    @if (in_array($job, ['translate', 'seo'], true))
                                        <p class="{{ $sub }}">{{ __('admin.aic.job_'.$job.'_desc') }}</p>
                                    @endif
                                </div>
                                <x-bs-admin::badge :color="$job === 'image' ? 'primary' : 'info'" soft pill>{{ __($job === 'image' ? 'admin.aic.book_images' : 'admin.aic.book_words') }}</x-bs-admin::badge>
                            </div>
                            @php $route = $catalog->route($job); @endphp
                            @if ($route === [])
                                <p class="{{ $sub }} p-4">{{ __('admin.aic.route_none') }}</p>
                            @else
                                <ol class="m-0 flex list-none flex-col gap-2 p-4">
                                    @foreach ($route as $i => $step)
                                        <li @class(['flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-1.5 rounded-md border px-2.5 py-2', 'border-primary-text' => $i === 0, 'border-border' => $i > 0])>
                                            <span @class(['min-w-18 text-caption font-semibold', 'text-primary-text' => $i === 0, 'text-text-muted' => $i > 0])>{{ $i === 0 ? __('admin.aic.main') : __('admin.aic.fallback', ['n' => $i]) }}</span>
                                            <div class="min-w-0 flex-[1_1_11.25rem]">
                                                <b class="block text-text-strong [overflow-wrap:anywhere]">{{ $step['runs'] ? $step['model'] : __('admin.aic.cannot_run', ['model' => $step['model']]) }}</b>
                                                <span class="inline-flex flex-wrap items-center gap-x-2.5 gap-y-1 text-caption text-text-muted">{{ $step['provider'] }}
                                                    @if ($step['eval'] === null)
                                                        <x-bs-admin::badge color="warning" soft pill><x-bs-admin::icon name="ri-error-warning" />{{ __('admin.aic.no_eval') }}</x-bs-admin::badge>
                                                    @else
                                                        <span>{{ __('admin.aic.quality') }} <b class="text-text-strong">{{ intdiv($step['eval']->score_bp, 100) }}/100</b></span>
                                                        <span>{{ __('admin.aic.each_call') }} <b class="text-text-strong">{{ AiMoney::usd($step['eval']->cost_micro_usd) }}</b></span>
                                                        @if ($step['eval']->latency_p50_ms !== null)
                                                            <span>{{ __('admin.aic.wait') }} <b class="text-text-strong">{{ __('admin.aic.seconds', ['n' => AiMoney::exact(intdiv($step['eval']->latency_p50_ms + 50, 100) * 100_000)]) }}</b></span>
                                                        @endif
                                                    @endif
                                                </span>
                                            </div>
                                        </li>
                                    @endforeach
                                </ol>
                            @endif
                        </section>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
</div>
