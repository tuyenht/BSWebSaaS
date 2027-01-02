{{-- The end of a pick in Google Drive (board 13), in the window Google was opened in, or of a start the server
     did not take: whether the files arrived, and the way to close it. It says nothing about who is looking. The message on the channel is
     one fixed word, a hint to the picker to ask the server now. Once the picker holds the files it answers with the
     hash of this pick's code ($pick, only after files that arrived; it opens nothing), and the window closes itself.
     The button stays for a browser that does not allow that, or when nobody answered. The token leaves the address bar, and after
     files that arrived `done` stands there, so a reload of it says the same. The script is here because the page loads no script bundle; the admin sends no content policy. --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full" @foreach ($chrome as $attr => $value) {{ $attr }}="{{ $value }}" @endforeach>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ __($received ? 'media.drive_back_ok' : 'media.drive_back_fail') }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    @include('admin::partials.theme-boot')
    @vite(['resources/css/app.css'])
</head>
<body class="flex min-h-full items-center justify-center bg-surface font-sans text-body text-text antialiased">
<main class="mp-gstate max-w-[420px] gap-3 px-5 py-7">
<div class="mp-gstate gap-3" role="{{ $received ? 'status' : 'alert' }}">
    <span aria-hidden="true" class="mp-gwait {{ $received ? 'ok' : 'bad' }}"><x-bs-admin::icon :name="$received ? 'ri-checkbox-circle-fill' : 'ri-close-circle'" class="size-[1em]" /></span>
    <h1 class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __($received ? 'media.drive_back_ok' : 'media.drive_back_fail') }}</h1>
    <p class="m-0 text-[calc(0.875rem+var(--user-text-boost))] text-text">{{ __($received ? 'media.drive_back_ok_text' : 'media.drive_back_fail_text') }}</p>
</div>
    <button type="button" id="drive-close" class="mp-gbtn o">{{ __('media.drive_back_close') }}</button>
</main>
<script>
    history.replaceState(null, '', location.pathname + '{{ $received ? '?done=1' : '' }}');
    if (window.BroadcastChannel) {
        var pick = '{{ $pick }}';
        var channel = new BroadcastChannel('bs-drive-pick');
        channel.onmessage = function (event) {
            if (pick !== '' && event.data === pick) { window.close(); }
        };
        channel.postMessage('back');
    }
    document.getElementById('drive-close').addEventListener('click', function () { window.close(); });
</script>
</body>
</html>
