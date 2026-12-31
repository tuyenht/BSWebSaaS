// Brings a switch into view and focuses it, for a button that opens the card the switch sits in
// (window.bsShowSwitch). It never flips it. `node --test tests/js/admin-show-switch.test.mjs`.

const TRIES = 50;
const WAIT = 60;
// Asking more often would fight a dialog that means to keep the focus.
const ASKS = 5;

let latest = 0;

/** Ends whatever is still being looked for: the person has acted, or the page is being left. */
export function stopSeeking() {
    latest++;
}

// The distance from the top of the page's content, which scrolling leaves as it is.
function placeOf(el) {
    let top = el.getBoundingClientRect().top;
    for (let box = el.parentElement; box; box = box.parentElement) {
        top += box.scrollTop;
    }

    return top;
}

// In a column that stays on screen (sticky or fixed) scrolling leaves the place where it is in the window, so the
// sum above would read every scroll as new content and follow the page to its end.
function pinned(el) {
    for (let box = el; box; box = box.parentElement) {
        const position = box.ownerDocument.defaultView?.getComputedStyle(box).position;
        if (position === 'sticky' || position === 'fixed') {
            return true;
        }
    }

    return false;
}

/**
 * Looks for what `find` answers until it has taken the focus and still holds it at the next look (something
 * else on the page may take it back), then ends for good. Also ends when the tries run out, when `root` has
 * left the page, when a newer call or stopSeeking() has come, or after ASKS asks (the focus then stays where
 * the page put it). Shared with admin-jump.js, so the two never pull the focus against each other.
 * @param {HTMLElement} root
 * @param {() => HTMLElement|null} find
 * @param {{ready?: Promise<unknown>|null, tries?: number, scroll?: () => ScrollIntoViewOptions, follow?: boolean}} [options]
 *   looking starts once `ready` has settled, resolved or rejected; with `follow`, the tries left after the focus
 *   is held go to scrolling to the place again whenever content drawn late has moved it in the page
 */
export function seek(root, find, { ready = null, tries = TRIES, scroll = () => ({ block: 'center' }), follow = false } = {}) {
    let left = tries;
    let held = null;
    let at = 0; // where the place stood in the page when it was last scrolled to
    let asks = 0;
    const mine = ++latest;
    const look = () => {
        if (mine !== latest || !root.isConnected) {
            return;
        }
        const el = held ?? find();
        if (asks > 0 && el && document.activeElement === el) {
            if (!follow || pinned(el)) {
                return;
            }
            held = el;
            // a pixel or two is rounding while the scroll runs, not new content
            if (Math.abs(placeOf(el) - at) > 2) {
                at = placeOf(el);
                el.scrollIntoView(scroll());
            }
        } else if (held) {
            return;
        } else if (el && !el.disabled && el.offsetParent !== null) {
            if (asks === ASKS) {
                return;
            }
            asks++;
            if (follow) {
                at = placeOf(el);
            }
            el.scrollIntoView(scroll());
            el.focus({ preventScroll: true });
        }
        if (left > 0) {
            left--;
            setTimeout(look, WAIT);
        }
    };
    const start = () => setTimeout(look, WAIT);
    Promise.resolve(ready).then(start, start);
}

/**
 * Brings `#id` inside `root` into view and focuses it (seek).
 * @param {HTMLElement} root
 * @param {string} id
 * @param {Promise<unknown>|null} [ready]
 */
export function showSwitch(root, id, ready = null) {
    seek(root, () => root.querySelector(`#${id}`), { ready });
}

window.bsShowSwitch = showSwitch;
