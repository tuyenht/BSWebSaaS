{{-- The head of an invoice dialog: why the last press changed nothing, then which invoice it is ($open; null once there is none). --}}
@php
    use App\Modules\Admin\Livewire\Platform\Payments\Invoices;
    use App\Modules\Billing\Exceptions\InvoiceRefused;

    [$tone, $sign] = match ($failure['reason']) {
        InvoiceRefused::NUMBER_TAKEN => ['danger', 'ri-file-copy-2'],
        InvoiceRefused::NOT_WRITTEN => ['danger', 'ri-tools'],
        InvoiceRefused::ALREADY_ISSUED => ['info', 'ri-checkbox-circle'],
        Invoices::WITHDRAWN => ['warning', 'ri-error-warning'],
        default => ['danger', 'ri-error-warning'],
    };
@endphp
@if ($failure['text'] !== '')
    <x-bs-admin::alert id="inv-failure" tabindex="-1" :color="$tone" :icon="$sign">{{ $failure['text'] }}</x-bs-admin::alert>
@endif
@if ($open !== null)
    <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body [&_dd]:m-0 [&_dd]:text-text [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
        <dt>{{ __('admin.payments.inv_col_invoice') }}</dt><dd class="tabular-nums">{{ $open['kind'] }} · {{ $open['amount'] }}@if ($open['change'] !== '')<br><span class="text-small text-text-muted">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $open['change']])</span>@endif</dd>
        <dt>{{ __('admin.payments.inv_buyer') }}</dt><dd>{{ $open['buyer'] }}</dd>
    </dl>
@endif
