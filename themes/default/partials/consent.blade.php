{{-- The consent banner (Storefront\Tracking\Consent\ConsentBanner; board c-dong-y-cookie, parts 1–4 and 6):
     the «Cài đặt cookie» dialog, the line that says what was saved (after a refusal,
     everything allowed, or a choice of groups; the script picks the words; or, for a browser that keeps no
     cookie, that it will be asked again) and the room that keeps the end
     of the page clear of the bar, or of the notice of a save that failed. The bar itself is printed hidden right after the skip link
     (theme::partials.consent-bar, with the script that shows it before the first paint). Printed once,
     after the footer, only where the website asks for consent for a tool it switched on;
     resources/js/sf-consent.js judges whether the visitor has chosen for this notice (it shows or hides
     the bar, whatever the early script did) and does the rest. A visitor with a session gets no bar
     (no tags run for them), only the dialog the footer link opens. Nothing pre-checked: every group's
     switch starts off. A group shows only when one of the website's tools needs it, with their names.
     `c` names the website's own parent domain where a refusal also deletes Google's cookies
     (ConsentBanner), only when there is one. `s` marks a platform subdomain, where the script never
     keeps or reads the plain `bs_consent`, even over plain HTTP. `i` marks the cookie notice's preview in the
     admin, where the script sends nothing and keeps nothing. `t` marks a website with a pixel switched on, on
     its own domain: turning ads off deletes the pixels' cookies, on a page that runs none too. `x` names
     the website's Meta Pixel and TikTok Pixel (AdPixels: id, and whether it loads with the page) and `u`
     their code (sf-ad-pixels.js), which the script loads only once the visitor allows ads. Prints nothing
     anywhere else. --}}
