<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- The login/2FA pages are the only crawler-reachable admin surface (guests get
         302'd here) — keep every admin plane out of search indexes. --}}
    <meta name="robots" content="noindex, nofollow">
    {{-- Where a request refused for an ended session sends the page (admin-session.js). --}}
    <meta name="bs-session-expired" content="{{ \App\Modules\Admin\Support\AdminPlane::route('session.expired') }}">
    <title>{{ $title ?? __('auth.welcome') }} — {{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <meta name="description" content="{{ $metaDescription ?? app(\App\Modules\Shared\Support\PlatformBrand::class)->name().' — '.app(\App\Modules\Shared\Support\PlatformBrand::class)->tagline() }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('admin::partials.brand-tokens', ['navigates' => true])
    <link rel="stylesheet" href="{{ asset('assets/css/auth.css') }}?v=25">
    {{-- auth.css golden-standard values are sized against a 14px root (Velzon convention) --}}
    <style>html{font-size:14px}</style>
    @include('admin::partials.text-size-script')
    @livewireStyles
</head>
{{-- A sign-in step puts the cursor back where the next keystroke belongs (a wrong code, a fresh
     code sent, a wrong password): the component dispatches auth-focus with the field's id; the
     text already there is selected so typing replaces it. --}}
<body x-data x-on:auth-focus.window="$nextTick(() => { const el = document.getElementById($event.detail.field); if (el) { el.focus(); el.select?.(); } })">
@php
    $brandName = app(\App\Modules\Shared\Support\PlatformBrand::class)->name();
    $locales = \App\Modules\Admin\Support\Locales::available();
@endphp
<div class="auth-page">
    <div class="auth-bg">
        <div class="auth-orb-1"></div>
        <div class="auth-orb-2"></div>

        {{-- Language switcher — built dynamically from lang/*.json. Drop a new {code}.json
             translation file and that language appears here automatically. --}}
        <div class="auth-lang" x-data="{ locale: '{{ app()->getLocale() }}' }">
            <div class="auth-lang-pill">
                @foreach ($locales as $l)
                    {{-- Smooth in-place switch: dispatch a Livewire event so the auth component re-renders
                         its labels in the new locale WITHOUT navigating — the Turnstile widget (wire:ignore'd)
                         survives, where a wire:navigate / full-reload morph would blank its iframe. The href
                         stays as a no-JS fallback that sets the same session locale via a full reload. --}}
                    <a href="{{ \App\Modules\Admin\Support\AdminPlane::route('locale', ['set' => $l['code']]) }}"
                       @click.prevent="locale = '{{ $l['code'] }}'; Livewire.dispatch('auth-locale', { code: '{{ $l['code'] }}' })"
                       :class="{ 'auth-lang-btn--active': locale === '{{ $l['code'] }}' }"
                       class="auth-lang-btn">
                        {{ strtoupper($l['code']) }}
                        <span class="auth-lang-tooltip">{{ $l['label'] }}</span>
                    </a>
                @endforeach
            </div>

            @include('admin::partials.text-size')
        </div>

        <main class="auth-main">
            <div class="auth-logo-wrap">
                <a href="{{ \App\Modules\Admin\Support\AdminPlane::route('login') }}" aria-label="{{ $brandName }}">
                    <img src="{{ asset('assets/images/logo-light.png') }}" alt="{{ $brandName }}" class="auth-logo">
                </a>
            </div>

            {{ $slot }}

            <footer class="auth-footer">
                <p>&copy; {{ now()->year }}
                    <a href="{{ config('admin.brand.company_url') }}" target="_blank" rel="noopener noreferrer">{{ config('admin.brand.company') }}</a>.
                    {{ __('auth.rights') }}</p>
            </footer>
        </main>
    </div>
</div>
@livewireScripts
</body>
</html>
