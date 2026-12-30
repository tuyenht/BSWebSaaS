{{--
    The website switcher's panel (design board 01, «Chuyển website»), one for every button of the frame: under the
    button from 1024px, a sheet from the bottom of the screen below it. Alpine part bsSiteSwitcher
    (resources/js/admin-site-switcher.js). The rows are asked for when it opens, and hold the member's own websites
    alone (MemberWebsitesController). A row is a plain link to that website's admin, where its own sign-in decides.
    The search shows from 6 websites. The layer behind closes it, and so does Esc wherever the focus is, before the
    menu drawer hears it; the focus stays inside while it is open.
--}}
<div x-ignore data-bs-lazy="bsSiteSwitcher" x-data="bsSiteSwitcher(@js(['url' => route('admin.websites.mine'), 'lang' => app()->getLocale()]))"
     x-on:bs-site-switch.window="toggle($event.detail)" x-on:resize.window="place()" x-on:bs-nav-start.window="close(false)"
     x-on:keydown.escape.window.capture="escape($event)"
     x-show="open" x-cloak x-trap.inert.noscroll.noautofocus.noreturn="open && sheet">
    <div class="fixed inset-0 z-60" :class="sheet && 'bg-gray-900/40'" x-on:click="close(true)" aria-hidden="true"></div>
    <div id="bs-site-panel" x-ref="panel" role="dialog" aria-label="{{ __('admin.site_switch.title') }}" tabindex="-1" class="site-panel z-60"
         x-trap.noautofocus.noreturn="open && ! sheet" x-bind:aria-modal="open && sheet ? 'true' : null" x-bind:aria-busy="busy ? 'true' : null"
         :data-sheet="sheet ? '' : null" :style="spot">
        <div class="site-panel-inset flex shrink-0 items-center justify-between gap-2 pt-2.5 pb-1.5">
            <span class="text-small font-semibold text-text-strong">{{ __('admin.site_switch.title') }}</span>
            <button type="button" x-show="sheet" x-on:click="close(true)" aria-label="{{ __('admin.close') }}" title="{{ __('admin.close') }}"
                    class="-me-2 grid size-hit shrink-0 cursor-pointer place-items-center rounded-lg text-text-muted hover:bg-surface-hover">
                <x-bs-admin::icon name="ri-close" class="size-5" />
            </button>
        </div>
        <div class="site-panel-rows shrink-0 pb-1.5" x-show="sites.length >= 6">
            <x-bs-admin::search :label="__('admin.site_switch.find')" :placeholder="__('admin.site_switch.placeholder')" x-model="q" />
        </div>
        <div class="site-panel-rows min-h-0 flex-1 overflow-y-auto overscroll-contain pb-1.5">
            <div x-show="busy" aria-hidden="true">
                @foreach (['w-3/4', 'w-1/2'] as $width)
                    <div class="site-row"><x-bs-admin::skeleton class="size-[1.875rem] shrink-0" /><x-bs-admin::skeleton class="h-3.5 {{ $width }}" /></div>
                @endforeach
            </div>
            <template x-if="failed === 'lost'">
                <x-bs-admin::alert color="danger" icon="ri-wifi-off">
                    <span class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <span class="min-w-0 flex-1">{{ __('admin.list.load_failed') }}</span>
                        <x-bs-admin::button variant="outline" color="danger" size="sm" x-on:click="load()">
                            <x-bs-admin::icon name="ri-refresh" class="size-4" /><span>{{ __('admin.bell.retry') }}</span>
                        </x-bs-admin::button>
                    </span>
                </x-bs-admin::alert>
            </template>
            <template x-if="failed === 'ended'">
                <x-bs-admin::alert color="danger" icon="ri-lock">
                    <span class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <span class="min-w-0 flex-1">{{ __('errors.expired.title') }}. {{ __('errors.warn.ended_line') }}</span>
                        <x-bs-admin::button size="sm" x-on:click="signIn()">
                            <x-bs-admin::icon name="ri-login-box" class="size-4" /><span>{{ __('errors.expired.login') }}</span>
                        </x-bs-admin::button>
                    </span>
                </x-bs-admin::alert>
            </template>
            <template x-if="failed === 'refused'">
                <x-bs-admin::alert color="danger" icon="ri-lock">{{ __('admin.site_switch.refused') }}</x-bs-admin::alert>
            </template>
            <template x-for="site in found" :key="site.url">
                <a class="site-row" :href="site.url" :aria-current="site.current ? 'true' : null" x-on:click="pick($event, site)">
                    <span class="site-mark size-[1.875rem] text-caption" :data-tone="site.tone" aria-hidden="true" x-text="site.mark"></span>
                    <span class="flex min-w-0 flex-1 flex-col items-start leading-snug">
                        <span class="max-w-full truncate text-small font-semibold text-text-strong" :title="site.name" x-text="site.name"></span>
                        <span class="max-w-full truncate text-caption text-text-muted" x-text="site.domain"></span>
                        <span class="text-caption text-text-muted" x-text="site.role"></span>
                    </span>
                    <span x-show="site.current" class="text-primary-text"><x-bs-admin::icon name="ri-check" class="size-4 shrink-0" /></span>
                </a>
            </template>
            <p role="status" class="text-small text-text-muted" :class="none && 'px-2.5 py-3'" x-text="none ? @js(__('admin.site_switch.none')) : ''"></p>
            <p role="status" class="sr-only" x-text="loaded ? @js(__('admin.site_switch.loaded')) : ''"></p>
        </div>
        <template x-if="create">
            <div class="site-panel-rows shrink-0 border-t border-border py-1.5">
                <a class="site-row site-row-new text-small font-semibold text-primary-text" :href="create">
                    <x-bs-admin::icon name="ri-add-circle" class="size-[1.0625rem] shrink-0" />{{ __('admin.nw.title') }}
                </a>
            </div>
        </template>
    </div>
</div>
