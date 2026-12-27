{{-- The order to pay: the one just made, or one found waiting, told as its website's own page of it tells it. Asked again while a new transfer is asked for, so a paid one does not stay. --}}
@php
    use App\Modules\Admin\Support\Billing\OrderText;
    $day = OrderText::day($due->expiresAt);
    $late = $due->lateUntil;
    $lateKey = ($due->renewable ? 'admin.bl.late_text' : 'admin.nw.late_sent').($late === null || OrderText::wholeDay($late) ? '' : '_hour');
@endphp
@if ($asks)
    @include('admin::livewire.websites.partials.ask', ['every' => 30000])
@endif
@if ($lookMissed !== '')
    <x-bs-admin::alert color="warning" icon="ri-information" role="status" class="[overflow-wrap:anywhere]" data-nw-look-missed>{{ __('admin.nw.look_missed', ['name' => $lookMissed]) }}</x-bs-admin::alert>
@endif
@if ($servicesSent === true)
    <x-bs-admin::alert color="info" icon="ri-mail-send" role="status" data-nw-services-sent>{{ __('admin.nw.svc_sent') }}</x-bs-admin::alert>
@elseif ($servicesSent === false)
    <x-bs-admin::alert color="warning" icon="ri-mail-send" role="status" data-nw-services-unsent>{{ __('admin.nw.svc_unsent') }} @if ($contact !== '')<a href="{{ $contact }}" class="font-semibold underline">{{ __('admin.nw.contact') }}</a>@endif</x-bs-admin::alert>
@endif
@if ($refused)
    <x-bs-admin::alert color="warning" icon="ri-time" role="status" data-nw-notice tabindex="-1"><b>{{ __('admin.nw.no_order') }}</b> {{ $asks ? __('provisioning.paid_website.waiting') : __('admin.nw.unpaid_first', ['name' => $due->name]) }}</x-bs-admin::alert>
@elseif (! $made && $asks)
    <x-bs-admin::alert color="info" icon="ri-time" role="status" data-nw-found>{{ __('admin.nw.found') }}</x-bs-admin::alert>
@endif
<div class="{{ $card }}" data-nw-standing="{{ $standing }}">
    <div class="{{ $body }}">
        <div><x-bs-admin::badge soft pill :color="$asks ? 'warning' : 'secondary'">{{ __($asks ? 'admin.nw.waiting' : 'admin.bl.state.expired') }}</x-bs-admin::badge></div>
        <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __($asks ? ($made ? 'admin.nw.made' : 'admin.nw.waits') : 'admin.nw.unpaid', ['name' => $due->name]) }}</h2>
        @if (! $asks)
            @if ($standing === 'late' && $late !== null)
                <x-bs-admin::alert color="warning" icon="ri-time" role="status"><b>{{ __('admin.bl.late', ['date' => $day]) }}</b> {{ __($lateKey, ['time' => OrderText::time($late), 'date' => OrderText::day($late)]) }}</x-bs-admin::alert>
            @elseif ($standing === 'checking' && $late !== null)
                <x-bs-admin::alert color="info" icon="ri-search-eye" role="status"><b>{{ __('admin.bl.late', ['date' => $day]) }}</b> {{ __('admin.bl.checking_text', ['date' => OrderText::day($late->addDay())]) }}</x-bs-admin::alert>
            @else
                <x-bs-admin::alert color="info" icon="ri-close-circle" role="status"><b>{{ __('admin.bl.over_expired') }}</b> {{ __('admin.bl.over_text') }}</x-bs-admin::alert>
            @endif
            @if ($due->renewable)
                <p class="m-0 text-body">{{ __('admin.nw.again_text') }}</p>
                <div><x-bs-admin::button color="primary" wire:click="again" wire:loading.attr="disabled">{{ __('admin.nw.order_again') }}</x-bs-admin::button></div>
            @elseif ($contact !== '')
                <div><x-bs-admin::button variant="outline" color="secondary" :href="$contact" :navigate="false" data-nw-contact>{{ __('admin.nw.contact') }}</x-bs-admin::button></div>
            @endif
        @else
            <p class="m-0 text-body">{{ __($due->websiteOpen ? 'admin.nw.starts_open' : 'admin.nw.starts_paused') }} {{ __($transfer === [] ? 'admin.nw.pay_due' : 'admin.nw.pay_how', ['amount' => OrderText::inline($due->amountVnd)]) }}</p>
            @if ($standing === 'today')
                <x-bs-admin::alert color="warning" icon="ri-alarm-warning" role="status"><b>{{ __('admin.bl.today', ['date' => $day]) }}</b> {{ __('admin.bl.today_text', ['time' => OrderText::time($due->expiresAt)]) }}</x-bs-admin::alert>
            @endif
            <dl class="m-0 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1.5 text-body">
                <dt class="text-text-muted">{{ __('admin.nw.code') }}</dt><dd class="m-0 font-mono font-semibold text-text-strong">{{ $due->code }}</dd>
                <dt class="text-text-muted">{{ __('admin.nw.buys') }}</dt><dd class="m-0 font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $due->title }}@if (count($due->labels) > 1)<br><span class="text-small font-normal text-text-muted">{{ implode(', ', $due->labels) }}</span>@endif</dd>
                @if ($transfer === [])
                    <dt class="text-text-muted">{{ __('admin.bl.to.amount') }}</dt><dd class="m-0 whitespace-nowrap font-semibold tabular-nums text-text-strong" data-nw-amount>{{ OrderText::vnd($due->amountVnd) }}</dd>
                @endif
                <dt class="text-text-muted">{{ __('admin.nw.pay_by') }}</dt><dd class="m-0 font-semibold text-text-strong">{{ OrderText::time($due->expiresAt) }} · {{ $day }}</dd>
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
        @endif
        {{-- the admin of a website that is paused until it is paid for opens to nobody: only this page tells the order --}}
        <p class="{{ $hint }}">{{ __($adminUrl === null ? 'admin.nw.see_again_here' : 'admin.nw.see_again') }}</p>
        @if ($adminUrl !== null || $due->request !== null)
            <div class="flex flex-wrap gap-2">
                @if ($adminUrl !== null)
                <x-bs-admin::button :color="$asks ? 'primary' : 'secondary'" :variant="$asks ? 'solid' : 'outline'" :href="$adminUrl" :navigate="false" target="_blank" rel="noopener"><x-bs-admin::icon name="ri-external-link" class="size-ic shrink-0" /> {{ __('admin.nw.open_admin') }}</x-bs-admin::button>
                @endif
                @if ($due->request !== null)
                    <x-bs-admin::button variant="outline" color="secondary" wire:click="openSheet" wire:loading.attr="disabled" wire:target="openSheet" data-nw-sheet-open><x-bs-admin::icon name="ri-file-download" class="size-ic shrink-0" /> {{ __('admin.nw.sheet_open') }}</x-bs-admin::button>
                @endif
                @if ($adminUrl !== null)
                <x-bs-admin::button variant="outline" color="secondary" :href="$billingUrl" :navigate="false" target="_blank" rel="noopener">{{ __('admin.nw.open_billing') }}</x-bs-admin::button>
                @endif
            </div>
        @endif
    </div>
</div>
