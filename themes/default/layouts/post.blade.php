{{--
    A post (news look). The band carries the breadcrumb, the main category's name, the page's single
    h1, the excerpt and the dates (published, and "updated" when the text changed on a later day);
    the cover photo below it is the page's main image (eager, high priority, srcset) with the
    library caption under it. The body is one shared prose column (.sf-prose--article). Previous
    and next are plain links within the main category (older, newer); up to three related posts
    from it follow as news cards. A side column (the table of contents on a wide screen, and the
    blocks of the `post_aside` slot) sits beside the body and the links when either has something;
    with neither, the body keeps its single column. The `after_post` slot's blocks close the page. A post whose body opens with a title band gets its h1 and
    breadcrumb from that band instead, printed full width above the columns. A post's own look («Mẫu hiển thị», $layoutVariant) changes two
    things on any layout that includes this one: `hero` puts the cover photo at the full page width
    above the band (no cover: the same frame, empty, named «no cover photo yet»), `wide` draws no side column (the contents stay as the closed list above the text).
    Everything comes server-built from the controller; no id reaches the markup.
--}}
@php
    $sfPost = is_array($post ?? null) ? $post : [];
    $sfCover = is_array($sfPost['cover'] ?? null) ? $sfPost['cover'] : null;
    $sfOwnBand = ($leadBlock ?? null) !== 'page_header';
    // The job look of the band (layout "job"): the short facts and the badge come from the controller.
    $sfJobBand = (bool) ($sfJob ?? false);
    $sfFacts = $sfJobBand && is_array($sfPost['facts'] ?? null) ? $sfPost['facts'] : [];
    $sfBadge = $sfJobBand ? (string) ($sfPost['badge'] ?? '') : '';
    // A body section that already prints a high-priority image keeps the page at one.
    $sfCoverPriority = ($bodyHighImage ?? false) ? 'eager' : 'high';
    // The capability look (layout "capability" includes this one) has neither the neighbouring-post links, related
    // cards, the share bar nor the author line: the page closes after its own content.
    $sfPlain = (bool) ($sfPlain ?? false);
    $sfPrev = $sfPlain ? null : ($previous ?? null);
    $sfNext = $sfPlain ? null : ($next ?? null);
    $sfRelated = $sfPlain ? [] : ($related ?? []);
    $sfToc = $toc ?? [];
    $sfHero = ($layoutVariant ?? null) === 'hero' && $sfCover !== null;
    // The hero look of a post with no cover keeps the full-width frame, empty: the soft brand tint with a picture glyph.
    $sfHeroEmpty = ($layoutVariant ?? null) === 'hero' && $sfCover === null;
    $sfWide = ($layoutVariant ?? null) === 'wide';
    $sfAside = $sfWide ? '' : trim((string) (($slotHtml ?? [])['post_aside'] ?? ''));
    // The news look: who wrote it and how long it takes (under the title), a share bar beside the text and a reading
    // progress line at the top of the window. The author is the post's own byline in this language (a team or
    // department an editor typed), else the site's business: no staff account's name leaves the admin.
    $sfNews = ! $sfPlain && ! $sfJobBand;
    $sfShareUrl = $sfNews && ! empty($canonical) ? (string) $canonical : '';
    $sfByline = trim((string) ($sfPost['author'] ?? ''));
    $sfAuthor = $sfNews ? ($sfByline !== '' ? $sfByline : trim((string) (($brand ?? [])['name'] ?? ''))) : '';
    $sfMinutes = $sfNews ? \App\Modules\Theme\Components\ReadingTime::minutes((string) $sections) : 0;
    $sfInitials = $sfAuthor !== '' ? \App\Modules\Theme\Components\ReadingTime::initials($sfAuthor) : '';
    $sfRail = $sfShareUrl !== '';
    $sfHasAside = ! $sfWide && ($sfAside !== '' || $sfToc !== []);
    $sfCols = $sfHasAside || $sfRail || ($sfWide && $sfToc !== []);
    $sfAfter = trim((string) (($slotHtml ?? [])['after_post'] ?? ''));
