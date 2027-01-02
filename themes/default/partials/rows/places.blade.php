{{--
    The places of the business ($rwPlaces: RowItems::places), as cards or plain lines ($rwLook: card or
    line), laid out by how many there are (Arrangement::places). $rwNarrow: the cell shares its row
    with others, so the places stand one under another. Every place is in the HTML; past the first few
    the rest opens from «Xem cả N nơi», and a browser without :has() shows them all.
--}}
@if (! empty($rwPlaces))
@php
    $rwCount = count($rwPlaces);
    $rwGrid = \App\Modules\Theme\Chrome\Printing\Arrangement::places($rwCount, $rwNarrow ?? false);
    $rwCuts = array_keys(array_filter($rwGrid, static fn (array $screen): bool => $screen['shown'] < $rwCount));
@endphp
<div class="sf-rw__places sf-rw__places--{{ ($rwLook ?? 'card') === 'line' ? 'line' : 'card' }}{{ ($rwNarrow ?? false) ? ' sf-rw__places--narrow' : '' }}" style="--rw-t:{{ $rwGrid['tablet']['row'] }};--rw-d:{{ $rwGrid['desktop']['row'] }}">
    <ul class="sf-rw__grid" role="list" aria-label="{{ __('storefront.places_label') }}">
        @foreach ($rwPlaces as $rwPlace)
        <li class="sf-rw__place{{ implode('', array_map(static fn (string $screen): string => $loop->index >= $rwGrid[$screen]['shown'] ? ' sf-rw__off--'.$screen : '', $rwCuts)) }}">
            <p class="sf-rw__place-name">{{ $rwPlace['title'] }}</p>
            @if ($rwPlace['address'] !== null)
            <p>{{ $rwPlace['address'] }}</p>
            @endif
            @if ($rwPlace['tel'] !== null || $rwPlace['map'] !== null)
            <p class="sf-rw__place-links">
                @if ($rwPlace['tel'] !== null)
                <a class="sf-rw__link" href="{{ $rwPlace['tel'] }}" dir="ltr">{{ $rwPlace['phone'] }}</a>
                @endif
                @if ($rwPlace['map'] !== null)
                <a class="sf-rw__link" href="{{ $rwPlace['map'] }}" rel="noopener" aria-label="{{ __('storefront.view_map_of', ['name' => $rwPlace['title']]) }} {{ __('storefront.external') }}">{{ __('storefront.view_map') }}</a>
                @endif
            </p>
            @endif
        </li>
        @endforeach
    </ul>
    @if ($rwCuts !== [])
    <details class="sf-rw__more{{ implode('', array_map(static fn (string $screen): string => ' sf-rw__more--'.$screen, $rwCuts)) }}"><summary><span class="sf-rw__all">{{ __('storefront.places_all', ['count' => $rwCount]) }}</span><span class="sf-rw__fewer">{{ __('storefront.places_fewer') }}</span>@include('theme::partials.sf-icon', ['name' => 'chevron', 'size' => 16])</summary></details>
    @endif
</div>
@endif
