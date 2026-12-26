@props(['context' => 'sidebar'])
@php
    // The logo staff uploaded on the console, else the server's logo files; with neither an initials
    // chip, so a white-label install never shows a broken <img>. The one uploaded picture serves every
    // place: where the light-ink file stands it sits on a light tile, elsewhere it stands bare; it always
    // keeps its proportions inside its box, however wide or tall it is (.brand-logo--own).
    $own = \App\Modules\Admin\Support\PlatformLogo::url();
    $logo = config('admin.brand.logo');
    $hasLogo = filled($logo['dark'] ?? null) || filled($logo['light'] ?? null);
    $brandName = app(\App\Modules\Shared\Support\PlatformBrand::class)->name();
    $brandInitials = collect(explode(' ', (string) $brandName))
        ->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))
        ->take(2)
        ->implode('');
@endphp
@if ($own !== null)
    @if ($context === 'ring')
        <img src="{{ $own }}" alt="" class="nvb-logo nvb-logo--own">
    @elseif ($context === 'topbar')
        <img src="{{ $own }}" alt="{{ $brandName }}" class="brand-logo brand-logo--own brand-logo--topbar-sm h-7 w-auto max-w-20">
        <img src="{{ $own }}" alt="{{ $brandName }}" class="brand-logo brand-logo--own brand-logo--topbar-dark h-7 w-auto max-w-28">
        <img src="{{ $own }}" alt="{{ $brandName }}" class="brand-logo brand-logo--own brand-logo--tile brand-logo--topbar-light h-7 w-auto max-w-28">
    @else
        <img src="{{ $own }}" alt="{{ $brandName }}" class="brand-logo brand-logo--own brand-logo--tile brand-logo--light h-12 w-auto max-w-full">
        <img src="{{ $own }}" alt="{{ $brandName }}" class="brand-logo brand-logo--own brand-logo--dark h-12 w-auto max-w-full">
        <img src="{{ $own }}" alt="{{ $brandName }}" class="brand-logo brand-logo--own brand-logo--sm h-8 w-auto max-w-full">
    @endif
@elseif ($hasLogo)
    @if ($context === 'ring')
        {{-- The «Đang mở trang…» ring (x-bs-admin::nav-loading): the compact mark, sized by .nvb-ring. The ring
             is hidden from screen readers (its words are read out by the status line), so the mark has no name. --}}
        <img src="{{ asset($logo['sm']) }}" alt="" class="nvb-logo">
    @elseif ($context === 'topbar')
        {{-- Platform topbar (phone/tablet, where the sidebar is a drawer, or every width when the
             operator has no sidebar): the compact mark, the
             full logo from 840px — dark ink on the light scheme, light ink on the dark one. A site's
             own topbar shows the full logo at every width. CSS picks the one shown (admin-chrome.css). --}}
        <img src="{{ asset($logo['sm']) }}" alt="{{ $brandName }}" class="brand-logo brand-logo--topbar-sm h-7 w-auto">
        <img src="{{ asset($logo['dark']) }}" alt="{{ $brandName }}" class="brand-logo brand-logo--topbar-dark h-7 w-auto">
        <img src="{{ asset($logo['light']) }}" alt="{{ $brandName }}" class="brand-logo brand-logo--topbar-light h-7 w-auto">
    @else
        {{-- Sidebar: CSS picks the variant by [data-sidebar] / [data-sidebar-size] (see admin-chrome.css). --}}
        <img src="{{ asset($logo['light']) }}" alt="{{ $brandName }}" class="brand-logo brand-logo--light h-12 w-auto">
        <img src="{{ asset($logo['dark']) }}" alt="{{ $brandName }}" class="brand-logo brand-logo--dark h-12 w-auto">
        <img src="{{ asset($logo['sm']) }}" alt="{{ $brandName }}" class="brand-logo brand-logo--sm h-[22px] w-auto shrink-0">
    @endif
@else
    {{-- White-label fallback: initials chip + name (mirrors the old shell). --}}
    <span class="grid size-9 shrink-0 place-items-center rounded bg-sidebar-hover text-sm font-bold">{{ $brandInitials }}</span>
    @if ($context !== 'topbar' && $context !== 'ring')
        <span class="sidebar-label text-body font-semibold tracking-tight text-sidebar-brand">{{ $brandName }}</span>
    @endif
@endif
