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

/**
 * Looks for what `find` answers until it has taken the focus and still holds it at the next look (something
 * else on the page may take it back), then ends for good. Also ends when the tries run out, when `root` has
 * left the page, when a newer call or stopSeeking() has come, or after ASKS asks (the focus then stays where
 * the page put it). Shared with admin-jump.js, so the two never pull the focus against each other.
 * @param {HTMLElement} root
 * @param {() => HTMLElement|null} find
 * @param {{ready?: Promise<unknown>|null, tries?: number, scroll?: () => ScrollIntoViewOptions}} [options]
 *   looking starts once `ready` has settled, resolved or rejected
 */
export function seek(root, find, { ready = null, tries = TRIES, scroll = () => ({ block: 'center' }) } = {}) {
    let left = tries;
    let asks = 0;
    const mine = ++latest;
    const look = () => {
        if (mine !== latest || !root.isConnected) {
            return;
        }
        const el = find();
        if (asks > 0 && el && document.activeElement === el) {
            return;
        }
        if (el && !el.disabled && el.offsetParent !== null) {
            if (asks === ASKS) {
                return;
            }
            asks++;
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
