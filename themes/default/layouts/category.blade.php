<!doctype html>
<html lang="{{ $lang ?? 'vi' }}"{!! ($dir ?? 'ltr') === 'rtl' ? ' dir="rtl"' : '' !!}{!! empty($motionOff) ? '' : ' data-motion="off"' !!}>
<head>
@include('theme::partials.head')
@if (isset($legalDocuments) || isset($documentLibrary))
@include('theme::partials.legal-styles')
@endif
@if (isset($documentLibrary))
@include('theme::partials.library-styles')
@endif
@include('theme::partials.tracking', ['trackingSlot' => 'head'])
@include('theme::partials.embed-code', ['embedSlot' => 'head'])
</head>
<body>
@include('theme::partials.embed-code', ['embedSlot' => 'body_top'])
    <a class="sf-skip" href="#noi-dung">{{ __('storefront.skip_to_content') }}</a>
@include('theme::partials.consent-bar')
    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@if (isset($legalDocuments))
{{-- the «Văn bản» section has a list of its own --}}
@include('theme::partials.legal-documents')
@elseif (isset($documentLibrary))
{{-- so has the document library --}}
@include('theme::partials.library-documents')
@else
    <main class="category" id="noi-dung" tabindex="-1">
        @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? [], 'class' => 'category__crumbs'])
        <h1 class="category__title">{{ $title }}</h1>
@if (trim((string) (($slotHtml ?? [])['before_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['before_list'] !!}</div>
@endif

        @if (count($posts) > 0)
            <ul class="category__list">
                @foreach ($posts as $post)
                    <li class="category__item">
                        <a href="{{ $post['url'] }}">{{ $post['title'] }}</a>
                    </li>
                @endforeach
            </ul>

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
            @include('theme::partials.sf-empty-state', ['title' => __($emptyKey ?? 'storefront.empty_category_title'), 'text' => isset($emptyKey) ? '' : __('storefront.empty_category_text'), 'button' => null])
        @endif
@if (trim((string) (($slotHtml ?? [])['after_list'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['after_list'] !!}</div>
@endif
    </main>
@endif
@include('theme::partials.embed-code', ['embedSlot' => 'body_end'])
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@include('theme::partials.embed-code', ['embedSlot' => 'foot'])
</body>
</html>
