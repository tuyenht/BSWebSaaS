{{-- «Bổ sung mã tra cứu»: the lookup code or the lookup link left out when the invoice was recorded. One that was there as the dialog opened ($given) is shown to read. --}}
<x-bs-admin::modal model="filling" size="form" :title="__('admin.payments.inv_fill').($record === null ? '' : ' · '.$record['series'].' '.$record['number'])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="fillLookup">
    @if ($filling && $invoice !== '')
        <div wire:key="inv-fill-{{ $invoice }}" class="flex flex-col gap-3.5">
            @include('admin::livewire.platform.payments.partials.invoice-about', ['open' => $record])
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-code', 'model' => 'lookupCode', 'label' => __('admin.payments.inv_f_code'), 'mono' => true, 'must' => false, 'fixed' => $given['code']])
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-url', 'model' => 'lookupUrl', 'label' => __('admin.payments.inv_f_url'), 'must' => false, 'fixed' => $given['url'], 'hint' => $given['url'] ? null : __('admin.payments.inv_f_url_hint')])
            <p class="m-0 text-small text-text-muted">{{ __('admin.payments.inv_fill_hint') }}</p>
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="fillLookup" wire:loading.attr="disabled" wire:target="fillLookup">
            <x-bs-admin::icon name="ri-check" class="size-4" wire:loading.remove wire:target="fillLookup" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="fillLookup" />
            {{ __('admin.payments.inv_fill_save') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
