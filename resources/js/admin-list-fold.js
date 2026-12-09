// The one name-column rule for every table-style admin list: the name text keeps at least 350px, plus 14px
// for each pixel of the member's text-size boost. Side columns fold into the line under the name, in the
// order given, until the name has that room. Screens call window.bsListFold from their Alpine state.

const nameMin = (boost = 0) => 350 + 14 * boost;

// textW: room the name text has with every column shown; cols: [[key, width], …] in folding order;
// returns the keys to fold. A column with no width (not drawn) is skipped and frees nothing.
const nameFold = (textW, cols, boost = 0) => {
    const min = nameMin(boost);
    const out = [];

    for (let i = 0; i < cols.length && textW < min; i++) {
        if (!(cols[i][1] > 0)) {
            continue;
        }
        textW += cols[i][1];
        out.push(cols[i][0]);
    }

    return out;
};

// The product list's wide-window rule: from a 1366px window up, the side columns stand as columns only while
// together they take no more than the table gained over its width in a 1366px window (spare); otherwise they
// fold, in the given order, until they fit. At 1366 itself every side column sits in the line under the name.
// spare: from wideSpare (null below 1366: the rule does not apply); folded: keys the name rule folded already.
const wideFold = (spare, cols, folded = []) => {
    if (spare === null) {
        return [];
    }
    const live = cols.filter(([k, w]) => w > 0 && !folded.includes(k));
    let x = live.reduce((a, [, w]) => a + w, 0);
    const out = [];

    for (let i = 0; i < live.length && x > spare + 0.5; i++) {
        x -= live[i][1];
        out.push(live[i][0]);
    }

    return out;
};

// How much wider the list is than it would be in a 1366px window of the same shell (null below 1366). With no
// capped box around it, that is the window past 1366; inside a box held at its max-width (a px cap only), it is
// what that box gains over the width it would have at 1366.
const wideSpare = (el, vw = window.innerWidth || document.documentElement.clientWidth) => {
    if (!(vw >= 1366)) {
        return null;
    }
    let cap = null;
    let mw = 0;
    for (let e = el; e && e !== document.body && e !== document.documentElement; e = e.parentElement) {
        const m = getComputedStyle(e).maxWidth;
        if (m.endsWith('px') && e.getBoundingClientRect().width >= parseFloat(m) - 1) {
            cap = e;
            mw = parseFloat(m);
        }
    }
    if (!cap) {
        return vw - 1366;
    }
    const p = cap.parentElement;
    const ps = getComputedStyle(p);
    const inner = p.clientWidth - (parseFloat(ps.paddingLeft) || 0) - (parseFloat(ps.paddingRight) || 0);

    return Math.max(0, cap.getBoundingClientRect().width - Math.min(mw, 1366 - (vw - inner)));
};

// The text-size boost in px, read from the shared token (stored in rem, 16px per rem).
const boostPx = () => (parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--user-text-boost')) || 0) * 16;

window.bsListFold = { nameMin, nameFold, wideFold, wideSpare, boostPx };
