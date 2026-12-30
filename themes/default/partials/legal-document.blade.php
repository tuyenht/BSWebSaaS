{{--
    The body of one official document's page, inside the post layout's: the breadcrumb, the heading (its kind,
    number and summary), a band when it is not yet in force, no longer or only partly so, a band when it
    has no file, the post's own content, its main file (a PDF in a frame, a picture as it is) and its annexes,
    and beside it (on a phone between the content and the files) its facts and the newest documents
    of the same kind. $legalDocument comes from LegalDocumentPost; every text is Blade-escaped, the content is
    the blocks' own HTML.
--}}
@php
    $sfDoc = $legalDocument;
    $sfFile = $sfDoc['file'] ?? null;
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
    // the two days, as machines read them
    $sfDays = ['issued' => $sfDoc['issuedAt'], 'effective' => $sfDoc['fromAt']];
@endphp
    <main id="noi-dung" tabindex="-1">
        <div class="sf-legal"><div class="sf-legal__cols">
            <article class="sf-legal__main">
                @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? []])
                <h1 class="sf-legal__h1">{{ $title }}</h1>
@if ($sfBand !== null)
                <p class="sf-legal__band sf-legal__band--{{ $sfDoc['state'] }}">@if ($sfDoc['state'] === 'not_yet')@include('theme::partials.sf-icon', ['name' => 'clock', 'size' => 20, 'stroke' => 2])@else<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3l9.5 17h-19zM12 10v4M12 17v.5"/></svg>@endif<span>{{ $sfBand }}</span></p>
@endif
@if ($sfFile === null && ($sfHasText || $sfDoc['state'] !== 'partial'))
                <p class="sf-legal__band sf-legal__band--not_yet">@include('theme::partials.sf-icon', ['name' => 'info', 'size' => 20, 'stroke' => 2])<span>{{ __($sfHasText ? 'storefront.legal_documents.banner.no_file_body' : 'storefront.legal_documents.banner.no_file') }}</span></p>
@endif
@if ($sfHasText)
                <div class="sf-legal__text sf-prose sf-prose--article">{!! $sections !!}</div>
@endif
@if ($sfFile !== null)
                <div class="sf-legal__file">
                    <div class="sf-legal__file-bar">
                        <span class="sf-legal__file-ic{{ $sfFile['pdf'] ? '' : ' sf-legal__file-ic--img' }}">@include('theme::partials.sf-icon', ['name' => $sfFile['pdf'] ? 'document' : 'image', 'size' => 18, 'stroke' => 2])</span>
                        <span class="sf-legal__file-n">{{ $sfFile['name'] }} · {{ $sfFile['size'] }}</span>
                        <a class="sf-legal__get sf-legal__get--view"@if ($sfFile['url'] !== null) href="{{ $sfFile['url'] }}" target="_blank" rel="noopener nofollow"@endif><svg class="sf-legal__wide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg><span class="sf-legal__narrow">@include('theme::partials.sf-icon', ['name' => $sfFile['pdf'] ? 'document' : 'image', 'size' => 18, 'stroke' => 2])</span><span class="sf-legal__wide">{{ __('storefront.legal_documents.file.fullscreen') }}</span> <span class="sf-legal__narrow">{{ __('storefront.legal_documents.file.view', ['type' => $sfFile['type'], 'size' => $sfFile['size']]) }}</span>@if ($sfFile['url'] !== null)<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a>
                        <a class="sf-legal__get sf-legal__get--save"@if ($sfFile['download'] !== null) href="{{ $sfFile['download'] }}" rel="nofollow"@endif>@include('theme::partials.sf-icon', ['name' => 'download', 'size' => 18, 'stroke' => 2]){{ __('storefront.legal_documents.file.download') }}</a>
                    </div>
@if ($sfFile['frame'] !== null)
                    <iframe class="sf-legal__frame" src="{{ $sfFile['frame'] }}" title="{{ __('storefront.legal_documents.file.frame', ['name' => $sfFile['name']]) }}" loading="lazy" height="420"></iframe>
@elseif ($sfFile['image'] !== null)
                    <img class="sf-legal__scan" src="{{ $sfFile['image']['src'] }}"@if ($sfFile['image']['srcset'] !== null) srcset="{{ $sfFile['image']['srcset'] }}" sizes="(min-width:1366px) 894px, (min-width:1024px) calc(100vw - 30rem), 100vw"@endif width="{{ $sfFile['image']['width'] }}" height="{{ $sfFile['image']['height'] }}" alt="{{ $sfFile['image']['alt'] }}"@if ($sfHasText) loading="lazy"@endif decoding="async">
@endif
                </div>
@endif
@if (($sfDoc['annexes'] ?? []) !== [])
                <section class="sf-legal__annexes" aria-labelledby="sf-legal-annexes">
                    <h2 class="sf-legal__same-h" id="sf-legal-annexes">{{ __('storefront.legal_documents.file.annexes') }}</h2>
                    <ul class="sf-legal__annex-l">
@foreach ($sfDoc['annexes'] as $sfAnnex)
                        <li class="sf-legal__annex"><span class="sf-legal__annex-ic{{ $sfAnnex['pdf'] ? '' : ' sf-legal__annex-ic--img' }}">@include('theme::partials.sf-icon', ['name' => $sfAnnex['pdf'] ? 'document' : 'image', 'size' => 22, 'stroke' => 2])</span><span class="sf-legal__annex-n"><b>{{ $sfAnnex['name'] }}</b><small>{{ $sfAnnex['about'] }}</small></span><a class="sf-legal__get"@if ($sfAnnex['download'] !== null) href="{{ $sfAnnex['download'] }}" rel="nofollow" aria-label="{{ __('storefront.legal_documents.file.download_named', ['name' => $sfAnnex['name']]) }}"@endif>@include('theme::partials.sf-icon', ['name' => 'download', 'size' => 18, 'stroke' => 2]){{ __('storefront.legal_documents.file.download') }}</a></li>
@endforeach
                    </ul>
                </section>
@endif
            </article>
            <aside class="sf-legal__side">
                <dl class="sf-legal__facts">
@foreach ($sfFacts as $sfKey => $sfFact)
                    <div class="sf-legal__fact{{ $sfKey === 'kind' ? ' sf-legal__fact--kind' : '' }}"><dt>{{ __('storefront.legal_documents.'.$sfKey) }}</dt><dd{!! $sfKey === 'number' ? ' class="sf-legal__no"' : '' !!}>@if (isset($sfDays[$sfKey]))<time datetime="{{ $sfDays[$sfKey] }}">{{ $sfFact }}</time>@else{{ $sfFact }}@endif</dd></div>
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
        </div></div>
@if (trim((string) (($slotHtml ?? [])['after_post'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['after_post'] !!}</div>
@endif
    </main>
