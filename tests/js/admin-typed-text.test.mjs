// Text typed while the server answers stays in the field (resources/js/admin-typed-text.js):
// `node --test tests/js/admin-typed-text.test.mjs`.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>');
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
globalThis.CustomEvent = window.CustomEvent;

let intercept;
window.Livewire = { interceptMessage: (cb) => (intercept = cb) };
// without the module the cases below fail: a plain import keeps the file runnable to show that
if (!process.env.WITHOUT_RULE) {
    await import('../../resources/js/admin-typed-text.js');
} else {
    intercept = () => {};
}
const doc = window.document;

beforeEach(() => {
    doc.activeElement?.blur();
    doc.body.innerHTML = '<div wire:id="c1"></div><div wire:id="c2"></div>';
});

/** A field bound as Alpine binds it: its model, and the writer an answer goes through. */
function field(attr = 'wire:model', { tag = 'input', type, comp = 'c1' } = {}) {
    const el = doc.createElement(tag);
    if (type) el.type = type;
    el.setAttribute(attr, 'f');
    doc.querySelector(`[wire\\:id="${comp}"]`).append(el);
    const f = { el, model: '', sets: 0 };
    el._x_model = { get: () => f.model, set: (v) => { f.model = v; f.sets++; } };
    el._x_forceModelUpdate = (v) => (el.value = v ?? '');
    f.type = (text, init = {}) => {
        el.focus();
        el.value = text;
        el.dispatchEvent(new window.InputEvent('input', { bubbles: true, ...init }));
        if (!/\.blur\.live/.test(attr)) f.model = text; // Alpine's own listener comes after the document's
    };
    if (/\.blur\.live/.test(attr)) el.addEventListener('blur', () => (f.model = el.value));
    /** A value set in the page, outside an answer. */
    f.answer = (v) => { f.model = v; el._x_forceModelUpdate(v); };
    return f;
}

function message(comp = 'c1') {
    const cb = {};
    const m = { component: { id: comp } };
    intercept({ message: m, onSend: (f) => (cb.send = f), onSuccess: (f) => (cb.success = f), onFinish: (f) => (cb.finish = f) });
    return {
        send: () => cb.send?.(),
        finish: () => cb.finish?.(),
        /** The server's value reaches the model, then the field is written from the model. */
        draw(f, value) {
            let sync;
            cb.success?.({ onSync: (fn) => (sync = fn) });
            f.model = value;
            sync?.();
            f.el._x_forceModelUpdate(f.model);
            cb.finish?.();
        },
    };
}

test('typed on before the answer: the text stays, and the model holds it again', () => {
    for (const attr of ['wire:model', 'wire:model.live.blur', 'wire:model.live.debounce.300ms', 'x-model', 'wire:model.lazy.live']) {
        const f = field(attr);
        f.type('ab');
        const m = message();
        m.send();
        f.type('abc');
        m.draw(f, 'AB');
        assert.equal(f.el.value, 'abc', attr);
        assert.equal(f.model, attr === 'wire:model.lazy.live' ? 'AB' : 'abc', attr);
    }
});

test('a field sent when it is left keeps the text, and half-typed text is not pushed into the model', () => {
    for (const attr of ['wire:model.blur.live.blur', 'wire:model.change', 'x-model.lazy']) {
        const f = field(attr);
        f.type('ab');
        f.el.blur();
        const m = message();
        m.send();
        f.type('abc');
        m.draw(f, 'AB');
        assert.equal(f.el.value, 'abc', attr);
        assert.equal(f.sets, 0, attr);
    }
});

test('nothing typed after the send: the tidied value is shown, and a cleared form is cleared', () => {
    const f = field();
    f.type(' ab ');
    const m = message();
    m.send();
    m.draw(f, 'ab');
    assert.equal(f.el.value, 'ab');
    const n = message();
    n.send();
    n.draw(f, '');
    assert.equal(f.el.value, '');
});

test('left again before the answer: the newer text stays, and the model holds it for every kind of field', () => {
    for (const attr of ['wire:model.live.blur', 'wire:model.blur.live.blur']) {
        const f = field(attr);
        f.type('ab');
        f.el.blur();
        const m = message();
        m.send();
        f.type('abc');
        f.el.blur();
        m.draw(f, 'AB');
        assert.equal(f.el.value, 'abc', attr);
        assert.equal(f.model, 'abc', attr);
        const n = message(); // what leaving sent
        n.send();
        n.draw(f, 'ABC');
        assert.equal(f.el.value, 'ABC', attr);
    }
});

test('left without typing on: the tidied value is shown', () => {
    const f = field('wire:model.live.blur');
    f.type('ab');
    f.el.blur();
    const m = message();
    m.send();
    f.el.focus();
    f.el.blur();
    m.draw(f, 'AB');
    assert.equal(f.el.value, 'AB');
});

test('two messages out: only an answer sent before the typing is held back', () => {
    const f = field();
    const one = message();
    const two = message();
    f.type('a');
    one.send();
    f.type('ab');
    two.send();
    one.draw(f, 'A');
    assert.equal(f.el.value, 'ab');
    two.draw(f, 'AB');
    assert.equal(f.el.value, 'AB');
});

test('a cancelled or failed message holds nothing back afterwards', () => {
    const f = field();
    const m = message();
    m.send();
    f.type('ab');
    m.finish();
    f.answer('AB');
    assert.equal(f.el.value, 'AB');
    f.type('abc'); // no message out: not marked
    const n = message();
    n.send();
    n.draw(f, 'ABC');
    assert.equal(f.el.value, 'ABC');
});

