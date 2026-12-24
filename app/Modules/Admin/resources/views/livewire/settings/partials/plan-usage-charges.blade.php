{{-- The lines of a list of charges: when, what for, how many AI words. They wrap on a phone, the words last. --}}
@foreach ($charges as $x)
    <li wire:key="pu-charge-{{ $x['key'] }}" data-pu-charge class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-border px-4 py-2.5 first:border-t-0">
        <span class="min-w-[6.5rem] flex-none whitespace-nowrap text-small text-text-muted">{{ $x['at'] }}</span>
        <span class="min-w-0 flex-[1_1_12.5rem] text-body text-text-strong">{{ $x['what'] }}</span>
        <span class="ms-auto min-w-[4.875rem] flex-none whitespace-nowrap text-end text-body font-semibold text-text tabular-nums">{{ $x['amount'] }}</span>
    </li>
@endforeach
