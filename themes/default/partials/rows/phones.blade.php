{{--
    Phone numbers in a row ($rwPhones: RowItems::phones), each a link that dials it. $rwHeader: a header
    row, which keeps the first two of a long list and opens the rest from «+N số»; $rwLook: the site's
    choice (auto, plain, two, btn), settled by Arrangement::phones; $rwEnd: the cell stands on the right,
    so the list opens toward the left. «Hotline» is said of the main number alone: a further number without
    a name keeps the name's line empty, so the numbers stay level.
--}}
@if (! empty($rwPhones))
@php
    $rwSet = \App\Modules\Theme\Chrome\Printing\Arrangement::phones(count($rwPhones), $rwHeader ?? false, array_filter(array_column($rwPhones, 'label')) !== [], $rwLook ?? 'auto');
    $rwRest = array_slice($rwPhones, $rwSet['shown']);
@endphp
<ul class="sf-rw__phones sf-rw__phones--{{ $rwSet['look'] }}{{ ($rwHeader ?? false) ? ' sf-rw__phones--head' : '' }}" role="list">
    @foreach (array_slice($rwPhones, 0, $rwSet['shown']) as $rwPhone)
    <li><a class="sf-rw__phone" href="{{ $rwPhone['href'] }}">@if (($rwHeader ?? false) && $loop->first && $rwSet['look'] !== 'btn')@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => $rwSet['look'] === 'two' ? 24 : 16])@endif<span class="sf-rw__phone-text">@if ($rwSet['look'] === 'two')@if ($rwPhone['label'] === null && ($rwPhone['key'] ?? null) !== 'main')<span class="sf-rw__label" aria-hidden="true">&nbsp;</span>@else<span class="sf-rw__label">{{ $rwPhone['label'] ?? __('storefront.hotline') }}</span>@endif @elseif ($rwPhone['label'] !== null)<span>{{ $rwPhone['label'] }}:</span> @endif<span class="sf-rw__number" dir="ltr">{{ $rwPhone['number'] }}</span></span></a></li>
    @endforeach
    @if ($rwRest !== [])
    <li>
        <details class="sf-rw__pop{{ ($rwEnd ?? false) ? ' sf-rw__pop--end' : '' }}">
            <summary class="sf-rw__phone"><span class="sf-rw__phone-text">@if ($rwSet['look'] === 'two')<span class="sf-rw__label">{{ __('storefront.phones_other') }}</span> @endif<span class="sf-rw__number">{{ __('storefront.phones_more', ['count' => count($rwRest)]) }}</span></span>@include('theme::partials.sf-icon', ['name' => 'chevron', 'size' => 16])</summary>
            <ul class="sf-rw__panel" role="list">
                @foreach ($rwRest as $rwPhone)
                <li><a class="sf-rw__option" href="{{ $rwPhone['href'] }}">@if ($rwPhone['label'] !== null)<span>{{ $rwPhone['label'] }}:</span> @endif<span class="sf-rw__number" dir="ltr">{{ $rwPhone['number'] }}</span></a></li>
                @endforeach
            </ul>
        </details>
    </li>
    @endif
</ul>
@endif
