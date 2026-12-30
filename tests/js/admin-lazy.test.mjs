// The shared lazy loader (resources/js/admin-lazy.js): a screen part that starts once its module has
// downloaded, and the failed download's "Thử lại", in a DOM without a browser:
// `node --test tests/js/admin-lazy.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { makeLazy, PARTS } from '../../resources/js/admin-lazy.js';

const tick = () => new Promise((r) => setTimeout(r, 0));

function page() {
    const dom = new JSDOM(`<!doctype html><body><div x-ignore data-bs-lazy="part">
        <div data-bs-lazy-wait>Đang tải chuyên mục…</div>
        <div data-bs-lazy-error><button type="button" data-bs-lazy-retry>Thử lại</button></div>
    </div></body>`);
    const doc = dom.window.document;
    return { doc, root: doc.querySelector('[data-bs-lazy]'), retry: doc.querySelector('[data-bs-lazy-retry]') };
}

function loader(answers) {
    const seen = { loads: 0, started: [], reloads: 0 };
    const lazy = makeLazy({
        parts: { part: () => (seen.loads++, answers.shift() ? Promise.resolve() : Promise.reject(new Error('lost'))) },
        alpine: () => ({ initTree: (el) => seen.started.push(el) }),
        reload: () => seen.reloads++,
    });
    return { lazy, seen };
}

test('a part that downloads starts once, without its x-ignore', async () => {
    const { doc, root } = page();
    const { lazy, seen } = loader([true]);
    lazy.scan(doc);
    lazy.scan(doc); // a second scan while it loads starts nothing more
    await tick();
    assert.equal(seen.loads, 1);
    assert.deepEqual(seen.started, [root]);
    assert.equal(root.hasAttribute('x-ignore'), false);
    assert.equal(root.hasAttribute('data-bs-lazy-failed'), false);
});

test('a lost download marks the root, so the error and "Thử lại" show without Alpine', async () => {
    const { doc, root } = page();
    const { lazy, seen } = loader([false]);
    const told = [];
    doc.body.addEventListener('bs-lazy-failed', (e) => told.push(e.target));
    lazy.scan(doc);
    await tick();
    assert.equal(root.hasAttribute('data-bs-lazy-failed'), true);
    assert.deepEqual(told, [root], 'what stands around the part hears that it cannot come');
    assert.equal(root.hasAttribute('x-ignore'), true);
    assert.deepEqual(seen.started, []);
});

test('"Thử lại" downloads again and starts the part, clearing the failed mark meanwhile', async () => {
    const { doc, root, retry } = page();
    const { lazy, seen } = loader([false, true]);
    lazy.scan(doc);
    await tick();
    lazy.click({ target: retry });
    assert.equal(root.hasAttribute('data-bs-lazy-failed'), false, 'the waiting block shows again while it loads');
    await tick();
    assert.equal(seen.loads, 2);
    assert.deepEqual(seen.started, [root]);
    assert.equal(seen.reloads, 0);
});

test('when the browser keeps the failed download, "Thử lại" reloads the page', async () => {
    const { doc, retry } = page();
    const { lazy, seen } = loader([false, false]);
    lazy.scan(doc);
    await tick();
    lazy.click({ target: retry });
    await tick();
    assert.equal(seen.reloads, 1);
});

// A button and the panel it opens are two names of one file: one press must bring back both.
function together(answers) {
    const { document: doc } = new JSDOM(`<div id="one" x-ignore data-bs-lazy="button"><button data-bs-lazy-retry></button></div>
        <div id="two" x-ignore data-bs-lazy="button"></div><div id="panel" x-ignore data-bs-lazy="panel"></div>
        <div id="else" x-ignore data-bs-lazy="other"></div>`).window;
    const seen = { started: [], reloads: 0 };
    const file = () => (answers.shift() ? Promise.resolve() : Promise.reject(new Error('lost')));
    const lazy = makeLazy({
        parts: { button: file, panel: file, other: () => Promise.reject(new Error('lost')) },
        alpine: () => ({ initTree: (el) => seen.started.push(el.id) }),
        reload: () => seen.reloads++,
    });
    return { doc, lazy, seen, retry: doc.querySelector('[data-bs-lazy-retry]'), failed: () => [...doc.querySelectorAll('[data-bs-lazy-failed]')].map((el) => el.id) };
}

