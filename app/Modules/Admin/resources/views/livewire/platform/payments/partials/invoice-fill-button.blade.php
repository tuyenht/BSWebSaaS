{{-- «Bổ sung mã tra cứu», the main button of the issued invoice $r while it has no lookup code. --}}
<x-bs-admin::button color="primary" wire:click="openFill('{{ $r['ulid'] }}')" :aria-label="__('admin.payments.inv_action_for', ['action' => __('admin.payments.inv_fill'), 'kind' => $r['kind'].' '.$r['number'], 'code' => $r['code']])">
    <x-bs-admin::icon name="ri-key-2" class="size-4" />{{ __('admin.payments.inv_fill') }}
</x-bs-admin::button>
