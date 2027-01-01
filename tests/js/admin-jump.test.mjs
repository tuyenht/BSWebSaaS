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

/** The page is open at `hash`, with nothing jumped to yet. */
function open(t, hash, html) {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    window.history.replaceState(null, '', `/admin/settings${hash}`);
    doc.body.innerHTML = html;
    scrolls.length = 0;
}

async function arrive(t, hash, html) {
    open(t, hash, html);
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

test('the field is focused before a button that stands in front of it', async (t) => {
    await arrive(t, '#address', '<div data-jump="address"><label for="a">Địa chỉ</label><button id="info">i</button><textarea id="a"></textarea></div>');
    looks(t, 3);
    assert.equal(doc.activeElement.id, 'a');
});

test('the switch of a smaller place inside the one asked for is left alone', async (t) => {
    await arrive(t, '#site-verification', `<section data-jump="site-verification"><button id="head" data-jump-focus>Nhóm</button>${PROVIDER}</section>`);
    let presses = 0;
    doc.getElementById('sw').addEventListener('click', () => presses++);
    looks(t, 4);
    assert.equal(presses, 0);
    assert.equal(doc.activeElement.id, 'head');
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

test('coming back to a place already jumped to does not jump again, whoever fires the change', async (t) => {
    await arrive(t, '#google-search-console', PROVIDER);
    looks(t, 1);
    window.dispatchEvent(new window.Event('pointerdown')); // the person takes over
    const kept = window.history.state;
    window.history.pushState(null, '', '/admin/settings#settings-menu');
    window.dispatchEvent(new window.Event('hashchange'));
    window.history.pushState(kept, '', '/admin/settings#google-search-console'); // what «Back» restores
    let presses = 0;
    doc.getElementById('sw').addEventListener('click', () => presses++);
    window.dispatchEvent(new window.Event('hashchange'));
    await settle();
    looks(t, 10);
    assert.equal(presses, 0);
    assert.equal(doc.activeElement, doc.body);
    // the same place opened anew is a new entry
    window.history.pushState(null, '', '/admin/settings#google-search-console');
    window.dispatchEvent(new window.Event('hashchange'));
    await settle();
    looks(t, 2);
    assert.equal(presses, 1);
});

test('the state other scripts keep in the history entry stays', async (t) => {
    window.history.replaceState({ alpine: { url: 'x' } }, '');
    const before = window.history.state;
    t.mock.timers.enable({ apis: ['setTimeout'] });
    window.history.replaceState(before, '', '/admin/settings#place');
    doc.body.innerHTML = '<div data-jump="place"><input></div>';
    jump();
    assert.deepEqual(window.history.state, { alpine: { url: 'x' }, bsJumped: '/admin/settings#place' });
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

/** The place stands at `spot.top`, as if content drawn above it moved it. */
async function landed(t) {
    await arrive(t, '#place', '<div data-jump="place"><input id="field"></div>');
    const field = doc.getElementById('field');
    const spot = { top: 100 };
    field.getBoundingClientRect = () => ({ top: spot.top });
    looks(t, 3);
    scrolls.length = 0;

    return { field, spot };
}

test('content drawn above the place after the jump moves the page to it again', async (t) => {
    const { field, spot } = await landed(t);
    looks(t, 2);
    scrolls.length = 0;
    let focused = 0;
    field.addEventListener('focus', () => focused++);
    spot.top = 294;
    looks(t, 4);
    assert.equal(scrolls.length, 1);
    assert.equal(scrolls[0].el, field);
    assert.deepEqual(scrolls[0].options, { block: 'center', behavior: 'smooth' });
    assert.equal(focused, 0);
    looks(t, 4);
    assert.equal(scrolls.length, 1, 'a place that stays is not scrolled to again');
});

test('a place in a column that stays on screen is not followed', async (t) => {
    for (const position of ['sticky', 'fixed']) {
        t.mock.timers.reset();
        const { field, spot } = await landed(t);
        field.parentElement.style.position = position;
        spot.top = 294;
        looks(t, 6);
        assert.equal(scrolls.length, 0, position);
    }
});

test('a person who has scrolled or typed is not moved by late content', async (t) => {
    for (const event of ['wheel', 'keydown', 'touchstart', 'pointerdown']) {
        t.mock.timers.reset();
        const { spot } = await landed(t);
        looks(t, 2);
        scrolls.length = 0;
        window.dispatchEvent(new window.Event(event));
        spot.top = 294;
        looks(t, 4);
        assert.equal(scrolls.length, 0, event);
    }
});

test('a focus that has moved on since the jump ends the following', async (t) => {
    const { field, spot } = await landed(t);
    looks(t, 2);
    scrolls.length = 0;
    field.blur();
    spot.top = 294;
    looks(t, 4);
    assert.equal(scrolls.length, 0);
    assert.equal(doc.activeElement, doc.body);
});

test('motion reduced: the scroll is instant', async (t) => {
    window.matchMedia = () => ({ matches: true });
    await arrive(t, '#place', '<div data-jump="place"><input></div>');
    looks(t, 2);
    assert.equal(scrolls.at(-1).options.behavior, 'instant');
    const field = doc.querySelector('input');
    scrolls.length = 0;
    field.getBoundingClientRect = () => ({ top: 294 });
    looks(t, 2);
    assert.equal(scrolls.at(-1)?.options.behavior, 'instant', 'also the scroll after late content');
});

/** The page at `path`, just shown by Livewire; `history`: by the browser's Back. */
async function show(t, path, html, { history = false } = {}) {
    t.mock.timers.reset();
    t.mock.timers.enable({ apis: ['setTimeout'] });
    window.history.pushState(null, '', path);
    doc.body.innerHTML = html;
    scrolls.length = 0;
    doc.dispatchEvent(new window.CustomEvent('livewire:navigate', { detail: { history } }));
    doc.dispatchEvent(new window.Event('livewire:navigated'));
    await settle();
    looks(t, 3);
}

const UNDER = '<div data-jump-back="/admin/settings/general#other-places"><input id="own"></div>';
const ABOVE = '<div data-jump="other-places"><a id="way" href="/admin/settings/places" data-jump-focus>Quản lý</a></div>';

test('going back from a screen to the one it is under returns to the place it was opened from', async (t) => {
    for (const history of [false, true]) {
        await show(t, '/admin/settings/places', UNDER);
        assert.equal(doc.activeElement, doc.body, 'the screen itself is not jumped in');
        await show(t, '/admin/settings/general', ABOVE, { history });
        assert.equal(doc.activeElement.id, 'way', history ? 'the browser’s Back' : 'a link');
        // once only: the same page opened again opens as it always does
        await show(t, '/admin/settings/general', ABOVE);
        assert.equal(doc.activeElement, doc.body);
    }
    // the browser's Back to an address that had been opened by a link to the same place
    await show(t, '/admin/settings/places', UNDER);
    await show(t, '/admin/settings/general#other-places', ABOVE, { history: true });
    assert.equal(doc.activeElement.id, 'way');
});

test('a screen in between forgets the place, and a link to another place wins', async (t) => {
    await show(t, '/admin/settings/places', UNDER);
    await show(t, '/admin/settings/seo', '<input>');
    await show(t, '/admin/settings/general', ABOVE);
    assert.equal(doc.activeElement, doc.body);

    await show(t, '/admin/settings/places', UNDER);
    await show(t, '/admin/settings/general#phone', `${ABOVE}<div data-jump="phone"><input id="phone"></div>`);
    assert.equal(doc.activeElement.id, 'phone');
});