@endphp
<!doctype html>
<html lang="{{ $lang ?? 'vi' }}"{!! ($dir ?? 'ltr') === 'rtl' ? ' dir="rtl"' : '' !!}{!! empty($motionOff) ? '' : ' data-motion="off"' !!}>
<head>
@include('theme::partials.head')
@if (isset($legalDocument) || isset($libraryDocument))
@include('theme::partials.legal-styles')
@endif
@if (isset($libraryDocument))
@include('theme::partials.library-styles')
@endif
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
@if (isset($legalDocument))
{{-- an official document has a page body of its own --}}
@include('theme::partials.legal-document')
@elseif (isset($libraryDocument))
{{-- so has a document of the library --}}
@include('theme::partials.library-document')
@else
@if ($sfRail)
    <div class="post-progress" aria-hidden="true"><span class="post-progress__bar"></span></div>
@endif
    <main class="post-page{{ $sfPlain ? ' post-page--capability' : '' }}" id="noi-dung" tabindex="-1">
        <article class="post">
@if ($sfOwnBand && $sfHero)
            <figure class="post-cover post-cover--hero">
                <div class="post-cover__frame">
                @include('theme::partials.sf-img', ['src' => $sfCover['src'], 'srcset' => $sfCover['srcset'], 'sizes' => '100vw', 'alt' => $sfCover['alt'], 'w' => $sfCover['width'], 'h' => $sfCover['height'], 'priority' => $sfCoverPriority, 'class' => 'post-cover__img'])
                </div>
@if ($sfCover['caption'] !== '')
                <figcaption class="post-cover__caption">{{ $sfCover['caption'] }}</figcaption>
@endif
            </figure>
@elseif ($sfOwnBand && $sfHeroEmpty)
            <div class="post-cover post-cover--hero">
                <div class="post-cover__empty" role="img" aria-label="{{ __('storefront.post_cover_none') }}">@include('theme::partials.sf-icon', ['name' => 'image', 'size' => 32, 'stroke' => 1.5])</div>
            </div>
@endif
@if ($sfOwnBand)
            <header class="post-band{{ $sfJobBand ? ' post-band--job' : '' }}">
                <div class="post-band__inner">
                    @include('theme::partials.sf-breadcrumb', ['crumbs' => $crumbsShown ?? $breadcrumb ?? [], 'tone' => 'dark', 'class' => 'post-band__crumbs'])
@if ($sfJobBand)
                    <p class="post-band__tags">
                        <span class="post-band__open">{{ __('storefront.job_open') }}</span>
@if ($sfBadge !== '')
                        <span class="post-band__badge">{{ $sfBadge }}</span>
@endif
                    </p>
@else
@if (isset($category) && ! (($sfShownLast = collect($crumbsShown ?? $breadcrumb ?? [])->last()) !== null && ($sfShownLast['href'] ?? null) === ($category['url'] ?? '') && empty($sfShownLast['current'])))
                    <p class="post-band__chip">{{ $category['name'] }}</p>
@endif
@endif
                    <h1 class="post-band__title">{{ $title }}</h1>
@if ($sfFacts !== [])
                    <ul class="post-band__facts">
@foreach ($sfFacts as $fact)
                        <li class="post-band__fact{{ $fact['tone'] === 'accent' ? ' post-band__fact--accent' : '' }}">{{ $fact['text'] }}</li>
@endforeach
                    </ul>
@endif
@if (($sfPost['excerpt'] ?? '') !== '')
                    <p class="post-band__excerpt">{{ $sfPost['excerpt'] }}</p>
@endif
@if (($sfPost['date'] ?? '') !== '' || $sfAuthor !== '' || $sfMinutes > 0)
                    <p class="post-band__meta">
@if ($sfAuthor !== '')
                        <span class="post-band__author"><span class="post-band__avatar" aria-hidden="true">{{ $sfInitials }}</span>{{ $sfAuthor }}</span>
@endif
@if (($sfPost['date'] ?? '') !== '')
                        <time datetime="{{ $sfPost['datetime'] }}">{{ $sfPost['date'] }}</time>
@if (($sfPost['updated'] ?? '') !== '')
                        <span>{{ __('storefront.updated') }} <time datetime="{{ $sfPost['updatedDatetime'] }}">{{ $sfPost['updated'] }}</time></span>
@endif
@endif
@if ($sfMinutes > 0)
                        <span class="post-band__reading">{{ __('storefront.reading_minutes', ['count' => $sfMinutes]) }}</span>
@endif
                    </p>
@endif
                </div>
            </header>
