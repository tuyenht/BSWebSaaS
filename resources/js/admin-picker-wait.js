// The shared «Chọn ảnh» picker (partials/media-picker-modal.blade.php, a Livewire island) answers a
// click at once and never twice:
// - an opener (an action of the picker's island named open…Picker, e.g. openCoverPicker; the picker's own
//   openPickerTrash / openPickerSource / openPickerDetail run inside an open picker and are not openers) shows the picker's
//   waiting frame ([data-picker-wait], design 13 «Khi vừa bấm mở hộp») on the spot; the island's answer
//   draws the picker over it, and an answer that opens nothing (a refusal) hides it again;
// - the frame's data-state: loading, then slow after SLOW_MS with no answer («Tải lại»), or failed when
//   the request fails (an error answer, an expired page, a lost connection: «Thử lại» / «Đóng»). Livewire's
//   own error dialog is not shown for it, so nothing on the page is touched. «Tải lại» and «Thử lại»
//   drop the turn on its way (Livewire cancels it: its answer, however late, is never drawn) and send
//   the same opener again as a new turn;
// - Escape, ✕, «Hủy», «Đóng» or a click beside the frame (not the second tap of a double tap) hides it,
//   and a picker that arrives after that closes at once;
// - while an action of the picker is on its way, the element it came from cannot send another, and
//   while an opener is on its way no other opener of that page can. Livewire marks the clicked element
//   [data-loading] meanwhile. The shared guard (admin-click-guard.js, hooked first) already drops a second
//   click on any element; this one keeps its own for the picker and adds the one-opener-at-a-time rule.
//   Both drop through drop(), so a click Livewire had queued is not sent later after all.
// `node --test tests/js/admin-picker-wait.test.mjs`.

import { drop } from './admin-click-guard.js';

const ISLAND = 'mediaPicker';
// the second tap of a double tap lands on the frame: a click on it this soon is not a way out
export const QUIET_MS = 600;
// no answer after this long: the frame says so and offers «Tải lại»
export const SLOW_MS = 8000;
const sending = new WeakSet();
const opening = new WeakMap();

export const forPicker = (action) => action?.metadata?.island?.name === ISLAND;
export const opens = (action) => forPicker(action) && typeof action.name === 'string' && /^open[A-Z]\w*Picker$/.test(action.name);

// the component's own element of that kind, not one inside a nested component
function ownOf(component, selector) {
    const root = component?.el;
    if (! root || typeof root.querySelectorAll !== 'function') {
        return null;
    }
    return Array.from(root.querySelectorAll(selector)).find((el) => el.closest('[wire\\:id]') === root) ?? null;
}

function setState(frame, state) {
    frame.dataset.state = state;
    // busy only while nothing is said: a screen reader holds back what changes in a busy region
    frame.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
}

function focusOpener(frame) {
    const opener = frame.pickerOpener;
    if (opener && opener.isConnected && typeof opener.focus === 'function') {
        opener.focus({ preventScroll: true });
    }
}

// the frame's inside lives in its own file (admin-picker-wait-frame.js), fetched as soon as a page
// has a picker, so admin pages without one never load it
let draw = null;
let drawing = null;
let source = () => import('./admin-picker-wait-frame.js');
export function loadDrawing() {
    drawing ??= source().then((m) => {
        draw = m.build;
        return draw;
    }, (error) => {
        // not fetched (the network, or a newer release's files): the next show asks again
        drawing = null;
        throw error;
    });
    return drawing;
}

// tests only: start again without the drawing, fetched from `from`
export function forgetDrawing(from) {
    draw = null;
    drawing = null;
    source = from;
}

function drawn(wait) {
    const frame = wait.frame;
    if (draw) {
        draw(frame);
        return;
    }
    // clicked before the file arrived (a few milliseconds): the backdrop now, the inside when it lands
    loadDrawing().then((build) => {
        build(frame);
        if (! frame.hidden && frame.dataset.state === 'failed') {
            frame.querySelector('[role="alert"] [data-wait-retry]')?.focus();
        }
    }, () => {
        // no inside to show: this turn goes on as if there were no frame (the picker when it is in,
        // Livewire's own word when it fails), never an empty backdrop
        if (frame.pickerWait === wait) {
            wait.bare = true;
            clearTimeout(wait.timer);
            hide(frame);
            if (wait.done) {
                focusOpener(frame);
            }
        }
    });
}

function show(wait, doc) {
    const frame = wait.frame;
    if (! frame) {
        return;
    }
    drawn(wait);
    if (! frame.pickerOnKey) {
        // a new run of the frame (not a «Tải lại» in it): remember where the user was
        const active = doc.activeElement;
        frame.pickerOpener = active && active !== doc.body && ! frame.contains(active) ? active : null;
        frame.pickerShownAt = Date.now();
        frame.pickerOnKey = (e) => {
            if (e.key === 'Escape') {
                dismiss(frame);
            }
        };
        frame.pickerOnClick = (e) => {
            const target = e.target;
            if (target === frame) {
                if (Date.now() - frame.pickerShownAt >= QUIET_MS) {
                    dismiss(frame);
                }
                return;
            }
            if (typeof target?.closest !== 'function') {
                return;
            }
            if (target.closest('[data-wait-retry]')) {
                retry(frame);
            } else if (target.closest('[data-wait-close]')) {
                dismiss(frame);
            }
        };
        frame.addEventListener('click', frame.pickerOnClick);
        doc.defaultView?.addEventListener('keydown', frame.pickerOnKey);
    }
    frame.pickerWait = wait;
    setState(frame, 'loading');
    wait.timer = setTimeout(() => {
        if (frame.pickerWait === wait && ! wait.done) {
            setState(frame, 'slow');
        }
    }, SLOW_MS);
    frame.hidden = false;
}

