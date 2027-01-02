{{--
    Rich storefront header (site setting `storefront.header`, normalized into $header): an optional
    top bar (contact items, language switch) that scrolls away, then the main bar
    — logo, the desktop menu at the bar's right end from lg (from xl when it is too wide for a
    laptop: sf-header--menu-xl), the menu button and its panel below that (the phone menu when the
    site set one, else the main menu) — which stays at the
    top. One <header> landmark holds both; it sticks with the top bar's height scrolled off, so no
    script runs on scroll and nothing shifts. Every value is Blade-escaped; links come validated.
    The text size lives in the phone menu (drawer) as three joined radio cells; only a header without a drawer keeps
    the button in the top bar (below lg). While the phone bottom bar carries a call, the top bar's phone items step aside
    under 768px, and a width band where the top bar would hold nothing draws no top bar at all.
--}}
@php
    // every public language of the site (PageChrome: StorefrontChrome::languages), none for a one-language site
    $sfLanguages = $languages ?? [];
    // The phone menu shows three levels at most: deeper rows follow their level-3 row as level-3 rows (StorefrontChrome::drawerCapDepth).
    $drawerMenu = \App\Modules\Theme\Chrome\StorefrontChrome::drawerCapDepth(! empty($mobileMenu) ? $mobileMenu : ($menu ?? []));
    $sfFsTop = $header['text_size'] && empty($drawerMenu);
    // The phone bottom bar (under 768px) and whether it carries the call: then the header's own copies
    // of the call (the corner icon, the top bar's phone items) step aside there.
    $sfBar = ! empty($floatingContact) && $floatingContact['layout'] !== 'vertical';
    $sfBarCells = $sfBar ? $floatingContact['bar'] : [];
    $sfBarCalls = in_array('phone', array_column($sfBarCells, 'key'), true);
    // Which width bands the top bar has something to show in: xs <640, sm 640–767, md 768–1023, lg ≥1024.
    $sfBands = ['xs' => ['xs'], 'sm' => ['xs', 'sm'], 'md' => ['xs', 'sm', 'md'], 'lg' => ['xs', 'sm', 'md', 'lg']];
    $sfBelow = ['xs' => ['sm', 'md', 'lg'], 'sm' => ['md', 'lg'], 'md' => ['lg'], 'lg' => []];
    $sfTopOff = [];
    foreach ($sfBands as $band => $froms) {
        $shows = $sfLanguages !== [] || ($sfFsTop && $band !== 'lg');
        foreach ($header['top_bar'] as $item) {
            $stepsAside = $sfBarCalls && $item['kind'] === 'phone' && in_array($band, ['xs', 'sm'], true);
            $shows = $shows || (! $stepsAside && (in_array($item['from'], $froms, true) || in_array($item['below'], $sfBelow[$band], true)));
        }
        if (! $shows) {
            $sfTopOff[] = $band;
        }
    }
    $sfTopBar = count($sfTopOff) < 4;
    $sfTopOffClass = $sfTopBar ? implode('', array_map(static fn (string $band): string => ' sf-header--top-off-'.$band, $sfTopOff)) : '';
    // a menu too wide for a 1024px laptop keeps the menu button up to 1280px (StorefrontChrome::menuNeedsXl)
    // (the search button at the end of the menu row counts against that room)
    $sfSearch = ! empty($search) ? $search : null;
    $sfMenuXl = ! empty($menu) && \App\Modules\Theme\Chrome\StorefrontChrome::menuNeedsXl($menu, $sfSearch !== null);
    $sfSizes = ['m' => __('storefront.text_size_m'), 'l' => __('storefront.text_size_l'), 'xl' => __('storefront.text_size_xl')];
    // a top-bar text that is only a number keeps its groups in their order in right-to-left text
    $sfNumber = static fn (array $item): string => $item['kind'] === 'phone' && preg_match('/\A\+?[\d\s.\-()]+\z/u', $item['text']) === 1 ? ' dir="ltr"' : '';
