{{--
    One card, the same in a block and on a list page. `kind`: icon, product, product-overlay,
    project, news or job (the title and a badge, the short facts as chips, the excerpt, a "details" pill). `card` is server-built (title, url = a stored route path, image + srcset,
    icon = a glyph key, excerpt, date + datetime, label); no id ever reaches the markup.
    The title link is the card's one link and is stretched over the whole card; "view details" /
    "read more" are visual text only (aria-hidden). Titles and labels wrap, never clip; only an
    excerpt may be cut at four lines. `level` is h3 inside a block (h4 under a tab's heading) and h2 on a list page.
    `priority` (high / eager / lazy) and `sizes` go to the photo.
    `link` (icon kind only): a block item's own button link (ButtonLink::of: href, blank, download), drawn in
    place of `card.url` — a features card can lead to a phone number, a mail or a file, not only a page.
    `list` (a list page's card): a project gets its category tag on the photo and "view project",
    a product its "details" footer, and news and project cards turn into a compact row on a phone
    (photo left, title right; the excerpt of news, the tag and the footers are hidden there).
    A card without a photo keeps its frame: the soft brand tint with a picture glyph in it.
    `featured` (news only): the wide first card of a news list, with its "featured" mark.
    `showImage` / `showCategory` / `showDate` / `showExcerpt` / `showMore` (a block's cards, ListDisplay::cardParts):
    false leaves that part out, photo frame and all; a project card of a block draws "view project" only with
    `showMore`. A news card without category and excerpt is the short card of the design: its date, the title
    and "read more".
--}}
@php
    $sfKind = in_array($kind ?? 'news', ['icon', 'product', 'product-overlay', 'project', 'news', 'job'], true) ? $kind : 'news';
    $sfLink = $sfKind === 'icon' && is_array($link ?? null) ? $link : null;
    $sfUrl = $sfLink !== null ? $sfLink['href'] : \App\Modules\Shared\Support\SafeLink::href($card['url'] ?? null);
    $sfLevel = in_array($level ?? 'h3', ['h2', 'h4'], true) ? $level : 'h3';
    $sfTitle = (string) ($card['title'] ?? '');
    $sfExcerpt = (string) ($card['excerpt'] ?? '');
    $sfLabel = (string) ($card['label'] ?? '');
    $sfFrame = in_array($sfKind, ['product', 'product-overlay'], true) ? '4x3' : '8x5';
    $sfList = (bool) ($list ?? false);
    $sfFeatured = (bool) ($featured ?? false) && $sfKind === 'news';
    $sfInBlock = $sfKind === 'news' && ! $sfList && ! $sfFeatured;
    $sfNoChip = $sfInBlock && ! ($showCategory ?? true);
    $sfNoExcerpt = ! $sfList && ! ($showExcerpt ?? true);
    $sfNoImage = ! ($showImage ?? true);
    $sfDate = ($showDate ?? true) ? (string) ($card['date'] ?? '') : '';
    $sfMore = $showMore ?? null;
    $sfClass = 'sf-card sf-card--'.$sfKind
        .($sfList ? ' sf-card--list' : '')
        .($sfFeatured ? ' sf-card--featured' : ($sfList && in_array($sfKind, ['news', 'project'], true) ? ' sf-card--row' : ''));
    // No photo: the frame keeps its ratio and turns into the soft brand tint with a picture glyph (decorative; the title says what it is).
    $sfNoPhoto = \App\Modules\Shared\Support\SafeLink::href($card['image'] ?? null) === null;
    $sfFrameClass = 'sf-card__frame sf-card__frame--'.$sfFrame.($sfNoPhoto ? ' sf-card__frame--empty' : '');
    $sfSizes = $sizes ?? '(min-width:1360px) 408px, (min-width:1024px) calc((100vw - 8.5rem)/3), (min-width:768px) calc((100vw - 5rem)/2), calc(100vw - 2rem)';
    // The compact row of a phone (.sf-card--row, under 640px) draws the photo in a 7.5rem frame; a taller row
    // crops it to fit, so it is asked for at 10rem. A wider screen keeps the grid's own sizes.
    if (str_contains($sfClass, 'sf-card--row')) {
        $sfSizes = '(max-width:639.98px) 10rem, '.$sfSizes;
    }
@endphp
<article class="{{ $sfClass }}">
@if ($sfKind === 'icon')
@if (($card['icon'] ?? '') !== '')
    @include('theme::partials.icon', ['name' => $card['icon'], 'stroke' => 1.5, 'wrap' => 'sf-card__icon'])
@endif
    <{{ $sfLevel }} class="sf-card__title">@if ($sfUrl !== null)<a class="sf-card__link" href="{{ $sfUrl }}"@if ($sfLink['blank'] ?? false) target="_blank" rel="noopener"@elseif ($sfLink['download'] ?? false) download=""@endif>{{ $sfTitle }}@if ($sfLink['blank'] ?? false)<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a>@else{{ $sfTitle }}@endif</{{ $sfLevel }}>
@if ($sfExcerpt !== '' && ! $sfNoExcerpt)
    <p class="sf-card__text">{{ $sfExcerpt }}</p>
@endif
@if ($sfUrl !== null && ($sfMore ?? true))
    <span class="sf-card__more" aria-hidden="true">{{ $linkLabel ?? __('storefront.view_detail') }} <span class="sf-card__arrow">→</span></span>
@endif
@elseif ($sfKind === 'job')
    <div class="sf-card__body">
        <div class="sf-card__jobhead">
            <{{ $sfLevel }} class="sf-card__title">@if ($sfUrl !== null)<a class="sf-card__link" href="{{ $sfUrl }}">{{ $sfTitle }}</a>@else{{ $sfTitle }}@endif</{{ $sfLevel }}>
@if (($card['badge'] ?? '') !== '')
            <span class="sf-card__badge">{{ $card['badge'] }}</span>
@endif
        </div>
@if (! empty($card['facts']))
        <ul class="sf-card__facts">
@foreach ($card['facts'] as $sfFact)
            <li class="sf-card__fact{{ ($sfFact['tone'] ?? '') === 'accent' ? ' sf-card__fact--accent' : '' }}">{{ $sfFact['text'] }}</li>
@endforeach
        </ul>
@endif
@if ($sfExcerpt !== '')
        <p class="sf-card__text">{{ $sfExcerpt }}</p>
@endif
@if ($sfUrl !== null)
        <div class="sf-card__jobfoot" aria-hidden="true"><span class="sf-card__pill">{{ __('storefront.job_detail') }}</span></div>
@endif
    </div>
@elseif ($sfKind === 'product-overlay')
    <div class="{{ $sfFrameClass }}">
@if ($sfNoPhoto)
        <span class="sf-card__nophoto" aria-hidden="true">@include('theme::partials.sf-icon', ['name' => 'image', 'size' => 32, 'stroke' => 1.5])</span>
@endif
        @include('theme::partials.sf-img', ['src' => $card['image'] ?? null, 'srcset' => $card['srcset'] ?? null, 'sizes' => $sfSizes, 'w' => 960, 'h' => 720, 'priority' => $priority ?? 'lazy', 'class' => 'sf-card__img'])
        <span class="sf-card__shade" aria-hidden="true"></span>
        <span class="sf-card__hover" aria-hidden="true"><span class="sf-card__eye">@include('theme::partials.icon', ['name' => 'eye', 'stroke' => 2])</span></span>
        <div class="sf-card__caption">
@if ($sfLabel !== '')
            <p class="sf-card__label">{{ $sfLabel }}</p>
@endif
            <{{ $sfLevel }} class="sf-card__title">@if ($sfUrl !== null)<a class="sf-card__link" href="{{ $sfUrl }}">{{ $sfTitle }}</a>@else{{ $sfTitle }}@endif</{{ $sfLevel }}>
@if (! empty($card['offer']))
@include('theme::partials.sf-offer', ['offer' => $card['offer'], 'base' => 'sf-card__'])
@endif
        </div>
    </div>
@else
@if (! $sfNoImage)
    <div class="{{ $sfFrameClass }}">
@if ($sfNoPhoto)
        <span class="sf-card__nophoto" aria-hidden="true">@include('theme::partials.sf-icon', ['name' => 'image', 'size' => 32, 'stroke' => 1.5])</span>
@endif
        @include('theme::partials.sf-img', ['src' => $card['image'] ?? null, 'srcset' => $card['srcset'] ?? null, 'sizes' => $sfSizes, 'w' => 960, 'h' => $sfFrame === '4x3' ? 720 : 600, 'priority' => $priority ?? 'lazy', 'class' => 'sf-card__img'])
@if ($sfKind === 'project')
        <span class="sf-card__shade" aria-hidden="true"></span>
@if ($sfList && $sfLabel !== '')
        <span class="sf-card__tag sf-card__row-hide">{{ $sfLabel }}</span>
@endif
@endif
    </div>
@endif
    <div class="sf-card__body">
@if ($sfKind === 'news' && (($sfLabel !== '' && ! $sfNoChip) || $sfDate !== ''))
        <div class="sf-card__meta{{ $sfNoChip ? ' sf-card__meta--plain' : '' }}">
@if ($sfLabel !== '' && ! $sfNoChip)
            <span class="sf-card__chip">{{ $sfLabel }}</span>
@endif
@if ($sfDate !== '')
            <time class="sf-card__date" datetime="{{ $card['datetime'] ?? '' }}">{{ $card['date'] }}</time>
@endif
@if ($sfFeatured)
            <span class="sf-card__flag">{{ __('storefront.featured') }}</span>
@endif
        </div>
@elseif ($sfKind === 'product' && $sfLabel !== '')
        <p class="sf-card__label">{{ $sfLabel }}</p>
@endif
        <{{ $sfLevel }} class="sf-card__title">@if ($sfUrl !== null)<a class="sf-card__link" href="{{ $sfUrl }}">{{ $sfTitle }}</a>@else{{ $sfTitle }}@endif</{{ $sfLevel }}>
@if ($sfKind === 'product' && ! empty($card['offer']))
@include('theme::partials.sf-offer', ['offer' => $card['offer'], 'base' => 'sf-card__'])
@endif
@if ($sfKind !== 'product' && $sfExcerpt !== '' && ! $sfNoExcerpt)
        <p class="sf-card__text{{ $sfList && $sfKind === 'news' ? ' sf-card__row-hide' : '' }}">{{ $sfExcerpt }}</p>
@endif
@if ($sfKind === 'news' && $sfUrl !== null && ($sfMore ?? true))
        <span class="sf-card__more{{ $sfList ? ' sf-card__row-hide' : '' }}" aria-hidden="true">{{ __($sfFeatured ? 'storefront.read_article' : 'storefront.read_more') }} <span class="sf-card__arrow">→</span></span>
@elseif (($sfList || $sfMore === true) && $sfKind === 'project' && $sfUrl !== null)
        <span class="sf-card__more sf-card__row-hide" aria-hidden="true">{{ __('storefront.view_project') }} <span class="sf-card__arrow">→</span></span>
@elseif ($sfList && $sfKind === 'product' && $sfUrl !== null)
        <span class="sf-card__foot" aria-hidden="true"><span class="sf-card__more">{{ __('storefront.product_details') }} <span class="sf-card__arrow">→</span></span></span>
@endif
    </div>
@endif
</article>
