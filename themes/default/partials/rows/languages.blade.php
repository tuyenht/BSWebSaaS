{{--
    The language choice in a row ($languages: StorefrontChrome::languages, empty on a site with one
    language). $rwSpot: header, phone (the phone row: an icon that opens the list) or wide (the footer
    and the ☰ menu); $rwLook: the site's choice, settled by Arrangement::languages; $rwEnd: the cell
    stands on the right, so the list opens toward the left. A language without this page leads to its
    home page, and says so.
--}}
@if (! empty($languages))
@php
    $rwSpot = $rwSpot ?? 'header';
    $rwKind = \App\Modules\Theme\Chrome\Printing\Arrangement::languages(count($languages), $rwSpot, $rwLook ?? 'auto', \App\Modules\Theme\Chrome\Printing\RowItems::everyFlag($languages));
    $rwNow = collect($languages)->firstWhere('current', true) ?? $languages[0];
@endphp
@if ($rwKind === 'list')
<details class="sf-rw__pop{{ ($rwEnd ?? false) ? ' sf-rw__pop--end' : '' }}">
    <summary class="sf-rw__phone{{ $rwSpot === 'phone' ? ' sf-rw__icon' : '' }}">@include('theme::partials.sf-icon', ['name' => 'globe', 'size' => $rwSpot === 'phone' ? 24 : 16])<span class="sr-only">{{ __('storefront.language') }}: </span>@if ($rwSpot === 'phone')<span class="sr-only" lang="{{ $rwNow['locale'] }}">{{ $rwNow['name'] }}</span>@else<span lang="{{ $rwNow['locale'] }}">{{ $rwNow['name'] }}</span>@include('theme::partials.sf-icon', ['name' => 'chevron', 'size' => 16])@endif</summary>
    <ul class="sf-rw__panel" role="list" aria-label="{{ __('storefront.language') }}">
        @foreach ($languages as $language)
        <li><a class="sf-rw__option" href="{{ $language['href'] }}" hreflang="{{ $language['locale'] }}" lang="{{ $language['locale'] }}" dir="{{ $language['dir'] }}"@if ($language['current']) aria-current="true"@endif>{{ $language['name'] }}@if ($language['fallback']) <small lang="{{ app()->getLocale() }}">{{ __('storefront.lang_home') }}</small>@endif</a></li>
        @endforeach
    </ul>
</details>
@else
<ul class="sf-rw__langs sf-rw__langs--{{ $rwKind }}" role="list" aria-label="{{ __('storefront.language') }}">
    @foreach ($languages as $language)
    <li><a class="sf-rw__lang" href="{{ $language['href'] }}" hreflang="{{ $language['locale'] }}" lang="{{ $language['locale'] }}" dir="{{ $language['dir'] }}"@if ($language['current']) aria-current="true"@endif>@if ($rwKind === 'flag')<img src="{{ \App\Modules\Theme\Chrome\Printing\RowItems::flag($language['locale']) }}" alt="{{ $language['name'] }}" width="24" height="24" decoding="async" fetchpriority="low">@elseif ($rwKind === 'code'){{ strtoupper($language['locale']) }}<span class="sr-only"> – {{ $language['name'] }}</span>@else{{ $language['name'] }}@endif@if ($language['fallback']) <small lang="{{ app()->getLocale() }}"@if ($rwKind !== 'full') class="sr-only"@endif>{{ __('storefront.lang_home') }}</small>@endif</a></li>
    @endforeach
</ul>
@endif
@endif
