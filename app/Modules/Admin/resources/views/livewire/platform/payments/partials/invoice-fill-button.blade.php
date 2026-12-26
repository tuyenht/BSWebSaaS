{{-- «Bổ sung mã tra cứu», the main button of the issued invoice $r while it has no lookup code; on a card ($wide) its words wrap where they do not fit on one line. --}}
<x-bs-admin::button color="primary" :class="$wide ? 'min-w-0 shrink text-balance' : ''" wire:click="openFill('{{ $r['ulid'] }}')" :aria-label="__('admin.payments.inv_action_for', ['action' => __('admin.payments.inv_fill'), 'kind' => $r['kind'].' '.$r['number'], 'code' => $r['code']])">
    <x-bs-admin::icon name="ri-key-2" class="size-4 shrink-0" />{{ __('admin.payments.inv_fill') }}
</x-bs-admin::button>
