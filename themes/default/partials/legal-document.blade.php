{{--
    One official document: the breadcrumb, the heading (its kind, number and summary), a band when it is
    not yet in force, no longer or only partly so, a band saying that it has no file, the post's own
    content, and beside it (below it on a phone) its facts and the newest documents of the same kind.
    $legalDocument comes from LegalDocumentPost; every text is Blade-escaped, the content is the blocks' own HTML.
--}}
@php
    $sfDoc = $legalDocument;
    $sfHasText = trim((string) ($sections ?? '')) !== '';
    // Only partly in force and with no text: the sentence sends the reader to the file, so the band about files is left out.
    $sfBand = match ($sfDoc['state']) {
        'not_yet' => __('storefront.legal_documents.banner.not_yet', ['date' => $sfDoc['from']]),
        'expired' => __('storefront.legal_documents.banner.expired'),
        'partial' => __($sfHasText ? 'storefront.legal_documents.banner.partial_body' : 'storefront.legal_documents.banner.partial_file'),
        default => null,
    };
    $sfFacts = array_filter([
        'number' => $sfDoc['number'], 'kind' => $sfDoc['kind'], 'issuer' => $sfDoc['issuer'], 'issued' => $sfDoc['issued'], 'effective' => $sfDoc['from'],
    ], fn (string $fact): bool => $fact !== '');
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
    <a class="sf-skip" href="#noi-dung"@if (! empty($preview)) target="_self"@endif>{{ __('storefront.skip_to_content') }}</a>
@if (! empty($preview))
    <p class="sf-preview" role="note">{{ __(! empty($previewLive) ? 'storefront.preview_band_live' : 'storefront.preview_band') }}</p>
@endif
@include('theme::partials.consent-bar')
    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
    <main class="sf-legal" id="noi-dung" tabindex="-1">
        <div class="sf-legal__cols">
            <article class="sf-legal__main">
                @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? []])
                <h1 class="sf-legal__h1">{{ $title }}</h1>
@if ($sfBand !== null)
                <p class="sf-legal__band sf-legal__band--{{ $sfDoc['state'] }}">@if ($sfDoc['state'] === 'not_yet')@include('theme::partials.sf-icon', ['name' => 'clock', 'size' => 20, 'stroke' => 2])@else<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3l9.5 17h-19zM12 10v4M12 17v.5"/></svg>@endif<span>{{ $sfBand }}</span></p>
@endif
@if ($sfHasText || $sfDoc['state'] !== 'partial')
                <p class="sf-legal__band sf-legal__band--not_yet">@include('theme::partials.sf-icon', ['name' => 'info', 'size' => 20, 'stroke' => 2])<span>{{ __($sfHasText ? 'storefront.legal_documents.banner.no_file_body' : 'storefront.legal_documents.banner.no_file') }}</span></p>
@endif
@if ($sfHasText)
                <div class="sf-legal__text sf-prose sf-prose--article">{!! $sections !!}</div>
@endif
            </article>
            <aside class="sf-legal__side">
                <dl class="sf-legal__facts">
@foreach ($sfFacts as $sfKey => $sfFact)
                    <div class="sf-legal__fact{{ $sfKey === 'kind' ? ' sf-legal__fact--kind' : '' }}"><dt>{{ __('storefront.legal_documents.'.$sfKey) }}</dt><dd{!! $sfKey === 'number' ? ' class="sf-legal__no"' : '' !!}>{{ $sfFact }}</dd></div>
@endforeach
                    <div class="sf-legal__fact"><dt>{{ __('storefront.legal_documents.state_label') }}</dt><dd><span class="sf-legal__state sf-legal__state--{{ $sfDoc['state'] }}">{{ $sfDoc['stateLabel'] }}</span></dd></div>
                </dl>
@if ($sfDoc['same'] !== [])
                <section class="sf-legal__same" aria-labelledby="sf-legal-same">
                    <h2 class="sf-legal__same-h" id="sf-legal-same">{{ __('storefront.legal_documents.same_kind') }}</h2>
@foreach ($sfDoc['same'] as $sfRow)
                    <div class="sf-legal__card">@include('theme::partials.legal-card', ['row' => $sfRow, 'full' => false])</div>
@endforeach
                </section>
@endif
@if (trim((string) (($slotHtml ?? [])['post_aside'] ?? '')) !== '')
                {!! $slotHtml['post_aside'] !!}
@endif
            </aside>
        </div>
    </main>
@if (trim((string) (($slotHtml ?? [])['after_post'] ?? '')) !== '')
    <div class="slot-band">{!! $slotHtml['after_post'] !!}</div>
@endif
@include('theme::partials.embed-code', ['embedSlot' => 'body_end'])
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@include('theme::partials.embed-code', ['embedSlot' => 'foot'])
</body>
</html>
