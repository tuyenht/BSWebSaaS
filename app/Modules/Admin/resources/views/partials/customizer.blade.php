{{--
    Theme Customizer: a right offcanvas panel, opened from the user menu's "Giao diện" item
    (partials/topbar-user). No floating launcher: it sat on the pages' sticky save bars. Per-USER overrides only — instant
    attribute flip via the `adminTheme` Alpine store, persisted through the plane's
    theme-preference endpoint. The platform console's launcher renders just the
    text size and the Scheme axis (its sidebar size is the topbar menu button's, not a launcher axis).
    Text size and scheme are the same stored choices as My account «Giao diện».

    State lives in the global Alpine store (survives wire:navigate morphs); this
    partial is pure template.
--}}
@php($planeIsPlatform = \App\Modules\Admin\Support\AdminPlane::isPlatform())
<div x-data class="contents">
    <div x-show="$store.adminTheme.open" x-transition.opacity @click="$store.adminTheme.open = false" x-cloak
         class="fixed inset-0 z-40 bg-gray-900/40"></div>

    <section x-show="$store.adminTheme.open" x-cloak role="dialog" aria-modal="true"
             aria-label="{{ __('admin.customize_theme') }}"
             @keydown.escape.window="$store.adminTheme.open = false"
             x-trap.noscroll="$drawn($store.adminTheme.open)"
             x-transition:enter="transition-transform duration-200" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
             x-transition:leave="transition-transform duration-150" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
             class="fixed inset-y-0 end-0 z-50 flex w-80 max-w-full flex-col bg-surface shadow-card">
        {{-- Navy header: focus rings follow its white ink (the page accent is this very navy). --}}
        <header class="flex items-center gap-2 bg-primary px-4 py-3 text-white [--color-focus:currentColor]">
            <h2 class="text-body font-semibold">{{ __('admin.customize_theme') }}</h2>
            <button type="button" @click="$store.adminTheme.open = false" aria-label="{{ __('admin.close') }}"
                    class="hit-area ms-auto grid size-control place-items-center rounded transition-colors hover:bg-white/10">
                <x-bs-admin::icon name="x" class="size-4" />
            </button>
        </header>

        <div class="flex-1 space-y-5 overflow-y-auto p-4">
            <div data-look-text-size>
                <h3 id="ct-fs-h" class="m-0 text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.account.text_size') }}</h3>
                <p id="ct-fs-d" class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_text_size_desc') }}</p>
                <div class="seg" role="radiogroup" aria-labelledby="ct-fs-h" aria-describedby="ct-fs-d"
                     x-on:keydown="const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[$event.key]; if (! step) return; const all = [...$el.querySelectorAll('[role=radio]')], next = all[(all.indexOf($event.target) + step + all.length) % all.length]; $event.preventDefault(); next.focus(); next.click()">
                    {{-- one row for the four sizes, as the choices below: this panel is on every admin page --}}
                    <template x-for="opt in @js([['md', '0.875rem', __('admin.account.fs_md')], ['lg', '1rem', __('admin.account.fs_lg')], ['xl', '1.125rem', __('admin.account.fs_xl')], ['xxl', '1.25rem', __('admin.account.fs_xxl')]])" :key="opt[0]">
                        <button type="button" role="radio" :data-size="opt[0]" :style="{ fontSize: opt[1] }"
                                :aria-checked="$store.adminTheme.state.text_size === opt[0] ? 'true' : 'false'"
                                :tabindex="$store.adminTheme.state.text_size === opt[0] ? 0 : -1"
                                @click="$store.adminTheme.set('text_size', opt[0])"
                                x-text="opt[2] + ($store.adminTheme.ownTextSize || $store.adminTheme.state.text_size !== opt[0] ? '' : @js("\u{00A0}".__('admin.account.fs_site')))"></button>
                    </template>
                </div>
                {{-- The button leaves with the member's own size: focus goes to the size now chosen, not out of the panel. --}}
                <div x-show="$store.adminTheme.ownTextSize" x-cloak class="mt-2"
                     x-init="$watch('$store.adminTheme.ownTextSize', (own) => { if (! own && $el.contains(document.activeElement)) $nextTick(() => $el.parentElement.querySelector('[aria-checked=true]')?.focus()) })">
                    <x-bs-admin::button variant="ghost" x-on:click="$store.adminTheme.resetTextSize()">
                        <x-bs-admin::icon name="ri-arrow-go-back" class="size-4" />{{ __('admin.account.fs_reset') }}
                    </x-bs-admin::button>
                </div>
            </div>

            <fieldset>
                <legend class="text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.theme_scheme') }}</legend>
                <p class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_scheme_desc') }}</p>
                <div class="grid grid-cols-3 gap-3">
                    <x-bs-admin::theme-option axis="scheme" value="light" name="ct-scheme" :label="__('admin.theme_light')" store />
                    <x-bs-admin::theme-option axis="scheme" value="dark" name="ct-scheme" :label="__('admin.theme_dark')" store />
                    <x-bs-admin::theme-option axis="scheme" value="auto" name="ct-scheme" :label="__('admin.account.scheme_auto')" store />
                </div>
            </fieldset>

            @unless ($planeIsPlatform)
                <fieldset>
                    <legend class="text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.theme_layout_width') }}</legend>
                    <p class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_layout_width_desc') }}</p>
                    <div class="mt-2 inline-flex rounded border border-border-strong p-0.5">
                        <template x-for="opt in ['fluid', 'boxed']" :key="opt">
                            <button type="button" @click="$store.adminTheme.set('layout_width', opt)"
                                    :class="$store.adminTheme.state.layout_width === opt ? 'bg-admin-primary text-white' : 'text-body-muted hover:bg-surface-hover'"
                                    class="rounded px-3 py-1.5 text-caption font-medium transition-colors"
                                    x-text="opt === 'fluid' ? @js(__('admin.theme_fluid')) : @js(__('admin.theme_boxed'))"></button>
                        </template>
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.theme_topbar') }}</legend>
                    <p class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_topbar_desc') }}</p>
                    <div class="grid grid-cols-3 gap-3">
                        <x-bs-admin::theme-option axis="topbar" value="auto" name="ct-topbar" :label="__('admin.theme_auto')" store />
                        <x-bs-admin::theme-option axis="topbar" value="light" name="ct-topbar" :label="__('admin.theme_light')" store />
                        <x-bs-admin::theme-option axis="topbar" value="dark" name="ct-topbar" :label="__('admin.theme_dark')" store />
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.theme_sidebar_size') }}</legend>
                    <p class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_sidebar_size_desc') }}</p>
                    <div class="mt-2 inline-flex rounded border border-border-strong p-0.5">
                        <template x-for="opt in ['lg', 'sm']" :key="opt">
                            <button type="button" @click="$store.adminTheme.set('sidebar_size', opt)"
                                    :class="$store.adminTheme.state.sidebar_size === opt ? 'bg-admin-primary text-white' : 'text-body-muted hover:bg-surface-hover'"
                                    class="rounded px-3 py-1.5 text-caption font-medium transition-colors"
                                    x-text="opt === 'lg' ? @js(__('admin.theme_size_default')) : @js(__('admin.theme_size_compact'))"></button>
                        </template>
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.theme_sidebar') }}</legend>
                    <p class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_sidebar_desc') }}</p>
                    <div class="grid grid-cols-2 gap-3">
                        <x-bs-admin::theme-option axis="sidebar" value="dark" name="ct-sidebar" :label="__('admin.theme_dark')" store />
                        <x-bs-admin::theme-option axis="sidebar" value="light" name="ct-sidebar" :label="__('admin.theme_light')" store />
                        <x-bs-admin::theme-option axis="sidebar" value="gradient" name="ct-sidebar" :label="__('admin.theme_gradient')" store />
                        <x-bs-admin::theme-option axis="sidebar" value="gradient-2" name="ct-sidebar" :label="__('admin.theme_gradient_2')" store />
                        <x-bs-admin::theme-option axis="sidebar" value="gradient-3" name="ct-sidebar" :label="__('admin.theme_gradient_3')" store />
                        <x-bs-admin::theme-option axis="sidebar" value="gradient-4" name="ct-sidebar" :label="__('admin.theme_gradient_4')" store />
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.theme_sidebar_image') }}</legend>
                    <p class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_sidebar_image_desc') }}</p>
                    <div class="grid grid-cols-5 gap-2">
                        <template x-for="img in ['none', 'img-1', 'img-2', 'img-3', 'img-4']" :key="img">
                            <button type="button" @click="$store.adminTheme.set('sidebar_image', img)"
                                    :aria-label="img === 'none' ? false : (@js(__('admin.theme_sidebar_image')) + ' ' + img.replace('img-', ''))"
                                    :class="$store.adminTheme.state.sidebar_image === img ? 'ring-2 ring-accent' : 'border border-border'"
                                    class="grid aspect-[3/5] place-items-center overflow-hidden rounded bg-surface-muted [overflow-wrap:anywhere] text-caption text-text-muted"
                                    :style="img === 'none' ? '' : `background-image:url('/images/admin/sidebar/${img}.jpg');background-size:cover;background-position:center`"
                                    x-text="img === 'none' ? @js(__('admin.theme_image_none')) : ''"></button>
                        </template>
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="text-small font-semibold uppercase tracking-wider text-text-muted">{{ __('admin.theme_position') }}</legend>
                    <p class="mb-2 mt-0.5 text-caption text-text-muted">{{ __('admin.theme_position_desc') }}</p>
                    <div class="mt-2 inline-flex rounded border border-border-strong p-0.5">
                        <template x-for="pos in ['fixed', 'scrollable']" :key="pos">
                            <button type="button" @click="$store.adminTheme.set('position', pos)"
                                    :class="$store.adminTheme.state.position === pos ? 'bg-admin-primary text-white' : 'text-body-muted hover:bg-surface-hover'"
                                    class="rounded px-3 py-1.5 text-caption font-medium transition-colors"
                                    x-text="pos === 'fixed' ? @js(__('admin.theme_fixed')) : @js(__('admin.theme_scrollable'))"></button>
                        </template>
                    </div>
                </fieldset>
            @endunless
        </div>

        <footer class="border-t border-border p-3">
            <button type="button" @click="$store.adminTheme.reset()"
                    class="w-full rounded border border-border-strong px-3 py-2 text-body font-medium text-text transition-colors hover:bg-surface-hover">
                {{ __('admin.theme_reset') }}
            </button>
        </footer>
    </section>
</div>
