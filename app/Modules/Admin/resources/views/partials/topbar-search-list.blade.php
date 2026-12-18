{{--
    The top bar's «Kết quả nhanh» (design board 01), inside bsTopSearch (layouts/app.blade.php):
    $full = false: the drop-down under the field from 640px (uppercase heading, 30px tiles, the
    «Nhấn Enter để xem tất cả kết quả» foot when the results page exists);
    $full = true: the list of the phone's full-screen search (plain heading, 34px tiles, 52px rows).
    The rows are a listbox the field drives (aria-activedescendant): ↑ ↓ choose, Enter opens; a click
    opens the row's address (Ctrl/⌘/middle click: a new tab). Rows are text from the server (x-text); the
    tile glyphs and the states' icons are the layout's <symbol>s, drawn once for both lists.
    The board's other states, in place of the rows: the hints with nothing typed (the drop-down's only),
    «Đang tìm…» while the answer is awaited (role=status), and «Chưa tìm được — …» in the danger ink with
    its icon and «Thử lại» when the answer is lost (read out once, by the shared live region below, not by a second alert; the cursor goes back to the field),
    and «Tìm hơi nhanh — đợi một chút.» (role=status, the timer icon in the warn tone, no «Thử lại») when the server refused with 429: the
    seconds count down and the words are asked again by themselves (the countdown line is not read out each second).
--}}
@php
    $id = $full ? 'admin-search-full' : 'admin-search-list';
    $tile = $full ? 'size-[2.125rem] rounded-md' : 'size-[1.875rem] rounded-[0.4375rem]';
    $glyph = $full ? 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))]' : 'size-[min(1.5rem,calc(0.9375rem+var(--user-text-boost)))]';
    $pad = $full ? 'px-4' : 'px-[0.9375rem]';
    $quickText = ['found' => __('admin.search_quick_found'), 'none' => __('admin.search_quick_none'), 'error' => __('admin.search_quick_error')];
@endphp
<div id="{{ $id }}-head" @class([
    $pad, 'pt-2.5 pb-1.5 text-caption text-text-muted',
    'font-semibold' => $full,
    'font-bold uppercase tracking-[0.04em]' => ! $full,
])>{{ __('admin.search_quick') }}</div>
@unless ($full)
    <div x-show="status === 'hint'" class="{{ $pad }} pt-1.5 pb-3 text-small/[1.5] text-text-muted">{{ __('admin.search_quick_hint') }}</div>
@endunless
<div x-show="status === 'loading'" role="status" aria-live="polite" @class([$pad, 'flex items-center gap-2.5 pt-2.5 pb-3.5 text-small text-text-muted'])>
    <svg class="size-5 size-[1.25em] shrink-0 animate-spin motion-reduce:animate-none" aria-hidden="true"><use href="#admin-search-ic-loading"></use></svg>{{ __('admin.search_page.searching') }}
</div>
<div x-show="status === 'error'" @class([$pad, 'flex flex-wrap items-center gap-x-3 gap-y-2 pt-2 pb-3 text-small text-danger-text'])>
    <svg class="size-5 size-[1.25em] shrink-0" aria-hidden="true"><use href="#admin-search-ic-offline"></use></svg>
    <span class="min-w-0 flex-[1_1_11.25rem]">{{ __('admin.search_quick_error') }}</span>
    <x-bs-admin::button variant="outline" color="secondary" x-on:mousedown.prevent="" x-on:click="retry()" x-on:keydown.tab="retryTab($event)">
        <svg class="size-5 size-ic" aria-hidden="true"><use href="#admin-search-ic-retry"></use></svg><span>{{ __('admin.search_page.retry') }}</span>
    </x-bs-admin::button>
</div>
<div x-show="status === 'limit'" role="status" data-ks-state="quick-limit" @class([$pad, 'flex flex-wrap items-center gap-x-3 gap-y-2 pt-2 pb-3 text-small text-text'])>
    <svg class="size-5 size-[1.25em] shrink-0 text-warning-text" aria-hidden="true"><use href="#admin-search-ic-wait"></use></svg>
    <span class="min-w-0 flex-[1_1_11.25rem]"><b class="font-bold text-text-strong">{{ __('admin.search_quick_limit_title') }}</b> <span aria-live="off" x-text="String((text.wait || [])[wait === 1 ? 0 : 1] || '').replace('__N__', wait)"></span></span>
</div>
<div id="{{ $id }}" role="listbox" aria-labelledby="{{ $id }}-head" x-show="status === 'done' && rows.length > 0">
    <template x-for="(r, i) in rows" :key="r.id + r.url">
        <a role="option" tabindex="-1" :id="'{{ $id }}-' + i" :href="r.url" :aria-selected="active === i ? 'true' : 'false'"
           @mousedown.prevent @click="pick($event, r)"
           :class="active === i && 'bg-surface-hover outline-2 -outline-offset-2 outline-primary-text'"
           @class([
               'flex w-full items-center text-start transition-colors hover:bg-surface-hover',
               $pad,
               'min-h-[3.25rem] gap-3 py-2' => $full,
               'gap-[0.6875rem] py-[0.5625rem]' => ! $full,
           ])>
            <span class="{{ $tile }} inline-flex shrink-0 items-center justify-center"
                  :class="{ 'bg-primary-soft text-primary-text': r.tone === 'primary', 'bg-success-soft text-success-text': r.tone === 'success', 'bg-info-soft text-info-text': r.tone === 'info' }">
                <svg class="{{ $glyph }}" aria-hidden="true"><use :href="'#admin-search-ic-' + r.icon"></use></svg>
            </span>
            <span class="flex min-w-0 flex-col">
                <span x-text="r.title" @class(['font-medium break-words text-text-strong', 'text-body/[1.35]' => $full, 'text-small/[1.3]' => ! $full])></span>
                <span x-text="r.kind" @class(['break-words text-text-muted', 'text-caption/[1.35]' => $full, 'text-caption/[1.3]' => ! $full])></span>
            </span>
        </a>
    </template>
</div>
<div x-show="status === 'done' && rows.length === 0" class="{{ $pad }} py-2.5 text-small text-text-muted">{{ __('admin.search_quick_none') }}</div>
<x-bs-admin::sr-live x-text="status === 'done' ? (rows.length ? {{ Js::from($quickText['found']) }}.replace(':count', rows.length) : {{ Js::from($quickText['none']) }}) : (status === 'error' ? {{ Js::from($quickText['error']) }} : '')" />
@unless ($full)
    <button type="button" tabindex="-1" x-show="allUrl" @mousedown.prevent @click="all()"
            class="flex min-h-10 w-full items-center gap-1.5 border-t border-border px-[0.9375rem] py-[0.5625rem] text-start text-caption text-text-muted transition-colors hover:bg-surface-hover">
        <x-bs-admin::icon name="ri-corner-down-left" class="size-[1em] shrink-0" />{{ __('admin.search_quick_all') }}
    </button>
@endunless
