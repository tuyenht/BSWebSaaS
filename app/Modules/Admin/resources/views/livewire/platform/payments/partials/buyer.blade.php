{{-- «Sửa thông tin» (board 4f): the invoice details of the customer whose paid order has no invoice for want of them, as
     stored. Saving them requests that order's invoice. A person's invoice asks for no tax code or address. Closing the
     form empties it on the server too. --}}
<x-bs-admin::modal model="buyerOpen" size="form" dismiss="closeBuyer" :title="$fix === null ? __('admin.payments.buyer_edit') : __('admin.payments.buyer_title', ['code' => $fix['code']])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="saveBuyer">
    @if ($fix !== null)
        <div wire:key="pay-buyer-{{ $fix['key'] }}" class="flex flex-col gap-3.5" x-data="{ get company() { return this.$wire.buyer?.buyer_kind === 'company'; } }">
            @if ($unreadable)
                <x-bs-admin::alert color="warning" icon="ri-file-warning">{{ __('billing.invoice.refusal.account_unreadable') }}</x-bs-admin::alert>
            @endif
            @include('admin::livewire.platform.payments.partials.buyer-fields', ['form' => 'pay-buyer'])

            @if ($failure['text'] !== '')
                <x-bs-admin::alert id="pay-failure" tabindex="-1" color="danger" icon="ri-error-warning">{{ $failure['text'] }}</x-bs-admin::alert>
            @endif
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="saveBuyer" wire:loading.attr="disabled" wire:target="saveBuyer">
            <x-bs-admin::icon name="ri-save" class="size-4" wire:loading.remove wire:target="saveBuyer" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="saveBuyer" />
            <span wire:loading.remove wire:target="saveBuyer">{{ __('admin.bl.save') }}</span><span wire:loading wire:target="saveBuyer">{{ __('admin.bl.saving') }}</span>
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
