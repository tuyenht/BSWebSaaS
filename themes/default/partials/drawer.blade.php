        @php
            // The phone menu's tone (light by default; dark when set to dark or to follow the header bar) and its colours,
            // derived from the site's seeds and painted brand fill (DrawerTones); the stylesheet's fallbacks apply when they are not hex.
            $sfDrawerDark = \App\Modules\Theme\Chrome\StorefrontChrome::drawerDark($header);
            $sfDrawerTones = \App\Modules\Theme\Theming\DrawerTones::css($tokens['surface'] ?? '', $tokens['ink'] ?? '', $tokens['color-primary'] ?? '', $sfDrawerDark, ($header['drawer_accent'] ?? 'neutral') === 'brand');
        @endphp
        {{-- The phone menu: a dialog drawer (focus moves in on open and back to the button on close, Esc,
             the dimmed area and the ✕ close it). No title word in it: the page's own words are the menu.
             Both headers use it, the plain one (header-bar) and the one made of rows, whose own items ($headerRows['drawer'])
             stand in the foot. --}}
        <div id="mobile-menu" class="sf-drawer{{ $sfDrawerDark ? ' sf-drawer--dark' : '' }}" role="dialog" aria-modal="true" aria-label="{{ __('storefront.menu_word') }}" hidden @if ($sfDrawerTones !== null)style="{{ $sfDrawerTones }}"@endif>
            <div class="sf-drawer__scrim" data-menu-close></div>
            <button type="button" class="sf-drawer__close" data-menu-close aria-label="{{ __('storefront.menu_close') }}">@include('theme::partials.sf-icon', ['name' => 'close', 'size' => 24])</button>
            <div class="sf-drawer__panel">
                @php
                    // "Sản phẩm" tab: only with a product list and a category under it (PageChrome → DrawerProducts).
                    $sfTabs = ! empty($drawerProducts);
                    $sfName = $brand['name'] ?? '';
                    $sfSocials = \App\Modules\Theme\Chrome\StorefrontChrome::socials($brand['social_links'] ?? null);
                    // The call and Zalo buttons never repeat the floating contact (phone bottom bar or round
                    // buttons): each shows only when that contact does not carry the same channel, so a site that
                    // turned the floating contact off, or left the call out of it, still offers the call here.
                    $sfFcKeys = [];
                    foreach (($floatingContact['buttons'] ?? []) as $sfChannel) {
                        if (empty($sfChannel['pending'])) {
                            $sfFcKeys[$sfChannel['key']] = true;
                        }
                    }
                    // The language control by count (see the footer): the current language names the row that opens the list.
                    $sfLangSub = count($sfLanguages) >= 8;
                    $sfLangCurrent = $sfLanguages === [] ? null : (collect($sfLanguages)->firstWhere('current', true) ?? $sfLanguages[0]);
                    $sfOwnCall = ! isset($sfFcKeys['phone']) && $sfCallHref !== null;
                    $sfOwnZalo = ! isset($sfFcKeys['zalo']);
                    $sfZaloSocial = null;
                    foreach ($sfSocials as $sfS) {
                        if ($sfS['network'] === 'zalo') {
                            $sfZaloSocial = $sfS;
                        }
                    }
                    $sfZaloHref = $sfOwnZalo ? ($sfZaloSocial['url'] ?? null) : null;
                    // A Zalo circle only for an Official Account or page link: a phone-number Zalo is a chat
                    // button's business, and where the Zalo button shows the circle would repeat it.
                    $sfSocials = array_values(array_filter($sfSocials, static fn (array $s): bool => $s['network'] !== 'zalo' || (! $s['phone'] && $sfZaloHref === null)));
                @endphp
                @if ($sfTabs)
                    <div class="sf-drawer__tabs" role="tablist" aria-label="{{ __('storefront.drawer_tabs_label') }}" data-drawer-tabs>
                        <button type="button" class="sf-drawer__tab" role="tab" id="msm-tab-menu" aria-controls="msm-pane-menu" aria-selected="true">{{ __('storefront.tab_menu') }}</button>
                        <button type="button" class="sf-drawer__tab" role="tab" id="msm-tab-products" aria-controls="msm-pane-products" aria-selected="false" tabindex="-1">{{ __('storefront.tab_products') }}</button>
                    </div>
                @endif
                {{-- Under the tab row (on a screen tall enough) only this part scrolls; the footer is shared by both tabs. --}}
                <div class="sf-drawer__scroll">
                    <div class="sf-drawer__pane"@if ($sfTabs) role="tabpanel" id="msm-pane-menu" aria-labelledby="msm-tab-menu"@endif>
