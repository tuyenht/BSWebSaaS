{{-- «Nhập số hóa đơn» (board 5c): what Bkav shows for an invoice issued there by hand. A time later than now is the
     server's to refuse: the date field offers the whole of today, for the dialog may stay open while the invoice is issued. --}}
<x-bs-admin::modal model="issuing" size="form" :title="__('admin.payments.inv_issue').($open === null ? '' : ' · '.$open['code'])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="record">
    @if ($issuing && $invoice !== '')
        <div wire:key="inv-issue-{{ $invoice }}" class="flex flex-col gap-3.5">
            @include('admin::livewire.platform.payments.partials.invoice-about')
            {{-- the request keeps the buyer of the invoice it adjusts until staff change it --}}
            @if ($open['info'] ?? false)<p class="m-0 text-small text-text-muted">{{ __('admin.payments.inv_info_check') }}</p>@endif

            <div class="grid items-start gap-4 min-[600px]:grid-cols-2">
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-series', 'model' => 'series', 'label' => __('admin.payments.inv_f_series'), 'mono' => true])
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-number', 'model' => 'number', 'label' => __('admin.payments.inv_f_number'), 'mono' => true, 'digits' => true])
            </div>
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-issued', 'model' => 'issuedAt', 'type' => 'datetime-local', 'label' => __('admin.payments.inv_f_issued'),
                'latest' => now(\App\Modules\Admin\Livewire\Platform\Payments\Index::ZONE)->endOfDay()])
            <div class="grid items-start gap-4 min-[600px]:grid-cols-2">
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-code', 'model' => 'lookupCode', 'label' => __('admin.payments.inv_f_code'), 'mono' => true, 'must' => false])
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-url', 'model' => 'lookupUrl', 'label' => __('admin.payments.inv_f_url'), 'must' => false])
            </div>
            <p class="m-0 text-small text-text-muted">{{ __('admin.payments.inv_hint') }}</p>
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="record" wire:loading.attr="disabled" wire:target="record">
            <x-bs-admin::icon name="ri-check" class="size-4" wire:loading.remove wire:target="record" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="record" />
            {{ __('admin.payments.inv_save') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
