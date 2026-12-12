{{-- The consent banner (Storefront\Tracking\Consent\ConsentBanner; board c-dong-y-cookie, parts 1–4):
     the bar at the bottom of the page, the «Cài đặt cookie» dialog and the line that says a refusal
     was saved. Printed hidden, once, after the footer, only where the website asks for consent for a
     tool it switched on; resources/js/sf-consent.js shows the bar to a visitor who has not chosen for
     this notice (it moves the bar right after the skip link, so it is the next stop for Tab) and does
     the rest. A visitor with a session gets no bar (no tags run for them), only the dialog the
     footer link opens. Nothing pre-checked: every group's switch starts off. A group shows only when
     one of the website's tools needs it, with their names. `c` names the website's own parent domain
     where a refusal also deletes Google's cookies (ConsentBanner), only when there is one. `s` marks a
     platform subdomain, where the script never keeps or reads the plain `bs_consent`, even over
     plain HTTP. Prints nothing anywhere else. --}}
@php
    $sfConsent = app(\App\Modules\Storefront\Tracking\Consent\ConsentBanner::class)->forPage((string) ($lang ?? 'vi'));
    $sfCt = $sfConsent['text'] ?? [];
    $sfConsentConfig = $sfConsent === null ? '' : json_encode(['l' => $sfConsent['locale'], 'v' => $sfConsent['version'], 'p' => $sfConsent['path'], 'g' => array_keys($sfConsent['groups'])] + ($sfConsent['cleanup'] === [] ? [] : ['c' => $sfConsent['cleanup']]) + ($sfConsent['platform'] ? ['s' => 1] : []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
@endphp
@if ($sfConsent !== null)
@if ($sfConsent['bar'])
<div class="sf-cookie" role="region" aria-label="{{ $sfCt['region'] }}" data-sf-consent-bar hidden>
    <div class="sf-cookie__text">
        <p class="sf-cookie__title">{{ $sfCt['title'] }}</p>
        <p class="sf-cookie__body">{{ $sfCt['body'] }}@if ($sfConsent['policy'] !== null) {{ $sfCt['policy_before'] }} <a href="{{ $sfConsent['policy'] }}">{{ $sfCt['policy'] }}</a>{{ $sfCt['policy_after'] }}@endif</p>
    </div>
    <div class="sf-cookie__actions">
        <button type="button" class="sf-cookie__btn" data-sf-consent-do="reject">{{ $sfCt['reject'] }}</button>
        <button type="button" class="sf-cookie__btn sf-cookie__btn--line" data-sf-consent-do="options" aria-haspopup="dialog">{{ $sfCt['options'] }}</button>
        <button type="button" class="sf-cookie__btn" data-sf-consent-do="accept">{{ $sfCt['accept'] }}</button>
    </div>
</div>
<div class="sf-cookie-room" hidden></div>
@endif
<dialog class="sf-cookie-dlg" id="sf-cookie-dlg" aria-labelledby="sf-cookie-dlg-title" data-sf-consent="{{ $sfConsentConfig }}">
    <div class="sf-cookie-dlg__head">
        <h2 class="sf-cookie-dlg__title" id="sf-cookie-dlg-title">{{ $sfCt['settings'] }}</h2>
        <button type="button" class="sf-cookie-dlg__x" data-sf-consent-do="close" aria-label="{{ $sfCt['close'] }}">@include('theme::partials.sf-icon', ['name' => 'close', 'size' => 22])</button>
    </div>
    <div class="sf-cookie-dlg__body">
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
    <div class="sf-cookie-dlg__foot">
        <button type="button" class="sf-cookie__btn" data-sf-consent-do="reject">{{ $sfCt['reject_all'] }}</button>
        <button type="button" class="sf-cookie__btn sf-cookie__btn--line" data-sf-consent-do="save">{{ $sfCt['save'] }}</button>
        <button type="button" class="sf-cookie__btn" data-sf-consent-do="accept">{{ $sfCt['accept'] }}</button>
    </div>
</dialog>
<div class="sf-cookie-toast" role="status"><span class="sf-cookie-toast__box" hidden>@include('theme::partials.sf-icon', ['name' => 'check', 'size' => 20])<span>{{ $sfCt['saved_none'] }}</span></span></div>
@vite(['resources/js/sf-consent.js'])
@endif
