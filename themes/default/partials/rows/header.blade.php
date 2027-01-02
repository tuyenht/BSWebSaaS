{{--
    The header made of rows ($headerRows: RowsHeader::print): the notice, the rows, the phone row that stands
    in for the rows with the logo or the menu below the menu's width, the search panel and the phone menu.
    The <header> has no box of its own (display: contents), so a row that stays at the top stays while the
    whole page scrolls, whatever the height of the rows above it: no script, nothing moves.
--}}
@php
    $sfLanguages = $languages ?? [];
    $drawerMenu = \App\Modules\Theme\Chrome\StorefrontChrome::drawerCapDepth(! empty($mobileMenu) ? $mobileMenu : ($menu ?? []));
    $sfSearch = ! empty($search) ? $search : null;
    $sfMenuXl = $headerRows['wide'];
    $sfSizes = ['m' => __('storefront.text_size_m'), 'l' => __('storefront.text_size_l'), 'xl' => __('storefront.text_size_xl')];
    $sfCallHref = \App\Modules\Shared\Support\SafeLink::tel($brand['phone'] ?? null);
    $rwNotice = $headerRows['notice'];
    // the page that opens with a large picture has the last row, and the phone row, over it
    // (a list page has a band of its own: its texts, not a printed block)
    $rwFirst = $firstBlock ?? (is_string($band ?? null) ? $band : '');
    $rwOver = $headerRows['over'] !== null && \App\Modules\Theme\Chrome\StorefrontChrome::opensWithPicture($leadBlock ?? null, $rwFirst) ? $headerRows['over'] : null;
    $rwRows = $rwOver === null ? $headerRows['rows'] : [...array_slice($headerRows['rows'], 0, -1), $rwOver['row']];
    $rwPhone = $rwOver === null ? $headerRows['phone'] : $rwOver['phone'];
@endphp
@if ($rwNotice !== null)
<div class="sf-rw sf-rw__notice" style="{{ $rwNotice['style'] }}"@isset($rwNotice['mark']) data-ch="{{ $rwNotice['mark'] }}"@endisset>
    <div class="sf-container">
        <p>@if ($rwNotice['to'] !== null)<a class="sf-rw__link" href="{{ $rwNotice['to']['href'] }}"@if ($rwNotice['to']['blank']) target="_blank"@endif @if ($rwNotice['to']['blank'] || $rwNotice['to']['external']) rel="noopener"@endif{{ $rwNotice['to']['download'] ? ' download' : '' }}>{{ $rwNotice['text'] }}@if ($rwNotice['to']['blank'] || $rwNotice['to']['external'])<span class="sr-only"> {{ __('storefront.external') }}</span>@endif</a>@else{{ $rwNotice['text'] }}@endif</p>
    </div>
</div>
@endif
<header class="sf-header sf-rw__head{{ $headerRows['sticky'] ? ' sf-header--sticky' : '' }}{{ $sfMenuXl ? ' sf-header--menu-xl' : '' }}{{ $headerRows['narrow'] ? ' sf-rw__head--mob' : '' }}" role="banner">
@foreach ($rwRows as $rwRow)
@include('theme::partials.rows.head-row', ['rwPhoneRow' => false, 'rwVeil' => $rwOver !== null && $loop->last])
@endforeach
@if ($rwPhone !== null)
@include('theme::partials.rows.head-row', ['rwRow' => $rwPhone, 'rwPhoneRow' => true, 'rwVeil' => $rwOver !== null])
@endif
@if ($headerRows['panel'])
@include('theme::partials.search-panel')
@endif
@if ($headerRows['opens'])
@include('theme::partials.drawer')
@endif
@include('theme::partials.header-noscript')
</header>
