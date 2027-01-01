{{--
    Hero slider (WAI-ARIA APG carousel). It shows the first five slides that hold something (a
    photo or a heading) and skips an empty one; none renders nothing, and one renders a still band
    with no controls (and the page loads no slider script). Slide headings are h2: the page's h1 stays the layout's.
    Every slide sits in the same grid cell, so the box is as tall as the tallest slide from the
    first paint and switching never moves the page. Slide 1's photo is the LCP image (eager, high
    priority); the photos of the others sit in a `hidden` wrapper, which no browser fetches, and
    the script reveals each one shortly before it is shown. The controls are rendered `hidden` and
    only the script shows them, so a page without JS never shows dead buttons. There is no pause
    button: the rotation pauses while a mouse is over the band or focus is inside it (see sf-slider.js).
    `autoplay` is in seconds (0 = off, else 5–15); `overlay` darkens the photo 55–80% (default 60):
    white text over a white photo still reads 4.76:1 at 55%. Each slide has its own two buttons (a
    blank label = none); the band has none (SlideButtons). A slide with no photo (`sf-slide--plain`)
    takes the colour set the block chose; a photo slide looks the same in every set.
    In the page builder's preview (BuilderPreview) nothing rotates, so the slide being edited stays,
    and each slide names its place in the block's list (data-pb-slide), for the builder's own arrows,
    dots and «Ảnh n/N» (sf-builder-bridge.js). There each empty slide up to the fifth
    that holds something is drawn too (blank), so a slide just added can be shown and each card in
    «Nội dung» finds its slide; «Ảnh n/N» counts the slides drawn, every slide of the list until
    five hold something. A list with nothing in any slide still draws nothing.
    A block that asks for a list of links (`$side`, HeroSliderComponent) or holds advertising photos puts them
    beside the slides in one row of equal height (.sf-hs, sf-hero-side.css); any other block draws the band alone.
--}}
@php
    $sfSlides = [];
    $sfShown = 0;
    $sfBuilder = \App\Modules\Shared\Support\BuilderPreview::on();
    foreach ((array) ($props['slides'] ?? []) as $sfAt => $sfSlide) {
        $sfSlide = (array) $sfSlide;
        $sfRaw = is_string($sfSlide['image_url'] ?? null) ? $sfSlide['image_url'] : null;
        $sfImage = \App\Modules\Shared\Support\SafeLink::href($sfRaw);
        $sfHeading = \App\Modules\Theme\Components\SectionProps::text($sfSlide, 'heading');
        // the visitor's slides are the first five that hold something; the builder draws those same five
        // and any empty slide among them, so a card chosen in «Nội dung» is never one the page leaves out
        $sfFilled = $sfImage !== null || $sfHeading !== '';
        if (! $sfFilled && ! $sfBuilder) {
            continue;
        }
        $sfSlides[] = [
            'image' => $sfImage,
            'srcset' => $sfImage !== null && $sfRaw !== null ? (($srcsets ?? [])[$sfRaw] ?? null) : null,
            'heading' => $sfHeading,
            'subheading' => \App\Modules\Theme\Components\SectionProps::text($sfSlide, 'subheading'),
            'buttons' => \App\Modules\Theme\Components\SlideButtons::forSlide($sfSlide),
            'at' => $sfAt,
            'props' => $sfSlide,
        ];
        if ($sfFilled && ++$sfShown === 5) {
            break;
        }
    }
    if ($sfShown === 0) {
        $sfSlides = [];
    }
    $sfCount = count($sfSlides);
    $sfAutoplay = \App\Modules\Theme\Components\SectionProps::clampInt($props, 'autoplay', 0, 15, 0);
    $sfInterval = $sfCount > 1 && $sfAutoplay > 0 && ! $sfBuilder ? max(5, $sfAutoplay) * 1000 : 0;
    $sfOverlay = \App\Modules\Theme\Components\SectionProps::clampInt($props, 'overlay', 55, 80, 60);
    $sfSide = $side ?? null;
    $sfAds = [];
    foreach (array_slice((array) ($props['ads'] ?? []), 0, \App\Modules\Theme\Components\SectionProps::SLIDER_ADS_MAX) as $sfAd) {
        $sfAd = (array) $sfAd;
        $sfAdRaw = is_string($sfAd['image_url'] ?? null) ? $sfAd['image_url'] : null;
        $sfAdImage = \App\Modules\Shared\Support\SafeLink::href($sfAdRaw);
        // a photo not chosen yet keeps its place in the builder only
        if ($sfAdImage !== null || $sfBuilder) {
            $sfAds[] = ['image' => $sfAdImage, 'raw' => (string) $sfAdRaw, 'alt' => \App\Modules\Theme\Components\SectionProps::text($sfAd, 'alt'), 'link' => \App\Modules\Theme\Components\ButtonLink::of($sfAd, 'url')];
        }
    }
    $sfBeside = $sfSide !== null || $sfAds !== [];
    // the slides' own width on each screen (sf-hero-side.css), so the browser picks a photo of that size
    $sfWide = ($props['width'] ?? null) === 'full'; // no widest size: the row goes on with the screen
    $sfSizes = match (true) {
        $sfSide !== null && $sfAds !== [] => ($sfWide ? '' : '(min-width: 1280px) 768px, ').'(min-width: 1024px) calc(100vw - 512px), (min-width: 768px) calc(100vw - 276px), 100vw',
        $sfSide !== null => ($sfWide ? '' : '(min-width: 1280px) 964px, ').'(min-width: 1024px) calc(100vw - 316px), (min-width: 768px) calc(100vw - 276px), 100vw',
        $sfAds !== [] => ($sfWide ? '' : '(min-width: 1280px) 1004px, ').'(min-width: 1024px) calc(100vw - 276px), 100vw',
        default => '100vw',
    };
