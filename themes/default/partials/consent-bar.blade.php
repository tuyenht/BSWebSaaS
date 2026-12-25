{{-- The consent banner's bar (Storefront\Tracking\Consent\ConsentBanner; board c-dong-y-cookie, part 1),
     printed by every layout right after its skip link, so it is the next stop for Tab, and hidden; the
     rest of the banner (the dialog, the saved-choice line, the module) follows the footer
     (theme::partials.consent). Only where the page has the bar at all: the website asks for consent for
     a tool it switched on and the visitor brings no session. The fixed script after it
     (StorefrontChrome::CONSENT_BAR_BOOT, allowed by its CSP hash) shows the bar before the first paint
     to a visitor whose cookie holds no answer for this notice (data-sf-consent-boot = `<locale>:<version>`;
     data-s on a platform subdomain); resources/js/sf-consent.js stays the judge and does the rest.
     The buttons in the order Tab meets them: «Tùy chọn» (a text link), «Từ chối» (outlined), «Đồng ý»
     (filled). `--dock` marks a page whose floating contact prints its bottom strip on a phone
     (theme::partials.floating-contact): the bar stands on that strip from its first paint.
     Prints nothing on a page without the bar, so such a page keeps its bytes. --}}@php
    $sfBar = app(\App\Modules\Storefront\Tracking\Consent\ConsentBanner::class)->forPage((string) ($lang ?? 'vi'));
@endphp
@if ($sfBar !== null && $sfBar['bar'])
<div class="sf-cookie{{ ! empty($floatingContact) && $floatingContact['layout'] !== 'vertical' ? ' sf-cookie--dock' : '' }}" role="region" aria-label="{{ $sfBar['text']['region'] }}" data-sf-consent-bar hidden>
    <div class="sf-cookie__text">
        <p class="sf-cookie__title">{{ $sfBar['text']['title'] }}</p>
        <p class="sf-cookie__body">{{ $sfBar['text']['body'] }}@if ($sfBar['policy'] !== null){{ rtrim(' '.$sfBar['text']['policy_before']) }} <a href="{{ $sfBar['policy'] }}">{{ $sfBar['text']['policy'] }}</a>{{ $sfBar['text']['policy_after'] }}@endif</p>
        @include('theme::partials.consent-failed', ['locale' => $sfBar['locale']])
    </div>
    <div class="sf-cookie__actions">
        <button type="button" class="sf-cookie__btn sf-cookie__btn--link" data-sf-consent-do="options" aria-haspopup="dialog">{{ $sfBar['text']['options'] }}</button>
        <button type="button" class="sf-cookie__btn sf-cookie__btn--line" data-sf-consent-do="reject">{{ $sfBar['text']['reject'] }}</button>
        <button type="button" class="sf-cookie__btn" data-sf-consent-do="accept">{{ $sfBar['text']['accept'] }}</button>
    </div>
</div>
<script data-sf-consent-boot="{{ $sfBar['locale'] }}:{{ $sfBar['version'] }}"{!! $sfBar['platform'] ? ' data-s' : '' !!}>{!! \App\Modules\Theme\Chrome\StorefrontChrome::CONSENT_BAR_BOOT !!}</script>
@endif