@endphp
<header class="sf-header{{ $header['sticky'] ? ' sf-header--sticky' : '' }}{{ $sfTopBar ? ' sf-header--topbar' : '' }}{{ $sfMenuXl ? ' sf-header--menu-xl' : '' }}{{ $sfTopOffClass }}">
    @if ($sfTopBar)
        <div class="sf-topbar">
            <div class="sf-container sf-topbar__inner">
                <ul class="sf-topbar__items">
                    @foreach ($header['top_bar'] as $item)
                        <li class="sf-topbar__item sf-from-{{ $item['from'] }}{{ $item['below'] !== null ? ' sf-below-'.$item['below'] : '' }}{{ $sfBarCalls && $item['kind'] === 'phone' ? ' sf-topbar__item--bar' : '' }}">
                            @if ($item['href'] !== null)
                                <a class="sf-topbar__link" href="{{ $item['href'] }}">@include('theme::partials.sf-icon', ['name' => $item['kind'], 'size' => 16])<span{!! $sfNumber($item) !!}>{{ $item['text'] }}</span></a>
                            @else
                                @include('theme::partials.sf-icon', ['name' => $item['kind'], 'size' => 16])<span{!! $sfNumber($item) !!}>{{ $item['text'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
                <div class="sf-topbar__tools">
                    @if ($sfLanguages !== [])
                        <nav class="sf-lang" aria-label="{{ __('storefront.language') }}">
                            <ul class="sf-lang__list">
                                @foreach ($sfLanguages as $language)
                                    <li>
                                        <a class="sf-lang__link" href="{{ $language['href'] }}" hreflang="{{ $language['locale'] }}" lang="{{ $language['locale'] }}" @if ($language['current']) aria-current="true" @endif>{{ strtoupper($language['locale']) }}</a>
                                    </li>
                                @endforeach
                            </ul>
                        </nav>
                    @endif
                    @if ($sfFsTop)
                        <button type="button" class="sf-fs" data-fs-toggle
                            aria-label="{{ __('storefront.text_size_state', ['size' => $sfSizes['m']]) }}"
                            @foreach ($sfSizes as $step => $sfSizeName) data-label-{{ $step }}="{{ $sfSizeName }}" data-aria-{{ $step }}="{{ __('storefront.text_size_state', ['size' => $sfSizeName]) }}" @endforeach
                        >@include('theme::partials.sf-icon', ['name' => 'text-size', 'size' => 16])<span>{{ __('storefront.text_size') }}<span class="sf-fs__value">: <span data-fs-value>{{ $sfSizes['m'] }}</span></span></span></button>
                    @endif
                </div>
            </div>
        </div>
    @endif
    @php
        // The phone header's right corner. While the phone bottom bar is on, the call is hidden only where
        // that bar shows (under 768px; it carries the call itself), so a tablet keeps it. Where the call
        // steps aside (or the corner is set to search, or to the cart the site does not have yet), the
        // magnifier takes the corner: cart, then search, then nothing. A site with no bottom bar keeps the
        // call in the corner, so the magnifier stands before it there, on phones too (the menu has no search).
        $sfCallHref = \App\Modules\Shared\Support\SafeLink::tel($brand['phone'] ?? null);
        $sfCornerSetting = $header['mobile_corner'] ?? 'call';
        $sfCorner = $sfCornerSetting === 'call' && $sfCallHref !== null;
        $sfCornerSearch = $sfSearch !== null && in_array($sfCornerSetting, ['call', 'search', 'cart'], true);
        // both buttons in the corner on every width up to the menu button's last one
        $sfCornerPair = $sfCornerSearch && $sfCorner && ! $sfBar;
        // No menu assigned at all (neither the main nor the phone menu): the bar shows the site's phone, its number
        // written out, where the menu would stand; it wraps under the logo when both do not fit. The phone bottom
        // bar, where it carries the call, takes it there instead (under 768px), as with the corner call.
        $sfNoMenu = empty($menu) && empty($drawerMenu);
        $sfBarPhone = $sfNoMenu && $sfCallHref !== null;
        // Beside it the quote button: the site's contact page, else a call to the same number (then it steps aside
        // for the phone bottom bar as the phone does); without both, no button.
        $headerQuote = ($headerQuote ?? '') ?: null;
        $sfBarQuote = $sfNoMenu ? $headerQuote ?? $sfCallHref : null;
    @endphp
    <div class="sf-bar">
        <div class="sf-container sf-bar__inner{{ ! empty($drawerMenu) ? ' sf-bar__inner--drawer' : '' }}{{ $sfBarQuote !== null ? ' sf-bar__inner--nomenu' : '' }}{{ ! empty($drawerMenu) && $sfCornerPair ? ' sf-bar__inner--pair' : '' }}">
            @if (! empty($drawerMenu))
                <button type="button" class="sf-burger" aria-expanded="false" aria-controls="mobile-menu" data-menu-toggle
                    aria-label="{{ __('storefront.menu_open') }}" data-label-open="{{ __('storefront.menu_open') }}" data-label-close="{{ __('storefront.menu_close') }}">
                    <span class="sf-burger__open">@include('theme::partials.sf-icon', ['name' => 'menu', 'size' => 24])</span><span class="sf-burger__close">@include('theme::partials.sf-icon', ['name' => 'close', 'size' => 24])</span><span class="sf-burger__word">{{ __('storefront.menu_word') }}</span>
                </button>
            @endif
            @if (! empty($brand['logo']))
                {{-- The logo loads at once (no lazy) but at low priority: on the media host it would otherwise take the
                     connection ahead of the page's main photo, which is what the visitor waits for (measured on a phone profile). --}}
                <a class="sf-bar__brand" href="{{ $homeUrl ?? '/' }}">
                    <img class="sf-bar__logo" src="{{ $brand['logo'] }}" alt="{{ $brand['name'] ?? __('storefront.home') }}" width="156" height="40" fetchpriority="low">
                </a>
            @endif
            @if (! empty($menu))
                <nav class="sf-nav sf-nav--desk" aria-label="{{ __('storefront.nav_main') }}">
                    @include('theme::partials.nav-disclosure', ['items' => $menu, 'depth' => 0, 'idPrefix' => 'dsm', 'drawer' => false])
                    @if ($sfSearch !== null)
                        <span class="sf-sdiv" aria-hidden="true"></span>
                        @include('theme::partials.sf-search-button', ['href' => $sfSearch, 'place' => 'desk'])
                    @endif
                </nav>
            @elseif ($sfSearch !== null)
                @include('theme::partials.sf-search-button', ['href' => $sfSearch, 'place' => 'solo'])
            @endif
            @if ($sfBarQuote !== null)
                <div class="sf-bar__contact">
                @if ($sfBarPhone)
                <a class="sf-bar__phone{{ $sfBarCalls ? ' sf-bar__phone--hasbar' : '' }}" href="{{ $sfCallHref }}" aria-label="{{ __('storefront.call_number', ['phone' => $brand['phone']]) }}">@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => 20])<span dir="ltr">{{ $brand['phone'] }}</span></a>
                @endif
                <a class="sf-bar__quote{{ $sfBarCalls && $headerQuote === null ? ' sf-bar__quote--hasbar' : '' }}" href="{{ $sfBarQuote }}">{{ __('storefront.header_quote') }}</a>
                </div>
            @endif
            @if (! empty($drawerMenu))
                <span class="sf-bar__corner">@includeWhen($sfCornerSearch, 'theme::partials.sf-search-button', ['href' => $sfSearch, 'place' => 'corner'])@if ($sfCorner)<a class="sf-bar__call{{ $sfBar ? ' sf-bar__call--hasbar' : '' }}" href="{{ $sfCallHref }}" aria-label="{{ __('storefront.call_number', ['phone' => $brand['phone']]) }}">@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => 24])</a>@endif</span>
            @endif
        </div>
    </div>
    @if ($sfSearch !== null)
        {{-- The search panel: opens under the header (a script places it), as wide as the header's content,
             over the dimmed page; the header itself stays bright. Esc, the ✕ or a click outside closes it and
             focus goes back to the button. Without a script the buttons are links to the search page. --}}
        @include('theme::partials.search-panel')
    @endif
    @if (! empty($drawerMenu))
        {{-- The phone menu, shared with the header made of rows. --}}        {{-- The spaces as well are the page's, byte for byte. --}}
        @include('theme::partials.drawer')
    @endif
    {{-- Without scripts the menu drawer is simply open below the bar, and the text-size button
         (which needs a script) is not shown. --}}
    @include('theme::partials.header-noscript')
</header>
