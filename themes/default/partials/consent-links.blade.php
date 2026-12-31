{{-- The end of every footer's copyright line (boards c-dong-y-cookie, part 4, and the footers of board 40):
     the website's privacy page, its terms page, and «Cài đặt cookie», which opens the consent dialog with
     the visitor's saved choice (resources/js/sf-consent.js). The cookie button shows only where the page
     has the consent banner (ConsentBanner); the privacy page shows with it, or once the website chose one;
     the terms page once the website chose one. With none of them this prints nothing. --}}
@php($sfLinksLocale = (string) ($lang ?? 'vi'))
@php($sfConsentLinks = app(\App\Modules\Storefront\Tracking\Consent\ConsentBanner::class)->forPage($sfLinksLocale))
@php($sfPrivacyUrl = $sfConsentLinks !== null ? $sfConsentLinks['policy'] : app(\App\Modules\Storefront\Support\PrivacyPolicyLink::class)->chosenUrl($sfLinksLocale))
@php($sfTermsUrl = app(\App\Modules\Storefront\Support\TermsPageLink::class)->url($sfLinksLocale))
@if ($sfConsentLinks !== null || $sfPrivacyUrl !== null || $sfTermsUrl !== null)
<span class="sf-cookie-links">@if ($sfPrivacyUrl !== null)<a class="sf-cookie-links__item" href="{{ $sfPrivacyUrl }}">{{ $sfConsentLinks !== null ? __('storefront.cookie.policy_page', [], $sfConsentLinks['locale']) : __('storefront.legal.privacy', [], $sfLinksLocale) }}</a>@endif@if ($sfTermsUrl !== null)<a class="sf-cookie-links__item" href="{{ $sfTermsUrl }}">{{ __('storefront.legal.terms', [], $sfLinksLocale) }}</a>@endif@if ($sfConsentLinks !== null)<button type="button" class="sf-cookie-links__item" data-sf-consent-open aria-haspopup="dialog">@include('theme::partials.sf-icon', ['name' => 'settings', 'size' => 18]){{ $sfConsentLinks['text']['settings'] }}</button>@endif</span>
@endif
