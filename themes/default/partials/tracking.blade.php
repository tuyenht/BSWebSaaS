{{-- The website's tracking tags for one place ($trackingSlot; only `head` prints today): Google
     Analytics 4 and Google Ads through one gtag.js load (Storefront\Tracking\GoogleTag). The script
     is the same fixed text on every website, allowed by its hash in the page's policy; the ids ride
     in its data-sf-gtag attribute. Consent Mode starts denied and the browser decides the rest.
     Nothing is printed for a visitor with a session, in a preview, or when no tag is switched on;
     only the content layouts include it — the 404, the website's state pages and maintenance never do. --}}
@php($sfGtag = app(\App\Modules\Storefront\Tracking\GoogleTag::class)->take($trackingSlot))
@if ($sfGtag !== '')
<script data-sf-gtag="{{ $sfGtag }}">{!! \App\Modules\Storefront\Tracking\GoogleTag::INIT !!}</script>
@endif
