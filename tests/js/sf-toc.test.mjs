// The post contents marker (resources/js/sf-toc.js): the server prints the side column's contents as
// plain links; the script marks the entry being read with aria-current, in a DOM without a browser:
// `node --test tests/js/sf-toc.test.mjs`. The headings' positions and the observer are stand-ins.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

let load = 0;

const html = `<nav class="post-toc"><ol>
    <li><a class="post-toc__link" href="#muc-a">A</a></li>
    <li><a class="post-toc__link" href="#muc-b">B</a></li>
    <li><a class="post-toc__link" href="#muc-c">C</a></li>
</ol></nav>
<details class="post-toc-phone"><ol><li><a class="post-toc__link" href="#muc-a">A</a></li></ol></details>
<h2 id="muc-a">A</h2><h2 id="muc-b">B</h2><h2 id="muc-c">C</h2>`;

// The page with each heading's top (px from the window's top), and a start() that runs a fresh copy
// of the script; `fire()` plays the observer's callback, as a heading crossing the line would.
function page(tops, { observer = true, body = html } = {}) {
    const dom = new JSDOM(`<!doctype html><body>${body}</body>`);
    const win = dom.window;
    const doc = win.document;
    Object.defineProperty(win, 'innerHeight', { value: 900, configurable: true });
    Object.defineProperty(doc.documentElement, 'scrollHeight', { value: 5000, configurable: true });
    for (const [id, top] of Object.entries(tops)) {
        doc.getElementById(id).getBoundingClientRect = () => ({ top: tops[id] ?? top });
    }
    const seen = { options: null, observed: [], callback: null };
    class Observer {
        constructor(callback, options) {
            seen.callback = callback;
            seen.options = options;
        }
        observe(el) {
            seen.observed.push(el.id);
        }
    }
    if (observer) {
        win.IntersectionObserver = Observer;
        globalThis.IntersectionObserver = Observer;
    } else {
        delete globalThis.IntersectionObserver;
    }
    return {
        doc,
        seen,
        tops,
        current: () => [...doc.querySelectorAll('nav [aria-current]')].map((a) => a.hash),
        start: async () => {
            globalThis.window = win;
            globalThis.document = doc;
            await import(`../../resources/js/sf-toc.js?run=${++load}`);
        },
    };
}

test('the first entry is marked until a heading passes the line a third down the window', async () => {
    const p = page({ 'muc-a': 600, 'muc-b': 1500, 'muc-c': 2400 });
    await p.start();
    assert.deepEqual(p.current(), ['#muc-a']);
    assert.deepEqual(p.seen.observed, ['muc-a', 'muc-b', 'muc-c']);
    assert.equal(p.seen.options.rootMargin, '0px 0px -67% 0px');
});

test('a block this screen does not show is never the one being read, first, in between or last', async () => {
    const none = { top: 0, width: 0, height: 0 };
    for (const [boxes, scrolled, expected] of [
        [{ 'muc-a': none, 'muc-b': { top: 600, width: 300, height: 40 }, 'muc-c': { top: 1500, width: 300, height: 40 } }, 0, '#muc-b'],
        [{ 'muc-a': { top: 100, width: 300, height: 40 }, 'muc-b': none, 'muc-c': { top: 1500, width: 300, height: 40 } }, 0, '#muc-a'],
        [{ 'muc-a': { top: 100, width: 300, height: 40 }, 'muc-b': { top: 600, width: 300, height: 40 }, 'muc-c': none }, 4100, '#muc-b'],
    ]) {
        const p = page({});
        Object.defineProperty(p.doc.defaultView, 'scrollY', { value: scrolled, configurable: true });
        for (const [id, box] of Object.entries(boxes)) {
            p.doc.getElementById(id).getBoundingClientRect = () => box;
        }
        await p.start();
        assert.deepEqual(p.current(), [expected]);
    }
});

test('the entry is the last heading above the line, and only one is marked', async () => {
    const p = page({ 'muc-a': -900, 'muc-b': 100, 'muc-c': 1000 });
    await p.start();
    assert.deepEqual(p.current(), ['#muc-b']);

    // scrolling on: C crosses the line
    p.tops['muc-b'] = -400;
    p.tops['muc-c'] = 250;
    p.seen.callback([]);
    assert.deepEqual(p.current(), ['#muc-c']);

    // back up: B is the one being read again
    p.tops['muc-b'] = 200;
    p.tops['muc-c'] = 1100;
    p.seen.callback([]);
    assert.deepEqual(p.current(), ['#muc-b']);
});

test("a page's contents bar follows the height of the header's row that stays", async () => {
    const body = '<header><div class="sf-rw__stick" id="wide"></div><div class="sf-rw__stick" id="phone"></div></header>'
        + '<nav class="sf-ptoc"><div class="sf-ptoc__list"><a href="#muc-a">A</a></div></nav><h2 id="muc-a">A</h2>';
    const p = page({ 'muc-a': 600, wide: 0, phone: 0 }, { body });
    const heights = { wide: 80.5, phone: 0 };
    const watched = [];
    const callbacks = [];
    const changed = () => callbacks.forEach((callback) => callback());
    p.doc.defaultView.ResizeObserver = globalThis.ResizeObserver = class {
        constructor(callback) {
            callbacks.push(callback);
        }
        observe(el) {
            if (el.id in heights) {
                watched.push(el.id);
                el.getBoundingClientRect = () => ({ height: heights[el.id] });
            }
        }
    };
    await p.start();
    delete globalThis.ResizeObserver;
    const bar = p.doc.querySelector('.sf-ptoc');
    Object.defineProperty(bar, 'offsetHeight', { value: 50 });
    const top = () => bar.style.getPropertyValue('--sf-ptoc-top');
    assert.deepEqual(watched, ['wide', 'phone']);
    changed();
    assert.equal(top(), '80px');
    assert.equal(p.doc.documentElement.style.scrollPaddingTop, '154px');

    // larger text: the phone row takes over
    Object.assign(heights, { wide: 0, phone: 112 });
    changed();
    assert.equal(top(), '112px');
    assert.equal(p.doc.documentElement.style.scrollPaddingTop, '186px');
});

