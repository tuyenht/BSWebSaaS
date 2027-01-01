// A link to another admin screen opens the exact place it names: `/admin/…#google-search-console` leads to
// the element with `data-jump="google-search-console"` (case is ignored and `_` reads as `-`). The closed
// containers around it are opened, it is scrolled to the middle and what `data-jump-focus` marks takes the
// focus, else its first field, else its first button, else the place itself. An unknown fragment does nothing.
//
// Containers: a <details> is opened here; an Alpine fold or tab listens for `bs-jump-open`, which bubbles
// from the target, and opens itself. A fold is never clicked, as that could close it.
//
// RULE for `data-jump-on`: a switch so marked is pressed once on arrival when it is off and enabled. Put it
// ONLY on a switch that changes an unsaved draft, never on one that saves at once.
//
// Content drawn above the place just after the jump (a part loaded by `wire:init`) is scrolled past again.
// The person comes first: a click, a key or a scroll of theirs ends the jump, and so does leaving the page.
// Going back or forward in history, or loading the page again, never jumps again (JUMPED). `node --test tests/js/admin-jump.test.mjs`.
import { seek, stopSeeking } from './admin-show-switch.js';

// A screen may draw its place only after a round trip (a lazy part, the fields a switch reveals).
const TRIES = 100;
// Looks a pressed switch is given to turn on before what is there is focused instead.
const SWITCHING = 80;
const FIELDS = 'input:not([type="hidden"]), select, textarea, [role="switch"]';
const FOCUSABLE = 'a[href], button, input, select, textarea, summary, [tabindex]';

// Kept in the history entry a jump was made for: whoever comes back to it finds what they left.
const JUMPED = 'bsJumped';

const name = (value) => value.toLowerCase().replaceAll('_', '-');
const usable = (el) => !el.disabled && el.offsetParent !== null;

function wanted() {
    try {
        return name(decodeURIComponent(window.location.hash.slice(1)));
    } catch {
        return '';
    }
}

function open(target) {
    for (let fold = target.closest('details'); fold; fold = fold.parentElement?.closest('details')) {
        fold.open = true;
    }
    target.dispatchEvent(new window.CustomEvent('bs-jump-open', { bubbles: true }));
}

function focusOf(target) {
    const marked = target.matches('[data-jump-focus]') ? [target] : [...target.querySelectorAll('[data-jump-focus]')];
    const found = marked.find(usable) ?? [...target.querySelectorAll(FIELDS)].find(usable)
        ?? [...target.querySelectorAll('button')].find(usable) ?? target;
    if (usable(found) && !found.matches(FOCUSABLE)) {
        found.setAttribute('tabindex', '-1');
        found.addEventListener('blur', () => found.removeAttribute('tabindex'), { once: true });
    }

    return found;
}

const here = () => window.location.pathname + window.location.hash;
const jumped = () => window.history.state?.[JUMPED] === here();

export function jump() {
    const place = wanted();
    if (place === '') {
        return;
    }
    window.history.replaceState({ ...window.history.state, [JUMPED]: here() }, '');
    go(place);
}

function go(place) {
    let pressed = false;
    let waited = 0;
    seek(document.body, () => {
        const target = [...document.querySelectorAll('[data-jump]')].find((el) => name(el.dataset.jump) === place);
        if (!target) {
            return null;
        }
        open(target);
        // the switch of this very place, not of a smaller place inside it
        const toggle = [target, ...target.querySelectorAll('[data-jump-on]')]
            .find((el) => el.matches('[data-jump-on]') && el.closest('[data-jump]') === target);
        if (toggle && toggle.getAttribute('aria-checked') === 'false' && !toggle.disabled) {
            if (!pressed) {
                if (usable(toggle)) {
                    pressed = true;
                    toggle.click();
                }

                return null;
            }
            if (waited++ < SWITCHING) {
                return null;
            }
        }

        return focusOf(target);
    }, {
        tries: TRIES,
        follow: true,
        scroll: () => ({
            block: 'center',
            behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
        }),
    });
}

// A screen opened from a place of another one names it: `data-jump-back="/admin/…#place"`. Who then goes to
// that address by any way, the browser's Back included, returns to the place; any other screen forgets it.
const BACK = 'bsJumpBack';

function comeBack() {
    const from = document.querySelector('[data-jump-back]')?.dataset.jumpBack ?? '';
    let left = '';
    try {
        left = window.sessionStorage.getItem(BACK) ?? '';
        if (from === '') {
            window.sessionStorage.removeItem(BACK);
        } else {
            window.sessionStorage.setItem(BACK, from);
        }
    } catch {
        return false; // no storage: the page opens as it always does
    }
    const [path, place] = left.split('#');
    // a link that names a place of its own goes there; the address of a Back may still carry the one it came by
    if (from !== '' || !place || path !== window.location.pathname || (window.location.hash !== '' && !returning)) {
        return false;
    }
    go(name(place));

    return true;
}

// Set while the browser is moving through history: the person returns to what they left, so nothing jumps.
let returning = false;
let firstLoad = true;

document.addEventListener('livewire:navigate', (event) => {
    stopSeeking();
    returning = event.detail?.history === true;
});

// Livewire fires this on the first load too.
document.addEventListener('livewire:navigated', () => {
    // A visit by a link is a new arrival, also one to the address already open, where the entry and its state stay.
    const again = firstLoad && jumped();
    firstLoad = false;
    if (!comeBack() && !returning && !again) {
        jump();
    }
    // after the `hashchange` the same traversal may still fire
    setTimeout(() => { returning = false; }, 0);
});

window.addEventListener('hashchange', () => {
    if (!returning && !jumped()) {
        jump();
    }
});

for (const type of ['pointerdown', 'keydown', 'wheel', 'touchstart']) {
    window.addEventListener(type, stopSeeking, { capture: true, passive: true });
}

// A second press of a link to the place already in the address changes no hash.
document.addEventListener('click', (event) => {
    const link = event.target.closest?.('a[href]');
    if (!link || link.hasAttribute('wire:navigate') || link.target === '_blank' || link.hash === ''
        || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        return;
    }
    if (link.hash === window.location.hash && link.pathname === window.location.pathname && link.search === window.location.search) {
        jump();
    }
});
