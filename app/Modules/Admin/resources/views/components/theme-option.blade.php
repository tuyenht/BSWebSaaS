{{--
    One Customizer choice as a card-radio with a miniature admin-layout preview
    (Velzon's card-radio pattern). The canvas, bar and non-brand gradient colours inside the
    thumbnail are DELIBERATE literals: each card illustrates one fixed choice, so it must NOT
    repaint with the live light/dark scheme. The brand colour reads the token ($brand below), so
    the platform's brand colour repaints the swatches that show it.

    $axis:   scheme|sidebar|topbar     $value: the axis value this card selects
    $name:   radio group name          $label: visible caption
    Binding: pass store="1" for the launcher (Alpine store-bound), or forward
    wire:model from the Settings page (Livewire-bound).
--}}
@props(['axis', 'value', 'name', 'label', 'store' => false])
@php
    // The admin brand is token-driven (--color-primary, one table: resources/admin-brands.json) —
    // read it here instead of duplicating its hex so a brand change never leaves a stale swatch.
    $brand = 'var(--color-primary)';
    $isDarkScheme = $axis === 'scheme' && $value === 'dark';
    $canvas = match (true) {
        $isDarkScheme => '#0f1729',
        // follow the device: half light, half dark
        $axis === 'scheme' && $value === 'auto' => 'linear-gradient(to right, #ffffff 50%, #0f1729 50%)',
        default => '#ffffff',
    };
    $bar = $isDarkScheme ? 'rgb(255 255 255 / 0.14)' : '#eff2f7';
    $sidebar = match (true) {
        $axis === 'sidebar' && $value === 'light' => '#ffffff',
        $axis === 'sidebar' && $value === 'gradient' => "linear-gradient(to right, {$brand}, #0ab39c)",
        $axis === 'sidebar' && $value === 'gradient-2' => 'linear-gradient(to right, #299cdb, #3577f1)',
        $axis === 'sidebar' && $value === 'gradient-3' => 'linear-gradient(to right, #299cdb, #0ab39c)',
        $axis === 'sidebar' && $value === 'gradient-4' => "linear-gradient(to right, #1a1d21, {$brand})",
        $isDarkScheme => '#111a30',
        default => "color-mix(in srgb, {$brand} 72%, #0b1d45)", // the dark sidebar preset (app.css)
    };
    $topbar = match (true) {
        $axis === 'topbar' && $value === 'dark' => $brand,
        // auto: the brand fill on a phone, the light bar on a computer — half of each.
        $axis === 'topbar' && $value === 'auto' => "linear-gradient(to right, {$brand} 50%, {$canvas} 50%)",
        default => $canvas,
    };
@endphp
<label class="group block cursor-pointer">
    <input type="radio" name="{{ $name }}" value="{{ $value }}" class="peer sr-only"
           @if ($store) :checked="{{ match (true) {
               $axis !== 'scheme' => "\$store.adminTheme.state.{$axis} === '{$value}'",
               $value === 'auto' => '$store.adminTheme.schemeAuto',
               default => "! \$store.adminTheme.schemeAuto && \$store.adminTheme.state.scheme === '{$value}'",
           } }}"
           @change="$store.adminTheme.set('{{ $axis }}', '{{ $value }}')" @endif
           {{ $attributes }}>
    <span class="flex h-14 overflow-hidden rounded border border-border transition-all peer-checked:border-accent peer-checked:ring-2 peer-checked:ring-accent/30 peer-focus-visible:ring-2 peer-focus-visible:ring-accent/60"
          style="background: {{ $canvas }}">
        <span class="h-full w-4 shrink-0 border-e" style="background: {{ $sidebar }}; border-color: {{ $bar }}"></span>
        <span class="flex min-w-0 flex-1 flex-col">
            <span class="h-3 w-full border-b" style="background: {{ $topbar }}; border-color: {{ $bar }}"></span>
            <span class="m-1.5 h-1.5 rounded-full" style="background: {{ $bar }}"></span>
            <span class="mx-1.5 h-1.5 w-2/3 rounded-full" style="background: {{ $bar }}"></span>
        </span>
    </span>
    <span class="mt-1.5 block text-center text-caption font-medium text-text-muted transition-colors group-has-[:checked]:text-primary-text">{{ $label }}</span>
</label>
