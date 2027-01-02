<!doctype html>
<html lang="{{ $lang ?? 'vi' }}"{!! ($dir ?? 'ltr') === 'rtl' ? ' dir="rtl"' : '' !!}{!! empty($motionOff) ? '' : ' data-motion="off"' !!}>
<head>
@include('theme::partials.head')
@include('theme::partials.tracking', ['trackingSlot' => 'head'])
@include('theme::partials.embed-code', ['embedSlot' => 'head'])
</head>
<body>
@include('theme::partials.embed-code', ['embedSlot' => 'body_top'])
    <a class="sf-skip" href="#noi-dung"@if (! empty($preview)) target="_self"@endif>{{ __('storefront.skip_to_content') }}</a>
@include('theme::partials.consent-bar')
@if (! empty($preview))
    <p class="sf-preview" role="note">{{ __(! empty($previewLive) ? 'storefront.preview_band_live' : 'storefront.preview_band') }}</p>
@endif
@if (($frame['head'] ?? 'site') !== 'none')
{{-- The bar of links to the page's sections stands between the header and the first block: the header then lies over no picture. --}}    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null, 'firstBlock' => ($pageContents ?? []) !== [] ? '' : (($band ?? '') !== '' ? $band : $sections)])
@endif
@if (($pageContents ?? []) !== [])
@include('theme::partials.page-contents')
@endif
    {{--
        Single h1 per page (a11y + SEO invariant). For pages whose first section is a hero
        block, the CSS rule `main:has(.hero) .page__title` makes this h1 screen-reader-only
        so the hero's h2 visually leads the page without a duplicate heading. For inner pages
        (about, contact, partners) that have no hero, this h1 is the visible primary heading.
        A page led by a page_header band gets its h1 and its breadcrumb from the band, so neither is
        printed here; any other inner page shows its breadcrumb above its title (a hero-led page has
        none: PageRenderer drops the trail there).
    --}}
    <main id="noi-dung" tabindex="-1">
@if (($leadBlock ?? null) !== 'page_header')
@if (! empty($breadcrumb))
        <div class="page__crumbs">@include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb])</div>
@endif
        <h1 class="page__title">{{ $title }}</h1>
@endif
        {{-- $sections is pre-rendered, per-block Blade-escaped HTML (BlockRenderer); so are $band (the block that
             opens a page with a side column) and $pageSide (that column; $sideGroup instead
             lists the pages of its group). --}}
@if (($pageSide ?? '') !== '' || ($sideGroup ?? []) !== [])
        {!! $band !!}
        <div class="sf-beside sf-beside--{{ $frame['side'] }}">
            <div class="sf-beside__main">{!! $sections !!}</div>
            <aside class="sf-beside__side" aria-label="{{ __('storefront.page_side') }}">
@if (($sideGroup ?? []) !== [])
@include('theme::partials.page-group')
@else
                {!! $pageSide !!}
@endif
            </aside>
        </div>
@else
        {!! $sections !!}
@endif
    </main>
@include('theme::partials.embed-code', ['embedSlot' => 'body_end'])
@if (($frame['foot'] ?? 'site') !== 'none')
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@else
@include('theme::partials.page-end')
@endif
@include('theme::partials.embed-code', ['embedSlot' => 'foot'])
</body>
</html>
