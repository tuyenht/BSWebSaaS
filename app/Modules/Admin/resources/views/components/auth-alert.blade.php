{{-- The message box of the sign-in pages (.auth-alert in auth.css): with an icon it has a heading and a
     text, without one it is a single line. A screen reader hears an error at once, the rest politely. --}}
@props(['tone' => 'error', 'icon' => null, 'head' => ''])
<div {{ $attributes->class(['auth-alert', 'auth-alert--'.$tone, 'rp-alert' => $icon !== null]) }} role="{{ $tone === 'error' ? 'alert' : 'status' }}">
    @if ($icon !== null)
        <x-bs-admin::icon :name="$icon" />
        <div><b>{{ $head }}</b><span>{{ $slot }}</span></div>
    @else
        {{ $slot }}
    @endif
</div>
