{{-- Where an issued e-invoice is looked up, and its code to copy; the words that say it comes later until then.
     The link is the provider's, typed by staff: only an https address is opened. --}}
@php $url = is_string($inv['lookup_url']) && str_starts_with($inv['lookup_url'], 'https://') ? $inv['lookup_url'] : null; @endphp
@if ($url === null && $inv['lookup_code'] === null)
    <span class="text-small text-text-muted">{{ __('billing.mail.invoice_lookup_later') }}</span>
@else
    <div class="flex min-w-0 flex-col items-start gap-1">
        @if ($url !== null)
            <x-bs-admin::button :href="$url" :navigate="false" variant="outline" color="secondary" target="_blank" rel="noopener noreferrer">
                <x-bs-admin::icon name="ri-external-link" class="size-ic shrink-0" /> {{ __('billing.mail.invoice_lookup_button') }}
            </x-bs-admin::button>
        @endif
        @if ($inv['lookup_code'] !== null)
            @include('admin::livewire.settings.partials.billing-copy', ['label' => __('admin.bl.lookup_code'), 'value' => $inv['lookup_code'], 'copy' => $inv['lookup_code'], 'mono' => true, 'line' => false])
        @endif
    </div>
@endif
