@php
    // «Kết quả tìm kiếm» (design board c-ket-qua-tim-kiem, inside the Shell: no padding or width of its own), one view
    // for the website admin's page and the console's; the words that differ come from the page (ShowsSearchResults).
    // The keys (↑ ↓ between the field and the rows, Esc back to the field / clears it) are Alpine.data
    // 'bsSearchPage' (resources/js/admin-search-page.js), started by the lazy loader; without it the page
    // still works by Tab and Enter. A search that does not come back shows the board's «Chưa tìm được»
    // with «Thử lại» (bsListState), and what was typed stays in the field. Past the per-minute limit the board's
    // «Tìm hơi nhanh — đợi một chút» shows instead of the filters, the total and the rows, with the real limit
    // and the limiter's seconds counting down (Alpine.data 'bsSearchWait'); at 0 the page searches again.
    $busy = ['q', 'pickType', 'pickLang', 'clearFilters', 'searchAgain'];
    $chip = 'inline-flex min-h-control min-w-control any-pointer-coarse:min-h-hit any-pointer-coarse:min-w-hit items-center justify-center gap-1.5 whitespace-nowrap rounded-full border px-3 text-small transition-colors';
    $chipOff = 'border-border-input bg-surface text-text hover:bg-surface-hover';
    $chipOn = 'border-transparent bg-primary font-semibold text-white';
    // the words typed, marked in a row's title (only escaped text goes between the tags)
    $mark = 'rounded-xs bg-[color-mix(in_srgb,var(--color-warning-base)_35%,var(--color-surface))] px-px text-inherit';
