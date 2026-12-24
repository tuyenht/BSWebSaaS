{{-- The footer's consent links (board c-dong-y-cookie, part 4), in the copyright line of every footer: the
     website's privacy page when it has one, and «Cài đặt cookie», which opens the consent dialog with
     the visitor's saved choice (resources/js/sf-consent.js). Only where the page has the consent
     banner (ConsentBanner); elsewhere this prints nothing, so the footer keeps its bytes. --}}
@php($sfConsentLinks = app(\App\Modules\Storefront\Tracking\Consent\ConsentBanner::class)->forPage((string) ($lang ?? 'vi')))
@if ($sfConsentLinks !== null)
<span class="sf-cookie-links">@if ($sfConsentLinks['policy'] !== null)<a class="sf-cookie-links__item" href="{{ $sfConsentLinks['policy'] }}">{{ __('storefront.cookie.policy_page', [], $sfConsentLinks['locale']) }}</a>@endif<button type="button" class="sf-cookie-links__item" data-sf-consent-open aria-haspopup="dialog">@include('theme::partials.sf-icon', ['name' => 'settings', 'size' => 18]){{ $sfConsentLinks['text']['settings'] }}</button></span>
@endif
