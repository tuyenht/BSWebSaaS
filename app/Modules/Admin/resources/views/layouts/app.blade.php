<!doctype html>
{{-- The chrome data-* attributes (resolved app→site→user) SSR here so the first paint
     is already themed; <html> survives wire:navigate morphs. --}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full" @foreach ($chrome as $attr => $value) {{ $attr }}="{{ $value }}" @endforeach>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    {{-- CSRF token for fetch()-based admin endpoints (DAM presign/register/upload, theme prefs). --}}
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Where a request refused for an ended session sends the page (admin-session.js). --}}
    <meta name="bs-session-expired" content="{{ \App\Modules\Admin\Support\AdminPlane::route('session.expired') }}">
    <title>{{ $title ?? __('admin.dashboard') }} — {{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    @include('admin::partials.theme-boot')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('admin::partials.brand-tokens', ['navigates' => true])
    @livewireStyles
</head>
<body class="admin-shell min-h-full bg-bg font-sans text-body text-text antialiased" data-idle-lock="{{ app(\App\Modules\Admin\Support\IdleLock::class)->forPage(auth()->user()) }}">
{{-- Below 1024px the sidebar is a drawer the menu button opens: focus moves to its first item,
     Tab stays inside and the page behind does not scroll. Esc or the overlay closes it and focus
     goes back to the menu button; the page stays readable to screen readers, so they can also
     close it with the menu button (the open drawer covers it for touch and mouse, as in the
     design). Opening the theme panel closes the drawer, and so does a link that starts opening another
     page (bs-nav-start, admin-nav-loading.js), so the «Đang mở trang…» layer shows. The closed drawer is
     inert. `mobile` (below 1024px) comes from the menu itself (admin-menu-layouts.js), which closes the drawer
     when the width crosses that line. --}}
<div x-data="{
        open: false,
        mobile: false,
        {{-- two columns, where it does not stand beside the page: the second column shown over the page, and the button that opened it (admin-menu-layouts.js) --}}
        column: false,
        from: null,
        {{-- two columns: the chosen entry's list is in sight --}}
        listed: false,
        {{-- what the top bar's menu button opens and closes from 1024px: the full menu, or in two columns the second column --}}
        get menuShown() {
            const look = this.$store.adminTheme;
            return look.state.layout === 'twocolumn' ? this.listed : ! look.folded;
        },
        init() {
            const root = this.$el;
            this.$watch('$store.adminTheme.open', (value) => {
                if (value) {
                    this.open = false;
                    this.column = false;
                }
            });
            this.$watch('open', (value) => {
                if (value) {
                    this.$nextTick(() => root.querySelector('#admin-sidebar nav :is(a[href], button)')?.focus());
                }
            });
        },
        close() {
            if (this.column) {
                this.column = false;
                this.$nextTick(() => this.from?.focus());
                return;
            }
            if (! this.open) {
                return;
            }
            this.open = false;
            this.$nextTick(() => this.$refs.menuButton?.focus());
        },
     }"
     @keydown.escape.window="close()" @bs-nav-start.window="close()" class="admin-shell-wrapper min-h-screen">

    {{-- Mobile overlay --}}
    <div x-show="open || column" @click="close()" x-cloak :class="{ 'lg:hidden': ! column }"
         x-transition:enter="transition-opacity duration-150 motion-reduce:transition-none" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
         x-transition:leave="transition-opacity duration-150 motion-reduce:transition-none" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-30 bg-gray-900/40 lg:hidden"></div>

    {{-- Sidebar (Velzon dark vertical). `admin-sidebar` is the [data-layout-position] flip hook. --}}
    @php
        // Two columns: the menu's entries as icons, the chosen entry's own list beside them. The open page's entry is
        // chosen; when it has no list, there is no second column on that page until the member asks for one.
        $menuEntries = collect($navSections)->flatMap(fn ($section) => $section->items);
        $chosenGroup = $menuEntries->first(fn ($item) => $item->hasChildren() && $item->active)?->key ?? '';
        $groupNames = $menuEntries->filter(fn ($item) => $item->hasChildren())->mapWithKeys(fn ($item) => [$item->key => $item->label])->all();
        // The size choice (or a settings page's fold) hides the full menu, or in two columns the second column.
        $menuFolded = ($chrome['data-sidebar-size'] ?? 'lg') === 'sm' || isset($chrome['data-sidebar-fold'])
            || (($chrome['data-layout'] ?? 'vertical') === 'twocolumn' && $chosenGroup === '');
    @endphp
    {{-- The closed menu is off a narrow screen from the first paint: `-translate-x-full lg:translate-x-0` stand in
         `class` too, and Alpine takes them away while the menu is open. --}}
    <aside id="admin-sidebar"
        x-data="bsAdminMenu(@js($chosenGroup), @js((object) $groupNames))"
        x-on:bs-nav-place.window="$nextTick(() => placed())"
        x-on:bs-nav-start.window="drop = ''"
        x-on:bs-nav-fold.window="toggleColumn($event.detail)"
        x-on:livewire:navigating.document="unfit()"
        @keydown.escape.window="escaped()"
        @if ($chosenGroup !== '') data-column @endif :data-column="group !== '' ? '' : null"
        :data-column-over="column ? '' : null"
        x-trap.noscroll.noautofocus="(open && mobile) || column"
        :role="(open && mobile) || column ? 'dialog' : null"
        :aria-label="(open && mobile) || column ? @js(__('admin.menu')) : null"
        x-effect="$el.inert = mobile && ! open"
        class="admin-sidebar fixed inset-y-0 left-0 z-40 flex w-(--sidebar-width) -translate-x-full flex-col lg:translate-x-0 bg-sidebar-bg text-sidebar-fg transition-all duration-200 motion-reduce:transition-none"
        :class="{
            'translate-x-0': open,
            '-translate-x-full lg:translate-x-0': !open
        }">
        {{-- Faint sidebar texture (data-sidebar-image); z-index:-1 keeps it behind the ink. --}}
        <div class="sidebar-background" aria-hidden="true"></div>

        {{-- Brand (from config — white-label safe) --}}
        <div class="flex h-[var(--spacing-header)] shrink-0 items-center px-4">
            <a href="{{ route('admin.dashboard') }}" wire:navigate data-nav-warm data-nav-title="{{ __('admin.dashboard') }}" class="sidebar-brand-link flex w-full items-center justify-center gap-2.5 text-sidebar-brand">
                <x-bs-admin::brand-logo />
            </a>
        </div>

        {{-- Two columns: what stands above the chosen entry's list: the full logo in the top bar's height and the entry's
             name, which its list carries too. Over the page the column lies on the menu button: a second press on that spot
             closes it. The rail's icons name themselves in one bubble (hover and focus). --}}
        <div class="nav-column" @click="column && close()" aria-hidden="true">
            <div class="nav-column-logo">
                <a href="{{ route('admin.dashboard') }}" wire:navigate data-nav-warm data-nav-title="{{ __('admin.dashboard') }}" tabindex="-1"><x-bs-admin::brand-logo /></a>
            </div>
            <p class="nav-column-title" x-text="names[group] ?? ''">{{ $groupNames[$chosenGroup] ?? '' }}</p>
        </div>
        {{-- The website switcher (design board 01): the whole button, or its mark alone on a menu of icons (admin-site-switcher.css). --}}
        @if ($siteSwitch !== null)
            @include('admin::partials.site-switch-button', ['look' => 'full', 'place' => 'site-switch-full shrink-0 px-3 pt-2.5 pb-1.5'])
            @include('admin::partials.site-switch-button', ['look' => 'tile', 'place' => 'site-switch-rail shrink-0 justify-center pt-2.5 pb-1'])
        @endif
        <span class="nav-tip rounded bg-gray-900 px-2 py-1 text-caption text-white shadow-card" x-show="tip !== ''" x-cloak x-text="tip" :style="{ top: tipTop + 'px', left: tipLeft + 'px' }" aria-hidden="true"></span>

        {{-- Nav: Velzon grouped visual on the dynamic, RBAC/tenant-scoped $navItems --}}
        @php
            // Accordion: exactly ONE group open at a time = the active page's group (server-
            // resolved), re-synced after each wire:navigate via the morph-updated data-active-group.
            $navItems = collect($navSections)->flatMap(fn ($section) => $section->items);
            $activeGroup = $navItems->first(fn ($i) => $i->hasChildren() && $i->active)?->key ?? '';
            // The page's trail (⌂ › entry › child) from the same menu, shown above the page. An error
            // page inside the frame has none: its board keeps only the menu and the top bar, and its
            // heading already says where the reader is. Below 600px (and on a short landscape screen) a
            // top-level screen sits 12px under the bar and its trail gives its room to the screen: the
            // way back is the menu.
            $shellNav = app(\App\Modules\Admin\Navigation\AdminNav::class);
            $trail = empty($errorFrame) ? $shellNav->trail($navItems, isset($title) ? (string) $title : null) : [];
            $topLevel = empty($errorFrame) && $shellNav->onTopLevelScreen();
            $trailTop = $trail !== [] && $topLevel;
            // The current page's row (its group's only while that group is closed or the rail is collapsed): white
            // ink, the active fill and an inset bar on the left — told apart by shape, not only by
            // color, now that resting items are white/.85. Links also carry aria-current: "page" on the
            // page itself, "true" on a screen below it (a post being edited, under its list).
            $currentRow = 'text-sidebar-fg-active bg-sidebar-active shadow-[inset_3px_0_0_var(--color-sidebar-fg-active)]';
        @endphp
        <nav id="admin-nav" class="flex-1 overflow-y-auto px-3 py-3"
             x-data="bsAdminNav(@js($activeGroup), @js($currentRow))"
             data-active-group="{{ $activeGroup }}"
             x-on:livewire:navigated.document="openGroup = current = $el.dataset.activeGroup"
             x-on:bs-nav-place.window="place($event.detail)"
             x-on:livewire:navigating.document="leaving()"
             x-on:pagehide.window="leaving()"
             @pointerover="name($event)" @pointerleave="tip = ''" @focusin="name($event)"
             @keydown="keys($event)" @focusout="tip = ''; blurred($event)" @click="pressed($event)" @click.outside="drop = ''"
             @scroll="tip = ''; scrolled()">
            {{-- wire:navigate draws a new sidebar on every page: it starts where the reader left the
                 old one, with the current page's link in view (resources/js/admin-nav.js). The
                 listeners sit on the element, so they leave with it instead of piling up on the document. --}}
            {{-- Fully dynamic nested tree (AdminNav: entitlement ∩ RBAC, active resolved there), cut
                 into headed groups (Nội dung · Công cụ · Hệ thống). A node with children renders as an
                 expandable group (open by default when active); leaves are links. On the collapsed rail
                 a heading becomes a thin divider; the first heading draws none. --}}
            @php $firstHeading = true; @endphp
            @foreach ($navSections as $section)
            @if ($section->label !== null)
                <p id="admin-nav-{{ $section->key }}" @if ($firstHeading) data-first @endif
                   class="sidebar-heading px-2 pb-1.5 pt-[0.9375rem] text-caption font-semibold text-sidebar-title">
                    <span class="sidebar-label">{{ $section->label }}</span>
                </p>
                @php $firstHeading = false; @endphp
            @endif
            <ul class="space-y-1" data-nav-list="{{ $section->key }}" @if ($section->label !== null) aria-labelledby="admin-nav-{{ $section->key }}" @endif>
                @foreach ($section->items as $item)
                    <li data-nav-top="{{ $item->key }}" data-nav-home="{{ $section->key }}"
                        @if ($item->hasChildren() && $item->key === $chosenGroup) data-chosen @endif
                        @if ($item->hasChildren()) :data-chosen="group === '{{ $item->key }}' ? '' : null" :data-drop="drop === '{{ $item->key }}' ? '' : null" @pointerenter="hover($event, '{{ $item->key }}')" @pointerleave="unhover($event)" @endif>
                        @if ($item->hasChildren())
                            <div>
                                {{-- Reference state script (_vertical.scss 85-123): an EXPANDED group brightens
                                     (link + arrow follow the active color even when it is not the active page's
                                     group), and the ACTIVE group keeps its arrow rotated down + bright even while
                                     the accordion has another group open (.collapsed.active::after stays at 90°). --}}
                                <button type="button" aria-label="{{ $item->label }}"
                                        @click="press('{{ $item->key }}', $el)"
                                        {{-- a plain heading inside «Khác»: its list carries the name --}}
                                        :disabled="flat('{{ $item->key }}')" :aria-hidden="flat('{{ $item->key }}') ? 'true' : null"
                                        {{-- «true», never «page»: the entry inside is the page. Said only in the two other layouts, while the list that holds it is not in sight --}}
                                        :aria-current="hiddenHere('{{ $item->key }}') ? 'true' : null"
                                        aria-expanded="{{ $item->key === $activeGroup ? 'true' : 'false' }}"
                                        :aria-expanded="expanded('{{ $item->key }}')"
                                        {{-- The current page's group (design board 01, barOn): while it is open its
                                             child link carries the bar, so the group row only turns bold and bright —
                                             one marked row, not two. Closed (another group opened) it takes the bar
                                             back, and on the collapsed rail (.is-trail in admin-chrome.css) it always
                                             has it, so the reader still sees where they are. groupLook()
                                             keeps this row right when the place changes while the page stays. --}}
                                        :class="groupLook('{{ $item->key }}')"
                                        @class([
                                            'group flex min-h-control w-full cursor-pointer items-center gap-3 px-3 py-2.5 text-body transition-colors hover:text-sidebar-fg-hover any-pointer-coarse:min-h-hit',
                                            'font-medium' => ! $item->active,
                                            'is-trail font-semibold text-sidebar-fg-active' => $item->active,
                                        ])>
                                    <x-bs-admin::icon :name="$item->icon ?? 'doc'" class="size-5 shrink-0" />
                                    <span class="sidebar-label flex-1 text-start">{{ $item->label }}</span>
                                    {{-- Slim reference glyph (~1.05rem), color:inherit — brightens with the states
                                         above; rotates down when open OR when this is the active page's group. --}}
                                    {{-- 12px frame: the reference's font glyph fills only ~half its 1.05rem em-box,
                                         so an SVG at the same frame size reads ~1.5× bigger — measured against the
                                         reference screenshot, 12px lands the same visual arrow size. --}}
                                    {{-- The server draws the open group as Alpine will (arrow down, links shown), so the
                                         first paint already has its final shape: nothing below it moves when Alpine starts. --}}
                                    <x-bs-admin::icon name="arrow-right-s" :class="'nav-caret sidebar-label size-[calc(0.9375rem+var(--user-text-boost))] shrink-0 transition-transform'.($item->active ? ' rotate-90' : '')" ::class="{ 'rotate-90': openGroup === '{{ $item->key }}' || current === '{{ $item->key }}' }" />
                                </button>
                                <ul x-show="openGroup === '{{ $item->key }}'" @if ($item->key !== $activeGroup) x-cloak @endif aria-label="{{ $item->label }}" class="mt-1 space-y-0.5 ps-4">
                                    @foreach ($item->children as $child)
                                        <li>
                                            <a href="{{ $child->url }}" wire:navigate @unless ($child->active) data-nav-warm @endunless @if ($child->active) aria-current="{{ $child->ariaCurrent() }}" @endif
                                               data-nav-entry="{{ $child->key }}"
                                               @class([
                                                   'flex min-h-control items-center gap-2.5 px-3 py-2 text-small transition-colors hover:text-sidebar-fg-hover any-pointer-coarse:min-h-hit',
                                                   $currentRow => $child->active,
                                               ])>
                                                <span class="h-[1.5px] w-1.5 shrink-0 rounded-full bg-current opacity-60"></span>
                                                <span class="sidebar-label">{{ $child->label }}</span>
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @else
                            <a href="{{ $item->url }}" wire:navigate @unless ($item->active) data-nav-warm @endunless aria-label="{{ $item->label }}" @if ($item->active) aria-current="{{ $item->ariaCurrent() }}" @endif
                               @class([
                                   'group flex min-h-control w-full items-center gap-3 px-3 py-2.5 text-body font-medium transition-colors hover:text-sidebar-fg-hover any-pointer-coarse:min-h-hit',
                                   $currentRow => $item->active,
                               ])>
                                <x-bs-admin::icon :name="$item->icon ?? 'doc'" class="size-5 shrink-0" />
                                <span class="sidebar-label">{{ $item->label }}</span>
                                @if ($item->badge !== null)
                                    {{-- Work waiting on this person; hidden with the labels when the rail collapses. --}}
                                    <span class="nav-badge sidebar-label ml-auto rounded-full bg-danger px-1.5 py-0.5 text-caption font-bold leading-none text-white">{{ $item->badge }}</span>
                                @endif
                            </a>
                        @endif
                    </li>
                @endforeach
            </ul>
            @endforeach
            {{-- Horizontal: the entries that do not fit the row move in here (admin-menu-layouts.js). --}}
            <div class="nav-more" data-nav-more data-nav-top="+more" hidden :data-drop="drop === '+more' ? '' : null"
                 @pointerenter="hover($event, '+more')" @pointerleave="unhover($event)">
                <button type="button" @click="toggleDrop('+more')" aria-expanded="false" :aria-expanded="drop === '+more'" :aria-current="moreHere && drop !== '+more' ? 'true' : null" :class="{ 'is-trail font-semibold': moreHere }"
                        class="flex min-h-control cursor-pointer items-center py-2.5 text-body font-medium transition-colors any-pointer-coarse:min-h-hit">
                    <x-bs-admin::icon name="ri-more-2-fill" class="size-5 shrink-0" />
                    <span>{{ __('admin.nav_more') }}</span>
                    {{-- the work waiting on the entries that moved in here --}}
                    <span data-nav-more-badge hidden class="nav-badge rounded-full bg-danger px-1.5 py-0.5 text-caption font-bold leading-none text-white"></span>
                    <x-bs-admin::icon name="arrow-right-s" class="nav-caret size-[calc(0.9375rem+var(--user-text-boost))] shrink-0 transition-transform" />
                </button>
                <ul x-cloak></ul>
            </div>
        </nav>
    </aside>

    {{-- Content column. An add or edit screen is a child screen: on a phone its own bar replaces the top bar
         (data-child-screen, admin-editor.css). --}}
    <div class="admin-content flex min-h-screen flex-col pl-0 transition-all duration-200 motion-reduce:transition-none lg:pl-(--sidebar-width)"
         @if (request()->routeIs('admin.entries.create', 'admin.entries.edit', 'admin.catalog.create', 'admin.catalog.edit')) data-child-screen @endif>

        {{-- Support session: the bar stays above the topbar, which then sticks under it. --}}
        @include('admin::partials.support-bar')

        {{-- Topbar. `admin-topbar` is the [data-layout-position] flip hook.
             Reference paddings: .75rem start · 1.5rem end (navbar-header), so the user slab
             keeps the same balanced right gap as the content gutter below. --}}
        <header class="admin-topbar sticky top-0 z-20 flex h-[var(--spacing-header)] items-center gap-3 border-b border-topbar-border bg-topbar ps-3 pe-6 shadow-card">
            <button type="button" x-ref="menuButton" @click="open ? close() : (open = true)" aria-label="{{ __('admin.menu') }}"
                    aria-controls="admin-sidebar" aria-expanded="false" :aria-expanded="open ? 'true' : 'false'"
                    class="group grid size-control shrink-0 any-pointer-coarse:size-hit place-items-center rounded-xl text-topbar-fg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-topbar-fg lg:hidden">
                {{-- Below 1024px the menu button sits on a filled 36px tile (the board's phone and tablet bar). --}}
                <span class="grid size-9 place-items-center rounded-[0.625rem] bg-topbar-hover transition-[filter] group-hover:brightness-90 group-active:brightness-80">
                    <x-bs-admin::icon name="menu" class="size-5" />
                </span>
            </button>
            <button type="button" @click="$store.adminTheme.state.layout === 'twocolumn' ? $dispatch('bs-nav-fold', $el) : $store.adminTheme.toggleSidebar()"
                    aria-label="{{ $menuFolded ? __('admin.expand_menu') : __('admin.collapse_menu') }}" :aria-label="menuShown ? @js(__('admin.collapse_menu')) : @js(__('admin.expand_menu'))"
                    aria-controls="admin-nav" aria-expanded="{{ $menuFolded ? 'false' : 'true' }}" :aria-expanded="menuShown ? 'true' : 'false'"
                    {{-- two columns: a menu with no list has no second column to open --}}
                    @if ($groupNames === []) data-no-lists @endif
                    class="topbar-fold hidden size-control any-pointer-coarse:size-hit place-items-center rounded text-topbar-fg transition-colors hover:bg-topbar-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-topbar-fg lg:grid">
                <x-bs-admin::icon name="menu" class="size-5" />
            </button>

            {{-- Below 1024px the menu button is followed by the brand mark (the sidebar holds it from 1024px). --}}
            {{-- Owner rule (04/12/2026): the logo keeps its look on hover — no background or colour change; keyboard focus keeps its ring. --}}
            <a href="{{ route('admin.dashboard') }}" wire:navigate data-nav-warm data-nav-title="{{ __('admin.dashboard') }}" aria-label="{{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}" title="{{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}"
               class="topbar-logo -ms-1 inline-flex h-hit min-w-hit shrink-0 items-center justify-center rounded px-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-topbar-fg lg:hidden">
                <x-bs-admin::brand-logo context="topbar" />
            </a>

            {{-- The website switcher in the top bar: its mark from 768px to the drawer's end and, with the menu as a row, up to 1280px; with the website's name from there. --}}
            @if ($siteSwitch !== null)
                @include('admin::partials.site-switch-button', ['look' => 'tile', 'place' => 'site-switch-top shrink-0'])
                @include('admin::partials.site-switch-button', ['look' => 'compact', 'place' => 'site-switch-top-named shrink-0'])
            @endif

            {{-- Search (board 01): the shared field, drop-down and phone search, with the website's addresses and words.
                 Not for a member who must turn the authenticator app on first ($held): every search would be refused. --}}
            @php $held = request()->attributes->has(\App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator::HELD); @endphp
            @if (! $held)
                @include('admin::partials.topbar-search', [
                    'quickUrl' => route('admin.search.quick'),
                    'allUrl' => \Illuminate\Support\Facades\Route::has('admin.search') ? route('admin.search') : '',
                    'placeholders' => [__('admin.search_placeholder'), __('admin.search_placeholder_2'), __('admin.search_placeholder_3'), __('admin.search_placeholder_4'), __('admin.search_placeholder_5')],
                    'hint' => __('admin.search_quick_hint'),
                    'words' => [
                        'status' => collect(['published', 'draft', 'scheduled', 'private', 'pending', 'archived'])
                            ->mapWithKeys(fn (string $s): array => [$s => __('entries.status_'.$s)])->all(),
                        'post' => __('admin.search_quick_post'),
                    ],
                    'glyphs' => ['screen' => 'ri-arrow-right-up', 'page' => 'ri-pages', 'post' => 'ri-article', 'product' => 'ri-shopping-bag-3', 'member' => 'ri-team', 'settings' => 'ri-settings-3'],
                ])
            @endif

            {{-- Right cluster: (phone) search · language · fullscreen · light/dark · notifications · user.
                 Below 768px the language and light/dark buttons step out: the user menu carries both. --}}
            <div class="ms-auto flex items-center gap-1">
                @includeWhen(! $held, 'admin::partials.topbar-search-trigger')
                @include('admin::partials.topbar-tools')
                @include('admin::partials.topbar-user')
            </div>
        </header>
        {{-- How the payment of the website's plan stands; an error page keeps only the menu and the top bar,
             and so does the account page of a member who must turn the authenticator app on first. --}}
        @if (empty($errorFrame) && ! $held)
            <livewire:admin.payment-band />
        @endif

        {{-- Page content --}}
        {{-- «Đang mở trang…» while a wire:navigate page is on its way: the bar here, the layer over <main> (admin-nav-loading.js). --}}
        <x-bs-admin::nav-loading />
        <main data-nav-area {{-- focus-ring-ok: no control; a script puts the reader here once the band they pressed is gone --}} @class(['flex-1 p-4 outline-none lg:p-6', 'max-[599.98px]:pt-3 [@media(max-height:500px)]:pt-3' => $topLevel]) @if ($topLevel) data-top-level @endif>
            <x-bs-admin::nav-loading part="veil" />
            @include('admin::partials.session-guard')
            @include('admin::partials.site-closed')
            {{-- One trail per page: none on the dashboard, nor where the screen draws its own header or trail. --}}
            @if ($trail !== [])
                <x-bs-admin::breadcrumb :items="$trail" :class="$trailTop ? 'mb-2 max-[599.98px]:hidden [@media(max-height:500px)]:hidden' : 'mb-2'" />
            @endif
            {{ $slot }}
        </main>

        @include('admin::partials.admin-footer')
    </div>
</div>
@if ($siteSwitch !== null)
    @include('admin::partials.site-switch-panel')
@endif
@include('admin::partials.customizer')
@if (! app(\App\Modules\Identity\Support\SupportSession::class)->active())
    @include('admin::partials.screen-lock')
@endif
@livewireScripts
</body>
</html>
