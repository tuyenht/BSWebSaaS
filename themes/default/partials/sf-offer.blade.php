{{-- A product's price and stock as the site shows them (CatalogMode::offer), the same on its page and on a card.
     `base` is the class prefix of the place it stands in. A running sale shows its price first, the earlier one struck out.
     `off` (a block that ticks it) is the reduction in percent; it can stand without the price. --}}
@if ($offer['price'] !== '' || isset($offer['off']))
<p class="{{ $base }}price">{{ $offer['price'] }}@if ($offer['was'] !== '') <s class="{{ $base }}was"><span class="sr-only">{{ __('storefront.price_before') }} </span>{{ $offer['was'] }}</s>@endif{{ '' }}@isset($offer['off']) <span class="{{ $base }}off">-{{ $offer['off'] }}%</span>@endisset</p>
@endif
@if ($offer['state'] !== null)
<p class="{{ $base }}stock">{{ $offer['stock'] }}</p>
@endif
