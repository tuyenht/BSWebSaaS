{{-- «Nhập số hóa đơn» for the withdrawn request $r, which Bkav issued after all; $wide: on a card. --}}
<x-bs-admin::button variant="outline" color="secondary" :class="$wide ? 'min-w-0 flex-1' : ''" wire:click="openIssue('{{ $r['ulid'] }}')" :aria-label="__('admin.payments.inv_action_for', ['action' => __('admin.payments.inv_issue'), 'kind' => $r['kind'], 'code' => $r['code']])">
    <x-bs-admin::icon name="ri-file-edit" class="size-4" />{{ __('admin.payments.inv_issue') }}
</x-bs-admin::button>
