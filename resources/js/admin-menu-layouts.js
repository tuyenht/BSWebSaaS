// The side menu's three shapes (Alpine.data 'bsAdminMenu' on the <aside>, layouts/app.blade.php):
// vertical, horizontal (a row under the top bar) and twocolumn (the entries as icons, the chosen entry's own list beside them).
// One menu in the page: <html data-layout> and admin-chrome.css reshape it, this file only holds what CSS cannot:
// the open drop-down, the entries that go to «Khác» and the chosen entry of the two columns. Under 1024px every layout is the drawer.
const DESK = '(min-width: 64rem)';
const WIDE = '(min-width: 80rem)';
const MORE = '+more';

// How many entries stay in the row: all of them when they fit, else as many as leave room for «Khác» (at least one).
export function fitCount(widths, more, room, gap) {
    const all = widths.reduce((sum, w) => sum + w, 0) + gap * Math.max(0, widths.length - 1);
    if (all <= room) {
        return widths.length;
    }
    let used = more;
    let count = 0;
    for (const w of widths) {
        used += w + gap;
        if (used > room) {
            break;
        }
        count++;
    }
    return Math.max(1, count);
}

const topRow = (li) => li.querySelector(':scope > a, :scope > button, :scope > div > button');
const panelOf = (li) => li.querySelector(':scope > ul, :scope > div > ul');

