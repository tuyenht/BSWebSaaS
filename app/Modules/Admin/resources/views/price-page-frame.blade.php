{{--
    The frame of the platform's public price page (owner's board «Bảng giá công khai»): head, header with
    the platform's logo and three links, footer. Shared by the page and by its closed state. Every address
    is built by PricePage from configuration; the page holds nothing of the visitor who asked for it.
--}}
@use('App\Modules\Admin\Support\PricePage')
<!doctype html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('price_page.title', ['brand' => $brand['name']]) }}</title>
    @yield('head')
    <link rel="icon" href="/favicon.ico" sizes="any">
    @include('admin::partials.brand-tokens')
    {{ $assets }}
</head>
<body class="bp">
    <a class="bp-skip" href="#bp-main">{{ __('price_page.skip') }}</a>
    <header class="bp-top">
        <div class="bp-wrap">
            <a class="bp-top__logo" href="{{ PricePage::onPlatform('platform.dashboard') }}">
                @if ($brand['logo'] !== null)
                    <img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }}" height="36">
                @else
                    {{ $brand['name'] }}
                @endif
            </a>
            <nav class="bp-menu" aria-label="{{ __('price_page.nav') }}">
                <a href="{{ PricePage::onPlatform('platform.dashboard') }}">{{ __('price_page.home') }}</a>
                <a href="{{ PricePage::url($locale) }}" aria-current="page">{{ __('price_page.heading') }}</a>
                <a href="{{ PricePage::onPlatform('platform.login') }}">{{ __('price_page.login') }}</a>
            </nav>
        </div>
    </header>
    <main id="bp-main" tabindex="-1">
        @yield('main')
    </main>
    <footer class="bp-foot">
        <div class="bp-wrap">
            <span>© {{ now(\App\Modules\Tenancy\Context\SiteTime::DEFAULT_ZONE)->year }} {{ $brand['company'] }}</span>
            @if ($brand['privacy'] !== null)<a href="{{ $brand['privacy'] }}">{{ __('price_page.privacy') }}</a>@endif
            @if ($brand['terms'] !== null)<a href="{{ $brand['terms'] }}">{{ __('price_page.terms') }}</a>@endif
        </div>
    </footer>
</body>
</html>
