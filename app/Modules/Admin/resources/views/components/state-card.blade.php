@props([
    // what the screen cannot show, for data-state: noperm (the member's role may not see it) · empty · error
    'state' => 'noperm',
    'icon' => 'ri-lock-2',
    // the card's heading (h2: the screen's own name stays the page's h1 above it)
    'title' => '',
    // center = board «Quản lý bài viết»'s .ql-state (every screen's list states); start = the console boards'
    // card («Khách hàng», «Website nền tảng»: .kh-empty / .wn-empty), its words from the left edge
    'align' => 'center',
])
@php
    // One state card for every admin screen that has nothing to show this member: the icon, a heading, the
    // reason in plain words and, in the `actions` slot, the way on («Về Tổng quan»). It is drawn from the
    // screen's own permission decision, so no row behind it is ever read; it is a polite status, not an alert.
    // The card's edge, fill and shadow are x-bs-admin::card's; it is drawn here, since card wraps its body in a box.
    $start = $align === 'start';
@endphp
<div role="status" data-state="{{ $state }}" {{ $attributes->class([
    'min-w-0 rounded-md border border-border bg-surface shadow-card',
    'flex flex-col items-center gap-2.5 px-4 py-12 text-center' => ! $start,
    'flex flex-col items-start gap-3 px-4 py-5' => $start,
]) }}>
    <x-bs-admin::icon :name="$icon" @class([
        'shrink-0 text-text-muted',
        'size-[calc(2.25rem+var(--user-text-boost))]' => ! $start,
        'size-[calc(1.75rem+var(--user-text-boost))]' => $start,
    ]) />
    <h2 class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ $title }}</h2>
    <div @class([
        'flex flex-col gap-1 text-body [text-wrap:pretty] [overflow-wrap:anywhere] [&_p]:m-0',
        'max-w-[46ch] text-text-muted' => ! $start,
        'max-w-[62ch] text-text' => $start,
    ])>{{ $slot }}</div>
    @isset($actions)
        <div @class(['flex flex-wrap gap-2', 'justify-center' => ! $start])>{{ $actions }}</div>
    @endisset
</div>
