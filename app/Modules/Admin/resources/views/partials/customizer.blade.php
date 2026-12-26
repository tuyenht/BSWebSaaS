{{--
    «Giao diện»: the member's own look, in a panel on the right, opened from the user menu (partials/topbar-user).
    No floating launcher: it sat on the pages' sticky save bars. Per-USER overrides only — instant
    attribute flip via the `adminTheme` Alpine store, persisted through the plane's
    theme-preference endpoint. The choices stand in two tabs, the colours and the layout with the
    text size. The platform console's panel holds just the text size and the scheme (its sidebar
    size is the topbar menu button's, not a choice here): no tabs, and no website default to explain.
    Text size and scheme are the same stored choices as My account «Giao diện».

    State lives in the global Alpine store (survives wire:navigate morphs); this
    partial is pure template. Its look is admin-look.css.
--}}
@php
    $planeIsPlatform = \App\Modules\Admin\Support\AdminPlane::isPlatform();
    // the captions the website's «Giao diện trang quản trị» page gives the same values
    $named = static function (string $axis, array $values): array {
        $out = [];
        foreach ($values as $value) {
            $out[$value] = __('admin.aui.o.'.$axis.'.'.$value);
        }

        return $out;
    };
    $fields = \App\Modules\Admin\Theme\AdminChromeResolver::FIELDS;
