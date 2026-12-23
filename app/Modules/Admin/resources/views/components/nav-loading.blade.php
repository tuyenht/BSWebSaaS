@props(['part' => 'bar'])
{{--
    «Đang mở trang…» while a wire:navigate page is on its way (design board 01, nvb-): the moment a link is
    pressed a 3px accent bar runs along the top of the content area; after 0.4 s a frosted layer covers the
    content area only (the menu and the top bar stay usable) with the platform's mark in a turning ring,
    «Đang mở trang…» and the name of the page being opened; after 8 s a line says the connection is slow.
    No time limit. When the page cannot be fetched the same layer says «Chưa mở được trang», with «Thử lại»
    and «Ở lại trang này»; its title is an alert whose words the script writes in.
    resources/js/admin-nav-loading.js switches it through data-nav-load on <html>; the styles are in
    resources/css/admin-nav-loading.css. Two parts, both in each admin frame:
    - part="bar" (above <main>): the status line read out to screen readers, kept outside the content area
      because that area is aria-busy while it loads, and the bar;
    - part="veil" (first inside <main data-nav-area>): the layer and its ring.
--}}
@if ($part === 'veil')
    <div class="nvb-veil" aria-hidden="true">
        <div class="nvb-card">
            <div class="nvb-ring"><x-bs-admin::brand-logo context="ring" /></div>
            <div class="nvb-ok">
                <div class="nvb-t1">{{ __('admin.nav_loading.opening') }}</div>
                <div class="nvb-t2" data-nvb-to></div>
                <div class="nvb-slow">{{ __('admin.nav_loading.slow') }}</div>
            </div>
            <div class="nvb-fail">
                <div class="nvb-t1" role="alert" data-nvb-failed data-text="{{ __('admin.nav_loading.failed_title') }}"></div>
                <div class="nvb-t2">{{ __('admin.nav_loading.failed_text') }}</div>
                <div class="nvb-acts">
                    <x-bs-admin::button data-nvb-retry>
                        <x-bs-admin::icon name="ri-refresh" class="size-4" /><span>{{ __('admin.list.retry') }}</span>
                    </x-bs-admin::button>
                    <x-bs-admin::button variant="outline" color="neutral" data-nvb-stay>{{ __('admin.nav_loading.stay') }}</x-bs-admin::button>
                </div>
            </div>
        </div>
    </div>
@else
    <x-bs-admin::sr-live data-nvb-live
        data-opening="{{ __('admin.nav_loading.opening') }}"
        data-opening-named="{{ __('admin.nav_loading.opening_named') }}"
        data-slow="{{ __('admin.nav_loading.slow_live') }}" />
    <div class="nvb-bar" aria-hidden="true"></div>
@endif
