{{--
    Shared topbar tools — language · fullscreen · light/dark · notifications.
    Rendered on BOTH the tenant admin and the platform console (each loads the
    adminTheme store + theme-boot, and mirrors the `locale` route per plane).
    Icon-only, evenly spaced, every control a11y-labelled. Each interactive unit
    carries its own x-data so it works even where the layout root has none (the
    platform shell). Dropdowns are bg-surface popovers (scheme-following) — the
    sanctioned header exception, same as the user menu.
--}}
@php
    $locales = \App\Modules\Admin\Support\Locales::available();
    $current = collect($locales)->firstWhere('active', true)
        ?? ['code' => app()->getLocale(), 'label' => strtoupper(app()->getLocale())];
    // Vendored flag SVGs live at public/images/admin/flags/{code}.svg; fall back to
    // the uppercase code for any locale that ships without a flag.
    $flag = fn (string $code) => is_file(public_path("images/admin/flags/{$code}.svg"))
        ? asset("images/admin/flags/{$code}.svg")
        : null;
@endphp

{{-- Language (from 768px; below it the user menu carries the choice). A link that starts opening another page
     closes it (bs-nav-start, admin-nav-loading.js), as design board 01 does; focus inside it goes back to its button. --}}
<div class="relative hidden md:block" x-data="{ langOpen: false }" @bs-nav-start.window="if (langOpen) { $el.contains(document.activeElement) && $refs.langButton.focus(); langOpen = false }">
    <x-bs-admin::topbar-button wide x-ref="langButton" :label="__('admin.language')" @click="langOpen = ! langOpen" ::aria-expanded="langOpen">
        @if ($flag($current['code']))
            <img src="{{ $flag($current['code']) }}" alt="{{ $current['label'] }}" class="size-5 rounded-full object-cover">
        @else
            <span class="text-caption font-semibold uppercase">{{ $current['code'] }}</span>
        @endif
    </x-bs-admin::topbar-button>
    <div x-show="langOpen" @click.outside="langOpen = false" x-transition x-cloak role="menu"
         class="absolute end-0 z-30 mt-1 w-44 overflow-hidden rounded-md border border-border bg-surface py-1 shadow-card">
        @foreach ($locales as $l)
            <a wire:navigate href="{{ \App\Modules\Admin\Support\AdminPlane::route('locale', ['set' => $l['code']]) }}" role="menuitem"
               @class([
                   'flex min-h-menu-row items-center gap-2.5 px-4 py-2 text-body transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch',
                   'font-semibold text-accent' => $l['active'],
                   'text-body-text' => ! $l['active'],
               ])>
                @if ($flag($l['code']))
                    <img src="{{ $flag($l['code']) }}" alt="" class="size-5 shrink-0 rounded-full object-cover">
                @else
                    <span class="grid min-h-5 min-w-5 shrink-0 place-items-center rounded-full bg-surface-muted text-caption font-semibold uppercase">{{ $l['code'] }}</span>
                @endif
                <span>{{ $l['label'] }}</span>
            </a>
        @endforeach
    </div>
</div>

{{-- Fullscreen — only where the browser can (not on an iPhone); pressed while on, its name says how to leave. --}}
<x-bs-admin::topbar-button display="hidden md:grid" :label="__('admin.fullscreen')"
        x-data="{ full: false, can: !! document.fullscreenEnabled }" x-show="can" x-cloak
        @fullscreenchange.document="full = !! document.fullscreenElement"
        @click="document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen()"
        aria-pressed="false"
        ::aria-label="full ? {{ \Illuminate\Support\Js::from(__('admin.fullscreen_exit')) }} : {{ \Illuminate\Support\Js::from(__('admin.fullscreen')) }}"
        ::title="full ? {{ \Illuminate\Support\Js::from(__('admin.fullscreen_exit')) }} : {{ \Illuminate\Support\Js::from(__('admin.fullscreen')) }}"
        ::aria-pressed="full ? 'true' : 'false'">
    <x-bs-admin::icon name="fullscreen" x-show="! full" />
    <x-bs-admin::icon name="minimize" x-show="full" x-cloak />
</x-bs-admin::topbar-button>

{{-- Light / dark — shares the Customizer's scheme axis + adminTheme store. The static name holds until Alpine sets the live one.
     From 768px; below it the user menu carries the switch. --}}
<x-bs-admin::topbar-button display="hidden md:grid" :label="__('admin.theme_dark')" x-data
        @click="$store.adminTheme.set('scheme', $store.adminTheme.state.scheme === 'dark' ? 'light' : 'dark')"
        ::aria-label="$store.adminTheme.state.scheme === 'dark' ? {{ \Illuminate\Support\Js::from(__('admin.theme_light')) }} : {{ \Illuminate\Support\Js::from(__('admin.theme_dark')) }}"
        ::title="$store.adminTheme.state.scheme === 'dark' ? {{ \Illuminate\Support\Js::from(__('admin.theme_light')) }} : {{ \Illuminate\Support\Js::from(__('admin.theme_dark')) }}">
    <x-bs-admin::icon name="moon" x-show="$store.adminTheme.state.scheme !== 'dark'" />
    <x-bs-admin::icon name="sun" x-show="$store.adminTheme.state.scheme === 'dark'" x-cloak />
</x-bs-admin::topbar-button>

{{-- Notifications — the reader's own notices, on this site or on the platform console (one bell component
     per plane), except on an error page inside the frame (errorFrame: the bell would record the page's
     address, and that page never repeats the code it could not find). On the console the
     bell is for whoever has its search ($consoleSearch: an operator with the authenticator app on);
     anyone else has every other request refused there (staff without the app have only their account
     page), and gets the same bell as a still frame with the empty state, no badge, no request. So does a
     member of a website that asks for the app first (RequireWebsiteAuthenticator). --}}
@if (\App\Modules\Admin\Support\AdminPlane::isPlatform() ? ! ($consoleSearch ?? false) : ! auth()->user() instanceof \App\Modules\Identity\Models\User)
@include('admin::partials.bell-frame', ['still' => true, 'platform' => true])
@elseif (empty($errorFrame) && request()->attributes->has(\App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator::HELD))
@include('admin::partials.bell-frame', ['still' => true, 'platform' => false])
@elseif (empty($errorFrame))
@if (\App\Modules\Admin\Support\AdminPlane::isPlatform())
<livewire:admin.platform.notification-bell />
@else
<livewire:admin.notification-bell />
@endif
@endif
