{{--
    The body of the list of official documents («Văn bản»), inside the category layout's page: the breadcrumb,
    the heading, the filters (plain GET forms, no script), then the documents, newest day issued first: a table
    from 1024px, cards below it and where large text leaves the table too little room. Under the list only "previous" and "next": no page numbers and no total. With
    no document at all, or none found, one empty block in place of the list. $legalDocuments comes from
    LegalDocumentListPage; every text is Blade-escaped, and a filter value that is none is never printed.
    Below 1024px the page shows the search box and «Lọc», which opens the whole form as a sheet (the browser's
    popover: Esc, a tap outside and the focus going back are its own). The box outside the sheet is a form of
    its own that carries the chosen filters along. sf-legal.js keeps both boxes saying the same, keeps the
    focus in the open sheet and closes it when the window grows past the sheet's width.
--}}
@php
    $sfLegal = $legalDocuments;
    $sfRows = $sfLegal['rows'];
    $sfTyped = $sfLegal['short'] !== '' ? $sfLegal['short'] : $sfLegal['text'];
    $sfShort = $sfLegal['short'] !== '' ? __('storefront.legal_documents.short', ['min' => \App\Modules\Storefront\Search\SearchText::MIN_LENGTH]) : '';
@endphp
    <main class="sf-legal" id="noi-dung" tabindex="-1">
        @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? []])
        <h1 class="sf-legal__h1">{{ $title }}</h1>
@if ($sfLegal['lead'] !== '')
        <p class="sf-legal__lead">{{ $sfLegal['lead'] }}</p>
