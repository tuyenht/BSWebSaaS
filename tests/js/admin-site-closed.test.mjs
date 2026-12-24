// The paused-website box of an open tab (resources/js/admin-session.js) without a browser: it takes over a
// Livewire 403 that names a reader, opens once even when a poll was refused, comes back after being closed
// only for a person's own action, never stacks, and leaves any other 403 to Livewire.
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

let intercept;
window.Livewire = { interceptRequest: (callback) => (intercept = callback) };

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

// One request as Livewire sends it, answered with `status`; true when Livewire's own box was held back.
function refused(actions, { status = 403, reader = 'owner' } = {}) {
    let onError;
    let prevented = false;
    intercept({ request: { messages: new Set([{ actions: new Set(actions) }]) }, onResponse: () => {}, onError: (fn) => (onError = fn) });
    onError({ response: { status, headers: { get: () => reader } }, preventDefault: () => (prevented = true) });

    return prevented;
}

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
