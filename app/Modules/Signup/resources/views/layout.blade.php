{{--
    The sign-up pages' frame (owner's board «Đăng ký và tạo website đầu tiên», steps 1–2): the
    platform's uploaded logo, else its initials and name (white-label), «Đã có tài khoản? Đăng nhập» when a sign-in address is
    set (on 4d to 4h of step 4, the account's email with «Đăng xuất» in its place), and one card.
    Server-drawn; signup.js only adds comfort (show the password, the six code boxes, the resend
    countdown), and every form works without it. No inline script: the host sends the strict storefront
    content policy (which allows the one inline <style> of brand tokens).
--}}
@php
    $ownLogo = \App\Modules\Admin\Support\PlatformLogo::url();
    $initials = collect(preg_split('/\s+/u', trim($brand)) ?: [])
        ->filter()
        ->take(2)
        ->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))
        ->implode('');
    $assets = ['resources/css/signup.css', 'resources/js/signup.js'];
    if ($turnstileKey !== null) {
        $assets[] = 'resources/js/sf-turnstile.js';
    }
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} — {{ $brand }}</title>
    @include('admin::partials.brand-tokens')
    @vite($assets)
</head>
<body class="su">
    <header class="su-hd">
        @if ($ownLogo !== null)
            <img src="{{ $ownLogo }}" alt="{{ $brand }}" class="su-own">
        @else
            <span class="su-lg" aria-hidden="true">{{ $initials }}</span>
            <b>{{ $brand }}</b>
        @endif
        @if ($signInUrl !== null)
            <span class="su-hd__r"><span class="su-hd__t">{{ __('signup.page.have_account') }}</span> <a href="{{ $signInUrl }}">{{ __('signup.page.sign_in') }}</a></span>
        @elseif (($accountEmail ?? null) !== null)
            <form class="su-hd__r su-hd__r--out" method="post" action="{{ route('signup.leave') }}">
                @csrf
                <span class="su-hd__t">{{ $accountEmail }}</span>
                <button type="submit">{{ __('signup.page.sign_out') }}</button>
            </form>
        @endif
    </header>
    <main class="su-main">
        <div class="su-card">
            @yield('card')
        </div>
    </main>
</body>
</html>
