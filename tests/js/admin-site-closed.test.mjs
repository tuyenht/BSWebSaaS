// The paused-website box of an open tab (resources/js/admin-session.js) without a browser: it takes over a
// Livewire 403 that names a reader, opens once even when a poll was refused, comes back after being closed
// only for a person's own action, never stacks, and leaves any other 403 to Livewire. The focus, the keys and the
// real dialogs are checked against Livewire itself in admin-site-closed-livewire.test.mjs.
// `node --test tests/js/admin-site-closed.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body><button id="save">save</button></body></html>', { url: 'https://a.test/admin', pretendToBeVisual: true });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.HTMLElement = dom.window.HTMLElement;
globalThis.Element = dom.window.Element;
globalThis.CustomEvent = dom.window.CustomEvent;
globalThis.localStorage = dom.window.localStorage;
globalThis.sessionStorage = dom.window.sessionStorage;
Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });

// what the module listens for on the document, to hand it events a person made (jsdom cannot make a trusted one)
const heard = {};
const listen = document.addEventListener.bind(document);
document.addEventListener = (type, callback, options) => {
    (heard[type] ??= []).push(callback);
    listen(type, callback, options);
};

let intercept;
window.Livewire = { interceptRequest: (callback) => (intercept = callback), hook() {} };

const { siteClosed, noteAction } = await import('../../resources/js/admin-session.js');
document.dispatchEvent(new window.Event('livewire:init'));

let now = 1_000_000;
Date.now = () => now;

function box() {
    const g = siteClosed();
    let focused = 0;
    Object.assign(g, { $refs: { dlg: null }, $nextTick: (fn) => fn() });
    g.focusFirst = () => (focused += 1);
    g.init();

    return { g, focused: () => focused };
}

// One request as Livewire sends it: what answers it later.
function sent(actions, along = []) {
    const on = {};
    intercept({ request: { messages: new Set([{ actions: new Set(actions) }, ...along.map((a) => ({ actions: new Set(a) }))]) }, onResponse: (fn) => (on.response = fn), onError: (fn) => (on.error = fn) });

    return on;
}

// One request answered with `status`; true when Livewire's own box was held back.
function refused(actions, { status = 403, reader = 'owner', along = [] } = {}) {
    let prevented = false;
    sent(actions, along).error({ response: { status, headers: { get: () => reader } }, body: '<h1>closed</h1>', preventDefault: () => (prevented = true) });

    return prevented;
}

const through = (request) => request.response({ response: { status: 200, ok: true, redirected: false } });
const person = (type) => (heard[type] ?? []).forEach((fn) => fn({ isTrusted: true, target: document.getElementById('save') }));

const poll = [{ name: '$refresh', metadata: { type: 'poll' } }];
const click = [{ name: 'save', metadata: {} }];
const touch = () => noteAction({ isTrusted: true, target: document.getElementById('save') });

test('opens once on a polled refusal, stays shut for later polls, opens again for a person', () => {
    const { g, focused } = box();
    assert.equal(refused(poll), true);
    assert.equal(g.kind, 'owner');
    assert.equal(g.shut, false);
    assert.equal(focused(), 1);
    touch();
    refused(click);
    assert.equal(focused(), 1); // no second box over the open one

    g.close();
    now += 5000;
    refused(poll);
    assert.equal(g.shut, true);
    refused(click); // sent by a timer: nobody touched the page
    assert.equal(g.shut, true);
    touch();
    refused(poll);
    assert.equal(g.shut, true);
    refused([{ name: 'autosave', metadata: {} }]);
    assert.equal(g.shut, true);
    refused(click);
    assert.equal(g.shut, false);
    assert.equal(focused(), 2);
    g.destroy();
});

test('the editor saving by itself takes its parts along and is still not the person asking', () => {
    const { g } = box();
    const itself = [{ name: 'autosave', metadata: {} }];
    const part = [{ name: '$commit', metadata: {} }];
    refused(poll);
    g.close();
    touch();
    refused(itself, { along: [part, poll] });
    assert.equal(g.shut, true);
    refused(itself, { along: [part, click] }); // the person's own action went in the same request
    assert.equal(g.shut, false);
    g.close();
    refused(part); // a field of theirs, with no save of the editor's
    assert.equal(g.shut, false);
    g.destroy();
});

