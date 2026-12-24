@props(['icon', 'line', 'names', 'off' => false, 'card' => false])
@php
    /*
     * A member's (or invitation's) category scope in one line, as board 22 draws it: the full list is
     * printed on the server (it reads right before Alpine starts and for a screen reader); in the table
     * layout (from 48rem of the list's width) Alpine folds it to what fits in two lines by measured width, with «+N»
     * glued to the last name that opens the whole list («Thu gọn» closes it). Every line label must end with :names.
     */
    $names = array_values(array_map('strval', $names));
    $mark = "\u{E000}";
    $pre = explode($mark, __($line, ['names' => $mark]), 2)[0];
    $btn = 'relative min-h-[var(--spacing-tap-cell)] cursor-pointer rounded-sm border-0 bg-transparent px-1 align-baseline font-[inherit] font-semibold text-primary-text whitespace-nowrap before:absolute before:left-1/2 before:top-1/2 before:h-[max(100%,var(--spacing-hit))] before:w-[max(100%,var(--spacing-hit))] before:-translate-x-1/2 before:-translate-y-1/2 before:content-[\'\']';
@endphp
@assets
        <script>
            (() => {
                const def = () => window.Alpine.data('bsScopeLine', () => ({
                    open: false, n: 0, glued: true, names: [], pre: '', off: '', canvas: null, refit: null, w: -1,
                    get folded() { return !this.open && this.n > 0 && this.n < this.names.length; },
                    get more() { return this.names.length - this.n; },
                    get short() { return this.pre + this.names.slice(0, this.n - 1).join(', ') + (this.n > 1 ? ', ' : ''); },
                    get tail() { return this.names[this.n - 1] + ','; },
                    get moreText() { return '+' + this.more; },
                    /* $root, not $el: read from the button, $el is the button itself */
                    get moreAria() { return this.$root.dataset.moreAria.replace(':n', this.more); },
                    init() {
                        this.read();
                        if (window.ResizeObserver) { new ResizeObserver(() => { const w = this.$refs.text.clientWidth; if (Math.abs(w - this.w) > 1) { this.measure(); } }).observe(this.$refs.text); }
                        new MutationObserver(() => { this.read(); }).observe(this.$el, { attributes: true, attributeFilter: ['data-names'] });
                        if (document.fonts) { document.fonts.ready.then(() => this.measure()); this.refit = () => this.measure(); document.fonts.addEventListener('loadingdone', this.refit); }
                        this.measure();
                    },
                    /* document.fonts outlives the row: without this every row that leaves would be kept */
                    destroy() { if (this.refit) { document.fonts.removeEventListener('loadingdone', this.refit); } },
                    read() { this.names = JSON.parse(this.$el.dataset.names || '[]'); this.pre = this.$el.dataset.pre || ''; this.off = this.$el.dataset.off || ''; this.measure(); },
                    /* the button that was pressed hides itself: focus goes to its counterpart so a keyboard user keeps their place
                       (hidden by class, not x-show, which waits a frame: the counterpart must be there to take the focus) */
                    toggle() { this.open = !this.open; this.$nextTick(() => (this.open ? this.$refs.less : this.$refs.more).focus()); },
                    lines(str, last, more, w, wOf) {
                        const tail = more > 0 ? last + ', +' + more : last;
                        const toks = (str.slice(0, str.length - tail.length).match(/\S+\s*/g) || []).concat([tail], this.off ? (' ' + this.off).match(/\s*\S+/g) : []);
                        let lines = 1, cur = 0;
                        toks.forEach((t) => {
                            const tw = wOf(t) + (t === tail && more > 0 ? 8 : 0);
                            if (cur > 0 && cur + tw > w + 0.5) { lines++; cur = wOf(t.trimStart()); } else { cur += tw; }
                        });
                        return lines;
                    },
                    measure() {
                        const el = this.$refs.text, all = this.names;
                        const w = el.clientWidth - 2;
                        if (!el.offsetParent || w <= 0 || all.length < 2) { this.n = all.length; this.w = el.clientWidth; return; }
                        const cs = getComputedStyle(el);
                        const cv = this.canvas || (this.canvas = document.createElement('canvas').getContext('2d'));
                        cv.font = cs.fontWeight + ' ' + cs.fontSize + ' ' + cs.fontFamily;
                        const wOf = (s) => cv.measureText(s).width;
                        let n = all.length;
                        while (n > 1) {
                            const more = all.length - n;
                            const str = this.pre + all.slice(0, n).join(', ') + (more > 0 ? ', +' + more : '');
                            if (this.lines(str, all[n - 1], more, w, wOf) <= 2) { break; }
                            n--;
                        }
                        this.n = n;
                        /* a cell too narrow for the last name and «+N» on one line: they may break, never stick out of it */
                        this.glued = wOf(all[n - 1] + ', +' + (all.length - n)) + 8 <= w;
                        this.w = el.clientWidth;
                        this.$nextTick(() => this.verify());
                    },
                    /* The canvas only estimates the text; the drawn height has the last word: still more than two lines → one name fewer. */
                    verify() {
                        const el = this.$refs.text;
                        if (!this.folded || this.n < 2 || !el.offsetParent) { return; }
                        const cs = getComputedStyle(el);
                        const lh = parseFloat(cs.lineHeight) || parseFloat(cs.fontSize) * 1.4;
                        if (el.getBoundingClientRect().height > lh * 2 + 10) { this.n--; this.$nextTick(() => this.verify()); }
                    },
                }));
                if (window.Alpine) { def(); } else { document.addEventListener('alpine:init', def); }
            })();
        </script>
@endassets
<span {{ $attributes->class(['mt-1 items-start gap-1 text-small text-text-muted', 'flex' => ! $card, 'hidden @max-[37.5rem]/tv:flex' => $card]) }}
      x-data="bsScopeLine" data-scope-line data-names="{{ json_encode($names, JSON_UNESCAPED_UNICODE) }}" data-pre="{{ $pre }}" data-off="{{ $off ? __('admin.members.scope_off') : '' }}"
      data-more-aria="{{ __('admin.members.scope_more_aria', ['n' => ':n']) }}">
    <x-bs-admin::icon :name="$icon" class="mt-0.5 size-4 shrink-0" />
    <span class="min-w-0 flex-1 [overflow-wrap:anywhere]" x-ref="text">
        <span data-scope-full :class="{ '@min-[48rem]/tv:hidden': folded }">{{ $pre }}{{ implode(', ', $names) }}</span><span class="hidden @max-[48rem]/tv:hidden" :class="{ hidden: !open }">&#8288;<button type="button" x-ref="less" class="{{ $btn }}" x-on:click="toggle()" aria-expanded="true" x-bind:aria-expanded="open ? 'true' : 'false'" aria-label="{{ __('admin.members.scope_less_aria') }}">{{ __('admin.members.scope_less') }}</button></span><span data-scope-short class="hidden @max-[48rem]/tv:hidden" :class="{ hidden: !folded }"><span x-text="short"></span><span :class="{ 'whitespace-nowrap': glued }"><span x-text="tail"></span> <button type="button" x-ref="more" class="{{ $btn }}" x-on:click="toggle()" aria-expanded="false" x-bind:aria-expanded="open ? 'true' : 'false'" aria-label="{{ __('admin.members.scope_more_aria', ['n' => max(1, count($names) - 1)]) }}" x-bind:aria-label="moreAria" x-text="moreText"></button></span></span>
        @if ($off){{ ' '.__('admin.members.scope_off') }}@endif
    </span>
</span>
