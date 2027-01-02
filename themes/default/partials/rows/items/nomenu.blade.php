{{-- Where a website without a menu has room: its number and the button to its contact page ($rwCall, $rwQuote: RowsHeader). --}}
<div class="sf-rw__side">
    @if ($rwCall !== null)
    <a class="sf-rw__phone" href="{{ $rwCall['href'] }}" aria-label="{{ __('storefront.call_number', ['phone' => $rwCall['number']]) }}">@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => 20])<span class="sf-rw__number" dir="ltr">{{ $rwCall['number'] }}</span></a>
    @endif
    @if ($rwQuote !== null)
    <a class="sf-rw__btn" href="{{ $rwQuote }}"><span>{{ __('storefront.header_quote') }}</span></a>
    @endif
</div>
