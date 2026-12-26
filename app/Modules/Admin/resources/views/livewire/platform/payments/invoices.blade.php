@php
    use App\Modules\Admin\Livewire\Platform\Payments\Invoices;
    use App\Modules\Billing\Support\PaymentDesk;
    use Illuminate\Support\Js;

    $most = \Illuminate\Support\Number::format(PaymentDesk::PAGE * PaymentDesk::PAGES_MAX, locale: app()->getLocale());
    $tabs = array_map(fn (string $key): array => ['key' => $key, 'label' => __('admin.payments.inv_group_'.$key),
        'count' => $key === Invoices::WAITING ? $count : null, 'cap' => PaymentDesk::COUNT_MAX], Invoices::GROUPS);
    $waiting = $group === Invoices::WAITING;
    $issued = $group === Invoices::ISSUED;
    // what puts other rows in place of these
    $busy = ['group', 'search', 'clearSearch', 'reload'];
    // how many a search found, for a screen reader; what it did not find stands in the list as well
    $heard = match (true) {
        $found === '' || $failed => '',
        $rows === [] => __('admin.payments.inv_not_found', ['q' => $found]),
        default => trans_choice('admin.payments.inv_found', count($rows), ['n' => count($rows).($more || $cut ? '+' : ''), 'q' => $found]),
    };
@endphp
{{-- The tab «Hóa đơn» (board 5a, 5b, 5e, 5f, 5g, 5k, 5n). A request of the list that did not come back (bsListState) gives the words and «Thử lại» in place of the rows; the groups stay. --}}
<div class="flex min-w-0 flex-col gap-4" x-data="bsListState({{ Js::from([...$busy, 'loadMore']) }})">
    {{-- what the last action did: there until the next one, and focused as it arrives, since the row it was for may be gone --}}
    @if ($result['text'] !== '')
        <div id="inv-result" tabindex="-1" class="rounded" wire:key="inv-result-{{ $resultSeq }}">
            <x-bs-admin::alert :color="$result['color']" :icon="$result['icon']" role="status">{{ $result['text'] }}</x-bs-admin::alert>
        </div>
    @endif

    <x-bs-admin::card flush class="@container/pay min-w-0">
        <div class="flex min-w-0 flex-col gap-3 px-4 pt-3 @min-[60rem]/pay:flex-row @min-[60rem]/pay:items-center @min-[60rem]/pay:justify-between">
            <x-bs-admin::kind-tabs :tabs="$tabs" :active="$group" model="group" panel="inv-panel" :label="__('admin.payments.inv_groups')" framed />
            @if ($issued)
                <div class="min-w-0 text-body @min-[60rem]/pay:w-80" wire:key="inv-search-box">
                    <x-bs-admin::search id="inv-search" :label="__('admin.payments.inv_search')" maxlength="60" wire:model.live.debounce.400ms="search"
                        :clear-label="__('admin.payments.inv_search_clear')" clear-action="clearSearch" :clear-on="$search !== ''" />
                </div>
            @endif
        </div>

        <div id="inv-panel" role="tabpanel" aria-labelledby="inv-panel-tab-{{ $group }}" class="min-w-0">
            <template x-if="failed">
                <div class="p-4">
                    <x-bs-admin::alert color="danger" icon="ri-wifi-off">
                        {{ __('admin.payments.inv_load_failed') }}
                        <button type="button" x-on:click="retry()" class="hit-area inline-flex min-h-control items-center font-semibold underline any-pointer-coarse:min-h-hit">{{ __('admin.payments.retry') }}</button>
                    </x-bs-admin::alert>
                </div>
            </template>

            <div x-show="! failed" class="min-w-0">
                <h2 @class(['m-0 border-b border-border px-4 py-3 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong' => $waiting, 'sr-only' => ! $waiting])>{{ __($waiting ? 'admin.payments.inv_title' : 'admin.payments.inv_group_'.$group) }}</h2>
                <div class="flex flex-col gap-3 p-4">
                    @if ($failed)
                        <x-bs-admin::alert color="danger" icon="ri-wifi-off">
                            {{ __('admin.payments.inv_load_failed') }}
                            <button type="button" wire:click="reload" class="hit-area inline-flex min-h-control items-center font-semibold underline any-pointer-coarse:min-h-hit">{{ __('admin.payments.retry') }}</button>
                        </x-bs-admin::alert>
                    @else
                        <div wire:loading.delay.short.flex wire:target="{{ implode(',', $busy) }}" class="hidden flex-col gap-2" aria-hidden="true">
                            @for ($i = 0; $i < 3; $i++)
                                <div class="h-11 rounded bg-surface-hover"></div>
                            @endfor
                        </div>
                        <x-bs-admin::sr-live><span wire:loading.delay.short wire:target="{{ implode(',', [...$busy, 'loadMore']) }}">{{ __('admin.list.loading') }}</span></x-bs-admin::sr-live>

                        <div wire:loading.delay.short.remove wire:target="{{ implode(',', $busy) }}" wire:key="inv-list-{{ $group }}" class="min-w-0">
                            @include('admin::livewire.platform.payments.partials.invoice-'.($waiting ? 'rows' : $group))

                            @if ($waiting && $rows !== [])
                                <p class="m-0 mt-2.5 text-small text-text-muted">{{ __('admin.payments.inv_oldest_first') }}@if ($more) {{ __('admin.payments.inv_scroll_more') }}@endif</p>
                            @endif
                            @if ($cut)
                                {{-- the older of the waiting ones go first, so the newer come up; an issued one is found by the search --}}
                                <p class="m-0 mt-1 text-small text-text-muted">{{ __($waiting ? 'admin.payments.inv_cut' : 'admin.payments.inv_cut_newest', ['n' => $most]) }}@if ($issued) {{ __('admin.payments.inv_cut_search') }}@endif</p>
                            @endif
                            @if ($more && $waiting)
                                {{-- twenty rows more as the end of the list comes into sight; a new mark each time, so that it is seen again --}}
                                <div x-data x-intersect.margin.200px="$wire.loadMore()" wire:key="inv-more-{{ $pages }}" class="h-px" aria-hidden="true"></div>
                            @elseif ($more)
                                <div class="mt-3 flex justify-center">
                                    <x-bs-admin::button variant="outline" color="secondary" class="w-full @min-[60rem]/pay:w-auto" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">
                                        <x-bs-admin::icon name="ri-arrow-down" class="size-4" />{{ __('admin.bl.inv_more') }}
                                    </x-bs-admin::button>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
        @if ($issued)
            <x-bs-admin::sr-live wire:key="inv-heard">{{ $heard }}</x-bs-admin::sr-live>
        @endif
    </x-bs-admin::card>

    @if ($mayWrite)
        @include('admin::livewire.platform.payments.partials.invoice-issue')
        @include('admin::livewire.platform.payments.partials.invoice-withdraw')
        @include('admin::livewire.platform.payments.partials.invoice-fill')
        @include('admin::livewire.platform.payments.partials.invoice-correct')
        @include('admin::livewire.platform.payments.partials.invoice-buyer')
        @include('admin::livewire.platform.payments.partials.invoice-adjust')
        @include('admin::livewire.platform.payments.partials.invoice-replace')
    @endif
</div>
