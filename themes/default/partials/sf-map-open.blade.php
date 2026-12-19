{{-- «Open in Google Maps»: under the info list of a contact block (the board draws it there, not in the form block). $open: MapLink::open() or null. --}}
@if ($open !== null)
    <a class="sf-map__btn sf-map__open" href="{{ $open }}" target="_blank" rel="noopener">{{ __('storefront.map_open_google') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg><span class="sr-only"> {{ __('storefront.new_tab') }}</span></a>
@endif
