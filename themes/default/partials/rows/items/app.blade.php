{{--
    The business's own app ($rwApps: name, href, qr of that same link): each store's link. In a footer the code
    a computer's visitor scans stands under it from 1024px. A header row ($rwHeader) has the links alone, so it
    keeps its height, and one button that opens the codes from 1024px ($rwEnd: the cell stands on the right).
--}}
<ul class="sf-rw__apps{{ $rwHeader ? ' sf-rw__apps--row' : '' }}" role="list">
    @foreach ($rwApps as $rwApp)
    <li class="sf-rw__app"><a class="sf-rw__link sf-rw__link--icon" href="{{ $rwApp['href'] }}" rel="noopener">@include('theme::partials.sf-icon', ['name' => 'download', 'size' => 16])<span>{{ $rwApp['name'] }}</span><span class="sr-only"> {{ __('storefront.external') }}</span></a>@if (! $rwHeader){!! $rwApp['qr'] !!}@endif</li>
    @endforeach
    @if ($rwHeader)
    <li class="sf-rw__codes">
        <details class="sf-rw__pop{{ $rwEnd ? ' sf-rw__pop--end' : '' }}">
            <summary class="sf-rw__phone sf-rw__icon">@include('theme::partials.sf-icon', ['name' => 'qr', 'size' => 20])<span class="sr-only">{{ __('storefront.app_codes') }}</span></summary>
            <ul class="sf-rw__panel" role="list">
                @foreach ($rwApps as $rwApp)
                <li class="sf-rw__app"><span>{{ $rwApp['name'] }}</span>{!! $rwApp['qr'] !!}</li>
                @endforeach
            </ul>
        </details>
    </li>
    @endif
</ul>
