// The one-row toolbar of every record list: which filter buttons stand on the row, when «Lọc thêm» shows, and
// where an opened panel goes so that no edge hides it. The filter panel component (<x-bs-admin::filter-panel>)
// calls it through window.bsListTools; the sizes themselves stay in resources/css/admin-list.css.

// How many buttons stand on the row, in their order. widths: each button's width; avail: the row's room; more: the
// width of «Lọc thêm»; always: «Lọc thêm» is there whatever fits (it holds a section the row never shows).
const fitCount = (widths, gap, avail, more, always = false) => {
    const total = (n) => widths.slice(0, n).reduce((sum, w) => sum + w, 0) + Math.max(0, n - 1) * gap;
    const fits = (n, withMore) => total(n) + (withMore ? more + (n > 0 ? gap : 0) : 0) <= avail + 0.5;

    if (!always && fits(widths.length, false)) {
        return widths.length;
    }
    for (let n = always ? widths.length : widths.length - 1; n > 0; n--) {
        if (fits(n, true)) {
            return n;
        }
    }
    return 0;
};

// The left offset of a panel from its button: opening to the right, else to the left, else centred in the room
// and always inside it. lo / hi: the edges the panel must stay between.
const placeLeft = (button, width, lo, hi) => {
    if (button.left >= lo && button.left + width <= hi) {
        return 0;
    }
    if (button.right <= hi && button.right - width >= lo) {
        return button.right - width - button.left;
    }
    return Math.round(Math.max(lo, Math.min(hi - width, (lo + hi - width) / 2)) - button.left);
};

const shown = (el) => el.getClientRects().length > 0;

// The room a panel may use: the window and every ancestor that clips sideways, 8px in from each edge; the list's own
// box too while the panel fits in it (so a panel never slides under the side menu).
const room = (panel, width) => {
    let lo = 8;
    let hi = window.innerWidth - 8;
    for (let el = panel.parentElement; el && el !== document.body; el = el.parentElement) {
        if (getComputedStyle(el).overflowX !== 'visible') {
            const box = el.getBoundingClientRect();
            lo = Math.max(lo, box.left + 8);
            hi = Math.min(hi, box.right - 8);
        }
    }
    const row = panel.closest('.list-filters')?.parentElement?.getBoundingClientRect();
    if (row && Math.min(hi, row.right) - Math.max(lo, row.left) >= width) {
        return [Math.max(lo, row.left), Math.min(hi, row.right)];
    }
    return [lo, hi];
};

// A panel hung under its button. The bottom sheet of a phone (position: fixed) keeps its own place.
const place = (panel) => {
    // taking the height limit off for a moment must not lose how far the member had scrolled
    const held = [panel, ...panel.querySelectorAll('.list-pop-scroll')].map((el) => [el, el.scrollTop]);
    panel.style.removeProperty('left');
    panel.style.removeProperty('right');
    panel.style.removeProperty('max-width');
    panel.style.removeProperty('max-height');
    if (!shown(panel) || getComputedStyle(panel).position !== 'absolute' || !panel.offsetParent) {
        return;
    }
    const width = panel.getBoundingClientRect().width;
    const [lo, hi] = room(panel, width);
    const used = Math.min(width, hi - lo);
    used < width && (panel.style.maxWidth = used + 'px');
    panel.style.left = placeLeft(panel.offsetParent.getBoundingClientRect(), used, lo, hi) + 'px';
    panel.style.right = 'auto';
    const box = panel.getBoundingClientRect();
    const left = window.innerHeight - box.top - 12;
    if (left < box.height) {
        panel.style.maxHeight = Math.max(240, left) + 'px';
    }
    held.forEach(([el, top]) => top > 0 && (el.scrollTop = top));
};

// The words of the one button: «Lọc» where it stands alone, «Lọc thêm» beside the section buttons.
const nameButton = (root, more) => {
    const button = root.querySelector(':scope > [data-lf-one] > button[data-lf]');
    if (!button) {
        return;
    }
    const n = [...button.querySelectorAll('[data-lf-n]')].find(shown)?.textContent.trim() ?? '';
    const name = more ? (n === '' ? button.dataset.more : button.dataset.moreOn.replace(':n', n)) : (button.dataset.name ?? '');
    button.ariaLabel = name || null;
    button.title = more ? name : (button.dataset.title ?? '');
};

// Measures again from scratch, so it may run after any change (window, text size, a live update).
const fit = (root) => {
    if (!root?.isConnected) {
        return;
    }
    const secs = [...root.querySelectorAll(':scope > [data-lf-sec]')];
    const one = root.querySelector(':scope > [data-lf-one]');
    secs.forEach((el) => el.removeAttribute('data-ov'));
    root.dataset.fmore = '0';
    root.style.removeProperty('--list-more-w');
    // a button whose panel is open comes first, so it is the last to give way: the member is in it. Asked of Alpine, not
    // of the screen: a live update may have left its panel not yet shown
    const open = secs.filter((el) => window.Alpine?.$data(el).open);
    const row = [...open, ...secs.filter((el) => shown(el) && !open.includes(el))];
    // below the row's width only the «Lọc» button stands there, and a list that folds its filters into it keeps it
    if (one && !shown(one)) {
        const held = [...root.querySelectorAll('[data-lf-only]')].some((el) => getComputedStyle(el).display !== 'none');
        const gap = parseFloat(getComputedStyle(root).columnGap) || 0;
        const widths = row.map((el) => el.getBoundingClientRect().width);
        const avail = () => root.getBoundingClientRect().width;
        let n = held ? -1 : fitCount(widths, gap, avail(), Infinity);
        if (n !== row.length) {
            // «Lọc thêm» keeps its own room: the search gives way (down to its least width) before the button would
            root.dataset.fmore = '1';
            const more = one.getBoundingClientRect().width;
            root.style.setProperty('--list-more-w', more + 'px');
            n = fitCount(widths, gap, avail(), more, true);
            // the search giving way must not bring back the last button beside «Lọc thêm»: it would then hide nothing
            n = Math.max(open.length, Math.min(n, row.length - !held));
        }
        row.slice(n).forEach((el) => el.setAttribute('data-ov', '1'));
    }
    nameButton(root, root.dataset.fmore === '1');
    root.querySelectorAll('[data-lf-pop]').forEach((panel) => shown(panel) && place(panel));
};

if (typeof window !== 'undefined') {
    window.bsListTools = { fitCount, placeLeft, place, fit };
}