@endif
@if (trim((string) (($slotHtml ?? [])['before_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['before_list'] !!}</div>
@endif
@if ($sfLegal['none'])
        <div class="sf-legal__empty">
            @include('theme::partials.sf-icon', ['name' => 'document', 'size' => 32, 'stroke' => 1.6])
            <h2 class="sf-legal__empty-t">{{ __('storefront.legal_documents.empty_title') }}</h2>
            <p>{{ __('storefront.legal_documents.empty_text') }}</p>
        </div>
@else
@vite(['resources/js/sf-legal.js'])
        <form class="sf-legal__find" role="search" aria-label="{{ __('storefront.legal_documents.search_label') }}" action="{{ $sfLegal['action'] }}" method="get">
            @include('theme::partials.legal-search', ['typed' => $sfTyped, 'describedBy' => $sfShort !== '' ? 'sf-legal-short' : null])
@foreach ($sfLegal['choices'] as $sfChoice)
@foreach ($sfChoice['options'] as $sfOption)
@if ($sfOption['on'])
            <input type="hidden" name="{{ $sfChoice['name'] }}" value="{{ $sfOption['value'] }}">
@endif
@endforeach
@endforeach
@if ($sfShort !== '')
            <p class="sf-legal__hint" id="sf-legal-short" role="status">{{ $sfShort }}</p>
@endif
            <div class="sf-legal__bar">
                <button type="button" class="sf-legal__filter" popovertarget="sf-legal-sheet">{{ $sfLegal['chosen'] > 0 ? __('storefront.legal_documents.filter_count', ['count' => $sfLegal['chosen']]) : __('storefront.legal_documents.filter') }}<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 6h16M7 12h10M10 18h4"/></svg></button>
                <span class="sf-legal__order">{{ __('storefront.legal_documents.newest') }}</span>
            </div>
        </form>
        <form class="sf-legal__form" role="search" aria-label="{{ __('storefront.legal_documents.filters') }}" action="{{ $sfLegal['action'] }}" method="get">
            <div class="sf-legal__panel" id="sf-legal-sheet" popover role="group" aria-labelledby="sf-legal-sheet-h">
                <div class="sf-legal__sheet-h">
                    <b id="sf-legal-sheet-h">{{ __('storefront.legal_documents.filters') }}</b>
                    <button type="button" class="sf-legal__x" popovertarget="sf-legal-sheet" popovertargetaction="hide" aria-label="{{ __('storefront.legal_documents.close') }}" title="{{ __('storefront.legal_documents.close') }}" autofocus>@include('theme::partials.sf-icon', ['name' => 'close', 'size' => 20])</button>
                </div>
                <div class="sf-legal__body">
                @include('theme::partials.legal-search', ['typed' => $sfTyped, 'describedBy' => $sfShort !== '' ? 'sf-legal-short-wide' : null])
@foreach ($sfLegal['choices'] as $sfChoice)
                <select class="sf-legal__sel{{ array_filter(array_column($sfChoice['options'], 'on')) !== [] ? ' sf-legal__sel--on' : '' }}" name="{{ $sfChoice['name'] }}" aria-label="{{ $sfChoice['label'] }}">
                    <option value="">{{ $sfChoice['label'] }}</option>
@foreach ($sfChoice['options'] as $sfOption)
                    <option value="{{ $sfOption['value'] }}"{{ $sfOption['on'] ? ' selected' : '' }}>{{ $sfOption['label'] }}</option>
@endforeach
                </select>
@endforeach
                <span class="sf-legal__order sf-legal__order--sheet">{{ __('storefront.legal_documents.newest') }}</span>
                </div>
                <div class="sf-legal__act">
                    <button type="submit" class="sf-legal__apply">{{ __('storefront.legal_documents.filter') }}</button>
@if ($sfLegal['filtering'])
                    <a class="sf-legal__btn sf-legal__reset" href="{{ $sfLegal['plain'] }}">{{ __('storefront.legal_documents.clear') }}</a>
@endif
                </div>
            </div>
        </form>
@if ($sfShort !== '')
        <p class="sf-legal__hint sf-legal__hint--wide" id="sf-legal-short-wide" role="status">{{ $sfShort }}</p>
@endif
@if ($sfRows === [])
        <div class="sf-legal__empty">
@if ($sfLegal['text'] !== '')
            @include('theme::partials.sf-icon', ['name' => 'search', 'size' => 32, 'stroke' => 1.6])
@else
            <svg class="sf-legal__nofilter" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12.5 3H3a1 1 0 0 0-.7 1.7l7.2 8a2 2 0 0 1 .5 1.3v6a1 1 0 0 0 .6.9l2 1A1 1 0 0 0 14 21v-7a2 2 0 0 1 .5-1.3l.4-.5M16.5 3.5l5 5M21.5 3.5l-5 5"/></svg>
@endif
            <h2 class="sf-legal__empty-t">{{ $sfLegal['text'] !== '' ? __('storefront.legal_documents.none_for', ['q' => $sfLegal['text']]) : __('storefront.legal_documents.none') }}</h2>
            <p>{{ __('storefront.legal_documents.none_hint') }}</p>
            <a class="sf-legal__btn" href="{{ $sfLegal['plain'] }}">{{ __('storefront.legal_documents.clear') }}</a>
        </div>
@else
        <div class="sf-legal__cnt">
            <p>{{ __('storefront.legal_documents.newest') }}</p>
@if ($sfLegal['filtering'])
            <a class="sf-legal__btn sf-legal__drop" href="{{ $sfLegal['plain'] }}">{{ __('storefront.legal_documents.clear') }}</a>
@endif
        </div>
        <div class="sf-legal__list">
        <table class="sf-legal__table">
            <thead>
                <tr>
                    <th scope="col">{{ __('storefront.legal_documents.number') }}</th>
                    <th scope="col">{{ __('storefront.legal_documents.summary') }}</th>
                    <th scope="col">{{ __('storefront.legal_documents.issued') }}</th>
                    <th scope="col">{{ __('storefront.legal_documents.issuer') }}</th>
                    <th scope="col">{{ __('storefront.legal_documents.validity') }}</th>
                </tr>
            </thead>
            <tbody>
@foreach ($sfRows as $sfRow)
                <tr>
                    <td><span @class(['sf-legal__no', 'sf-legal__no--short' => mb_strlen($sfRow['number']) <= 24])>{{ $sfRow['number'] }}</span></td>
                    <td>@if ($sfRow['kind'] !== '')<small class="sf-legal__kind">{{ $sfRow['kind'] }}</small>@endif<a class="sf-legal__link"@if ($sfRow['url'] !== null) href="{{ $sfRow['url'] }}"@endif>{{ $sfRow['title'] }}</a></td>
                    <td><time datetime="{{ $sfRow['issuedAt'] }}">{{ $sfRow['issued'] }}</time></td>
                    <td>{{ $sfRow['issuer'] }}</td>
                    <td><span class="sf-legal__state sf-legal__state--{{ $sfRow['state'] }}">{{ $sfRow['stateLabel'] }}</span></td>
                </tr>
@endforeach
            </tbody>
        </table>
        <ul class="sf-legal__cards">
@foreach ($sfRows as $sfRow)
            <li class="sf-legal__card">@include('theme::partials.legal-card', ['row' => $sfRow, 'full' => true])</li>
@endforeach
        </ul>
        </div>
@endif
@if (! empty($pagination['prevUrl']) || ! empty($pagination['nextUrl']))
        <nav class="sf-legal__pages" aria-label="{{ __('storefront.pagination') }}">
@if (! empty($pagination['prevUrl']))
            <a class="sf-legal__page" rel="prev" href="{{ $pagination['prevUrl'] }}">{{ __('storefront.prev_page') }}</a>
@endif
@if (! empty($pagination['nextUrl']))
            <a class="sf-legal__page sf-legal__page--next" rel="next" href="{{ $pagination['nextUrl'] }}">{{ __('storefront.next_page') }}</a>
@endif
        </nav>
@endif
@endif
@if (trim((string) (($slotHtml ?? [])['after_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['after_list'] !!}</div>
@endif
    </main>
