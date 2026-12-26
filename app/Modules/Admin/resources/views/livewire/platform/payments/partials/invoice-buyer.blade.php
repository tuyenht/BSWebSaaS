{{-- «Sửa thông tin xuất hóa đơn»: the buyer of one invoice not issued yet; the customer's own details stay as they are. Closing the form empties it on the server too. --}}
<x-bs-admin::modal model="rebuying" size="form" dismiss="closeBuyer" :title="$open === null ? __('admin.payments.buyer_edit') : __('admin.payments.buyer_title', ['code' => $open['code']])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="saveBuyer">
    @if ($rebuying && $invoice !== '')
        <div wire:key="inv-buyer-{{ $invoice }}" class="flex flex-col gap-3.5" x-data="{ get company() { return this.$wire.buyer?.buyer_kind === 'company'; } }">
            @include('admin::livewire.platform.payments.partials.invoice-about', ['stands' => true])
            @include('admin::livewire.platform.payments.partials.buyer-fields', ['form' => 'inv-buyer'])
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
