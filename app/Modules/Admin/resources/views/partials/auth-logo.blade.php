{{--
    The platform's logo on the blue ground of the sign-in pages, the console's front page and the screens an
    outside application opens: the one staff uploaded, on a light tile, else the server's light-ink file.
    The styles are in public/assets/css/auth.css.
--}}
@php($ownLogo = \App\Modules\Admin\Support\PlatformLogo::url())
<img src="{{ $ownLogo ?? asset('assets/images/logo-light.png') }}" alt="{{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}" class="auth-logo{{ $ownLogo === null ? '' : ' auth-logo--own' }}">
