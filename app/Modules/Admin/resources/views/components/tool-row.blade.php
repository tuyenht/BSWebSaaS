@php
    // The one-line tools row of a record list below 900 (canvas .ql-tools, K69): [Chọn tất cả] … [Lọc (n)] [Sắp xếp].
    // It never wraps and never scrolls sideways (below 900): when the buttons do not fit, the Sort button drops its word first
    // (data-fit="1"), then the Filter button (data-fit="2"), each keeping its icon, tooltip, accessible name and the
    // Filter count badge; only then may the select-all label wrap (data-fit="3"). The words are the ones marked
    // [data-sort-text] and [data-lf-text]; the rules live in resources/css/admin-list.css (.list-tools-row).
    // A host may let the row wrap from some width up (it then goes down as one group beside a wider row), or make it
    // `display: contents` (its items join that row); it is not measured then. A wrapping row says whether it went
    // below the item before it (data-below="1"), so that item (the search) can take the whole line, as on the canvas;
    // a row that went below lets its buttons flow from the left with no gap (the host drops the Sort button's push to
    // the right edge with in-data-[below=1]:ms-0), so no button stands alone at either end of a line. A Livewire re-render puts the server HTML back, so the row measures again after each one.
@endphp
<div {{ $attributes->merge(['class' => 'list-tools-row']) }} wire:ignore.self
     x-data="{
         stopMorph: null,
         ro: null,
         fit() {
             const row = this.$root;
             // the filter buttons give way first (into «Lọc thêm»), so each step measures the row with them fitted again
             const set = (step) => { row.dataset.fit = step; window.bsListTools?.fit(row.querySelector(':scope > .list-filters')); };
             set('0');
             // a row that may not shrink below its items sticks out of the line around it instead of overflowing itself
             const over = () => { const line = row.parentElement, r = line.getBoundingClientRect(); return row.scrollWidth > row.clientWidth || row.getBoundingClientRect().right > r.right - (parseFloat(getComputedStyle(line).paddingRight) || 0) + 0.5; };
             const css = getComputedStyle(row);
             if (css.display === 'contents') return;
             if (css.flexWrap === 'wrap') {
                 const prev = row.previousElementSibling;
                 row.dataset.below = prev && row.getBoundingClientRect().top >= prev.getBoundingClientRect().bottom - 1 ? '1' : '0';
                 return;
             }
             delete row.dataset.below;
             for (const step of ['1', '2', '3']) {
                 if (! over()) return;
                 set(step);
             }
         },
         // the row and each item: a larger text size widens the buttons without changing the row's own size
         watch() { this.ro ??= new ResizeObserver(() => this.fit()); this.ro.disconnect(); [this.$root, ...this.$root.children].forEach((el) => this.ro.observe(el)); },
         destroy() { this.stopMorph?.(); this.ro?.disconnect(); },
     }"
     x-init="$nextTick(() => { watch(); fit(); }); try { stopMorph = $wire.interceptMessage(({ onSuccess }) => onSuccess(({ onMorphed }) => onMorphed(() => { watch(); fit(); }))); } catch (e) {}">
    {{ $slot }}
</div>
