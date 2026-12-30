{{--
    The body of the document library's list, inside the category layout's page: the breadcrumb, the heading, the
    search box (a plain GET form, no script), the groups as links, then the documents, newest first, each with the
    button that saves its file. $documentLibrary comes from LibraryListPage; every text is Blade-escaped.
--}}
@php($sfLib = $documentLibrary)
    <main class="sf-legal sf-lib" id="noi-dung" tabindex="-1">
        @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? []])
        <h1 class="sf-legal__h1">{{ $title }}</h1>
@if ($sfLib['lead'] !== '')
        <p class="sf-legal__lead">{{ $sfLib['lead'] }}</p>
@endif
@if (trim((string) (($slotHtml ?? [])['before_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['before_list'] !!}</div>
@endif
@if (! $sfLib['none'])
        <form role="search" aria-label="{{ __('storefront.library.search') }}" action="{{ $sfLib['action'] }}" method="get">
            <div class="sf-legal__q">
                <button type="submit" class="sf-legal__go" aria-label="{{ __('storefront.search.go') }}" title="{{ __('storefront.search.go') }}">@include('theme::partials.sf-icon', ['name' => 'search', 'size' => 20, 'stroke' => 2])</button>
                <input type="search" name="q" value="{{ $sfLib['typed'] }}" maxlength="{{ \App\Modules\Storefront\Search\SearchText::MAX_LENGTH }}" aria-label="{{ __('storefront.library.search') }}"@if ($sfLib['short']) aria-describedby="sf-lib-short"@endif placeholder="{{ __('storefront.library.search') }}" autocomplete="off" enterkeyhint="search">
            </div>
        </form>
@if ($sfLib['short'])
        <p class="sf-legal__hint" id="sf-lib-short" role="status">{{ __('storefront.legal_documents.short', ['min' => \App\Modules\Storefront\Search\SearchText::MIN_LENGTH]) }}</p>
@endif
@endif
@if ($sfLib['chips'] !== [])
        <nav aria-label="{{ __('storefront.library.groups') }}">
            <ul class="sf-lib__chips">
@foreach ($sfLib['chips'] as $sfChip)
                <li><a class="sf-lib__chip" href="{{ $sfChip['url'] }}"@if ($sfChip['on']) aria-current="page"@endif>{{ $sfChip['name'] }}</a></li>
@endforeach
            </ul>
        </nav>
@endif
@if ($sfLib['rows'] === [])
{{-- a search looks at a bounded number of posts for one page: an empty page is not yet the answer for all of them --}}
@php($sfNone = match (true) {
    $sfLib['none'] => ['empty_title', 'empty_text'],
    ! empty($pagination['nextUrl']) => ['none_here', 'none_here_hint'],
    $sfLib['first'] !== null => ['none_older', 'none_hint'],
    default => ['none_for', 'none_hint'],
})
        <div class="sf-legal__empty">
            @include('theme::partials.sf-icon', ['name' => $sfLib['none'] ? 'folder-open' : 'search', 'size' => 32, 'stroke' => 1.6])
            <h2 class="sf-legal__empty-t">{{ __('storefront.library.'.$sfNone[0], ['q' => $sfLib['text']]) }}</h2>
            <p>{{ __('storefront.library.'.$sfNone[1]) }}</p>
        </div>
@else
        <ul class="sf-legal__annex-l">
@foreach ($sfLib['rows'] as $sfRow)
            <li class="sf-legal__annex">@include('theme::partials.library-row', ['row' => $sfRow, 'save' => true])</li>
@endforeach
        </ul>
@endif
@if ($sfLib['first'] !== null || ! empty($pagination['nextUrl']))
        <nav class="sf-legal__pages" aria-label="{{ __('storefront.pagination') }}">
@if ($sfLib['first'] !== null)
            <a class="sf-legal__page" href="{{ $sfLib['first'] }}">{{ __('storefront.back_to_first') }}</a>
@endif
@if (! empty($pagination['nextUrl']))
            <a class="sf-legal__page sf-legal__page--next" rel="next" href="{{ $pagination['nextUrl'] }}">{{ __('storefront.next_page') }}</a>
@endif
        </nav>
@endif
@if (trim((string) (($slotHtml ?? [])['after_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['after_list'] !!}</div>
@endif
    </main>
