// window.bsOpener(root): the element the dialog drawn in `root` gives the focus back to when it closes. It is
// the one that has the focus as the dialog opens; when the page has none by then, the one that had it last.
// A button that waits for the server is turned off meanwhile (wire:loading, a save bar's busy state), and the
// browser drops its focus to <body> before the dialog it asked for opens.
//
// window.bsFocusBack(root, pick): called as that dialog closes, focuses what `pick` answers once the dialog's
// focus trap (x-trap) has let go. Sooner does not hold: a trap still on pulls the focus back into the dialog,
// and a trap that ends gives it, a timer later, to what had it as the trap started, which is a control of the
// dialog when a screen focused one itself on open. The dialog then hides and the focus falls to <body>.
//
// Nothing is focused when the close is the page being left: wire:navigate (browser Back too) takes a dialog
// off its page as it swaps the <body>, and what `pick` would find then belongs to the next page.
//
// window.bsTakeFocus(el): el.focus() that also works after a press in a frame of the page (the builder's
// preview). In Firefox the first focus() called while a frame's page holds the focus only takes it away from
// there: this page is left with the empty frame as its focus, and the next call works.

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

/**
 * Two timers: the trap ends in the microtasks after the close and sets its own timer there, so the second of
 * these runs after it. The focus is left where it is when something outside the dialog took it meanwhile (a
 * screen's own move, the next dialog); a dialog under this one that holds the opener takes the focus to its
 * first control as this one closes, and that is no reason to leave it.
 *
 * @param {Document} doc
 */
export function focusBack(doc) {
    return (root, pick, options) => {
        const page = doc.body;
        setTimeout(() => setTimeout(() => {
            if (doc.body !== page) {
                return;
            }
            const to = pick();
            if (!to || !to.isConnected) {
                return;
            }
            const at = doc.activeElement;
            const moved = at && at !== doc.body && !root.contains(at);
            if (moved && !at.closest('[aria-modal=true]')?.contains(to)) {
                return;
            }
            to.focus(options);
        }));
    };
}

/**
 * The frame that has the focus of `doc` with nothing in it that holds it, or null. A page of another site
 * cannot be asked and counts as holding it.
 *
 * @param {Document} doc
 */
export function emptyFrame(doc) {
    const at = doc?.activeElement;
    try {
        return at?.tagName === 'IFRAME' && at.contentDocument && doc.hasFocus() && !at.contentDocument.hasFocus() ? at : null;
    } catch {
        return null;
    }
}

/** @param {Document} doc */
export function focusTaker(doc) {
    return (el, options) => {
        el?.focus(options);
        if (el && emptyFrame(doc) && doc.activeElement !== el) {
            el.focus(options);
        }
    };
}

if (typeof document !== 'undefined') {
    window.bsTakeFocus = focusTaker(document);
    window.bsOpener = openerKeeper(document);
    window.bsFocusBack = focusBack(document);
}
