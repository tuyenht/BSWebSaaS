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
            @php $wrong = $errors->first('buyer.buyer_kind'); @endphp
            <fieldset class="m-0 min-w-0 border-0 p-0" @if ($wrong !== '') aria-describedby="pay-buyer-kind-e" @endif>
                <legend class="mb-1.5 p-0 text-body font-medium text-text-strong">{{ __('admin.bl.buyer_kind') }} <span class="text-danger-text" aria-hidden="true">*</span></legend>
                <div class="inline-flex max-w-full overflow-hidden rounded border border-border-input">
                    @foreach (['person', 'company'] as $kind)
                        <label class="flex min-h-control cursor-pointer items-center gap-1.5 px-3.5 py-1.5 text-body text-text any-pointer-coarse:min-h-hit has-[:checked]:bg-primary has-[:checked]:text-white has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-4 has-[:focus-visible]:outline-current">
                            <input type="radio" name="pay-buyer-kind" value="{{ $kind }}" wire:model="buyer.buyer_kind" class="peer sr-only" @if ($loop->first) id="pay-buyer-kind" @endif>
                            <x-bs-admin::icon name="ri-check" class="size-ic hidden shrink-0 peer-checked:block" />
                            {{ __('admin.bl.kind_'.$kind) }}
                        </label>
                    @endforeach
                </div>
                @if ($wrong !== '') <x-bs-admin::field-error id="pay-buyer-kind-e" class="mt-1.5">{{ $wrong }}</x-bs-admin::field-error> @endif
            </fieldset>
            @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-buyer-name', 'model' => 'buyer.buyer_name', 'type' => 'text', 'label' => __('admin.bl.buyer_name'), 'hint' => __('admin.bl.buyer_name_hint')])
            <div class="grid items-start gap-3.5" :class="company && 'min-[600px]:grid-cols-2'">
                <div x-show="company" class="min-w-0">
                    @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-buyer-tax', 'model' => 'buyer.tax_code', 'type' => 'text', 'label' => __('admin.bl.tax_code'), 'hint' => null, 'mono' => true, 'digits' => true])
                </div>
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-buyer-email', 'model' => 'buyer.invoice_email', 'type' => 'email', 'label' => __('admin.bl.invoice_email'), 'hint' => null])
            </div>
            <div x-show="company">
                @include('admin::livewire.platform.payments.partials.field', ['id' => 'pay-buyer-address', 'model' => 'buyer.address', 'type' => 'text', 'label' => __('admin.bl.address'), 'hint' => null])
            </div>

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
