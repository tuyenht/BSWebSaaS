{{--
    One partner of the partners block: its logo, or its name when it has none. A library logo carries its
    stored width/height and its ratio (--logo-r), so the stylesheet gives every logo about the same area;
    a logo from elsewhere (no stored size) keeps the 160×80 box and the default ratio.
--}}
@php
    $name = \App\Modules\Theme\Components\SectionProps::text($item, 'name');
    $src = is_string($item['image_url'] ?? null) && $item['image_url'] !== '' ? $item['image_url'] : null;
    $size = $src !== null ? ($dims[$src] ?? null) : null;
    $thumb = $src !== null ? ($thumbs[$src] ?? null) : null;
    // counted without the unseen marks the page builder's preview puts after a text
    $long = mb_strlen((string) preg_replace('/[\x{2063}\x{FE00}-\x{FE0F}]/u', '', $name)) > 24;
    $size = is_array($size) && ($size[0] ?? 0) > 0 && ($size[1] ?? 0) > 0 ? $size : null;
@endphp
@if ($src !== null)
<img class="partners__logo" src="{{ $src }}" alt="{{ $name }}" width="{{ $size[0] ?? 160 }}" height="{{ $size[1] ?? 80 }}"@if ($size !== null) style="--logo-r: {{ round($size[0] / $size[1], 3) }}"@endif{!! is_string($thumb) && $thumb !== '' ? ' srcset="'.e($thumb).'" sizes="210px"' : '' !!} loading="lazy" decoding="async" fetchpriority="low">
@else
<span class="partners__name{{ $long ? ' partners__name--long' : '' }}">{{ $name }}</span>
@endif
