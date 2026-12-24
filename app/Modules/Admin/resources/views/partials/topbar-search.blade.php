{{--
    The top bar's search (design board 01), one part for the website admin and the platform console. From
    640px a field (up to 440px wide) whose «Kết quả nhanh» drop down under it; below 640px a magnifier in the
    right cluster (partials/topbar-search-trigger) opens the board's full-screen search, put at the end of the
    page, closed by Esc, ← or widening to 640px. admin-top-search.js.
    What each layout passes:
      $quickUrl      the quick results' address (JSON);
      $allUrl        the results page's address ('' when there is none);
      $placeholders  the field's hint, longest first (the longest that fits the field is shown);
      $hint          the drop-down's line with nothing typed;
      $words         the rows' own words, keyed as admin-search-quick.js reads them;
      $glyphs        the rows' tiles, kind => icon.
--}}
@php
    $searchText = $words + [
        // what the shared live region reads (the count found, «none», the lost answer), read by both lists
        'found' => __('admin.search_quick_found'), 'none' => __('admin.search_quick_none'), 'error' => __('admin.search_quick_error'),
        // the refused search's countdown line (one text for 1 second, one for the rest), read by both lists
        'wait' => [trans_choice('admin.search_quick_limit_text', 1, ['seconds' => 1]), trans_choice('admin.search_quick_limit_text', 2, ['seconds' => '__N__'])],
    ];
    // The rows' tile glyphs and the states' icons, drawn once for the drop-down and the phone list (<use>): each shared icon as a <symbol>.
    $searchGlyphs = collect($glyphs + ['loading' => 'ri-loader-4', 'offline' => 'ri-wifi-off', 'retry' => 'ri-refresh', 'wait' => 'ri-timer'])
        ->map(fn (string $icon, string $kind): string => (string) preg_replace(
            ['/^\s*<svg\b/', '/\s(?:class|aria-hidden)="[^"]*"/', '/<\/svg>\s*$/', '/>\s+</'],
            ['<symbol id="admin-search-ic-'.$kind.'"', '', '</symbol>', '><'],
            \Illuminate\Support\Facades\Blade::render('<x-bs-admin::icon :name="$icon" />', ['icon' => $icon]),
        ))->implode('');
@endphp
{{-- A link that starts opening another page closes the result list (bs-nav-start), as board 01 does. --}}
<div x-data="bsTopSearch" @keydown.escape="esc($event)" @bs-top-search-open.window="show()"
     @click.outside="drop = false; active = -1" @bs-nav-start.window="drop = false; active = -1"
     data-quick="{{ $quickUrl }}" data-all="{{ $allUrl }}" data-quick-text="{{ json_encode($searchText, JSON_UNESCAPED_UNICODE) }}"
     class="flex min-w-0 items-center max-sm:hidden sm:relative sm:flex-[0_1_440px]">
        <svg class="hidden" aria-hidden="true">{!! $searchGlyphs !!}</svg>
        <span class="relative block min-w-0 flex-1">
            <span class="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-topbar-search-placeholder">
                <x-bs-admin::icon name="search" class="size-4" />
            </span>
            <input type="search" x-ref="input" aria-label="{{ __('admin.search') }}" aria-keyshortcuts="Control+K Meta+K"
                   role="combobox" aria-autocomplete="list" aria-controls="admin-search-list" aria-expanded="false"
                   :aria-expanded="drop && status !== 'hint' ? 'true' : 'false'" :aria-activedescendant="drop && active >= 0 ? 'admin-search-list-' + active : null"
                   autocomplete="off" x-model="q" @input="typed()" @focus="focused()" @keydown="key($event)"
                   :data-kbd="q === '' ? '' : null" data-kbd
                   placeholder="{{ $placeholders[0] }}"
                   data-placeholders="{{ implode('|', $placeholders) }}"
                   class="admin-search-input field w-full rounded-lg border border-topbar-search-border bg-topbar-search ps-9 pe-3 text-topbar-search-fg placeholder:text-topbar-search-placeholder transition-colors focus:border-topbar-search-accent focus:bg-topbar-search-focus lg:data-kbd:[@media(hover:hover)_and_(pointer:fine)]:pe-16 any-pointer-coarse:pe-3">
            {{-- The board's key mark: in the empty field, from 1024px, on a desktop with a mouse. --}}
            <span aria-hidden="true" x-show="q === ''" x-text="kbdLabel"
                  class="admin-search-kbd pointer-events-none absolute end-2.5 top-1/2 hidden -translate-y-1/2 rounded border border-border-strong px-1.5 text-caption leading-[1.4] text-text-muted lg:[@media(hover:hover)_and_(pointer:fine)]:block any-pointer-coarse:!hidden">Ctrl K</span>
        </span>
        <div x-show="drop" x-cloak
             class="absolute start-0 top-[calc(100%+0.5rem)] z-[80] w-[min(26.25rem,calc(100vw-1rem))] overflow-hidden rounded-[0.625rem] border border-border bg-surface shadow-[0_12px_34px_rgb(30_32_37/0.22)]">
            @include('admin::partials.topbar-search-list', ['full' => false])
        </div>
        {{-- Below 640px: the board's full-screen search (← · the field · «Kết quả nhanh»). Shown by :class, not
             x-show: x-show paints on the next frame, after show() has already tried to put the cursor in the field. --}}
        <template x-teleport="body">
            <div role="dialog" aria-modal="true" aria-label="{{ __('admin.search') }}"
                 x-trap.noscroll.noautofocus="open" @keydown.escape="esc($event)" :class="open ? 'flex' : 'hidden'"
                 class="fixed inset-0 z-[230] flex-col bg-surface pt-[env(safe-area-inset-top)] sm:hidden">
                <div class="flex items-center gap-2 border-b border-border px-4 py-2">
                    <button type="button" @click="hide()" aria-label="{{ __('admin.search_close') }}" title="{{ __('admin.search_close') }}"
                            class="inline-flex size-hit shrink-0 items-center justify-center rounded-md text-text transition-colors hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text">
                        <x-bs-admin::icon name="ri-arrow-left" class="size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))]" />
                    </button>
                    <label class="flex h-hit min-w-0 flex-1 items-center gap-2 rounded border border-border-input bg-surface px-3 text-lead focus-ring-within focus-within:border-primary-text">
                        <x-bs-admin::icon name="ri-search" class="size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0 text-text-muted" />
                        <input type="search" x-ref="full" aria-label="{{ __('admin.search') }}" placeholder="{{ $placeholders[0] }}"
                               role="combobox" aria-autocomplete="list" aria-controls="admin-search-full" aria-expanded="false"
                               :aria-expanded="status !== 'idle' && status !== 'hint' ? 'true' : 'false'" :aria-activedescendant="active >= 0 ? 'admin-search-full-' + active : null"
                               autocomplete="off" x-model="q" @input="typed()" @keydown="key($event)"
                               class="min-w-0 flex-1 self-stretch border-0 bg-transparent p-0 text-text-strong placeholder:text-placeholder">
                    </label>
                </div>
                <div class="flex-1 overflow-y-auto pt-1.5 pb-[calc(1rem+env(safe-area-inset-bottom))]">
                    <div x-show="status !== 'idle' && status !== 'hint'">
                        @include('admin::partials.topbar-search-list', ['full' => true])
                    </div>
                </div>
            </div>
        </template>
</div>
