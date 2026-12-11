// The media library's folder column (livewire/media/library.blade.php, design board 12), Alpine.data
// 'bsMediaFolders', loaded through the shared lazy loader (admin-lazy.js). The part's root is an empty
// element inside the column ([data-fc]), so the column never waits for it: its folders are Livewire
// buttons that answer at once, and folding sub-folders (`shut`) is the column's own small x-data. The part
// only measures, writing `fcMax` and `stk` into that x-data.
// The column runs the full height of the library surface; its inner block ([data-fc-in]) stays in view
// while the page scrolls, no taller than the room from where it stands to the foot of the view, less 16px
// (fcMax). The folder list ([data-fc-list]) scrolls inside the block when long, so «Thư mục mới»,
// «Thùng rác» and the storage block always stay in view. The block sticks only when it fits the view
// whole (stk, the column's data-stk); before the first measure (and if the part never arrives) it does not
// stick and has no highest height, so no folder is ever out of reach. Measured on load, on resize, when
// the column's size changes and while the page (or the scrolling box the column sits in) scrolls: the
// room grows as the block rises to its sticky top. While the column is not drawn (phones: the folders
// are chosen in the Filter sheet) nothing is measured and no scroll is listened to; the column's size
// change when it shows measures it again.
// A folder's ⋯ menu is placed against the block, not the scrolling list (which would cut it): below its
// button when there is room, else above it, else pulled into the view; scrolling the list closes it.

const GAP = 16; // between the block and the foot of the view
const MENU_GAP = 6; // between the ⋯ button and its menu
const EDGE = 8; // a menu stays this far inside the library surface and the view

/**
 * The view the column is seen through: the nearest scrolling box around it, else the window.
 * @param {Element} el
 * @returns {{ top: number, bottom: number, scroller: Element | Window }}
 */
export function viewOf(el) {
    const doc = el.ownerDocument;
    const win = doc.defaultView;
    for (let a = el.parentElement; a && a !== doc.body && a !== doc.documentElement; a = a.parentElement) {
        if (/(auto|scroll)/.test(win.getComputedStyle(a).overflowY)) {
            const r = a.getBoundingClientRect();

            return { top: Math.max(0, r.top), bottom: Math.min(win.innerHeight, r.top + a.clientHeight), scroller: a };
        }
    }

    return { top: 0, bottom: win.innerHeight, scroller: win };
}

/**
 * The block's highest height (px) and whether it sticks: the room from where it stands (never above
 * its sticky top) to the foot of the view; it sticks when its whole height fits below the sticky top.
 * @param {HTMLElement} block
 * @param {{ top: number, bottom: number }} view
 * @returns {{ max: number, stick: boolean }}
 */
export function fit(block, view) {
    const vh = view.bottom - view.top;
    const t0 = parseFloat(block.ownerDocument.defaultView.getComputedStyle(block).top);
    const top = Number.isFinite(t0) ? t0 : GAP;
    const at = Math.max(top, block.getBoundingClientRect().top - view.top);

    return { max: Math.max(0, Math.floor(vh - at - GAP)), stick: block.offsetHeight + top + GAP <= vh };
}

/**
 * Where a menu of `height` goes, in its positioned parent's box: below the button when it fits above
 * `hi`, else above it when that clears `lo`, else as low as it fits; its right edge under the button's.
 * @param {{ top: number, bottom: number, right: number }} button
 * @param {{ top: number, right: number }} parent
 * @param {number} height
 * @param {number} lo
 * @param {number} hi
 * @returns {{ top: number, right: number }}
 */
export function menuSpot(button, parent, height, lo, hi) {
    let y = button.bottom + MENU_GAP;
    if (y + height > hi) {
        y = button.top - MENU_GAP - height >= lo ? button.top - MENU_GAP - height : Math.max(lo, hi - height);
    }

    return { top: y - parent.top, right: Math.max(0, parent.right - button.right) };
}

/** The folder column a part's root stands in. */
function columnOf(root) {
    return root.closest('[data-fc]');
}

