// Brings a switch into view and focuses it, for a button that opens the card the switch sits in
// (window.bsShowSwitch). It never flips it. `node --test tests/js/admin-show-switch.test.mjs`.

const TRIES = 50;
const WAIT = 60;
// Asking more often would fight a dialog that means to keep the focus.
const ASKS = 5;

let latest = 0;

/**
 * Looks for `#id` inside `root` until it has taken the focus and still holds it at the next look (something
 * else on the page may take it back), then ends for good. Also ends when the tries run out, when `root` has
 * left the page, when a newer call has started, or after ASKS asks (the focus then stays where the page
 * put it).
 * @param {HTMLElement} root
 * @param {string} id
 * @param {Promise<unknown>|null} [ready] looking starts once this has settled, resolved or rejected
 */
export function showSwitch(root, id, ready = null) {
    let left = TRIES;
    let asks = 0;
    const mine = ++latest;
    const look = () => {
        if (mine !== latest || !root.isConnected) {
            return;
        }
        const el = root.querySelector(`#${id}`);
        if (asks > 0 && el && document.activeElement === el) {
            return;
        }
        if (el && !el.disabled && el.offsetParent !== null) {
            if (asks === ASKS) {
                return;
            }
            asks++;
            el.scrollIntoView({ block: 'center' });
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

window.bsShowSwitch = showSwitch;