@endphp
@if ($sfCount > 0)
@if ($sfBeside)
<div class="sf-hs sf-container{{ $sfSide !== null ? ' sf-hs--cats' : '' }}{{ $sfAds !== [] ? ' sf-hs--ads' : '' }}{{ \App\Modules\Theme\Components\SectionProps::choice($props, 'cat_side', \App\Modules\Theme\Components\SectionProps::SLIDER_LIST_SIDES) === 'right' ? ' sf-hs--right' : '' }}">
@if ($sfSide !== null)
@include('theme::partials.hero-side-list', ['side' => $sfSide, 'title' => \App\Modules\Theme\Components\SectionProps::text($props, 'cat_title')])
@endif
@endif
<section class="sf-slider"@if ($sfCount > 1) data-sf-slider data-interval="{{ $sfInterval }}"@endif aria-roledescription="carousel" aria-label="{{ __('storefront.slider') }}">
@if ($sfCount > 1)
    <div class="sf-slider__controls" hidden>
        <button type="button" class="sf-slider__btn sf-slider__prev" data-sf-prev aria-label="{{ __('storefront.slide_prev') }}">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 19l-7-7 7-7"/></svg>
        </button>
        <button type="button" class="sf-slider__btn sf-slider__next" data-sf-next aria-label="{{ __('storefront.slide_next') }}">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 5l7 7-7 7"/></svg>
        </button>
        <div class="sf-slider__dots">
@foreach ($sfSlides as $sfIndex => $sfSlide)
            <button type="button" class="sf-slider__dot" data-sf-dot="{{ $sfIndex }}" aria-label="{{ __('storefront.slide_go', ['n' => $sfIndex + 1]) }}"@if ($sfIndex === 0) aria-current="true"@endif><span class="sf-slider__dot-mark"></span></button>
@endforeach
        </div>
    </div>
@endif
    <div class="sf-slider__viewport" aria-live="off">
@foreach ($sfSlides as $sfIndex => $sfSlide)
        @php
            $sfCta1 = $sfSlide['buttons']['cta']['link'];
            $sfCta2 = $sfSlide['buttons']['cta2']['link'];
            $sfCta1Label = $sfSlide['buttons']['cta']['label'];
            $sfCta2Label = $sfSlide['buttons']['cta2']['label'];
        @endphp
        <div class="sf-slide{{ $sfSlide['image'] === null ? ' sf-slide--plain' : '' }}{{ $sfIndex === 0 ? ' is-active' : '' }}"@if ($sfBuilder) data-pb-slide="{{ (int) $sfSlide['at'] }}"@endif role="group" aria-roledescription="slide" aria-label="{{ __('storefront.slide_of', ['n' => $sfIndex + 1, 'total' => $sfCount]) }}">
