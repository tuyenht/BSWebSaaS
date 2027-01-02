                                @if (count($sfLanguages) <= 3)
                                    <div class="sf-drawer__blk"@isset($rwItem['mark']) data-ch="{{ $rwItem['mark'] }}"@endisset>
                                        <div class="sf-drawer__fh">@include('theme::partials.sf-icon', ['name' => 'globe', 'size' => 20])<span aria-hidden="true">{{ __('storefront.language') }}</span></div>
                                        <nav class="sf-drawer__langs" aria-label="{{ __('storefront.language') }}">
                                            <ul class="sf-seg">
                                                @foreach ($sfLanguages as $language)
                                                    <li><a class="sf-seg__s" href="{{ $language['href'] }}" hreflang="{{ $language['locale'] }}" lang="{{ $language['locale'] }}" dir="{{ $language['dir'] }}"@if ($language['current']) aria-current="true"@endif>{{ $language['name'] }}@if ($language['fallback']) <small class="sf-drawer__hint">{{ __('storefront.lang_home') }}</small>@endif</a></li>
                                                @endforeach
                                            </ul>
                                        </nav>
                                    </div>
                                @else
                                    <div class="sf-drawer__lang" data-lang-inline>
                                        <button type="button" class="sf-lang-h" data-lang-head aria-expanded="false" aria-controls="msm-lang-list">@include('theme::partials.sf-icon', ['name' => 'globe', 'size' => 20])<span class="sf-lang-h__t">{{ __('storefront.language') }} · <span lang="{{ $sfLangCurrent['locale'] }}" dir="{{ $sfLangCurrent['dir'] }}">{{ $sfLangCurrent['name'] }}</span></span><span class="sf-lang-h__chev" aria-hidden="true">@include('theme::partials.sf-icon', ['name' => 'chevron', 'size' => 16])</span></button>
                                        @if (! $sfLangSub)
                                            <nav class="sf-lang-list" id="msm-lang-list" aria-label="{{ __('storefront.language') }}">
                                                <ul class="sf-lang-l">
                                                    @foreach ($sfLanguages as $language)
                                                        @include('theme::partials.drawer-lang-row', ['language' => $language])
                                                    @endforeach
                                                </ul>
                                            </nav>
                                        @endif
                                    </div>
                                @endif
