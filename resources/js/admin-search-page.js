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

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsSearchPage', bsSearchPage);
}
