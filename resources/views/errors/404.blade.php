@php($brandLookup = \App\Modules\Storefront\Support\ErrorPageBrand::resolve(request()))
@php($brandName = $brandLookup['name'])
@if ($brandName === null)
@php($noticeLang = \App\Modules\Storefront\Support\ErrorPageBrand::locale(request()))
@php($noticeCopy = $brandLookup['failed']
    ? ['icon' => 'compass', 'title' => 'storefront.not_found.title', 'heading' => 'storefront.not_found.heading', 'text' => 'storefront.not_found.message']
    : ['icon' => 'globe', 'title' => 'storefront.site_state.unknown_title', 'heading' => 'storefront.site_state.unknown_title', 'text' => 'storefront.site_state.unknown_text'])
{{--
    A host no site owns (or one whose domain is not proven yet): the neutral page. No brand, no
    host name, no footer — only what happened and a way to try again, in the language of the
    address. Kept out of search engines; one h1. When the site could not be looked up because of a
    fault (already reported), the same page only says the page was not found: the host may own a
    website, so it never claims there is none.
--}}
<!doctype html>
<html lang="{{ $noticeLang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __($noticeCopy['title'], [], $noticeLang) }}</title>
    <meta name="robots" content="noindex">
    @vite(['resources/css/storefront.css', 'resources/css/sf-404.css'])
</head>
<body>
    <div class="sf-404__bar" aria-hidden="true"></div>
    <main class="sf-404 sf-404--neutral" id="noi-dung">
        <div class="sf-404__inner">
            <div class="sf-404__icon" aria-hidden="true">@include('theme::partials.sf-notice-icon', ['name' => $noticeCopy['icon'], 'size' => 30])</div>
            <h1 class="sf-404__title">{{ __($noticeCopy['heading'], [], $noticeLang) }}</h1>
            <p class="sf-404__text">{{ __($noticeCopy['text'], [], $noticeLang) }}</p>
            <a class="sf-404__btn" href="{{ \App\Modules\Storefront\Support\SiteStatePage::here(request()) }}">@include('theme::partials.sf-notice-icon', ['name' => 'refresh', 'size' => 20, 'stroke' => 2]){{ __('storefront.site_state.reload', [], $noticeLang) }}</a>
        </div>
    </main>
</body>
</html>
@else
@php($noticeLang = \App\Modules\Storefront\Http\Controllers\StorefrontController::notFoundLocale(request()) ?? \App\Modules\Storefront\Support\ErrorPageBrand::locale(request()))
{{--
    Always without motion: a website may have its motion switched off, and this page answers before any
    of the site's settings are read, so it never fades in or glides, whatever the site chose.
--}}
<!doctype html>
<html lang="{{ $noticeLang }}" data-motion="off">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('storefront.not_found.title', [], $noticeLang) }} — {{ $brandName }}</title>
    <meta name="robots" content="noindex">
    @vite(['resources/css/storefront.css'])
</head>
<body>
    {{--
        Minimal header — $brand and $menu are not available in error views (the
        StorefrontController did not run, or refused a scanner's path before reading any of the
        site's data). The name comes from the request host (this site's name, the platform brand on
        the operator host), so every tenant's visitors see their own site — never another tenant's
        brand. The words are in the language the storefront resolved for the address when it got
        that far (the site's own default, or the /{locale} prefix), else the address's prefix, else
        Vietnamese.
    --}}
    <header class="site-header" role="banner">
        <a class="site-header__brand" href="/" aria-label="{{ __('storefront.not_found.home', [], $noticeLang) }}">
            <strong>{{ $brandName }}</strong>
        </a>
    </header>

    <main>
        <div class="error-page">
            <p class="error-page__code" aria-hidden="true">404</p>
            <h1 class="error-page__title">{{ __('storefront.not_found.title', [], $noticeLang) }}</h1>
            <p class="error-page__message">{{ __('storefront.not_found.message', [], $noticeLang) }}</p>
            <a class="error-page__cta" href="/">{{ __('storefront.home', [], $noticeLang) }}</a>
        </div>
    </main>

    <footer class="site-footer" role="contentinfo">
        <div class="site-footer__bottom">{{ __('storefront.rights', ['year' => now()->year, 'name' => $brandName], $noticeLang) }}</div>
    </footer>
</body>
</html>
@endif