test('"Thử lại" in one part starts every failed root of the same module, and no other module', async () => {
    const { doc, lazy, seen, retry, failed } = together([false, false, false, true, true, true]);
    lazy.scan(doc);
    await tick();
    assert.deepEqual(failed(), ['one', 'two', 'panel', 'else']);
    lazy.click({ target: retry });
    await tick();
    assert.deepEqual(seen.started, ['one', 'two', 'panel']);
    assert.deepEqual(failed(), ['else']);
    assert.equal(seen.reloads, 0);
});

test('several roots that fail again reload the page once', async () => {
    const { doc, lazy, seen, retry } = together([]);
    lazy.scan(doc);
    await tick();
    lazy.click({ target: retry });
    await tick();
    assert.equal(seen.reloads, 1);
});

test('the names that share a file share its loader', () => {
    const file = (load) => String(load).match(/import\((.+?)\)/)[1];
    const loaders = new Map();
    for (const [name, load] of Object.entries(PARTS)) {
        assert.equal(loaders.get(file(load)) ?? load, load, name);
        loaders.set(file(load), load);
    }
    assert.equal(PARTS.bsSiteButton, PARTS.bsSiteSwitcher);
});

test('a part that holds typed text keeps the page: "Thử lại" failing again shows the error block again', async () => {
    const { doc, root, retry } = page();
    root.setAttribute('data-bs-lazy-keep', '');
    const { lazy, seen } = loader([false, false]);
    lazy.scan(doc);
    await tick();
    lazy.click({ target: retry });
    await tick();
    assert.equal(seen.reloads, 0);
    assert.equal(root.hasAttribute('data-bs-lazy-failed'), true);
    assert.equal(root.hasAttribute('x-ignore'), true);
});

test('a click elsewhere, or on a root that has not failed, does nothing', async () => {
    const { doc, root, retry } = page();
    const { lazy, seen } = loader([true]);
    lazy.click({ target: retry });
    lazy.click({ target: doc.body });
    await tick();
    assert.equal(seen.loads, 0);
    assert.equal(root.hasAttribute('x-ignore'), true);
});

test('a Livewire redraw of a started part takes the server root without x-ignore; a waiting part keeps it', () => {
    const { doc, root } = page();
    const { lazy } = loader([]);
    const incoming = () => {
        const el = doc.createElement('div');
        el.setAttribute('x-ignore', '');
        el.setAttribute('data-bs-lazy', 'part');
        return el;
    };

    const waiting = incoming();
    lazy.keepStarted(root, waiting); // not started yet: Alpine must keep skipping it
    assert.equal(waiting.hasAttribute('x-ignore'), true);

    root.removeAttribute('x-ignore'); // what start() does once the part runs
    const started = incoming();
    lazy.keepStarted(root, started);
    assert.equal(started.hasAttribute('x-ignore'), false);

    const other = doc.createElement('div'); // any other element of the redraw is left alone
    const otherTo = incoming();
    lazy.keepStarted(other, otherTo);
    assert.equal(otherTo.hasAttribute('x-ignore'), true);
});

test('a part that a redraw adds starts when the added element itself is scanned', async () => {
    const { root } = page();
    const { lazy, seen } = loader([true]);
    lazy.scan(root);
    await tick();
    assert.deepEqual(seen.started, [root]);
    assert.equal(root.hasAttribute('x-ignore'), false);
});

// The new-website page: «Thử lại» is hidden with its block by the press itself, so the page's root takes the focus
// to the heading of what the part stands in, after the loader has run.
test('the new-website page gives the focus a place when «Thử lại» goes away', () => {
    const blade = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/websites/create.blade.php', import.meta.url), 'utf8');
    const pressed = new Function('$event', 'go', blade.match(/x-on:click="(if \(\$event\.target\.closest\('\[data-bs-lazy-retry\]'\)\)[^"]+)"/)[1]);
    const { document } = new JSDOM(`<div data-bs-lazy="bsNewPlan"><button id="own" data-bs-lazy-retry><i></i></button></div>
        <button id="sheet" data-bs-lazy-retry></button><button id="other"></button>`).window;
    const to = (target) => { const seen = []; pressed({ target }, (at) => seen.push(at)); return seen; };
    assert.deepEqual(to(document.querySelector('#own i')), ['[data-nw-custom]']);
    assert.deepEqual(to(document.querySelector('#sheet')), ['[data-nw-focus]']);
    assert.deepEqual(to(document.querySelector('#other')), []);
});
