// Every admin click that calls the server is sent once. Livewire (4.4) queues a second click on an element
// whose first click is still on its way and sends it afterwards, so a nervous double tap made two saves, two
// copies, two posts. Here, while a wire:click's action is on its way:
// - another click on that same element is dropped cleanly (no request; its promise rejects quietly);
// - the element carries aria-busy="true" (no admin button style reads it; the owner's busy look on .sx-ud-b and the builder's library tiles does, by design), and a wire:submit
//   form's submit button does too.
// Left alone:
// - actions with no element of their own ($wire.x() from Alpine, a keyboard shortcut, a dispatched event, a
//   field's typing, wire:change, polls);
// - a field (a checkbox, a radio, a select…) with a wire:click: the browser changes its own state on every
//   click, so a dropped click would leave it showing a choice the server never got.
// Marked busy but never dropped:
// - an element inside or carrying [data-repeat] (a stepper or a move button meant to be pressed again and again);
// - a wire:submit send: Livewire itself disables the form's submit buttons and makes its fields read-only
//   until the answer is in, so only its submit button's aria-busy is added here.
// An action whose answer leaves the page (a redirect) keeps its element guarded until the next page is in
// (at most HOLD_MS), so the moment between the answer and the new page cannot send a second one.
// The «Chọn ảnh» picker (admin-picker-wait.js) keeps its own guard for its openers; both drop through drop().
// `node --test tests/js/admin-click-guard.test.mjs`.

export const REPEAT = '[data-repeat]';
export const HOLD_MS = 10000;
const FIELDS = ['INPUT', 'SELECT', 'TEXTAREA', 'OPTION'];

// element → { n: its actions on their way, mine: the aria-busy was put here }
const live = new Map();
// action → { el, rec, held, done }
const byAction = new WeakMap();

// Drop an action without a request. Livewire may already have queued it behind the request on its way
// (action.defer() + action.fire() once that request finishes): its fire becomes a no-op too, else the
// queued click would still be sent after its promise was rejected.
export function drop(action) {
    action.fire = () => {};
    action.cancel();
}

// the element a click or a form send came from, and the one that shows it is on its way
// (as Livewire picks the one it marks [data-loading]: a form send shows on its submit button)
export function originOf(action) {
    const origin = action?.origin;
    const kind = origin?.directive?.value;
    if ((kind !== 'click' && kind !== 'submit') || ! origin.el || typeof origin.el.closest !== 'function') {
        return null;
    }
    const shown = Object.prototype.hasOwnProperty.call(origin, 'targetEl') ? origin.targetEl : origin.el;
    return { kind, el: origin.el, shown: shown ?? null };
}

export function guarded(from) {
    return from.kind === 'click' && from.el.closest(REPEAT) === null;
}

function release(el, rec) {
    if (live.get(el) !== rec) {
        return; // already cleared by a new page
    }
    rec.n -= 1;
    if (rec.n > 0) {
        return;
    }
    live.delete(el);
    if (rec.mine && el.getAttribute('aria-busy') === 'true') {
        el.removeAttribute('aria-busy');
    }
}

export function guard({ action, onFinish }) {
    const from = originOf(action);
    if (! from || FIELDS.includes(from.el.tagName) || action.isCancelled?.()) {
        return;
    }
    if (guarded(from) && live.has(from.el)) {
        drop(action);
        return;
    }
    const el = from.shown; // a click's own element; a form send's submit button
    if (! el || typeof el.setAttribute !== 'function') {
        return;
    }
    let rec = live.get(el);
    if (! rec) {
        // an element whose aria-busy its own screen keeps (x-bind:aria-busy, wire:loading.attr) is left to it
        rec = { n: 0, mine: ! el.hasAttribute('aria-busy') };
        live.set(el, rec);
        if (rec.mine) {
            el.setAttribute('aria-busy', 'true');
        }
    }
    rec.n += 1;
    const info = { el, rec, held: false, done: false };
    byAction.set(action, info);
    onFinish(() => {
        if (info.done) {
            return;
        }
        info.done = true;
        if (info.held) {
            setTimeout(() => release(el, rec), HOLD_MS); // a timer left after a new page finds nothing to release
            return;
        }
        release(el, rec);
    });
}

// a request whose answer leaves the page: its actions keep their elements until the next page is in
export function leaving(request) {
    for (const message of request?.messages ?? []) {
        for (const action of message.actions ?? []) {
            const info = byAction.get(action);
            if (info) {
                info.held = true;
            }
        }
    }
}

// a new page (wire:navigate, or a page the back button brings back from the browser's cache): nothing is on its way
export function reset() {
    for (const [el, rec] of live) {
        if (rec.mine && el.getAttribute('aria-busy') === 'true') {
            el.removeAttribute('aria-busy');
        }
    }
    live.clear();
}

let hooked = false;
function hook() {
    const lw = window.Livewire;
    if (hooked || typeof lw?.interceptAction !== 'function') {
        return;
    }
    hooked = true;
    lw.interceptAction((args) => guard(args));
    if (typeof lw.interceptRequest === 'function') {
        lw.interceptRequest(({ request, onRedirect }) => onRedirect(() => leaving(request)));
    }
}
document.addEventListener('livewire:init', hook);
document.addEventListener('livewire:navigated', reset);
window.addEventListener('pageshow', (e) => {
    if (e.persisted) {
        reset();
    }
});