@endphp
<div x-data="{ tab: 'color' }" class="contents">
    <div x-show="$store.adminTheme.open" x-transition.opacity @click="$store.adminTheme.open = false" x-cloak
         class="cz-scrim fixed inset-0 z-40"></div>

    <section x-show="$store.adminTheme.open" x-cloak role="dialog" aria-modal="true" aria-labelledby="cz-h"
             @keydown.escape.window="$store.adminTheme.open = false"
             x-trap.noscroll="$drawn($store.adminTheme.open)"
             x-transition:enter="transition-transform duration-200" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
             x-transition:leave="transition-transform duration-150" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
             class="cz-panel fixed inset-y-0 end-0 z-50 flex flex-col bg-surface">
        <header class="cz-head">
            <span class="cz-mark" aria-hidden="true"><x-bs-admin::icon name="ri-palette" class="cz-ic cz-ic-lg" /></span>
            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                <h2 id="cz-h" class="cz-title">{{ __('admin.appearance') }}</h2>
                @unless ($planeIsPlatform)
                    <p class="cz-sub">{{ __('admin.look_sub') }}</p>
                @endunless
            </div>
            <button type="button" @click="$store.adminTheme.open = false" aria-label="{{ __('admin.close') }}" title="{{ __('admin.close') }}"
                    class="cz-x hit-area size-control">
                <x-bs-admin::icon name="x" class="cz-ic cz-ic-lg" />
            </button>
        </header>

        @unless ($planeIsPlatform)
            <div class="cz-tabs" role="tablist" aria-labelledby="cz-h"
                 x-on:keydown="if ($event.altKey || $event.ctrlKey || $event.metaKey || ! ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes($event.key)) return; $event.preventDefault(); const all = [...$el.querySelectorAll('[role=tab]')], at = all.indexOf($event.target), next = { Home: 0, End: all.length - 1 }[$event.key] ?? (at + 1) % all.length; all[next].focus(); all[next].click()">
                @foreach (['color' => ['ri-contrast-drop-2', 'admin.look_tab_color'], 'layout' => ['ri-layout-2', 'admin.look_tab_layout']] as $key => [$icon, $words])
                    <button type="button" role="tab" id="cz-tab-{{ $key }}" aria-controls="cz-pane-{{ $key }}" class="cz-tab"
                            :aria-selected="tab === '{{ $key }}' ? 'true' : 'false'" :tabindex="tab === '{{ $key }}' ? 0 : -1"
                            @click="tab = '{{ $key }}'; $refs.body.scrollTop = 0">
                        <x-bs-admin::icon :name="$icon" class="cz-ic" /><span>{{ __($words) }}</span>
                    </button>
                @endforeach
            </div>
        @endunless

        <div class="cz-body" x-ref="body">
            <div id="cz-pane-layout" class="cz-pane" @unless ($planeIsPlatform) role="tabpanel" aria-labelledby="cz-tab-layout" x-show="tab === 'layout'" @endunless>
                @unless ($planeIsPlatform)
                    <div>
                        <h3 id="cz-layout-h" class="cz-h">{{ __('admin.aui.f_layout') }}</h3>
                        <p id="cz-layout-d" class="cz-d">{{ __('admin.aui.d_layout') }}</p>
                        <x-bs-admin::theme-option axis="layout" labelledby="cz-layout-h" aria-describedby="cz-layout-d"
                                                  :options="$named('layout', $fields['layout'])" />
                    </div>
                @endunless

                <div data-look-text-size class="fs-box">
                    <h3 id="ct-fs-h" class="cz-h">{{ __('admin.account.text_size') }}</h3>
                    <p id="ct-fs-d" class="cz-d">{{ __($planeIsPlatform ? 'admin.theme_text_size_desc_platform' : 'admin.theme_text_size_desc') }}</p>
                    <div class="seg fs-four" role="radiogroup" aria-labelledby="ct-fs-h" aria-describedby="ct-fs-d"
                         x-on:keydown="const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[$event.key]; if (! step || $event.altKey || $event.ctrlKey || $event.metaKey) return; const all = [...$el.querySelectorAll('[role=radio]')], next = all[(all.indexOf($event.target) + step + all.length) % all.length]; $event.preventDefault(); next.focus(); next.click()">
                        <template x-for="opt in @js([['md', __('admin.account.fs_md')], ['lg', __('admin.account.fs_lg')], ['xl', __('admin.account.fs_xl')], ['xxl', __('admin.account.fs_xxl')]])" :key="opt[0]">
                            <button type="button" role="radio" :data-size="opt[0]"
                                    :aria-checked="$store.adminTheme.state.text_size === opt[0] ? 'true' : 'false'"
                                    :tabindex="$store.adminTheme.state.text_size === opt[0] ? 0 : -1"
                                    @click="$store.adminTheme.set('text_size', opt[0])"
                                    x-text="opt[1]"></button>
                        </template>
                    </div>
                    {{-- Shown only while the size in use is not the website's. It leaves under the finger: focus goes to the size now chosen. --}}
                    <div x-show="$store.adminTheme.textSizeDiffers" x-cloak class="mt-2"
                         x-init="$watch('$store.adminTheme.textSizeDiffers', (differs) => { if (! differs && $el.contains(document.activeElement)) $nextTick(() => $el.parentElement.querySelector('[aria-checked=true]')?.focus()) })">
                        <x-bs-admin::button variant="ghost" aria-describedby="ct-fs-h" x-on:click="$store.adminTheme.resetTextSize()">
                            <x-bs-admin::icon name="ri-arrow-go-back" class="cz-ic" />{{ __('admin.account.fs_reset') }}
                        </x-bs-admin::button>
                    </div>
                </div>

                @unless ($planeIsPlatform)
                    <div>
                        <h3 class="cz-h cz-h-solo">{{ __('admin.look_options') }}</h3>
                        <div class="cz-rows">
                            {{-- The horizontal menu has no side column: its size, colour and picture wait for the other two
                                 layouts (below 1024px the drawer still wears them, so they stay free there). --}}
                            <fieldset class="cz-side" :disabled="$store.adminTheme.sideHeld">
                                <div class="cz-row">
                                    <span id="cz-size-h">{{ __('admin.aui.f_sidebar_size') }}</span>
                                    <x-bs-admin::theme-switch axis="sidebar_size" labelledby="cz-size-h" aria-describedby="cz-size-d"
                                                              :options="$named('sidebar_size', $fields['sidebar_size'])" />
                                    <p id="cz-size-d" class="cz-d">{{ __('admin.aui.d_sidebar_size') }}</p>
                                </div>
                            </fieldset>
                            <div class="cz-row">
                                <span id="cz-width-h">{{ __('admin.aui.f_layout_width') }}</span>
                                <x-bs-admin::theme-switch axis="layout_width" labelledby="cz-width-h" :options="$named('layout_width', $fields['layout_width'])" />
                            </div>
                            <div class="cz-row">
                                <span id="cz-position-h">{{ __('admin.look_topbar_scroll') }}</span>
                                <x-bs-admin::theme-switch axis="position" labelledby="cz-position-h"
                                                          :options="['fixed' => __('admin.theme_fixed'), 'scrollable' => __('admin.aui.o.position.scrollable')]" />
                            </div>
                        </div>
                    </div>
                    <p class="cz-note" x-show="$store.adminTheme.sideHeld" x-cloak><x-bs-admin::icon name="ri-information" class="cz-ic" /><span>{{ __('admin.look_side_note') }}</span></p>
                @endunless
            </div>

            <div id="cz-pane-color" class="cz-pane" @unless ($planeIsPlatform) role="tabpanel" aria-labelledby="cz-tab-color" x-show="tab === 'color'" @endunless>
                <div>
                    <h3 id="cz-scheme-h" class="cz-h cz-h-solo">{{ __('admin.theme_scheme') }}</h3>
                    <x-bs-admin::theme-option axis="scheme" labelledby="cz-scheme-h"
                                              :options="['light' => __('admin.theme_light'), 'dark' => __('admin.theme_dark'), 'auto' => __('admin.account.scheme_auto')]" />
                </div>

                @unless ($planeIsPlatform)
                    <div>
                        <h3 id="cz-topbar-h" class="cz-h cz-h-solo">{{ __('admin.look_topbar') }}</h3>
                        <x-bs-admin::theme-option axis="topbar" labelledby="cz-topbar-h" aria-describedby="cz-topbar-d"
                                                  :options="$named('topbar', $fields['topbar'])" />
                        <p id="cz-topbar-d" class="cz-d cz-d-after">{{ __('admin.look_topbar_auto') }}</p>
                    </div>

                    <p class="cz-note" x-show="$store.adminTheme.sideHeld" x-cloak><x-bs-admin::icon name="ri-information" class="cz-ic" /><span>{{ __('admin.look_side_note') }}</span></p>
                    <fieldset class="cz-side" :disabled="$store.adminTheme.sideHeld">
                        <div>
                            <h3 id="cz-sidebar-h" class="cz-h cz-h-solo">{{ __('admin.aui.f_sidebar') }}</h3>
                            {{-- the board's three first, the other gradients after them --}}
                            <x-bs-admin::theme-option axis="sidebar" labelledby="cz-sidebar-h"
                                                      :options="$named('sidebar', ['light', 'dark', 'gradient', 'gradient-2', 'gradient-3', 'gradient-4'])" />
                        </div>

                        <div>
                            <h3 id="cz-image-h" class="cz-h">{{ __('admin.theme_sidebar_image') }}</h3>
                            <p id="cz-image-d" class="cz-d">{{ __('admin.theme_sidebar_image_desc') }}</p>
                            <x-bs-admin::theme-option axis="sidebar_image" labelledby="cz-image-h" aria-describedby="cz-image-d"
                                                      :options="['none' => __('admin.theme_image_none')] + $named('sidebar_image', array_slice($fields['sidebar_image'], 1))" />
                        </div>
                    </fieldset>
                @endunless
            </div>

            @unless ($planeIsPlatform)
                <p class="cz-note"><x-bs-admin::icon name="ri-information" class="cz-ic text-primary-text" /><span>{{ __('admin.look_note') }}</span></p>
            @endunless
        </div>

        <footer class="cz-foot">
            <button type="button" @click="$store.adminTheme.reset()" aria-label="{{ __('admin.look_reset_all') }}" class="cz-btn">
                <x-bs-admin::icon name="ri-refresh" class="cz-ic" />{{ __('admin.account.fs_reset') }}
            </button>
            <button type="button" @click="$store.adminTheme.open = false" class="cz-btn cz-btn-main hit-area size-control">{{ __('admin.look_done') }}</button>
        </footer>
    </section>
</div>
