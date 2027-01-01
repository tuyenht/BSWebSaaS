{{--
    The site's social pages in a row ($rwSocials: StorefrontChrome::socials; $rwName: the website's
    name). $rwLook: icon, name (the network's name as a link) or card (the Facebook page as a card,
    nothing without one).
--}}
@php
    $rwSocials = $rwSocials ?? [];
    $rwPage = ($rwLook ?? 'icon') === 'card' ? collect($rwSocials)->firstWhere('network', 'facebook') : null;
@endphp
@if (($rwLook ?? 'icon') === 'card')
@if ($rwPage !== null)
<a class="sf-rw__page" href="{{ $rwPage['url'] }}" rel="noopener">@include('theme::partials.sf-icon', ['name' => 'facebook', 'size' => 32])<span><strong>{{ $rwName ?? $rwPage['label'] }}</strong> <span class="sf-rw__follow">{{ __('storefront.follow_page') }}</span><span class="sr-only"> {{ $rwPage['label'] }} {{ __('storefront.external') }}</span></span></a>
@endif
@elseif ($rwSocials !== [])
<ul class="sf-rw__socials sf-rw__socials--{{ ($rwLook ?? 'icon') === 'name' ? 'name' : 'icon' }}" role="list" aria-label="{{ __('storefront.social_list') }}">
    @foreach ($rwSocials as $rwSocial)
    <li>@if (($rwLook ?? 'icon') === 'name')<a class="sf-rw__link" href="{{ $rwSocial['url'] }}" rel="noopener">{{ $rwSocial['label'] }}<span class="sr-only"> {{ __('storefront.external') }}</span></a>@else<a class="sf-rw__social" href="{{ $rwSocial['url'] }}" rel="noopener" aria-label="{{ __('storefront.social', ['network' => $rwSocial['label'], 'name' => $rwName ?? '']) }} {{ __('storefront.external') }}">@include('theme::partials.sf-icon', ['name' => $rwSocial['network'], 'size' => 24])</a>@endif</li>
    @endforeach
</ul>
@endif
