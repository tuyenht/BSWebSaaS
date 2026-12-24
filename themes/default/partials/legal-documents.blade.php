{{--
    The list of official documents («Văn bản»): the breadcrumb, the heading, the filters (a plain GET form,
    no script), then the documents, newest day issued first: a table from 1024px, cards below it. Under
    the list only "previous" and "next": no page numbers and no total. With no document at all, or none
    found, one empty block in place of the list. $legalDocuments comes from LegalDocumentListPage; every
    text is Blade-escaped, and a filter value that is none is never printed.
--}}
@php
    $sfLegal = $legalDocuments;
    $sfRows = $sfLegal['rows'];
@endphp
<!doctype html>
<html lang="{{ $lang ?? 'vi' }}"{!! ($dir ?? 'ltr') === 'rtl' ? ' dir="rtl"' : '' !!}>
<head>
@include('theme::partials.head')
@include('theme::partials.legal-styles')
@include('theme::partials.tracking', ['trackingSlot' => 'head'])
@include('theme::partials.embed-code', ['embedSlot' => 'head'])
</head>
<body>
@include('theme::partials.embed-code', ['embedSlot' => 'body_top'])
    <a class="sf-skip" href="#noi-dung">{{ __('storefront.skip_to_content') }}</a>
@include('theme::partials.consent-bar')
    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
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
        <form class="sf-legal__form" role="search" aria-label="{{ __('storefront.legal_documents.filters') }}" action="{{ $sfLegal['action'] }}" method="get">
            <div class="sf-legal__q">
                <button type="submit" class="sf-legal__go" aria-label="{{ __('storefront.search.go') }}" title="{{ __('storefront.search.go') }}">@include('theme::partials.sf-icon', ['name' => 'search', 'size' => 20, 'stroke' => 2])</button>
                <input type="search" name="q" value="{{ $sfLegal['text'] }}" maxlength="{{ \App\Modules\Storefront\Search\SearchText::MAX_LENGTH }}" aria-label="{{ __('storefront.legal_documents.search_label') }}" placeholder="{{ __('storefront.legal_documents.search_example') }}" autocomplete="off" enterkeyhint="search">
            </div>
            <input class="sf-legal__toggle" type="checkbox" id="sf-legal-filter"{{ $sfLegal['open'] ? ' checked' : '' }}>
            <div class="sf-legal__bar">
                <label class="sf-legal__filter" for="sf-legal-filter">{{ __('storefront.legal_documents.filter') }}<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 6h16M7 12h10M10 18h4"/></svg></label>
                <span class="sf-legal__order">{{ __('storefront.legal_documents.newest') }}</span>
            </div>
@foreach ($sfLegal['choices'] as $sfChoice)
            <select class="sf-legal__sel" name="{{ $sfChoice['name'] }}" aria-label="{{ $sfChoice['label'] }}">
                <option value="">{{ $sfChoice['label'] }}</option>
@foreach ($sfChoice['options'] as $sfOption)
                <option value="{{ $sfOption['value'] }}"{{ $sfOption['on'] ? ' selected' : '' }}>{{ $sfOption['label'] }}</option>
@endforeach
            </select>
@endforeach
        </form>
@if ($sfRows === [])
        <div class="sf-legal__empty">
            @include('theme::partials.sf-icon', ['name' => 'search', 'size' => 32, 'stroke' => 1.6])
            <h2 class="sf-legal__empty-t">{{ $sfLegal['text'] !== '' ? __('storefront.legal_documents.none_for', ['q' => $sfLegal['text']]) : __('storefront.legal_documents.none') }}</h2>
            <p>{{ __('storefront.legal_documents.none_hint') }}</p>
            <a class="sf-legal__btn" href="{{ $sfLegal['plain'] }}">{{ __('storefront.legal_documents.clear') }}</a>
        </div>
@else
        <p class="sf-legal__cnt">{{ __('storefront.legal_documents.newest') }}</p>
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
                    <td><span class="sf-legal__no">{{ $sfRow['number'] }}</span></td>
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
@include('theme::partials.embed-code', ['embedSlot' => 'body_end'])
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@include('theme::partials.embed-code', ['embedSlot' => 'foot'])
</body>
</html>
