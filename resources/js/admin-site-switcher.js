// The website switcher of the admin frame (design board 01), started by the shared lazy loader (admin-lazy.js) only
// where its buttons are drawn (admin::partials.site-switch-button):
//  - bsSiteButton: each button asks the one panel to open or close, and says which button did;
//  - bsSiteSwitcher: the panel. Opening moves the focus into it and asks for the rows (never kept from an earlier
//    opening: a role may be gone since); Esc, «Đóng» and the layer behind close it and give the focus back;
//  - from 1024px it stands under the button that opened it; below, it is a sheet (admin-site-switcher.css).
// A row is a plain link: the browser goes to that website's own address. The current one only closes the panel.

import '../css/admin-site-switcher-panel.css';

const SHEET = '(max-width: 63.99875rem)';
const WIDTH = 300;

const fold = (s) => String(s ?? '').normalize('NFC').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd').trim();

/** The panel's place under `box`, inside a window `w` × `h`, as the board sets it. */
export function spotOf(box, w, h) {
    return {
        left: `${Math.round(Math.max(8, Math.min(box.left, w - WIDTH - 8)))}px`,
        top: `${Math.round(box.bottom + 6)}px`,
        maxHeight: `${Math.round(Math.max(220, Math.min(480, h - box.bottom - 18)))}px`,
    };
}

export function bsSiteButton() {
    return {
        open: false,
        stop: null,

        init() {
            const told = (e) => {
                this.open = e.detail !== null && this.$root.contains(e.detail);
            };
            window.addEventListener('bs-site-switched', told);
            this.stop = () => window.removeEventListener('bs-site-switched', told);
        },

        destroy() {
            this.stop?.();
        },

        toggle(button) {
            window.dispatchEvent(new CustomEvent('bs-site-switch', { detail: button }));
        },
    };
}

export function bsSiteSwitcher({ url, lang }) {
    return {
        open: false,
        sheet: false,
        busy: false,
        failed: false,
        sites: [],
        create: null,
        q: '',
        spot: {},
        from: null,
        turn: 0,

        get found() {
            const words = fold(this.q);

            return words === '' ? this.sites : this.sites.filter((site) => fold(`${site.name} ${site.domain}`).includes(words));
        },

        get none() {
            return this.sites.length > 0 && this.found.length === 0;
        },

        toggle(button) {
            if (this.open) {
                this.close(true);

                return;
            }
            this.from = button;
            this.q = '';
            this.open = true;
            this.place();
            this.tell(button);
            this.$nextTick(() => this.$refs.panel.focus());
            this.load();
        },

        place() {
            if (!this.open || !this.from) {
                return;
            }
            this.sheet = window.matchMedia(SHEET).matches;
            const box = this.from.getBoundingClientRect();
            // a width that hides the button the panel stands under leaves it nowhere to stand
            if (!this.sheet && box.width === 0) {
                this.close(false);

                return;
            }
            this.spot = this.sheet ? {} : spotOf(box, window.innerWidth, window.innerHeight);
        },

        async load() {
            const turn = ++this.turn;
            this.busy = this.sites.length === 0;
            if (this.failed) {
                this.$refs.panel.focus(); // «Thử lại» leaves with its alert
            }
            this.failed = false;
            try {
                const answer = await fetch(url, { headers: { Accept: 'application/json', 'Accept-Language': lang, 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                if (!answer.ok) {
                    throw new Error(String(answer.status));
                }
                const { sites, create } = await answer.json();
                if (turn === this.turn) {
                    this.sites = sites;
                    this.create = create;
                }
            } catch {
                if (turn === this.turn) {
                    this.sites = [];
                    this.create = null;
                    this.failed = true;
                }
            }
            if (turn === this.turn) {
                this.busy = false;
            }
        },

        pick(e, site) {
            if (site.current && !(e.ctrlKey || e.metaKey || e.shiftKey)) {
                e.preventDefault();
                this.close(true);
            }
        },

        close(back) {
            if (!this.open) {
                return;
            }
            this.open = false;
            this.turn++;
            this.busy = false;
            this.tell(null);
            const from = this.from;
            if (back && from) {
                // the traps let go after this tick, and keep the focus inside until then
                setTimeout(() => from.isConnected && from.focus());
            }
        },

        tell(button) {
            window.dispatchEvent(new CustomEvent('bs-site-switched', { detail: button }));
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsSiteButton', bsSiteButton);
    window.Alpine.data('bsSiteSwitcher', bsSiteSwitcher);
}
