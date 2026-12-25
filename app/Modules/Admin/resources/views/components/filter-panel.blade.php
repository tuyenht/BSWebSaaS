@props([
    'sections' => [],
    'active' => 0,
    'activeNarrow' => null,
    'results' => null,
    'clear' => null,
    'clearCloses' => false,
    'label' => null,
    'splitAt' => null,
    'opens' => 'dropdown',
    'tally' => null,
    'look' => 'pill',
    'rowFrom' => 'screen',
    'showChoice' => null,
])
@php
    // The filters of a record list (canvas [data-lf] / .lf-* / .ql-pop, K69 + K46), two surfaces from one list of sections:
    // - From 900px (K69 moved it from 1024, as board 05 draws it): one light button per section (icon + name + ▾; tinted pill, outlined in the accent colour while it
    //   filters or is open), each opening that section's own small panel.
    //   They stand on one line with the search and the Sort / Cột buttons: the ones with no room left (from the last one,
    //   in `rank` order) go into the one button, which then shows as «Lọc thêm»; with room for all it is not there.
    //   resources/js/admin-list-tools.js measures it, after every live update and whenever a size changes.
    // - Below 900px: one "Lọc" button (with how many conditions are on) opening the Filter sheet from the bottom of the
    //   screen (on most lists a dropdown panel under the button instead: $opens): "Bộ lọc" + ✕, every section,
    //   [Bỏ lọc] [Xem N …]. Status groups come first when the list has them (they
    //   live here below 900px), "Hiện trên thẻ" last. The sheet has two columns when the screen is at least 29 body-text
    //   widths wide: on the left one button per section saying in words what it is set to ("Ảnh, Tài liệu PDF"; nothing
    //   chosen → "Tất cả", dimmed); a tap scrolls the right column to that section. One column: each section's heading
    //   carries its value (": Bản nháp", " · 2 đã chọn").
    //
    // $sections: list<array{key: string, label: string, model: string, multiple?: bool, icon?: string|null,
    //            value?: string|list<string>|null, default?: string|null,
    //            sheet?: bool, class?: string, reset?: string, options: list<array{value: string, label: string, count?: int|string|null}>}> (a text count is shown as given)
    //            value is the host property's current value, so every re-render says what is chosen; a one-choice section
    //            filters when its value differs from default (its first option unless given).
    //            sheet: the section lives in the Filter sheet only, never as a button of its own (the status groups,
    //            which have their own row from 900px; "Hiện trên thẻ"). class: added to the section and its jump
    //            button in the sheet, and to its own button from 900px, to show it only at some widths (the groups:
    //            `min-[900px]:hidden`; the media library's «Thư mục» while its folder column is hidden).
    //            rank: the section's place on the row (lowest first; the sheet keeps the order given).
    //            short: a shorter name for the section's button on the row; its panel, and the sheet, keep the full label.
    //            toggle: array{call: string, on: bool, label: string} — an on/off filter in place of options: a pressed
    //            button on the row and a checkbox row in the sheet, the first running the host's
    //            public method `call`, the second bound to its property `model`.
    //            keep_empty: also offer the options with nothing in them (a place to go to, such as a folder). Otherwise
    //            an option whose count is 0 is left out unless it is chosen (Support\FilterChoices); the status groups
    //            (sheet) always show in full.
    //            action: array{label: string, icon: string, call: string} — one row under the section's options in the
    //            sheet only, in the accent colour, that closes the sheet and runs the host's public method `call` (the
    //            media library's «Quản lý thư mục»).
    //            reset: the host's public method that clears this section alone. It adds a footer to the section's own panel
    //            from 900px: [Bỏ chọn] [$results], so the panel closes with the count of what it found.
    // $active: how many conditions are on (shown on the Lọc button and in its name).
    // $activeNarrow: the count below 900px when it differs — a list whose status groups have their own row from 900
    //            and live in the sheet below adds a chosen group there only (canvas fN / fNm). The button shows
    //            and is named by the count of its width; its tint follows $active.
    // $splitAt: array{wide?: string, narrow?: string, one?: string, sections?: string} — wide / narrow: the classes that
    //            hide the wide / the narrow count, when the two part at another width than the 900px screen (the media
    //            library's folder column, a container width). one / sections: classes that also show the one «Lọc» button
    //            and hide the section buttons from 900px, where the list is too narrow for them (the leads list beside
    //            the lead being read, board 16): there the «Lọc» button opens its sections as a panel under it, not
    //            as a sheet from the bottom — no dimmed page, no title row, one column, the footer as below.
    // $opens: what the «Lọc» button opens below 900, as the list's board draws it — 'dropdown' (default, most boards):
    //            its sections as a panel under the button at every width (as for $splitAt['one']), hung from the end
    //            of the list's tool row and never wider than it. 'sheet' (posts, pages, products, the media library):
    //            the Filter sheet from the bottom, two columns when wide enough.
    // $tally: the host's public bool that asks for the groups' own counts — a list whose counts cost a pass over its
    //            rows reads them only while the Filter sheet or a section's panel is open (the media library). Opening
    //            one turns it on (one request); once none is open it turns off with no request of its own, so the next
    //            page turn or drawer reads no counts. Without it the counts come with every render, as before.
    // $results: the footer button text, e.g. "Xem 12 dòng" — filters apply as they change, so it only closes the sheet.
    // $clear: the host's public method that resets every filter (shown when $active > 0).
    // $clearCloses: also close the sheet on [Bỏ lọc] (off by default; the lists whose board closes it turn it on).
    // $look: how the section buttons from 900px are drawn — 'pill' (default: the tinted round pill) or 'outline' (the
    //            board's plain .sx-btn, as board 15 draws «Liên hệ đã nhận»: slightly rounded corners, the field edge on
    //            the card fill, a light grey on hover). Either way a section that filters, or whose panel is open, is
    //            outlined in the accent colour, and the «Lọc» button below 900 stays a pill.
    // $rowFrom: the width the section buttons stand on the row from — 'screen' (default: a 900px screen) or 'list' (a list
    //            at least 40rem wide, measured on the host's @container/lt, as boards 05 and 08 draw it) or 'always' (every width).
    // $showChoice: off (null) by default. A text, e.g. «mọi thể loại»: a single-choice section's button then reads the
    //            chosen option's label (else the section's label) on one line up to 9em, cut with «…» only when it
    //            is longer (board 17), and its name says «<section>: <chosen option, or this text when none is chosen>».
    //
    // Keyboard: opening focuses the first option; Esc or a click outside closes and focus returns to the button; Tab
    // stays inside the sheet.
    $label ??= __('admin.list.filter');
    $name = $active > 0 ? __('admin.list.filter_active', ['n' => $active]) : $label;
    $narrow = $activeNarrow ?? $active;
    $nameNarrow = $narrow > 0 ? __('admin.list.filter_active', ['n' => $narrow]) : $label;
    $split = $narrow !== $active;
    $hideWide = $splitAt['wide'] ?? 'max-[899.98px]:hidden';
    $hideNarrow = $splitAt['narrow'] ?? 'min-[900px]:hidden';
    $oneAt = $splitAt['one'] ?? null;
    // the width from which the «Lọc» button opens a panel under it rather than the sheet
    $panelFrom = $opens === 'sheet' ? 900 : 0;
    $badge = 'inline-flex min-w-5 items-center justify-center rounded-full bg-primary px-1.5 text-caption font-bold leading-5 text-white';
    // stable across renders: a live update that renamed the radio groups could drop the checked state and focus
    $uid = substr(md5(implode('|', array_map(fn (array $s): string => $s['key'].':'.$s['model'], $sections))), 0, 8);
    $panelId = 'lf-'.$uid;
    // the JS of tally(on): on as a panel or the sheet opens; off once none of this list's is open (checked after the
    // click that may open another one has run)
    $tallyJs = $tally === null ? '' : "if (on) { if (! this.\$wire.{$tally}) this.\$wire.\$set('{$tally}', true); return; }"
        ." setTimeout(() => { const host = this.\$root.closest('.list-filters'); if (host && ! [...host.querySelectorAll('[data-lf-host]')].some((el) => window.Alpine.\$data(el).open)) this.\$wire.\$set('{$tally}', false, false); });";
    $fmt = fn (int $n): string => \Illuminate\Support\Number::format($n, locale: app()->getLocale());
    $moreLabel = __('admin.list.filter_more');
    // the buttons' turning point: the host's list width, or the screen's
    // 'always': the section buttons stand on the row at every width and the «Lọc» button never shows (a narrow column such as the review inbox's)
    $secAt = match ($rowFrom) {'list' => 'hidden @min-[40rem]/lt:block', 'always' => 'block', default => 'hidden min-[900px]:block'};
    $oneOff = match ($rowFrom) {'list' => '@min-[40rem]/lt:hidden', 'always' => 'hidden', default => 'min-[900px]:hidden'};
    $view = [];
    foreach ($sections as $section) {
        if ($section['toggle'] ?? null) {
            $view[] = $section + ['multiple' => true, 'on' => $section['toggle']['on'], 'all' => ! $section['toggle']['on'], 'options' => [],
                'summary' => $section['toggle']['on'] ? $section['toggle']['label'] : __('admin.list.all'), 'suffix' => ''];

            continue;
        }
        $multiple = $section['multiple'] ?? false;
        $value = $section['value'] ?? null;
        $default = (string) ($section['default'] ?? ($multiple ? '' : ($section['options'][0]['value'] ?? '')));
        $chosen = array_map('strval', is_array($value) ? $value : ($value === null || $value === '' ? [] : [$value]));
        if (! $multiple && $chosen === []) {
            $chosen = [$default];
        }
        if (! ($section['sheet'] ?? false) && ! ($section['keep_empty'] ?? false)) {
            $left = \App\Modules\Admin\Support\FilterChoices::withResults($section['options'], [...$chosen, $multiple ? null : $default]);
            // with nothing left to offer it keeps them all: a section never empties, or goes, under the member's hand
            $section['options'] = $left === [] ? $section['options'] : $left;
        }
        // a chosen value missing from the options (a stale link, a removed tag) is still named, by its raw value
        $optionLabels = array_column($section['options'], 'label', 'value');
        $labels = array_values(array_filter(array_map(
            fn (string $v): string => (string) ($optionLabels[$v] ?? $v),
            $chosen,
        ), fn (string $l): bool => $l !== ''));
        $view[] = $section + [
            'multiple' => $multiple,
            'on' => $multiple ? $chosen !== [] : $chosen[0] !== $default,
            'all' => $multiple && $labels === [],
            'summary' => match (true) {
                ! $multiple => $labels[0] ?? '',
                $labels === [] => __('admin.list.all'),
                count($labels) <= 4 => implode(', ', $labels),
                default => __('admin.list.and_more', ['list' => implode(', ', array_slice($labels, 0, 3)), 'n' => $fmt(count($labels) - 3)]),
            },
            'suffix' => match (true) {
                ! $multiple => $labels !== [] ? ': '.$labels[0] : '',
                $labels === [] => '',
                default => ' · '.__('admin.list.n_selected', ['n' => $fmt(count($labels))]),
            },
        ];
    }
    $onRow = array_filter($view, fn (array $s): bool => ! ($s['sheet'] ?? false));
    usort($onRow, fn (array $a, array $b): int => ($a['rank'] ?? 50) <=> ($b['rank'] ?? 50));
    $pill = 'hit-area group inline-flex min-h-control items-center gap-1.5 rounded-full border px-3.5 text-body font-medium transition-colors any-pointer-coarse:min-h-hit aria-expanded:border-primary-text aria-expanded:bg-primary/12 aria-expanded:text-primary-text';
    $pillState = fn (bool $on): string => $on ? 'border-primary-text bg-primary/12 text-primary-text' : 'border-transparent bg-primary/7 text-text hover:bg-primary/12';
    $outline = $look === 'outline';
    $secPill = $outline ? str_replace(' rounded-full ', ' rounded ', $pill) : $pill;
    $secState = fn (bool $on): string => $outline && ! $on ? 'border-border-input bg-surface text-text hover:bg-surface-hover hover:text-text-strong' : $pillState($on);
    $pillIcon = fn (bool $on): string => 'size-4 shrink-0 group-aria-expanded:text-primary-text '.($on ? 'text-primary-text' : 'text-text-muted');