export function mediaFolders() {
    let col = null;
    let fitSoon = null;
    let raf = 0;
    let ro = null;
    let scroller = null;
    let onScroll = null;
    let onClick = null;
    const listen = (next) => {
        if (next === scroller) {
            return;
        }
        scroller?.removeEventListener('scroll', fitSoon);
        scroller = next;
        scroller?.addEventListener('scroll', fitSoon, { passive: true });
    };

    return {
        init() {
            col = columnOf(this.$root);
            if (!col) {
                return;
            }
            fitSoon = () => {
                if (raf) {
                    return;
                }
                raf = requestAnimationFrame(() => {
                    raf = 0;
                    this.measure();
                });
            };
            onScroll = (event) => {
                if (event.target?.matches?.('[data-fc-list]')) {
                    this.closeMenu();
                }
            };
            onClick = (event) => {
                if (event.target?.closest?.('[data-fc-list]')) {
                    this.placeMenu(event);
                }
            };
            window.addEventListener('resize', fitSoon, { passive: true });
            // the list's scroll does not bubble: caught on the way down
            col.addEventListener('scroll', onScroll, { capture: true, passive: true });
            col.addEventListener('click', onClick);
            if (window.ResizeObserver) {
                ro = new window.ResizeObserver(fitSoon);
                ro.observe(col);
            }
            fitSoon();
        },

        destroy() {
            window.removeEventListener('resize', fitSoon);
            col?.removeEventListener('scroll', onScroll, { capture: true });
            col?.removeEventListener('click', onClick);
            listen(null);
            ro?.disconnect();
            ro = null;
            cancelAnimationFrame(raf);
            raf = 0;
        },

        measure() {
            const column = col ?? columnOf(this.$root);
            const block = column?.isConnected ? column.querySelector('[data-fc-in]') : null;
            if (!block) {
                return;
            }
            // not drawn (display:none on phones): no layout to read, and no scroll to follow until it shows
            if (!column.offsetParent) {
                listen(null);

                return;
            }
            const view = viewOf(column);
            const { max, stick } = fit(block, view);
            if (this.fcMax !== max) {
                this.fcMax = max;
            }
            const stk = stick ? '1' : '0';
            if (this.stk !== stk) {
                this.stk = stk;
            }
            listen(view.scroller);
        },

        /** A ⋯ in the list was pressed: once its menu shows, it is placed against the block. */
        placeMenu(event) {
            const column = col ?? columnOf(this.$root);
            const button = event.target.closest?.('[aria-haspopup="menu"]');
            const more = button?.closest('.list-more');
            if (!more || !column?.contains(more)) {
                return;
            }
            requestAnimationFrame(() => {
                const menu = more.querySelector('.list-menu');
                if (!menu || !menu.offsetParent) {
                    return;
                }
                const style = menu.style;
                // a menu drawn as a sheet from the bottom of the screen keeps its own place
                if (getComputedStyle(menu).getPropertyValue('--list-sheet').trim() === '1') {
                    style.top = style.right = style.bottom = style.left = '';

                    return;
                }
                const surface = column.parentElement.getBoundingClientRect();
                const lo = Math.max(0, surface.top) + EDGE;
                const hi = Math.min(window.innerHeight, surface.bottom) - EDGE;
                const spot = menuSpot(button.getBoundingClientRect(), menu.offsetParent.getBoundingClientRect(), menu.offsetHeight, lo, hi);
                style.top = `${spot.top}px`;
                style.bottom = 'auto';
                style.left = 'auto';
                style.right = `${spot.right}px`;
            });
        },

        /** The list scrolled: an open ⋯ menu closes (it would stay behind, away from its button). */
        closeMenu() {
            (col ?? columnOf(this.$root))?.querySelectorAll('[data-fc-list] .list-more').forEach((more) => {
                const data = window.Alpine?.$data(more);
                if (data?.open) {
                    data.close(false);
                }
            });
        },
    };
}

// loaded lazily, after Alpine has started
if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsMediaFolders', mediaFolders);
}
