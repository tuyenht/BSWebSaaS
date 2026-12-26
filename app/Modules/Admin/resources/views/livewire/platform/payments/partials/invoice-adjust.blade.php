{{-- «Yêu cầu hóa đơn điều chỉnh»: which way the amounts of an issued invoice move and by how much, or information only, whose amounts are 0. --}}
<x-bs-admin::modal model="adjusting" size="form" :title="__('admin.payments.inv_adjust').($record === null ? '' : ' · '.$record['series'].' '.$record['number'])"
    :close-label="__('admin.payments.close')" wire:loading.attr="aria-busy" wire:target="adjust">
    @if ($adjusting && $invoice !== '')
        <div wire:key="inv-adjust-{{ $invoice }}" class="flex flex-col gap-3.5">
            @include('admin::livewire.platform.payments.partials.invoice-failure')
            <fieldset class="m-0 flex min-w-0 flex-col border-0 p-0">
                <legend class="mb-1.5 p-0 text-body font-medium text-text-strong">{{ __('admin.payments.inv_f_direction') }} <span class="text-danger-text" aria-hidden="true">*</span></legend>
                @foreach (\App\Modules\Admin\Livewire\Platform\Payments\Invoices::DIRECTIONS as $value)
                    <label class="flex min-h-control cursor-pointer items-center gap-2 text-body text-text any-pointer-coarse:min-h-hit">
                        <input type="radio" name="inv-direction" value="{{ $value }}" wire:model="direction" class="tick-box">
                        <span>{{ __('admin.payments.inv_direction_'.$value) }}</span>
                    </label>
                @endforeach
            </fieldset>
            <div x-show="$wire.direction !== 'info'" @if ($direction === 'info') x-cloak @endif class="grid items-start gap-4 min-[600px]:grid-cols-2">
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-net', 'model' => 'net', 'label' => __('admin.payments.inv_f_net'), 'must' => false, 'digits' => true])
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-vat', 'model' => 'vat', 'label' => __('admin.payments.inv_f_vat'), 'must' => false, 'digits' => true])
            </div>
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'inv-note', 'model' => 'note', 'type' => 'textarea', 'label' => __('admin.payments.f_note'), 'must' => false, 'hint' => __('admin.payments.inv_f_note_hint')])
        </div>
    @endif

    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" wire:click="adjust" wire:loading.attr="disabled" wire:target="adjust">
            <x-bs-admin::icon name="ri-send-plane" class="size-4" wire:loading.remove wire:target="adjust" />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="adjust" />
            {{ __('admin.payments.inv_send') }}
        </x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
