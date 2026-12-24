// `x-trap="$drawn(open)"`: a focus trap starts once its box is drawn. x-show draws at the next animation
// frame, which may come after x-trap has already tried to take the focus, and the focus is then lost.
// False at once when the value is false; true two frames after it turned true, if the element is still on
// the page and the value has not turned false meanwhile. Every element that asks has a state of its own,
// kept across a Livewire morph.

/** @param {{ reactive: (o: object) => any }} Alpine */
export function drawnMagic(Alpine) {
    const states = new WeakMap();

    return (el, { cleanup }) => (value) => {
        let state = states.get(el);
        if (!state) {
            state = { drawn: Alpine.reactive({ yes: false }), waiting: false, frame: 0 };
            states.set(el, state);
            cleanup(() => {
                cancelAnimationFrame(state.frame);
                states.delete(el);
            });
        }
        // written without being read on this path, and only read on the other: the effect that asks
        // is never re-run by its own write
        if (!value) {
            cancelAnimationFrame(state.frame);
            state.waiting = false;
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

        return state.drawn.yes;
    };
}

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', () => window.Alpine.magic('drawn', drawnMagic(window.Alpine)));
}
