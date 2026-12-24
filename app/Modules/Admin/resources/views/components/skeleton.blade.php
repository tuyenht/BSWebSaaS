@props([
    'radius' => 'rounded',
    'ground' => 'bg-surface-hover',
])
@php
    // The admin's loading block: one grey shape that pulses, and holds still for a reader who asks for
    // less motion. It is decoration, so it is always hidden from a screen reader; the region around it
    // says that it is loading (aria-busy and a spoken line). The caller gives the size in `class`.
    // Another corner or another ground goes through `radius` / `ground`, which replace the default:
    // two classes for one property would leave the winner to the order of the stylesheet.
@endphp
<span aria-hidden="true" {{ $attributes->except('aria-hidden')->merge(['class' => "block animate-pulse motion-reduce:animate-none {$radius} {$ground}"]) }}></span>