@if ($sfSlide['image'] !== null)
            <div class="sf-slide__media"@if ($sfIndex > 0) hidden @endif>
                @include('theme::partials.sf-img', ['src' => $sfSlide['image'], 'srcset' => $sfSlide['srcset'], 'sizes' => $sfSizes, 'w' => 1600, 'h' => 900, 'priority' => $sfIndex === 0 && ! empty($props['_high']) ? 'high' : 'lazy', 'class' => 'sf-slide__img'])
            </div>
            <div class="sf-slide__overlay" style="opacity:{{ $sfOverlay / 100 }}"></div>
@endif
            <div class="sf-slide__content">
@if ($sfSlide['heading'] !== '')
                <h2 class="sf-slide__title">{{ $sfSlide['heading'] }}</h2>
@endif
@if ($sfSlide['subheading'] !== '')
                <p class="sf-slide__text">{{ $sfSlide['subheading'] }}</p>
@endif
@if (($sfCta1 !== null && $sfCta1Label !== '') || ($sfCta2 !== null && $sfCta2Label !== ''))
                <div class="sf-slide__ctas">
@if ($sfCta1 !== null && $sfCta1Label !== '')
                    <a class="sf-slide__cta" href="{{ $sfCta1['href'] }}"@if ($sfCta1['blank']) target="_blank" rel="noopener"@elseif ($sfCta1['download']) download=""@endif>@include('theme::partials.sf-button-words', ['of' => $sfSlide['props'], 'button' => 'cta', 'words' => $sfCta1Label])@if ($sfCta1['blank'])<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a>
@endif
@if ($sfCta2 !== null && $sfCta2Label !== '')
                    <a class="sf-slide__cta sf-slide__cta--accent" href="{{ $sfCta2['href'] }}"@if ($sfCta2['blank']) target="_blank" rel="noopener"@elseif ($sfCta2['download']) download=""@endif>@include('theme::partials.sf-button-words', ['of' => $sfSlide['props'], 'button' => 'cta2', 'words' => $sfCta2Label])@if ($sfCta2['blank'])<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a>
@endif
                </div>
@endif
            </div>
        </div>
@endforeach
    </div>
</section>
@if ($sfBeside)
@if ($sfAds !== [])
<div class="sf-ha">
@foreach ($sfAds as $sfAd)
@php
    $sfAdLink = $sfAd['image'] !== null ? $sfAd['link'] : null;
    // a linked photo is never nameless: its own words, else the library's, else its number
    $sfAdAlt = $sfAd['alt'] !== '' || $sfAdLink === null ? $sfAd['alt'] : ((string) (($alts ?? [])[$sfAd['raw']] ?? '') ?: __('storefront.ad_photo', ['n' => $loop->iteration]));
@endphp
@if ($sfAdLink !== null)
    <a class="sf-ha__item" href="{{ $sfAdLink['href'] }}"@if ($sfAdLink['blank']) target="_blank" rel="noopener"@elseif ($sfAdLink['download']) download=""@endif>
@else
    <div class="sf-ha__item">
@endif
@if ($sfAd['image'] !== null)
        @include('theme::partials.sf-img', ['src' => $sfAd['image'], 'srcset' => count($sfAds) > 1 ? (($thumbs ?? [])[$sfAd['raw']] ?? null) : (($srcsets ?? [])[$sfAd['raw']] ?? null), 'sizes' => count($sfAds) > 1 ? '(min-width: 1024px) 220px, 50vw' : '(min-width: 1024px) 432px, 100vw', 'w' => 600, 'h' => 600, 'alt' => $sfAdAlt, 'class' => 'sf-ha__img'])
@if ($sfAdLink !== null && $sfAdLink['blank'])
        <span class="sr-only"> {{ __('storefront.new_tab') }}</span>
@endif
@else
        <span class="sf-ha__empty">{{ __('storefront.ad_choose', ['n' => $loop->iteration]) }}</span>
@endif
    </{{ $sfAdLink !== null ? 'a' : 'div' }}>
@endforeach
</div>
@endif
</div>
@endif
@endif
