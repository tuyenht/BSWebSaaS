{{-- The button that opens the phone menu, at the left of the phone row. --}}
<button type="button" class="sf-burger" aria-expanded="false" aria-controls="mobile-menu" data-menu-toggle
    aria-label="{{ __('storefront.menu_open') }}" data-label-open="{{ __('storefront.menu_open') }}" data-label-close="{{ __('storefront.menu_close') }}">
    <span class="sf-burger__open">@include('theme::partials.sf-icon', ['name' => 'menu', 'size' => 24])</span><span class="sf-burger__close">@include('theme::partials.sf-icon', ['name' => 'close', 'size' => 24])</span><span class="sf-burger__word">{{ __('storefront.menu_word') }}</span>
</button>
