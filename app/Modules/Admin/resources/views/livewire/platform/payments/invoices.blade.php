@php
    use App\Modules\Billing\Support\PaymentDesk;
    use Illuminate\Support\Js;

    $most = \Illuminate\Support\Number::format(PaymentDesk::PAGE * PaymentDesk::PAGES_MAX, locale: app()->getLocale());
@endphp
{{-- The tab «Hóa đơn» (board 5a, 5b, 5e). A request of the list that did not come back (bsListState) gives the words and «Thử lại» in place of the rows. --}}
<div class="flex min-w-0 flex-col gap-4" x-data="bsListState({{ Js::from(['reload', 'loadMore']) }})">
    {{-- what the last action did: there until the next one, and focused as it arrives, since the row it was for may be gone --}}
    @if ($result['text'] !== '')
        <div id="inv-result" tabindex="-1" class="rounded" wire:key="inv-result-{{ $resultSeq }}">
            <x-bs-admin::alert :color="$result['color']" :icon="$result['icon']" role="status">{{ $result['text'] }}</x-bs-admin::alert>
        </div>
    @endif

    <template x-if="failed">
        <x-bs-admin::alert color="danger" icon="ri-wifi-off">
            {{ __('admin.payments.inv_load_failed') }}
            <button type="button" x-on:click="retry()" class="hit-area inline-flex min-h-control items-center font-semibold underline any-pointer-coarse:min-h-hit">{{ __('admin.payments.retry') }}</button>
        </x-bs-admin::alert>
    </template>

    <div x-show="! failed" class="min-w-0">
        @if ($failed)
            <x-bs-admin::alert color="danger" icon="ri-wifi-off">
                {{ __('admin.payments.inv_load_failed') }}
                <button type="button" wire:click="reload" class="hit-area inline-flex min-h-control items-center font-semibold underline any-pointer-coarse:min-h-hit">{{ __('admin.payments.retry') }}</button>
            </x-bs-admin::alert>
        @else
            <x-bs-admin::card flush class="@container/pay min-w-0">
                <h2 class="m-0 border-b border-border px-4 py-3 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.payments.inv_title') }}</h2>
                <div class="flex flex-col gap-3 p-4">
                    <div wire:loading.delay.short.flex wire:target="reload" class="hidden flex-col gap-2" aria-hidden="true">
                        @for ($i = 0; $i < 3; $i++)
                            <div class="h-11 rounded bg-surface-hover"></div>
                        @endfor
                    </div>
                    <x-bs-admin::sr-live><span wire:loading.delay.short wire:target="reload,loadMore">{{ __('admin.list.loading') }}</span></x-bs-admin::sr-live>

                    <div wire:loading.delay.short.remove wire:target="reload" class="min-w-0">
                        @include('admin::livewire.platform.payments.partials.invoice-rows')

                        @if ($rows !== [])
                            <p class="m-0 mt-2.5 text-small text-text-muted">{{ __('admin.payments.inv_oldest_first') }}@if ($more) {{ __('admin.payments.inv_scroll_more') }}@endif</p>
                        @endif
                        @if ($cut)
                            {{-- the newer ones come up as those above are issued --}}
                            <p class="m-0 mt-1 text-small text-text-muted">{{ __('admin.payments.inv_cut', ['n' => $most]) }}</p>
                        @endif
                        @if ($more)
                            {{-- twenty rows more as the end of the list comes into sight; a new mark each time, so that it is seen again --}}
                            <div x-data x-intersect.margin.200px="$wire.loadMore()" wire:key="inv-more-{{ $pages }}" class="h-px" aria-hidden="true"></div>
                        @endif
                    </div>
                </div>
            </x-bs-admin::card>
        @endif
    </div>

    @if ($mayWrite)
        @include('admin::livewire.platform.payments.partials.invoice-issue')
        @include('admin::livewire.platform.payments.partials.invoice-withdraw')
    @endif
</div>
