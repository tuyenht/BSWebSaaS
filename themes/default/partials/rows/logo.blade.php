{{--
    The logo in a header or footer row ($rwBrand, $rwDark: the row is dark; $rwSize: s, m or l; $rwLazy
    for the footer): the logo made for this background, else the other one on a small plate, else the
    website's name.
--}}
@php
    $rwLogo = \App\Modules\Theme\Chrome\Printing\RowItems::logo($rwBrand ?? null, $rwDark ?? false);
    $rwName = $rwBrand['name'] ?? null;
    $rwSize = in_array($rwSize ?? 'm', ['s', 'm', 'l'], true) ? ($rwSize ?? 'm') : 'm';
@endphp
@if ($rwLogo !== null)
<a class="sf-rw__logo sf-rw__logo--{{ $rwSize }}{{ $rwLogo['plate'] !== null ? ' sf-rw__logo--on-'.$rwLogo['plate'] : '' }}" href="{{ $homeUrl ?? '/' }}"><img src="{{ $rwLogo['src'] }}" alt="{{ $rwName ?? __('storefront.home') }}" width="{{ $rwLogo['width'] }}" height="{{ $rwLogo['height'] }}"@if ($rwLazy ?? false) loading="lazy"@endif decoding="async" fetchpriority="low"></a>
@elseif (! empty($rwName))
<a class="sf-rw__name sf-rw__name--{{ $rwSize }}" href="{{ $homeUrl ?? '/' }}">{{ $rwName }}</a>
@endif
