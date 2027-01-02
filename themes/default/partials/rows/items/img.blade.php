{{--
    Pictures in a row ($rwPictures: RowsData), at most 64px high. Their words ($rwText) describe one
    picture, or the strip as a whole; $rwTo: where a single picture leads; $rwLazy: false in a header.
--}}
@php($rwOne = count($rwPictures) === 1)
@if ($rwTo !== null)
<a class="sf-rw__pic-link" href="{{ $rwTo['href'] }}"@if ($rwTo['blank']) target="_blank"@endif @if ($rwTo['blank'] || $rwTo['external']) rel="noopener"@endif{{ $rwTo['download'] ? ' download' : '' }}>
@endif
<span class="sf-rw__pics sf-rw__pics--{{ $rwSize }}"@if (! $rwOne && $rwText !== null) role="img" aria-label="{{ $rwText }}"@endif>
    @foreach ($rwPictures as $rwPicture)
    <img src="{{ $rwPicture['src'] }}"@if ($rwPicture['srcset'] !== null) srcset="{{ $rwPicture['srcset'] }}"@endif alt="{{ $rwOne ? $rwText : '' }}"@if ($rwPicture['width'] !== null && $rwPicture['height'] !== null) width="{{ $rwPicture['width'] }}" height="{{ $rwPicture['height'] }}"@endif @if ($rwLazy ?? true)loading="lazy"@endif decoding="async" fetchpriority="low">
    @endforeach
</span>
@if ($rwTo !== null)
@if ($rwTo['blank'] || $rwTo['external'])<span class="sr-only"> {{ __('storefront.external') }}</span>@endif
</a>
@endif
