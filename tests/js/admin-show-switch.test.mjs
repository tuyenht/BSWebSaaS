// A button that brings a switch into view and focuses it (resources/js/admin-show-switch.js): it asks again
// until the switch keeps the focus, then leaves the focus to the member. `node --test
// tests/js/admin-show-switch.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>');
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
const { showSwitch } = await import('../../resources/js/admin-show-switch.js');
const doc = window.document;

const settle = () => new Promise((ok) => setImmediate(ok));
// one look is 60 ms apart; 80 of them are past every try
const looks = (t, n) => {
    for (let i = 0; i < n; i++) {
        t.mock.timers.tick(60);
    }
};

/** The page with the switch (unless `html` says otherwise); jsdom lays nothing out, so it is given a box. */
function scene(t, html = '<button id="sw" role="switch" aria-checked="false">Sitemap</button>') {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    doc.body.innerHTML = `<div id="root">${html}</div><button id="other">Khác</button>`;
    const sw = doc.getElementById('sw');
    const seen = { scrolls: 0 };
    if (sw) {
        Object.defineProperty(sw, 'offsetParent', { value: doc.body, configurable: true });
        sw.scrollIntoView = () => seen.scrolls++;
    }

    return { root: doc.getElementById('root'), sw, other: doc.getElementById('other'), seen };
}

test('focus taken away once is taken back', async (t) => {
    const { root, sw, other, seen } = scene(t);
    sw.addEventListener('focus', () => other.focus(), { once: true });
    showSwitch(root, 'sw');
    await settle();
    looks(t, 1);
    assert.equal(doc.activeElement, other);
    looks(t, 2);
    assert.equal(doc.activeElement, sw);
    assert.ok(seen.scrolls > 0);
    assert.equal(sw.getAttribute('aria-checked'), 'false');
});

test('once held, a later move by the member is left alone', async (t) => {
    const { root, sw, other, seen } = scene(t);
    showSwitch(root, 'sw');
    await settle();
    looks(t, 2);
    assert.equal(doc.activeElement, sw);
    other.focus();
    looks(t, 80);
    assert.equal(doc.activeElement, other);
    assert.equal(seen.scrolls, 1);
});

for (const how of ['resolves', 'rejects']) {
    test(`starts looking only when the promise ${how}`, async (t) => {
        const { root, sw } = scene(t);
        let done;
        const ready = new Promise((resolve, reject) => {
            done = how === 'resolves' ? resolve : reject;
        });
        showSwitch(root, 'sw', ready);
        await settle();
        looks(t, 80);
        assert.notEqual(doc.activeElement, sw);
        done();
        await settle();
        looks(t, 2);
        assert.equal(doc.activeElement, sw);
    });
}

test('focus taken away every time is left where it went after five asks', async (t) => {
    const { root, sw, other, seen } = scene(t);
    sw.addEventListener('focus', () => other.focus());
    showSwitch(root, 'sw');
    await settle();
    looks(t, 80);
    assert.equal(doc.activeElement, other);
    assert.equal(seen.scrolls, 5);
});

test('a second press takes over from the first, still waiting for its answer', async (t) => {
    const { root, sw, other, seen } = scene(t);
    let answer;
    showSwitch(root, 'sw', new Promise((ok) => { answer = ok; }));
    showSwitch(root, 'sw');
    await settle();
    looks(t, 2);
    assert.equal(doc.activeElement, sw);
    other.focus();
    answer();
    await settle();
    looks(t, 80);
    assert.equal(doc.activeElement, other);
    assert.equal(seen.scrolls, 1);
});

test('gives up after its tries', async (t) => {
    const { root, sw } = scene(t);
    sw.disabled = true;
    showSwitch(root, 'sw');
    await settle();
    looks(t, 80);
    sw.disabled = false;
    looks(t, 80);
    assert.notEqual(doc.activeElement, sw);
});

test('ends when the page is gone', async (t) => {
    const { root, sw } = scene(t);
    showSwitch(root, 'sw');
    await settle();
    root.remove();
    looks(t, 1);
    doc.body.append(root);
    looks(t, 80);
    assert.notEqual(doc.activeElement, sw);
});

test('does nothing if the switch is missing', async (t) => {
    const { root, other } = scene(t, '');
    other.focus();
    showSwitch(root, 'sw');
    await settle();
    looks(t, 80);
    assert.equal(doc.activeElement, other);
});
