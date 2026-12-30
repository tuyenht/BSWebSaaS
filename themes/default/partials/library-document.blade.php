{{--
    The body of the page of one document of the library, inside the post layout's: the breadcrumb, its name, its
    short description, its file (a PDF in a frame, a picture as it is), the post's own content, and beside it a few
    of the same group, or one column when nothing stands beside it. $libraryDocument comes from LibraryPost;
    every text is Blade-escaped, the content is the blocks' own HTML.
--}}
@php
    $sfDoc = $libraryDocument;
    $sfSlot = trim((string) (($slotHtml ?? [])['post_aside'] ?? ''));
    $sfAside = $sfDoc['same'] !== [] || $sfSlot !== '';
@endphp
    <main id="noi-dung" tabindex="-1">
        <div class="sf-legal sf-lib"><div class="sf-legal__cols{{ $sfAside ? '' : ' sf-lib__one' }}">
            <article class="sf-legal__main">
                @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? []])
                <h1 class="sf-legal__h1">{{ $title }}</h1>
@if ($sfDoc['lead'] !== '')
                <p class="sf-legal__lead">{{ $sfDoc['lead'] }}</p>
@endif
@if ($sfDoc['file'] !== null)
@include('theme::partials.legal-file', ['file' => $sfDoc['file'], 'below' => false, 'updated' => $sfDoc['updated'], 'updatedAt' => $sfDoc['updatedAt']])
@endif
@if (trim((string) ($sections ?? '')) !== '')
                <div class="sf-legal__text sf-prose sf-prose--article">{!! $sections !!}</div>
@endif
            </article>
@if ($sfAside)
            <aside class="sf-legal__side">
@if ($sfDoc['same'] !== [])
                <section class="sf-legal__same" aria-labelledby="sf-lib-same">
                    <h2 class="sf-legal__same-h" id="sf-lib-same">{{ __('storefront.library.same_group') }}</h2>
                    <ul class="sf-legal__annex-l">
@foreach ($sfDoc['same'] as $sfRow)
                        <li class="sf-legal__annex">@include('theme::partials.library-row', ['row' => $sfRow, 'save' => false])</li>
@endforeach
                    </ul>
                </section>
@endif
@if ($sfSlot !== '')
                {!! $sfSlot !!}
@endif
            </aside>
@endif
        </div></div>
@if (trim((string) (($slotHtml ?? [])['after_post'] ?? '')) !== '')
        <div class="slot-band">{!! $slotHtml['after_post'] !!}</div>
@endif
    </main>