function hide(frame) {
    frame.removeEventListener('click', frame.pickerOnClick);
    frame.ownerDocument.defaultView?.removeEventListener('keydown', frame.pickerOnKey);
    frame.pickerOnClick = null;
    frame.pickerOnKey = null;
    frame.pickerWait = null;
    frame.pickerAgain = false;
    frame.hidden = true;
    setState(frame, 'loading');
}

function dismiss(frame) {
    const wait = frame.pickerWait;
    if (wait) {
        wait.dismissed = true;
        clearTimeout(wait.timer);
    }
    hide(frame);
    focusOpener(frame);
}

// the same opener again, as a new turn of the island (the guard below shows the frame for it); an
// opener carries no metadata beyond its island (wire:island), so the island and the params are the call
function refire(action) {
    const island = action.metadata?.island;
    const wire = action.component?.$wire;
    if (! island || typeof wire?.$island !== 'function') {
        return;
    }
    const call = wire.$island(island.name, island)[action.name];
    if (typeof call === 'function') {
        call(...(action.params ?? []));
    }
}

// «Tải lại» (slow) and «Thử lại» (failed): only one turn at a time
function retry(frame) {
    const wait = frame.pickerWait;
    const state = frame.dataset.state;
    if (! wait || (state !== 'slow' && state !== 'failed')) {
        return;
    }
    wait.retired = true;
    clearTimeout(wait.timer);
    if (! wait.done) {
        // its answer, however late, is never drawn: Livewire drops a cancelled request's answer
        wait.action.cancel();
    }
    opening.delete(wait.action.component);
    // focus stays in the frame (the button pressed is about to hide); the picker that arrives
    // gives it back to the opener
    frame.querySelector('[data-wait-close]')?.focus({ preventScroll: true });
    frame.pickerAgain = true;
    refire(wait.action);
}

// a picker drawn after its frame was dismissed closes the way its own ✕ does (focus back, server told)
function closeArrived(component, win) {
    const root = ownOf(component, '[data-picker-root]');
    const data = root && win?.Alpine?.$data ? win.Alpine.$data(root) : null;
    if (data && typeof data.close === 'function') {
        data.close();
    }
}

export function guard({ action, onFinish, onError, onFailure }, doc = document) {
    if (! forPicker(action) || action.isCancelled?.()) {
        return;
    }
    // a click (wire:click) only: a field's typing (wire:model) must never be dropped
    const el = action.origin?.directive?.value === 'click' ? action.origin.el ?? null : null;
    const opener = opens(action);
    if ((el && sending.has(el)) || (opener && opening.has(action.component))) {
        drop(action);
        return;
    }
    if (el) {
        sending.add(el);
    }
    const frame = opener ? ownOf(action.component, '[data-picker-wait]') : null;
    const again = frame?.pickerAgain === true;
    const wait = frame ? { frame, action, dismissed: false, failed: false, handedOver: false, bare: false, retired: false, done: false, timer: null } : null;
    if (wait) {
        opening.set(action.component, wait);
        show(wait, doc);
        frame.pickerAgain = false;
        onError?.(({ response, preventDefault }) => {
            // with no inside drawn yet there is nothing to say it with: Livewire says it
            if (wait.bare || ! draw) {
                return;
            }
            if (again && response?.status === 419) {
                // the page itself has expired and trying again cannot help: Livewire asks to reload it
                // (the page's guard for unsaved work asks first)
                wait.handedOver = true;
                return;
            }
            wait.failed = true;
            // the frame says it; Livewire's own dialog (or its reload on an expired page) is not shown
            preventDefault?.();
        });
        onFailure?.(() => {
            wait.failed = true;
        });
    }
    onFinish(() => {
        if (el) {
            sending.delete(el);
        }
        if (! wait) {
            return;
        }
        wait.done = true;
        clearTimeout(wait.timer);
        if (opening.get(action.component) === wait) {
            opening.delete(action.component);
        }
        if (wait.retired || wait.bare) {
            return;
        }
        if (wait.dismissed) {
            if (! wait.failed) {
                closeArrived(action.component, doc.defaultView);
            }
            return;
        }
        if (wait.failed) {
            setState(frame, 'failed');
            frame.hidden = false;
            frame.querySelector('[role="alert"] [data-wait-retry]')?.focus();
            return;
        }
        hide(frame);
        if (wait.handedOver) {
            focusOpener(frame);
        }
    });
}

let hooked = false;
function hook() {
    if (document.querySelector('[data-picker-wait]')) {
        loadDrawing().catch(() => {});
    }
    if (hooked || typeof window.Livewire?.interceptAction !== 'function') {
        return;
    }
    hooked = true;
    window.Livewire.interceptAction((args) => guard(args));
}
document.addEventListener('livewire:init', hook);
// a page reached through wire:navigate fetches the drawing too, before its first click
document.addEventListener('livewire:navigated', () => {
    if (document.querySelector('[data-picker-wait]')) {
        loadDrawing().catch(() => {});
    }
});
