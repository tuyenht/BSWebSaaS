{{-- The head of an invoice dialog: why the last press changed nothing, then which invoice it is ($open; null once there
     is none). $stands: where the invoice stands is said in place of its buyer, for the dialog that changes the buyer.
     $buyerNow: the rest of a buyer changed while the dialog was open. --}}
@include('admin::livewire.platform.payments.partials.invoice-failure')
@if ($open !== null)
    <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body [&_dd]:m-0 [&_dd]:text-text [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
        <dt>{{ __('admin.payments.inv_col_invoice') }}</dt><dd class="tabular-nums">{{ $open['kind'] }} · {{ $open['amount'] }}{{ ($stands ?? false) ? ' · '.$open['badge'] : '' }}@if ($open['change'] !== '')<br><span class="text-small text-text-muted">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $open['change']])</span>@endif</dd>
        @unless ($stands ?? false)
            <dt>{{ __('admin.payments.inv_buyer') }}</dt><dd>{{ $open['buyer'] }}@if (($buyerNow ?? '') !== '')<br><span class="text-small text-text-muted">@include('admin::livewire.platform.payments.partials.invoice-parts', ['text' => $buyerNow])</span>@endif</dd>
        @endunless
    </dl>
@endif
