{{--
    Columns: two to four columns side by side (`cols`), one under another on a phone, first column first.
    `items` is one flat list of parts; each names its column (`col`) and its kind. A part set in a column
    past the last one is drawn at the end of the last column, so fewer columns lose nothing and more
    columns put it back. A part with nothing to show draws nothing: blank words, a picture that did not
    resolve, a button without words or a safe link. With no part to draw the block prints nothing.
    In the page builder's frame alone ($sfHold, BlockRenderer) a picture's part with no picture keeps its
    place, marked with the part's number (`data-pb-nopic`), and a block with nothing to draw keeps its columns,
    each with no part at all marked (`data-pb-hole`): sf-builder-bridge.css draws both, sf-builder-add.js lays the buttons on them.
    A picture has its own words (`alt`), none when it only decorates; with a link it is the link's name, so
    the library's words, then a general one, stand in for a blank. `ratio` counts for two columns only.
    Every text is escaped; `text` keeps its line breaks and its
    **bold** (SectionText::marked). `icon` is a key of the icon partial; an unknown key draws nothing.
--}}
@php
    $sfCols = (int) \App\Modules\Theme\Components\SectionProps::choice($props, 'cols', \App\Modules\Theme\Components\SectionProps::COLUMNS_COUNTS);
    $sfColumns = array_fill(1, $sfCols, []);
    // The parts past the last column, kept apart so they follow that column's own.
    $sfPast = [];
    $sfHold = ($sfHold ?? false) === true;
    $sfHeld = [];
    foreach (\App\Modules\Theme\Components\SectionProps::items($props, 'items', \App\Modules\Theme\Components\SectionProps::COLUMNS_MAX_ITEMS) as $sfN => $sfItem) {
        $sfKind = \App\Modules\Theme\Components\SectionProps::choice($sfItem, 'kind', \App\Modules\Theme\Components\SectionProps::COLUMNS_KINDS, 'text');
        $sfText = \App\Modules\Theme\Components\SectionProps::text($sfItem, 'text');
        $sfCol = (int) \App\Modules\Theme\Components\SectionProps::choice($sfItem, 'col', \App\Modules\Theme\Components\SectionProps::COLUMNS_PLACES);
        $sfHeld[min($sfCol, $sfCols)] = true;
        $sfPart = match ($sfKind) {
            'heading' => $sfText === '' ? null : [
                'level' => \App\Modules\Theme\Components\SectionProps::choice($sfItem, 'level', \App\Modules\Theme\Components\SectionProps::COLUMNS_LEVELS, 'h3'),
                'text' => $sfText,
            ],
            'text' => $sfText === '' ? null : ['text' => $sfText],
            'button' => ($sfLink = \App\Modules\Theme\Components\ButtonLink::of($sfItem, 'url')) === null
                || ($sfLabel = \App\Modules\Theme\Components\SectionProps::text($sfItem, 'label')) === '' ? null : [
                    'link' => $sfLink,
                    'label' => $sfLabel,
                    'style' => \App\Modules\Theme\Components\SectionProps::choice($sfItem, 'style', \App\Modules\Theme\Components\SectionProps::COLUMNS_STYLES),
                ],
            'image' => \App\Modules\Shared\Support\SafeLink::href($sfItem['image'] ?? null) === null ? ($sfHold ? ['nopic' => $sfN] : null) : [
                'src' => $sfItem['image'],
                'alt' => \App\Modules\Theme\Components\SectionProps::text($sfItem, 'alt'),
                'link' => \App\Modules\Theme\Components\ButtonLink::of($sfItem, 'url'),
            ],
            'icon_box' => [
                'icon' => \App\Modules\Theme\Components\SectionProps::text($sfItem, 'icon'),
                'title' => \App\Modules\Theme\Components\SectionProps::text($sfItem, 'title'),
                'text' => $sfText,
            ],
            'divider' => [],
            'spacer' => ['size' => \App\Modules\Theme\Components\SectionProps::choice($sfItem, 'size', \App\Modules\Theme\Components\SectionProps::COLUMNS_SIZES, 'm')],
        };
        if ($sfPart === null || ($sfKind === 'icon_box' && $sfPart['title'] === '' && $sfPart['text'] === ''
            && ! in_array($sfPart['icon'], \App\Modules\Theme\Components\BlockIcons::glyphs(\App\Modules\Theme\Components\BlockIcons::FEATURES), true))) {
            continue;
        }
        if ($sfCol > $sfCols) {
            $sfPast[] = ['kind' => $sfKind] + $sfPart;
        } else {
            $sfColumns[$sfCol][] = ['kind' => $sfKind] + $sfPart;
        }
    }
    $sfColumns[$sfCols] = array_merge($sfColumns[$sfCols], $sfPast);
    $sfRatio = $sfCols === 2 ? \App\Modules\Theme\Components\SectionProps::choice($props, 'ratio', \App\Modules\Theme\Components\SectionProps::COLUMNS_RATIOS) : 'equal';
    $sfShares = ['equal' => array_fill(1, $sfCols, intdiv(100, $sfCols)), '1-2' => [1 => 33, 2 => 67], '2-1' => [1 => 67, 2 => 33]][$sfRatio];
    $sfFirstPicture = ! empty($props['_high']);
    $sfBare = array_filter($sfColumns) === [];
