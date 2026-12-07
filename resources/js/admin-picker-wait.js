// The shared «Chọn ảnh» picker (partials/media-picker-modal.blade.php, a Livewire island) answers a
// click at once and never twice:
// - an opener (an action of the picker's island named open…Picker, e.g. openCoverPicker; the picker's own
//   openPickerTrash / openPickerSource / openPickerDetail run inside an open picker and are not openers) shows the picker's
//   empty, busy frame ([data-picker-wait]) on the spot; the island's answer draws the picker over it,
//   and an answer that opens nothing (a refusal, a lost connection) hides it again. Escape or a click
//   beside the frame (not the second tap of a double tap) hides it, and a picker that arrives after
//   that closes at once;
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

function show(wait, doc) {
    const frame = wait.frame;
    if (! frame) {
        return;
    }
    wait.onKey = (e) => {
        if (e.key === 'Escape') {
            dismiss(wait);
        }
    };
    wait.onClick = (e) => {
        if (e.target === frame && Date.now() - wait.shownAt >= QUIET_MS) {
            dismiss(wait);
        }
    };
    frame.addEventListener('click', wait.onClick);
    doc.defaultView?.addEventListener('keydown', wait.onKey);
    wait.shownAt = Date.now();
    frame.hidden = false;
}

function hide(wait) {
    const frame = wait.frame;
    if (! frame) {
        return;
    }
    frame.removeEventListener('click', wait.onClick);
    frame.ownerDocument.defaultView?.removeEventListener('keydown', wait.onKey);
    frame.hidden = true;
}

function dismiss(wait) {
    wait.dismissed = true;
    hide(wait);
}

// a picker drawn after its frame was dismissed closes the way its own ✕ does (focus back, server told)
function closeArrived(component, win) {
    const root = ownOf(component, '[data-picker-root]');
    const data = root && win?.Alpine?.$data ? win.Alpine.$data(root) : null;
    if (data && typeof data.close === 'function') {
        data.close();
    }
}

export function guard({ action, onFinish }, doc = document) {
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
    const wait = opener ? { frame: ownOf(action.component, '[data-picker-wait]'), dismissed: false } : null;
    if (wait) {
        opening.set(action.component, wait);
        show(wait, doc);
    }
    onFinish(() => {
        if (el) {
            sending.delete(el);
        }
        if (! wait) {
            return;
        }
        opening.delete(action.component);
        hide(wait);
        if (wait.dismissed) {
            closeArrived(action.component, doc.defaultView);
        }
    });
}

let hooked = false;
function hook() {
    if (hooked || typeof window.Livewire?.interceptAction !== 'function') {
        return;
    }
    hooked = true;
    window.Livewire.interceptAction((args) => guard(args));
}
document.addEventListener('livewire:init', hook);
