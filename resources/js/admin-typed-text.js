// Text typed while the server answers stays in the field. Alpine's x-model (and so wire:model) writes the
// component's value into its field whenever that value changes, the field being typed in included. A text
// field or textarea typed in after a message of its component went out keeps its text when that message's
// answer is drawn, also when the field was left again meanwhile: leaving sends the newer text, and the answer
// to that brings the server's tidied value. Only a tidied copy of what was sent is held back: another value
// means the field now shows another row or was cleared, and the server's value is written.

const TYPES = /^(text(area)?|search|email|url|tel|password|number)$/;
const LEFT = /\.(blur|change|lazy|enter)\b/; // the text reaches the component only then

const out = new Map(); // component id → its messages on their way
const answering = new Map(); // component id → the message whose answer is being drawn
const typed = new Map(); // message on its way → the fields typed in since, each with the text that was sent
const wrapped = new WeakMap(); // field → the writer put round its own
const composing = new WeakSet();

const owner = (el) => {
    for (let n = el; n; n = n._x_teleportBack || n.parentElement) {
        if (n.hasAttribute('wire:id')) {
            return n.getAttribute('wire:id');
        }
    }
};

const words = (v) => String(v ?? '').normalize('NFC').toLowerCase().replace(/\s+/g, '');
const grouped = (v) => (/^-?\d{1,3}([.,]\d{3})+$/.test(v) ? v.replace(/[.,]/g, '') : v); // 90.000 and 90000
// several plain words joined by hyphens: an anchor, a product code. A text with a symbol (@shop) is never one of these
const joined = (v) => (/^[\p{L}\p{N}]+([\s-]+[\p{L}\p{N}]+)+$/u.test(v) ? v.normalize('NFD').toLowerCase().replace(/\p{M}/gu, '').replace(/đ/g, 'd').replace(/[\s-]+/g, '-') : null);

// The ways the server tidies a text: case, spaces, thousands separators, or its words joined by hyphens. A sign, a
// decimal mark, an accent or a symbol that differs is another text: 1.5 and 15 may stand in two rows of one list.
function tidied(value, text) {
    if (value === undefined) {
        return false; // the row is gone
    }
    return grouped(words(value)) === grouped(words(text)) || String(value).toLowerCase() === joined(text.trim().normalize('NFC'));
}

// true when every key typed goes into the model: no .blur, .change… ahead of .live (a .lazy without .live
// still fills the model at each key)
function eachKey(el) {
    const name = el.getAttributeNames().find((a) => /^(wire:model|x-model)\b/.test(a)) ?? '';
    if (!name.startsWith('wire:')) {
        return !LEFT.test(name);
    }
    const [model, live] = name.split('.live');
    return !LEFT.test(live === undefined ? model.replace('.lazy', '') : model);
}

function wrap(el) {
    const write = el._x_forceModelUpdate;
    if (!write || write === wrapped.get(el)) {
        return; // again only when another wrapper (x-mask) has gone round ours: ours stays outermost
    }
    const keep = (value) => {
        const message = answering.get(owner(el));
        const sent = typed.get(message)?.get(el);
        const held = sent !== undefined
            ? tidied(value, sent) || String(value ?? '') === el.value // put back already
            : message && composing.has(el) && el === document.activeElement && tidied(value, el.value);
        if (!held) {
            write(value);
        }
    };
    wrapped.set(el, keep);
    el._x_forceModelUpdate = keep;
}

function onInput(event) {
    const el = event.target;
    if (event instanceof CustomEvent || !el._x_model || el.readOnly || !TYPES.test(el.type)) {
        return;
    }
    wrap(el);
    for (const message of out.get(owner(el)) ?? []) {
        const fields = typed.get(message) ?? new Map();
        if (!fields.has(el)) {
            fields.set(el, String(el._x_model.get() ?? '')); // this runs before the key reaches the model
        }
        typed.set(message, fields);
    }
}

// The answer is in the component and nothing is drawn yet: the newer text goes back into the model here, so
// that whatever else shows it (a counter) is drawn from it too.
function putBack(message) {
    typed.get(message)?.forEach((sent, el) => {
        if (!el.isConnected) {
            return;
        }
        const value = el._x_model?.get();
        // in a field sent when it is left, half-typed text waits for that
        if (tidied(value, sent) && String(value ?? '') !== el.value && (eachKey(el) || el !== document.activeElement)) {
            el._x_model.set(el.value);
        }
    });
}

document.addEventListener('input', onInput, true);
document.addEventListener('compositionstart', (e) => composing.add(e.target), true);
document.addEventListener('compositionend', (e) => composing.delete(e.target), true);

let hooked = false;
function hook() {
    if (hooked || typeof window.Livewire?.interceptMessage !== 'function') {
        return;
    }
    hooked = true;
    window.Livewire.interceptMessage(({ message, onSend, onSuccess, onFinish }) => {
        const id = message.component.id;
        onSend(() => out.set(id, (out.get(id) ?? new Set()).add(message)));
        onSuccess(({ onSync }) => {
            answering.set(id, message);
            onSync(() => putBack(message));
        });
        // after the answer is drawn, and also when the message is cancelled or fails
        onFinish(() => {
            typed.delete(message);
            out.get(id)?.delete(message);
            if (!out.get(id)?.size) {
                out.delete(id);
            }
            if (answering.get(id) === message) {
                answering.delete(id);
            }
        });
    });
}
document.addEventListener('livewire:init', hook);
hook();
