// `x-trap="$drawn(open)"`: a focus trap starts once its box is drawn. x-show draws at the next animation
// frame, which may come after x-trap has already tried to take the focus, and the focus is then lost.
// True two frames after the value turned true, if the element is still on the page and the value has not
// turned false meanwhile. False at once when the value is false, but for one case: x-trap takes the focus
// 15 ms after it is told true and does not call that off, so a value that turns false inside that wait is
// held true until the wait is over, else the trap stays on a box that is gone.
// Every element that asks has a state of its own, kept across a Livewire morph.
// x-trap calls focus() once, and in Firefox that call is lost when the page of a frame (the builder's preview)
// had the focus (admin-opener.js, bsTakeFocus): once x-trap has had its turn, the box takes it here, on the same control.
import { emptyFrame } from './admin-opener.js';

// longer than the 15 ms of x-trap, so its own timer has run first
const TRAP_STARTS_IN = 25;

const CONTROL = 'a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]:not([tabindex="-1"])';

function takeFromFrame(el) {
    const frame = emptyFrame(el.ownerDocument);
    if (frame && !el.contains(frame)) {
        const shown = Array.from(el.querySelectorAll(CONTROL)).filter((c) => !c.matches(':disabled') && c.getClientRects().length > 0);
        (el.querySelector('[autofocus]') ?? shown[0])?.focus();
    }
}

/** @param {{ reactive: (o: object) => any }} Alpine */
export function drawnMagic(Alpine) {
    const states = new WeakMap();

    return (el, { cleanup }) => (value) => {
        // A Livewire morph runs the expression on its copy of the server's HTML, which is never drawn:
        // it gets the value itself, so x-trap.inert keeps what is behind an open sheet hidden.
        if (!el.isConnected) {
            return !!value;
        }
        let state = states.get(el);
        if (!state) {
            state = { drawn: Alpine.reactive({ yes: false }), waiting: false, frame: 0, toldAt: null, hold: 0, look: 0 };
            states.set(el, state);
            cleanup(() => {
                cancelAnimationFrame(state.frame);
                clearTimeout(state.hold);
                clearTimeout(state.look);
                states.delete(el);
            });
        }
        clearTimeout(state.hold);
        // `drawn.yes` is only written on a path that does not read it, and the timer writes it from
        // outside: the effect that asks is never re-run by its own write
        if (!value) {
            clearTimeout(state.look);
            cancelAnimationFrame(state.frame);
            state.waiting = false;
            const left = state.toldAt === null ? 0 : state.toldAt + TRAP_STARTS_IN - performance.now();
            if (left > 0) {
                state.hold = setTimeout(() => {
                    state.toldAt = null;
                    state.drawn.yes = false;
                }, left);

                return state.drawn.yes;
            }
            state.toldAt = null;
            state.drawn.yes = false;

            return false;
        }
        if (!state.waiting) {
            state.waiting = true;
            state.frame = requestAnimationFrame(() => {
                state.frame = requestAnimationFrame(() => {
                    state.drawn.yes = el.isConnected;
                });
            });
        }
        const yes = state.drawn.yes;
        if (yes && state.toldAt === null) {
            state.toldAt = performance.now();
            // the trap started by its timer calls focus() by one more: the second of these runs after both
            state.look = setTimeout(() => {
                state.look = setTimeout(() => takeFromFrame(el), TRAP_STARTS_IN);
            }, TRAP_STARTS_IN);
        }

        return yes;
    };
}

/**
 * At once when Alpine is already there: a page reached by wire:navigate after a release loads this
 * script when `alpine:init` is long past, and every `$drawn` on it would be undefined.
 */
export function register(win, doc) {
    const add = () => win.Alpine.magic('drawn', drawnMagic(win.Alpine));
    if (win.Alpine) {
        add();
    } else {
        doc.addEventListener('alpine:init', add);
    }
}

if (typeof document !== 'undefined') {
    register(window, document);
}