@if ($sfCover !== null && ! $sfHero)
            <figure class="post-cover">
                <div class="post-cover__frame">
                @include('theme::partials.sf-img', ['src' => $sfCover['src'], 'srcset' => $sfCover['srcset'], 'sizes' => '(min-width:80rem) 76rem, (min-width:64rem) calc(100vw - 4rem), calc(100vw - 2rem)', 'alt' => $sfCover['alt'], 'w' => $sfCover['width'], 'h' => $sfCover['height'], 'priority' => $sfCoverPriority, 'class' => 'post-cover__img'])
                </div>
@if ($sfCover['caption'] !== '')
                <figcaption class="post-cover__caption">{{ $sfCover['caption'] }}</figcaption>
@endif
            </figure>
@endif
@endif
@if (! $sfOwnBand)
            {{-- The title band that opens the body (split off by PageRenderer): full width above the columns. --}}
            {!! $band ?? '' !!}
@endif
            {{-- $sections is pre-rendered, per-block Blade-escaped HTML (BlockRenderer). Post
                 bodies reuse the block-list Page-JSON (D1), so they render exactly like a page. --}}
@if ($sfCols)
            <div class="post-columns sf-container{{ $sfRail ? ' post-columns--share' : '' }}{{ $sfWide ? ' post-columns--wide' : '' }}">
@if ($sfRail)
                @include('theme::partials.post-share', ['url' => $sfShareUrl, 'rail' => true])
@endif
                <div class="post-columns__main">
@if ($sfToc !== [])
                    <details class="post-toc-phone">
                        <summary class="post-toc-phone__summary">{{ __('storefront.toc_article') }}</summary>
                        <ol class="post-toc-phone__list">
@foreach ($sfToc as $item)
                            <li><a class="post-toc__link" href="#{{ $item['id'] }}">{{ $item['label'] }}</a></li>
@endforeach
                        </ol>
                    </details>
@endif
@endif
            <div class="post__body sf-prose sf-prose--article">{!! $sections !!}</div>
@if (! $sfPlain && ! empty($tags))
            <nav class="post-tags" aria-label="{{ __('storefront.post_tags_nav') }}">
                <p class="post-tags__label">{{ __('storefront.post_tags') }}</p>
                <ul class="post-tags__list">
@foreach ($tags as $tag)
                    <li><a class="post-tags__tag" href="{{ $tag['url'] }}">{{ $tag['name'] }}</a></li>
@endforeach
                </ul>
            </nav>
@endif
@if ($sfRail)
            @include('theme::partials.post-share', ['url' => $sfShareUrl, 'rail' => false])
@endif
@if ($sfPrev !== null || $sfNext !== null)
            <nav class="post-nav" aria-label="{{ __('storefront.post_nav') }}">
@if ($sfPrev !== null)
                <a class="post-nav__link post-nav__link--prev" href="{{ $sfPrev['url'] }}"><span class="post-nav__label">{{ __('storefront.prev_post') }}</span><span class="post-nav__title">{{ $sfPrev['title'] }}</span></a>
@endif
@if ($sfNext !== null)
                <a class="post-nav__link post-nav__link--next" href="{{ $sfNext['url'] }}"><span class="post-nav__label">{{ __('storefront.next_post') }}</span><span class="post-nav__title">{{ $sfNext['title'] }}</span></a>
@endif
            </nav>
@endif
@if ($sfCols)
                </div>
@if ($sfHasAside)
                @include('theme::partials.post-aside', ['toc' => $sfToc, 'html' => $sfAside, 'sticky' => $sfPlain])
@endif
            </div>
@endif
        </article>
@if ($sfRelated !== [])
        <section class="post-related" aria-labelledby="bai-viet-lien-quan">
            <div class="sf-container">
                @include('theme::partials.sf-section-head', ['heading' => __('storefront.related_posts'), 'description' => '', 'headId' => 'bai-viet-lien-quan'])
                <ul class="sf-grid sf-grid--3m">
@foreach ($sfRelated as $card)
                    <li>@include('theme::partials.sf-card', ['card' => ['excerpt' => '', 'label' => ''] + $card, 'kind' => 'news', 'level' => 'h3'])</li>
@endforeach
                </ul>
            </div>
        </section>
@endif
@if ($sfAfter !== '')
        <div class="slot-band">{!! $sfAfter !!}</div>
@endif
    </main>
@endif
@include('theme::partials.embed-code', ['embedSlot' => 'body_end'])
    @include('theme::partials.footer', ['menu' => $menu ?? [], 'brand' => $brand ?? null])
@include('theme::partials.embed-code', ['embedSlot' => 'foot'])
</body>
</html>