// `group` is the chosen entry with a list of its own ('' = the open page's entry has none), `names` its name by key.
export function bsAdminMenu(group = '', names = {}) {
    return {
        group,
        home: group,
        last: '',
        names,
        tip: '',
        tipTop: 0,
        tipLeft: 0,
        desk: true,
        wide: true,
        drop: '',
        pinned: false,
        over: [],
        moreHere: false,
        _t: null,
        _off: [],

        init() {
            for (const [name, query] of [['desk', DESK], ['wide', WIDE]]) {
                const media = window.matchMedia(query);
                const sync = () => {
                    this[name] = media.matches;
                    this.column = false;
                    if (name === 'desk') {
                        // the drawer belongs to the shell around the menu; its state follows this line too
                        this.mobile = !media.matches;
                        this.open = false;
                    }
                };
                sync();
                media.addEventListener('change', sync);
                this._off.push(() => media.removeEventListener('change', sync));
            }
            this.$watch('shape', () => {
                this.drop = '';
                this.column = false;
                this.group = this.home; // a new shape starts from the open page's own entry (so does admin-nav.js)
                this.fit();
            });
            this.$watch('beside', () => (this.column = false));
            // a list closed over a page whose own entry has none is not chosen any more: it does not come back by itself
            // beside the page when there is room again
            this.$watch('column', (open) => !open && !this.beside && this.home === '' && this.leave());
            this.$watch('columnShown', (shown) => (this.listed = shown));
            this.listed = this.columnShown;
            this.$watch('$store.adminTheme.state.text_size', () => this.fit());
            let width = 0;
            const sized = new ResizeObserver(() => {
                const now = this.nav().clientWidth;
                if (now !== width) {
                    width = now;
                    this.fit();
                }
            });
            sized.observe(this.nav());
            this._off.push(() => sized.disconnect());
            const fonts = () => this.fit();
            document.fonts?.addEventListener?.('loadingdone', fonts);
            this._off.push(() => document.fonts?.removeEventListener?.('loadingdone', fonts));
            this.fit();
        },

        destroy() {
            clearTimeout(this._t);
            this._off.forEach((off) => off());
        },

        nav() {
            // called from the menu's own scope too, whose root is the <nav>
            return this.$root.closest('aside').querySelector('nav');
        },

        get shape() {
            return this.desk ? (this.$store.adminTheme.state.layout ?? 'vertical') : 'vertical';
        },

        // A group drawn as a plain heading over its entries, all shown: inside «Khác».
        flat(key) {
            return this.shape === 'horizontal' && this.over.includes(key);
        },

        // ---- Two columns: the menu's size choice is the second column. Full size from 1280px: it stands beside the
        // page, on a page whose entry has no list from the first list asked for. Compact (or a settings page's fold),
        // and below 1280px: only the icons, a list opens over the page ----
        get beside() {
            return this.wide && !this.$store.adminTheme.folded;
        },

        get columnShown() {
            return this.group !== '' && (this.beside || this.column);
        },

        leave() {
            this.last = this.group || this.last;
            this.group = '';
        },

        choose(key, button) {
            const same = this.group === key && this.columnShown;
            this.tip = '';
            this.group = key;
            if (this.beside) {
                return;
            }
            if (same) {
                this.close();
            } else {
                this.from = button;
                this.column = true;
            }
        },

        // ☰. From 1280px it is the size choice, kept as in the vertical layout. Below 1280px, and on a page whose entry
        // has no list, it opens and closes a list and keeps nothing: the one chosen last, else the first. A menu
        // without any list has nothing to show.
        toggleColumn(button) {
            const key = this.group || this.last || Object.keys(this.names)[0];
            if (!key) {
                return;
            }
            if (this.wide && this.home !== '') {
                this.column = false;
                this.$store.adminTheme.toggleSidebar();
            } else if (this.beside) {
                this.group === '' ? (this.group = key) : this.leave();
            } else if (this.columnShown) {
                this.close();
            } else {
                this.choose(key, button);
                this.$nextTick(() => this.nav().querySelector('li[data-chosen] ul a[href]')?.focus());
            }
        },

        // The open page's own group, while the list with the marked row in it is not in sight: its button says
        // where the page is. The vertical layout only draws it; inside «Khác» every list is open.
        hiddenHere(key) {
            if (this.home !== key || this.shape === 'vertical' || this.flat(key)) {
                return false;
            }
            return this.shape === 'horizontal' ? this.drop !== key : !(this.group === key && this.columnShown);
        },

        // The rail's bubble: the icon under the mouse or with keyboard focus. It stands in the sidebar's own box, so
        // it follows its icon wherever that box is (boxed page, a menu that scrolls away with the page).
        name(event) {
            const row = event.target.closest('li[data-nav-top]');
            const icon = row && topRow(row);
            if (this.shape !== 'twocolumn' || event.pointerType === 'touch' || !icon?.contains(event.target)) {
                this.tip = '';
                return;
            }
            const box = icon.getBoundingClientRect();
            const side = this.$root.closest('aside').getBoundingClientRect();
            this.tip = icon.getAttribute('aria-label') ?? '';
            this.tipTop = box.top - side.top + box.height / 2;
            this.tipLeft = box.right - side.left + 8;
        },

        // The mark moved while the page stays (bs-nav-place): the second column and «Khác» follow it.
        placed() {
            const current = this.nav().querySelector('a[aria-current]');
            const top = current?.closest('li[data-nav-top]')?.dataset.navTop ?? '';
            this.home = top in this.names ? top : '';
            this.moreHere = Boolean(current?.closest('[data-nav-more]'));
        },

        // ---- Horizontal: what does not fit goes to «Khác» ----
        // The entries themselves move into its panel and back: measured and moved in one go, so nothing flickers.
        fit() {
            const nav = this.nav();
            const more = nav?.querySelector(':scope > [data-nav-more]');
            if (!more) {
                return;
            }
            const focused = nav.contains(document.activeElement) ? document.activeElement : null;
            const badge = more.querySelector('[data-nav-more-badge]');
            const waiting = (items) => items.reduce((sum, li) => sum + (Number(li.querySelector('.nav-badge')?.textContent) || 0), 0);
            this.unfit();
            let tail = [];
            if (this.shape === 'horizontal') {
                const items = Array.from(nav.querySelectorAll(':scope > ul > li'));
                const css = getComputedStyle(nav);
                const px = (v) => parseFloat(v) || 0;
                more.hidden = false;
                badge.textContent = waiting(items);
                badge.hidden = waiting(items) === 0; // measured with the count it may have to show
                const widths = items.map((li) => li.getBoundingClientRect().width);
                const room = nav.clientWidth - px(css.paddingInlineStart) - px(css.paddingInlineEnd);
                tail = items.slice(fitCount(widths, more.getBoundingClientRect().width, room, px(css.columnGap)));
                panelOf(more).append(...tail);
                nav.setAttribute('data-fit', '');
            }
            more.hidden = tail.length === 0;
            badge.textContent = waiting(tail) || '';
            badge.hidden = waiting(tail) === 0;
            this.over = tail.map((li) => li.dataset.navTop);
            this.moreHere = tail.some((li) => li.querySelector('[aria-current]'));
            if (this.drop === MORE ? tail.length === 0 : this.over.includes(this.drop)) {
                this.drop = '';
            }
            if (focused && document.activeElement !== focused) {
                (tail.some((li) => li.contains(focused)) && this.drop !== MORE ? topRow(more) : focused).focus({ preventScroll: true });
            }
        },

        // Every entry back in its own section, in its order (the page Livewire keeps for Back is the whole menu).
        unfit() {
            const nav = this.nav();
            nav.removeAttribute('data-fit');
            for (const li of Array.from(nav.querySelectorAll('[data-nav-more] > ul > li'))) {
                nav.querySelector(`:scope > ul[data-nav-list="${li.dataset.navHome}"]`)?.append(li);
            }
        },

        // ---- Horizontal: drop-downs ----
        show(key, pinned) {
            clearTimeout(this._t);
            this.drop = key;
            this.pinned = pinned;
            const li = this.tops().find((el) => el.dataset.navTop === key);
            return this.$nextTick(() => {
                const panel = li && panelOf(li);
                if (panel) {
                    li.removeAttribute('data-end');
                    li.toggleAttribute('data-end', panel.getBoundingClientRect().right > document.documentElement.clientWidth - 8);
                }
            });
        },

        // A press on a drop-down the mouse opened keeps it; the next one closes it.
        toggleDrop(key) {
            if (this.drop === key && this.pinned) {
                this.drop = '';
            } else {
                this.show(key, true);
            }
        },

        hover(event, key) {
            if (this.shape !== 'horizontal' || event.pointerType !== 'mouse' || this.over.includes(key)) {
                return;
            }
            clearTimeout(this._t);
            if (this.drop !== key) {
                this.show(key, false);
            }
        },

        unhover(event) {
            if (event.pointerType === 'mouse' && !this.pinned) {
                clearTimeout(this._t);
                this._t = setTimeout(() => (this.drop = ''), 250);
            }
        },

        blurred(event) {
            const open = this.tops().find((li) => li.dataset.navTop === this.drop);
            if (this.shape === 'horizontal' && event.relatedTarget && open?.contains(event.target) && !open.contains(event.relatedTarget)) {
                this.drop = '';
            }
        },

        // Escape while focus is outside the menu: a list or bubble the mouse opened goes too (inside, keys() answers).
        escaped() {
            this.tip = '';
            if (!this.nav().contains(document.activeElement)) {
                this.drop = '';
            }
        },

        // A press on the row's empty part closes a list kept open, as a press outside the menu does.
        pressed(event) {
            if (!event.target.closest('[data-nav-top]')) {
                this.drop = '';
            }
        },

        tops() {
            return Array.from(this.nav().querySelectorAll(':scope > ul > li, :scope > [data-nav-more]:not([hidden])'));
        },

        keys(event) {
            if (event.key === 'Escape') {
                this.tip = '';
            }
            if (this.shape !== 'horizontal' || event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }
            const tops = this.tops();
            const at = tops.findIndex((li) => li.contains(event.target));
            if (at === -1) {
                return;
            }
            const li = tops[at];
            const row = topRow(li);
            const panel = panelOf(li);
            const inside = panel?.contains(event.target) ?? false;
            const links = panel ? Array.from(panel.querySelectorAll('a[href]')) : [];
            const spot = links.indexOf(event.target);
            const step = (to) => {
                this.drop = '';
                topRow(tops[(to + tops.length) % tops.length]).focus();
            };
            const enter = (last) => this.show(li.dataset.navTop, true).then(() => links.at(last ? -1 : 0)?.focus());
            const act = {
                Escape: () => {
                    this.drop = '';
                    row.focus();
                },
                ArrowRight: () => step(at + 1),
                ArrowLeft: () => step(at - 1),
                Home: () => (inside ? links[0].focus() : step(0)),
                End: () => (inside ? links.at(-1).focus() : step(tops.length - 1)),
                ArrowDown: () => (inside ? links[(spot + 1) % links.length].focus() : enter(false)),
                ArrowUp: () => (inside ? (spot > 0 ? links[spot - 1] : row).focus() : enter(true)),
            }[event.key];
            if (!act || (event.key === 'Escape' && !this.drop) || (!panel && ['ArrowDown', 'ArrowUp'].includes(event.key))) {
                return;
            }
            event.preventDefault();
            act();
        },
    };
}

globalThis.document?.addEventListener('alpine:init', () => {
    window.Alpine.data('bsAdminMenu', bsAdminMenu);
});