@endphp
<div class="@container/ks flex flex-col gap-4" data-ks>
    <header class="min-w-0">
        <h1 class="text-title font-semibold leading-[1.4] text-text-strong">{{ __('admin.search_page.title') }}</h1>
        <p class="mt-1 text-body text-text-muted [text-wrap:pretty]">{{ $desc }}</p>
    </header>

    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <div class="min-w-0 flex-[1_1_20rem]">
            <x-bs-admin::search :label="__('admin.search_page.label')" :placeholder="$placeholder"
                                id="ks-q" data-ks-q maxlength="{{ \App\Modules\Admin\Support\Search\SearchQuery::MAX_LENGTH }}"
                                wire:model.live.debounce.300ms="q" />
        </div>
        <span class="text-caption text-text-muted any-pointer-coarse:hidden" aria-hidden="true">{{ __('admin.search_page.keys') }}</span>
    </div>
    <div hidden x-ignore wire:ignore.self data-bs-lazy="bsSearchPage" x-data="bsSearchPage" x-on:keydown.window="key($event)" x-on:ks-focus-new.window="focusNew()"></div>

    {{-- one live region, always there (outside what is redrawn while searching): the count is read out on the first search too --}}
    <x-bs-admin::sr-live data-ks-live>{{ $searched && ! $limited ? $sum : '' }}</x-bs-admin::sr-live>

    <div class="flex flex-col gap-4" x-data="bsListState({{ \Illuminate\Support\Js::from([...$busy, 'showMore', '$refresh']) }})">
        <div class="flex flex-col gap-4" x-show="! failed" wire:loading.delay.short.remove wire:target="{{ implode(',', $busy) }}">
            @if ($searched && ! $limited)
                <div class="flex flex-col gap-2">
                    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('admin.search_page.type_group') }}">
                        <span class="text-small text-text-muted min-w-18 @max-[37.4375rem]/ks:w-full @max-[37.4375rem]/ks:min-w-0">{{ __('admin.search_page.type_label') }}</span>
                        @foreach ($typeChips as $c)
                            @php $on = $c['key'] === $type; @endphp
                            <button type="button" aria-pressed="{{ $on ? 'true' : 'false' }}" wire:click="pickType(@js($c['key']))"
                                    @class([$chip, $on ? $chipOn : $chipOff])>{{ $c['label'] }} <b class="font-semibold">{{ $c['n'] }}</b></button>
                        @endforeach
                    </div>
                    @if ($languages !== [])
                        <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('admin.search_page.lang_group') }}">
                            <span class="text-small text-text-muted min-w-18 @max-[37.4375rem]/ks:w-full @max-[37.4375rem]/ks:min-w-0">{{ __('admin.search_page.lang_label') }}</span>
                            @foreach (['', ...$languages] as $code)
                                @php
                                    $on = $code === $lang;
                                    $name = $code === '' ? __('admin.search_page.lang_all') : \App\Modules\Admin\Support\LangName::short($code);
                                @endphp
                                <button type="button" aria-pressed="{{ $on ? 'true' : 'false' }}" wire:click="pickLang(@js($code))"
                                        title="{{ $code === '' ? __('admin.search_page.lang_all') : __('admin.search_page.lang_only', ['lang' => $name]) }}"
                                        @class([$chip, $on ? $chipOn : $chipOff])>{{ $name }}</button>
                            @endforeach
                        </div>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-small text-text-muted">
                    <span>{{ $sum }}</span>
                    @if ($filtered)
                        <x-bs-admin::button variant="ghost" size="sm" wire:click="clearFilters">
                            <x-bs-admin::icon name="ri-filter-off" class="size-ic" /><span>{{ __('admin.search_page.clear') }}</span>
                        </x-bs-admin::button>
                    @endif
                </div>
            @endif

            @if ($limited)
                @php
                    // the line and the button follow the countdown: one text for 1 second, one for the rest (__N__)
                    $per = \App\Modules\Admin\Http\Controllers\QuickSearchController::PER_MINUTE;
                    $waitLine = [trans_choice('admin.search_page.limit_text', 1, ['seconds' => 1, 'limit' => $per]), trans_choice('admin.search_page.limit_text', 2, ['seconds' => '__N__', 'limit' => $per])];
                    $waitButton = [trans_choice('admin.search_page.limit_button', 1, ['seconds' => 1]), trans_choice('admin.search_page.limit_button', 2, ['seconds' => '__N__'])];
                @endphp
                {{-- a new key on every drawing: the countdown starts again from the limiter's own seconds --}}
                <div x-ignore wire:ignore.self data-bs-lazy="bsSearchWait" x-data="bsSearchWait({{ $wait }})" wire:key="ks-wait-{{ $wait }}-{{ \Illuminate\Support\Str::random(6) }}">
                    <x-bs-admin::state-card state="limit" icon="ri-timer" :title="__('admin.search_page.limit_title')" data-ks-state="limit">
                        <p aria-live="off" x-text="say({{ \Illuminate\Support\Js::from($waitLine) }})">{{ trans_choice('admin.search_page.limit_text', $wait, ['seconds' => $wait, 'limit' => $per]) }}</p>
                        <x-slot:actions>
                            <x-bs-admin::button variant="outline" color="secondary" aria-disabled="true" data-ks-wait>
                                <x-bs-admin::icon name="ri-time" class="size-ic" /><span aria-live="off" x-text="say({{ \Illuminate\Support\Js::from($waitButton) }})">{{ trans_choice('admin.search_page.limit_button', $wait, ['seconds' => $wait]) }}</span>
                            </x-bs-admin::button>
                        </x-slot:actions>
                    </x-bs-admin::state-card>
                </div>
            @elseif (! $searched)
                <x-bs-admin::state-card state="empty" icon="ri-search-2" :title="__('admin.search_page.start_title')" data-ks-state="start">
                    <p>{{ $startText }}</p>
                </x-bs-admin::state-card>
            @elseif ($shown === [])
                <x-bs-admin::state-card state="empty" icon="ri-search-eye" :title="__('admin.search_page.none_title', ['q' => $words])" data-ks-state="none">
                    <p>{{ $hint ?? ($filtered ? __('admin.search_page.none_filtered') : __('admin.search_page.none_text')) }}</p>
                    @if ($filtered)
                        <x-slot:actions>
                            <x-bs-admin::button variant="outline" color="secondary" wire:click="clearFilters">
                                <x-bs-admin::icon name="ri-filter-off" class="size-ic" /><span>{{ __('admin.search_page.clear') }}</span>
                            </x-bs-admin::button>
                        </x-slot:actions>
                    @endif
                </x-bs-admin::state-card>
            @else
                @if ($hint !== null)
                    <p role="note" data-ks-hint class="m-0 flex items-start gap-1.5 rounded-md border border-border bg-surface px-3 py-2 text-text-muted [overflow-wrap:anywhere]">
                        <x-bs-admin::icon name="ri-information" class="mt-0.5 size-ic shrink-0" /><span>{{ $hint }}</span>
                    </p>
                @endif
                @foreach ($shown as $g)
                    <section class="overflow-hidden rounded-md border border-border bg-surface shadow-card" aria-labelledby="{{ $g['id'] }}" wire:key="{{ $g['id'] }}">
                        <div class="flex items-center gap-2 border-b border-border px-4 py-2.5 @max-[37.4375rem]/ks:px-3">
                            <x-bs-admin::icon :name="$g['icon']" class="size-[calc(1.125rem+var(--user-text-boost))] shrink-0 text-primary-text" />
                            <h2 id="{{ $g['id'] }}" class="m-0 text-[calc(0.9375rem+var(--user-text-boost))] font-semibold leading-[1.4] text-text-strong">{{ $g['label'] }}</h2>
                            <span class="text-caption text-text-muted">{{ $g['count'] }}</span>
                        </div>
                        <ul class="m-0 list-none p-0 [&>li+li]:border-t [&>li+li]:border-border">
                            @foreach ($g['rows'] as $r)
                                <li wire:key="{{ $g['id'] }}-r{{ $loop->index }}">
                                    <a href="{{ $r['url'] }}" wire:navigate data-ks-row @if ($g['focusAt'] === $loop->index) data-ks-new @endif
                                       class="grid min-h-14 w-full grid-cols-[2rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 px-4 py-2 text-inherit no-underline hover:bg-surface-hover hover:no-underline @max-[37.4375rem]/ks:grid-cols-[2rem_minmax(0,1fr)] @max-[37.4375rem]/ks:px-3">
                                        <span class="flex size-8 items-center justify-center rounded-md bg-[color-mix(in_srgb,var(--color-primary-text)_10%,var(--color-surface))] text-primary-text" aria-hidden="true">
                                            <x-bs-admin::icon :name="$r['icon']" class="size-[calc(1rem+var(--user-text-boost))]" />
                                        </span>
                                        <span class="min-w-0">
                                            <span class="block font-semibold text-text-strong [overflow-wrap:anywhere]">{!! implode('', array_map(static fn (array $p): string => $p['hit'] ? '<mark class="'.$mark.'">'.e($p['s']).'</mark>' : e($p['s']), $r['parts'])) !!}</span>
                                            <span class="block text-small text-text-muted [overflow-wrap:anywhere]">{{ $r['meta'] }}</span>
                                        </span>
                                        @if ($r['statusText'] !== null)
                                            <span class="@max-[37.4375rem]/ks:col-start-2 @max-[37.4375rem]/ks:justify-self-start">
                                                <x-bs-admin::status-pill :status="$r['status']">{{ $r['statusText'] }}</x-bs-admin::status-pill>
                                            </span>
                                        @endif
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                        @if ($g['more'] !== null)
                            <button type="button" wire:click="showMore(@js($g['key']))" wire:loading.attr="aria-busy" wire:target="showMore(@js($g['key']))"
                                    class="flex min-h-control any-pointer-coarse:min-h-hit w-full items-center justify-center gap-1.5 border-0 border-t border-border bg-transparent font-medium text-primary-text hover:bg-[color-mix(in_srgb,var(--color-primary-text)_6%,transparent)]">
                                <span>{{ $g['more'] }}</span><x-bs-admin::icon name="ri-arrow-down-s" class="size-ic" />
                            </button>
                        @endif
                    </section>
                @endforeach
            @endif
        </div>

        <div wire:loading.delay.short.block wire:target="{{ implode(',', $busy) }}" class="hidden overflow-hidden rounded-md border border-border bg-surface shadow-card"
             aria-busy="true" data-ks-state="loading">
            <div class="flex items-center border-b border-border px-4 py-2.5"><span class="text-caption text-text-muted">{{ __('admin.search_page.searching') }}</span></div>
            @foreach (['w-3/5', 'w-3/4', 'w-1/2'] as $w)
                <div class="grid grid-cols-[2rem_minmax(0,1fr)] items-center gap-3 px-4 py-3" aria-hidden="true">
                    <span class="block size-8 rounded-md bg-[color-mix(in_srgb,var(--color-text-muted)_14%,transparent)]"></span>
                    <span class="block h-3 rounded-sm bg-[color-mix(in_srgb,var(--color-text-muted)_14%,transparent)] {{ $w }}"></span>
                </div>
            @endforeach
        </div>

        <template x-if="failed">
            <x-bs-admin::state-card state="error" icon="ri-wifi-off" :title="__('admin.search_page.error_title')" data-ks-state="error">
                <p>{{ __('admin.search_page.error_text') }}</p>
                <x-slot:actions>
                    <x-bs-admin::button color="primary" x-on:click="retry()">
                        <x-bs-admin::icon name="ri-refresh" class="size-ic" /><span>{{ __('admin.search_page.retry') }}</span>
                    </x-bs-admin::button>
                </x-slot:actions>
            </x-bs-admin::state-card>
        </template>
    </div>
</div>
