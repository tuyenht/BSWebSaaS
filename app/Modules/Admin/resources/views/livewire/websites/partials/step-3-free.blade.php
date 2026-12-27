{{-- Step 3 on the free plan: nothing is paid, so there is no invoice and no transfer. --}}
@php
    $row = 'flex items-baseline justify-between gap-3 border-b border-border px-3.5 py-2.5 last:border-b-0';
@endphp
<div class="grid grid-cols-1 items-start gap-4 @min-[43.75rem]/nw:grid-cols-2">
    <div class="{{ $card }}">
        <div class="{{ $body }}">
            <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __('admin.nw.confirm') }}</h2>
            <dl class="m-0 rounded-md border border-border" aria-label="{{ __('admin.nw.summary') }}">
                @foreach ($lines as [$what, $amount])
                    <div class="{{ $row }}"><dt class="min-w-0 [overflow-wrap:anywhere]">{{ $what }}</dt><dd class="m-0 shrink-0 whitespace-nowrap text-end font-semibold tabular-nums text-text-strong">{{ $amount }}</dd></div>
                @endforeach
                <div class="{{ $row }} bg-surface-muted text-lead"><dt class="min-w-0">{{ __('admin.nw.free_total') }}</dt><dd class="m-0 shrink-0 whitespace-nowrap text-end font-semibold tabular-nums text-text-strong" data-nw-total>{{ \App\Modules\Admin\Support\Billing\OrderText::vnd(0) }}</dd></div>
            </dl>
        </div>
    </div>
    <div class="{{ $card }}" data-nw-free>
        <div class="{{ $body }}">
            <h2 class="{{ $h2 }}">{{ __('admin.nw.free_title') }}</h2>
            <p class="m-0 text-body [overflow-wrap:anywhere]">{{ $freeText }}</p>
        </div>
    </div>
</div>
