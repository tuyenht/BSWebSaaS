        <div class="sf-spanel" id="sf-search-panel" role="dialog" aria-label="{{ __('storefront.search.open') }}" hidden data-search-panel>
            <div class="sf-spanel__dim"></div>
            <div class="sf-container sf-spanel__wrap">
                <div class="sf-spanel__box">
                    @include('theme::partials.sf-search-field', ['action' => $sfSearch, 'id' => 'sf-search-q', 'close' => true])
                    @php
                        $sfQuick = \App\Modules\Storefront\Support\NotFoundPage::suggestions($menu ?? [], $homeUrl ?? '/', 6);
                    @endphp
                    @if ($sfQuick !== [])
                        <p class="sf-spanel__label" id="sf-search-quick" data-search-quick>{{ __('storefront.search.quick') }}</p>
                        <ul class="sf-schips" aria-labelledby="sf-search-quick" data-search-quick>
                            @foreach ($sfQuick as $link)
                                <li><a class="sf-schip" href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
