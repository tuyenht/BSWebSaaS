{{--
    The bar of links to a page's sections («Thanh mục lục», board 27): plain anchor links that stay at the
    top while the page scrolls. `$pageContents` = PageContents::of(): id and label, three or more.
    sf-toc.js marks the section being read and shows the arrows when the bar is wider than the window;
    without it the bar is a row of links that scrolls sideways.
--}}
    <nav class="sf-ptoc" aria-label="{{ __('storefront.page_contents') }}">
        <button type="button" class="sf-ptoc__arrow" data-toc-prev hidden aria-label="{{ __('storefront.rail_prev') }}" title="{{ __('storefront.rail_prev') }}">@include('theme::partials.sf-icon', ['name' => 'chevron-left', 'size' => 20])</button>
        <ul class="sf-ptoc__list">
@foreach ($pageContents as $item)
@if ($item['class'] !== '')
            <li class="{{ $item['class'] }}">
@else
            <li>
@endif
                <a class="sf-ptoc__link" href="#{{ $item['id'] }}">{{ $item['label'] }}</a></li>
@endforeach
        </ul>
        <button type="button" class="sf-ptoc__arrow" data-toc-next hidden aria-label="{{ __('storefront.rail_next') }}" title="{{ __('storefront.rail_next') }}">@include('theme::partials.sf-icon', ['name' => 'chevron-right', 'size' => 20])</button>
    </nav>