@if (! empty($drawerMenu))
                        <nav class="sf-nav sf-nav--mob{{ \App\Modules\Theme\Chrome\StorefrontChrome::drawerHasIcons($drawerMenu) ? ' sf-nav--icons' : '' }}" aria-label="{{ __('storefront.nav_main') }}">
                            @include('theme::partials.nav-disclosure', ['items' => $drawerMenu, 'depth' => 0, 'idPrefix' => 'msm', 'drawer' => true])
                        </nav>
@endif
                    </div>
                    @if ($sfTabs)
                        <div class="sf-drawer__pane" role="tabpanel" id="msm-pane-products" aria-labelledby="msm-tab-products" hidden>
                            {{-- No visible caption (owner 17/12): the tab already says «Sản phẩm»; the list keeps its name for screen readers. --}}
                            <nav class="sf-nav sf-nav--mob" aria-label="{{ __('storefront.product_groups') }}">
                                @include('theme::partials.drawer-tree', ['items' => \App\Modules\Theme\Chrome\StorefrontChrome::drawerCapDepth($drawerProducts['items']), 'depth' => 0, 'idPrefix' => 'psm'])
                            </nav>
                            <a class="sf-drawer__all" href="{{ $drawerProducts['url'] }}"><span>{{ __('storefront.products_all') }}</span>@include('theme::partials.sf-icon', ['name' => 'arrow-right', 'size' => 18])</a>
                        </div>
                    @endif
                    @if (! empty($headerRows['drawer']))
@include('theme::partials.rows.drawer-foot')
                    @elseif (empty($headerRows) && ($sfLanguages !== [] || $header['text_size'] || $sfOwnCall || $sfZaloHref !== null || $sfSocials !== []))
                        <div class="sf-drawer__foot">
                            @if ($sfLanguages !== [])
                                {{-- By count: two or three languages are one segmented control; four to seven a "Ngôn ngữ · <name>"
                                     row that opens the list below it; eight or more the same row opening a screen of its own with a
                                     search field (after the scrolling part of the panel). Without a script the list is simply shown. --}}
                                {{-- The spaces as well are the page's, byte for byte. --}}                                    @include('theme::partials.drawer-langs')
                            @endif
                            @if ($header['text_size'])
                                {{-- Three boxed "A" in fixed sizes beside the label (under it when there is no room); each says its size's
                                     name to a screen reader and in a tooltip. A script sets the page's size (the group is hidden without one). --}}
                                @include('theme::partials.drawer-size')
                            @endif
                            @if ($sfOwnCall || $sfZaloHref !== null)
                                <div class="sf-drawer__blk sf-drawer__reach">
                                    @if ($sfOwnCall)
                                        <a class="sf-drawer__call" href="{{ $sfCallHref }}">@include('theme::partials.sf-icon', ['name' => 'phone', 'size' => 20])<span>{{ __('storefront.call_number', ['phone' => $brand['phone']]) }}</span></a>
                                    @endif
                                    @if ($sfZaloHref !== null)
                                        <a class="sf-drawer__zalo" href="{{ $sfZaloHref }}" rel="noopener"><svg class="sf-drawer__zmark" width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="#0068FF" d="M12 2.5C6.2 2.5 1.5 6.3 1.5 11c0 2.6 1.4 4.9 3.7 6.5l-.9 3.4a.5.5 0 0 0 .7.6l3.9-2.1c1 .3 2 .4 3.1.4 5.8 0 10.5-3.8 10.5-8.5S17.8 2.5 12 2.5z"/><path fill="#fff" d="M7.7 6.6h8.6v1.9l-5.8 5.9h5.8v1.9H7.7v-1.9l5.8-5.9H7.7z"/></svg><span>{{ __('storefront.chat_zalo') }}</span></a>
                                    @endif
                                </div>
                            @endif
                            @if ($sfSocials !== [])
                                <div class="sf-drawer__blk sf-drawer__row">
                                    <span class="sf-drawer__fh" id="msm-social-label">{{ __('storefront.social_list') }}</span>
                                    <ul class="sf-drawer__socials" aria-labelledby="msm-social-label">
                                        @foreach ($sfSocials as $social)
                                            @php($sfSocialName = __('storefront.social', ['network' => $social['label'], 'name' => $sfName]))
                                            <li><a class="sf-drawer__social" href="{{ $social['url'] }}" rel="noopener" aria-label="{{ $sfSocialName }}" title="{{ $sfSocialName }}">@include('theme::partials.sf-icon', ['name' => $social['network'], 'size' => 20])</a></li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
                @if ($sfLangSub && ($headerRows['drawerLanguages'] ?? true))
                    {{-- Eight or more languages: a screen inside the panel (opened by the "Ngôn ngữ" row; a script hides it until then). --}}
                    @include('theme::partials.drawer-lang-screen')
                @endif
            </div>
        </div>
