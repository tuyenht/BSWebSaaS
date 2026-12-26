{{-- At the head of an invoice dialog: why the last press changed nothing. --}}
@php
    use App\Modules\Billing\Exceptions\InvoiceRefused;

    [$tone, $sign] = match ($failure['reason']) {
        InvoiceRefused::NUMBER_TAKEN => ['danger', 'ri-file-copy-2'],
        InvoiceRefused::NOT_WRITTEN => ['danger', 'ri-tools'],
        InvoiceRefused::ALREADY_ISSUED => ['info', 'ri-checkbox-circle'],
        InvoiceRefused::NOTHING_TO_CORRECT => ['info', 'ri-information'],
        InvoiceRefused::WITHDRAWN, InvoiceRefused::CHANGED => ['warning', 'ri-error-warning'],
        InvoiceRefused::BUYER_FROZEN => ['warning', 'ri-lock'],
        default => ['danger', 'ri-error-warning'],
    };
@endphp
@if ($failure['text'] !== '')
    <x-bs-admin::alert id="inv-failure" tabindex="-1" :color="$tone" :icon="$sign">{{ $failure['text'] }}</x-bs-admin::alert>
@endif
