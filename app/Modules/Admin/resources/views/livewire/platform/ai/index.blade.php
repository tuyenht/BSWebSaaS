@php
    use App\Modules\Admin\Models\Ai\AiModelPrice;
    use App\Modules\Admin\Models\Ai\AiProvider;
    use App\Modules\Admin\Support\Ai\Console\AiCallFilter as Calls;
    use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess as Access;
    use App\Modules\Admin\Support\Ai\Console\AiConsoleData as Data;
    use App\Modules\Admin\Support\Ai\Console\AiMoney;
    use App\Modules\Admin\Support\Ai\Console\AiProviderProbe as Probe;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    $h2 = 'm-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong';
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $head = 'flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-4 py-3';
    $sub = 'm-0 text-small text-text-muted [overflow-wrap:anywhere]';
    $glyph = 'size-[1.15em] shrink-0';
    $icons = [Access::OVERVIEW => 'ri-dashboard-3', Access::PROVIDERS => 'ri-building', Access::MODELS => 'ri-cpu', Access::ROUTES => 'ri-route', Access::LOG => 'ri-file-list-3', Access::REQUESTS => 'ri-customer-service-2'];
    $jobIcons = ['translate' => 'ri-translate-2', 'seo' => 'ri-search-eye', 'label' => 'ri-quill-pen', 'post' => 'ri-article', 'research' => 'ri-global', 'image' => 'ri-image-ai'];
    $capIcons = ['text' => 'ri-text', 'text_long' => 'ri-article', 'image_gen' => 'ri-image-ai', 'web_search' => 'ri-global'];
    $attention = $catalog === null ? [] : [...$catalog->ceilingAttention($spend), ...$catalog->attention($cost)];
    if ($waiting > 0) {
        array_unshift($attention, ['kind' => 'requests', 'subject' => (string) Number::format($waiting, locale: app()->getLocale()), 'channel' => null]);
    }
    // a running provider has a ceiling and the day's cost could not be read: nothing is said that hangs on it
    $unread = $spend === [] && ($catalog?->hasCeiling() ?? false);
    $tabRow = array_map(fn (string $key): array => ['key' => $key, 'label' => __('admin.aic.tab_'.$key), 'icon' => $icons[$key]]
        + ($key === Access::OVERVIEW && $attention !== [] && ! $unread ? ['count' => count($attention)] : [])
        + ($key === Access::REQUESTS && $waiting > 0 ? ['count' => $waiting] : []), $tabs);
    // whole percents of a daily ceiling, rounded down: 100% is said only once it is reached
    $share = fn (int $spent, int $budget): int => $budget > 0 ? intdiv($spent * 100, $budget) : 100;
    // what a provider's ceiling does to the jobs that run on it
    $atCeiling = function (?AiProvider $provider) use ($catalog, $spend, $jobsOf, $unread): string {
        $jobs = $provider === null ? [] : $jobsOf($provider);

        return match (true) {
            $jobs === [], $unread => __('admin.aic.cap_pauses'),
            $catalog->anotherTakesCallsOf($provider, $spend) => __('admin.aic.cap_moves'),
            default => trans_choice('admin.aic.cap_stops', count($jobs), ['name' => $provider->name, 'n' => count($jobs), 'jobs' => implode(', ', array_map(fn (string $job): string => __('admin.aic.job_'.$job), $jobs))]),
        };
    };
    $date = fn (?\DateTimeInterface $at): string => $time->forDisplay($at)?->format('d/m/Y') ?? '—';
    $priceText = function (?AiModelPrice $p): string {
        if ($p === null) {
            return '—';
        }
        $parts = [];
        if ($p->input_micro_usd_per_mtok > 0 || $p->output_micro_usd_per_mtok > 0) {
            $parts[] = __('admin.aic.price_tokens', ['in' => AiMoney::exact($p->input_micro_usd_per_mtok), 'out' => AiMoney::exact($p->output_micro_usd_per_mtok)]);
            $cache = fn (int $micro): string => $micro === 0 ? __('admin.aic.price_cache_guess') : AiMoney::exact($micro);
            $parts[] = $p->cache_write_micro_usd_per_mtok === 0 && $p->cache_read_micro_usd_per_mtok === 0 ? __('admin.aic.price_cache_none')
                : __('admin.aic.price_cache', ['write' => $cache($p->cache_write_micro_usd_per_mtok), 'read' => $cache($p->cache_read_micro_usd_per_mtok)]);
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
    $empty = $catalog !== null && $manages && $catalog->providers->isEmpty() && ! in_array($tab, [Access::LOG, Access::REQUESTS], true) && ($tab !== Access::OVERVIEW || $cost === 0);
    // tenths of a second or of a percent, from whole numbers, as the reader's language writes them
    $tenths = fn (int $n): string => (string) Number::format($n / 10, maxPrecision: 1, locale: app()->getLocale());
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
        @if ($manages || ($seesLog && ! $seesCost))
            <x-bs-admin::alert color="info" icon="ri-eye" role="note">{{ __($manages ? 'admin.aic.readonly_note' : 'admin.aic.support_note') }}</x-bs-admin::alert>
        @endif

        {{-- the wrapper is what Livewire shows and hides; the line inside keeps its own layout --}}
        <div wire:loading.delay wire:target="openTab,splitBy,retry,q,pick,clearLog,older,newer" role="status">
            <p class="{{ $sub }} flex items-center gap-1.5"><x-bs-admin::icon name="ri-loader-4" :class="$glyph" />{{ __('admin.aic.loading') }}</p>
        </div>

        {{-- Dimmed, never hidden, while it reads: the pressed button keeps the focus. The key replaces the content
             of another tab or state whole, so a button that is gone has lost the focus, and aic-focus gives it to the open tab. --}}
        <div id="ai-panel" role="tabpanel" aria-labelledby="ai-panel-tab-{{ $tab }}" class="flex min-w-0 flex-col gap-4 motion-safe:transition-opacity" wire:key="ai-panel-{{ $failed ? 'error' : $tab }}"
             wire:loading.delay.class="pointer-events-none opacity-55" wire:loading.delay.attr="aria-busy" wire:target="openTab,splitBy,retry,q,pick,clearLog,older,newer">
            @if ($failed)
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
                </div>
            @elseif ($tab === Access::OVERVIEW)
                @php
                    $daily = $catalog->dailyBudget();
                    $ceiling = $daily === null ? 0 : $daily * 30;
                    $pct = $ceiling > 0 ? intdiv($cost * 100 + intdiv($ceiling, 2), $ceiling) : 100;
                    $uncapped = $catalog->withoutCeiling();
                    $most = max([1, ...array_column($split, 'micro')]);
                @endphp
                <div class="grid grid-cols-1 gap-4 @min-[30rem]/ai:grid-cols-2 @min-[64rem]/ai:grid-cols-4">
                    <div class="flex flex-col gap-1 {{ $card }} p-4">
                        <span class="text-small text-text-muted">{{ __('admin.aic.kpi_cost', ['n' => $day]) }}</span>
                        <span class="text-[calc(1.375rem+var(--user-text-boost))] font-bold leading-tight tabular-nums text-text-strong">{{ AiMoney::usd($cost) }}</span>
                        @if ($daily !== null)
                            <span class="text-caption text-text-muted">{{ __('admin.aic.kpi_ceiling', ['amount' => AiMoney::usd($ceiling)]) }}</span>
                            <div class="mt-1 h-2 overflow-hidden rounded bg-surface-hover" role="img" aria-label="{{ __('admin.aic.kpi_meter', ['n' => $pct]) }}">
                                <i @class(['block h-full rounded', 'bg-warning-base' => $pct > 80, 'bg-primary-text' => $pct <= 80]) style="width:{{ min(100, $pct) }}%"></i>
                            </div>
                        @elseif ($catalog->ranWithoutProvider($cost))
                            <span class="text-caption text-text-muted">{{ __('admin.aic.kpi_no_ceiling') }}</span>
                        @elseif ($uncapped !== null)
                            <span class="text-caption text-text-muted [overflow-wrap:anywhere]">{{ __('admin.aic.kpi_no_month_ceiling', ['name' => $uncapped->name]) }}</span>
                        @endif
                    </div>
                    @php
                        $kpiCalls = [];
                        if ($today !== null && $today['calls'] > 0) {
                            if ($today['half'] !== null && $today['most'] !== null) {
                                $kpiCalls[] = __('admin.aic.kpi_waits', ['half' => $tenths(intdiv($today['half'] + 100, 100)), 'most' => $tenths(intdiv($today['most'] + 100, 100))]);
                            }
                            foreach (['ok', 'fallback', 'refused'] as $key) {
                                if ($key === 'ok' || $today[$key] > 0) {
                                    $kpiCalls[] = __('admin.aic.kpi_'.$key, ['n' => $tenths(intdiv($today[$key] * 1000 + intdiv($today['calls'], 2), $today['calls']))]);
                                }
                            }
                        }
                    @endphp
                    <div class="flex flex-col gap-1 {{ $card }} p-4">
                        <span class="text-small text-text-muted">{{ __('admin.aic.kpi_calls') }}</span>
                        <span class="text-[calc(1.375rem+var(--user-text-boost))] font-bold leading-tight tabular-nums text-text-strong">{{ $today === null ? '—' : Number::format($today['calls'], locale: app()->getLocale()) }}</span>
                        @if ($kpiCalls !== [])
                            <span class="text-caption text-text-muted">{{ implode(' · ', $kpiCalls) }}</span>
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
                            @if ($split !== [])
                                <p class="{{ $sub }} flex items-start gap-1.5"><x-bs-admin::icon name="ri-information" :class="$glyph" />{{ __('admin.aic.split_note') }}</p>
                            @endif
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
                                    $near = isset($item['provider']) ? $catalog->providers->firstWhere('id', $item['provider']) : null;
                                    $stops = $near !== null && $jobsOf($near) !== [] && ! $catalog->anotherTakesCallsOf($near, $spend);
                                    [$icon, $ink, $goes] = match ($item['kind']) {
                                        'requests' => ['ri-customer-service-2', 'text-primary-text', Access::REQUESTS],
                                        'ceiling_near', 'ceiling_reached' => ['ri-funds', $stops ? 'text-danger-text' : 'text-warning-text', Access::PROVIDERS],
                                        'no_provider' => ['ri-plug', 'text-warning-text', Access::PROVIDERS],
                                        'data' => ['ri-shield-keyhole', 'text-primary-text', null],
                                        'data_running' => ['ri-shield-keyhole', 'text-warning-text', Access::PROVIDERS],
                                        'no_route' => ['ri-route', 'text-danger-text', Access::ROUTES],
                                        'one_provider' => ['ri-git-branch', 'text-warning-text', Access::ROUTES],
                                        'price' => ['ri-calendar-event', 'text-warning-text', Access::MODELS],
                                    };
                                    $next = $item['channel'] === null ? null : $catalog->next->get($item['channel']);
                                    $name = in_array($item['kind'], ['no_route', 'one_provider'], true) ? __('admin.aic.job_'.$item['subject']) : $item['subject'];
                                    // a running provider without its commitments has the paused one's title
                                    $title = $near !== null ? 'ceiling' : ($item['kind'] === 'data_running' ? 'data' : $item['kind']);
                                    $percent = $near === null ? '' : (string) Number::format($share($spend[$near->id]['spent'], $near->daily_budget_micro_usd), locale: app()->getLocale());
                                @endphp
                                <div class="flex flex-wrap items-start gap-2.5 border-b border-border py-2.5 last:border-b-0">
                                    <x-bs-admin::icon :name="$icon" class="mt-0.5 size-[calc(1.125rem+var(--user-text-boost))] shrink-0 {{ $ink }}" />
                                    {{-- on a phone the button goes below: beside it the words would stand in a column of one word --}}
                                    <div class="min-w-0 flex-[1_1_12rem]">
                                        <b class="block text-body text-text-strong">{{ __('admin.aic.attn_'.$title, ['name' => $name, 'date' => $date($next?->effective_from), 'n' => $percent]) }}</b>
                                        <p class="{{ $sub }}">{{ match (true) { $near !== null => $atCeiling($near), $item['kind'] === 'price' => $priceText($next), default => __('admin.aic.attn_'.$item['kind'].'_text') } }}</p>
                                    </div>
                                    @if ($goes !== null && in_array($goes, $tabs, true))
                                        <x-bs-admin::button size="sm" color="light" wire:click="openTab('{{ $goes }}')">{{ __('admin.aic.go_'.$goes.($near !== null || $item['kind'] === 'data_running' ? '_data' : '')) }}</x-bs-admin::button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </section>
                </div>
            @elseif ($tab === Access::REQUESTS)
                @livewire(\App\Modules\Admin\Livewire\Platform\Ai\Requests::class, [], key('ai-requests'))
            @elseif ($tab === Access::LOG)
                <section class="{{ $card }}" aria-labelledby="ai-log-t">
                    <div class="{{ $head }}">
                        <div class="min-w-0 flex-[1_1_13.75rem]">
                            <h2 class="{{ $h2 }}" id="ai-log-t">{{ __('admin.aic.log_title') }}</h2>
                            <p class="{{ $sub }}">{{ __('admin.aic.log_text') }}</p>
                        </div>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" :navigate="false" :href="route('platform.ai.export', array_filter(['q' => $q, 'res' => $res], fn (string $v): bool => $v !== ''))">
                            <x-bs-admin::icon name="ri-download-2" :class="$glyph" />{{ __('admin.aic.export') }}
                        </x-bs-admin::button>
                    </div>
                    <div class="flex flex-col gap-3 p-4">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <div class="min-w-0 max-w-[22.5rem] flex-[1_1_15rem]">
                                <x-bs-admin::search :label="__('admin.aic.log_search')" :placeholder="__('admin.aic.log_search_hint')" wire:model.live.debounce.400ms="q" maxlength="100" />
                            </div>
                            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('admin.aic.log_filter') }}">
                                @foreach (['', ...array_keys(Calls::RESULTS)] as $key)
                                    <button type="button" wire:key="ai-res-{{ $key }}" wire:click="pick('{{ $key }}')" aria-pressed="{{ $res === $key ? 'true' : 'false' }}"
                                        @if ($key === Calls::UNUSABLE) title="{{ __('admin.aic.res_unusable_tip') }}" @endif
                                        @class(['inline-flex min-h-11 items-center gap-1.5 whitespace-nowrap rounded-full border px-3 text-small focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-text', 'border-primary-text bg-primary-soft font-semibold text-primary-text' => $res === $key, 'border-border-input bg-surface text-text-strong' => $res !== $key])>{{ __('admin.aic.res_'.($key === '' ? 'all' : $key)) }}@if ($counts !== null) <b class="font-semibold text-text-muted">{{ Number::format($counts[$key], locale: app()->getLocale()) }}</b>@endif</button>
                                @endforeach
                            </div>
                        </div>
                        @if ($calls === null || $calls['rows'] === [])
                            <div class="flex flex-col items-start gap-3 py-5">
                                <h2 class="{{ $h2 }}">{{ __('admin.aic.log_none') }}</h2>
                                <p class="m-0 max-w-[66ch] text-body">{{ __('admin.aic.log_none_text') }}</p>
                                <x-bs-admin::button variant="outline" color="secondary" wire:click="clearLog">{{ __('admin.aic.log_clear') }}</x-bs-admin::button>
                            </div>
                        @else
                            @php $day = $time->now()->toDateString(); @endphp
                            {{-- takes the focus so that the arrow keys can scroll it where the columns do not fit --}}
                            <div class="relative overflow-x-auto focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-text" tabindex="0" role="region" aria-labelledby="ai-log-t">
                                <table class="w-full min-w-[42.5rem] border-collapse text-body tabular-nums [&_td]:border-b [&_td]:border-border [&_td]:px-3 [&_td]:py-2.5 [&_td]:align-top [&_th]:border-b [&_th]:border-border [&_th]:bg-surface-muted [&_th]:px-3 [&_th]:py-2.5 [&_th]:text-small [&_th]:font-semibold [&_th]:text-text-muted">
                                    <caption class="sr-only">{{ __('admin.aic.log_title') }}</caption>
                                    <thead>
                                        <tr>
                                            @foreach (['at', 'site', 'job', 'model', 'result', 'units', $seesCost ? 'cost' : 'fallback'] as $key)
                                                <th scope="col" class="{{ in_array($key, ['units', 'cost', 'fallback'], true) ? 'text-end' : 'text-start' }}">{{ __('admin.aic.log_'.$key) }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($calls['rows'] as $call)
                                            @php
                                                $at = $time->forDisplay($call->at);
                                                [$ink, $icon] = match ($call->result) {
                                                    Calls::OK => ['success', 'ri-checkbox-circle'],
                                                    Calls::FALLBACK => ['warning', 'ri-route'],
                                                    Calls::REFUSED => ['secondary', 'ri-forbid'],
                                                    Calls::UNUSABLE => ['danger', 'ri-file-damage'],
                                                    default => ['danger', 'ri-close-circle'],
                                                };
                                            @endphp
                                            <tr wire:key="ai-call-{{ $call->ulid }}">
                                                <td class="whitespace-nowrap">{{ $at?->toDateString() === $day ? __('admin.aic.log_today', ['time' => $at->format('H:i')]) : $at?->format('d/m/Y H:i') }}</td>
                                                <td class="[overflow-wrap:anywhere]">{{ $call->site }}</td>
                                                <td>{{ $call->job() }}</td>
                                                <td>{{ $call->model }}</td>
                                                <td><x-bs-admin::badge :color="$ink" soft class="whitespace-nowrap"><x-bs-admin::icon :name="$icon" :class="$glyph" />{{ $call->resultText() }}</x-bs-admin::badge></td>
                                                <td class="text-end">{{ $call->unitsText() }}</td>
                                                <td class="text-end">{{ $seesCost ? AiMoney::usd($call->cost ?? 0) : $call->fallbackText() }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <nav class="flex justify-end gap-2" aria-label="{{ __('admin.aic.pager') }}">
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$calls['newer'] === null" wire:click="newer({{ Js::from((string) $calls['newer']) }})">
                                    <x-bs-admin::icon name="ri-arrow-left-s" :class="$glyph" />{{ __('admin.aic.newer') }}
                                </x-bs-admin::button>
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$calls['older'] === null" wire:click="older({{ Js::from((string) $calls['older']) }})">
                                    {{ __('admin.aic.older') }}<x-bs-admin::icon name="ri-arrow-right-s" :class="$glyph" />
                                </x-bs-admin::button>
                            </nav>
                        @endif
                    </div>
                </section>
            @elseif ($tab === Access::PROVIDERS)
                {{-- the narrowest columns fit the 64rem they begin at: what they do and the buttons wrap first --}}
                @php $cols = '@min-[64rem]/ai:grid @min-[64rem]/ai:grid-cols-[minmax(11rem,1fr)_minmax(7.5rem,11rem)_8rem_9rem_9rem_minmax(11rem,19rem)]'; @endphp
                <div class="{{ $card }}">
                    <div class="hidden {{ $cols }} gap-3 rounded-t-md border-b border-border bg-surface-muted px-4 py-2 text-small font-semibold text-text-muted" aria-hidden="true">
                        @foreach (['provider', 'does', 'activity', 'spend', 'data', 'actions'] as $key)
                            <div>{{ __('admin.aic.col_'.$key) }}</div>
                        @endforeach
                    </div>
                    @foreach ($catalog->providers as $provider)
                        @php
                            $paused = $provider->status !== 'active';
                            $ok = $catalog->dataCommitted($provider);
                            // the day's cost may not be known: the list stands without it
                            ['spent' => $spent, 'state' => $state] = $spend[$provider->id] ?? ['spent' => null, 'state' => null];
                            $shown = $spent === null ? '—' : AiMoney::usd($spent);
                            $budget = $provider->daily_budget_micro_usd;
                            [$ink, $icon, $word] = match (true) {
                                $paused => ['secondary', 'ri-pause-circle', 'paused'],
                                $state === 'reached' => ['danger', 'ri-forbid', 'capped'],
                                $unread && $budget !== null => ['secondary', 'ri-question', 'cap_unread'],
                                default => ['success', 'ri-checkbox-circle', 'running'],
                            };
                        @endphp
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-border px-4 py-3 last:border-b-0 {{ $cols }}" wire:key="provider-{{ $provider->ulid }}">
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
                                <x-bs-admin::badge :color="$ink" soft pill><x-bs-admin::icon :name="$icon" />{{ __('admin.aic.'.$word) }}</x-bs-admin::badge>
                            </div>
                            <div class="min-w-0 flex-auto tabular-nums" data-ai-spend>
                                <span class="sr-only">{{ __('admin.aic.col_spend') }}: </span>{{ $budget === null ? __('admin.aic.no_cap', ['spent' => $shown]) : $shown.' / '.AiMoney::usd($budget) }}
                                <div class="mt-1 h-2 overflow-hidden rounded bg-surface-hover" aria-hidden="true"><i @class(['block h-full rounded', 'bg-warning-base' => $state !== null, 'bg-primary-text' => $state === null]) style="width:{{ $budget === null || $spent === null ? 0 : min(100, $share($spent, $budget)) }}%"></i></div>
                            </div>
                            <div><x-bs-admin::badge :color="$ok ? 'success' : 'warning'" soft pill><x-bs-admin::icon :name="$ok ? 'ri-shield-check' : 'ri-shield-keyhole'" />{{ __($ok ? 'admin.aic.data_ok' : 'admin.aic.data_missing') }}</x-bs-admin::badge></div>
                            <div class="flex flex-wrap gap-1.5">
                                @if ($provider->status !== 'retired' && in_array($provider->driver, Probe::drivers(), true))
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="testProvider('{{ $provider->ulid }}')" :aria-label="__('admin.aic.pv_test').' '.$provider->name"><x-bs-admin::icon name="ri-plug" :class="$glyph" />{{ __('admin.aic.pv_test') }}</x-bs-admin::button>
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="editProvider('{{ $provider->ulid }}')" :aria-label="__('admin.aic.pv_edit').' '.$provider->name"><x-bs-admin::icon name="ri-pencil" :class="$glyph" />{{ __('admin.aic.pv_edit') }}</x-bs-admin::button>
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="{{ $paused ? 'resumeProvider' : 'pauseProvider' }}('{{ $provider->ulid }}')" :aria-label="__($paused ? 'admin.aic.pv_turn_on' : 'admin.aic.paused').' '.$provider->name"><x-bs-admin::icon :name="$paused ? 'ri-play-circle' : 'ri-pause-circle'" :class="$glyph" />{{ __($paused ? 'admin.aic.pv_turn_on' : 'admin.aic.paused') }}</x-bs-admin::button>
                                @endif
                            </div>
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
                                <div class="min-w-0 flex-[1_1_15rem] tabular-nums">{{ $priceText($price) }}@if ($price !== null)<p class="{{ $sub }}">{{ __('admin.aic.price_from', ['date' => $date($price->effective_from)]) }}</p>@endif
                                    {{-- in the price's own cell: beside the button it made the columns of its row narrower than the others' --}}
                                    @if ($next !== null)
                                        <x-bs-admin::badge class="mt-1" color="warning" soft pill><x-bs-admin::icon name="ri-calendar-event" />{{ __('admin.aic.price_next', ['date' => $date($next->effective_from)]) }}</x-bs-admin::badge>
                                    @endif
                                </div>
                                <div>
                                    @if ($manages)
                                        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="openPrice('{{ $channel->ulid }}')" :aria-label="__('admin.aic.pr_open').' '.$channel->model->display_name.' · '.$provider->name"><x-bs-admin::icon name="ri-price-tag-3" :class="$glyph" />{{ __('admin.aic.pr_open') }}</x-bs-admin::button>
                                    @endif
                                </div>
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
    @if ($manages && in_array($tab, [Access::PROVIDERS, Access::MODELS], true) && ! $failed && ! $empty)
        @include('admin::livewire.platform.ai.partials.'.($tab === Access::PROVIDERS ? 'provider' : 'price').'-dialog')
        <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :undo="$undo !== null ? 'undoPause' : null" :seq="$toastSeq" :sticky="$toastTone === 'warn'" />
    @endif
</div>
