{{--
    Head boot for the admin theme. Synchronous ON PURPOSE and placed before the
    stylesheet so it runs pre-paint: it re-applies a PENDING per-user change
    (localStorage buffer, written by the launcher and cleared once the POST lands)
    over the SSR attributes — covering the "toggle then reload before the save
    finished" race. The DB stays the source of truth; a stale mirror can never
    override it because only unsaved writes live in the buffer.

    Axes come from AdminChromeResolver per plane (the platform console has fewer) and values are
    allow-listed here too — localStorage is user-editable, nothing outside the enum may reach <html>.

    The admin planes carry no CSP (unlike the storefront), so inline is fine.
--}}
@php
    $planeFields = \App\Modules\Admin\Theme\AdminChromeResolver::planeFields();
    $axes = [];
    $signedIn = \Illuminate\Support\Facades\Auth::user();
    $prefs = $signedIn instanceof \App\Modules\Identity\Models\User ? \App\Modules\Shared\Support\Cast::arr($signedIn->preferences['theme'] ?? null) : [];
    // the member's OWN text size (same reading as the account page); a support session never takes one over
    $ownTextSize = in_array($prefs['text_size'] ?? null, \App\Modules\Admin\Theme\AdminChromeResolver::FIELDS['text_size'], true);
    $supportSession = app(\App\Modules\Identity\Support\SupportSession::class)->active();
    // the website's text size (the platform's on the console): without a size of their own the page already
    // carries it, so only a member who has one costs the read
    $siteTextSize = $ownTextSize
        ? app(\App\Modules\Admin\Theme\AdminChromeResolver::class)->resolve(null)['text_size']
        : ($chrome['data-text-size'] ?? \App\Modules\Admin\Theme\AdminChromeResolver::FIELDS['text_size'][0]);
    foreach ($planeFields as $field) {
        $axes[$field] = [
            'attr' => \App\Modules\Admin\Theme\AdminChromeResolver::ATTRIBUTES[$field],
            'values' => \App\Modules\Admin\Theme\AdminChromeResolver::FIELDS[$field],
        ];
    }
@endphp
{{-- The two facts "back to the default" compares, read again by app.js after wire:navigate: a meta tag is
     replaced with the page, while a script the head already holds is not run a second time. --}}
<meta name="bs-text-size" data-site="{{ $siteTextSize }}" data-own="{{ $ownTextSize ? '1' : '0' }}">
<script>
    window.__adminTheme = {
        axes: @js($axes),
        saveUrl: @js(\App\Modules\Admin\Support\AdminPlane::route('theme.save')),
        resetUrl: @js(\App\Modules\Admin\Support\AdminPlane::route('theme.reset')),
        ownTextSize: @js($ownTextSize),
        siteTextSize: @js($siteTextSize),
        supportSession: @js($supportSession),
    };
    // A text size picked on the sign-in page leaves a one-time mark. A member with no size of their own
    // adopts it: it joins the pending buffer (a text size already there wins), which the block below
    // applies before paint and the launcher saves through the usual route. A member with their own size,
    // or a support session, keeps what they have. The mark is removed either way, so a shared computer
    // never hands it to the next member.
    (function () {
        try {
            var cfg = window.__adminTheme;
            var mark = localStorage.getItem('bs-text-size-picked');
            if (mark === null) return;
            localStorage.removeItem('bs-text-size-picked');
            var axis = cfg.axes.text_size;
            if (!axis || cfg.ownTextSize || cfg.supportSession || axis.values.indexOf(mark) === -1) return;
            var pending = null;
            try { pending = JSON.parse(localStorage.getItem('bs-admin-theme-pending') || 'null'); } catch (e) { /* corrupt buffer → start a new one */ }
            if (!pending || typeof pending !== 'object' || Array.isArray(pending)) pending = {};
            if (pending.text_size !== undefined) return;
            pending.text_size = mark;
            localStorage.setItem('bs-admin-theme-pending', JSON.stringify(pending));
        } catch (e) { /* storage blocked or corrupt → nothing is handed over */ }
    })();
    {{-- A choice not saved yet shows over what the server rendered, before paint. app.js calls it again
         after wire:navigate, which brings the server's attributes back. --}}
    window.__adminPendingLook = function () {
        try {
            var pending = JSON.parse(localStorage.getItem('bs-admin-theme-pending') || 'null');
            if (!pending || typeof pending !== 'object') return;
            var axes = window.__adminTheme.axes;
            {{-- an unsaved scheme pick decides alone: "follow the device" turns the flag on, light or dark off --}}
            if (['auto', 'light', 'dark'].indexOf(pending.scheme) !== -1) {
                document.documentElement.toggleAttribute('data-scheme-auto', pending.scheme === 'auto');
            }
            Object.keys(axes).forEach(function (field) {
                var value = pending[field];
                if (typeof value === 'string' && axes[field].values.indexOf(value) !== -1) {
                    document.documentElement.setAttribute(axes[field].attr, value);
                    // an unsaved contrast pick is the member's own: the device no longer decides
                    if (field === 'contrast') document.documentElement.removeAttribute('data-contrast-auto');
                }
            });
        } catch (e) { /* corrupt buffer → SSR attributes stand */ }
    };
    window.__adminPendingLook();
    // "Theo máy" (My account): with data-scheme-auto on <html>, the device's light/dark
    // replaces the site scheme the server rendered, before paint and on every OS switch.
    // app.js calls it again after a live change.
    window.__adminSchemeAuto = function () {
        var html = document.documentElement;
        if (!html.hasAttribute('data-scheme-auto') || !window.matchMedia) return;
        html.setAttribute('data-bs-theme', window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); // legacy-token-ok: AdminChromeResolver still writes this attribute
    };
    window.__adminSchemeAuto();
    if (window.matchMedia) {
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', window.__adminSchemeAuto);
    }
    // No contrast chosen yet (data-contrast-auto): the device's "more contrast" setting turns high
    // contrast on before paint, and on every OS switch; app.js calls it again after a live change.
    window.__adminContrastAuto = function () {
        var html = document.documentElement;
        if (!html.hasAttribute('data-contrast-auto') || !window.matchMedia) return;
        html.setAttribute('data-contrast', window.matchMedia('(prefers-contrast: more)').matches ? 'high' : 'normal');
    };
    window.__adminContrastAuto();
    if (window.matchMedia) {
        window.matchMedia('(prefers-contrast: more)').addEventListener('change', window.__adminContrastAuto);
    }
</script>
