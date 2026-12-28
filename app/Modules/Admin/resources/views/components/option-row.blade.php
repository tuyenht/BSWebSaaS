@props([
    // label = the whole row picks (its input inside); div = a row whose name is its own <label for> beside
    // other controls (board «Thành viên»'s role rows keep «Xem chi tiết» out of the label)
    'as' => 'label',
    // plain = board «Thành viên»'s .tv-rad (no edge: the two choices of a scope); boxed by default
    'plain' => false,
    'disabled' => false,
])
@php
    // One option row for every list of choices, a checkbox or a radio alike (the boards' shared .sx-opt): the
    // box sits 2px down beside the first line of words, the row is a full touch target, and a ticked row takes
    // the accent edge on a light accent fill, so it differs by more than the box's colour. The row's own
    // input is written by the screen (its wire:model, value and name) with `tick-box`; this draws the row.
    $tag = $as === 'div' ? 'div' : 'label';
    $classes = [
        'flex min-h-hit min-w-0 gap-2.5',
        'items-start rounded-md border border-border-strong px-3 py-2.5 has-checked:border-primary-text has-checked:bg-primary-text/6 [&>input]:mt-0.5' => ! $plain,
        'items-center' => $plain,
        'cursor-pointer text-text-strong' => $tag === 'label' && ! $disabled,
        'cursor-not-allowed text-text-muted' => $disabled,
    ];
@endphp
<{{ $tag }} data-option-row {{ $attributes->class($classes) }}>{{ $slot }}</{{ $tag }}>