test('an action on the box itself is not the person asking for a request', () => {
    const { g } = box();
    now += 5000;
    refused(poll, { reader: 'member' });
    g.close();
    noteAction({ isTrusted: true, target: { closest: () => ({}) } });
    refused(click, { reader: 'member' });
    assert.equal(g.shut, true);
    g.destroy();
});

test('a 403 without a reader, or another status, is left as it was; an unknown word reads as closed', () => {
    const { g } = box();
    assert.equal(refused(click, { reader: null }), false);
    assert.equal(refused(click, { status: 500 }), false);
    assert.equal(g.kind, null);
    refused(click, { reader: 'something' });
    assert.equal(g.kind, 'closed');
    g.destroy();
});

test('while the box is up no toast lies over it; before it, once closed and after it a toast shows as ever', () => {
    const { g } = box();
    const shown = [];
    const show = (event) => shown.push(event.detail.text);
    listen('bs-toast', show); // where sweet-toast.js listens
    const toast = (text, on = document) => on.dispatchEvent(new CustomEvent('bs-toast', { detail: { text }, bubbles: on !== document }));
    toast('before');
    touch();
    refused(click);
    toast('refused');
    toast('refused in a view', document.getElementById('save')); // Alpine's $dispatch
    g.close();
    toast('closed');
    window.dispatchEvent(new CustomEvent('bs-site-open'));
    toast('open again');
    touch();
    refused(click);
    g.destroy();
    toast('gone');
    assert.deepEqual(shown, ['before', 'closed', 'open again', 'gone']);
    document.removeEventListener('bs-toast', show);
});

test('with no box on the page, Livewire keeps its own', () => {
    assert.equal(refused(click), false);
});

test('Escape closes, without reaching what listens behind', () => {
    const { g } = box();
    refused(poll);
    let stopped = false;
    g.onKey({ key: 'Escape', preventDefault: () => {}, stopPropagation: () => (stopped = true) });
    assert.equal(g.shut, true);
    assert.equal(stopped, true);
    g.destroy();
});

test('no shortcut of the page behind answers a key pressed in the box; Tab still moves inside it', () => {
    const { g } = box();
    refused(poll);
    const stopped = [];
    for (const key of ['Enter', '/', 'a', 'Delete', 'Tab']) {
        g.onKey({ key, ctrlKey: key === 'Enter', preventDefault: () => assert.fail('the browser keeps its own keys'), stopPropagation: () => stopped.push(key) });
    }
    assert.deepEqual(stopped, ['Enter', '/', 'a', 'Delete']);
    assert.equal(g.shut, false);
    g.destroy();
});

for (const ending of ['pointerup', 'dragend', 'drop']) {
    test(`a drag held for longer than a second, ended by ${ending}, is the person’s action`, () => {
        const { g } = box();
        now += 5000;
        refused(poll);
        g.close();
        person('pointerdown');
        now += 1500;
        refused(click);
        assert.equal(g.shut, true); // the press alone is too old by now
        person(ending);
        refused(click);
        assert.equal(g.shut, false);
        g.destroy();
    });
}

test('what the person did inside the page builder’s preview counts', () => {
    const { g } = box();
    now += 5000;
    refused(poll);
    g.close();
    window.bsPersonActed();
    refused(click);
    assert.equal(g.shut, false);
    g.destroy();
});

test('an update sent after the refusal and going through takes the box and the strip away; an earlier one does not', () => {
    const { g } = box();
    const early = sent(click);
    refused(poll);
    through(early); // sent while the website was open, answered late
    assert.equal(g.kind, 'owner');
    assert.equal(window.bsClosedRefusal, '<h1>closed</h1>');
    g.close();
    through(sent(poll));
    assert.equal(window.bsClosedRefusal, undefined, 'the page builder tells a later refusal itself');
    assert.equal(g.kind, null);
    assert.equal(g.shut, false);
    refused(poll); // closed again: the box again, even for a poll
    assert.equal(g.kind, 'owner');
    assert.equal(g.shut, false);
    through(sent(poll));
    assert.equal(g.kind, null);
    g.destroy();
});
