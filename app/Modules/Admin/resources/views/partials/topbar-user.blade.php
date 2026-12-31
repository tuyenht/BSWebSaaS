{{--
    Topbar user area — avatar (two-letter initials chip, DisplayName::initials) + name + primary-role line; click
    opens an account menu. Menu links are wired to REAL routes per plane so there
    are no dead-ends: both planes get My Account (each plane's own page); the tenant admin adds
    (managers) Site settings, the platform console's top nav owns the rest.
    $roleLabel is provided by the layout view composer (AdminServiceProvider).
--}}
@php
    $user = auth()->user();
    $name = $user?->name ?? __('admin.account');
    // Topbar shows the SHORT name (≤2 words, Velzon-tight block); menus keep the full name.
    $shortName = \App\Modules\Admin\Support\DisplayName::short($name);
    // Below 768px the topbar drops its language and light/dark buttons: this menu carries both.
    $locales = \App\Modules\Admin\Support\Locales::available();
    $currentLocale = collect($locales)->firstWhere('active', true)
        ?? ['code' => app()->getLocale(), 'label' => strtoupper(app()->getLocale())];
    // The security reminder (board 01, «secTodo»; SecurityReminder via the layout composer): null only while staff are
    // signed in as the member (then nothing of it is drawn); an empty task list when nothing is left to do. The first
    // task is drawn on the server; on a browser without passkeys Alpine skips a passkey task (secTask) and the dot, row
    // and label follow. «Tài khoản › Bảo mật» sends the new list after each change (account-security-changed), so the
    // dot, row and label follow at once, appearing or going away without a new page.
    $sec = $securityReminder ?? null;
    $secFirst = $sec['tasks'][0] ?? null;
    $secTone = $secFirst === null ? 'none' : ($sec['warn'] ? 'warn' : 'info');
    $userAria = $name.(! empty($roleLabel) ? ' · '.$roleLabel : '');
    $secAria = ' · '.__('admin.sec_aria');
    $userData = '{ userOpen: false, langOpen: false'.($sec === null ? '' : ', sec: '.\Illuminate\Support\Js::from($sec['tasks'])
        .', warn: '.\Illuminate\Support\Js::from($sec['warn'])
        .", pk: !! (window.PublicKeyCredential && navigator.credentials && typeof navigator.credentials.create === 'function')"
        .", get secTask() { return this.sec.find((t) => t.key !== 'passkey' || this.pk) || null }").' }';
@endphp
{{-- A link that starts opening another page closes the menu (bs-nav-start, admin-nav-loading.js), as board 01 does;
     focus inside it goes back to the button first, as the menu's own close actions do. --}}
<div class="relative" x-data="{{ $userData }}"
     @if ($sec !== null) @account-security-changed.window="sec = $event.detail.tasks || []; warn = !! $event.detail.warn" @endif
     @bs-nav-start.window="if (userOpen) { $el.contains(document.activeElement) && $refs.userButton.focus(); userOpen = false; langOpen = false }">
    {{-- Velzon reference 1:1 — .header-item sets an EXPLICIT height: $header-height (not a
         percentage chain), so the gray slab spans the full 70px topbar regardless of the
         flex cluster around it, and ENDS at the header's 1.5rem end-padding; 32px avatar,
         a semibold name at the small text size over a muted role at the caption size (both follow
         the reader's text size) and a ⌄ that says the block opens a menu. Below 1024px only the
         avatar shows, in a 40px tile (44px on touch). --}}
    <button type="button" x-ref="userButton" @click="userOpen = ! userOpen" :aria-expanded="userOpen" aria-haspopup="true"
            aria-label="{{ $userAria }}{{ $secFirst !== null ? $secAria : '' }}"
            @if ($sec !== null) :aria-label="@js($userAria) + (secTask ? @js($secAria) : '')" @endif
            class="flex h-(--topbar-height) items-center gap-2.5 bg-topbar-user-block px-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-topbar-fg max-lg:size-control max-lg:justify-center max-lg:rounded-lg max-lg:px-1 max-lg:any-pointer-coarse:size-hit">
        <span class="relative grid size-8 shrink-0 place-items-center rounded-full bg-topbar-user text-sm font-semibold text-topbar-user-fg">
            {{ \App\Modules\Admin\Support\DisplayName::initials($name) }}
            @if ($sec !== null)
                {{-- amber: the account leans on the emailed code or is short of recovery codes; blue: only a passkey is left.
                     x-cloak: nothing shows before Alpine knows whether this browser makes passkeys. --}}
                <span data-sec-dot="{{ $secTone }}" :data-sec-dot="secTask ? (warn ? 'warn' : 'info') : 'none'" x-show="secTask" x-cloak aria-hidden="true"
                      :class="{ 'bg-topbar-warn': warn, 'bg-topbar-note': ! warn }"
                      @class(['absolute start-6 top-[3px] size-2.5 rounded-full ring-2 ring-topbar-bg', 'bg-topbar-warn' => $sec['warn'], 'bg-topbar-note' => ! $sec['warn']])></span>
            @endif
        </span>
        <span class="hidden text-start leading-tight lg:block">
            <span class="block whitespace-nowrap text-small leading-tight font-semibold text-topbar-fg-strong">{{ $shortName }}</span>
            @if (! empty($roleLabel))
                <span class="block text-caption leading-tight text-topbar-fg">{{ $roleLabel }}</span>
            @endif
        </span>
        <x-bs-admin::icon name="ri-arrow-down-s" class="hidden size-ic shrink-0 text-topbar-fg lg:block" />
    </button>

    <div x-show="userOpen" @click.outside="userOpen = false" @keydown.escape.window="userOpen = false"
         x-transition x-cloak role="menu"
         class="absolute end-0 z-30 mt-1 w-max min-w-[min(17rem,calc(100vw-1rem))] max-w-[min(22.5rem,calc(100vw-1rem))] rounded-md border border-border bg-surface py-1 shadow-card">
        <div class="border-b border-border px-4 py-2.5">
            <p class="text-body font-semibold text-text">{{ __('admin.greeting', ['name' => $name]) }}</p>
            @if (! empty($roleLabel))
                <p class="mt-0.5 text-caption text-text-muted">{{ $roleLabel }}</p>
            @endif
        </div>

        {{-- Personal items ONLY — this menu belongs to the signed-in user. Site-wide
             configuration lives under the sidebar's Cài đặt group, not here. --}}
        <a href="{{ \App\Modules\Admin\Support\AdminPlane::route('account') }}" wire:navigate role="menuitem"
           class="flex min-h-menu-row items-center gap-2.5 px-4 py-2 text-body text-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
            <x-bs-admin::icon name="user" class="size-4 text-text-muted" />
            {{ __('admin.settings_account') }}
        </a>

        {{-- The next security task, safest first; the link opens «Bảo mật» at the card that does it. --}}
        @if ($sec !== null)
            @php($secHref = $secFirst['href'] ?? \App\Modules\Admin\Support\AdminPlane::route('account', ['tab' => 'security']))
            <a href="{{ $secHref }}" :href="secTask ? secTask.href : @js($secHref)" x-show="secTask" x-cloak wire:navigate role="menuitem" data-sec-row
               class="flex min-h-menu-row items-center gap-2.5 px-4 py-2 text-body text-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
                <x-bs-admin::icon name="ri-shield-flash" class="size-4 text-warning-text" x-show="warn" x-cloak />
                <x-bs-admin::icon name="ri-shield-check" class="size-4 text-info-text" x-show="! warn" x-cloak />
                {{ __('admin.sec_menu') }}
                <span class="ms-auto text-caption text-text-muted" x-text="secTask ? secTask.label : ''">{{ $secFirst['label'] ?? '' }}</span>
            </a>
        @endif

        {{-- The look of the admin for this user: opens the Customizer panel. Focus goes back to the
             user button first, so closing the panel returns it there (the menu item is hidden by then). --}}
        <button type="button" role="menuitem" aria-haspopup="dialog"
                @click="userOpen = false; $refs.userButton.focus(); $store.adminTheme.open = true"
                class="flex min-h-menu-row w-full items-center gap-2.5 px-4 py-2 text-body text-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
            <x-bs-admin::icon name="ri-palette" class="size-4 text-text-muted" />
            {{ __('admin.appearance') }}
            {{-- the scheme, and a text size other than the usual one by name --}}
            <span class="ms-auto text-end text-caption text-text-muted" data-look-meta
                  x-text="($store.adminTheme.schemeAuto ? @js(__('admin.account.scheme_auto')) : ($store.adminTheme.state.scheme === 'dark' ? @js(__('admin.theme_dark')) : @js(__('admin.theme_light'))))
                      + ({ lg: @js(' · '.__('admin.look_meta_lg')), xl: @js(' · '.__('admin.look_meta_xl')), xxl: @js(' · '.__('admin.look_meta_xxl')) }[$store.adminTheme.state.text_size] ?? '')">{{ __('admin.theme_light') }}</span>
        </button>

        {{-- The admin's own language: opens the list in place (the current one is ticked). --}}
        <button type="button" role="menuitem" @click="langOpen = ! langOpen" :aria-expanded="langOpen" aria-expanded="false"
                class="flex min-h-menu-row w-full items-center gap-2.5 px-4 py-2 text-body text-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
            <x-bs-admin::icon name="ri-translate-2" class="size-4 text-text-muted" />
            {{ __('admin.ui_language') }}
            <span class="ms-auto text-caption text-text-muted">{{ $currentLocale['label'] }}</span>
        </button>
        <div x-show="langOpen" x-cloak role="group" aria-label="{{ __('admin.ui_language') }}">
            @foreach ($locales as $l)
                <a wire:navigate href="{{ \App\Modules\Admin\Support\AdminPlane::route('locale', ['set' => $l['code']]) }}" role="menuitem" lang="{{ $l['code'] }}"
                   @if ($l['active']) aria-current="true" @endif
                   @class([
                       'flex min-h-menu-row items-center gap-2.5 py-2 pe-4 ps-[1.875rem] text-body transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch',
                       'font-semibold text-primary-text' => $l['active'],
                       'text-text' => ! $l['active'],
                   ])>
                    <x-bs-admin::icon name="ri-check" @class(['size-4 shrink-0', 'invisible' => ! $l['active']]) />
                    {{ $l['label'] }}
                </a>
            @endforeach
        </div>

        {{-- Light / dark, the same switch as the topbar button (which only shows from 768px). --}}
        <button type="button" role="menuitem"
                @click="$store.adminTheme.set('scheme', $store.adminTheme.state.scheme === 'dark' ? 'light' : 'dark')"
                class="flex min-h-menu-row w-full items-center gap-2.5 px-4 py-2 text-body text-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
            <x-bs-admin::icon name="ri-moon" class="size-4 text-text-muted" x-show="$store.adminTheme.state.scheme !== 'dark'" />
            <x-bs-admin::icon name="ri-sun" class="size-4 text-text-muted" x-show="$store.adminTheme.state.scheme === 'dark'" x-cloak />
            <span x-text="$store.adminTheme.state.scheme === 'dark' ? @js(__('admin.switch_to_light')) : @js(__('admin.switch_to_dark'))">{{ __('admin.switch_to_dark') }}</span>
        </button>

        <div class="my-1 border-t border-border"></div>
        {{-- «Khóa màn hình» (partials/screen-lock): only on a website's admin, never while staff are signed in as the member,
             nor for a member with no way to unlock (neither a password nor the app): for them it would be a sign-out that keeps no text.
             The focus goes to the avatar first, so unlocking brings the keyboard back there,
             and the page does not scroll for it. --}}
        @if (! \App\Modules\Admin\Support\AdminPlane::isPlatform() && ! app(\App\Modules\Identity\Support\SupportSession::class)->active() && \App\Modules\Admin\Support\ScreenLock::canOpen(auth()->user()))
            <button type="button" role="menuitem" data-lock-menu
                    @click="userOpen = false; $refs.userButton.focus({ preventScroll: true }); window.bsLockScreen?.()"
                    class="flex min-h-menu-row w-full items-center gap-2.5 px-4 py-2 text-body text-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
                <x-bs-admin::icon name="ri-lock-2" class="size-4 text-text-muted" />
                {{ __('admin.lock.menu') }}
            </button>
        @endif
        {{-- Asks first (a slip of the finger would cost a sign-in); a dialog that cannot load signs out as before.
             The menu closes and focus moves to the avatar first, so «Hủy» brings the keyboard back there.
             The session dialog submits this form itself, without asking. --}}
        <form method="POST" action="{{ \App\Modules\Admin\Support\AdminPlane::route('logout') }}" role="none" data-bs-signout>
            @csrf
            <button type="submit" role="menuitem"
                    x-on:click.prevent="userOpen = false; $refs.userButton.focus(); $bsConfirm({ icon: 'logout', title: @js(__('admin.logout_ask_title', ['name' => app(\App\Modules\Shared\Support\PlatformBrand::class)->name()])), text: @js(__('admin.logout_ask_text')), confirm: @js(__('admin.logout')), cancel: @js(__('admin.cancel')) }).catch(() => true).then((ok) => ok && $el.form.requestSubmit())"
                    class="flex min-h-menu-row w-full items-center gap-2.5 px-4 py-2 text-body text-danger-text transition-colors hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
                <x-bs-admin::icon name="ri-logout-box-r" class="size-4" />
                {{ __('admin.logout') }}
            </button>
        </form>
    </div>
</div>