test('the phone list is left as plain links', async () => {
    const p = page({ 'muc-a': 0, 'muc-b': 1000, 'muc-c': 2000 });
    await p.start();
    assert.equal(p.doc.querySelector('.post-toc-phone [aria-current]'), null);
});

test('without IntersectionObserver nothing is marked and the links stay plain', async () => {
    const p = page({ 'muc-a': 0, 'muc-b': 1000, 'muc-c': 2000 }, { observer: false });
    await p.start();
    assert.deepEqual(p.current(), []);
});

test('the last entry is marked once the page is scrolled to its end, even below the line', async () => {
    const p = page({ 'muc-a': -2000, 'muc-b': 200, 'muc-c': 700 });
    await p.start();
    assert.deepEqual(p.current(), ['#muc-b']);
    Object.defineProperty(p.doc.defaultView, 'scrollY', { value: 4100, configurable: true });
    p.seen.callback([]);
    assert.deepEqual(p.current(), ['#muc-c']);
});

// A product's section bar: one row of pills that slides sideways on a narrow screen. The marked pill is
// brought into the row's view by sliding the row itself; a pill already in view leaves the row still.
const bar = `<nav class="product-toc"><ul class="product-toc__list">
    <li><a class="product-toc__link" href="#muc-a">A</a></li>
    <li><a class="product-toc__link" href="#muc-b">B</a></li>
    <li><a class="product-toc__link" href="#muc-c">C</a></li>
</ul></nav>
<h2 id="muc-a">A</h2><h2 id="muc-b">B</h2><h2 id="muc-c">C</h2>`;

test('the product bar marks the pill being read and slides it into the row when it is out of view', async () => {
    const p = page({ 'muc-a': 600, 'muc-b': 1500, 'muc-c': 2400 }, { body: bar });
    const strip = p.doc.querySelector('.product-toc__list');
    strip.getBoundingClientRect = () => ({ left: 0, right: 300, width: 300 });
    const pills = [...strip.querySelectorAll('a')];
    pills.forEach((a, i) => {
        a.getBoundingClientRect = () => ({ left: i * 200 - strip.scrollLeft, right: i * 200 + 150 - strip.scrollLeft, width: 150 });
    });
    await p.start();
    assert.deepEqual(p.current(), ['#muc-a']);
    assert.equal(strip.scrollLeft, 0);

    // C passes the line: its pill (400-550) is past the row's right edge, so the row slides to centre it
    p.tops['muc-a'] = -2000;
    p.tops['muc-b'] = -1000;
    p.tops['muc-c'] = 100;
    p.seen.callback([]);
    assert.deepEqual(p.current(), ['#muc-c']);
    assert.equal(strip.scrollLeft, 325);
});

test('the product bar shows its arrows and edge fade only on the side that has more, and the arrows slide it', async () => {
    const withArrows = bar
        .replace('<ul class="product-toc__list">', '<button data-toc-prev hidden></button><ul class="product-toc__list">')
        .replace('</ul></nav>', '</ul><button data-toc-next hidden></button></nav>');
    const p = page({ 'muc-a': 600, 'muc-b': 1500, 'muc-c': 2400 }, { body: withArrows });
    const nav = p.doc.querySelector('.product-toc');
    const strip = p.doc.querySelector('.product-toc__list');
    const prev = p.doc.querySelector('[data-toc-prev]');
    const next = p.doc.querySelector('[data-toc-next]');
    Object.defineProperty(strip, 'clientWidth', { value: 300 });
    Object.defineProperty(strip, 'scrollWidth', { value: 900 });
    const slid = [];
    strip.scrollBy = (o) => slid.push(o.left);
    await p.start();
    assert.equal(prev.hidden, true);
    assert.equal(next.hidden, false);
    assert.equal(nav.hasAttribute('data-fade-end'), true);
    assert.equal(nav.hasAttribute('data-fade-start'), false);

    next.dispatchEvent(new p.doc.defaultView.Event('click'));
    assert.deepEqual(slid, [240]);

    strip.scrollLeft = 600;
    strip.dispatchEvent(new p.doc.defaultView.Event('scroll'));
    assert.equal(prev.hidden, false);
    assert.equal(next.hidden, true);
    assert.equal(nav.hasAttribute('data-fade-start'), true);
});

test('the contents bar of a page marks the section being read the same way', async () => {
    const body = bar.replaceAll('product-toc', 'sf-ptoc');
    const p = page({ 'muc-a': -400, 'muc-b': 100, 'muc-c': 900 }, { body });
    p.doc.querySelector('.sf-ptoc__list').scrollBy = () => {};
    await p.start();
    assert.deepEqual(p.current(), ['#muc-b']);
});
