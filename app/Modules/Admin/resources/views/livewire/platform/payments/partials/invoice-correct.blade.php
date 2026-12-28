{{-- «Sửa thông tin đã nhập»: what staff typed for an issued invoice, put right once. --}}
<x-bs-admin::modal model="correcting" size="form" :title="__('admin.payments.inv_correct').($record === null ? '' : ' · '.$record['series'].' '.$record['number'])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="correct">
    @if ($correcting && $invoice !== '')
        <div wire:key="inv-correct-{{ $invoice }}" class="flex flex-col gap-3.5">
            @include('admin::livewire.platform.payments.partials.invoice-failure')
            <x-bs-admin::alert color="warning" icon="ri-error-warning" role="note">{{ __('admin.payments.inv_correct_once') }}</x-bs-admin::alert>
            <div class="grid items-start gap-4 min-[600px]:grid-cols-2">
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-series', 'model' => 'series', 'label' => __('admin.payments.inv_f_series'), 'mono' => true])
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-number', 'model' => 'number', 'label' => __('admin.payments.inv_f_number'), 'mono' => true, 'digits' => true])
            </div>
            <div class="grid items-start gap-4 min-[600px]:grid-cols-2">
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-code', 'model' => 'lookupCode', 'label' => __('admin.payments.inv_f_code'), 'mono' => true, 'must' => false])
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-url', 'model' => 'lookupUrl', 'label' => __('admin.payments.inv_f_url'), 'must' => false])
            </div>
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="correct" wire:loading.attr="disabled" wire:target="correct">
            <x-bs-admin::icon name="ri-save" class="size-4" wire:loading.remove wire:target="correct" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="correct" />
            {{ __('admin.payments.inv_correct_save') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
