// Text typed while the server answers stays in the field. Alpine's x-model (and so wire:model) writes the
// component's value into its field whenever that value changes, the field being typed in included. A text
// field or textarea typed in after a message of its component went out keeps its text when that message's
// answer is drawn; the server's tidied value comes with a later answer.

const TYPES = /^(text(area)?|search|email|url|tel|password|number)$/;
const LEFT = /\.(blur|change|lazy|enter)\b/; // the text reaches the component only then

const out = new Map(); // component id → its messages on their way
const answering = new Map(); // component id → the message whose answer is being drawn
const typed = new WeakMap(); // field → the messages it was typed on for
const wrapped = new WeakMap(); // field → the writer put round its own
const composing = new WeakSet();

const owner = (el) => {
    for (let n = el; n; n = n._x_teleportBack || n.parentElement) {
        if (n.hasAttribute('wire:id')) {
            return n.getAttribute('wire:id');
        }
    }
};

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
        if (message && el === document.activeElement && (composing.has(el) || typed.get(el)?.has(message))
            && String(value ?? '') !== el.value) {
            if (eachKey(el)) {
                el._x_model.set(el.value);
            }
            return;
        }
        write(value);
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
    const sent = out.get(owner(el));
    if (sent) {
        typed.set(el, new Set(sent));
    }
}

document.addEventListener('input', onInput, true);
document.addEventListener('compositionstart', (e) => composing.add(e.target), true);
document.addEventListener('compositionend', (e) => composing.delete(e.target), true);
document.addEventListener('focusout', (e) => {
    // the window losing the focus leaves the field the active one: not left
    if (e.target !== document.activeElement) {
        typed.delete(e.target);
    }
}, true);

let hooked = false;
function hook() {
    if (hooked || typeof window.Livewire?.interceptMessage !== 'function') {
        return;
    }
    hooked = true;
    window.Livewire.interceptMessage(({ message, onSend, onSuccess, onFinish }) => {
        const id = message.component.id;
        onSend(() => out.set(id, (out.get(id) ?? new Set()).add(message)));
        onSuccess(() => answering.set(id, message));
        // after the answer is drawn, and also when the message is cancelled or fails
        onFinish(() => {
            out.get(id)?.delete(message);
            if (answering.get(id) === message) {
                answering.delete(id);
            }
        });
    });
}
document.addEventListener('livewire:init', hook);
hook();
