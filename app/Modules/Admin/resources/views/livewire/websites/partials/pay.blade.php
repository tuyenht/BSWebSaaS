{{-- The order to pay: the one just made, or one found waiting. Asked again while it is on the screen, so a paid one does not stay. --}}
@php use App\Modules\Admin\Support\Billing\OrderText; @endphp
@include('admin::livewire.websites.partials.ask', ['every' => 30000])
@if (! $made)
    <x-bs-admin::alert color="warning" icon="ri-time" role="status" data-nw-notice tabindex="-1"><b>{{ __('admin.nw.no_order') }}</b> {{ __('provisioning.paid_website.waiting') }}</x-bs-admin::alert>
@endif
<div class="{{ $card }}">
    <div class="{{ $body }}">
        <div><x-bs-admin::badge soft pill :color="$ranOut ? 'secondary' : 'warning'">{{ __($ranOut ? 'admin.bl.state.expired' : 'admin.nw.waiting') }}</x-bs-admin::badge></div>
        <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __($made ? 'admin.nw.made' : 'admin.nw.waits', ['name' => $due->name]) }}</h2>
        @if ($ranOut)
            <p class="m-0 text-body">{{ __('admin.nw.ran_out', ['date' => OrderText::day($due->expiresAt)]) }}</p>
            <div><x-bs-admin::button color="primary" wire:click="again" wire:loading.attr="disabled">{{ __('admin.nw.order_again') }}</x-bs-admin::button></div>
        @else
            <p class="m-0 text-body">{{ __('admin.nw.pay_text', ['amount' => OrderText::vnd($due->amountVnd)]) }}</p>
            @if ($due->late)
                <x-bs-admin::alert color="warning" icon="ri-time" role="status">{{ __('admin.nw.late', ['date' => OrderText::day($due->expiresAt)]) }}</x-bs-admin::alert>
            @endif
            <dl class="m-0 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1.5 text-body">
                <dt class="text-text-muted">{{ __('admin.nw.code') }}</dt><dd class="m-0 font-mono font-semibold text-text-strong">{{ $due->code }}</dd>
                <dt class="text-text-muted">{{ __('admin.nw.buys') }}</dt><dd class="m-0 font-semibold text-text-strong [overflow-wrap:anywhere]">{{ implode(', ', $due->labels) }}</dd>
                <dt class="text-text-muted">{{ __('admin.bl.to.amount') }}</dt><dd class="m-0 font-semibold tabular-nums text-text-strong">{{ OrderText::vnd($due->amountVnd) }}</dd>
                <dt class="text-text-muted">{{ __('admin.nw.pay_by') }}</dt><dd class="m-0 font-semibold text-text-strong">{{ OrderText::time($due->expiresAt) }} · {{ OrderText::day($due->expiresAt) }}</dd>
            </dl>
            @if ($transfer === [])
                <x-bs-admin::alert color="warning" icon="ri-bank-card" role="status" data-nw-no-account>{{ __('admin.bl.no_account') }}
                    @if ($contact !== '')<a href="{{ $contact }}" class="font-semibold underline">{{ __('admin.nw.contact') }}</a>@endif
                </x-bs-admin::alert>
            @else
                <div class="flex flex-wrap items-start gap-4">
                    @if ($qr !== null)
                        <figure class="m-0 flex w-[10.5rem] shrink-0 flex-col items-center gap-1.5 rounded-md border border-border bg-white p-2">
                            <img src="{{ $qr }}" width="150" height="150" alt="{{ __('admin.bl.qr_alt', ['amount' => OrderText::vnd($due->amountVnd), 'code' => $due->code]) }}">
                            <figcaption class="text-center text-caption text-gray-900">{{ __('admin.bl.qr_hint') }}</figcaption>
                        </figure>
                    @endif
                    <div class="min-w-0 flex-[1_1_16.25rem]">
                        @foreach ($transfer as $to)
                            @include('admin::livewire.settings.partials.billing-copy', ['label' => __('admin.bl.to.'.$to['key']), 'value' => $to['value'], 'copy' => $to['copy'], 'mono' => $to['mono']])
                        @endforeach
                    </div>
                </div>
            @endif
            <p class="{{ $hint }}">{{ __('admin.nw.see_again') }}</p>
        @endif
        @if ($adminUrl !== null)
            <div class="flex flex-wrap gap-2">
                <x-bs-admin::button :color="$ranOut ? 'secondary' : 'primary'" :variant="$ranOut ? 'outline' : 'solid'" :href="$adminUrl" :navigate="false" target="_blank" rel="noopener"><x-bs-admin::icon name="ri-external-link" class="size-ic shrink-0" /> {{ __('admin.nw.open_admin') }}</x-bs-admin::button>
                <x-bs-admin::button variant="outline" color="secondary" :href="$billingUrl" :navigate="false" target="_blank" rel="noopener">{{ __('admin.nw.open_billing') }}</x-bs-admin::button>
            </div>
        @endif
    </div>
</div>
