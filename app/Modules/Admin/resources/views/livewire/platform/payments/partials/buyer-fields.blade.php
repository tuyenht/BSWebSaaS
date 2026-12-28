{{-- Who an invoice is made out to, held in `buyer` (Support\Billing\BuyerForm), inside an element whose Alpine data knows
     `company`. $form: what the ids of its fields start with. A person's invoice asks for no tax code or address. --}}
@php $wrong = $errors->first('buyer.buyer_kind'); @endphp
<fieldset class="m-0 min-w-0 border-0 p-0" @if ($wrong !== '') aria-describedby="{{ $form }}-kind-e" @endif>
    <legend class="mb-1.5 p-0 text-body font-medium text-text-strong">{{ __('admin.bl.buyer_kind') }} <span class="text-danger-text" aria-hidden="true">*</span></legend>
    <div class="inline-flex max-w-full overflow-hidden rounded border border-border-input">
        @foreach (['person', 'company'] as $kind)
            <label class="flex min-h-control cursor-pointer items-center gap-1.5 px-3.5 py-1.5 text-body text-text any-pointer-coarse:min-h-hit has-[:checked]:bg-primary has-[:checked]:text-white has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-4 has-[:focus-visible]:outline-current">
                <input type="radio" name="{{ $form }}-kind" value="{{ $kind }}" wire:model="buyer.buyer_kind" class="peer sr-only" @if ($loop->first) id="{{ $form }}-kind" @endif>
                <x-bs-admin::icon name="ri-check" class="size-ic hidden shrink-0 peer-checked:block" />
                {{ __('admin.bl.kind_'.$kind) }}
            </label>
        @endforeach
    </div>
    @if ($wrong !== '') <x-bs-admin::field-error id="{{ $form }}-kind-e" class="mt-1.5">{{ $wrong }}</x-bs-admin::field-error> @endif
</fieldset>
@include('admin::livewire.platform.payments.partials.field', ['id' => $form.'-name', 'model' => 'buyer.buyer_name', 'type' => 'text', 'label' => __('admin.bl.buyer_name'), 'hint' => __('admin.bl.buyer_name_hint')])
<div class="grid items-start gap-3.5" :class="company && 'min-[600px]:grid-cols-2'">
    <div x-show="company" class="min-w-0">
        @include('admin::livewire.platform.payments.partials.field', ['id' => $form.'-tax', 'model' => 'buyer.tax_code', 'type' => 'text', 'label' => __('admin.bl.tax_code'), 'hint' => null, 'mono' => true, 'digits' => true])
    </div>
    @include('admin::livewire.platform.payments.partials.field', ['id' => $form.'-email', 'model' => 'buyer.invoice_email', 'type' => 'email', 'label' => __('admin.bl.invoice_email'), 'hint' => null])
</div>
<div x-show="company">
    @include('admin::livewire.platform.payments.partials.field', ['id' => $form.'-address', 'model' => 'buyer.address', 'type' => 'text', 'label' => __('admin.bl.address'), 'hint' => null])
</div>
