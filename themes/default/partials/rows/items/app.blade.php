{{-- The business's own app ($rwApps: name, href, qr of that same link): each store's link, and from 1024px the code a computer's visitor scans. --}}
<ul class="sf-rw__apps" role="list">
    @foreach ($rwApps as $rwApp)
    <li class="sf-rw__app"><a class="sf-rw__link sf-rw__link--icon" href="{{ $rwApp['href'] }}" rel="noopener">@include('theme::partials.sf-icon', ['name' => 'download', 'size' => 16])<span>{{ $rwApp['name'] }}</span><span class="sr-only"> {{ __('storefront.external') }}</span></a>{!! $rwApp['qr'] !!}</li>
    @endforeach
</ul>
