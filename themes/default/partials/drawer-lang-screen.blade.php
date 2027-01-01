                    <div class="sf-lang-sub" id="msm-lang-list" role="group" aria-labelledby="msm-lang-title" data-lang-sub>
                        <div class="sf-lang-sub__h">
                            <button type="button" class="sf-lang-back" data-lang-back>@include('theme::partials.sf-icon', ['name' => 'chevron-left', 'size' => 20])<span>{{ __('storefront.menu_word') }}</span></button>
                            <h2 class="sf-lang-sub__t" id="msm-lang-title">{{ __('storefront.language') }}</h2>
                        </div>
                        <div class="sf-lang-search">
                            @include('theme::partials.sf-icon', ['name' => 'search', 'size' => 20])
                            <label class="sr-only" for="msm-lang-q">{{ __('storefront.language_search') }}</label>
                            <input class="sf-lang-search__in" id="msm-lang-q" type="search" data-lang-q placeholder="{{ __('storefront.language_search') }}" autocomplete="off" autocapitalize="none" spellcheck="false" enterkeyhint="search">
                        </div>
                        <p class="sf-drawer__cap" id="msm-lang-now">{{ __('storefront.language_current') }}</p>
                        <ul class="sf-lang-l" aria-labelledby="msm-lang-now">
                            @foreach ($sfLanguages as $language)
                                @if ($language['current'])
                                    @include('theme::partials.drawer-lang-row', ['language' => $language])
                                @endif
                            @endforeach
                        </ul>
                        <p class="sf-drawer__cap" id="msm-lang-more" data-lang-more>{{ __('storefront.language_others') }}</p>
                        <ul class="sf-lang-l" aria-labelledby="msm-lang-more" data-lang-others>
                            @foreach ($sfLanguages as $language)
                                @if (! $language['current'])
                                    @include('theme::partials.drawer-lang-row', ['language' => $language])
                                @endif
                            @endforeach
                        </ul>
                        <p class="sf-lang-none" role="status" data-lang-none data-text="{{ __('storefront.language_none') }}"></p>
                    </div>
