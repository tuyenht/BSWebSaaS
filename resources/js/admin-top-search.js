// The topbar search box (Alpine.data 'bsTopSearch', partials/topbar-search.blade.php; design board 01), the same
// on a website's admin and on the platform console: the addresses and the words come from the page.
// - The placeholder is the longest of its shorter forms that fits the box, so it never clips.
// - «Kết quả nhanh»: typing asks the server for the quick results (admin-search-quick.js, downloaded the
//   first time the member reaches for the box). From 640px they drop down under the field; Esc closes
//   the list and keeps the words, a click outside or Tab out of the box closes it too, except on the
//   «Chưa tìm được» line, where Tab goes on to its «Thử lại» (which gives the cursor back to the field).
// - Below 640px only the magnifier shows; it opens the full-screen search (the board's phone dialog, put
//   at the end of the page so nothing of the page covers it). Esc or ← closes it and gives focus back to
//   the magnifier; widening to 640px closes it too.
// - Ctrl/⌘K puts the cursor in the field from anywhere (opens the phone dialog below 640px); the board's
//   «Ctrl K» / «⌘K» mark shows in the empty field on a desktop with a mouse (CSS).

const PLACEHOLDER_SPLIT = '|';

function bsTopSearch() {
    return {
        open: false,
        observer: null,
        canvas: null,
        unlisten: null,
        q: '',
        rows: [],
        status: 'idle',
        wait: 0,
        active: -1,
        drop: false,
        kbdLabel: 'Ctrl K',
        quickUrl: '',
        allUrl: '',
        text: {},
        lang: 'vi',
        ctl: null,
        loading: null,

        init() {
            const input = this.$refs.input;
            this.full = (input.dataset.placeholders || input.placeholder).split(PLACEHOLDER_SPLIT);
            this.fit();
            this.observer = new ResizeObserver(() => this.fit());
            this.observer.observe(input);
            const wide = window.matchMedia('(min-width: 40rem)');
            const close = () => {
                if (wide.matches && this.open) {
                    this.open = false;
                    this.drop = false; // the bar's list opens when its own field is used
                }
            };
            wide.addEventListener('change', close);
            const data = this.$root.dataset;
            this.quickUrl = data.quick || '';
            this.allUrl = data.all || '';
            try {
                this.text = JSON.parse(data.quickText || '{}');
            } catch {
                this.text = {};
            }
            this.lang = document.documentElement.lang || 'vi';
            if (/Mac|iPhone|iPad/.test(navigator.platform || '')) {
                this.kbdLabel = '⌘K';
            }
            const shortcut = (e) => this.shortcut(e);
            if (this.quickUrl) {
                window.addEventListener('keydown', shortcut);
            }
            this.unlisten = () => {
                wide.removeEventListener('change', close);
                window.removeEventListener('keydown', shortcut);
            };
        },

        destroy() {
            this.observer?.disconnect();
            this.unlisten?.();
            this.ctl?.destroy();
        },

        // Pick the longest placeholder that fits the text area of the field shown (the bar's or the phone dialog's).
        fit() {
            const input = this.open && this.$refs.full ? this.$refs.full : this.$refs.input;
            if (input.clientWidth < 1) {
                return;
            }
            const style = getComputedStyle(input);
            this.canvas ??= document.createElement('canvas');
            const ctx = this.canvas.getContext('2d');
            ctx.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
            const room = input.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight) - 2;
            input.placeholder = this.full.find((text) => ctx.measureText(text).width <= room) ?? this.full[this.full.length - 1];
        },

        // The quick results' part, downloaded once (a lost download shows the error line; the next try asks again).
        quick() {
            if (!this.quickUrl) {
                return Promise.resolve(null);
            }
            this.loading ??= this.load().then((m) => {
                this.ctl = m.attach(this);

                return this.ctl;
            }, () => {
                this.loading = null;
                this.status = 'error';
                this.drop = this.here() && String(this.q).trim().length > 1;

                return null;
            });

            return this.loading;
        },

        typed() {
            this.ask();
        },

        focused() {
            this.ask(true);
        },

        load() {
            return import('./admin-search-quick.js');
        },

        // Whether the member is still at the box: in the bar's field, or with the phone search open.
        here() {
            return this.open || document.activeElement === this.$refs.input;
        },

        // The first time, the download may end after the member has clicked elsewhere: the list opens then only
        // while the member is still at the box (the words stay, and are asked when the cursor comes back).
        ask(again = false) {
            const ready = this.ctl !== null;
            this.quick().then((ctl) => {
                if (ready || this.here()) {
                    ctl?.input(again);
                }
            });
        },

        key(e) {
            if (e.key === 'Tab') {
                // the phone search keeps its list; in the bar the error line's «Thử lại» is the next stop: the list stays open for it
                if (!this.open && !(this.status === 'error' && this.drop && !e.shiftKey)) {
                    this.drop = false;
                }

                return;
            }
            this.ctl?.key(e);
        },

        // What the lists' live region reads: how many rows came, that none did, or that the answer was lost.
        said() {
            const t = this.text;
            if (this.status === 'done') {
                return this.rows.length ? String(t.found || '').replace(':count', this.rows.length) : t.none || '';
            }

            return this.status === 'error' ? t.error || '' : '';
        },

        // The refused search's countdown line: one text for 1 second, one for the rest.
        waitText() {
            return String((this.text.wait || [])[this.wait === 1 ? 0 : 1] || '').replace('__N__', this.wait);
        },

        // «Thử lại» on the error line: the cursor goes back to the field and the same words are asked again
        // (a lost download of the quick results' part is tried again).
        retry() {
            (this.open ? this.$refs.full : this.$refs.input)?.focus();
            if (this.ctl) {
                this.ctl.retry();
            } else {
                this.typed();
            }
        },

        // Leaving «Thử lại» forward by Tab leaves the box: the list closes once the focus has moved on
        // (closing it at once would hide the focused button before the browser takes the next stop).
        retryTab(e) {
            if (!e.shiftKey && !this.open) {
                setTimeout(() => {
                    this.drop = false;
                }, 0);
            }
        },

        // Esc: the phone dialog closes at once; from 640px the list closes and the words stay.
        esc(e) {
            if (this.open) {
                e.preventDefault();
                this.hide();

                return;
            }
            if (this.drop) {
                e.preventDefault();
                this.drop = false;
                this.active = -1;
            }
        },

        pick(e, row) {
            // a new tab or window keeps the link's own behaviour
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
                return;
            }
            e.preventDefault();
            this.ctl?.open(row.url);
        },

        all() {
            const url = this.ctl?.allUrl();
            if (url) {
                this.ctl.open(url);
            }
        },

        shortcut(e) {
            if (!(e.ctrlKey || e.metaKey) || e.altKey || (e.key || '').toLowerCase() !== 'k') {
                return;
            }
            if (document.querySelector('[data-bs-builder]')) {
                return; // the page builder covers the frame, its search box with it
            }
            e.preventDefault();
            const input = this.$refs.input;
            if (input.offsetParent) {
                input.focus();
                input.select();
            } else {
                this.show();
            }
        },

        show() {
            this.open = true;
            this.drop = false;
            this.$nextTick(() => {
                this.$refs.full?.focus();
                this.fit();
                if (this.$refs.full) {
                    this.observer?.observe(this.$refs.full); // turning the phone fits the hint again
                }
                if (String(this.q).trim() !== '') {
                    this.ask(true); // the words of the last time, still in the field
                }
            });
        },

        hide() {
            if (! this.open) {
                return;
            }
            this.open = false;
            this.drop = false;
            this.$nextTick(() => document.getElementById('admin-search-trigger')?.focus());
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('bsTopSearch', bsTopSearch);
});
