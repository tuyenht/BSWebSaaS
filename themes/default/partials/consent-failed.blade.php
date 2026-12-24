{{-- The line saying a choice was not saved (board c-dong-y-cookie, section 7), in the bar and in the dialog
     alike. The role=alert box is always there and the line inside starts hidden: resources/js/sf-consent.js
     shows it, so a screen reader reads it out without the focus moving. --}}
<div class="sf-cookie__alert" role="alert"><p class="sf-cookie__failed" data-sf-consent-failed hidden><svg class="sf-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 3l18 18M8.5 16.5a5 5 0 017 0M5 13a10 10 0 015.200-2.700M19 13a10 10 0 00-2-1.500M2 9a15 15 0 014.200-2.600M22 9a15 15 0 00-11-3.800M12 20h.01"/></svg><span>{{ __('storefront.cookie.failed', [], $locale) }}</span></p></div>
