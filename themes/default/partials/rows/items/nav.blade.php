{{-- The main menu in a header row ($rwMenu, $rwLook: plain, under, caps, pill or sep; $rwHome: its first item is a house). --}}
<nav class="sf-nav sf-nav--desk sf-rw__nav sf-rw__nav--{{ $rwLook }}{{ $rwHome ? ' sf-rw__nav--home' : '' }}" aria-label="{{ __('storefront.nav_main') }}">
@include('theme::partials.nav-disclosure', ['items' => $rwMenu, 'depth' => 0, 'idPrefix' => 'dsm', 'drawer' => false])
</nav>
