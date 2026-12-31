@props([
    'align' => 'start',
])
@php
    // Mirrors the topbar user-menu (per-instance Alpine x-data + @click.outside). $trigger is
    // the toggle: its button says whether the panel is open (aria-expanded bound to `open`, which only the
    // button can carry); the default slot is the panel. Escape closes it and gives the button the focus back.
    $menuAlign = $align === 'end' ? 'end-0' : 'start-0';
@endphp
<div x-data="{ open: false }" @keydown.escape="if (open) { open = false; $el.querySelector('button')?.focus() }" {{ $attributes->merge(['class' => 'relative inline-block']) }}>
    <div @click="open = ! open" class="inline-flex cursor-pointer">
        {{ $trigger }}
    </div>
    {{-- A disclosure popover of links, not an ARIA menu (which would owe roving arrow-key nav).
         Each row the consumer writes is a menu row: the shared height, centred, at the user's text size. --}}
    <div x-show="open" @click.outside="open = false" x-transition x-cloak
         class="absolute {{ $menuAlign }} z-30 mt-1 min-w-44 rounded-md border border-border bg-surface py-1 text-body shadow-card *:flex *:min-h-menu-row *:items-center any-pointer-coarse:*:min-h-menu-row-touch">
        {{ $slot }}
    </div>
</div>