@php
    $sfConsent = app(\App\Modules\Storefront\Tracking\Consent\ConsentBanner::class)->forPage((string) ($lang ?? 'vi'));
    $sfCt = $sfConsent['text'] ?? [];
    $sfPixels = app(\App\Modules\Storefront\Tracking\AdPixels::class)->take($sfConsent['pixels'] ?? []);
    $sfConsentConfig = $sfConsent === null ? '' : json_encode(['l' => $sfConsent['locale'], 'v' => $sfConsent['version'], 'p' => $sfConsent['path'], 'g' => array_keys($sfConsent['groups'])] + ($sfConsent['cleanup'] === [] ? [] : ['c' => $sfConsent['cleanup']]) + ($sfConsent['platform'] ? ['s' => 1] : []) + ($sfConsent['inert'] ? ['i' => 1] : []) + ($sfConsent['clears'] ? ['t' => 1] : []) + ($sfPixels === [] ? [] : ['x' => $sfPixels, 'u' => \Illuminate\Support\Facades\Vite::asset('resources/js/sf-ad-pixels.js')]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
@endphp
@if ($sfConsent !== null)
<div class="sf-cookie-room" hidden></div>
<dialog class="sf-cookie-dlg" id="sf-cookie-dlg" aria-labelledby="sf-cookie-dlg-title" data-sf-consent="{{ $sfConsentConfig }}">
    <div class="sf-cookie-dlg__scroll" data-sf-consent-scroll>
    <div class="sf-cookie-dlg__head">
        <h2 class="sf-cookie-dlg__title" id="sf-cookie-dlg-title">{{ $sfCt['settings'] }}</h2>
        <button type="button" class="sf-cookie-dlg__x" data-sf-consent-do="close" aria-label="{{ $sfCt['close'] }}">@include('theme::partials.sf-icon', ['name' => 'close', 'size' => 22])</button>
    </div>
    <div class="sf-cookie-dlg__body">
        @include('theme::partials.consent-failed', ['locale' => $sfConsent['locale']])
        <p class="sf-cookie-dlg__intro">{{ $sfCt['intro'] }}</p>
@if (isset($sfConsent['groups']['ads']))
        <p class="sf-cookie-dlg__gpc" data-sf-consent-gpc hidden>@include('theme::partials.sf-icon', ['name' => 'verified', 'size' => 20])<span>{{ $sfCt['gpc'] }}</span></p>
@endif
        <div class="sf-cookie-dlg__group">
            <div class="sf-cookie-dlg__info">
                <p class="sf-cookie-dlg__name" id="sf-cookie-g-necessary">{{ $sfCt['necessary'] }}</p>
                <p class="sf-cookie-dlg__desc">{{ $sfCt['necessary_desc'] }}</p>
            </div>
            <button type="button" class="sf-cookie-sw" role="switch" aria-checked="true" aria-labelledby="sf-cookie-g-necessary" disabled><span>{{ $sfCt['always_on'] }}</span><span class="sf-cookie-sw__track" aria-hidden="true"></span></button>
        </div>
@foreach ($sfConsent['groups'] as $sfGroup => $sfTools)
        <div class="sf-cookie-dlg__group">
            <div class="sf-cookie-dlg__info">
                <p class="sf-cookie-dlg__name" id="sf-cookie-g-{{ $sfGroup }}">{{ $sfCt[$sfGroup] }}</p>
                <p class="sf-cookie-dlg__desc">{{ $sfCt[$sfGroup.'_desc'] }}</p>
                <p class="sf-cookie-dlg__use">{{ str_replace(':tools', implode(' · ', $sfTools), $sfCt['in_use']) }}</p>
            </div>
            <button type="button" class="sf-cookie-sw" role="switch" aria-checked="false" aria-labelledby="sf-cookie-g-{{ $sfGroup }}" data-sf-consent-group="{{ $sfGroup }}" data-on="{{ $sfCt['on'] }}" data-off="{{ $sfCt['off'] }}"><span>{{ $sfCt['off'] }}</span><span class="sf-cookie-sw__track" aria-hidden="true"></span></button>
        </div>
@endforeach
    </div>
    </div>
    {{-- what the pressed button shows while the website records its choice --}}
    <template data-sf-consent-busy><svg class="sf-icon sf-cookie__spin" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M12 3a9 9 0 109 9"/></svg><span>{{ __('storefront.cookie.saving', [], $sfConsent['locale']) }}</span></template>
    <div class="sf-cookie-dlg__foot">
        <button type="button" class="sf-cookie__btn sf-cookie__btn--link" data-sf-consent-do="reject">{{ $sfCt['reject_all'] }}</button>
        <button type="button" class="sf-cookie__btn sf-cookie__btn--line" data-sf-consent-do="save">{{ $sfCt['save'] }}</button>
        <button type="button" class="sf-cookie__btn" data-sf-consent-do="accept">{{ $sfCt['accept_all'] }}</button>
    </div>
</dialog>
<div class="sf-cookie-toast{{ ! empty($floatingContact) && $floatingContact['layout'] !== 'vertical' ? ' sf-cookie-toast--dock' : '' }}" role="status"><span class="sf-cookie-toast__box" hidden>@include('theme::partials.sf-icon', ['name' => 'check', 'size' => 20])<span data-all="{{ $sfCt['saved_all'] }}" data-choice="{{ $sfCt['saved_choice'] }}">{{ $sfCt['saved_none'] }}</span></span><span class="sf-cookie-toast__box" hidden>@include('theme::partials.sf-icon', ['name' => 'info', 'size' => 20])<span>{{ __('storefront.cookie.blocked', [], $sfConsent['locale']) }}</span></span></div>
{{-- a save that failed after the dialog was closed, on a page without the bar (board section 7): it stays until dismissed --}}
<div class="sf-cookie-toast{{ ! empty($floatingContact) && $floatingContact['layout'] !== 'vertical' ? ' sf-cookie-toast--dock' : '' }}" role="alert"><div class="sf-cookie-toast__lost" data-sf-consent-lost hidden><svg class="sf-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 3l18 18M8.5 16.5a5 5 0 017 0M5 13a10 10 0 015.2-2.7M19 13a10 10 0 00-2-1.5M2 9a15 15 0 014.2-2.6M22 9a15 15 0 00-11-3.8M12 20h.01"/></svg><span data-plain="{{ __('storefront.cookie.failed_closed', [], $sfConsent['locale']) }}" data-mixed="{{ __('storefront.cookie.failed_closed_mixed', [], $sfConsent['locale']) }}">{{ __('storefront.cookie.failed_closed', [], $sfConsent['locale']) }}</span><button type="button" class="sf-cookie-toast__x" aria-label="{{ __('storefront.cookie.failed_close', [], $sfConsent['locale']) }}">@include('theme::partials.sf-icon', ['name' => 'close', 'size' => 20])</button></div></div>
@vite(['resources/js/sf-consent.js'])
@endif
