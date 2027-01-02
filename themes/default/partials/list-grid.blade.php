{{--
    A category list page as a card grid (layouts grid-product / grid-project / grid-news). The
    category title band carries the page's single h1, the breadcrumb, the category's description and
    its cover photo (the page's main image: eager, high priority, srcset; no cover: the solid band),
    so card titles are h2. Chips link to the child categories' own pages. The first card's photo is the likely LCP
    image (high priority); the rest load lazily, so on a phone the photos below the fold do not
    compete with it (on a wide screen the browser still fetches the ones in view at once). Products
    stand two to a row on a phone; news and project cards there are compact rows. On the first page
    of a news list with more than three posts, the newest is the wide featured card above the grid.
    `cards` and `chips` are built by the controller from stored routes; no id reaches the markup.
    `band.pattern` gives the plain band its diagonal pattern (a tag's page).
    A news list has its own search box beside the chips (`listSearch`: the words typed, and whether its
    results are shown): a plain GET form to the list itself. Its results are a plain grid, with no featured
    card, and a search that finds nothing says so.
    `listVariant` (photo, large, price): the cards are drawn by partials/list-look instead of the grid, with
    no featured card; everything around them is the same.
--}}
@php
    $sfKind = in_array($kind ?? 'news', ['product', 'project', 'news', 'job'], true) ? $kind : 'news';
    $sfGrid = ['product' => 'sf-grid--3p', 'job' => 'sf-grid--2'][$sfKind] ?? 'sf-grid--3m';
    $sfSizes = $sfKind === 'product'
        ? '(min-width:1360px) 408px, (min-width:1024px) calc((100vw - 8.5rem)/3), (min-width:640px) calc((100vw - 5rem)/2), calc((100vw - 2.75rem)/2)'
        : '(min-width:1360px) 408px, (min-width:1024px) calc((100vw - 8.5rem)/3), (min-width:768px) calc((100vw - 5rem)/2), calc(100vw - 2rem)';
    $sfCards = $cards ?? [];
    $sfVariant = in_array($listVariant ?? null, ['photo', 'large', 'price'], true) ? $listVariant : null;
    // A news list's search box (beside the chips): the words typed, and whether its results are shown.
    $sfSearch = $sfKind === 'news' && is_array($listSearch ?? null) ? $listSearch : null;
    $sfSearching = ($sfSearch['on'] ?? false) === true;
    // Page 1 only (no "previous" or "first page" link): a later page is a plain grid, and so are search results.
    $sfFeatured = $sfKind === 'news' && $sfVariant === null && ! $sfSearching && count($sfCards) > 3 && empty($pagination['prevUrl']) && empty($pagination['firstUrl'])
        ? array_shift($sfCards) : null;
    // The lead is the page's one high-priority photo: the band cover, else the featured card, but only
    // when that card has a photo; otherwise the first grid card that has one takes the role.
    $sfLead = ! empty($band['image']) || ($sfFeatured !== null && ! empty($sfFeatured['image']));
    $sfFirstPhoto = $sfLead ? null : array_key_first(array_filter($sfCards, fn (array $c): bool => ! empty($c['image'])));
    $sfChips = $chips ?? [];
    $sfAll = collect($sfChips)->first();
@endphp
<!doctype html>
<html lang="{{ $lang ?? 'vi' }}"{!! ($dir ?? 'ltr') === 'rtl' ? ' dir="rtl"' : '' !!}{!! empty($motionOff) ? '' : ' data-motion="off"' !!}>
<head>
@include('theme::partials.head')
@include('theme::partials.tracking', ['trackingSlot' => 'head'])
@include('theme::partials.embed-code', ['embedSlot' => 'head'])
</head>
<body>
@include('theme::partials.embed-code', ['embedSlot' => 'body_top'])
    <a class="sf-skip" href="#noi-dung">{{ __('storefront.skip_to_content') }}</a>
@include('theme::partials.consent-bar')
    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
    <main class="sf-list sf-list--{{ $sfKind }}" id="noi-dung" tabindex="-1">
        @include('theme::sections.page_header', [
            'props' => ['title' => $title, 'subtitle' => $band['subtitle'] ?? '', 'image_url' => $band['image'] ?? null, 'pattern' => ! empty($band['pattern']) ? 'on' : 'off', '_lead' => true, '_high' => true, '_crumbs' => $breadcrumb ?? []],
            'listSrcset' => $band['srcset'] ?? null,
        ])
@if (trim((string) (($slotHtml ?? [])['before_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['before_list'] !!}</div>
@endif
        <div class="sf-container sf-list__body">
@if ($sfSearch !== null)
            <div class="sf-list-tools">
@endif
@if ($sfChips !== [])
            <nav class="sf-chips" aria-label="{{ __('storefront.filter_categories') }}">
                <ul class="sf-chips__list">
@foreach ($sfChips as $chip)
                    <li><a class="sf-chips__chip" href="{{ $chip['url'] }}"@if ($chip['current']) aria-current="page"@endif>{{ $chip['name'] }}</a></li>
@endforeach
                </ul>
            </nav>
@endif
@if ($sfSearch !== null)
                <form class="sf-list-search" role="search" aria-label="{{ __('storefront.list_search') }}" action="{{ url()->current() }}" method="get">
                    <label class="sf-list-search__field">
                        <span class="sr-only">{{ __('storefront.list_search') }}</span>
                        <input class="sf-list-search__in" type="search" name="q" value="{{ $sfSearch['q'] ?? '' }}" placeholder="{{ __('storefront.list_search_placeholder') }}" autocomplete="off" enterkeyhint="search" maxlength="{{ \App\Modules\Storefront\Search\SearchText::MAX_LENGTH }}">
                        <svg class="sf-list-search__icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                    </label>
                </form>
            </div>
@endif
@if ($sfFeatured !== null)
            @include('theme::partials.sf-card', ['card' => $sfFeatured, 'kind' => 'news', 'level' => 'h2', 'featured' => true, 'sizes' => '(min-width:1360px) 640px, (min-width:1024px) calc((100vw - 4rem)/2), calc(100vw - 2rem)', 'priority' => (empty($band['image']) && ! empty($sfFeatured['image'])) ? 'high' : 'lazy'])
@endif
@if ($sfKind === 'job')
            <header class="sf-jobs-head">
                <h2 class="sf-jobs-head__title">{{ __('storefront.jobs_open_title') }}</h2>
                <p class="sf-jobs-head__count">{{ (count($sfCards) > 0 && empty($pagination['prevUrl']) && empty($pagination['nextUrl']) && empty($pagination['firstUrl'])) ? __('storefront.jobs_open_count', ['count' => count($sfCards)]) : __('storefront.jobs_updated') }}</p>
            </header>
@endif
@if (count($sfCards) > 0)
@if ($sfVariant !== null)
            @include('theme::partials.list-look', ['look' => $sfVariant, 'items' => $sfCards, 'firstPhoto' => $sfFirstPhoto])
@else
            <ul class="sf-grid {{ $sfGrid }}">
@foreach ($sfCards as $index => $card)
                <li>@include('theme::partials.sf-card', ['card' => $card, 'kind' => $sfKind, 'level' => $sfKind === 'job' ? 'h3' : 'h2', 'list' => true, 'sizes' => $sfSizes, 'priority' => $index === $sfFirstPhoto ? 'high' : 'lazy'])</li>
@endforeach
            </ul>
@endif
@if (! empty($pagination['prevUrl']) || ! empty($pagination['nextUrl']) || ! empty($pagination['firstUrl']))
            <nav class="pagination" aria-label="{{ __('storefront.pagination') }}">
@if (! empty($pagination['firstUrl']))
                <a class="pagination__first" href="{{ $pagination['firstUrl'] }}">{{ __('storefront.back_to_first') }}</a>
@endif
@if (! empty($pagination['prevUrl']))
                <a class="pagination__prev" rel="prev" href="{{ $pagination['prevUrl'] }}">{{ __('storefront.prev_page') }}</a>
@endif
@if (! empty($pagination['nextUrl']))
                <a class="pagination__next" rel="next" href="{{ $pagination['nextUrl'] }}">{{ __('storefront.next_page') }}</a>
@endif
            </nav>
@endif
@else
@if ($sfKind === 'job')
@php
    $sfCv = \App\Modules\Storefront\Support\SlotContext::contact(is_array($brand ?? null) ? $brand : null)['mail'];
@endphp
            <div class="sf-empty-box sf-empty-box--jobs">
                <p class="sf-empty-box__title">{{ __($emptyKey ?? 'storefront.no_jobs') }}</p>
                <p class="sf-empty-box__text">{{ __('storefront.jobs_empty_hint') }}</p>
@if ($sfCv !== null)
                <a class="sf-empty-box__button" href="{{ $sfCv }}">{{ __('storefront.jobs_send_cv') }}</a>
@endif
@if ($sfAll !== null && $sfAll['all'] && ! $sfAll['current'])
                <a class="sf-empty-box__link" href="{{ $sfAll['url'] }}">{{ $sfAll['name'] }}</a>
@endif
            </div>
@elseif ($sfKind === 'news' && ! $sfSearching)
@php
    // "the latest news" is the parent list (its "all" chip): a category with no posts yet points there; the top
    // news category itself has nowhere newer to point, so it shows the message alone.
    $sfLatest = ($sfAll !== null && $sfAll['all'] && ! $sfAll['current']) ? $sfAll['url'] : null;
@endphp
            @include('theme::partials.sf-empty-state', [
                'title' => __('storefront.empty_category_title'),
                'text' => __('storefront.empty_category_text').($sfLatest !== null ? ' '.__('storefront.empty_category_wait') : ''),
                'button' => $sfLatest !== null ? ['label' => __('storefront.empty_category_latest'), 'href' => $sfLatest] : null,
            ])
@else
            <div class="sf-empty-box">
                <p>{{ __($sfSearching ? 'storefront.list_search_none' : ($emptyKey ?? 'storefront.no_posts')) }}</p>
@if ($sfAll !== null && $sfAll['all'] && ! $sfAll['current'])
                <a class="sf-empty-box__link" href="{{ $sfAll['url'] }}">{{ $sfAll['name'] }}</a>
@endif
            </div>
@if ($sfSearching && ! empty($pagination['nextUrl']))
            {{-- a large site's search found none in the newest posts it read: older ones may still match --}}
            <nav class="pagination" aria-label="{{ __('storefront.pagination') }}">
@if (! empty($pagination['firstUrl']))
                <a class="pagination__first" href="{{ $pagination['firstUrl'] }}">{{ __('storefront.back_to_first') }}</a>
@endif
                <a class="pagination__next" rel="next" href="{{ $pagination['nextUrl'] }}">{{ __('storefront.next_page') }}</a>
            </nav>
@endif
@endif
@endif
        </div>
@if (trim((string) (($slotHtml ?? [])['after_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['after_list'] !!}</div>
@endif
    </main>
@include('theme::partials.embed-code', ['embedSlot' => 'body_end'])
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@include('theme::partials.embed-code', ['embedSlot' => 'foot'])
</body>
</html>
