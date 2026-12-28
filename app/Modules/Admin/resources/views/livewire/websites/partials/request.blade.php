{{-- The payment request of the order: read here, and the one thing the browser prints or keeps as a PDF (admin-print.css). Asked again like the order itself, so a paid one does not stay. --}}
@php
    use App\Modules\Admin\Support\Billing\OrderText;
    $says = $due->request;
    $pairs = 'm-0 grid grid-cols-[fit-content(45%)_minmax(0,1fr)] gap-x-3 gap-y-1.5 text-body';
    $row = 'flex items-baseline justify-between gap-3 px-3 py-2';
    $value = 'm-0 font-semibold text-text-strong [overflow-wrap:anywhere]';
@endphp
@include('admin::livewire.websites.partials.ask', ['every' => 30000])
<div class="flex flex-wrap items-center gap-2">
    <x-bs-admin::button variant="outline" color="secondary" wire:click="closeSheet" wire:loading.attr="disabled" wire:target="closeSheet"><x-bs-admin::icon name="ri-arrow-left" class="size-ic shrink-0" /> {{ __('admin.back') }}</x-bs-admin::button>
    {{-- off and busy until the script and the look of the paper are there --}}
    <div x-ignore wire:ignore.self wire:key="nw-print" data-bs-lazy="bsPrintSheet" data-bs-lazy-keep x-data="bsPrintSheet" class="min-w-0">
        @include('admin::livewire.websites.partials.lost')
        <x-bs-admin::button color="primary" data-bs-lazy-wait disabled x-bind:disabled="false" aria-busy="true" x-bind:aria-busy="null" x-on:click="print()" data-nw-print><x-bs-admin::icon name="ri-printer" class="size-ic shrink-0" /> {{ __('admin.nw.sheet_print') }}</x-bs-admin::button>
    </div>
    <span class="{{ $hint }} min-w-0 flex-[1_1_16.25rem]">{{ __('admin.nw.sheet_print_hint') }}</span>
</div>
<div class="{{ $card }} w-full max-w-[50rem]" data-print-sheet data-nw-sheet>
    <div class="{{ $body }}">
        <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __('admin.nw.sheet_title', ['code' => $due->code]) }}</h2>
        <p class="{{ $hint }}">{{ __('admin.nw.sheet_dates', ['made' => OrderText::day($says->madeAt), 'time' => OrderText::time($due->expiresAt), 'day' => OrderText::day($due->expiresAt)]) }} · {{ __('admin.nw.sheet_no_invoice') }}</p>
        <dl class="{{ $pairs }}">
            <dt class="text-text-muted">{{ __('admin.nw.sheet_seller') }}</dt><dd class="{{ $value }}">{{ $says->sellerName }}</dd>
            <dt class="text-text-muted">{{ __('admin.nw.sheet_tax_code') }}</dt><dd class="{{ $value }}">{{ $says->sellerTaxCode }}</dd>
            <dt class="text-text-muted">{{ __('admin.nw.sheet_address') }}</dt><dd class="{{ $value }}">{{ $says->sellerAddress }}</dd>
            <dt class="text-text-muted">{{ __('admin.nw.sheet_website') }}</dt><dd class="{{ $value }}">{{ $due->name }}</dd>
            @foreach (['admin.nw.sheet_buyer' => $says->buyer['name'] ?? null, 'admin.nw.sheet_tax_code' => $says->buyer['tax_code'] ?? null, 'admin.nw.sheet_address' => $says->buyer['address'] ?? null] as $what => $told)
                @if ($told !== null)
                    <dt class="text-text-muted" data-nw-sheet-buyer>{{ __($what) }}</dt><dd class="{{ $value }}">{{ $told }}</dd>
                @endif
            @endforeach
        </dl>
        <dl class="m-0 divide-y divide-border overflow-hidden rounded-md border border-border text-body" data-nw-sheet-lines>
            @foreach ($paper['lines'] as [$what, $amount])
                <div class="{{ $row }}"><dt class="min-w-0 [overflow-wrap:anywhere]">{{ $what }}</dt><dd class="m-0 shrink-0 whitespace-nowrap text-end font-semibold tabular-nums text-text-strong">{{ $amount }}</dd></div>
            @endforeach
            <div class="{{ $row }} bg-surface-muted text-lead"><dt class="min-w-0">{{ __($due->cycle === 'yearly' ? 'admin.nw.total_year' : 'admin.nw.total_month') }}</dt><dd class="m-0 shrink-0 whitespace-nowrap text-end font-semibold tabular-nums text-text-strong" data-nw-sheet-total>{{ OrderText::vnd($due->amountVnd) }}</dd></div>
        </dl>
        <div class="flex flex-wrap items-start gap-4" data-print-whole>
            @if ($qr !== null)
                <figure class="m-0 flex w-[10.5rem] shrink-0 flex-col items-center gap-1.5 rounded-md border border-border bg-white p-2">
                    <img src="{{ $qr }}" width="150" height="150" alt="{{ __('admin.bl.qr_alt', ['amount' => OrderText::vnd($due->amountVnd), 'code' => $due->code]) }}">
                    <figcaption class="text-center text-caption text-gray-900">{{ __('admin.bl.qr_hint') }}</figcaption>
                </figure>
            @endif
            <dl class="{{ $pairs }} min-w-0 flex-[1_1_16.25rem]">
                <dt class="text-text-muted">{{ __('admin.bl.to.amount') }}</dt><dd class="m-0 whitespace-nowrap font-semibold tabular-nums text-text-strong">{{ OrderText::vnd($due->transfer->amountVnd) }}</dd>
                <dt class="text-text-muted">{{ __('admin.bl.to.content') }}</dt><dd class="{{ $value }} font-mono">{{ $due->transfer->content }}</dd>
                <dt class="text-text-muted">{{ __('admin.nw.account') }}</dt><dd class="{{ $value }}">{{ $paper['account'] }}</dd>
            </dl>
        </div>
        <p class="{{ $hint }}">{{ __('admin.nw.sheet_starts') }}</p>
    </div>
</div>
