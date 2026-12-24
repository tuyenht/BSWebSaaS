{{--
    The frame of the MCP consent screens (owner's board «Kết nối Claude Code (MCP)»): the sign-in pages' card
    and stylesheet, their language row with the text-size control, the website the request is about, and no
    Livewire. $site is null where the screen must not say which website. $query is the request as its address
    carries it: a language reloads the page with it; null where there is nothing to reload. The console host
    sends no script policy, so the scripts are inline as on the sign-in pages; every form and link works
    without them.
--}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') — {{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    @yield('head')
    @vite(['resources/css/app.css'])
    <link rel="stylesheet" href="{{ asset('assets/css/auth.css') }}?v=24">
    <style>
        html{font-size:14px}
        .auth-page [hidden]{display:none!important}
        .auth-step-where b{color:#1e293b;font-weight:600;overflow-wrap:anywhere}
        .auth-alert--icon>span{min-width:0;overflow-wrap:anywhere}
        .auth-step-ok .mc-off{color:#475569}
        .auth-submit--big svg{width:18px;height:18px}
        .auth-toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#1e293b;color:#fff;padding:10px 14px;border-radius:10px;font-size:14px;z-index:20}
        .mc-scopes{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:10px}
        .mc-scope{display:flex;align-items:flex-start;gap:12px;padding:12px 14px;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc}
        .mc-scope-ic{flex:none;width:36px;height:36px;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;background:#eff6ff;color:#1d4ed8}
        .mc-scope-ic svg{width:19px;height:19px}
        .mc-scope b{display:block;font-weight:600;color:#1e293b;font-size:14.5px;overflow-wrap:anywhere}
        .mc-scope small{display:block;color:#475569;font-size:13px;line-height:1.45;margin-top:2px}
        .mc-term{display:flex;flex-direction:column;gap:2px;padding:10px 14px;border-left:3px solid #94a3b8;background:#f1f5f9;border-radius:0 10px 10px 0}
        .mc-term b{color:#1e293b;font-weight:600;font-size:14px}
        .mc-term span{color:#475569;font-size:13px;line-height:1.45}
        .mc-who{margin:0;font-size:13.5px;color:#334155;line-height:1.5;overflow-wrap:anywhere}
        .mc-who b{color:#1e293b}
        a.auth-submit{text-align:center;text-decoration:none}
        .mc-steps{list-style:decimal;margin:0;padding:0 0 0 20px;display:flex;flex-direction:column;gap:6px;color:#334155;font-size:13.5px;line-height:1.5}
        .mc-steps b{color:#1e293b}
        .mc-sec{margin:0 0 -6px;font-size:13px;font-weight:600;color:#334155}
        .auth-logo-wrap a{min-height:44px;display:inline-flex;align-items:center}
        @media (max-width:767px){.auth-bg{padding:24px 16px}}
    </style>
    @include('admin::partials.text-size-script')
</head>
<body>
<div class="auth-page">
    <div class="auth-bg">
        <div class="auth-orb-1"></div>
        <div class="auth-orb-2"></div>
        <div class="auth-lang">
            @if ($query !== null)
                @include('admin::partials.language-links', ['with' => ['consent' => $query]])
            @endif
            @include('admin::partials.text-size')
        </div>
        <main class="auth-main">
            <div class="auth-logo-wrap">
                <a href="{{ url('/') }}" aria-label="{{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}"><img src="{{ asset('assets/images/logo-light.png') }}" alt="{{ app(\App\Modules\Shared\Support\PlatformBrand::class)->name() }}" class="auth-logo"></a>
            </div>
            <div class="auth-glass">
                <div class="auth-step">
                    @if ($site !== null)
                        <div class="auth-step-brand">
                            <span class="auth-step-ic" aria-hidden="true">@include('mcp::icon', ['name' => 'plug'])</span>
                            <span class="auth-step-where"><b>{{ $site['name'] }}</b>@if ($site['host'] !== '')<span class="auth-step-host">{{ $site['host'] }}</span>@endif</span>
                        </div>
                    @endif
                    <div>
                        <h1 class="auth-title auth-step-title">@yield('title')</h1>
                        <p class="auth-step-sub">@yield('lead', __('mcp.subtitle'))</p>
                    </div>
                    @yield('body')
                </div>
            </div>
            <footer class="auth-footer">
                <p>&copy; {{ now()->year }}
                    <a href="{{ config('admin.brand.company_url') }}" target="_blank" rel="noopener noreferrer">{{ config('admin.brand.company') }}</a>.
                    {{ __('auth.rights') }}</p>
            </footer>
        </main>
    </div>
    <div class="auth-toast" id="mc-toast" role="status" aria-live="polite" hidden></div>
</div>
@yield('script')
</body>
</html>
