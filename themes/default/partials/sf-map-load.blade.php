{{--
    A map that loads when the visitor asks (the contact block and the form beside a map). Nothing is
    requested from the map host before the press: the box shows a placeholder with a real button and
    keeps the map's address in data-src; sf-map.js, on the press, puts the map's frame in the same box
    (same size, so nothing below moves) and moves the focus to the block's heading ($focus: its id; none →
    the box itself), so the frame comes next in reading order. The «Open in Google Maps» link is a separate
    partial (sf-map-open) that only a block with an info list draws.
    $src: the map's embed address, already checked (SafeLink + cms.map_hosts) · $title: the frame's name ·
    $box: the class that sizes the box (sf-map, contact__map or lead-form__map) · $focus: the heading's id or null.
--}}
<div class="sf-map__col">
    <div class="{{ $box }} sf-map__box" data-sf-map data-src="{{ $src }}" data-title="{{ $title }}"@if (! empty($focus)) data-focus="{{ $focus }}"@endif>
        <button type="button" class="sf-map__btn">@include('theme::partials.sf-icon', ['name' => 'map', 'size' => 20]){{ __('storefront.map_show') }}</button>
        <p class="sf-map__note">{{ __('storefront.map_loads_on_click') }}</p>
        <noscript><a class="sf-map__nojs" href="{{ $src }}" target="_blank" rel="noopener">{{ __('storefront.map_show') }}</a></noscript>
    </div>
</div>
@vite(['resources/js/sf-map.js'])
