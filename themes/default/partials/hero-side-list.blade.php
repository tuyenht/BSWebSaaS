{{--
    The list beside the home slider (sections.hero_slider): the product categories or a menu, one row each, with
    the level under it in a panel that opens beside the row (mouse or keyboard focus: CSS; touch and Esc:
    sf-hero-side.js) and lists under the row on a phone. On a phone the whole list folds under one button; without
    a script it stays open (@media (scripting: none)). `$side`: HeroSliderComponent::side. `$title`: the strip's own
    words; blank leaves the strip out on a wide screen, and the phone's button then takes the usual words.
    The rows past the block's number go to the list's own page (`all`), or open in place when there is none. A list
    with no row is drawn in the page builder only, with what to do.
--}}
@php
    $sfCats = $side['from'] === 'cats';
    $sfListName = $title !== '' ? $title : __($sfCats ? 'storefront.side_cats' : 'storefront.side_menu');
    $sfOnly = static fn (string $screens): string => \App\Modules\Theme\Chrome\StorefrontChrome::menuItemClass(['device' => $screens]);
    $sfMore = static fn (?string $screens): string => match ($screens) {
        null => '',
        'phone' => ' sf-hc__row--more sf-hc__row--more-mob',
        'desktop' => ' sf-hc__row--more sf-hc__row--more-desk',
        default => ' sf-hc__row--more',
    };
@endphp
<nav class="sf-hc" data-sf-side aria-label="{{ $sfListName }}">
    <button type="button" class="sf-hc__toggle" aria-expanded="false" data-sf-side-toggle>@include('theme::partials.sf-icon', ['name' => 'menu', 'size' => 20])<span class="sf-hc__words">{{ $sfListName }}</span>@include('theme::partials.sf-icon', ['name' => 'chevron', 'size' => 18, 'iconClass' => 'sf-hc__caret'])</button>
@if ($title !== '')
    <p class="sf-hc__title" aria-hidden="true">@include('theme::partials.sf-icon', ['name' => 'menu', 'size' => 20])<span class="sf-hc__words">{{ $title }}</span></p>
@endif
    <ul class="sf-hc__list">
@foreach ($side['rows'] as $sfRow)
@php
    $sfRowHref = $sfRow['url'] === '#' ? null : \App\Modules\Shared\Support\SafeLink::plain($sfRow['url']);
    $sfRowTag = $sfRowHref !== null ? 'a' : 'button';
@endphp
        <li class="sf-hc__row{{ $sfMore($sfRow['extra']) }}{{ $sfOnly($sfRow['device']) }}"@if ($sfRow['children'] !== []) data-sf-side-row @endif>
            <{{ $sfRowTag }} class="sf-hc__link"@if ($sfRowHref === null) type="button"@elseif ($sfRow['blank']) href="{{ $sfRowHref }}" target="_blank" rel="noopener"@else href="{{ $sfRowHref }}"@endif>
@if ($side['pictures'])
                <span class="sf-hc__pic">@if ($sfRow['image'] !== null)@include('theme::partials.sf-img', ['src' => $sfRow['image'], 'w' => 60, 'h' => 60, 'class' => 'sf-hc__img'])@else @include('theme::partials.sf-icon', ['name' => 'box', 'size' => 18]) @endif</span>
@endif
                <span class="sf-hc__words">{{ $sfRow['label'] }}</span>@if ($sfRowHref !== null && $sfRow['blank'])<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif
@if ($sfRow['children'] !== [])
                @include('theme::partials.sf-icon', ['name' => 'chevron', 'size' => 16, 'iconClass' => 'sf-hc__arrow'.$sfOnly($sfRow['panel'])])
@endif
            </{{ $sfRowTag }}>
@if ($sfRow['children'] !== [])
            <div class="sf-hc__sub{{ $sfOnly($sfRow['panel']) }}">
@if ($sfRowHref !== null)
                <a class="sf-hc__name" href="{{ $sfRowHref }}"@if ($sfRow['blank']) target="_blank" rel="noopener"@endif>{{ $sfRow['label'] }}</a>
@else
                <p class="sf-hc__name">{{ $sfRow['label'] }}</p>
@endif
                <ul class="sf-hc__subs">
@foreach ($sfRow['children'] as $sfChild)
@php($sfChildHref = \App\Modules\Shared\Support\SafeLink::plain($sfChild['url']))
@if ($sfChildHref !== null)
                    <li @if ($sfChild['device'] !== 'all') class="{{ trim($sfOnly($sfChild['device'])) }}"@endif><a class="sf-hc__sublink" href="{{ $sfChildHref }}"@if ($sfChild['blank']) target="_blank" rel="noopener"@endif>{{ $sfChild['label'] }}@if ($sfChild['blank'])<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a></li>
@endif
@endforeach
                </ul>
            </div>
@endif
        </li>
@endforeach
@if ($side['more'] !== null)
        <li class="sf-hc__row sf-hc__row--all{{ $sfOnly($side['more']) }}">
@if ($side['all'] !== null)
            <a class="sf-hc__link" href="{{ $side['all'] }}"><span class="sf-hc__words">{{ __('storefront.side_all_cats', ['n' => $side['total']]) }}</span></a>
@else
            <button type="button" class="sf-hc__link" data-sf-side-all><span class="sf-hc__words">{{ $side['total'] === null ? __('storefront.side_all_some') : __('storefront.side_all_rows', ['n' => $side['total']]) }}</span></button>
@endif
        </li>
@endif
@if ($side['rows'] === [])
        <li class="sf-hc__empty">{{ __($sfCats ? 'storefront.side_empty_cats' : 'storefront.side_empty') }}</li>
@endif
    </ul>
</nav>
