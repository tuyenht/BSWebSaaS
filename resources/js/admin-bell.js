// The top bar's bell (admin::livewire.notification-bell; design 01 "Thông báo"), Alpine.data
// 'bsBell', started by the shared lazy loader (admin-lazy.js):
//  - the bell opens and closes the panel; opening moves the focus into the panel and asks the server
//    for the list the first time (load); Esc, "Đóng" and the bell close it and put the focus back on
//    the bell; a click outside or Tab past its end closes it, leaving the focus where it went;
//  - the list's arrival is said politely (the panel's status line); a lost request (no connection, a
//    server error) inserts the shared error alert, and "Thử lại" sends the same request again. A
//    refusal or an expired page (any 4xx) is left to Livewire (admin-notice-wire.js, shared with the
//    "Thông báo" page);
//  - below 600px (the panel's full-screen step) the panel is modal: `narrow` turns on the shared
//    x-trap (focus kept inside, the page behind made inert and still) and aria-modal;
//  - a still bell (no Livewire component: someone the console's notices are not open to): the
//    same panel opens and closes, and nothing is asked of a server.

import '../css/admin-bell-panel.css';
import { catchLost, followNotice, tryAgain } from './admin-notice-wire.js';

const ACTIONS = ['load', 'open', 'readAll'];

// The panel's full-screen step (admin-bell-panel.css).
const NARROW = '(max-width: 37.49875rem)';

export function bsBell() {
    return {
        open: false,
        failed: '',
        retry: null,
        said: '',
        narrow: false,
        live: false,
        // named here, so it is this part's own: a name nothing declares is written on the page's outermost x-data
        stopIntercept: null,
        stopNarrow: null,

        init() {
            const mq = window.matchMedia ? window.matchMedia(NARROW) : null;
            if (mq) {
                this.narrow = mq.matches;
                const change = (e) => {
                    this.narrow = e.matches;
                };
                mq.addEventListener('change', change);
                this.stopNarrow = () => mq.removeEventListener('change', change);
            }
            this.live = this.$root.closest('[wire\\:id]') !== null;
            if (!this.live) {
                return;
            }
            this.stopIntercept = catchLost(this, (name) => (!ACTIONS.includes(name) ? '' : name === 'load' ? 'load' : 'save'), (action) => {
                if (action.name === 'load') {
                    // After Livewire has drawn the list, so the words follow what is on screen.
                    this.$nextTick(() => {
                        this.said = this.$root.dataset.loaded || '';
                    });
                }
                // "Đánh dấu đã đọc tất cả" disappears once nothing is unread: keep the focus in the panel.
                this.$nextTick(() => {
                    if (this.open && !this.$root.contains(document.activeElement)) {
                        this.$refs.panel.focus();
                    }
                });
            });
        },

        destroy() {
            this.stopIntercept?.();
            this.stopNarrow?.();
        },

        toggle() {
            if (this.open) {
                this.close(true);

                return;
            }
            this.open = true;
            this.$nextTick(() => this.$refs.panel.focus());
            if (this.live && !this.$wire.loaded && this.failed !== 'load') {
                this.$wire.load();
            }
        },

        // A notice's link: a plain click marks it read on the server, which then opens it; Ctrl/Cmd/
        // Shift-click keeps the browser's own new tab or window (the notice stays unread).
        follow(e, ulid) {
            followNotice(this, e, ulid);
        },

        again() {
            tryAgain(this, () => this.$wire.load());
        },

        close(back) {
            if (!this.open) {
                return;
            }
            this.open = false;
            if (back) {
                this.$refs.bell.focus();
                // Full screen, the trap lets go only after this tick (it keeps the focus inside
                // until then): give the focus back to the bell once it has.
                if (this.narrow) {
                    setTimeout(() => this.$refs.bell.focus());
                }
            }
        },

        // Focus moved on past the bell and its panel (Tab past the end): close, leaving the focus where
        // it went. A click outside closes through click.outside; a window losing focus keeps it open.
        leave(e) {
            if (this.open && e.relatedTarget && !this.$root.contains(e.relatedTarget)) {
                this.close(false);
            }
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsBell', bsBell);
}
