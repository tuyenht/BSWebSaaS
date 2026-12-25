{{-- «Rút yêu cầu»: a replacement or an adjustment that will not be issued, with the reason why. --}}
<x-bs-admin::modal model="withdrawing" size="form" :title="__('admin.payments.inv_withdraw').($open === null ? '' : ' · '.$open['code'])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="withdraw">
    @if ($withdrawing && $invoice !== '')
        <div wire:key="inv-withdraw-{{ $invoice }}" class="flex flex-col gap-3.5">
            @include('admin::livewire.platform.payments.partials.invoice-about')
            @if ($open['can']['withdraw'] ?? false)
                <x-bs-admin::alert color="warning" icon="ri-error-warning" role="note">{{ __($open['why'] === '' ? 'admin.payments.inv_withdraw_check' : 'admin.payments.inv_withdraw_check_waiting') }}</x-bs-admin::alert>
            @endif
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-reason', 'model' => 'reason', 'type' => 'textarea', 'label' => __('admin.payments.inv_f_reason'), 'hint' => __('admin.payments.inv_f_reason_hint')])
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="withdraw" wire:loading.attr="disabled" wire:target="withdraw">
            <x-bs-admin::icon name="ri-arrow-go-back" class="size-4" wire:loading.remove wire:target="withdraw" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="withdraw" />
            {{ __('admin.payments.inv_withdraw') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