@endphp
@if (! $sfBare || $sfHold)
@component('theme::partials.sf-band', ['bg' => \App\Modules\Theme\Components\SectionProps::choice($props, 'bg', \App\Modules\Theme\Components\SectionProps::BG), 'class' => 'sf-cols'])
<div class="sf-cols__grid sf-cols__grid--{{ $sfCols }}{{ $sfRatio === 'equal' ? '' : ' sf-cols__grid--'.$sfRatio }}">
@foreach ($sfColumns as $sfPlace => $sfParts)
<div class="sf-cols__col{{ $sfParts === [] ? ' sf-cols__col--empty' : '' }}"@if ($sfBare && ! isset($sfHeld[$sfPlace])) data-pb-hole=""@endif>
@foreach ($sfParts as $part)
@switch($part['kind'])
@case('heading')
@php
    $sfLevel = $part['level'];
@endphp
<{{ $sfLevel }} class="sf-cols__heading sf-cols__heading--{{ $sfLevel }}">{{ $part['text'] }}</{{ $sfLevel }}>
@break
@case('text')
<p class="sf-cols__text">{{ \App\Modules\Theme\Components\SectionText::marked($part['text']) }}</p>
@break
@case('button')
<div><a class="sf-cols__button sf-cols__button--{{ $part['style'] }}" href="{{ $part['link']['href'] }}"@if ($part['link']['blank']) target="_blank" rel="noopener"@elseif ($part['link']['download']) download=""@endif>{{ $part['label'] }}@if ($part['link']['blank'])<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif</a></div>
@break
@case('image')
@if (isset($part['nopic']))
<div data-pb-nopic="{{ $part['nopic'] }}"></div>
@break
@endif
@php
    $sfAlt = $part['alt'] !== '' || $part['link'] === null ? $part['alt'] : ((string) (($alts ?? [])[$part['src']] ?? '') ?: __('storefront.picture_link'));
@endphp
@if ($part['link'] !== null)
<a class="sf-cols__picture" href="{{ $part['link']['href'] }}"@if ($part['link']['blank']) target="_blank" rel="noopener"@elseif ($part['link']['download']) download=""@endif>
@else
<span class="sf-cols__picture">
@endif
@include('theme::partials.sf-img', ['src' => $part['src'], 'srcset' => ($srcsets ?? [])[$part['src']] ?? null, 'alt' => $sfAlt, 'sizes' => ($sfCols === 4 ? '(min-width: 64rem) 25vw, (min-width: 48rem) 50vw' : '(min-width: 48rem) '.$sfShares[$sfPlace].'vw').', 100vw', 'w' => 800, 'h' => 600, 'priority' => $sfFirstPicture ? 'high' : 'lazy', 'class' => 'sf-cols__image'])
@php($sfFirstPicture = false)
@if ($part['link'] !== null)
@if ($part['link']['blank'])<span class="sr-only"> {{ __('storefront.new_tab') }}</span>@endif
</a>
@else
</span>
@endif
@break
@case('icon_box')
<div class="sf-cols__box">
@if ($part['icon'] !== '')
@include('theme::partials.icon', ['name' => $part['icon'], 'stroke' => 1.5, 'wrap' => 'sf-cols__icon'])
@endif
@if ($part['title'] !== '')
<p class="sf-cols__title">{{ $part['title'] }}</p>
@endif
@if ($part['text'] !== '')
<p class="sf-cols__text">{{ \App\Modules\Theme\Components\SectionText::marked($part['text']) }}</p>
@endif
</div>
@break
@case('divider')
<hr class="sf-cols__divider" aria-hidden="true">
@break
@case('spacer')
<div class="sf-cols__spacer sf-cols__spacer--{{ $part['size'] }}" aria-hidden="true"></div>
@break
@endswitch
@endforeach
</div>
@endforeach
</div>
@endcomponent
@endif
