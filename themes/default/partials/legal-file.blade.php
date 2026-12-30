{{--
    A document's main file ($file, LegalDocumentFileViews): its name, the buttons that open and save it, then the
    PDF in a frame or the picture as it is. $below: the page has text above it, so the picture is not of the
    first screen. A document of the library also says when it last changed ($updated, $updatedAt).
--}}
                <div class="sf-legal__file">
                    <div class="sf-legal__file-bar">
                        <span class="sf-legal__file-ic{{ $file['pdf'] ? '' : ' sf-legal__file-ic--img' }}">@include('theme::partials.sf-icon', ['name' => $file['pdf'] ? 'document' : 'image', 'size' => 18, 'stroke' => 2])</span>
@if (isset($updated))
                        <span class="sf-legal__file-n"><b>{{ $file['name'] }}</b><span class="sf-lib__dot"> · </span><small>{{ $file['about'] }}@if ($updated !== '') · {!! __('storefront.library.updated', ['date' => '<time datetime="'.e($updatedAt).'">'.e($updated).'</time>']) !!}@endif</small></span>
@else
                        <span class="sf-legal__file-n">{{ $file['name'] }} · {{ $file['size'] }}</span>
@endif
                        <a class="sf-legal__get sf-legal__get--view"@if ($file['url'] !== null) href="{{ $file['url'] }}" target="_blank" rel="noopener nofollow"@endif><svg class="sf-legal__wide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg><span class="sf-legal__narrow">@include('theme::partials.sf-icon', ['name' => $file['pdf'] ? 'document' : 'image', 'size' => 18, 'stroke' => 2])</span><span class="sf-legal__wide">{{ __('storefront.legal_documents.file.fullscreen') }}</span> <span class="sf-legal__narrow">{{ __('storefront.legal_documents.file.view', ['type' => $file['type'], 'size' => $file['size']]) }}</span>@if ($file['url'] !== null)<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a>
                        <a class="sf-legal__get sf-legal__get--save"@if ($file['download'] !== null) href="{{ $file['download'] }}" rel="nofollow"@endif>@include('theme::partials.sf-icon', ['name' => 'download', 'size' => 18, 'stroke' => 2]){{ __('storefront.legal_documents.file.download') }}</a>
                    </div>
@if ($file['frame'] !== null)
                    <iframe class="sf-legal__frame" src="{{ $file['frame'] }}" title="{{ __('storefront.legal_documents.file.frame', ['name' => $file['name']]) }}" loading="lazy" height="420"></iframe>
@elseif ($file['image'] !== null)
                    <img class="sf-legal__scan" src="{{ $file['image']['src'] }}"@if ($file['image']['srcset'] !== null) srcset="{{ $file['image']['srcset'] }}" sizes="(min-width:1366px) 894px, (min-width:1024px) calc(100vw - 30rem), 100vw"@endif width="{{ $file['image']['width'] }}" height="{{ $file['image']['height'] }}" alt="{{ $file['image']['alt'] }}"@if ($below) loading="lazy"@endif decoding="async">
@endif
                </div>
