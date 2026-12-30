{{--
    One document of the library as a row ($row, LibraryReader): its kind's icon, its name, its kind, size and last
    change, and with $save the button that saves its file.
--}}
<span class="sf-legal__annex-ic{{ $row['pdf'] ? '' : ' sf-legal__annex-ic--img' }}">@include('theme::partials.sf-icon', ['name' => $row['pdf'] ? 'document' : 'image', 'size' => 22, 'stroke' => 2])</span><span class="sf-legal__annex-n"><a class="sf-lib__name"@if ($row['url'] !== null) href="{{ $row['url'] }}"@endif>{{ $row['title'] }}</a><small>{{ $row['about'] }}@if ($save && $row['updated'] !== '')@if ($row['about'] !== '') · @endif{!! __('storefront.library.updated', ['date' => '<time datetime="'.e($row['updatedAt']).'">'.e($row['updated']).'</time>']) !!}@endif</small></span>
@if ($save && $row['download'] !== null)
<a class="sf-legal__get" href="{{ $row['download'] }}" rel="nofollow" aria-label="{{ __('storefront.legal_documents.file.download_named', ['name' => $row['title']]) }}">@include('theme::partials.sf-icon', ['name' => 'download', 'size' => 18, 'stroke' => 2]){{ __('storefront.legal_documents.file.download') }}</a>
@endif
