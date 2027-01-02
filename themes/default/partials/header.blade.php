{{-- Storefront primary navigation (design.md §13). The menu is resolved server-side to a
     primitive tree (label/url/active/children) and rendered here: semantic, zero-JS, a11y
     (landmark + aria-current). Renders nothing when no menu is bound to the region, so an
     unconfigured site is never a dead-end. Values are Blade-escaped (URLs pre-sanitized).
     A site with the `storefront.header` setting gets the rich header (top bar, text size,
     mobile menu panel) instead; $header is that setting, already normalized.
     A header saved as rows ($headerRows, PageChrome) is printed from them, its notice included.
     Above it, outside <header>, the site's notice bar when $noticeBar holds this language's text: plain
     text printed by the server, which scrolls away with the page.
     A page may ask for the same header over its first picture, or only once the visitor has scrolled ($frame,
     PageFrame): a box then stands around it (not around a notice that scrolls away above the picture) for sf-frame.css to name (the rows lie over a
     picture by themselves). The second is hidden by the small script printed here, which the CSP allows by its
     hash: before the first paint, and never without a script. --}}
@php
    $sfLate = ($frame['head'] ?? 'site') === 'scroll';
    $sfOver = ($frame['head'] ?? 'site') === 'over' && empty($headerRows)
        && \App\Modules\Theme\Chrome\StorefrontChrome::opensWithPicture($leadBlock ?? null, $firstBlock ?? (is_string($band ?? null) ? $band : ''));
@endphp
@if ($sfLate)
<div class="sf-late">
<script>{!! \App\Modules\Theme\Chrome\StorefrontChrome::LATE_HEADER_BOOT !!}</script>
@endif
@if (($noticeBar ?? null) !== null)
    <div class="sf-notice">
        <div class="sf-container">
            <p>{{ $noticeBar }}</p>
        </div>
    </div>
@endif
@if ($sfOver)
<div class="sf-over">
@endif
@if (! empty($headerRows))
@include('theme::partials.rows.header', $sfLate ? ['firstBlock' => ''] : [])
@elseif (! empty($header))
@include('theme::partials.header-bar')
@elseif (! empty($menu) || ! empty($brand['logo']))
    <header class="site-header">
        @if (! empty($brand['logo']))
            {{-- Brand logo = a server-resolved media URL (Storefront BrandImages: the site
                 profile's logo, or the older brand setting's URL until it is first saved; not
                 author Page-JSON), linked home. width/height reserve space (no CLS). Low priority, as in the
                 rich header: it loads at once but lets the page's main photo go first. --}}
            <a class="site-header__brand" href="{{ $homeUrl ?? '/' }}" aria-label="{{ $brand['name'] ?? __('storefront.home') }}">
                <img class="site-header__logo" src="{{ $brand['logo'] }}" alt="{{ $brand['name'] ?? '' }}" width="156" height="40" fetchpriority="low">
            </a>
        @endif
        @if (! empty($menu))
            <nav class="site-nav" aria-label="{{ __('storefront.nav_main') }}">
                @include('theme::partials.menu-list', ['items' => $menu, 'level' => 0])
            </nav>
        @endif
    </header>
@endif
@if ($sfLate || $sfOver)
@if ($sfOver)
{{-- Without a script the phone menu is open below the bar: the header then takes its room. --}}
<noscript><style>@@media (max-width:1279.98px){.sf-over>.sf-header{height:auto}}</style></noscript>
@endif
</div>
@endif
