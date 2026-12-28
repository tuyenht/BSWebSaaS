{{-- «Yêu cầu hóa đơn thay thế»: the order's totals billed again, made out to the same buyer, with a note of why. --}}
<x-bs-admin::modal model="replacing" size="form" :title="__('admin.payments.inv_replace').($record === null ? '' : ' · '.$record['series'].' '.$record['number'])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="replace">
    @if ($replacing && $invoice !== '')
        <div wire:key="inv-replace-{{ $invoice }}" class="flex flex-col gap-3.5">
            @include('admin::livewire.platform.payments.partials.invoice-failure')
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-note', 'model' => 'note', 'type' => 'textarea', 'label' => __('admin.payments.f_note'), 'must' => false, 'hint' => __('admin.payments.inv_replace_note_hint')])
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="replace" wire:loading.attr="disabled" wire:target="replace">
            <x-bs-admin::icon name="ri-send-plane" class="size-4" wire:loading.remove wire:target="replace" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="replace" />
            {{ __('admin.payments.inv_send') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
