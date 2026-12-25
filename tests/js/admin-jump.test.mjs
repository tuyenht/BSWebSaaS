// A link to another screen opens the exact place its fragment names (resources/js/admin-jump.js).
// `node --test tests/js/admin-jump.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://site.test/admin/settings' });
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
const doc = window.document;
// jsdom lays nothing out: an element has a box unless an ancestor is hidden or a closed <details> holds it
Object.defineProperty(window.HTMLElement.prototype, 'offsetParent', {
    configurable: true,
    get() {
        return this.closest('[hidden]') || this.parentElement?.closest('details:not([open])') ? null : doc.body;
    },
});
const scrolls = [];
window.HTMLElement.prototype.scrollIntoView = function (options) {
    scrolls.push({ el: this, options });
};

const { jump } = await import('../../resources/js/admin-jump.js');

const looks = (t, n = 1) => {
    for (let i = 0; i < n; i++) {
        t.mock.timers.tick(60);
    }
};
const settle = () => new Promise((ok) => setImmediate(ok));

async function arrive(t, hash, html) {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    window.history.replaceState(null, '', `/admin/settings${hash}`);
    doc.body.innerHTML = html;
    scrolls.length = 0;
    jump();
    await settle();
}

const PROVIDER = `<section><div data-jump="google-search-console">
    <button id="info">i</button>
    <button id="sw" role="switch" aria-checked="false" data-jump-on data-jump-focus>Bật</button>
</div></section>`;

test('a switch marked for it is pressed once, and the field it reveals takes the focus', async (t) => {
    await arrive(t, '#google-search-console', PROVIDER);
    let presses = 0;
    const sw = doc.getElementById('sw');
    sw.addEventListener('click', () => presses++);
    looks(t, 5);
    assert.equal(presses, 1);
    assert.equal(doc.activeElement, doc.body, 'nothing is focused while the switch is still off');
    sw.setAttribute('aria-checked', 'true');
    sw.removeAttribute('data-jump-focus');
    sw.insertAdjacentHTML('afterend', '<input id="code" data-jump-focus>');
    looks(t, 3);
    assert.equal(doc.activeElement.id, 'code');
    assert.equal(presses, 1);
    assert.equal(scrolls.at(-1).options.block, 'center');
});

test('a switch without the mark, one already on and a disabled one are not pressed', async (t) => {
    for (const attributes of ['aria-checked="false"', 'aria-checked="true" data-jump-on', 'aria-checked="false" data-jump-on disabled']) {
        t.mock.timers.reset();
        await arrive(t, '#place', `<div data-jump="place"><button id="info">i</button><button id="sw" role="switch" ${attributes}>Bật</button></div>`);
        let presses = 0;
        doc.getElementById('sw').addEventListener('click', () => presses++);
        looks(t, 4);
        assert.equal(presses, 0, attributes);
        assert.notEqual(doc.activeElement, doc.body, attributes);
    }
});

test('closed details are opened and an Alpine fold is told to open, not clicked', async (t) => {
    await arrive(t, '#place', `<details id="outer"><summary>a</summary><div id="fold" hidden><button id="head">Nhóm</button>
        <div data-jump="place"><input id="field"></div></div></details>`);
    const fold = doc.getElementById('fold');
    let clicks = 0;
    doc.getElementById('head').addEventListener('click', () => clicks++);
    doc.body.addEventListener('bs-jump-open', () => { fold.hidden = false; }, { once: true });
    looks(t, 4);
    assert.ok(doc.getElementById('outer').open);
    assert.equal(fold.hidden, false);
    assert.equal(clicks, 0);
    assert.equal(doc.activeElement.id, 'field');
});

test('a place drawn late is waited for', async (t) => {
    await arrive(t, '#place', '<div id="root"></div>');
    looks(t, 20);
    doc.getElementById('root').innerHTML = '<div data-jump="place"><textarea id="late"></textarea></div>';
    looks(t, 3);
    assert.equal(doc.activeElement.id, 'late');
});

test('case and underscores do not matter, and a place with no control takes the focus itself', async (t) => {
    await arrive(t, '#Google_Search_Console', '<div id="here" data-jump="google-search-console">Chỗ này</div>');
    looks(t, 3);
    const here = doc.getElementById('here');
    assert.equal(doc.activeElement, here);
    assert.equal(here.getAttribute('tabindex'), '-1');
    here.blur();
    assert.equal(here.hasAttribute('tabindex'), false);
});

test('an unknown fragment does nothing', async (t) => {
    await arrive(t, '#settings-menu', PROVIDER);
    looks(t, 120);
    assert.equal(doc.activeElement, doc.body);
    assert.equal(scrolls.length, 0);
});

test('the person acting first ends the jump', async (t) => {
    for (const type of ['pointerdown', 'keydown', 'wheel', 'touchstart']) {
        t.mock.timers.reset();
        await arrive(t, '#place', '<div id="root"></div>');
        window.dispatchEvent(new window.Event(type));
        doc.getElementById('root').innerHTML = '<div data-jump="place"><input></div>';
        looks(t, 120);
        assert.equal(doc.activeElement, doc.body, type);
    }
});

test('leaving the page ends the jump, and going back does not jump again', async (t) => {
    await arrive(t, '#place', '<div id="root"></div>');
    doc.dispatchEvent(new window.CustomEvent('livewire:navigate', { detail: { history: true } }));
    doc.getElementById('root').innerHTML = '<div data-jump="place"><input></div>';
    doc.dispatchEvent(new window.Event('livewire:navigated'));
    window.dispatchEvent(new window.Event('hashchange'));
    await settle();
    looks(t, 10);
    assert.equal(doc.activeElement, doc.body);
});

test('arriving by a link jumps', async (t) => {
    await arrive(t, '', '<div data-jump="place"><input id="field"></div>');
    window.history.replaceState(null, '', '/admin/settings#place');
    doc.dispatchEvent(new window.CustomEvent('livewire:navigate', { detail: { history: false } }));
    doc.dispatchEvent(new window.Event('livewire:navigated'));
    await settle();
    looks(t, 3);
    assert.equal(doc.activeElement.id, 'field');
});

test('a second press of the same link jumps again', async (t) => {
    await arrive(t, '#place', '<a id="go" href="#place">Đến</a><div data-jump="place"><input id="field"></div>');
    looks(t, 3);
    doc.getElementById('field').blur();
    doc.getElementById('go').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));
    await settle();
    looks(t, 3);
    assert.equal(doc.activeElement.id, 'field');
});

test('motion reduced: the scroll is instant', async (t) => {
    window.matchMedia = () => ({ matches: true });
    await arrive(t, '#place', '<div data-jump="place"><input></div>');
    looks(t, 2);
    assert.equal(scrolls.at(-1).options.behavior, 'instant');
});
