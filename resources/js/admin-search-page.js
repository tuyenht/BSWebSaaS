// «Kết quả tìm kiếm»'s keys (Alpine.data 'bsSearchPage', loaded by admin-lazy.js), as the board's:
// ↓ from the field goes to the first row and on to the next, ↑ back up and from the first row to the
// field; Esc on a row goes back to the field, and Esc in the field clears what is typed there. Enter on
// a row is the link's own. Only keys pressed inside the page count (never the top bar's search).

/**
 * Where a key sends the focus: { to: 'input' | index of a row | null, clear: boolean }.
 * `at` is the focused row's index, -1 for the field, null for anything else.
 */
export function step(key, at, rows, typed) {
    if (key === 'ArrowDown') {
        if (at === -1 && rows > 0) {
            return { to: 0, clear: false };
        }
        if (at !== null && at >= 0 && at + 1 < rows) {
            return { to: at + 1, clear: false };
        }
    } else if (key === 'ArrowUp') {
        if (at !== null && at > 0) {
            return { to: at - 1, clear: false };
        }
        if (at === 0) {
            return { to: 'input', clear: false };
        }
    } else if (key === 'Escape') {
        if (at !== null && at >= 0) {
            return { to: 'input', clear: false };
        }
        if (at === -1 && typed) {
            return { to: null, clear: true };
        }
    }

    return null;
}

export function bsSearchPage() {
    return {
        // the last «Xem thêm» of a group went away: the first row it added takes the focus
        focusNew() {
            const root = this.$el.closest('[data-ks]');
            setTimeout(() => root && root.querySelector('[data-ks-new]')?.focus(), 0);
        },
        key(e) {
            const root = this.$el.closest('[data-ks]');
            if (!root || !root.contains(e.target) || e.altKey || e.ctrlKey || e.metaKey || e.isComposing) {
                return;
            }
            const input = root.querySelector('[data-ks-q]');
            const rows = Array.from(root.querySelectorAll('[data-ks-row]'));
            const active = document.activeElement;
            const at = active === input ? -1 : rows.indexOf(active) >= 0 ? rows.indexOf(active) : null;
            const go = step(e.key, at, rows.length, !!(input && input.value));
            if (!go) {
                return;
            }
            e.preventDefault();
            if (go.clear) {
                input.value = '';
                this.$wire.set('q', '');
            } else if (go.to === 'input') {
                input && input.focus();
            } else if (typeof go.to === 'number') {
                rows[go.to].focus();
            }
        },
    };
}

/** A text of the countdown: [the text for 1 second, the text for more with __N__ for the seconds]. */
export function waitText(pair, left) {
    const [one, many] = Array.isArray(pair) ? pair : ['', ''];

    return left === 1 ? String(one) : String(many).replace('__N__', String(left));
}

// «Tìm hơi nhanh — đợi một chút» (Alpine.data 'bsSearchWait'): the line and the off button count the
// limiter's seconds down; at 0 the page searches the words again (SearchResults::searchAgain).
export function bsSearchWait(seconds, env = {}) {
    const every = env.setInterval || ((fn, ms) => globalThis.setInterval(fn, ms));
    const stop = env.clearInterval || ((id) => globalThis.clearInterval(id));

    return {
        left: Math.max(0, Math.floor(Number(seconds) || 0)),
        timer: null,
        init() {
            this.timer = every(() => {
                this.left = Math.max(0, this.left - 1);
                if (this.left === 0) {
                    stop(this.timer);
                    this.timer = null;
                    this.$wire.searchAgain();
                }
            }, 1000);
        },
        destroy() {
            stop(this.timer);
            this.timer = null;
        },
        say(pair) {
            return waitText(pair, this.left);
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsSearchPage', bsSearchPage);
    window.Alpine.data('bsSearchWait', bsSearchWait);
}
