@php
    use App\Modules\Admin\Livewire\Platform\Payments\Index;
    use App\Modules\Billing\Support\PaymentDesk;
    use Illuminate\Support\Js;

    $most = fn (int $n): int|string => $n > PaymentDesk::COUNT_MAX ? PaymentDesk::COUNT_MAX.'+' : $n;
    $tabs = array_map(fn (string $key): array => ['key' => $key, 'label' => __('admin.payments.tab_'.$key),
        'count' => $failed || ! isset($counts[$key]) ? null : $most($counts[$key])], Index::TABS);
    $busy = ['setTab', 'search', 'retry'];
    $review = $tab === Index::REVIEW;
    $invoices = $tab === Index::INVOICES;
    $first = \Illuminate\Support\Number::format(PaymentDesk::PAGE * PaymentDesk::PAGES_MAX, locale: app()->getLocale());
@endphp
<div class="flex flex-col gap-4"
     x-on:payments-focus.window="setTimeout(() => document.getElementById($event.detail.id)?.focus(), 120)">
    <x-bs-admin::screen-head :title="__('admin.payments.title')" :crumb="[['label' => __('admin.payments.title')]]" :desc="__('admin.payments.desc')"
        :guide="$allowed ? \App\Modules\Admin\Support\Guide\ScreenGuide::print('payments', __('admin.payments.title')) : false" />

    @if (! $allowed)
        <x-bs-admin::alert color="warning" icon="ri-lock">{{ __('admin.payments.no_right') }}</x-bs-admin::alert>
    @else
        <x-bs-admin::count-tabs :tabs="$tabs" :active="$tab" action="setTab" :label="__('admin.payments.tabs_label')" panel="pay-panel" ids="pay-tab" data-guide="tabs" />

        @if (! $mayRecord)
            <x-bs-admin::alert color="info" icon="ri-eye" role="status">{{ __($support ? 'admin.payments.support_only_view' : ($invoices ? 'admin.payments.inv_read_only' : 'admin.payments.read_only')) }}</x-bs-admin::alert>
        @endif

        {{-- what the last recording did: there until the next one, and focused as it arrives, since the row it was opened from may be gone --}}
        @if ($results !== [])
            <div id="pay-result" tabindex="-1" class="flex flex-col gap-2 rounded" wire:key="pay-result-{{ $resultSeq }}">
                @foreach ($results as $r)
                    <x-bs-admin::alert :color="$r['color']" :icon="$r['icon']" role="status">@if ($r['lead'] !== '')<b>{{ $r['lead'] }}</b> @endif{{ $r['text'] }}</x-bs-admin::alert>
                @endforeach
            </div>
        @endif

        {{-- a request of the list that did not come back (bsListState): the words and «Thử lại» in place of the rows --}}
        <div id="pay-panel" role="tabpanel" aria-labelledby="pay-tab-{{ $tab }}" class="min-w-0" x-data="bsListState({{ Js::from([...$busy, 'loadMore']) }})">
            <template x-if="failed">
                <x-bs-admin::alert color="danger" icon="ri-wifi-off">
                    {{ __('admin.payments.load_failed') }}
                    <button type="button" x-on:click="retry()" class="hit-area inline-flex min-h-control items-center font-semibold underline any-pointer-coarse:min-h-hit">{{ __('admin.payments.retry') }}</button>
                </x-bs-admin::alert>
            </template>

            <div x-show="! failed" class="flex flex-col gap-4">
                @if ($invoices)
                    {{-- the tab's own component: it stays, with what it has open or says, when the counts above could not be read --}}
                    <div wire:loading.delay.short.flex wire:target="setTab" class="hidden flex-col gap-2" aria-hidden="true">
                        @for ($i = 0; $i < 3; $i++)
                            <div class="h-11 rounded bg-surface-hover"></div>
                        @endfor
                    </div>
                    <x-bs-admin::sr-live><span wire:loading.delay.short wire:target="setTab">{{ __('admin.list.loading') }}</span></x-bs-admin::sr-live>
                    <div wire:loading.delay.short.remove wire:target="setTab" class="min-w-0">
                        <livewire:admin.platform.payments.invoices wire:key="pay-invoices" />
                    </div>
                @elseif ($failed)
                    <x-bs-admin::alert color="danger" icon="ri-wifi-off">
                        {{ __('admin.payments.load_failed') }}
                        <button type="button" wire:click="retry" class="hit-area inline-flex min-h-control items-center font-semibold underline any-pointer-coarse:min-h-hit">{{ __('admin.payments.retry') }}</button>
                    </x-bs-admin::alert>
                @else
                    <x-bs-admin::card flush class="@container/pay min-w-0">
                        <h2 class="m-0 border-b border-border px-4 py-3 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __($tab === PaymentDesk::WAITING ? 'admin.payments.waiting_title' : 'admin.payments.tab_'.$tab) }}</h2>
                        <div class="flex flex-col gap-3 p-4">
                            @unless ($review)
                                <div class="min-w-0 text-body" data-guide="search">
                                    <x-bs-admin::search id="pay-search" :label="__('admin.payments.search_label')" :placeholder="__('admin.payments.search_hint')"
                                        maxlength="60" wire:model.live.debounce.400ms="search" />
                                </div>
                            @endunless

                            <div wire:loading.delay.short.flex wire:target="{{ implode(',', $busy) }}" class="hidden flex-col gap-2" aria-hidden="true">
                                @for ($i = 0; $i < 3; $i++)
                                    <div class="h-11 rounded bg-surface-hover"></div>
                                @endfor
                            </div>
                            <x-bs-admin::sr-live><span wire:loading.delay.short wire:target="{{ implode(',', [...$busy, 'loadMore']) }}">{{ __('admin.list.loading') }}</span></x-bs-admin::sr-live>

                            <div wire:loading.delay.short.remove wire:target="{{ implode(',', $busy) }}" class="min-w-0">
                                @include('admin::livewire.platform.payments.partials.'.($review ? 'review' : 'orders'))

                                @if ($rows !== [])
                                    <p class="m-0 mt-2.5 text-small text-text-muted">{{ __('admin.payments.newest_first') }}@if ($more) {{ __('admin.payments.scroll_more') }}@endif</p>
                                @endif
                                @if ($cut)
                                    {{-- «Cần xem lại» has no search: its older things come up as the newer ones are settled --}}
                                    <p class="m-0 mt-1 text-small text-text-muted">{{ __('admin.payments.list_cut', ['n' => $first]) }}@unless ($review) {{ __('admin.payments.list_cut_search') }}@endunless</p>
                                @endif
                                @if ($more)
                                    {{-- twenty rows more as the end of the list comes into sight; a new mark each time, so that it is seen again --}}
                                    <div x-data x-intersect.margin.200px="$wire.loadMore()" wire:key="pay-more-{{ $tab }}-{{ $pages }}" class="h-px" aria-hidden="true"></div>
                                @endif
                            </div>
                        </div>
                    </x-bs-admin::card>
                @endif
            </div>
        </div>

        @if ($mayRecord)
            @include('admin::livewire.platform.payments.partials.record')
            @include('admin::livewire.platform.payments.partials.settle')
            @include('admin::livewire.platform.payments.partials.buyer')
        @endif
    @endif
</div>
