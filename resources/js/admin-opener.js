// window.bsOpener(root): the element the dialog drawn in `root` gives the focus back to when it closes. It is
// the one that has the focus as the dialog opens; when the page has none by then, the one that had it last.
// A button that waits for the server is turned off meanwhile (wire:loading, a save bar's busy state), and the
// browser drops its focus to <body> before the dialog it asked for opens.

/** @param {Document} doc */
export function openerKeeper(doc) {
    let last = null;
    doc.addEventListener('focusin', (e) => {
        last = e.target;
    }, true);
    // a press somewhere else leaves that element; one on it gives no new focusin, so it is kept
    doc.addEventListener('pointerdown', (e) => {
        if (last && !last.contains(e.target)) {
            last = null;
        }
    }, true);

    return (root) => {
        const now = doc.activeElement;
        if (now && now !== doc.body) {
            return now;
        }

        return last && last.isConnected && !root.contains(last) ? last : now;
    };
}

if (typeof document !== 'undefined') {
    window.bsOpener = openerKeeper(document);
}