test('a value set outside an answer, and another component\'s answer, are written', () => {
    const f = field();
    const m = message();
    m.send();
    f.type('ab');
    f.answer('set by a button');
    assert.equal(f.el.value, 'set by a button');
    f.type('ab');
    const other = message('c2');
    other.send();
    other.draw(f, 'x');
    assert.equal(f.el.value, 'x');
});

test('x-mask: its own writer still works, also when it goes round the rule later', () => {
    const f = field();
    const mask = () => {
        const inner = f.el._x_forceModelUpdate;
        f.el._x_forceModelUpdate = (v) => { inner(`(${v})`); f.el._x_model.set(`(${v})`); };
    };
    mask();
    f.type('1');
    let m = message();
    m.send();
    f.type('12');
    m.draw(f, '1');
    assert.deepEqual([f.el.value, f.model], ['12', '12']);
    mask(); // the mask binds again, outside the rule
    f.type('123');
    m = message();
    m.send();
    f.type('1234');
    m.draw(f, '123');
    assert.deepEqual([f.el.value, f.model], ['1234', '1234']);
    m = message();
    m.send();
    m.draw(f, '1234');
    assert.equal(f.el.value, '((1234))');
});

test('during a composition nothing is written, and composing text counts as typed', () => {
    const f = field('wire:model', { tag: 'textarea' });
    f.el.focus();
    f.el.dispatchEvent(new window.CompositionEvent('compositionstart', { bubbles: true }));
    f.type('tie', { isComposing: true });
    const m = message();
    m.send();
    m.draw(f, 'Tie');
    assert.equal(f.el.value, 'tie');
    f.el.dispatchEvent(new window.CompositionEvent('compositionend', { bubbles: true }));
    const n = message();
    n.send();
    f.type('tiê', { isComposing: true });
    n.draw(f, 'Tie');
    assert.equal(f.el.value, 'tiê');
});

test('selects, checkboxes, readonly fields and a CustomEvent are left alone', () => {
    const select = field('wire:model', { tag: 'select' });
    select.el.innerHTML = '<option>a</option><option>b</option>';
    const box = field('wire:model', { type: 'checkbox' });
    const ro = field();
    ro.el.readOnly = true;
    const custom = field();
    for (const f of [select, box, ro, custom]) {
        const write = f.el._x_forceModelUpdate;
        const m = message();
        m.send();
        f.el.focus();
        f.el.dispatchEvent(f === custom ? new window.CustomEvent('input', { bubbles: true }) : new window.Event('input', { bubbles: true }));
        assert.equal(f.el._x_forceModelUpdate, write);
        m.finish();
    }
});

test('another row\'s value, a cleared field and a row that is gone take the server\'s value', () => {
    for (const attr of ['wire:model', 'wire:model.live.blur', 'wire:model.blur.live.blur']) {
        for (const [value, shown] of [['70000', '70000'], ['', ''], [undefined, '']]) {
            const f = field(attr);
            f.type('80000');
            f.model = '80000';
            const m = message();
            m.send();
            f.type('79000');
            f.el.blur();
            f.sets = 0;
            m.draw(f, value);
            assert.deepEqual([f.el.value, f.model, f.sets], [shown, value, 0], `${attr} ${value}`);
        }
    }
});

test('a tidied value is known through case, spaces, thousands separators and words joined by hyphens', () => {
    for (const [sent, typedOn, value] of [['Đồ gỗ', 'Đồ gỗ Đức', 'do-go'], ['90000', '900000', '90.000'], [' ab ', ' ab c', 'ab'], ['ao thun 01', 'ao thun 012', 'AO-THUN-01'], ['15 ', '15 6', 15]]) {
        const f = field();
        f.type(sent);
        const m = message();
        m.send();
        f.type(typedOn);
        m.draw(f, value);
        assert.deepEqual([f.el.value, f.model], [typedOn, typedOn]);
    }
});

test('a composition left open puts nothing into the model again, so no request follows another', () => {
    const f = field('wire:model.live.debounce.500ms');
    f.el.focus();
    f.el.dispatchEvent(new window.CompositionEvent('compositionstart', { bubbles: true }));
    f.type('Shop', { isComposing: true });
    for (let i = 0; i < 3; i++) {
        const m = message();
        m.send();
        m.draw(f, 'shop');
    }
    assert.deepEqual([f.el.value, f.sets], ['Shop', 0]);
    f.el.dispatchEvent(new window.CompositionEvent('compositionend', { bubbles: true }));
});

test('a sign, a decimal mark, an accent or a symbol makes it another row\'s value', () => {
    for (const [sent, value] of [['1.5', '15'], ['15', '1,5'], ['5', '-5'], ['-5', '5'], ['C++', 'C#'], ['Bàn', 'Ban'], ['+', ''], ['@shop', 'shop'], ['@shop vn', 'shop-vn'], ['15', 16]]) {
        const f = field('wire:model.live.blur');
        f.type(sent);
        f.el.blur();
        const m = message();
        m.send();
        f.type(`${sent}7`);
        m.draw(f, value);
        assert.deepEqual([f.el.value, f.sets], [String(value), 0], `${sent} → ${value}`);
    }
});

test('a field taken off the page meanwhile puts nothing into the model', () => {
    const f = field();
    f.type('ab');
    const m = message();
    m.send();
    f.type('abc');
    f.el.remove();
    m.draw(f, 'AB');
    assert.equal(f.sets, 0);
});