@endphp
<div {{ $attributes->merge(['class' => 'list-filters flex min-w-0 shrink-0 flex-wrap items-center gap-2', 'data-row-from' => $oneAt === null ? $rowFrom : 'split']) }}
     x-data="{
         stopMorph: null,
         ro: null,
         fit() { window.bsListTools?.fit(this.$root); },
         // the row's own room, and each button: a larger text size widens the buttons without changing the row
         watch() { this.ro ??= new ResizeObserver(() => this.fit()); this.ro.disconnect(); [this.$root.parentElement, this.$root, ...this.$root.children].forEach((el) => this.ro.observe(el)); },
         destroy() { this.stopMorph?.(); this.ro?.disconnect(); },
     }"
     x-init="$nextTick(() => { watch(); fit(); }); try { stopMorph = $wire.interceptMessage(({ onSuccess }) => onSuccess(({ onMorphed }) => onMorphed(() => { watch(); fit(); }))); } catch (e) {}">
    @foreach ($onRow as $section)
        @if ($section['toggle'] ?? null)
            <div wire:key="{{ $panelId }}-btn-{{ $section['key'] }}" class="relative shrink-0 {{ $secAt }} {{ trim($section['class'] ?? '') }}" data-guide="{{ $section['key'] }}" data-lf-sec x-data="{ open: false }">
                <button type="button" data-fsec="{{ $section['key'] }}" data-act="{{ $section['on'] ? '1' : '0' }}" aria-pressed="{{ $section['on'] ? 'true' : 'false' }}"
                        wire:click="{{ $section['toggle']['call'] }}" class="{{ $secPill }} {{ $secState($section['on']) }}">
                    @if ($section['icon'] ?? null)
                        <x-bs-admin::icon :name="$section['icon']" class="{{ $pillIcon($section['on']) }}" />
                    @endif
                    <span>{{ $section['toggle']['label'] }}</span>
                </button>
            </div>
            @continue
        @endif
        {{-- data-guide: a screen's guide step «Lọc» points at the first one shown (below 900, the «Lọc» button) --}}
        <div wire:key="{{ $panelId }}-btn-{{ $section['key'] }}" class="relative shrink-0 {{ $secAt }} {{ trim(($section['class'] ?? '').' '.($splitAt['sections'] ?? '')) }}" data-guide="filter-button" data-lf-host data-lf-sec
             x-data="{
                 open: false,
                 tally(on) { {{ $tallyJs }} },
                 show() { this.open = true; this.tally(true); this.whenShown(() => { this.place(); (this.$refs.panel.querySelector('input:checked') || this.$refs.panel.querySelector('input'))?.focus(); }); },
                 hide(back = true) { if (! this.open) return; this.open = false; this.tally(false); if (back) this.$refs.button.focus(); this.$nextTick(() => {
                     const row = this.$root.closest('.list-filters');
                     window.bsListTools?.fit(row);
                     // the row may have moved this button into «Lọc thêm»: the focus goes there, never to the page
                     if (back && ! this.$refs.button.getClientRects().length) row?.querySelector('[data-lf]')?.focus();
                 }); },
                 // x-show reveals the panel a moment after open turns true, so wait until it is on screen
                 whenShown(fn, tries = 20) { this.$refs.panel.getClientRects().length || ! tries ? fn() : setTimeout(() => this.whenShown(fn, tries - 1), 16); },
                 place() { window.bsListTools?.place(this.$refs.panel); },
             }"
             @resize.window="open && (! $refs.button.getClientRects().length ? hide(false) : place())"
             @keydown.escape.prevent.stop="hide()"
             @click.outside="hide(false)"
             @focusout="if ($event.relatedTarget && ! $root.contains($event.relatedTarget)) hide(false)">
            <button type="button" x-ref="button" data-fsec="{{ $section['key'] }}" data-act="{{ $section['on'] ? '1' : '0' }}"
                    @click="open ? hide() : show()"
                    :aria-expanded="open ? 'true' : 'false'" aria-controls="lfs-{{ $uid }}-{{ $section['key'] }}"
                    @if ($showChoice !== null && ! $section['multiple']) aria-label="{{ $section['label'].': '.($section['on'] ? $section['summary'] : $showChoice) }}" @elseif (($section['short'] ?? $section['label']) !== $section['label']) title="{{ $section['label'] }}" @endif
                    class="{{ $secPill }} {{ $secState($section['on']) }}">
                @if ($section['icon'] ?? null)
                    <x-bs-admin::icon :name="$section['icon']" class="{{ $pillIcon($section['on']) }}" />
                @endif
                @if ($showChoice !== null && ! $section['multiple'])
                    <span class="max-w-[9em] truncate">{{ $section['on'] ? $section['summary'] : ($section['short'] ?? $section['label']) }}</span>
                @else
                    <span>{{ $section['short'] ?? $section['label'] }}</span>
                @endif
                <x-bs-admin::icon name="chevron-down" class="{{ $pillIcon($section['on']) }}" />
            </button>
            <div x-show="open" x-cloak x-ref="panel" data-lf-pop id="lfs-{{ $uid }}-{{ $section['key'] }}" role="group" aria-label="{{ $section['label'] }}"
                 class="absolute start-0 top-full z-60 mt-1.5 flex max-h-[min(31rem,calc(100dvh-1.5rem))] w-max min-w-60 max-w-[min(20rem,calc(100vw-2rem))] flex-col rounded-md border border-border bg-surface py-1 shadow-lg">
                <p class="m-0 flex flex-wrap items-baseline gap-x-2 px-4 pb-1 pt-2.5 text-small font-semibold text-text-strong">
                    <span>{{ $section['label'] }}</span>
                    <span class="font-normal text-text-muted">{{ __($section['multiple'] ? 'admin.list.choose_many' : 'admin.list.choose_one') }}</span>
                </p>
                <div class="list-pop-scroll max-h-[min(25rem,60vh)] min-h-0 overflow-y-auto overscroll-contain py-0.5">
                    <x-bs-admin::filter-options :section="$section" :name="'lfs-'.$uid.'-'.$section['key']" />
                </div>
                @if ($section['reset'] ?? null)
                    <div class="flex shrink-0 items-center gap-2 border-t border-border px-3 pb-1 pt-2">
                        <x-bs-admin::button size="sm" variant="ghost" color="secondary" class="shrink-0 whitespace-nowrap" wire:click="{{ $section['reset'] }}" :disabled="! $section['on']">{{ __('admin.list.reset_section') }}</x-bs-admin::button>
                        <x-bs-admin::button size="sm" class="flex-1 whitespace-nowrap" @click="hide()">{{ $results ?? __('admin.list.close_filters') }}</x-bs-admin::button>
                    </div>
                @endif
            </div>
        </div>
    @endforeach

    <div class="{{ trim('relative shrink-0 '.$oneOff.' '.($oneAt ?? '')) }}" data-guide="filter-button" data-lf-host data-lf-one
         x-data="{
             open: false, cols: 1, cur: null, pin: null, prog: 0, wide: false,
             tally(on) { {{ $tallyJs }} },
             // two columns once the screen is at least 29 body-text widths wide; decided on opening and on resize only
             // from 900 a panel under the button, nothing held: two columns for a list whose board draws the sheet, else one
             decide() { const fs = parseFloat(getComputedStyle(this.$refs.panel).fontSize) || 14; this.wide = {{ $panelFrom === 0 ? 'true' : "window.matchMedia('(min-width: 900px)').matches" }}; this.cols = {{ $panelFrom === 0 ? 'false' : 'true' }} && window.innerWidth / fs >= 29 ? 2 : 1; },
             place() { window.bsListTools?.place(this.$refs.panel); },
             show() { this.decide(); this.open = true; this.tally(true); this.whenShown(() => { this.place(); this.mark(); this.focusables().find((el) => this.$refs.scroll.contains(el))?.focus(); }); },
             hide(back = true) { if (! this.open) return; this.open = false; this.tally(false); if (back) this.$refs.button.focus(); },
             // x-show reveals the sheet a moment after open turns true, so wait until it is on screen
             whenShown(fn, tries = 20) { this.$refs.panel.getClientRects().length || ! tries ? fn() : setTimeout(() => this.whenShown(fn, tries - 1), 16); },
             // only the sections shown at this width (one may be hidden by its own class); the block is measured, not its
             // heading: a heading held at the top while its section scrolls reports where it is held, not its place
             secs() { return [...this.$refs.scroll.querySelectorAll('[data-fsheet]')].filter((s) => s.getClientRects().length); },
             go(k) { const sec = this.secs().find((el) => el.dataset.fsheet === k), s = this.$refs.scroll; if (! sec) return; this.prog = Date.now(); this.pin = k; s.scrollTop = Math.max(0, sec.getBoundingClientRect().top - s.getBoundingClientRect().top + s.scrollTop); sec.querySelector('[data-sec]').focus({ preventScroll: true }); this.cur = k; },
             // the current section is the last whose block has passed the top of the right column; a section reached by a
             // tap stays current until the user scrolls, since the last ones cannot scroll up to the top
             mark() { if (Date.now() - this.prog > 250) this.pin = null; if (this.pin !== null) { this.cur = this.pin; return; } const top = this.$refs.scroll.getBoundingClientRect().top + 12, all = this.secs(); let c = all[0]?.dataset.fsheet ?? null; all.forEach((s) => { if (s.getBoundingClientRect().top <= top) c = s.dataset.fsheet; }); this.cur = c; },
             focusables() { return [...this.$refs.panel.querySelectorAll('input:not([disabled]),button:not([disabled])')].filter((el) => el.getClientRects().length && ! (el.type === 'radio' && ! el.checked && this.$refs.panel.querySelector(`input[type=radio][name='${CSS.escape(el.name)}']:checked`))); },
             trap(e) { const f = this.focusables(); if (! f.length) return; const first = f[0], last = f[f.length - 1]; if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); } else if (! e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); } },
         }"
         @keydown.escape.prevent.stop="hide()"
         @click.outside="wide && hide(false)"
         @focusout="wide && $event.relatedTarget && ! $root.contains($event.relatedTarget) && hide(false)"
         @resize.window="open && (! $refs.button.getClientRects().length ? hide(false) : (decide(), place()))">
        <button type="button" x-ref="button" data-lf
                @click="open ? hide() : show()"
                :aria-expanded="open ? 'true' : 'false'" aria-controls="{{ $panelId }}"
                @unless ($split) aria-label="{{ $name }}" title="{{ $name }}" data-name="{{ $name }}" data-title="{{ $name }}" @else title="{{ $label }}" data-title="{{ $label }}" @endunless
                data-more="{{ $moreLabel }}" data-more-on="{{ __('admin.list.filter_more_active') }}"
                class="{{ $pill }} {{ $pillState($active > 0) }}">
            <x-bs-admin::icon name="ri-filter-3" class="{{ $pillIcon($active > 0) }}" />
            @unless ($split)
                <span data-lf-text data-lf-t="one">{{ $label }}</span><span data-lf-text data-lf-t="more">{{ $moreLabel }}</span>
                @if ($active > 0)
                    <span data-lf-n class="{{ $badge }}">{{ $active }}</span>
                @endif
            @else
                {{-- two counts: the name is the hidden text of the width in force (one of the two is display: none) --}}
                <span data-lf-text data-lf-t="one" aria-hidden="true">{{ $label }}</span><span data-lf-text data-lf-t="more" aria-hidden="true">{{ $moreLabel }}</span>
                <span class="sr-only {{ $hideWide }}">{{ $name }}</span>
                <span class="sr-only {{ $hideNarrow }}">{{ $nameNarrow }}</span>
                @if ($active > 0)
                    <span data-lf-count data-lf-n class="{{ $badge }} {{ $hideWide }}" aria-hidden="true">{{ $active }}</span>
                @endif
                @if ($narrow > 0)
                    <span data-lf-count-narrow data-lf-n class="{{ $badge }} {{ $hideNarrow }}" aria-hidden="true">{{ $narrow }}</span>
                @endif
            @endunless
        </button>

        @if ($panelFrom !== 0)
            <div x-show="open" x-cloak @click="hide()" class="fixed inset-0 z-60 bg-[rgb(15_18_30/0.45)] min-[900px]:hidden" aria-hidden="true"></div>
        @endif
        <div x-show="open" x-cloak x-ref="panel" data-lf-pop id="{{ $panelId }}"
             role="dialog" aria-modal="{{ $panelFrom === 0 ? 'false' : 'true' }}" :aria-modal="wide ? 'false' : 'true'" aria-labelledby="{{ $panelId }}-t"
             @keydown.tab="wide || trap($event)"
             @class([
                 'z-60 flex flex-col border-border bg-surface text-body shadow-lg',
                 'absolute end-0 top-full mt-1.5 max-h-[min(27.5rem,70vh)] w-[min(22.5rem,calc(100vw-2rem))] rounded-md border' => $panelFrom === 0,
                 'fixed inset-x-0 bottom-0 max-h-[75dvh] rounded-t-xl border-t' => $panelFrom !== 0,
                 'min-[900px]:absolute min-[900px]:inset-x-auto min-[900px]:bottom-auto min-[900px]:end-0 min-[900px]:top-full min-[900px]:mt-1.5 min-[900px]:max-h-[min(38.75rem,calc(100dvh-8.75rem))] min-[900px]:w-[min(33.75rem,calc(100vw-3rem))] min-[900px]:rounded-md min-[900px]:border' => $panelFrom === 900,
             ])>
            <div @class([
                'flex shrink-0 items-center gap-2 border-b border-border py-1 pe-1 ps-3.5',
                'hidden' => $panelFrom === 0,
                'min-[900px]:hidden' => $panelFrom === 900,
            ])>
                <p id="{{ $panelId }}-t" class="m-0 min-w-0 flex-1 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">{{ __('admin.list.filter_panel_title') }}</p>
                <button type="button" @click="hide()"
                        aria-label="{{ __('admin.list.close_filter_panel') }}" title="{{ __('admin.list.close_filter_panel') }}"
                        class="inline-flex size-hit shrink-0 items-center justify-center rounded text-text-muted hover:bg-surface-hover hover:text-text-strong">
                    <x-bs-admin::icon name="ri-close" class="size-5" />
                </button>
            </div>
            <div class="flex min-h-0 flex-1">
                <nav x-show="cols === 2" aria-label="{{ __('admin.list.filter_sections') }}"
                     class="list-pop-scroll flex w-[min(16em,36%)] shrink-0 flex-col gap-0.5 overflow-y-auto overflow-x-hidden overscroll-contain border-e border-border bg-surface-muted p-2">
                    @foreach ($view as $section)
                        @php $jump = \Illuminate\Support\Js::from($section['key']); @endphp
                        <button type="button" wire:key="{{ $panelId }}-nav-{{ $section['key'] }}" @click="go({{ $jump }})" :aria-current="cur === {{ $jump }} ? 'true' : null"
                                aria-label="{{ __('admin.list.go_to_section', ['name' => $section['label']]) }}{{ $section['summary'] !== '' ? ': '.$section['summary'] : '' }}"
                                class="group flex min-h-hit w-full shrink-0 flex-col items-start justify-center gap-0.5 rounded px-3 py-2 text-start transition-colors hover:bg-surface-hover aria-[current=true]:bg-primary/10 aria-[current=true]:font-semibold aria-[current=true]:text-primary-text {{ $section['class'] ?? '' }}">
                            {{-- a section that filters carries an accent dot and its value in bold, so it reads as on without opening it --}}
                            <span class="min-w-0 max-w-full [overflow-wrap:anywhere]">{{ $section['label'] }}@if ($section['on'])<span data-on aria-hidden="true" class="ms-1.5 inline-block size-2 rounded-full bg-primary-text align-[0.125em]"></span>@endif</span>
                            @if ($section['summary'] !== '')
                                <span @if ($section['all']) data-all @endif @class([
                                    'min-w-0 max-w-full text-small [overflow-wrap:anywhere] group-aria-[current=true]:text-primary-text',
                                    'font-semibold' => $section['on'],
                                    'font-normal' => ! $section['on'],
                                    'text-text-muted' => $section['all'],
                                    'text-text' => ! $section['all'],
                                ])>{{ $section['summary'] }}</span>
                            @endif
                        </button>
                    @endforeach
                </nav>
                <div x-ref="scroll" @scroll.passive="mark()" class="list-pop-scroll min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain pb-1">
                    @foreach ($view as $section)
                        {{-- the divider sits on a wrapper: a fieldset's own top border is cut by its legend --}}
                        {{-- the divider sits under each section but the last, so a first section hidden at this width leaves none on top --}}
                        <div wire:key="{{ $panelId }}-sheet-{{ $section['key'] }}" class="border-border [&:not(:last-child)]:border-b {{ $section['class'] ?? '' }}" data-fsheet="{{ $section['key'] }}" @if ($section['sheet'] ?? false) data-lf-only @endif>
                        <div role="group" aria-labelledby="{{ $panelId }}-s-{{ $section['key'] }}" class="min-w-0 pb-2">
                            <p id="{{ $panelId }}-s-{{ $section['key'] }}" data-sec="{{ $section['key'] }}" tabindex="-1" class="sticky top-0 z-1 m-0 flex flex-wrap items-baseline gap-x-2 bg-surface px-4 pb-1.5 pt-2.5 text-small font-semibold text-text-strong">
                                <span>{{ $section['label'] }}@if ($section['suffix'] !== '')<span x-show="cols === 1" class="font-normal">{{ $section['suffix'] }}</span>@endif</span>
                                @unless ($section['toggle'] ?? null)
                                    <span class="font-normal text-text-muted">{{ __($section['multiple'] ? 'admin.list.choose_many' : 'admin.list.choose_one') }}</span>
                                @endunless
                            </p>
                            @if ($section['toggle'] ?? null)
                                <label class="flex min-h-menu-row cursor-pointer items-center gap-2.5 px-4 py-1.5 text-body text-text hover:bg-surface-hover has-checked:font-bold any-pointer-coarse:min-h-menu-row-touch">
                                    <input type="checkbox" wire:model.live="{{ $section['model'] }}" @checked($section['on']) class="size-4.5 shrink-0 accent-primary-text">
                                    <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ $section['toggle']['label'] }}</span>
                                </label>
                            @else
                                <x-bs-admin::filter-options :section="$section" :name="$panelId.'-'.$section['key']" />
                            @endif
                            @if ($section['action'] ?? null)
                                <button type="button" wire:click="{{ $section['action']['call'] }}" @click="hide(false)"
                                        class="mt-1 flex min-h-menu-row w-full cursor-pointer items-center gap-2.5 border-t border-border ps-4 pe-4 text-start text-body font-semibold text-primary-text hover:bg-surface-hover any-pointer-coarse:min-h-menu-row-touch">
                                    <x-bs-admin::icon :name="$section['action']['icon']" class="size-4.5 shrink-0" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ $section['action']['label'] }}</span>
                                </button>
                            @endif
                        </div>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="flex shrink-0 flex-wrap justify-end gap-3 border-t border-border px-3 pt-2 pb-[calc(0.5rem+env(safe-area-inset-bottom))]">
                @if ($clear && max($active, $narrow) > 0)
                    @if ($clearCloses)
                        <x-bs-admin::button variant="outline" color="secondary" class="min-w-0 flex-1" wire:click="{{ $clear }}" @click="hide()">{{ __('admin.list.clear_filters') }}</x-bs-admin::button>
                    @else
                        <x-bs-admin::button variant="outline" color="secondary" class="min-w-0 flex-1" wire:click="{{ $clear }}">{{ __('admin.list.clear_filters') }}</x-bs-admin::button>
                    @endif
                @endif
                <x-bs-admin::button class="min-w-0 flex-1" @click="hide()">{{ $results ?? __('admin.list.close_filters') }}</x-bs-admin::button>
            </div>
        </div>
    </div>
</div>
