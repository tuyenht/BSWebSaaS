{{--
    The admin's preview of a header and footer not saved yet (Storefront\Rendering\ChromePreviewPage): the
    website's own ones with nothing but grey shapes between them, or the picture a page may open with
    ($firstBlock) when the header is to be seen over one. Never a visitor's page. The head of the frame names its
    nonce for the frame's script, which tells the admin page where each part stands (data-ch).
--}}
<!doctype html>
<html lang="{{ $lang ?? 'vi' }}"{!! ($dir ?? 'ltr') === 'rtl' ? ' dir="rtl"' : '' !!}{!! empty($motionOff) ? '' : ' data-motion="off"' !!}>
<head>
@include('theme::partials.head')
<meta name="bs-ch" content="{{ $chromeNonce }}">
@vite(['resources/js/sf-chrome-bridge.js'])
</head>
<body>
    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
    <main id="noi-dung" data-ch-body>
@if (($firstBlock ?? '') !== '')
{!! $firstBlock !!}
@endif
        <div class="sf-container" aria-hidden="true" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;padding-block:32px">
@foreach (range(1, 3) as $shape)
            <span style="height:96px;border-radius:6px;background:#e3e6ee"></span>
@endforeach
        </div>
    </main>
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
</body>
</html>
