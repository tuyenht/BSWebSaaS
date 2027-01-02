{{--
    A project post (the detail layout a category picks as "project"). The dark band holds the
    breadcrumb, the page's single h1 and the excerpt on the left and the cover photo on the right
    (the page's main image: eager, high priority, srcset); the body is the shared prose column; up to
    three other projects of the same category follow as project cards, with a link to the whole list.
    The blocks of the `post_aside` slot make a side column beside the body (none: one column), those
    of `after_post` close the page.
    A post whose body opens with a title band gets its h1 and breadcrumb from that band instead.
    The post's own look («Mẫu hiển thị», $layoutVariant): `hero` puts the cover photo at the full page
    width above the band (the band then holds the text alone), `wide` draws no side column.
    Everything comes server-built from the controller; no id reaches the markup.
--}}
@php
    $sfPost = is_array($post ?? null) ? $post : [];
    $sfCover = is_array($sfPost['cover'] ?? null) ? $sfPost['cover'] : null;
    $sfOwnBand = ($leadBlock ?? null) !== 'page_header';
    // A body section that already prints a high-priority image keeps the page at one.
    $sfCoverPriority = ($bodyHighImage ?? false) ? 'eager' : 'high';
    $sfRelated = $related ?? [];
    // The project board shows the consult box alone in its side column: no table of contents.
    $sfToc = [];
    $sfHero = ($layoutVariant ?? null) === 'hero' && $sfCover !== null;
    $sfAside = ($layoutVariant ?? null) === 'wide' ? '' : trim((string) (($slotHtml ?? [])['post_aside'] ?? ''));
    $sfCols = $sfAside !== '' || $sfToc !== [];
    $sfAfter = trim((string) (($slotHtml ?? [])['after_post'] ?? ''));
    $sfAllUrl = isset($category) ? \App\Modules\Shared\Support\SafeLink::href($category['url'] ?? null) : null;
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
    <a class="sf-skip" href="#noi-dung"@if (! empty($preview)) target="_self"@endif>{{ __('storefront.skip_to_content') }}</a>
@include('theme::partials.consent-bar')
@if (! empty($preview))
    <p class="sf-preview" role="note">{{ __(! empty($previewLive) ? 'storefront.preview_band_live' : 'storefront.preview_band') }}</p>
@endif
    @include('theme::partials.header', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
    <main class="post-page post-page--project" id="noi-dung" tabindex="-1">
        <article class="post post--project">
@if ($sfOwnBand && $sfHero)
            <figure class="post-cover post-cover--hero">
                <div class="post-cover__frame">
                @include('theme::partials.sf-img', ['src' => $sfCover['src'], 'srcset' => $sfCover['srcset'], 'sizes' => '100vw', 'alt' => $sfCover['alt'], 'w' => $sfCover['width'], 'h' => $sfCover['height'], 'priority' => $sfCoverPriority, 'class' => 'post-cover__img'])
                </div>
@if ($sfCover['caption'] !== '')
                <figcaption class="post-cover__caption">{{ $sfCover['caption'] }}</figcaption>
@endif
            </figure>
@endif
@if ($sfOwnBand)
            <header class="post-band{{ $sfHero ? '' : ' post-band--split' }}">
                <div class="post-band__inner">
                    <div class="post-band__text">
                        @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? [], 'tone' => 'dark', 'class' => 'post-band__crumbs'])
                        <h1 class="post-band__title">{{ $title }}</h1>
@if (($sfPost['excerpt'] ?? '') !== '')
                        <p class="post-band__excerpt">{{ $sfPost['excerpt'] }}</p>
@endif
                    </div>
@if ($sfCover !== null && ! $sfHero)
                    <div class="post-band__media">
                        @include('theme::partials.sf-img', ['src' => $sfCover['src'], 'srcset' => $sfCover['srcset'], 'sizes' => '(min-width:80rem) 31rem, (min-width:1024px) 40vw, calc(100vw - 2rem)', 'alt' => $sfCover['alt'], 'w' => $sfCover['width'], 'h' => $sfCover['height'], 'priority' => $sfCoverPriority, 'class' => 'post-band__img'])
                    </div>
@endif
                </div>
            </header>
@endif
            {{-- $sections is pre-rendered, per-block Blade-escaped HTML (BlockRenderer). --}}
@if ($sfCols)
            <div class="post-columns sf-container">
                <div class="post-columns__main">
@endif
            <div class="post__body sf-prose sf-prose--article">{!! $sections !!}</div>
@if ($sfCols)
                </div>
                @include('theme::partials.post-aside', ['toc' => $sfToc, 'html' => $sfAside])
            </div>
@endif
        </article>
@if ($sfRelated !== [])
        <section class="post-related post-related--project" aria-labelledby="du-an-khac">
            <div class="sf-container">
                <div class="post-related__head">
                    <div>
                        <span class="post-related__rule" aria-hidden="true"></span>
                        <h2 class="post-related__title" id="du-an-khac">{{ __('storefront.other_projects') }}</h2>
                    </div>
@if ($sfAllUrl !== null)
                    <a class="post-related__all" href="{{ $sfAllUrl }}">{{ __('storefront.view_all') }} <span aria-hidden="true">→</span></a>
@endif
                </div>
                <ul class="sf-grid sf-grid--3m">
@foreach ($sfRelated as $card)
                    <li>@include('theme::partials.sf-card', ['card' => $card, 'kind' => 'project', 'level' => 'h3'])</li>
@endforeach
                </ul>
            </div>
        </section>
@endif
@if ($sfAfter !== '')
        <div class="slot-band">{!! $sfAfter !!}</div>
@endif
    </main>
@include('theme::partials.embed-code', ['embedSlot' => 'body_end'])
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@include('theme::partials.embed-code', ['embedSlot' => 'foot'])
</body>
</html>
