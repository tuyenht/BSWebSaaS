{{-- What staff can do with the invoice $r that waits; $on: 'row' or 'card'. --}}
@include('admin::livewire.platform.payments.partials.invoice-menu', ['said' => __('admin.payments.inv_action_for', ['action' => __('admin.list.more'), 'kind' => $r['kind'], 'code' => $r['code']]),
    'title' => __('admin.payments.inv_action_for', ['action' => __('admin.actions'), 'kind' => $r['kind'], 'code' => $r['code']]), 'main' => 'invoice-actions', 'entries' => [['openBuyer', 'ri-user-settings', 'admin.payments.inv_buyer_edit', '']]])
