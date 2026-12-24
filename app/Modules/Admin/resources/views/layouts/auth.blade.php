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
    <link rel="stylesheet" href="{{ asset('assets/css/auth.css') }}?v=20">
    {{-- auth.css golden-standard values are sized against a 14px root (Velzon convention) --}}
    <style>html{font-size:14px}</style>
    {{-- Text size before sign-in («Cỡ chữ», in the language row). The level lives in this browser under
         localStorage bs-ui.fontSize (md/lg/xl/xxl, the object the admin keeps its UI prefs in);
         this head script sets --auth-zoom before the first paint, so a stored level never flashes,
         and handles the control by delegation on document. Values are allow-listed: storage is
         user-editable. The admin planes carry no CSP, so inline is fine (partials/theme-boot). --}}
    <script>
        (function () {
            var ZOOM = { md: '1', lg: '1.15', xl: '1.3', xxl: '1.45' };
            var html = document.documentElement;
            function prefs() {
                try {
                    var o = JSON.parse(localStorage.getItem('bs-ui') || 'null');
                    return o && typeof o === 'object' && !Array.isArray(o) ? o : {};
                } catch (e) { return {}; }
            }
            function level() {
                var v = prefs().fontSize;
                // A string own key only: an array such as ["lg"] would pass hasOwnProperty as "lg".
                return typeof v === 'string' && Object.prototype.hasOwnProperty.call(ZOOM, v) ? v : 'md';
            }
            function apply(v) { html.style.setProperty('--auth-zoom', ZOOM[v]); }
            function save(v) {
                var o = prefs();
                o.fontSize = v;
                try { localStorage.setItem('bs-ui', JSON.stringify(o)); } catch (e) { /* storage off: the level lasts this page */ }
            }
            // An explicit pick (never the page load) leaves a one-time mark the admin reads after sign-in.
            function mark(v) {
                try { localStorage.setItem('bs-text-size-picked', v); } catch (e) { /* storage off: nothing to hand over */ }
            }
            var current = level();
            apply(current);

            function parts() {
                var btn = document.querySelector('.auth-fs-btn');
                return { btn: btn, pop: btn && document.getElementById(btn.getAttribute('aria-controls')) };
            }
            function sync(pop) {
                pop.querySelectorAll('.auth-fs-opt').forEach(function (r) {
                    var on = r.getAttribute('data-size') === current;
                    r.setAttribute('aria-checked', on ? 'true' : 'false');
                    r.tabIndex = on ? 0 : -1;
                });
            }
            function checked(pop) { return pop.querySelector('.auth-fs-opt[aria-checked="true"]'); }
            function open() {
                var p = parts();
                if (!p.pop) { return; }
                sync(p.pop);
                p.pop.hidden = false;
                p.btn.setAttribute('aria-expanded', 'true');
                var r = checked(p.pop);
                if (r) { r.focus(); }
            }
            function close(focusBtn) {
                var p = parts();
                if (!p.pop || p.pop.hidden) { return; }
                p.pop.hidden = true;
                p.btn.setAttribute('aria-expanded', 'false');
                if (focusBtn) { p.btn.focus(); }
            }
            function pick(v) {
                if (typeof v !== 'string' || !Object.prototype.hasOwnProperty.call(ZOOM, v)) { return; }
                current = v;
                apply(v);
                save(v);
                mark(v);
                var p = parts();
                if (p.pop) { sync(p.pop); }
            }

            document.addEventListener('click', function (e) {
                var t = e.target instanceof Element ? e.target : null;
                if (t && t.closest('.auth-fs-btn')) {
                    var p = parts();
                    if (p.pop && p.pop.hidden) { open(); } else { close(false); }
                    return;
                }
                var opt = t && t.closest('.auth-fs-opt');
                if (opt) {
                    pick(opt.getAttribute('data-size'));
                    close(true);
                    return;
                }
                if (!t || !t.closest('.auth-fs')) { close(false); }
            });
            document.addEventListener('keydown', function (e) {
                var t = e.target instanceof Element ? e.target : null;
                if (!t || !t.closest('.auth-fs')) { return; }
                if (e.key === 'Escape') {
                    close(true);
                    return;
                }
                var opt = t.closest('.auth-fs-opt');
                if (!opt) { return; }
                var step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[e.key];
                if (!step) { return; }
                e.preventDefault();
                var all = Array.prototype.slice.call(opt.parentNode.querySelectorAll('.auth-fs-opt'));
                var next = all[(all.indexOf(opt) + step + all.length) % all.length];
                pick(next.getAttribute('data-size'));
                next.focus();
            });
            document.addEventListener('focusout', function (e) {
                var t = e.target instanceof Element ? e.target : null;
                var to = e.relatedTarget instanceof Element ? e.relatedTarget : null;
                if (t && t.closest('.auth-fs') && to && !to.closest('.auth-fs')) { close(false); }
            });
        })();
    </script>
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

            {{-- Text size («Cỡ chữ»): a disclosure button (aria-expanded + aria-controls; no aria-haspopup,
                 whose values name a menu, listbox, tree, grid or dialog, and this list is a radiogroup).
                 The head script opens the list and moves through it (arrow keys pick, Esc closes and
                 gives focus back) and marks the stored level. --}}
            <div class="auth-fs">
                <button type="button" class="auth-fs-btn" aria-expanded="false" aria-controls="auth-fs-pop"><b aria-hidden="true">Aa</b><span>{{ __('auth.text_size') }}</span></button>
                <div class="auth-fs-pop" id="auth-fs-pop" role="radiogroup" aria-label="{{ __('auth.text_size') }}" hidden>
                    <p>{{ __('auth.text_size_hint') }}</p>
                    @foreach (\App\Modules\Admin\Theme\AdminChromeResolver::FIELDS['text_size'] as $size)
                        <button type="button" role="radio" class="auth-fs-opt" data-size="{{ $size }}" aria-checked="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}"><span>{{ __('admin.account.fs_'.$size) }}</span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M10 15.172l9.192-9.193 1.415 1.414L10 18l-6.364-6.364 1.414-1.414z"/></svg></button>
                    @endforeach
                </div>
            </div>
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
