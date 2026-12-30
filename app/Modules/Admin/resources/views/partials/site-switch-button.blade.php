{{--
    One button of the website switcher (design board 01, «Bộ chuyển website»), drawn only for who has another website
    to go to ($siteSwitch, MemberWebsites::button()). The frame holds one for each place, and admin-site-switcher.css
    shows the one that belongs to the menu's layout and the width. All open the one panel (site-switch-panel) through
    bsSiteButton (resources/js/admin-site-switcher.js, started by the shared lazy loader); until that part has loaded,
    a press after a lost download tries again.

    - $look: `full` (mark, name, address), `tile` (the mark alone), `compact` (mark and name);
    - $place: the classes that say where it stands and when it shows.
--}}
@php
    $tip = __('admin.site_switch.tip', ['name' => $siteSwitch['name']]);
    $initials = \App\Modules\Admin\Support\DisplayName::initials($siteSwitch['name']);
@endphp
<div class="{{ $place }}" x-ignore data-bs-lazy="bsSiteButton" x-data="bsSiteButton">
    <button type="button" data-bs-lazy-retry x-on:click="toggle($el)" aria-haspopup="dialog" aria-controls="bs-site-panel"
            aria-expanded="false" x-bind:aria-expanded="open ? 'true' : 'false'"
            aria-label="{{ $tip }}" title="{{ $look === 'full' ? $siteSwitch['name'] : $tip }}"
            @class(['site-switch', 'site-mark' => $look === 'tile', 'site-switch-tile' => $look === 'tile', 'site-switch-block' => $look === 'full', 'site-switch-named' => $look === 'compact'])
            @if ($look === 'tile') data-tone="{{ $siteSwitch['tone'] }}" @endif>
        @if ($look === 'tile')
            {{ $initials }}
        @else
            <span class="site-mark size-8 text-caption" data-tone="{{ $siteSwitch['tone'] }}" aria-hidden="true">{{ $initials }}</span>
            @if ($look === 'full')
                <span class="flex min-w-0 flex-1 flex-col items-start leading-snug">
                    <span class="site-switch-name max-w-full text-small font-semibold">{{ $siteSwitch['name'] }}</span>
                    <span class="site-switch-domain max-w-full text-caption">{{ \App\Modules\Tenancy\Domains\DomainName::display($siteSwitch['domain']) }}</span>
                </span>
                <x-bs-admin::icon name="ri-expand-up-down" class="size-4 shrink-0" />
            @else
                <span class="min-w-0 wrap-break-word text-start text-small font-semibold leading-snug">{{ $siteSwitch['name'] }}</span>
            @endif
        @endif
    </button>
</div>
