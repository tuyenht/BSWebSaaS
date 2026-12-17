{{--
    A map that loads when the visitor asks (the contact block and the form beside a map). Nothing is
    requested from the map host before the press: the box shows a placeholder with a real button and
    keeps the map's address in data-src; sf-map.js, on the press, puts the map's frame in the same box
    (same size, so nothing below moves) and moves the focus to it. Under the box a link opens the place
    in Google Maps in a new tab; it works without the script too.
    $src: the map's embed address, already checked (SafeLink + cms.map_hosts) · $title: the frame's name ·
    $box: the class that sizes the box (sf-map, contact__map or lead-form__map) · $open: MapLink::open() or null.
--}}
<div class="sf-map__col">
    <div class="{{ $box }} sf-map__box" data-sf-map data-src="{{ $src }}" data-title="{{ $title }}">
        <button type="button" class="sf-map__btn">@include('theme::partials.sf-icon', ['name' => 'map', 'size' => 20]){{ __('storefront.map_show') }}</button>
        <p class="sf-map__note">{{ __('storefront.map_loads_on_click') }}</p>
    </div>
@if ($open !== null)
    <a class="sf-map__btn sf-map__open" href="{{ $open }}" target="_blank" rel="noopener">{{ __('storefront.map_open_google') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg><span class="sr-only"> {{ __('storefront.new_tab') }}</span></a>
@endif
</div>
@vite(['resources/js/sf-map.js'])
