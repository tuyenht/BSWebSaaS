// The full-screen page builder (resources/js/admin-builder.js): which frame messages it believes, how
// the page is scaled into the middle column, the search that ignores Vietnamese marks, the pacing of
// preview loads, what an empty written body is, how the right panel's forms follow the builder opening
// and closing; and what the frame's own script (resources/js/sf-builder-bridge.js) tells it. `node --test tests/js/admin-builder.test.mjs`.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { askFor, blankHtml, builder, BYTES, CODE_WAIT, CODES, current, fieldGroups, fieldHint, fieldsIn, fill, fit, focusShown, fold, followSort, formsKeeper, freshFrame, frameOf, history, dialogSections, idsOf, insPick, itemOf, keptDevice, lostKey, makeNonce, markHint, markItem, matchField, moved, pacer, pageCode, placeCards, rankTemplates, record, SETTLE, stamp, STEPS, tplPick, trusted, WIDTHS } from '../../resources/js/admin-builder.js';


const ORIGIN = 'https://admin.example.test';
const shownWin = { name: 'shown' };
const loadingWin = { name: 'loading' };
const frames = { shown: { win: shownWin, nonce: 'a'.repeat(32) }, loading: { win: loadingWin, nonce: 'b'.repeat(32) } };
const ctx = { origin: ORIGIN, frames, count: 3 };
const msg = (data, { origin = ORIGIN, source = shownWin } = {}) => ({ origin, source, data });

test('the phone mark of a hidden block stays over the «+» at the block’s bottom edge, and off its name on a low block', () => {
    const css = readFileSync(new URL('../../resources/css/sf-builder-bridge.css', import.meta.url), 'utf8');
    const reach = -Number(css.match(/\.pbx-ins \{[^}]*margin-top: calc\((-?\d+)px/)[1]); // how far the «+» goes into the block
    const [, low, room, high] = css.match(/bottom: clamp\((\d+)px \* var\(--pbx-i, 1\), 100% - (\d+)px \* var\(--pbx-i, 1\), (\d+)px \* var\(--pbx-i, 1\)\)/).map(Number);
    const bottom = (block) => Math.max(low, Math.min(block - room, high));
    assert.equal(reach, 20);
    assert.ok(bottom(180) >= reach + 2, 'clear of the «+»');
    assert.ok(60 - bottom(60) - 26 >= 26, 'most of the name of a 60px block stays free');
});

test('believes a shown page only from this origin, from the frame on screen, with its nonce', () => {
    const ok = { type: 'scroll', nonce: 'a'.repeat(32), i: 1, off: 20 };
    assert.deepEqual(trusted(msg(ok), ctx), ok);
    assert.equal(trusted(msg(ok, { origin: 'https://evil.test' }), ctx), null, 'another origin');
    assert.equal(trusted(msg(ok, { origin: 'null' }), ctx), null, 'a sandboxed page');
    assert.equal(trusted(msg(ok, { source: loadingWin }), ctx), null, 'the frame still loading');
    assert.equal(trusted(msg(ok, { source: {} }), ctx), null, 'some other window');
    assert.equal(trusted(msg({ ...ok, nonce: 'b'.repeat(32) }), ctx), null, 'the loading frame’s nonce');
    assert.equal(trusted(msg({ ...ok, nonce: undefined }), ctx), null, 'no nonce');
    assert.equal(trusted(msg({ ...ok, type: 'eval' }), ctx), null, 'a type not listed');
    assert.equal(trusted(msg({ ...ok, type: 'eval', rects: [[0, 0, 1, 1]] }), ctx), null, 'a type not listed, shaped like one that is');
    assert.equal(trusted(msg('scroll'), ctx), null, 'not an object');
    assert.equal(trusted(null, ctx), null);
});

test('takes ready and error only from the frame loading, with that load’s nonce', () => {
    const ready = { type: 'ready', nonce: 'b'.repeat(32), n: 3, height: 2400 };
    assert.deepEqual(trusted(msg(ready, { source: loadingWin }), ctx), ready);
    assert.equal(trusted(msg(ready, { source: shownWin }), ctx), null, 'the frame on screen');
    assert.equal(trusted(msg({ ...ready, nonce: 'a'.repeat(32) }, { source: shownWin }), ctx), null, 'the frame on screen, with its own nonce');
    assert.equal(trusted(msg({ type: 'scroll', nonce: 'b'.repeat(32), i: 0, off: 0 }, { source: loadingWin }), ctx), null, 'a page still loading does not report');
    assert.equal(trusted(msg({ ...ready, nonce: 'a'.repeat(32) }, { source: loadingWin }), ctx), null, 'an older load');
    assert.equal(trusted(msg(ready, { source: loadingWin }), { ...ctx, frames: { shown: frames.shown, loading: null } }), null, 'nothing loading');

    const err = { type: 'error', nonce: 'b'.repeat(32), code: 429, retry: 30 };
    assert.deepEqual(trusted(msg(err, { source: loadingWin }), ctx), err);
});

test('drops numbers out of range or not whole', () => {
    const at = (data, source = shownWin) => trusted(msg({ nonce: source === shownWin ? 'a'.repeat(32) : 'b'.repeat(32), ...data }, { source }), ctx);
    assert.equal(at({ type: 'ready', n: 4, height: 10 }, loadingWin), null, 'more blocks than the page has');
    assert.equal(at({ type: 'ready', n: 1.5, height: 10 }, loadingWin), null);
    assert.equal(at({ type: 'ready', n: 1, height: -1 }, loadingWin), null);
    assert.equal(at({ type: 'ready', n: '1', height: 10 }, loadingWin), null, 'a string');
    assert.equal(at({ type: 'scroll', i: 1, off: Number.NaN }), null);
    assert.equal(at({ type: 'scroll', i: 1, off: 1e12 }), null);
    assert.equal(at({ type: 'select', i: 3 }), null, 'past the last block');
    assert.notEqual(at({ type: 'select', i: 2 }), null);
    assert.equal(at({ type: 'insert', at: 4 }), null);
    assert.equal(at({ type: 'key', key: 'Enter' }), null);
    assert.notEqual(at({ type: 'key', key: 'Escape' }), null);
    assert.notEqual(at({ type: 'key', key: 'z', shift: false }), null);
    assert.notEqual(at({ type: 'key', key: 'y', shift: false }), null);
    assert.notEqual(at({ type: 'key', key: 'd', shift: true }), null);
    assert.equal(at({ type: 'key', key: 'z' }), null, 'whether Shift was held is said');
    assert.notEqual(at({ type: 'key', key: 'z', shift: false, repeat: true }), null);
    assert.equal(at({ type: 'key', key: 'z', shift: false, repeat: 'yes' }), null, 'a held key is said as true or false');
    assert.equal(at({ type: 'key', key: 'x', shift: false }), null, 'a key not listed');
    assert.notEqual(at({ type: 'key', key: 'Delete', i: 2 }), null);
    assert.notEqual(at({ type: 'key', key: 'Backspace', i: 0 }), null);
    assert.equal(at({ type: 'key', key: 'Delete', i: 3 }), null, 'past the last block');
    assert.equal(at({ type: 'key', key: 'Delete' }), null, 'which block is said');
    assert.equal(at({ type: 'key', key: 'Delete', i: '1' }), null, 'a string');
    assert.equal(at({ type: 'rects', rects: [[0, 0, 10]] }), null);
    assert.equal(at({ type: 'rects', rects: [[0, 0, 10, 10], [0, 0, 1, 1], [0, 0, 1, 1], [0, 0, 1, 1]] }), null, 'more rects than blocks');
    assert.notEqual(at({ type: 'rects', rects: [[0, 0, 10, 10]] }), null);
    assert.notEqual(at({ type: 'rects', rects: [[0, 0, 10, 10]], pill: null }), null);
    assert.notEqual(at({ type: 'rects', rects: [[0, 0, 10, 10]], pill: [240, 20] }), null);
    assert.equal(at({ type: 'rects', rects: [[0, 0, 10, 10]], pill: [240] }), null);
    assert.equal(at({ type: 'rects', rects: [[0, 0, 10, 10]], pill: ['240', 20] }), null);
});

test('knows only the refusal codes the preview gives, and a wait only with 429', () => {
    const at = (data) => trusted(msg({ type: 'error', nonce: 'b'.repeat(32), ...data }, { source: loadingWin }), ctx);
    assert.deepEqual(CODES, [403, 404, 413, 419, 422, 429, 500, 503], 'BuilderFrameError::CODES');
    for (const code of CODES) {
        assert.notEqual(at({ code, retry: code === 429 ? 5 : 0 }), null, String(code));
    }
    assert.equal(at({ code: 418, retry: 0 }), null, 'a code the preview never gives');
    assert.equal(at({ code: 0, retry: 0 }), null);
    assert.equal(at({ code: 429, retry: 0 }), null, 'a 429 says how long');
    assert.equal(at({ code: 429, retry: 301 }), null);
    assert.equal(at({ code: 422, retry: 5 }), null, 'a wait without 429');
});

test('keeps the device width and scales down, never up, to the room there is', () => {
    assert.deepEqual(WIDTHS, { desktop: 1080, tablet: 834, phone: 390 });
    assert.deepEqual(fit(1200, 700, 1080), { s: 1, percent: 100, height: 700 });
    const half = fit(540, 600, 1080);
    assert.equal(half.s, 0.5);
    assert.equal(half.percent, 50);
    assert.equal(half.height, 1200, 'once scaled the frame fills the room’s height');
    assert.equal(fit(695, 500, 834).percent, 83);
    assert.equal(fit(0, 500, 390).s, 1, 'no room measured yet');
    assert.equal(fit(390, 10, 390).height, 240, 'never lower than a usable frame');
});

test('finds blocks without Vietnamese marks and in any case', () => {
    assert.equal(fold('Thư viện ảnh'), 'thu vien anh');
    assert.equal(fold('ĐỘI NGŨ'), 'doi ngu');
    assert.ok(fold('Liên hệ & bản đồ').includes(fold('lien he')));
    assert.equal(fold(null), '');
});

test('makes a new 32-digit hex nonce for each load', () => {
    let k = 0;
    const source = { getRandomValues: (a) => a.fill(k++ * 17 % 256) };
    const one = makeNonce(source);
    assert.match(one, /^[0-9a-f]{32}$/);
    assert.notEqual(makeNonce(source), one);
    assert.match(makeNonce(), /^[0-9a-f]{32}$/);
});

test('waits for the typing to stop and keeps two seconds between loads', () => {
    let now = 0;
    const timers = [];
    const p = pacer({
        now: () => now,
        later: (f, ms) => {
            const t = { f, at: now + ms, live: true };
            timers.push(t);
            return t;
        },
        cancel: (t) => {
            if (t) {
                t.live = false;
            }
        },
        gap: 2000,
    });
    const runs = [];
    const tick = (to) => {
        now = to;
        for (const t of timers) {
            if (t.live && t.at <= now) {
                t.live = false;
                t.f();
            }
        }
    };

    p.ask(600, () => runs.push(now));
    tick(300);
    p.ask(600, () => runs.push(now)); // a later keystroke restarts the wait
    tick(899);
    assert.deepEqual(runs, []);
    tick(900);
    assert.deepEqual(runs, [900]);

    p.ask(0, () => runs.push(now)); // straight after: held to the gap
    tick(1000);
    assert.deepEqual(runs, [900]);
    tick(2900);
    assert.deepEqual(runs, [900, 2900]);

    p.ask(600, () => runs.push(now));
    p.stop();
    tick(10000);
    assert.deepEqual(runs, [900, 2900], 'stopped');
});

test('reads a written body with nothing to see as empty', () => {
    assert.equal(blankHtml(''), true);
    assert.equal(blankHtml('<p>&nbsp;</p><p><br></p>'), true);
    assert.equal(blankHtml('<p>​</p>'), true);
    assert.equal(blankHtml('<p>Chào</p>'), false);
    assert.equal(blankHtml('<p><img src="a.jpg"></p>'), false);
    assert.equal(blankHtml('<hr>'), false);
});

// The frame's script, run in a page (jsdom) whose marked elements carry `marks` as data-pb-i, in order,
// each 100px high below the one before (an empty mark is 0 high: `empty` lists their positions), further down
// by the rooms the frame's script gave the names. What it
// posts to the editor is collected; `tell` sends it a message as the editor would (or as anyone else
// would, with its options).
let runs = 0;
await import('../../resources/js/sf-builder-type.js'); // read once here, so no test ends while its page still loads it
const GLOBALS = ['window', 'document', 'HTMLElement', 'Element', 'MutationObserver', 'requestAnimationFrame'];
async function bridge(t, marks, { empty = [], html = null } = {}) {
    const nonce = 'b'.repeat(32);
    const body = html ?? marks.map((i, k) => (empty.includes(k) ? `<div data-pb-i="${i}" data-pb-empty="draft"></div>` : `<section data-pb-i="${i}"><a href="/x">x</a></section>`)).join('');
    const dom = new JSDOM(`<!doctype html><html><head><meta name="bs-pb" content="${nonce}"></head><body>${body}<form><button>s</button></form></body></html>`,
        { url: `${ORIGIN}/preview`, pretendToBeVisual: true });
    const w = dom.window;
    const sent = [];
    const parent = { postMessage: (m, to) => sent.push({ m, to }) };
    Object.defineProperty(w, 'parent', { value: parent, configurable: true });
    w.scrollTo = () => {};
    const marked = Array.from(w.document.querySelectorAll('[data-pb-i]'));
    const px = (v) => Number.parseFloat(v) || 0;
    const rooms = (k) => marked.slice(0, k + 1).reduce((sum, el, n) => sum + px(el.style.marginTop) + (n < k ? px(el.style.minHeight) : 0), 0);
    marked.forEach((el, k) => {
        el.getBoundingClientRect = () => {
            const h = empty.includes(k) ? px(el.style.minHeight) : 100;
            const top = k * 100 + rooms(k);

            return { top, left: 0, right: 1000, bottom: top + h, width: 1000, height: h };
        };
    });
    for (const name of GLOBALS) {
        globalThis[name] = name === 'window' ? w : name === 'document' ? w.document : w[name];
    }
    t.after(async () => {
        await new Promise((r) => setTimeout(r));
        for (const name of GLOBALS) {
            delete globalThis[name];
        }
        w.close();
    });
    await import(`../../resources/js/sf-builder-bridge.js?run=${++runs}`);
    // jsdom lays nothing out: the room under the last block sits where the blocks above end
    const room = w.document.querySelector('.pbx-gap');
    if (room) {
        room.getBoundingClientRect = () => {
            const top = marked.length * 100 + rooms(marked.length);

            return { top, left: 0, right: 1000, bottom: top + 74, width: 1000, height: 74 };
        };
    }
    const tell = (data, { origin = ORIGIN, source = parent, key = nonce } = {}) => {
        const e = new w.MessageEvent('message', { data: { ...data, nonce: key }, origin });
        Object.defineProperty(e, 'source', { value: source });
        w.dispatchEvent(e);
    };

    return { sent, w, doc: w.document, tell, layer: () => w.document.querySelector('.pbx') };
}
const SAY = { pick: 'Chọn khối :name', ins: 'Chèn khối vào đây', pill: 'Chèn khối', end: 'Thêm khối vào cuối trang' };

const BLOCKS = '<main><section data-pb-i="0" class="sf-band sf-band--dark sf-faq">F</section>'
    + '<div data-pb-i="1" data-pb-hidden class="sf-s sf-s--sch-soft sf-s--pt-l"><section class="hero">H</section></div>'
    + '<div data-pb-i="2" class="sf-s sf-s--image sf-s--ov-0"><section class="cta">C</section></div>'
    + '<section data-pb-i="3" data-pb-hidden class="page-band">T</section></main>';

test('a set tried from the editor is drawn as the page will draw it, and put back exactly when it ends', async (t) => {
    const p = await bridge(t, [], { html: BLOCKS });
    p.tell({ type: 'init', names: ['a', 'b', 'c', 'd'], say: SAY });
    await new Promise((r) => setTimeout(r, 30));
    const main = p.doc.querySelector('main');
    // every block's attributes and classes, in no order (a style emptied is none)
    const shape = () => [...main.querySelectorAll('*')].map((el) => [el.tagName, [...el.classList].sort().join(' '), el.getAttributeNames().filter((n) => n !== 'class' && el.getAttribute(n) !== '').sort().map((n) => `${n}=${el.getAttribute(n)}`)]);
    const before = shape();
    const at = (i) => p.doc.querySelector(`[data-pb-i="${i}"]`);
    // a block with no wrapper gets the one the page prints, which takes its place; an older band goes plain
    const faq = p.doc.querySelector('.sf-faq');
    // jsdom lays nothing out: the wrapper is as large as what it holds
    p.w.Element.prototype.getBoundingClientRect = () => ({ top: 0, left: 0, right: 1000, bottom: 100, width: 1000, height: 100 });
    const room = faq.style.marginTop;
    p.tell({ type: 'look', i: 0, set: 'brand' });
    assert.equal(at(0).className, 'sf-s sf-s--sch-brand');
    assert.equal(at(0).firstElementChild, faq);
    assert.equal(faq.hasAttribute('data-pb-i'), false);
    // the room of its name goes above the wrapper, and back
    assert.equal(room, '36px');
    assert.deepEqual([at(0).style.marginTop, faq.style.marginTop], [room, '']);
    assert.deepEqual([faq.classList.contains('sf-band--dark'), faq.classList.contains('sf-band--none')], [false, true]);
    // the next set ends the one before
    p.tell({ type: 'look', i: 1, set: 'dark' });
    assert.equal(faq.parentElement, main);
    assert.equal(faq.style.marginTop, room);
    assert.equal(at(1).className, 'sf-s sf-s--pt-l sf-s--sch-dark');
    p.tell({ type: 'look', i: 3, set: 'light' });
    assert.equal(at(3).className, 'sf-s sf-s--sch-light');
    assert.equal(at(3).hasAttribute('data-pb-hidden'), true);
    p.tell({ type: 'look', i: 3, set: null });
    assert.deepEqual(shape(), before);
});

test('a set leaves a photo block as it is, and only a listed set on a whole block is taken', async (t) => {
    const p = await bridge(t, [], { html: BLOCKS });
    p.tell({ type: 'init', names: ['a', 'b', 'c', 'd'], say: SAY });
    await new Promise((r) => setTimeout(r, 30));
    const main = p.doc.querySelector('main');
    const before = main.innerHTML;
    for (const more of [{ i: 2, set: 'dark' }, { i: 0, set: 'sf-s--x' }, { i: 0 }, { i: 1.5, set: 'dark' }, { i: 4, set: 'dark' }, { i: '0', set: 'dark' }]) {
        p.tell({ type: 'look', ...more });
        assert.equal(main.innerHTML, before, JSON.stringify(more));
    }
    p.tell({ type: 'look', i: 0, set: 'dark' }, { key: 'c'.repeat(32) });
    assert.equal(main.innerHTML, before, 'another load’s nonce');
});

test('a block holding a frame is not moved: a plain band wears the set itself, any other keeps its look', async (t) => {
    const p = await bridge(t, [], { html: '<main><section data-pb-i="0" class="sf-band sf-band--none"><iframe></iframe></section><div data-pb-i="1" class="richtext"><iframe></iframe></div></main>' });
    p.tell({ type: 'init', names: ['a', 'b'], say: SAY });
    await new Promise((r) => setTimeout(r, 30));
    const band = p.doc.querySelector('[data-pb-i="0"]');
    p.tell({ type: 'look', i: 0, set: 'soft' });
    assert.equal(band.className, 'sf-band sf-band--none sf-s sf-s--sch-soft');
    p.tell({ type: 'look', i: 1, set: 'soft' });
    assert.equal(band.className, 'sf-band sf-band--none');
    assert.equal(p.doc.querySelector('[data-pb-i="1"]').className, 'richtext');
    assert.equal(p.doc.querySelector('.sf-s'), null);
});

test('an older band under its wrapper goes plain; one that cannot be moved wears the set itself, and a block that takes no set keeps its band', async (t) => {
    const p = await bridge(t, [], { html: '<main><div data-pb-i="0" class="sf-s sf-s--pt-l"><section class="sf-band sf-band--tint">F</section></div>'
        + '<div data-pb-i="1" class="about-band about-band--tint"><iframe></iframe></div>'
        + '<div data-pb-i="2" class="about-band about-band--surface">A</div>'
        + '<div data-pb-i="3" class="other"><div class="sf-band--dark"><iframe></iframe></div></div></main>' });
    p.tell({ type: 'init', names: ['a', 'b', 'c', 'd'], say: SAY });
    const main = p.doc.querySelector('main');
    const at = (i) => p.doc.querySelector(`[data-pb-i="${i}"]`);
    const names = () => [...main.querySelectorAll('*')].map((el) => [...el.classList].sort().join(' '));
    const before = names();
    p.tell({ type: 'look', i: 0, set: 'dark' });
    assert.equal(at(0).className, 'sf-s sf-s--pt-l sf-s--sch-dark');
    assert.equal(at(0).firstElementChild.className, 'sf-band sf-band--none');
    p.tell({ type: 'look', i: 1, set: 'dark' });
    assert.equal(at(1).className, 'about-band sf-s sf-s--sch-dark');
    p.tell({ type: 'look', i: 2, set: 'dark' });
    assert.equal(at(2).className, 'sf-s sf-s--sch-dark');
    assert.equal(at(2).firstElementChild.className, 'about-band');
    p.tell({ type: 'look', i: 3, set: 'dark' });
    assert.deepEqual(names(), before, 'no set can be shown on it: it stays as it is');
});

test('a block holding the focus is not moved into a wrapper, nor out of one before the focus has left it', async (t) => {
    const p = await bridge(t, [], { html: '<main><div data-pb-i="0" class="hero"><p tabindex="-1">Gõ</p></div><p id="other" tabindex="-1">x</p></main>' });
    p.tell({ type: 'init', names: ['a'], say: SAY });
    p.doc.querySelector('main').inert = false;
    const main = p.doc.querySelector('main');
    const hero = p.doc.querySelector('.hero');
    const words = hero.firstElementChild;
    const other = p.doc.querySelector('#other');
    words.focus();
    p.tell({ type: 'look', i: 0, set: 'dark' });
    assert.equal(hero.parentElement, main);
    assert.equal(p.doc.querySelector('.sf-s'), null);
    assert.equal(p.doc.activeElement, words);
    // typed in while the set shows: the colours go at once, the block once the focus has left
    other.focus();
    p.tell({ type: 'look', i: 0, set: 'dark' });
    assert.equal(hero.parentElement.className, 'sf-s sf-s--sch-dark');
    words.focus();
    p.tell({ type: 'look', i: 0, set: null });
    assert.equal(p.doc.activeElement, words);
    assert.equal(p.doc.querySelector('.sf-s'), null);
    other.focus();
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(hero.parentElement, main);
    assert.equal(hero.dataset.pbI, '0');
    // the next set comes between the focus leaving and the block going back
    p.tell({ type: 'look', i: 0, set: 'dark' });
    words.focus();
    p.tell({ type: 'look', i: 0, set: null });
    other.focus();
    p.tell({ type: 'look', i: 0, set: 'soft' });
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(hero.parentElement.className, 'sf-s sf-s--sch-soft');
    p.tell({ type: 'look', i: 0, set: null });
    assert.equal(hero.parentElement, main);
    assert.equal(hero.dataset.pbI, '0');
});

test('where the browser can move a block without taking it off the page, it is moved so both ways, the focus in it or not', async (t) => {
    const p = await bridge(t, [], { html: '<main><div data-pb-i="0" class="hero"><p tabindex="-1">Gõ</p></div></main>' });
    const main = p.doc.querySelector('main');
    const hero = p.doc.querySelector('.hero');
    const moves = [];
    p.w.Element.prototype.moveBefore = function (el, before) {
        moves.push([this.className || this.tagName, el.className]);
        this.insertBefore(el, before);
    };
    p.tell({ type: 'init', names: ['a'], say: SAY });
    p.tell({ type: 'look', i: 0, set: 'dark' });
    hero.firstElementChild.focus();
    p.tell({ type: 'look', i: 0, set: null });
    assert.deepEqual(moves, [['sf-s sf-s--sch-dark', 'hero'], ['MAIN', 'hero']]);
    assert.equal(hero.parentElement, main);
    assert.equal(p.doc.querySelector('.sf-s'), null);
});

// The editor as formsKeeper sees it: each call waits until the test answers it; an answered open or
// close redraws data-pb-forms as the server would (when `draws` lets it), before the promise settles.
function fakeEditor({ draws = true } = {}) {
    const st = { drawn: false, calls: [], told: [], waiting: [] };
    st.keeper = formsKeeper({
        drawn: () => st.drawn,
        call: (open) => {
            st.calls.push(open);

            return new Promise((resolve, reject) => {
                st.waiting.push({
                    ok: () => {
                        if (draws) {
                            st.drawn = open;
                        }
                        resolve(open ? '/preview' : undefined);
                    },
                    fail: (status) => reject({ status, body: null, json: null, errors: null }),
                });
            });
        },
        told: (status) => st.told.push(status),
    });
    st.answer = async (how = 'ok', status = null) => {
        const w = st.waiting.shift();
        assert.ok(w, 'a call is waiting');
        if (how === 'ok') {
            w.ok();
        } else {
            w.fail(status);
        }
        await settle();
    };

    return st;
}
const settle = () => new Promise((r) => setImmediate(r));

test('a close still on its way when the builder reopens is put right once it lands', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer();
    assert.equal(ed.drawn, true);

    ed.keeper.sync(false); // «Thu nhỏ»
    await settle();
    ed.keeper.sync(true); // opened again before the close was answered: the forms still read as drawn
    await settle();
    assert.deepEqual(ed.calls, [true, false], 'one call at a time');
    await ed.answer(); // the close lands: nothing drawn while the builder is open
    assert.equal(ed.drawn, false);
    assert.deepEqual(ed.calls, [true, false, true], 'asks for the forms again');
    await ed.answer();
    assert.equal(ed.drawn, true);
    ed.keeper.redrawn();
    await settle();
    assert.deepEqual(ed.calls, [true, false, true], 'nothing more once it matches');
});

test('an open still on its way when the builder closes is undone once it lands', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    ed.keeper.sync(false);
    await settle();
    await ed.answer(); // the open lands after the builder closed
    assert.deepEqual(ed.calls, [true, false]);
    await ed.answer();
    assert.equal(ed.drawn, false, 'not drawn twice until a reload');
    assert.ok(!ed.told.some((s) => s !== null), 'no error said');
});

test('a refused open says why, asks no more by itself, and «Thử lại» asks again', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer('fail', 403);
    assert.deepEqual(ed.told, [403], 'the panel says why instead of staying blank');
    for (let i = 0; i < 3; i++) {
        ed.keeper.redrawn();
        await settle();
    }
    assert.deepEqual(ed.calls, [true], 'no redraw starts a loop');

    ed.keeper.retry();
    await settle();
    assert.deepEqual(ed.calls, [true, true]);
    await ed.answer();
    assert.equal(ed.drawn, true);
    assert.equal(ed.told.at(-1), null, 'the error goes once the forms are there');
});

test('an open that never reached the server says so and goes again at the next redraw', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer('fail', null);
    assert.deepEqual(ed.told, [0], 'no answer: the connection text');
    await settle();
    assert.deepEqual(ed.calls, [true], 'not tried again at once');
    ed.keeper.redrawn(); // the connection is back: an update of the editor landed
    await settle();
    assert.deepEqual(ed.calls, [true, true]);
    await ed.answer();
    assert.equal(ed.drawn, true);
    assert.equal(ed.told.at(-1), null);
});

test('a refused close says nothing, and a closed builder never asks for the forms', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer();
    ed.keeper.sync(false);
    await settle();
    await ed.answer('fail', 403);
    assert.ok(!ed.told.some((s) => s !== null), 'a closed builder shows no error');
    ed.keeper.redrawn();
    await settle();
    assert.deepEqual(ed.calls, [true, false]);
});

test('a reply that draws nothing is not asked again on every redraw', async () => {
    const ed = fakeEditor({ draws: false });
    ed.keeper.sync(true);
    await settle();
    await ed.answer();
    for (let i = 0; i < 5; i++) {
        ed.keeper.redrawn();
        await settle();
    }
    assert.deepEqual(ed.calls, [true]);
    ed.keeper.sync(false);
    await settle();
    ed.keeper.sync(true); // opening again asks once more
    await settle();
    assert.deepEqual(ed.calls, [true, true]);
});

test('the frame says ready with the editor’s blocks it drew: a shared block’s blocks count as the one reference', async (t) => {
    // block 0, then a shared block (place 1) that brought three blocks, then block 2
    const { sent } = await bridge(t, [0, 1, 1, 1, 2]);
    const ready = sent.find((s) => s.m.type === 'ready');
    assert.equal(ready.m.n, 3);
    assert.equal(ready.to, ORIGIN, 'only to this origin');
    assert.deepEqual(trusted({ origin: ORIGIN, source: loadingWin, data: ready.m }, ctx), ready.m,
        'a page whose shared block holds several blocks is believed (three blocks in the editor)');

    // a page of one shared block of two blocks: one block in the editor
    const one = (await bridge(t, [0, 0])).sent.find((s) => s.m.type === 'ready');
    assert.equal(one.m.n, 1);
    assert.notEqual(trusted({ origin: ORIGIN, source: loadingWin, data: one.m }, { ...ctx, count: 1 }), null);
});

test('the frame passes Escape on only when the page itself did not use it', async (t) => {
    const { sent, w, doc } = await bridge(t, [0]);
    const keys = () => sent.filter((s) => s.m.type === 'key').length;
    const esc = (target, taken = false) => {
        const e = new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        if (taken) {
            e.preventDefault();
        }
        target.dispatchEvent(e);
    };
    esc(doc.body);
    assert.equal(keys(), 1);
    esc(doc.body, true);
    assert.equal(keys(), 1, 'a widget of the page took it');
    const dlg = doc.createElement('dialog');
    dlg.setAttribute('open', '');
    const inside = doc.createElement('button');
    dlg.append(inside);
    doc.body.append(dlg);
    esc(inside);
    assert.equal(keys(), 1, 'the focus is in an open dialog of the page (the photo viewer)');
    doc.body.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    assert.equal(keys(), 1, 'only Escape');
    doc.body.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
    assert.deepEqual([keys(), sent.at(-1).m.key], [2, 'Tab'], 'and Tab: the focus moves on in the page');
});

test('the frame leaves room for «Thêm khối vào cuối trang» right after the last block, before the rest of the page', async (t) => {
    const { doc } = await bridge(t, [0, 1, 1, 2]);
    const gap = doc.querySelector('.pbx-gap');
    assert.ok(gap, 'one room in the flow');
    assert.equal(doc.querySelectorAll('.pbx-gap').length, 1);
    assert.equal(gap.previousElementSibling, Array.from(doc.querySelectorAll('[data-pb-i]')).at(-1), 'right after the last block');
    assert.equal(gap.nextElementSibling.tagName, 'FORM', 'the rest of the page (the footer) comes after it');
    assert.equal(gap.getAttribute('aria-hidden'), 'true');
    assert.equal(gap.inert, true);
});

test('a block hidden from visitors is veiled with a pill saying so, its own button still choosing it and naming it hidden', async (t) => {
    const { sent, w, doc, tell } = await bridge(t, [], { html: '<section data-pb-i="0">a</section><section data-pb-i="1" data-pb-hidden>b</section><div data-pb-i="2" data-pb-empty="draft" data-pb-hidden></div>' });
    tell({ type: 'init', names: ['A', 'Giá $& $1', 'C'], say: { ...SAY, off: 'Đã ẩn — khách không thấy khối này', offShort: 'Đã ẩn · khách không thấy' } });
    await new Promise((r) => w.setTimeout(r, 60));
    const pick = (i) => doc.querySelector(`.pbx-pick[data-i="${i}"]`);
    assert.equal(pick(0).querySelector('.pbx-off'), null, 'a block visitors get has no pill');
    assert.equal(pick(0).classList.contains('pbx-pick--off'), false);
    assert.equal(pick(0).getAttribute('aria-label'), 'Chọn khối A');
    assert.equal(pick(1).classList.contains('pbx-pick--off'), true);
    assert.equal(pick(1).querySelectorAll('.pbx-off').length, 1);
    assert.equal(pick(1).querySelector('.pbx-off').textContent, 'Đã ẩn — khách không thấy khối này');
    assert.equal(pick(1).querySelector('.pbx-off').dataset.short, 'Đã ẩn · khách không thấy', 'the shorter words of a phone-wide page');
    assert.equal(pick(1).querySelector('.pbx-off').getAttribute('aria-hidden'), 'true');
    assert.equal(pick(1).getAttribute('aria-label'), 'Chọn khối Giá $& $1 · Đã ẩn — khách không thấy khối này');
    assert.equal(pick(2).classList.contains('pbx-pick--off'), true, 'a hidden shared block that shows nothing too');
    // a press on the pill is a press on the block
    pick(1).querySelector('.pbx-off').dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true }));
    assert.equal(sent.at(-1).m.i, 1);
});

test('the room goes after a shared block’s wrapper, at the level of the first block', async (t) => {
    const { doc } = await bridge(t, [], { html: '<main><section data-pb-i="0">a</section><div class="shared"><section data-pb-i="1">b</section><section data-pb-i="1">c</section></div></main><footer>f</footer>' });
    const gap = doc.querySelector('.pbx-gap');
    assert.equal(gap.parentElement.tagName, 'MAIN');
    assert.equal(gap.previousElementSibling.className, 'shared');
});

test('the frame draws the builder’s buttons in the order of the blocks, with the editor’s words, over an inert page', async (t) => {
    const { doc, tell, layer } = await bridge(t, [0, 1, 1, 2]);
    assert.equal(layer().children.length, 0, 'nothing before the editor sends the names');
    assert.ok(Array.from(doc.body.children).filter((el) => el !== layer()).every((el) => el.inert === true), 'the page itself is inert');

    tell({ type: 'init', names: ['Ảnh bìa', 'Khối dùng chung A', null], say: SAY, boost: 2 });
    const buttons = Array.from(layer().querySelectorAll('button'));
    assert.deepEqual(buttons.map((b) => `${b.className}:${b.dataset.i}`),
        ['pbx-ins:0', 'pbx-pick:0', 'pbx-ins:1', 'pbx-pick:1', 'pbx-ins:2', 'pbx-ins pbx-end:3'],
        '«Chèn khối vào đây» above each block, then its own button, «Thêm khối vào cuối trang» last; written text has no button of its own');
    assert.equal(buttons[1].getAttribute('aria-label'), 'Chọn khối Ảnh bìa');
    assert.equal(buttons[1].getAttribute('aria-pressed'), 'false');
    assert.equal(buttons[1].textContent, 'Ảnh bìa');
    assert.equal(buttons[0].getAttribute('aria-label'), 'Chèn khối vào đây');
    assert.equal(buttons[5].textContent, 'Thêm khối vào cuối trang');
    assert.equal(layer().style.getPropertyValue('--pbx-b'), '2px');
    // the shared block's button covers the strip of its name (36px) and its two elements together (100px each)
    assert.equal(buttons[3].style.top, '136px');
    assert.equal(buttons[3].style.height, '236px');
    assert.equal(buttons[5].style.top, '472px', 'the end goes after the last block');

    tell({ type: 'init', names: ['<img src=x onerror=alert(1)>'], say: SAY });
    assert.equal(layer().querySelector('img'), null, 'a name is text, never markup');

    tell({ type: 'scale', s: 0.5 });
    assert.equal(layer().style.getPropertyValue('--pbx-i'), '2');
});

test('the frame believes only the editor: its window, this origin, the nonce', async (t) => {
    const { tell, layer } = await bridge(t, [0]);
    const init = { type: 'init', names: ['Ảnh bìa'], say: SAY };
    tell(init, { key: 'c'.repeat(32) });
    tell(init, { origin: 'https://evil.test' });
    tell(init, { source: {} });
    assert.equal(layer().children.length, 0);
    tell({ ...init, names: new Array(101).fill('x') });
    assert.equal(layer().children.length, 0, 'more blocks than a page holds');
    tell(init);
    assert.equal(layer().children.length, 3);
});

test('a block’s button chooses it, saying whether the keyboard pressed it; an insert button names its place', async (t) => {
    const { w, sent, tell, layer } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    const sentOf = (type) => sent.filter((s) => s.m.type === type).map((s) => s.m);
    const pick1 = layer().querySelector('.pbx-pick[data-i="1"]');
    pick1.dispatchEvent(new w.MouseEvent('click', { bubbles: true, detail: 1 }));
    pick1.click(); // Enter or Space: a click without a pointer
    assert.deepEqual(sentOf('select').map(({ i, kb }) => [i, kb]), [[1, false], [1, true]]);
    layer().querySelector('.pbx-ins[data-i="1"]').click();
    layer().querySelector('.pbx-end').click();
    assert.deepEqual(sentOf('insert').map((m) => m.at), [1, 2]);
    assert.ok(sent.every((s) => s.to === ORIGIN && s.m.nonce === 'b'.repeat(32)));

    tell({ type: 'select', i: 1 });
    assert.equal(layer().querySelector('.pbx-pick[data-i="1"]').getAttribute('aria-pressed'), 'true');
    // where the chosen block is seen goes back (its toolbar sits at its top right), once per change
    assert.deepEqual(sentOf('rects').at(-1).rects, [[0, 136, 1000, 136]], 'its name included');
    const many = sentOf('rects').length;
    tell({ type: 'select', i: 1 });
    assert.equal(sentOf('rects').length, many + 1, 'the editor asked: it is answered, the same box too');
    w.dispatchEvent(new w.Event('scroll'));
    await new Promise((done) => w.requestAnimationFrame(() => done()));
    assert.equal(sentOf('rects').length, many + 1, 'a scroll that moved nothing says nothing');
    tell({ type: 'select', i: null });
    assert.equal(layer().querySelectorAll('[aria-pressed="true"]').length, 0);
    assert.deepEqual(sentOf('rects').at(-1).rects, [], 'nothing chosen: no box');

    tell({ type: 'focus', i: 1 });
    assert.equal(w.document.activeElement, pick1);
    tell({ type: 'focus', i: 2, ins: true });
    assert.equal(w.document.activeElement, layer().querySelector('.pbx-end'));
});

test('a shared block that shows nothing here still has a button; the page never follows a link or sends a form', async (t) => {
    const { w, doc, tell, layer } = await bridge(t, [0, 1], { empty: [1] });
    tell({ type: 'init', names: ['A', 'Khối đã xóa'], say: SAY });
    const gone = layer().querySelector('.pbx-pick[data-i="1"]');
    assert.equal(gone.hidden, false);
    assert.ok(gone.classList.contains('pbx-pick--empty'));

    const click = new w.MouseEvent('click', { bubbles: true, cancelable: true });
    doc.querySelector('a[href]').dispatchEvent(click);
    assert.equal(click.defaultPrevented, true);
    const send = new w.Event('submit', { bubbles: true, cancelable: true });
    doc.querySelector('form').dispatchEvent(send);
    assert.equal(send.defaultPrevented, true);
});

// «Mẫu trang dựng sẵn» (builder/templates): the dialog's search ranks as PageTemplateLibrary::search does,
// over the real library; a card inserts through the editor and closes, a refusal stays open with its reason.

const LIB = JSON.parse(readFileSync(new URL('../../database/page-templates/templates.json', import.meta.url), 'utf8')).items;
const libRows = () => {
    const groups = [];
    const rows = {};
    LIB.forEach((t) => {
        if (!groups.includes(t.group)) {
            groups.push(t.group);
        }
        rows[t.key] = [fold(t.label), fold(`${t.label} ${t.desc} ${t.group}`), groups.indexOf(t.group)];
    });
    return rows;
};
const keyOf = (label) => LIB.find((t) => t.label === label).key;
const first = (v) => Object.keys(v.order).find((k) => v.order[k] === 0);

test('ranks the template whose name holds the whole search first, without marks', () => {
    const rows = libRows();
    assert.equal(first(rankTemplates(rows, 'nha hang')), keyOf('Nhà hàng / quán cà phê'));
    assert.equal(first(rankTemplates(rows, 'Nhà hàng')), keyOf('Nhà hàng / quán cà phê'));
    assert.equal(first(rankTemplates(rows, 'nha khoa')), keyOf('Nha khoa'));
    const nhaHang = rankTemplates(rows, 'nha hang');
    assert.equal(nhaHang.gorder[rows[keyOf('Nhà hàng / quán cà phê')][2]], 0, 'its group comes first');
    assert.equal(rankTemplates(rows, '').n, LIB.length, 'an empty search lists every template');
    assert.equal(rankTemplates(rows, 'khong co nganh nay xyz').n, 0);
});

test('ranks by the whole search in the name, then words starting a word, then words inside, then the order', () => {
    const rows = {
        e: ['nhahang', 'nhahang', 2], // both words inside, «hang» starts no word: 2 × 10
        a: ['bao hanh nha', 'bao hanh nha', 0], // «hang» nowhere: not a match
        b: ['hang nha', 'hang nha', 0], // every word starts a word: 50 + 2 × 10
        c: ['nha hang', 'nha hang', 1], // the whole search: 100 + 50 + 2 × 10
        d: ['khac', 'khac nha hang', 2], // only in the description: 0
        f: ['nhahang moi', 'nhahang moi', 2], // the same as e, later in the library: after it
    };
    const v = rankTemplates(rows, 'nha hang');
    assert.deepEqual(Object.keys(v.order).sort((x, y) => v.order[x] - v.order[y]), ['c', 'b', 'e', 'f', 'd']);
    assert.deepEqual(Object.keys(v.gorder).sort((x, y) => v.gorder[x] - v.gorder[y]), ['1', '0', '2']);
});

test('closes the dialog when the editor inserted the template, keeps it open with the reason when not', async () => {
    const cfg = { rows: libRows(), say: { none: 'none :q', hits: ':n', going: 'going', call_lost: 'LOST', call_error: 'ERROR', err_403: 'E403', err_404: 'E404', err_419: 'E419' } };
    const part = tplPick(cfg);
    part.$watch = () => {};
    part.$wire = { applyPageTemplate: async () => ({ at: 3 }) };
    part.open();
    await part.apply(keyOf('Nha khoa'));
    assert.equal(part.tp, false);

    part.$wire = { applyPageTemplate: async () => ({ error: 'Ảnh trong Thùng rác' }) };
    part.open();
    await part.apply(keyOf('Nha khoa'));
    assert.equal(part.tp, true);
    assert.equal(part.error, 'Ảnh trong Thùng rác');
    assert.equal(part.live(), 'Ảnh trong Thùng rác');

    // a call that did not come back says why in the builder's own words, never the box's title again
    for (const [err, said] of [[new Error('offline'), 'LOST'], [{ status: 0 }, 'LOST'], [{ status: 500 }, 'ERROR'], [{ status: 403 }, 'E403'], [{ status: 404 }, 'E404'], [{ status: 419 }, 'E419'], [undefined, 'LOST']]) {
        part.$wire = { applyPageTemplate: async () => { throw err; } };
        await part.apply(keyOf('Nha khoa'));
        assert.equal(part.error, said);
        assert.equal(part.live(), said);
        assert.equal(part.busy, null);
        assert.equal(part.tp, true);
    }
    // answered with nothing it can read
    part.$wire = { applyPageTemplate: async () => null };
    await part.apply(keyOf('Nha khoa'));
    assert.equal(part.error, 'ERROR');
});

test('a template refused because the website stopped being open says nothing in the dialog: the frame’s box does', async (t) => {
    globalThis.window = { bsClosedRefusal: '<h1>closed</h1>' };
    t.after(() => delete globalThis.window);
    const part = tplPick({ rows: libRows(), say: { none: 'none :q', hits: ':n', going: 'going', call_lost: 'LOST', call_error: 'ERROR', err_403: 'E403' } });
    part.$watch = () => {};
    part.open();
    for (const [body, said] of [['<h1>closed</h1>', ''], ['<h1>no right</h1>', 'E403']]) {
        part.$wire = { applyPageTemplate: async () => { throw { status: 403, body }; } };
        await part.apply(keyOf('Nha khoa'));
        assert.equal(part.error, said);
        assert.equal(part.busy, null);
        assert.equal(part.tp, true);
    }
});

test('a block or a paste refused because the website stopped being open is not blamed on the connection', async (t) => {
    globalThis.window = { bsClosedRefusal: '<h1>closed</h1>' };
    t.after(() => delete globalThis.window);
    t.mock.timers.enable({ apis: ['setTimeout'] });
    for (const [body, said] of [['<h1>closed</h1>', ''], ['<h1>no right</h1>', 'failed']]) {
        const refuse = async () => { throw { status: 403, body }; };
        const part = insPick({ say: { full: 'full', failed: 'failed', going: 'going' } });
        part.$wire = { addBlock: refuse, insertBlockPreset: refuse };
        part.open({ at: 1 });
        await part.empty('hero');
        assert.equal(part.error, said);
        await part.preset('preset:hero-sales');
        assert.equal(part.error, said);
        assert.equal(part.ip, true);
        assert.equal(part.busy, null);

        const code = codePart({ checkPageCode: refuse });
        code.paste = 'a';
        code.typedPaste();
        t.mock.timers.tick(CODE_WAIT);
        await new Promise((go) => setImmediate(go));
        assert.equal(code.checking, false);
        assert.equal(code.report === null, said === '');
        assert.equal(code.canApply(), false);
    }
});

test('names the words for a call that did not come back by its status', () => {
    assert.deepEqual([null, undefined, 'x', {}, { status: 0 }, { status: '500' }, { status: 403 }, { status: 404 }, { status: 419 }, { status: 422 }, { status: 500 }].map(lostKey),
        ['call_lost', 'call_lost', 'call_lost', 'call_lost', 'call_lost', 'call_lost', 'err_403', 'err_404', 'err_419', 'call_error', 'call_error']);
});

test('fills a sentence in one pass, a name holding a placeholder staying as written', () => {
    assert.equal(fill('Áp mẫu “:name” cho trang :page?', { name: 'Spa :n', page: 'Giới thiệu' }), 'Áp mẫu “Spa :n” cho trang Giới thiệu?');
    assert.equal(fill('Trang đang có :n khối, mẫu có :m khối; :n khối cũ', { n: 4, m: 9 }), 'Trang đang có 4 khối, mẫu có 9 khối; 4 khối cũ');
    assert.equal(fill(':max khối', { n: 1 }), ':max khối');
    assert.deepEqual(askFor('template:spa', { n: 2, m: 7, name: 'Spa', page: 'Trang chủ', v: 4 }, { ask_title: ':name → :page', ask_text: ':n / :m', ask_text_some: ':n / các', ask_replace: 'Thay :n' }),
        { key: 'template:spa', v: 4, n: 2, title: 'Spa → Trang chủ', text: '2 / 7', ok: 'Thay 2', danger: true });
});

test('says «các khối» when the template\'s count is not known, never «0 khối»', () => {
    const say = { ask_title: ':name', ask_text: 'đặt :m khối của mẫu', ask_text_some: 'đặt các khối của mẫu', ask_replace: 'Thay :n' };
    for (const m of [0, undefined, null, -1, 1.5, '3']) {
        const q = askFor('k', { n: 2, m, name: 'x', page: 'y', v: 1 }, say);
        assert.equal(q.text, 'đặt các khối của mẫu', `m = ${m}`);
    }
    assert.equal(askFor('k', { n: 2, m: 3, name: 'x', page: 'y' }, say).text, 'đặt 3 khối của mẫu');
    assert.equal(askFor('k', { n: 2, m: 3, name: 'x', page: 'y' }, say).v, null, 'no version given: none kept');

    // a page that could not be brought back: the sentence without «Hoàn tác», the editor's reason
    const words = { ...say, ask_text_big: 'không hoàn tác được :m' };
    const stays = askFor('k', { n: 2, m: 3, name: 'x', page: 'y', v: 1, why: 'lớn quá', both: true }, words);
    assert.deepEqual([stays.why, stays.both, stays.text], ['lớn quá', true, 'không hoàn tác được 3']);
    assert.equal(askFor('k', { n: 2, m: 3, name: 'x', page: 'y', v: 1, why: 'lớn quá' }, words).both, false);
    assert.equal('why' in askFor('k', { n: 2, m: 3, name: 'x', page: 'y', v: 1 }, say), false);
});

test('sends no answer the question has turned off: never «Thay toàn bộ», «Thêm vào cuối trang» only when it can go', () => {
    const part = tplPick({ rows: libRows(), say: {} });
    const sent = [];
    part.apply = (key, mode, v) => sent.push([key, mode, v]);
    part.ask = { key: 'k', v: 1, why: 'lớn quá', both: true };
    part.choose('replace');
    part.choose('append');
    assert.deepEqual(sent, []);
    part.ask = { key: 'k', v: 1, why: 'có khối lạ', both: false };
    part.choose('replace');
    part.choose('append');
    assert.deepEqual(sent, [['k', 'append', 1]]);
});

// A page that has blocks: the editor answers with the question; it takes the dialog's place, once the
// dialog is closed; «Huỷ» sends nothing, each answer sends the template again with its mode.
test('asks on a page that has blocks: Huỷ sends nothing, each answer sends its mode, a refusal stays in the question', async (t) => {
    const heard = [];
    globalThis.window = new EventTarget();
    window.addEventListener('bs-ins-done', (e) => heard.push(e.detail.at));
    t.after(() => delete globalThis.window);
    const cfg = { rows: libRows(), say: { none: 'none :q', hits: ':n', going: 'going', call_lost: 'LOST', ask_title: 'Áp “:name” cho trang :page?', ask_text: 'Có :n khối, mẫu :m khối', ask_text_some: 'Có :n khối, các khối', ask_replace: 'Thay toàn bộ :n khối', ask_stale: 'Trang vừa thay đổi, nay có :n khối.' } };
    const part = tplPick(cfg);
    part.$watch = () => {};
    const order = [];
    part.$nextTick = async () => order.push(['tick', part.tp, part.ask]);
    const calls = [];
    let answer = { ask: { n: 3, m: 9, name: 'Nha khoa', page: 'Dịch vụ', v: 7 } };
    part.$wire = { applyPageTemplate: async (k, mode, v) => (calls.push([k, mode, v]), answer) };
    const key = keyOf('Nha khoa');

    part.open();
    await part.apply(key);
    assert.deepEqual(calls, [[key, null, null]]);
    assert.equal(part.tp, false);
    assert.deepEqual(order, [['tick', false, null]], 'the dialog closes first, the question comes after');
    assert.deepEqual(part.ask, { key, v: 7, n: 3, title: 'Áp “Nha khoa” cho trang Dịch vụ?', text: 'Có 3 khối, mẫu 9 khối', ok: 'Thay toàn bộ 3 khối', danger: true, stale: '' });

    part.cancelAsk();
    assert.equal(part.ask, null);
    assert.equal(calls.length, 1, '«Huỷ» sends nothing');
    assert.equal(await part.choose('replace'), undefined, 'no question, no answer');
    assert.equal(calls.length, 1);

    part.open();
    await part.apply(key);
    answer = { at: 0 };
    await part.choose('replace');
    assert.deepEqual(calls.at(-1), [key, 'replace', 7], 'the answer names the version it was asked on');
    assert.equal(part.ask, null);
    assert.equal(part.tp, false);
    assert.deepEqual(heard, [null], 'the builder hears that every block was replaced');

    answer = { ask: { n: 1, m: 2, name: 'x', page: 'y', v: 2 } };
    part.open();
    await part.apply(key);
    answer = { error: 'Trang chứa tối đa 256 KB' };
    await part.choose('append');
    assert.deepEqual(calls.at(-1), [key, 'append', 2]);
    assert.notEqual(part.ask, null, 'a refusal stays in the question');
    assert.equal(part.error, 'Trang chứa tối đa 256 KB');
    assert.deepEqual(heard, [null], 'nothing heard for a refusal');

    // an answer while the first is on its way: one call; «Huỷ» waits for it
    let release;
    part.$wire.applyPageTemplate = (k, mode, v) => (calls.push([k, mode, v]), new Promise((go) => { release = go; }));
    const n = calls.length;
    const first = part.choose('append');
    part.choose('replace');
    part.cancelAsk();
    assert.equal(calls.length, n + 1);
    assert.notEqual(part.ask, null);
    release({ at: 1 });
    await first;
    assert.equal(part.ask, null);
    assert.equal(part.busy, null);
    assert.deepEqual(heard, [null, null], 'after blocks added at the end no block is chosen either');

    // the page changed since the question: the editor asks again; the question shows the blocks it has
    // now, says the page changed, and the next answer names the new version
    const sent = [];
    part.$wire.applyPageTemplate = async (k, mode, v) => (sent.push([k, mode, v]), { ask: { n: 6, m: 9, name: 'Nha khoa', page: 'Dịch vụ', v: 9 } });
    part.ask = askFor(key, { n: 3, m: 9, name: 'Nha khoa', page: 'Dịch vụ', v: 7 }, cfg.say);
    await part.choose('replace');
    assert.deepEqual(sent, [[key, 'replace', 7]]);
    assert.deepEqual(part.ask, { key, v: 9, n: 6, title: 'Áp “Nha khoa” cho trang Dịch vụ?', text: 'Có 6 khối, mẫu 9 khối', ok: 'Thay toàn bộ 6 khối', danger: true, stale: 'Trang vừa thay đổi, nay có 6 khối.' });
    assert.equal(part.error, part.ask.stale, 'said on its own, not as a failure');
    assert.equal(part.busy, null);
    part.$wire.applyPageTemplate = async (k, mode, v) => (sent.push([k, mode, v]), { at: 0 });
    await part.choose('replace');
    assert.deepEqual(sent.at(-1), [key, 'replace', 9]);
    assert.equal(part.ask, null);
});

// «Chọn khối để chèn» (builder/insert): everything goes in at the place it was opened for; the builder
// hears where it went; a refusal keeps the dialog open with the reason.
test('the insert dialog puts a block at its place and tells the builder; a refusal stays open with the reason', async (t) => {
    const heard = [];
    globalThis.window = new EventTarget();
    for (const type of ['bs-ins-done', 'bs-ref-pick']) {
        window.addEventListener(type, (e) => heard.push([type, e.detail.at]));
    }
    t.after(() => delete globalThis.window);
    const calls = [];
    const part = insPick({ say: { full: 'full', failed: 'failed', going: 'going' } });
    part.$nextTick = (f) => f();
    part.$wire = {
        addBlock: async (type, at) => (calls.push(['addBlock', type, at]), at),
        insertBlockPreset: async (key, at) => (calls.push(['preset', key, at]), { at }),
    };

    part.open({ at: 2 });
    assert.equal(part.ip, true);
    await part.empty('hero');
    assert.equal(part.ip, false);
    part.open({ at: 0 });
    await part.preset('preset:hero-sales');
    assert.deepEqual(calls, [['addBlock', 'hero', 2], ['preset', 'preset:hero-sales', 0]]);
    assert.deepEqual(heard, [['bs-ins-done', 2], ['bs-ins-done', 0]]);

    part.open({ at: 'x' });
    assert.equal(part.at, null, 'a place that is not a whole number: the end');
    part.open({ at: 1 });
    part.shared();
    assert.equal(part.ip, false);
    assert.deepEqual(heard.at(-1), ['bs-ref-pick', 1], 'the shared block picker gets the same place');

    part.$wire = { addBlock: async () => null, insertBlockPreset: async () => ({ error: 'Ảnh trong Thùng rác' }) };
    part.open({ at: 1 });
    await part.empty('hero');
    assert.equal(part.ip, true);
    assert.equal(part.error, 'full', 'the editor refuses an empty block only for a full page');
    await part.preset('preset:hero-sales');
    assert.equal(part.error, 'Ảnh trong Thùng rác');
    part.$wire = { addBlock: async () => { throw new Error('offline'); } };
    await part.empty('hero');
    assert.equal(part.error, 'failed');
    assert.equal(part.busy, null);
    assert.equal(heard.length, 3, 'nothing heard for a refusal');
});

test('each «Chèn khối vào đây» is read with the block it goes before; a name is kept as typed', async (t) => {
    const { tell, layer } = await bridge(t, [0, 1, 2]);
    tell({ type: 'init', names: ['Ảnh bìa', 'Giá $& $1', null], say: { ...SAY, insAt: 'Chèn khối vào đây, trước khối :name' } });
    const label = (sel) => layer().querySelector(sel).getAttribute('aria-label');
    assert.equal(label('.pbx-ins[data-i="0"]'), 'Chèn khối vào đây, trước khối Ảnh bìa');
    assert.equal(label('.pbx-ins[data-i="1"]'), 'Chèn khối vào đây, trước khối Giá $& $1');
    assert.equal(label('.pbx-pick[data-i="1"]'), 'Chọn khối Giá $& $1');
    assert.equal(label('.pbx-ins[data-i="2"]'), 'Chèn khối vào đây', 'written text has no name to read');
    assert.equal(label('.pbx-end'), null);
});

test('a click on the page counts only from a page drawn from the blocks as they are now', () => {
    const frames = { a: { rev: 1, print: 'vi\nT\n[A,B]' }, b: { rev: 0, print: null } };
    assert.equal(current(frames.a, 1), true);
    assert.equal(current(frames.b, 1), false);
    assert.equal(current(null, 0), false);

    // a move is sent (rev 2) and lands (rev 3): the old page waits for the new one
    assert.equal(current(frames.a, 3), false);
    frames.b = { rev: 3, print: 'vi\nT\n[B,A]' };
    // the new page fails to load: an update that keeps the blocks [B,A] does not make the old page current
    stamp(frames, ['a', null], 'vi\nT\n[B,A]', 5);
    assert.equal(current(frames.a, 5), false, 'the old page still shows [A,B]');

    // an update that changed nothing: the page on screen and the one on its way are current again
    stamp(frames, ['a', 'b'], 'vi\nT\n[B,A]', 6);
    assert.equal(current(frames.b, 6), true);
    assert.equal(current(frames.a, 6), false);
    stamp(frames, ['a', 'b'], 'vi\nT\n[A,B]', 7);
    assert.equal(current(frames.a, 7), true);
    // a frame never drawn is never current
    const blank = { rev: 0, print: null };
    stamp({ blank }, ['blank'], null, 8);
    assert.equal(current(blank, 8), false);
});

test('the insert pill says «Chèn khối», its tip where; the box sent is the chosen block in view, none out of it', async (t) => {
    const { w, sent, tell, layer } = await bridge(t, [0, 1, 2]);
    tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    const ins = layer().querySelector('.pbx-ins[data-i="1"]');
    assert.equal(ins.textContent, 'Chèn khối');
    assert.equal(ins.title, 'Chèn khối vào đây');
    assert.equal(layer().querySelector('.pbx-end').textContent, 'Thêm khối vào cuối trang');

    const boxes = () => sent.filter((s) => s.m.type === 'rects').map((s) => s.m.rects);
    tell({ type: 'select', i: 1 });
    // scrolled 150px down: the top of block 1 (136–272, its name included) is above the page's view
    Object.defineProperty(w, 'scrollY', { value: 150, configurable: true });
    w.dispatchEvent(new w.Event('scroll'));
    await new Promise((done) => w.requestAnimationFrame(() => done()));
    assert.deepEqual(boxes().at(-1), [[0, 0, 1000, 122]]);
    // scrolled past it: no box, the toolbar goes with the block
    Object.defineProperty(w, 'scrollY', { value: 400, configurable: true });
    w.dispatchEvent(new w.Event('scroll'));
    await new Promise((done) => w.requestAnimationFrame(() => done()));
    assert.deepEqual(boxes().at(-1), []);
});

// The builder itself (its Alpine part, without Alpine): what a click on the page does while the editor's
// updates come and go. `changed` stands in for the landed update as the real one ends (count + keepRev),
// the rest is the builder's own code.
test('the builder acts on a click on the page only while that page shows the blocks as they are', (t) => {
    globalThis.window = { location: { origin: ORIGIN } };
    globalThis.requestAnimationFrame = (f) => f();
    t.after(() => {
        delete globalThis.window;
        delete globalThis.requestAnimationFrame;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: [{ type: 'cta' }, { type: 'hero' }] };
    const did = [];
    b.choose = (i) => did.push(['select', i]);
    b.insertAt = (at) => did.push(['insert', at]);
    let landed = 0;
    b.changed = function () {
        landed++;
        this.rev++;
        this.keepRev();
    };
    const win = {};
    const nonce = 'n'.repeat(32);
    b.count = 2;
    b.open = true;
    b.shown = 'a';
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const click = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce } });
    const update = (id = 'ed') => {
        const cb = {};
        b.committing({ component: { id }, succeed: (f) => (cb.succeed = f), respond: (f) => (cb.respond = f) });

        return cb;
    };

    click({ type: 'select', i: 1 });
    assert.deepEqual(did, [['select', 1]], 'the page is current');

    // an update on its way: the page waits
    let u = update();
    click({ type: 'select', i: 0 });
    click({ type: 'insert', at: 2 });
    assert.equal(did.length, 1, 'nothing taken while an update is on its way');
    // another component's update is none of the page's business
    const rev = b.rev;
    assert.deepEqual(update('other'), {});
    assert.equal(b.rev, rev);

    // lost to the network: no success, only the end; the blocks are as they were, the page is current again
    // and the last press is acted on, once
    u.respond();
    assert.deepEqual(did, [['select', 1], ['insert', 2]]);
    b.keepRev();
    assert.equal(did.length, 2);

    // not when the member went on elsewhere meanwhile
    u = update();
    click({ type: 'select', i: 0 });
    b.sel = 1;
    u.respond();
    b.sel = null;
    b.keepRev();
    assert.equal(did.length, 2, 'another block was chosen since');
    // nor while a step of the editor is under way (a copy waits for this update, then moves the blocks), nor
    // once the focus went on inside the page, nor after the builder was closed
    for (const [on, off] of [
        [() => (b.busy = true), () => (b.busy = false)],
        [() => click({ type: 'key', key: 'Tab' }), () => {}],
        [() => (b.open = false), () => (b.open = true)],
    ]) {
        u = update();
        click({ type: 'insert', at: 2 });
        on();
        u.respond();
        off();
        b.keepRev();
        assert.equal(did.length, 2);
    }

    // the update is back, the page is looked at in the next frame: a press between the two counts as well
    const frames = [];
    globalThis.requestAnimationFrame = (f) => frames.push(f);
    u = update();
    click({ type: 'insert', at: 0 });
    u.respond();
    click({ type: 'insert', at: 1 });
    assert.equal(did.length, 2);
    frames.splice(0).forEach((f) => f());
    assert.deepEqual(did.splice(2), [['insert', 1]], 'the newest one, once');
    globalThis.requestAnimationFrame = (f) => f();

    // an update that moves the blocks lands: the page on screen shows the old order, nothing is taken
    u = update();
    click({ type: 'select', i: 0 });
    b.$wire.blocks = [{ type: 'hero' }, { type: 'cta' }];
    u.succeed();
    u.respond();
    assert.equal(landed, 1);
    click({ type: 'select', i: 0 });
    assert.equal(did.length, 2);

    // the new page is in: drawn from the blocks as they are, at the current count
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    click({ type: 'select', i: 0 });
    assert.deepEqual(did.at(-1), ['select', 0]);

    // an update that changed nothing lands: the page stays current
    u = update();
    u.succeed();
    u.respond();
    click({ type: 'select', i: 1 });
    assert.deepEqual(did.at(-1), ['select', 1]);
});

// a builder whose page `a` is on screen, drawn from blocks named by their ids; `land` is an update that ends with
// the blocks in another order, after which that page waits for the next one
function pressed(t, ids = ['aaaaaa', 'bbbbbb', 'cccccc']) {
    // (a block by its id alone, or as { id, props })
    const blocks = (list) => list.map((id) => ({ type: 'cta', ...(id === null ? {} : typeof id === 'string' ? { id } : id) }));
    const { window: w } = new JSDOM('<iframe></iframe><iframe></iframe>', { url: `${ORIGIN}/admin` });
    w.matchMedia = () => ({ matches: false });
    globalThis.window = w;
    globalThis.document = w.document;
    globalThis.requestAnimationFrame = (f) => f();
    t.after(() => {
        ['window', 'document', 'requestAnimationFrame'].forEach((n) => delete globalThis[n]);
        w.close();
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    [b.$root, b.$refs] = [w.document.body, { frame_a: w.document.querySelectorAll('iframe')[0], frame_b: w.document.querySelectorAll('iframe')[1] }];
    b.$refs.frame_a.focus();
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: blocks(ids) };
    b.$nextTick = (f) => f();
    b.liveCount = () => b.$wire.blocks.length;
    b.readNames = () => {};
    // (a next page is asked for, and stays on its way until `next`)
    b.load = () => {};
    b.track = () => {};
    b.forms = { redrawn() {} };
    const did = [];
    b.choose = function (i, kb) {
        this.later = null;
        did.push(['select', i, !!kb]);
        this.sel = i;
    };
    b.insertAt = (at) => did.push(['insert', at]);
    const told = [];
    const page = (rev, list) => ({ win: { postMessage: ({ nonce, ...m }) => told.push(m) }, nonce: 'n'.repeat(32), rev, print: b.printNow(), typed: null, ids: idsOf(blocks(list)), at: null });
    b.count = ids.length;
    b.open = true;
    b.view = 'frame';
    b.shown = 'a';
    b.frames.a = page(b.rev, ids);
    const from = (data, slot = b.shown) => b.message({ origin: ORIGIN, source: b.frames[slot].win, data: { ...data, nonce: b.frames[slot].nonce } });
    // the next page, drawn from the blocks as they are when it is asked for, is ready
    const ask = () => {
        b.loading = b.shown === 'a' ? 'b' : 'a';
        b.frames[b.loading] = { ...page(b.rev, b.$wire.blocks), nonce: b.loading.repeat(32), at: b.scroll };

        return () => from({ type: 'ready', n: b.$wire.blocks.length, height: 900 }, b.loading);
    };
    const send = () => {
        const cb = {};
        b.committing({ component: { id: 'ed' }, succeed: (f) => (cb.succeed = f), respond: (f) => (cb.respond = f) });

        return (list) => {
            b.$wire.blocks = blocks(list);
            cb.succeed();
            cb.respond();
        };
    };

    return { b, did, told, page, from, ask, send, land: (list) => send()(list) };
}

test('a press on a page that waits for its next version counts for the very block it was made on', (t) => {
    const { b, did, from, land } = pressed(t);
    land(['cccccc', 'aaaaaa', 'bbbbbb', 'dddddd']);
    assert.equal(current(b.frames.a, b.rev), false, 'the page shows the blocks as they were');
    from({ type: 'select', i: 1 });
    from({ type: 'insert', at: 0 });
    from({ type: 'insert', at: 3 });
    assert.deepEqual(did.splice(0), [['select', 2, false], ['insert', 1], ['insert', 4]], 'by its id; the end of the page stays the end');
    assert.equal(b.later, null, 'each once');

    // a block that is gone takes nothing, nor does a neighbour in its place
    land(['bbbbbb']);
    from({ type: 'select', i: 0 });
    from({ type: 'insert', at: 2 });
    assert.deepEqual(did, []);
});

test('a press on a page that waits for its next version does nothing where the block cannot be told for sure', (t) => {
    const { did, from, land } = pressed(t, [null, 'bbbbbb', 'cccccc', 'cccccc']);
    land(['bbbbbb', null, 'cccccc', 'cccccc']);
    [0, 2, 3].forEach((i) => from({ type: 'select', i }));
    assert.deepEqual(did, [], 'without an id, or with one that two blocks have');
    from({ type: 'select', i: 1 });
    assert.deepEqual(did, [['select', 0, false]]);
});

test('a press made while a step is under way waits for it, and is not undone by the choice the step makes', (t) => {
    const { b, did, from, send } = pressed(t);
    let land = send();
    b.busy = true;
    from({ type: 'select', i: 1 });
    land(['bbbbbb', 'aaaaaa', 'cccccc']);
    assert.deepEqual(did, [], 'the step has a choice of its own to make first');
    b.sel = 2;
    b.busy = false;
    b.pressLater();
    assert.deepEqual(did, [['select', 0, false]]);

    // the step chose that same block: it stays chosen
    b.sel = null;
    land = send();
    b.busy = true;
    from({ type: 'select', i: 1 });
    land(['bbbbbb', 'aaaaaa', 'cccccc']);
    b.sel = 0;
    b.busy = false;
    b.pressLater();
    assert.deepEqual([did.length, b.sel, b.later], [1, 0, null]);
});

test('a page that waits for its next version is told of a block where it shows it, of none when it does not', (t) => {
    const { b, told, land } = pressed(t);
    b.tell('select', { i: 1 });
    land(['cccccc', 'dddddd', 'aaaaaa']);
    b.tell('select', { i: 0 });
    b.tell('select', { i: 1 });
    b.tell('look', { i: 1, set: null });
    b.tell('select', { i: null });
    assert.deepEqual(told, [{ i: 1, type: 'select' }, { i: 2, type: 'select' }, { i: null, type: 'select' }, { i: -1, set: null, type: 'look' }, { i: null, type: 'select' }]);
});

test('a page is not taken as current again while an update is still on its way', (t) => {
    const { b, send } = pressed(t);
    const land = send();
    b.rev++;
    b.keepRev();
    assert.equal(current(b.frames.a, b.rev), false, 'the blocks may still move');
    land(['aaaaaa', 'bbbbbb', 'cccccc']);
    assert.equal(current(b.frames.a, b.rev), true);
});

test('the page scrolled while its next version was on its way: that one opens where it was scrolled to', (t) => {
    const { b, told, page, from } = pressed(t);
    const next = (at) => {
        const [now, slot] = b.shown === 'a' ? ['a', 'b'] : ['b', 'a'];
        b.frames[slot] = { ...page(b.rev, ['aaaaaa', 'bbbbbb', 'cccccc']), nonce: slot.repeat(32), at: b.scroll };
        b.loading = slot;
        if (at) {
            from({ type: 'scroll', ...at }, now);
        }
        told.length = 0;
        from({ type: 'ready', n: 3, height: 900 }, slot);
        assert.equal(b.shown, slot);

        return told.filter((m) => m.type === 'scroll');
    };
    assert.deepEqual(next({ i: 2, off: 40 }), [{ i: 2, off: 40, type: 'scroll' }]);
    assert.deepEqual(next(null), [], 'not scrolled since: it opened there by itself');
});

test('a page that is ready while a press on the one shown is under way takes its place after it', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, page, from } = pressed(t);
    b.frames.b = { ...page(b.rev, ['aaaaaa', 'bbbbbb', 'cccccc']), nonce: 'b'.repeat(32) };
    b.loading = 'b';
    from({ type: 'down' });
    from({ type: 'ready', n: 3, height: 900 }, 'b');
    assert.equal(b.shown, 'a', 'the pointer is still down there');
    from({ type: 'select', i: 1 });
    assert.equal(b.sel, 1);
    t.mock.timers.tick(1500);
    assert.deepEqual([b.shown, b.sel], ['b', 1]);
});

test('the page says a press has begun, goes where the editor says, and drops a place that is none', async (t) => {
    const { w, sent, tell, layer } = await bridge(t, [0, 1, 2]);
    tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    layer().querySelector('.pbx-pick').dispatchEvent(new w.MouseEvent('pointerdown', { bubbles: true }));
    assert.equal(sent.filter((s) => s.m.type === 'down').length, 1);
    const went = [];
    w.scrollTo = (o) => went.push(o.top);
    const top = Math.round(w.document.querySelector('[data-pb-i="2"]').getBoundingClientRect().top);
    tell({ type: 'scroll', i: 2, off: 40 });
    [{ i: 2, off: -1 }, { i: 9, off: 0 }, { i: 1.5, off: 0 }, { i: 1 }].forEach((m) => tell({ type: 'scroll', ...m }));
    assert.deepEqual(went, [top + 40]);
});

test('the page scrolled to its own header, above the first block: the next version opens there', async (t) => {
    const { w, doc, sent, tell } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    let y = 0;
    Object.defineProperty(w, 'scrollY', { get: () => y, configurable: true });
    doc.querySelectorAll('[data-pb-i]').forEach((el, k) => {
        el.getBoundingClientRect = () => ({ top: 120 + k * 100 - y, left: 0, right: 1000, bottom: 220 + k * 100 - y, width: 1000, height: 100 });
    });
    const at = async (to) => {
        y = to;
        sent.length = 0;
        w.dispatchEvent(new w.Event('scroll'));
        await new Promise((r) => setTimeout(r, 40));
        const { i, off } = sent.map((s) => s.m).find((m) => m.type === 'scroll') ?? {};

        return [i, off];
    };
    assert.deepEqual(await at(11), [0, -109]);
    assert.deepEqual(await at(130), [0, 10]);
    assert.deepEqual(await at(225), [1, 5]);
    const went = [];
    w.scrollTo = (o) => went.push(o.top);
    tell({ type: 'scroll', i: 0, off: -109 });
    assert.deepEqual(went, [11]);
    const say = { type: 'scroll', nonce: 'a'.repeat(32), i: 0, off: -109 };
    assert.deepEqual(trusted(msg(say), ctx), say);
    assert.equal(trusted(msg({ ...say, i: 1 }), ctx), null, 'only the first block has something above it');
});

test('a press on the last block or at the end of a page that shows more blocks than there are now counts', (t) => {
    const { b, did, from, land } = pressed(t);
    land(['bbbbbb', 'cccccc']);
    assert.equal(b.count, 2, 'the count of the blocks as they are now');
    from({ type: 'select', i: 2 });
    from({ type: 'insert', at: 3 });
    assert.deepEqual(did.splice(0), [['select', 1, false], ['insert', 2]]);
    from({ type: 'select', i: 3 });
    from({ type: 'insert', at: 4 });
    assert.deepEqual(did, [], 'a place the page has not is none');
});

test('the newest press counts, also one on a block that is gone: the press before it is not made in its place', (t) => {
    const { b, did, from, send } = pressed(t);
    const land = send();
    from({ type: 'select', i: 0 });
    from({ type: 'select', i: 2 });
    land(['aaaaaa', 'bbbbbb']);
    assert.deepEqual([did, b.later], [[], null]);
});

test('a press that waits for an update goes on over the next page, to the very block it was made on', (t) => {
    for (const [press, want] of [[{ type: 'select', i: 1 }, ['select', 2, false]], [{ type: 'insert', at: 1 }, ['insert', 2]], [{ type: 'insert', at: 3 }, ['insert', 4]]]) {
        const { b, did, from, ask, send } = pressed(t);
        const ready = ask();
        const land = send();
        from(press);
        ready();
        assert.deepEqual([b.shown, did], ['b', []], 'the update may still move the blocks');
        assert.equal(document.activeElement, b.$refs.frame_b);
        land(['dddddd', 'aaaaaa', 'bbbbbb', 'cccccc']);
        assert.deepEqual(did, [want]);
    }
    // the member went on elsewhere since
    const { b, did, from, ask, send } = pressed(t);
    const ready = ask();
    const land = send();
    from({ type: 'select', i: 1 });
    ready();
    document.body.append(Object.assign(document.createElement('input'), { id: 'x' }));
    document.getElementById('x').focus();
    land(['aaaaaa', 'bbbbbb', 'cccccc']);
    assert.deepEqual([did, b.later], [[], null]);
});

test('words pressed on a page out of date: the next page makes the press on the same item, on none when that is not sure', (t) => {
    const item = (title, more = {}) => ({ title, ...more });
    const go = (was, now, path, text = 'B') => {
        const { b, told, from, ask, land } = pressed(t, [{ id: 'aaaaaa', props: { heading: 'H', items: was } }]);
        b.sel = 0;
        b.typeTell = () => {};
        land([{ id: 'aaaaaa', props: { heading: 'New', items: now } }]);
        from({ type: 'text', i: 0, ask: 1, text, path, of: 1, card: false, y: 0 });
        ask()();
        assert.equal(b.later, null);

        return told.filter((m) => m.type === 'again').map((m) => m.path);
    };
    const [A, B, C] = ['A', 'B', 'C'].map((x) => item(x));
    assert.deepEqual(go([A, B, C], [B, C], 'items.1.title'), ['items.0.title'], 'an item before it is gone');
    assert.deepEqual(go([A, B, C], [A, C], 'items.1.title'), [], 'it is gone itself');
    assert.deepEqual(go([A, B, C], [item('A2'), B, C], 'items.1.title'), ['items.1.title']);
    assert.deepEqual(go([A, B, B], [B, B], 'items.1.title'), [], 'which of two that say the same is not known');
    assert.deepEqual(go([A, item('B', { text: 1 }), item('B', { text: 2 })], [item('B', { text: 1 }), item('B', { text: 2 })], 'items.1.title'), ['items.0.title'], 'told apart by the rest of them');
    assert.deepEqual(go([A, B, B], [A, B, B], 'items.1.title'), ['items.1.title'], 'the list is as it was');
    assert.deepEqual(go([A], [A], 'heading', 'H'), ['heading'], 'a field of the block itself is that field, whatever it says by now');
});

test('an item changed in the panel is still the item pressed on a page out of date; its words count only where they still stand', (t) => {
    const go = (was, now, path, text) => {
        const { b, told, from, ask, land } = pressed(t, [{ id: 'aaaaaa', props: { items: was } }]);
        b.sel = 0;
        b.typeTell = () => {};
        b.figCfg = { cta: { 'items.*.price': 'price' } };
        land([{ id: 'aaaaaa', props: { items: now } }]);
        from({ type: 'text', i: 0, ask: 1, text, path, of: 1, card: false, y: 0 });
        ask()();

        return told.filter((m) => m.type === 'again').map((m) => m.path);
    };
    const item = (title, text = title.toLowerCase(), more = {}) => ({ title, text, ...more });
    const [A, B, C] = ['A', 'B', 'C'].map((x) => item(x));
    const B2 = item('B2', 'b');
    assert.deepEqual(go([A, B, C], [A, B2, C], 'items.1.text', 'b'), ['items.1.text'], 'its title was changed, its text pressed');
    assert.deepEqual(go([A], [item('A2', 'a')], 'items.0.text', 'a'), ['items.0.text'], 'the only one of its list');
    assert.deepEqual(go([A, B, C], [A, B2, C], 'items.1.title', 'B'), [], 'the words pressed are not there any more');
    const two = item('B', 'one\r\n two ');
    assert.deepEqual(go([A, two], [item('A2'), two], 'items.1.text', 'two'), ['items.1.text'], 'a line of a field the page draws line by line');
    assert.deepEqual(go([A, two], [item('A2'), two], 'items.1.text', 'tw'), []);
    assert.deepEqual(go([A, B, C], [A, C, B2], 'items.1.text', 'b'), [], 'another one changed its place too');
    assert.deepEqual(go([A, B, C], [B2, C], 'items.1.text', 'b'), [], 'one of the list is gone as well');
    // typed over each other on the page, which was drawn before that; then the list got one more
    assert.deepEqual(go([item('P'), item('Q')], [{ ...item('P'), title: 'Q' }, item('P', 'q'), A], 'items.0.title', 'Q'), []);
    assert.deepEqual(go([item('P', ''), item('Q', '')], [item('Q', ''), item('P', ''), A], 'items.0.title', 'Q'), [], 'found again by what it said, but it is not what was pressed');
    // a price as the page writes it
    const cost = (title, price) => item(title, '', { price });
    assert.deepEqual(go([cost('A', 1200000), B], [cost('A2', 1200000), B], 'items.0.price', '1.200.000₫'), ['items.0.price']);
    assert.deepEqual(go([cost('A', 1200000), B], [cost('A', 1300000), B], 'items.0.price', '1.200.000₫'), []);
});

test('a slide shown on a page out of date is marked as the slide it is now, not as the one in its old place', (t) => {
    const slides = (...names) => [{ id: 'aaaaaa', props: { slides: names.map((heading) => ({ heading })) } }];
    const { b, from, land } = pressed(t, slides('A', 'B', 'C'));
    b.ids = ['aaaaaa'];
    b.sel = 0;
    land(slides('B', 'C'));
    from({ type: 'slide', i: 0, n: 1 });
    assert.deepEqual(b.slideAt, { aaaaaa: 0 });
    from({ type: 'slide', i: 0, n: 0 });
    assert.deepEqual(b.slideAt, { aaaaaa: 0 }, 'the one that is gone marks nothing');
});

test('a slide changed in the panel is still the slide shown on a page out of date', (t) => {
    const slides = (...names) => [{ id: 'aaaaaa', props: { slides: names.map((heading) => ({ heading })) } }];
    for (const [now, want] of [[['A', 'B2', 'C'], { aaaaaa: 1 }], [['A', 'C', 'B2'], {}], [['A', 'B2'], {}]]) {
        const { b, from, land } = pressed(t, slides('A', 'B', 'C'));
        b.ids = ['aaaaaa'];
        b.sel = 0;
        land(slides(...now));
        from({ type: 'slide', i: 0, n: 1 });
        assert.deepEqual(b.slideAt, want, now.join());
    }
});

test('a page that took the place of another one is just shown for a moment, the first one never', (t) => {
    const { b, ask } = pressed(t);
    const e = { type: 'pointerdown' };
    b.shown = null;
    b.loading = 'a';
    b.message({ origin: ORIGIN, source: b.frames.a.win, data: { type: 'ready', n: 3, height: 900, nonce: b.frames.a.nonce } });
    assert.equal(b.shown, 'a');
    assert.equal(b.justShown(e), false, 'nothing was on screen before it');
    ask()();
    assert.equal(b.justShown(e), true);
    b.shownAt -= SETTLE - 100;
    assert.equal(b.justShown(e), true);
    b.shownAt -= 100;
    assert.equal(b.justShown(e), false);
    // the pointer went down while the browser was busy: that moment counts, on the clock of the page it is from
    assert.equal(b.justShown({ ...e, timeStamp: 70, view: { performance: { now: () => 90 } } }), true);
});

test('a pointer’s press on the toolbar does nothing just after the page under it changed; the keyboard’s always counts', (t) => {
    const { b, ask } = pressed(t);
    // the toolbar hears the press before its buttons do
    const press = (detail = 1, swap = () => {}) => {
        let went = true;
        b.barHear({ type: 'pointerdown' });
        swap();
        b.barHear({ type: 'click', detail, preventDefault() {}, stopPropagation: () => (went = false) });

        return went;
    };
    assert.equal(press(), true, 'no page changed');
    assert.equal(press(1, ask()), true, 'begun on the toolbar of the page before');
    assert.equal(press(), false);
    b.barHear({ type: 'click', detail: 0, stopPropagation: () => assert.fail('the keyboard') });
    // «Xuống» again and again: each press draws the page anew under the next one
    const on = (name) => ({ closest: (list) => (list.includes(`[data-pb-bar-${name}]`) ? name : null) });
    const told = (target) => {
        let went = true;
        b.barHear({ type: 'pointerdown', target });
        b.barHear({ type: 'click', detail: 1, stopPropagation: () => (went = false) });

        return went;
    };
    assert.deepEqual(['down', 'down', 'down', 'up', 'del', 'del', 'down'].map((name) => told(on(name))), [false, true, true, false, false, false, false]);
    b.shownAt -= SETTLE;
    assert.equal(press(), true);

    const frame = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/entries/partials/builder/frame.blade.php', import.meta.url), 'utf8');
    const bar = /<div class="pb-btb"[^\n]*data-pb-bar>/.exec(frame)[0];
    assert.match(bar, / x-on:pointerdown\.capture="barHear\(\$event\)" x-on:click\.capture="barHear\(\$event\)" /);
});

test('just after a page took the place of another one a pointer’s press on it chooses a block and nothing else', async (t) => {
    const { w, sent, tell, layer } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    tell({ type: 'select', i: 0 });
    let soon = true;
    w.parent.pbJustShown = (e) => e.type === 'pointerdown' && soon;
    const add = layer().appendChild(w.document.createElement('button'));
    add.className = 'pbx-add';
    add.addEventListener('click', () => sent.push({ m: { type: 'add' } }));
    const press = (el, { detail = 1, down = detail > 0 } = {}) => {
        sent.length = 0;
        down && el.dispatchEvent(new w.MouseEvent('pointerdown', { bubbles: true }));
        el.dispatchEvent(new w.MouseEvent('click', { bubbles: true, detail }));

        return sent.map((s) => s.m).filter((m) => m.type !== 'down').map((m) => [m.type, m.i ?? m.at ?? null]);
    };
    const [ins, pick, own] = ['.pbx-ins[data-i="1"]', '.pbx-pick[data-i="1"]', '.pbx-pick[data-i="0"]'].map((s) => layer().querySelector(s));
    assert.deepEqual([press(ins), press(add)], [[], []]);
    assert.deepEqual(press(own), [], 'chosen already: neither let go nor opened');
    assert.deepEqual(press(pick), [['select', 1]]);
    assert.deepEqual([press(ins, { detail: 0 }), press(add, { detail: 0 }), press(own, { detail: 0 })], [[['insert', 1]], [['add', null]], [['select', 0]]], 'the keyboard’s count');
    soon = false;
    assert.deepEqual([press(ins), press(add)], [[['insert', 1]], [['add', null]]], 'a moment later');
});

test('the next page opens at the block the page was scrolled to, wherever that block is by then', (t) => {
    const { b, told, from, ask, land } = pressed(t);
    const at = (i, off) => {
        from({ type: 'scroll', i, off });

        return b.scrollAt(['bbbbbb', 'cccccc']);
    };
    assert.deepEqual(at(1, 40), { i: 0, off: 40 });
    assert.deepEqual(at(0, 40), { i: 0, off: 0 }, 'gone: at the top of the one in its place');
    assert.deepEqual(at(0, -30), { i: 0, off: -30 }, 'above the first block: the head of the page');
    // scrolled while the next page was on its way
    land(['bbbbbb', 'cccccc']);
    const ready = ask();
    from({ type: 'scroll', i: 2, off: 25 });
    ready();
    assert.deepEqual(told.filter((m) => m.type === 'scroll'), [{ type: 'scroll', i: 1, off: 25 }]);
});

test('the focus left for the next page goes to that block, wherever it is by then, and a block chosen since has it instead', (t) => {
    const { b, told, from, ask, land } = pressed(t);
    b.leaveFor(1);
    land(['bbbbbb', 'cccccc']);
    ask()();
    assert.deepEqual(told.filter((m) => m.type === 'focus').splice(0), [{ type: 'focus', i: 0, ins: false }]);
    told.length = 0;
    b.leaveFor(0);
    land(['cccccc']);
    ask()();
    assert.deepEqual(told.filter((m) => m.type === 'focus'), [], 'gone: nobody has it');
    b.leaveFor(0);
    from({ type: 'select', i: 0 });
    assert.equal(b.refocus, null);
});

test('a page shown while the blocks have changed again names the blocks it shows', (t) => {
    const { b, told, ask, land } = pressed(t);
    const ready = ask();
    b.readNames = () => {};
    land(['cccccc', 'aaaaaa']);
    b.names = ['C', 'A'];
    globalThis.window.getComputedStyle = () => ({ getPropertyValue: () => '', fontSize: '16px' });
    ready();
    assert.deepEqual(told.find((m) => m.type === 'init').names, ['A', null, 'C']);
});

test('the veil over a page whose next version is slow to come lets a press through to that page', () => {
    const css = readFileSync(new URL('../../resources/css/admin-builder.css', import.meta.url), 'utf8');
    assert.match(css, /\n\.pb-veil \{[^}&]*pointer-events: none;/);
});

test('with the text enlarged on a phone the builder keeps a part of the page, and nothing of its bars is out of reach', () => {
    const css = readFileSync(new URL('../../resources/css/admin-builder.css', import.meta.url), 'utf8');
    const block = (head) => {
        const at = css.indexOf(`\n${head} {\n`);
        assert.ok(at > 0, head);

        return [css.slice(at, css.indexOf('\n}\n', at)).replace(/\s+/g, ' '), at];
    };
    // the layer scrolls once its bars fill the screen, upright and sideways; at the usual size (1rem = 16px) the page
    // has no least height
    const [phone] = block('@media (max-width: 640px), (max-height: 480px) and (max-width: 1023px)');
    for (const rule of ['.pb-ov { overflow: hidden auto; }', '.pb-main { min-height: clamp(0px, (1rem - 16px) * 14, 220px); }']) {
        assert.ok(phone.includes(rule), rule);
    }
    // the chosen block's bar: its buttons alone, in one row of 44px, after the rules they replace
    const base = css.indexOf('\n.pb-btbtn {');
    for (const head of ['@container (min-width: 240.02px) and (max-width: 15rem)', '@media (min-width: 480px) and (max-width: 1023px) and (max-height: 480px)']) {
        const [large, at] = block(head);
        assert.ok(base > 0 && at > base, head);
        for (const rule of ['.pb-btb__n { display: none; }', '.pb-btb__b { grid-auto-columns: 44px; }', '.pb-btbtn { width: 44px; height: 44px; }']) {
            assert.ok(large.includes(rule), `${head}: ${rule}`);
        }
    }
    assert.ok(block('@media (min-width: 480px) and (max-width: 1023px) and (max-height: 480px)')[0]
        .includes('@container ((min-width: 240.02px) and (max-width: 22rem)) or ((min-width: 481px) and (max-width: 30rem)) {'));
    // the language label wraps, and its line gives way to «Thu nhỏ»
    assert.doesNotMatch(css, /\.pb-ctx \{\s*flex-wrap: nowrap;/);
    assert.match(css, /\n\.pb-lang \{[^}]*max-width: calc\(100% - 8px\);/);
    assert.match(css, /\n {4}\.pb-ctx__t \{\s*flex: 1 1 9\.5rem;/);
});

test('the «⋯» menu is moved in by as much as it would run out at the left of the screen, and not otherwise', (t) => {
    const frames = [];
    globalThis.requestAnimationFrame = (fn) => frames.push(fn);
    t.after(() => delete globalThis.requestAnimationFrame);
    const drawn = () => frames.splice(0).forEach((fn) => fn());
    const b = builder({ preview: '/p', say: {}, lib: {} });
    let left = -306;
    const menu = { style: { marginRight: '' }, getBoundingClientRect: () => ({ left }) };
    b.$refs = { menu };
    b.$nextTick = (fn) => fn();
    let focused = 0;
    b.menuItems = () => [{ getAttribute: () => null, focus: () => focused++ }];
    b.toggleMenu();
    // not before it is shown: no place to measure and nothing to focus until then
    assert.deepEqual([menu.style.marginRight, focused], ['', 0]);
    drawn();
    assert.deepEqual([menu.style.marginRight, focused], ['-314px', 1]);
    // opened again where it has room: hung from «⋯» as drawn
    b.toggleMenu();
    left = 160;
    b.toggleMenu();
    drawn();
    assert.deepEqual([menu.style.marginRight, focused], ['', 2]);
    // the phone turned with the menu open: placed anew, the focus left alone; closed, nothing is measured
    left = -20;
    b.placeMenu();
    assert.deepEqual([menu.style.marginRight, focused], ['-28px', 2]);
    b.toggleMenu();
    left = -50;
    b.placeMenu();
    assert.equal(menu.style.marginRight, '-28px');
    b.toggleMenu();
    drawn();
    focused = 2;
    // closed again before the frame came: the focus stays where it is
    b.toggleMenu();
    b.toggleMenu();
    b.toggleMenu();
    drawn();
    assert.equal(focused, 2);
});

test('a press begun before the page has its buttons is made on the one under it, once', async (t) => {
    const { w, doc, sent, tell, layer } = await bridge(t, [0, 1]);
    globalThis.MouseEvent = w.MouseEvent;
    t.after(() => delete globalThis.MouseEvent);
    const at = (type) => doc.body.dispatchEvent(new w.MouseEvent(type, { bubbles: true, detail: 1, clientX: 7, clientY: 150 }));
    const said = async () => {
        await new Promise((r) => setTimeout(r, 60));

        return sent.splice(0).filter((s) => ['select', 'insert'].includes(s.m.type)).map((s) => [s.m.type, s.m.i, s.m.kb]);
    };
    doc.elementFromPoint = (x, y) => (x === 7 && y === 150 ? layer().querySelector('.pbx-pick[data-i="1"]') : null);
    const init = () => tell({ type: 'init', names: ['A', 'B'], say: SAY });
    // over before the buttons are there: made once they are
    at('pointerdown');
    at('click');
    init();
    assert.deepEqual(await said(), [['select', 1, false]]);
    // a press beside the buttons later on is none of theirs
    at('pointerdown');
    at('click');
    assert.deepEqual(await said(), []);
});

test('the buttons that come while the pointer is down take its press', async (t) => {
    const { w, doc, sent, tell, layer } = await bridge(t, [0, 1]);
    globalThis.MouseEvent = w.MouseEvent;
    t.after(() => delete globalThis.MouseEvent);
    doc.elementFromPoint = () => layer().querySelector('.pbx-ins[data-i="1"]');
    const at = (type) => doc.body.dispatchEvent(new w.MouseEvent(type, { bubbles: true, detail: 1, clientX: 7, clientY: 150 }));
    at('pointerdown');
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    at('click'); // of no button: the pointer went down on the page itself
    await new Promise((r) => setTimeout(r, 60));
    assert.deepEqual(sent.filter((s) => s.m.type === 'insert').map((s) => s.m.at), [1]);
});

test('a frame put away gives the focus handed back to it to the one on screen', () => {
    const doc = new JSDOM('<iframe></iframe><iframe></iframe><button></button>').window.document;
    const [a, b] = doc.querySelectorAll('iframe');
    let shown = b;
    focusShown([a, b], () => shown);
    a.focus();
    assert.equal(doc.activeElement, b);
    shown = a;
    b.focus({ preventScroll: true });
    assert.equal(doc.activeElement, a);
    doc.querySelector('button').focus();
    shown = undefined;
    b.focus();
    assert.equal(doc.activeElement, b, 'none on screen yet: the frame itself');
});

test('what a press or a key on the page opens or closes takes the focus from the page’s frame', (t) => {
    const { b } = pressed(t);
    const taken = [];
    window.HTMLElement.prototype.focus = function () {
        taken.push(this.id);
    };
    // the first call of each two is lost
    const empty = { activeElement: { contentDocument: { hasFocus: () => taken.length % 2 === 0 } }, hasFocus: () => true };
    ['activeElement', 'hasFocus'].forEach((k) => Object.defineProperty(document, k, { value: empty[k], configurable: true }));
    window.Element.prototype.getClientRects = () => [1];
    const add = (tag, id) => document.body.appendChild(Object.assign(document.createElement(tag), { id }));
    Object.assign(b.$refs, { leftClose: add('button', 'left'), rightClose: add('button', 'right'), more: add('button', 'more'), bar: add('div', 'bar') });
    b.$refs.bar.append(Object.assign(document.createElement('button'), { id: 'first' }));
    b.openDrawer('left', b.$refs.more);
    b.escape(true);
    b.openDrawer('right', b.$refs.more);
    b.menu = true;
    b.escape(true);
    b.openCode();
    b.escape(true);
    b.barWant = true;
    b.barFocusNow(false);
    assert.deepEqual(taken, ['left', 'more', 'right', 'more', 'more', 'first'].flatMap((id) => [id, id]));
});

test('a new page says no box until it is told the chosen block; a box is cut to the page\'s view', async (t) => {
    const { w, sent, tell } = await bridge(t, [0, 1, 2]);
    tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    const boxes = () => sent.filter((s) => s.m.type === 'rects').map((s) => s.m.rects);
    assert.deepEqual(boxes(), [], 'nothing chosen yet: the editor keeps its toolbar where it is');
    // the chosen block out of view on the new page: the answer is said, empty (no toolbar left behind)
    Object.defineProperty(w, 'scrollY', { value: 5000, configurable: true });
    tell({ type: 'select', i: 2 });
    assert.deepEqual(boxes(), [[]]);
    Object.defineProperty(w, 'scrollY', { value: 0, configurable: true });
    Object.defineProperty(w, 'scrollX', { value: 300, configurable: true });
    tell({ type: 'select', i: 2 });
    // block 2 is 1000 wide from x 0; the page is scrolled 300 sideways: only what is in view
    assert.deepEqual(boxes().at(-1), [[0, 272, Math.min(700, w.innerWidth), 136]]);
});

test('the block toolbar: at the block, held inside the frame, kept while it has the focus', (t) => {
    globalThis.window = { location: { origin: ORIGIN } };
    t.after(() => delete globalThis.window);
    const b = builder({ preview: '/p', say: {}, lib: {} });
    const rect = (left, top, right, bottom) => ({ getBoundingClientRect: () => ({ left, top, right, bottom }) });
    // the frame 390 wide at x 400, y 200, 700 tall; the band over it spans 400..790 at y 180
    b.shown = 'a';
    b.$refs = { frame_a: rect(400, 200, 790, 900), barw: rect(400, 180, 790, 180), bar: { offsetHeight: 50, offsetWidth: 170 } };
    b.scale = 1;
    b.box = [0, 100, 390, 230];
    assert.deepEqual(b.barAt(), { top: '126px', right: '6px' }, '6px inside the block\'s top right');
    b.pill = [240, 120];
    assert.deepEqual(b.barAt(), { top: '140px', right: '6px' }, 'below «Chèn khối», which it would cover (its left edge is at 214 of the page)');
    b.pill = [214, 120];
    assert.deepEqual(b.barAt(), { top: '126px', right: '6px' }, 'beside it: in the corner');
    b.pill = null;
    b.box = [0, 690, 390, 10];
    assert.deepEqual(b.barAt(), { top: '664px', right: '6px' }, 'held at the frame\'s bottom, never under it');
    b.box = [0, 100, 120, 200];
    assert.deepEqual(b.barAt(), { top: '126px', right: '214px' }, 'a narrow block at the left: held at the frame\'s left');
    b.box = [0, 100, 390, 230];
    b.foot = 36;
    assert.deepEqual(b.barAt(), { top: '258px', right: '6px' }, 'a block lying over the one above: at its bottom right, above the strip of its name');
    b.foot = 0;
    b.box = [0, 100, 120, 200];

    b.scale = 0.5;
    assert.deepEqual(b.barAt(), {}, 'drawn smaller: over the frame\'s top right (its own place)');

    b.scale = 1;
    b.view = 'frame';
    b.names = ['A', 'B'];
    b.sel = 1;
    b.box = [0, 100, 390, 230];
    assert.equal(b.barShown(), true);
    const at = b.barAt();
    b.box = null;
    assert.equal(b.barShown(), false, 'its block out of view: gone');
    b.barFocus = true;
    assert.equal(b.barShown(), true, 'unless the focus is on it');
    assert.deepEqual(b.barAt(), at, 'then it stays where it was');
    b.sel = null;
    assert.equal(b.barShown(), false);
});

test('a block chosen from the keyboard: the focus goes to its toolbar once the toolbar shows', (t) => {
    globalThis.window = { location: { origin: ORIGIN } };
    t.after(() => delete globalThis.window);
    const b = builder({ preview: '/p', say: {}, lib: {} });
    let shown = false;
    let focused = 0;
    const first = { getClientRects: () => (shown ? [{}] : []), focus: () => focused++ };
    b.$refs = { bar: { querySelector: () => first } };
    b.$nextTick = (f) => f();
    const win = {};
    const nonce = 'n'.repeat(32);
    b.count = 2;
    b.shown = 'a';
    b.$wire = { locale: 'vi', title: 'T', blocks: [{ type: 'cta' }, { type: 'hero' }] };
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const say = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce } });

    // at full size the toolbar waits for where the block is: no focus yet
    b.choose(1, true);
    assert.equal(focused, 0);
    shown = true;
    say({ type: 'rects', rects: [[0, 100, 390, 200]] });
    assert.equal(focused, 1, 'shown: the focus goes to its first button');
    say({ type: 'rects', rects: [[0, 120, 390, 200]] });
    assert.equal(focused, 1, 'once');

    // the block out of view: the wait ends, nothing jumps later
    shown = false;
    b.choose(0, true);
    say({ type: 'rects', rects: [] });
    shown = true;
    say({ type: 'rects', rects: [[0, 0, 390, 100]] });
    assert.equal(focused, 1);

    // with the mouse: the focus stays where it is
    b.choose(1, false);
    say({ type: 'rects', rects: [[0, 100, 390, 200]] });
    assert.equal(focused, 1);
});

test('keeps 50 steps back and 16 MB of layouts, drops the steps forward on a new change, moves with the server\'s version', () => {
    const step = (n, size = 4) => ({ json: String(n).padEnd(size, ' '), v: n, sel: null });
    const h = history(step(0), 1);
    for (let n = 1; n <= 51; n++) {
        record(h, step(n));
    }
    assert.equal(STEPS, 50);
    assert.equal(h.past.length, 50, '51 changes: 50 can be undone');
    assert.equal(h.past[0].v, 1, 'the oldest went first');
    assert.equal(h.now.v, 51);

    moved(h, -1, 52);
    moved(h, -1, 53);
    assert.deepEqual([h.now.v, h.now.json.trim(), h.past.length, h.future.length], [53, '49', 48, 2], 'back twice: the server\'s version, the layout of then');
    moved(h, 1, 54);
    assert.deepEqual([h.now.json.trim(), h.future.length], ['50', 1]);
    record(h, step(60));
    assert.equal(h.future.length, 0, 'a new change: nothing to redo');
    moved(h, 1, 99);
    assert.equal(h.now.v, 60, 'nothing forward: nothing moves');

    // 16 MB at two bytes a character: the oldest layouts go until it fits, the one on screen stays
    const big = history({ json: 'x'.repeat(4 * 1024 * 1024), v: 0, sel: null }, 1);
    for (let n = 1; n <= 3; n++) {
        record(big, { json: 'x'.repeat(4 * 1024 * 1024), v: n, sel: null });
    }
    assert.equal(BYTES, 16 * 1024 * 1024);
    assert.equal(big.past.length, 1, 'four layouts of 8 MB: one back');
    const huge = history({ json: 'a', v: 0, sel: null }, 1);
    record(huge, { json: 'x'.repeat(9 * 1024 * 1024), v: 1, sel: null });
    assert.deepEqual([huge.past.length, huge.now.v], [0, 1], 'one layout past the ceiling: no step back, the page as it is');
});

test('the frame sends the builder\'s keys up: Ctrl/⌘ + Z, Y, D, and Delete only on a block\'s own button', async (t) => {
    const { w, sent, tell, layer, doc } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    const keys = () => sent.filter((s) => s.m.type === 'key').map(({ m }) => ({ ...m, nonce: undefined }));
    const press = (target, key, mods = {}) => {
        const e = new w.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...mods });
        target.dispatchEvent(e);

        return e.defaultPrevented;
    };
    assert.equal(press(doc.body, 'z', { ctrlKey: true }), true, 'the page\'s own undo is not used');
    press(doc.body, 'Z', { ctrlKey: true, shiftKey: true });
    press(doc.body, 'y', { metaKey: true });
    press(doc.body, 'd', { ctrlKey: true });
    press(doc.body, 'z', { ctrlKey: true, altKey: true });
    press(doc.body, 'z');
    assert.deepEqual(keys().map(({ key, shift }) => [key, shift]), [['z', false], ['z', true], ['y', false], ['d', false]]);

    press(doc.body, 'Delete');
    press(layer().querySelector('.pbx-ins[data-i="1"]'), 'Delete');
    assert.equal(keys().length, 4, 'Delete away from a block\'s button: nothing');
    const pick = layer().querySelector('.pbx-pick[data-i="1"]');
    assert.equal(press(pick, 'Backspace'), true);
    press(pick, 'Delete', { shiftKey: true });
    assert.deepEqual(keys().slice(4).map(({ key, i }) => [key, i]), [['Backspace', 1]]);
    assert.ok(sent.filter((s) => s.m.type === 'key').every((s) => s.m.nonce === 'b'.repeat(32)));
    for (const k of sent.filter((s) => s.m.type === 'key')) {
        assert.notEqual(trusted({ origin: ORIGIN, source: shownWin, data: { ...k.m, nonce: 'a'.repeat(32) } }, ctx), null, 'the editor believes what the frame sends');
    }
});

test('words typed with the focus on a block\'s button neither press it nor remove the block; the keys alone do', async (t) => {
    const { w, sent, tell, layer, doc } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    let now = 5000;
    const pick = layer().querySelector('.pbx-pick[data-i="0"]');
    // whether the browser goes on with the key: Enter presses the button on its way down, Space on its way up
    const goes = (kind, key, { on = pick, ...mods } = {}) => {
        const e = new w.KeyboardEvent(kind, { key, bubbles: true, cancelable: true, ...mods });
        Object.defineProperty(e, 'timeStamp', { value: now });

        return on.dispatchEvent(e);
    };
    const hit = (key, mods) => {
        const down = goes('keydown', key, mods);
        const up = goes('keyup', key, mods);

        return down && up;
    };
    const keys = () => sent.filter((s) => s.m.type === 'key').map((s) => s.m.key);

    // no letter before: Space and Enter press, Delete and Backspace remove
    assert.deepEqual([' ', 'Enter'].map((k) => hit(k)), [true, true]);
    ['Delete', 'Backspace'].forEach((k) => hit(k));
    assert.deepEqual(keys().splice(0), ['Delete', 'Backspace']);
    sent.length = 0;

    for (const k of ['L', 'ư', 'u', ' ', 't', 'ừ', 'Backspace', ' ', 'Enter', 'Delete', ' ']) {
        now += 900; // each key counts as part of the run
        assert.equal(hit(k), !['Backspace', ' ', 'Enter', 'Delete'].includes(k), k);
    }
    assert.deepEqual(keys(), []);

    // Space held past the run: its way up presses nothing either
    now += 500;
    assert.equal(goes('keydown', ' '), false);
    now += 1500;
    assert.equal(goes('keyup', ' '), false);

    // which is all it holds back: Space on another button, right after, presses it
    hit('a');
    assert.equal(hit(' '), false);
    assert.equal(hit(' ', { on: layer().querySelector('.pbx-ins[data-i="1"]') }), true);

    // Space let go after the next letter went down, as in fast typing
    hit('a');
    goes('keydown', ' ');
    goes('keydown', 'b');
    assert.equal(goes('keyup', ' '), false);

    // the run is over: the keys are the builder's again
    now += 1000;
    assert.equal(hit(' '), true);
    hit('Backspace');
    assert.deepEqual(keys().splice(0), ['Backspace']);
    sent.length = 0;

    // letters an input method puts together open a run, a key of the builder does not
    goes('keydown', 'Process', { keyCode: 229 });
    assert.equal(hit(' '), false);
    now += 1000;
    hit('d', { ctrlKey: true });
    assert.equal(hit(' '), true);
    // and only a block's button is held back
    hit('a');
    assert.equal(hit(' ', { on: layer().querySelector('.pbx-ins[data-i="1"]') }), true);
    assert.equal(hit('Enter', { on: doc.body }), true);
    hit('Escape');
    assert.equal(keys().at(-1), 'Escape');
});

test('words typed while the next page takes the place of the one shown go on there: no key of theirs presses or removes a block', async (t) => {
    const key = ({ w, layer }, now, kind, k, on = '.pbx-pick[data-i="0"]') => {
        const e = new w.KeyboardEvent(kind, { key: k, bubbles: true, cancelable: true });
        Object.defineProperty(e, 'timeStamp', { value: now });

        return layer().querySelector(on).dispatchEvent(e);
    };
    const old = await bridge(t, [0, 1]);
    old.tell({ type: 'init', names: ['A', 'B'], say: SAY });
    const parent = old.w.parent;
    key(old, 5000, 'keydown', 'a');
    assert.equal(key(old, 5100, 'keydown', ' '), false);

    const next = await bridge(t, [0, 1]);
    Object.defineProperty(next.w, 'parent', { value: parent, configurable: true });
    next.tell({ type: 'init', names: ['A', 'B'], say: SAY }, { source: parent });
    old.sent.length = 0;
    assert.equal(key(next, 5200, 'keyup', ' '), false, 'gone down on the page before');
    assert.equal(key(next, 5300, 'keydown', ' '), false);
    key(next, 5300, 'keyup', ' ');
    assert.equal(key(next, 5900, 'keydown', 'Backspace'), false);
    assert.deepEqual([...old.sent, ...next.sent].filter((s) => s.m.type === 'key'), []);
    assert.equal(key(next, 6000, 'keydown', 'Enter', '.pbx-ins'), true, 'another button is not held back');

    // the run over, one key alone is meant, however new the page is
    assert.equal(key(next, 6950, 'keydown', ' '), true);
    assert.equal(key(next, 6960, 'keyup', ' '), true);
    key(next, 6970, 'keydown', 'Backspace');
    assert.deepEqual([...old.sent, ...next.sent].filter((s) => s.m.type === 'key').map((s) => s.m.key), ['Backspace']);
});

// a builder with an editor that counts its layout as the server does: every change one version more
function undoRig(t) {
    globalThis.window = { location: { origin: ORIGIN } };
    globalThis.requestAnimationFrame = (f) => f();
    globalThis.document = { activeElement: null };
    t.after(() => {
        delete globalThis.window;
        delete globalThis.requestAnimationFrame;
        delete globalThis.document;
    });
    const b = builder({ preview: '/p', say: { removed: 'Đã xóa khối “:name”', undo_stale: 'STALE', redo_stale: 'RSTALE', undo_refused: 'REFUSED', undone: 'UNDONE', redone: 'REDONE', call_lost: 'LOST', call_error: 'ERROR', err_419: 'E419', err_403: 'E403', err_404: 'E404' }, lib: {} });
    b.$nextTick = (f) => f();
    b.$refs = {};
    b.$root = { querySelector: () => null };
    b.liveCount = () => b.$wire.blocks.length;
    b.readNames = () => {
        b.names = b.$wire.blocks.map((x) => x.type);
    };
    b.load = () => {};
    b.forms = { redrawn: () => {} };
    const calls = [];
    // one update of the editor: what it changes, then Livewire's end of it (commit hook), then its answer
    const land = (change) => {
        const cb = {};
        b.committing({ component: { id: 'ed' }, succeed: (f) => (cb.s = f), respond: (f) => (cb.r = f) });
        const held = () => JSON.stringify([b.$wire.blocks, b.$wire.pageFrame]);
        const before = held();
        const out = change();
        if (held() !== before) {
            b.$wire.layoutVersion++;
        }
        cb.s?.();
        cb.r?.();

        return out;
    };
    b.$wire = {
        $id: 'ed', locale: 'vi', title: 'T', prose: false, layoutVersion: 0, layoutEpoch: 1,
        blocks: [{ type: 'cta', props: { heading: 'Liên hệ / “Báo giá”' } }, { type: 'hero', props: [] }],
        removeBlock: async (i, ref, quiet) => land(() => {
            calls.push(['removeBlock', i, quiet]);
            b.$wire.blocks = b.$wire.blocks.filter((_, k) => k !== i);
        }),
        duplicateBlock: async (i) => land(() => {
            calls.push(['duplicateBlock', i]);
            b.$wire.blocks = [...b.$wire.blocks.slice(0, i + 1), b.$wire.blocks[i], ...b.$wire.blocks.slice(i + 1)];

            return i + 1;
        }),
        restoreLayout: async (json, base) => land(() => {
            calls.push(['restoreLayout', base]);
            if (base !== b.$wire.layoutVersion || b.refuse) {
                return null;
            }
            b.$wire.blocks = JSON.parse(json);

            return b.$wire.layoutVersion + 1;
        }),
    };
    b.readNames();
    b.count = 2;
    b.track();

    return { b, calls, land };
}

test('a page\'s «Khung trang» is part of each step: changed alone it is one, and it goes back with the layout', async (t) => {
    const { b, land } = undoRig(t);
    const site = { head: 'site', foot: 'site', toc: false, side: 'none', side_from: 'group' };
    const ads = { ...site, head: 'mini', foot: 'mini' };
    const sent = [];
    b.$wire.pageFrame = { ...site };
    b.$wire.restoreLayout = async (json, base, frame) => land(() => {
        sent.push(frame);
        b.$wire.blocks = JSON.parse(json);
        b.$wire.pageFrame = frame === null ? b.$wire.pageFrame : JSON.parse(frame);

        return b.$wire.layoutVersion + 1;
    });
    b.hist = null;
    b.track();
    const print = b.printNow();

    land(() => {
        b.$wire.pageFrame = { ...ads };
    });
    assert.equal(b.hist.past.length, 1, 'the frame alone is a step');
    assert.notEqual(b.printNow(), print, 'and the page is drawn again');

    assert.equal(await b.step(-1), true);
    assert.deepEqual(b.$wire.pageFrame, site);
    assert.equal(b.printNow(), print);
    assert.equal(await b.step(1), true);
    assert.deepEqual(b.$wire.pageFrame, ads);
    assert.deepEqual(sent, [JSON.stringify(site), JSON.stringify(ads)]);

    // a step kept without a frame names none: the editor leaves the one it has
    b.hist.past = [{ json: '[]', v: 1, sel: null }];
    assert.equal(await b.step(-1), true);
    assert.equal(sent.at(-1), null);
});

test('only a page has a frame to send: the empty list of a post is none', () => {
    assert.equal(frameOf([]), null);
    assert.equal(frameOf(undefined), null);
    assert.equal(frameOf({ head: 'mini' }), '{"head":"mini"}');
});

test('a template added at the end leaves no block chosen, and «Hoàn tác» brings back the choice', async (t) => {
    const { b, land } = undoRig(t);
    b.open = true;
    b.sel = 1;
    b.hist.now.sel = 1;
    b.committing = () => {};
    land(() => {
        b.$wire.blocks = [...b.$wire.blocks, { type: 'faq', props: {} }];
    });
    b.placed({ detail: { at: null }, preventDefault: () => {} });
    assert.equal(b.sel, null);
    assert.equal(b.count, 3);

    assert.equal(await b.step(-1), true);
    assert.equal(b.$wire.blocks.length, 2);
    assert.equal(b.sel, 1);
});

test('a template in place of every block is a step of its own, leaves none chosen, and «Hoàn tác» brings back the layout with its choice', async (t) => {
    const { b, land } = undoRig(t);
    const first = JSON.stringify(b.$wire.blocks);
    b.open = true;
    b.sel = 1;
    b.hist.now.sel = 1; // what the watcher of the choice keeps
    b.committing = () => {}; // the dialog tells the builder before the landed update is read
    land(() => {
        b.$wire.blocks = [{ type: 'process', props: {} }, { type: 'faq', props: {} }, { type: 'form', props: {} }];
    });
    let kept = true;
    b.placed({ detail: { at: null }, preventDefault: () => (kept = false) });
    assert.equal(kept, false);
    assert.equal(b.sel, null, 'the block chosen before is gone');
    assert.equal(b.refocus, null);
    assert.equal(b.count, 3);
    assert.equal(b.hist.past.length, 1);
    assert.equal(b.hist.past[0].sel, 1, 'the step before keeps its own choice');

    b.placed({ detail: { at: 2 }, preventDefault: () => {} });
    assert.equal(b.sel, 2, 'a block put at a place is chosen');
    b.placed({ detail: {}, preventDefault: () => {} });
    assert.equal(b.sel, 2, 'no place named: nothing changes');

    assert.equal(await b.step(-1), true);
    assert.equal(JSON.stringify(b.$wire.blocks), first);
    assert.equal(b.sel, 1);
});

test('a delete asks nothing, says «Đã xóa khối “…”» with «Hoàn tác», and that puts the block back', async (t) => {
    const { b, calls } = undoRig(t);
    const first = JSON.stringify(b.$wire.blocks);
    assert.equal(b.canUndo(), false, 'nothing to undo yet');

    await b.remove(0);
    assert.deepEqual(calls, [['removeBlock', 0, true]], 'the editor says nothing itself');
    assert.equal(b.toast.text, 'Đã xóa khối “cta”');
    assert.equal(b.toast.undo, true);
    assert.equal(b.canUndo(), true);

    await b.toastUndo();
    assert.equal(JSON.stringify(b.$wire.blocks), first, 'the same layout, slashes and marks and all');
    assert.deepEqual(calls.at(-1), ['restoreLayout', 1], 'from the version the server last told');
    assert.equal(b.toast, null);
    assert.equal(b.canRedo(), true);

    await b.step(1);
    assert.equal(b.$wire.blocks.length, 1, 'forward again');
    assert.equal(b.canRedo(), false);
});

test('a field typed in and then a block deleted: the field goes first as its own step, the delete\'s «Hoàn tác» keeps it', async (t) => {
    const { b, calls, land } = undoRig(t);
    // the panel's field (deferred: wire:model) — typed here, sent with the editor's next request
    let typedHeading = null;
    b.$wire.$commit = async () => land(() => {
        calls.push(['$commit']);
        if (typedHeading !== null) {
            b.$wire.blocks = b.$wire.blocks.map((x, k) => (k === 0 ? { ...x, props: { heading: typedHeading } } : x));
            typedHeading = null;
        }
    });
    typedHeading = 'Mới gõ';
    b.typed({ target: { closest: () => null } });
    await b.remove(1);
    assert.deepEqual(calls, [['$commit'], ['removeBlock', 1, true]], 'the field\'s change went on its own, before the delete');
    assert.equal(b.hist.past.length, 2, 'two steps: the field, then the delete');
    await b.toastUndo();
    assert.deepEqual(b.$wire.blocks.map((x) => x.type), ['cta', 'hero'], 'the block is back');
    assert.equal(b.$wire.blocks[0].props.heading, 'Mới gõ', 'and the typed heading stays');

    // typing in «Tìm khối» is not a change of the page
    b.dirty = false;
    b.typed({ target: { closest: (q) => (q === 'input[type=search]' ? {} : null) } });
    assert.equal(b.dirty, false);
});

test('a click that left a field waits for the field\'s change before its own call (never one request)', async (t) => {
    const { b, calls, land } = undoRig(t);
    let release;
    b.$wire.$commit = () => new Promise((go) => {
        release = () => {
            land(() => {
                calls.push(['$commit']);
                b.$wire.blocks = [{ type: 'cta', props: { heading: 'Gõ' } }, ...b.$wire.blocks.slice(1)];
            });
            go();
        };
    });
    b.typed({ target: { closest: () => null } });
    b.flush(); // the field's change event, as the pointer goes down on «Xóa»
    const going = b.remove(1);
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(calls, [], 'the delete waits');
    release();
    await going;
    assert.deepEqual(calls, [['$commit'], ['removeBlock', 1, true]]);
    assert.equal(b.hist.past.length, 2);
});

test('a finger down on a button sends the words of a field still being typed in, copied only when it is left', async (t) => {
    const { b, calls, land } = undoRig(t);
    const dom = new JSDOM('<input wire:model.blur.live.blur="a"><input wire:model="b">');
    const had = Object.getOwnPropertyDescriptor(globalThis, 'document');
    Object.defineProperty(globalThis, 'document', { value: dom.window.document, configurable: true, writable: true });
    t.after(() => (had ? Object.defineProperty(globalThis, 'document', had) : delete globalThis.document));
    const copied = [];
    b.$wire.$commit = async () => land(() => calls.push(['$commit', ...copied]));
    const [left, asTyped] = dom.window.document.querySelectorAll('input');
    for (const el of [left, asTyped]) {
        el._x_model = { set: (v) => copied.push(v) };
        el.value = 'lien-he';
    }

    left.focus();
    await b.flush();
    assert.deepEqual(copied, [], 'nothing typed, nothing copied');
    b.typed({ target: { closest: () => null } });
    await b.flush(); // the finger is down, the focus still in the field
    assert.deepEqual(calls, [['$commit', 'lien-he']], 'the words are in the request before the button acts');

    asTyped.focus();
    b.typed({ target: { closest: () => null } });
    await b.flush();
    assert.deepEqual(copied, ['lien-he'], 'a field copied as it is typed is left alone');
});

test('a field\'s change that could not go (offline) stays to go first next time', async (t) => {
    const { b, calls, land } = undoRig(t);
    let fail = true;
    b.$wire.$commit = async () => {
        if (fail) {
            throw new Error('offline');
        }
        return land(() => calls.push(['$commit']));
    };
    b.typed({ target: { closest: () => null } });
    await b.flush();
    assert.equal(b.dirty, true, 'still to send');
    fail = false;
    await b.remove(1);
    assert.deepEqual(calls, [['$commit'], ['removeBlock', 1, true]]);
});

test('a delete that changed nothing says nothing (its «Hoàn tác» would take back the step before)', async (t) => {
    const { b, calls } = undoRig(t);
    await b.dup(0);
    await b.remove(9);
    assert.deepEqual(calls.at(-1), ['removeBlock', 9, true]);
    assert.equal(b.toast, null, 'no «Đã xóa khối»');
    assert.equal(b.hist.past.length, 1, 'only the copy is a step');
});

test('the delete\'s «Hoàn tác» undoes only while that delete is the last step', async (t) => {
    const { b, calls } = undoRig(t);
    await b.remove(1);
    const toast = b.toast;
    await b.dup(0);
    b.toast = toast; // still on screen
    await b.toastUndo();
    assert.equal(calls.filter((c) => c[0] === 'restoreLayout').length, 0, 'another change came after: it just closes');
    assert.equal(b.toast, null);
});

test('a refused step keeps the history and says why; a change on its way lands first and is a step of its own', async (t) => {
    const { b, land } = undoRig(t);
    await b.remove(0);
    b.refuse = true;
    await b.step(-1);
    assert.equal(b.toast.text, 'REFUSED');
    assert.equal(b.toast.tone, 'error');
    assert.equal(b.canUndo(), true, 'the history stays');
    b.refuse = false;

    // a field left by the very click on «Hoàn tác»: its update is on its way when the step starts
    const cb = {};
    b.committing({ component: { id: 'ed' }, succeed: (f) => (cb.s = f), respond: (f) => (cb.r = f) });
    const going = b.step(-1);
    b.$wire.blocks = [{ type: 'hero', props: { heading: 'Mới' } }];
    b.$wire.layoutVersion++;
    cb.s();
    cb.r();
    await going;
    assert.equal(b.toast, null, 'not refused: it waited for the field');
    assert.deepEqual(b.$wire.blocks, [{ type: 'hero', props: [] }], 'back from the field\'s change');
    assert.deepEqual([b.hist.past.length, b.hist.future.length], [1, 1], 'the field\'s change was a step of its own, now forward');
    assert.equal(JSON.parse(b.hist.past[0].json).length, 2, 'one more back: before the delete');

    // the server's version moved without the builder hearing of it: «Trang vừa thay đổi»
    b.$wire.layoutVersion += 5;
    b.track = () => {};
    await b.step(-1);
    assert.equal(b.toast.text, 'STALE');
    void land;
});

test('a layout loaded whole starts the history again; written text goes back as its one formatted-text block', (t) => {
    const { b, land } = undoRig(t);
    land(() => {
        b.$wire.blocks = [];
    });
    assert.equal(b.canUndo(), true);
    b.$wire.layoutEpoch = 2;
    land(() => {
        b.$wire.blocks = [{ type: 'cta', props: [] }];
    });
    assert.equal(b.canUndo(), false, 'another person\'s change applied: nothing to undo');

    b.$wire.prose = true;
    b.$wire.bodyHtml = '<p>Xưởng</p>';
    b.$wire.proseLook = { bg: 'tint' };
    assert.deepEqual(JSON.parse(b.snapNow()), [{ type: 'richtext_html', props: { bg: 'tint', html: '<p>Xưởng</p>' } }]);
    b.$wire.bodyHtml = '';
    b.$wire.proseLook = [];
    assert.equal(b.snapNow(), '[]');

    // a text-only page's band stays in front of its text, and alone when the text is blank
    const band = { id: 'b1', type: 'page_header', props: { title: 'Chính sách' } };
    b.$wire.proseHead = band;
    assert.deepEqual(JSON.parse(b.snapNow()), [band]);
    b.$wire.bodyHtml = '<p>Chữ</p>';
    assert.deepEqual(JSON.parse(b.snapNow()), [band, { type: 'richtext_html', props: { html: '<p>Chữ</p>' } }]);
});

test('the keys: Ctrl/⌘ + Z back, + Shift + Z or + Y forward, + D a copy; never in a field or a dialog; Delete only at a block', (t) => {
    const { b } = undoRig(t);
    const dom = new JSDOM('<div id="ov" role="dialog"><input id="f"><div role="dialog" id="d"><button id="db">x</button></div><ol><li class="pb-row"><button data-pb-pick="1" id="p">B</button><button id="up">↑</button></li></ol><button id="other">x</button><div id="bar"><button id="bb">x</button></div><div contenteditable="true" id="ce"></div></div>');
    const d = dom.window.document;
    globalThis.Element = dom.window.Element;
    t.after(() => delete globalThis.Element);
    b.$refs = { ov: d.getElementById('ov'), bar: d.getElementById('bar') };
    const did = [];
    b.step = (dir) => did.push(['step', dir]);
    b.dup = (i) => did.push(['dup', i]);
    b.remove = (i, fromBar) => did.push(['remove', i, fromBar]);
    const press = (id, key, mods = {}) => {
        const e = new dom.window.KeyboardEvent('keydown', { key, cancelable: true, ...mods });
        Object.defineProperty(e, 'target', { value: d.getElementById(id) });
        b.key(e);

        return e.defaultPrevented;
    };
    // heard on the whole document: nothing while the builder is closed
    b.open = false;
    assert.equal(press('other', 'z', { ctrlKey: true }), false);
    assert.equal(did.length, 0);
    b.open = true;
    assert.equal(press('other', 'z', { ctrlKey: true }), true);
    press('other', 'Z', { ctrlKey: true, shiftKey: true });
    press('other', 'y', { metaKey: true });
    b.sel = 1;
    press('other', 'd', { ctrlKey: true });
    assert.deepEqual(did, [['step', -1], ['step', 1], ['step', 1], ['dup', 1]]);

    assert.equal(press('f', 'z', { ctrlKey: true }), false, 'in a field: the field\'s own undo');
    press('ce', 'z', { ctrlKey: true });
    press('db', 'z', { ctrlKey: true });
    b.sel = null;
    press('other', 'd', { ctrlKey: true });
    assert.equal(did.length, 4, 'a field, a writing area, a dialog, nothing chosen: nothing');

    press('other', 'Delete');
    press('f', 'Backspace');
    assert.equal(did.length, 4, 'Delete away from a block: nothing');
    assert.equal(press('p', 'Delete'), true);
    press('up', 'Backspace');
    b.sel = 0;
    press('bb', 'Delete');
    press('p', 'Delete', { shiftKey: true });
    assert.deepEqual(did.slice(4), [['remove', 1, false], ['remove', 1, false], ['remove', 0, true]]);
});

test('a key from the page acts like the same key here; Delete only from a page drawn from the blocks as they are', (t) => {
    const { b } = undoRig(t);
    const did = [];
    b.step = (dir) => did.push(['step', dir]);
    b.remove = (i, fromBar) => did.push(['remove', i, fromBar]);
    const win = {};
    const nonce = 'n'.repeat(32);
    b.shown = 'a';
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const say = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce } });
    say({ type: 'key', key: 'z', shift: true });
    say({ type: 'key', key: 'Delete', i: 1 });
    b.rev++;
    say({ type: 'key', key: 'Delete', i: 0 });
    assert.deepEqual(did, [['step', 1], ['remove', 1, true]]);
    // a held Ctrl+Z in the page goes on stepping, until a step is refused: then its repeats stop there too
    b.frames.a.rev = b.rev;
    say({ type: 'key', key: 'z', shift: false, repeat: true });
    b.stepStuck = true;
    say({ type: 'key', key: 'z', shift: false, repeat: true });
    say({ type: 'key', key: 'y', shift: false, repeat: true });
    assert.deepEqual(did.slice(2), [['step', -1]], 'no step for a held key after a refusal');
    say({ type: 'key', key: 'z', shift: false });
    assert.deepEqual(did.at(-1), ['step', -1], 'a new press tries again');
});

// The builder with what its methods touch outside themselves faked: the window (a phone-or-tablet width
// when `narrow`), the document's focus, the editor's calls ($wire), the page in frame `a` (what is
// posted to it is collected in `told`) and a frame `b` loading the next page.
function liveBuilder(t, { narrow = false, count = 3 } = {}) {
    const body = { tagName: 'BODY', getClientRects: () => [], closest: () => null, focus() {} };
    const doc = { activeElement: body, body, documentElement: { classList: { add() {}, remove() {} } }, querySelector: () => null };
    globalThis.window = {
        location: { origin: ORIGIN, href: `${ORIGIN}/admin/content/x/edit` },
        matchMedia: (q) => ({ matches: narrow && q === '(max-width: 1023px)' }),
        getComputedStyle: () => ({ getPropertyValue: () => '0px', fontSize: '16px', visibility: 'visible' }),
    };
    globalThis.document = doc;
    t.after(() => {
        delete globalThis.window;
        delete globalThis.document;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    const told = [];
    const shownWin = { postMessage: (m) => told.push(m) };
    const loadingWin = { postMessage: (m) => told.push(m) };
    const el = (name, extra = {}) => ({ name, focus() { doc.activeElement = this; }, getClientRects: () => [{}], closest: () => null, disabled: false, ...extra });
    b.$refs = { live: { dataset: { pbCount: String(count) } }, frame_a: el('frame_a'), frame_b: el('frame_b'), h1fo: el('h1fo'), leftClose: el('leftClose'), rightClose: el('rightClose'), tabLib: el('tabLib') };
    b.$root = { querySelector: () => null };
    b.$nextTick = (f) => f();
    b.forms = { sync() {}, redrawn() {}, retry() {} };
    b.fitFrame = () => {};
    b.load = () => {};
    b.pace = { ask() {}, stop() {} };
    b.count = count;
    b.view = 'frame';
    b.shown = 'a';
    b.frames.a = { win: shownWin, nonce: 'a'.repeat(32), rev: 0, print: null };
    // the next page drawn, with `n` blocks: it says ready from frame b and takes the place of frame a
    const ready = (n = b.count) => {
        b.loading = 'b';
        b.frames.b = { win: loadingWin, nonce: 'b'.repeat(32), rev: b.rev, print: null };
        b.message({ origin: ORIGIN, source: loadingWin, data: { type: 'ready', nonce: 'b'.repeat(32), n, height: 900 } });
        // the new page is now frame a again, as the test sees it
        b.frames.a = { ...b.frames.b, win: shownWin };
        b.shown = 'a';
    };

    return { b, doc, el, told, ready, selects: () => told.filter((m) => m.type === 'select'), focuses: () => told.filter((m) => m.type === 'focus') };
}

test('a block action pressed again while the first is on its way does nothing: one block goes, not the next one too', async (t) => {
    const { b } = liveBuilder(t);
    const calls = [];
    const answers = [];
    b.$wire = { removeBlock: (i) => (calls.push(i), new Promise((r) => answers.push(r))) };
    // the field typed in (none here) goes first: the call itself leaves a moment later
    const tick = () => new Promise((r) => setTimeout(r, 0));
    const pressed = [b.remove(1), b.remove(1)]; // a double click: the second press while the first is out
    await tick();
    assert.deepEqual(calls, [1]);
    answers.forEach((r) => r());
    await Promise.all(pressed);
    assert.equal(b.busy, false);
    // a removal pressed while a copy is on its way does nothing either
    let copied;
    b.$wire.duplicateBlock = () => new Promise((r) => { copied = r; });
    const copy = b.dup(0);
    const late = b.remove(2);
    await tick();
    assert.deepEqual(calls, [1], 'nothing removed while the copy is out');
    copied(null);
    answers.forEach((r) => r());
    await Promise.all([copy, late]);
});

test('removing a shared block sends the block it means, so a repeat after the first went through takes nothing', async (t) => {
    const { b } = liveBuilder(t);
    const sent = [];
    b.$wire = { $commit: async () => {}, removeBlock: async (...a) => { sent.push(a); } };
    await b.remove(1, false, '01ABC');
    await b.remove(2);
    assert.deepEqual(sent.map((a) => a.slice(0, 2)), [[1, '01ABC'], [2, null]]);
});

test('a block refused by «Thêm Khối» (the page is full) or lost on the way chooses no block', async (t) => {
    const { b } = liveBuilder(t, { count: 100 });
    b.$wire = { addBlock: async () => null };
    b.sel = null;
    await b.add('hero');
    assert.equal(b.sel, null, 'not the last block, as if it had just gone in');
    b.sel = 3;
    await b.add('hero');
    assert.equal(b.sel, 3, 'the chosen block stays chosen');
    b.$wire = { addBlock: async () => { throw new Error('offline'); } };
    await b.add('hero');
    assert.equal(b.sel, 3);
    assert.equal(b.busy, false);

    // added: the block where it went is chosen, and shown on the next page that holds it
    b.$refs.live.dataset.pbCount = '5';
    b.$wire = { addBlock: async () => 4 };
    await b.add('hero');
    assert.equal(b.sel, 4);
    assert.equal(b.count, 5);
    assert.equal(b.showNext, true);
});

test('the chosen block is shown once, by the first page that holds it, after «Sửa nội dung» or a block added', async (t) => {
    const { b, ready, selects } = liveBuilder(t, { count: 5 });
    await b.start(null, false, { sel: 4 });
    assert.equal(b.sel, 4);
    ready(3); // an older page, without block 4 yet
    assert.deepEqual(selects().at(-1), { i: 4, show: false, over: 0, type: 'select', nonce: 'b'.repeat(32) });
    ready(5);
    assert.equal(selects().at(-1).show, true, 'scrolled to');
    ready(5);
    assert.equal(selects().at(-1).show, false, 'once: the member’s own scroll is kept after');

    b.close(false);
    assert.equal(b.showNext, false);
});

test('at 1023px and below «Sửa nội dung» opens the panel with the block’s form, «Thêm khối» the one with the blocks', async (t) => {
    const narrow = liveBuilder(t, { narrow: true });
    await narrow.b.start(null, false, { sel: 1 });
    assert.equal(narrow.b.drawer, 'right');
    assert.equal(narrow.doc.activeElement.name, 'rightClose', 'its close button takes the focus');
    narrow.b.close(false);
    await narrow.b.start(null, false, { tab: 'lib' });
    assert.equal(narrow.b.drawer, 'left');
    assert.equal(narrow.doc.activeElement.name, 'leftClose');
    narrow.b.close(false);
    await narrow.b.start(null, false);
    assert.equal(narrow.b.drawer, null, 'opened by itself: no panel');
});

test('on a wide screen the panels are there already: no drawer opens', async (t) => {
    const wide = liveBuilder(t);
    await wide.b.start(null, false, { sel: 1 });
    assert.equal(wide.b.drawer, null);
    assert.equal(wide.doc.activeElement.name, 'h1fo');
});

test('the focus a block going in left for the next page is not taken back once the member is elsewhere', (t) => {
    const { b, doc, el, ready, focuses } = liveBuilder(t);
    b.open = true;
    const placed = () => {
        b.refocus = { i: 1, ins: false };
    };

    // nothing touched since: the page drawn next has the focus on the block
    placed();
    doc.activeElement = doc.body;
    ready();
    assert.deepEqual(focuses().map((m) => m.i), [1]);

    // typing in the panel: dropped, the keys stay in the field
    placed();
    b.typed();
    ready();
    assert.equal(focuses().length, 1);

    // the focus went into a panel (a click on a field)
    placed();
    const field = el('field', { closest: (s) => (s === '#pb-left, #pb-right' ? {} : null) });
    b.focusIn({ target: field });
    ready();
    assert.equal(focuses().length, 1);

    // the focus is in a field when the page arrives, without a key yet
    placed();
    doc.activeElement = field;
    ready();
    assert.equal(focuses().length, 1);
    assert.equal(doc.activeElement, field, 'the field keeps it');

    // a failed load, or the builder closed: dropped, no later page takes it
    placed();
    b.failed(429, 5);
    doc.activeElement = doc.body;
    ready();
    assert.equal(focuses().length, 1);
    placed();
    b.close(false);
    b.open = true;
    ready();
    assert.equal(focuses().length, 1);
});

test('«Ẩn / hiện với khách» sends the state wanted once, keeps the block chosen and the focus on its button', async (t) => {
    const { b, doc, el } = liveBuilder(t);
    const barHide = el('barHide');
    b.$refs.bar = { querySelector: (s) => (s === '[data-pb-bar-hide]' ? barHide : null), contains: () => false };
    b.$refs.hid = { dataset: { pbHiddenAt: '[1]', pbSharedAt: '[1,2]', pbSay: 'Đã ẩn' } };
    b.$refs.live.dataset.pbNames = '["A","B","C","D"]';
    b.readNames();
    assert.deepEqual([0, 1, 2].map((i) => b.isHidden(i)), [false, true, false]);
    assert.deepEqual([0, 1, 2, null].map((i) => b.canHide(i)), [true, true, false, false], 'not for a shared block’s place, unless it is hidden');

    const calls = [];
    let answer;
    b.sel = 0;
    b.$wire = { hideBlock: (i, off) => { calls.push([i, off]); doc.activeElement = doc.body; return new Promise((r) => { answer = r; }); } };
    doc.activeElement = barHide;
    const first = b.hide(0, true, true);
    const second = b.hide(0, true, true);
    await second;
    while (!answer) {
        await Promise.resolve();
    }
    answer();
    await first;
    assert.deepEqual(calls, [[0, true]], 'a second press while the first is out does nothing');
    assert.equal(b.sel, 0);
    assert.equal(b.busy, false);
    assert.equal(doc.activeElement, barHide);

    await b.hide(null, true);
    assert.equal(calls.length, 1, 'no block chosen: nothing');

    // a broken list from the server hides nothing
    b.$refs.hid = { dataset: { pbHiddenAt: '{"a":1' } };
    b.readNames();
    assert.equal(b.isHidden(1), false);
});

test('a call that fails while hiding a block is said, and the builder goes on', async (t) => {
    const { b } = liveBuilder(t);
    const said = [];
    b.lost = (err) => said.push(err.status);
    b.$wire = { hideBlock: async () => { throw Object.assign(new Error('x'), { status: 419 }); } };
    await b.hide(0, true);
    assert.deepEqual(said, [419]);
    assert.equal(b.busy, false);
});

test('«Nhân bản» gives the focus back to the button pressed, which was disabled while the copy was made', async (t) => {
    const { b, doc, el } = liveBuilder(t);
    const barDup = el('barDup');
    const railDup = el('railDup', { closest: (q) => (q === '.pb-row' ? {} : null) });
    b.$refs.bar = { querySelector: (s) => (s === '[data-pb-bar-dup]' ? barDup : null), contains: () => false };
    b.$root = { querySelector: (s) => (s === '[data-pb-dup="1"]' ? railDup : null) };
    b.$refs.live.dataset.pbCount = '4';
    b.$wire = { duplicateBlock: async (i) => { doc.activeElement = doc.body; return i + 1; } };
    doc.activeElement = barDup;
    await b.dup(1, true);
    assert.equal(doc.activeElement, barDup);
    assert.equal(b.sel, 2);

    // refused (the page is full): the focus comes back all the same
    b.$wire = { duplicateBlock: async () => { doc.activeElement = doc.body; return null; } };
    doc.activeElement = railDup;
    await b.dup(1);
    assert.equal(doc.activeElement, railDup);

    // the member went on meanwhile: left there
    const other = el('other');
    b.$wire = { duplicateBlock: async () => { doc.activeElement = other; return 2; } };
    doc.activeElement = railDup;
    await b.dup(1);
    assert.equal(doc.activeElement, other);
});

test('a key held down acts once: Delete takes one block and Ctrl+D makes one copy, in the builder and from the page', async (t) => {
    const { b } = undoRig(t);
    b.open = true;
    const dom = new JSDOM('<div id="ov" role="dialog"><ol><li class="pb-row"><button data-pb-pick="1" id="p">B</button></li></ol><div id="bar"><button id="bb">x</button></div><button id="other">x</button></div>');
    const d = dom.window.document;
    globalThis.Element = dom.window.Element;
    t.after(() => delete globalThis.Element);
    b.$refs = { ov: d.getElementById('ov'), bar: d.getElementById('bar') };
    const did = [];
    b.step = (dir) => did.push(['step', dir]);
    b.dup = (i) => did.push(['dup', i]);
    b.remove = (i, fromBar) => did.push(['remove', i, fromBar]);
    const press = (id, key, mods = {}) => {
        const e = new dom.window.KeyboardEvent('keydown', { key, cancelable: true, ...mods });
        Object.defineProperty(e, 'target', { value: d.getElementById(id) });
        b.key(e);

        return e.defaultPrevented;
    };
    b.sel = 1;
    press('p', 'Delete');
    assert.equal(press('p', 'Delete', { repeat: true }), true, 'the repeat is used up, not passed on');
    press('p', 'Backspace', { repeat: true });
    press('bb', 'Delete', { repeat: true });
    press('other', 'd', { ctrlKey: true });
    assert.equal(press('other', 'd', { ctrlKey: true, repeat: true }), true, 'the browser\'s own Ctrl+D is kept off too');
    press('other', 'z', { ctrlKey: true, repeat: true });
    assert.deepEqual(did, [['remove', 1, false], ['dup', 1], ['step', -1]], 'one delete, one copy; a held Ctrl+Z goes on stepping back');
    // a step refused (or its call lost): the repeats stop sending it; a new press tries again
    b.stepStuck = true;
    assert.equal(press('other', 'z', { ctrlKey: true, repeat: true }), true);
    press('other', 'y', { ctrlKey: true, repeat: true });
    assert.equal(did.length, 3, 'no step for a repeat after a refusal');
    press('other', 'z', { ctrlKey: true });
    assert.deepEqual(did.at(-1), ['step', -1]);

    // the page in the frame sends nothing for a repeat of Delete or Ctrl+D
    const { w, sent, tell, layer, doc } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    const keys = () => sent.filter((x) => x.m.type === 'key').map(({ m }) => [m.key, m.i ?? null]);
    const send = (target, key, mods = {}) => {
        const e = new w.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...mods });
        target.dispatchEvent(e);

        return e.defaultPrevented;
    };
    const pick = layer().querySelector('.pbx-pick[data-i="1"]');
    send(pick, 'Delete');
    assert.equal(send(pick, 'Delete', { repeat: true }), true);
    send(pick, 'Backspace', { repeat: true });
    send(doc.body, 'd', { ctrlKey: true });
    send(doc.body, 'd', { ctrlKey: true, repeat: true });
    send(doc.body, 'z', { ctrlKey: true, repeat: true });
    assert.deepEqual(keys(), [['Delete', 1], ['d', null], ['z', null]]);
    assert.equal(sent.filter((x) => x.m.type === 'key').at(-1).m.repeat, true, 'a held Ctrl+Z is said to be held');
});

test('with the focus dropped on the page\'s body the builder\'s keys still act; a key in another part of the page is not the builder\'s', (t) => {
    const { b } = undoRig(t);
    b.open = true;
    const dom = new JSDOM('<body><div id="ov" role="dialog" tabindex="-1"><button id="first">a</button><button id="last">b</button></div><div role="dialog" id="pick"><input id="q"><button id="pb">x</button></div></body>');
    const d = dom.window.document;
    globalThis.Element = dom.window.Element;
    globalThis.document = d;
    t.after(() => delete globalThis.Element);
    const ov = d.getElementById('ov');
    b.$refs = { ov };
    b.stops = () => [d.getElementById('first'), d.getElementById('last')];
    const did = [];
    b.step = (dir) => did.push(['step', dir]);
    b.escape = () => did.push(['escape']);
    const press = (target, key, mods = {}) => {
        const e = new dom.window.KeyboardEvent('keydown', { key, cancelable: true, ...mods });
        Object.defineProperty(e, 'target', { value: target });
        b.key(e);

        return e.defaultPrevented;
    };
    assert.equal(press(d.body, 'z', { ctrlKey: true }), true, 'Ctrl+Z right after «Thêm Khối», the button off and the focus gone');
    press(d.documentElement, 'y', { ctrlKey: true });
    press(d.body, 'Escape');
    assert.deepEqual(did, [['step', -1], ['step', 1], ['escape']]);

    // a picker over the builder, outside its layer (a library opened from a field): its keys are its own
    press(d.getElementById('pb'), 'z', { ctrlKey: true });
    press(d.getElementById('pb'), 'Escape');
    assert.equal(press(d.getElementById('pb'), 'Tab'), false);
    assert.equal(did.length, 3);

    // Tab from the body, or from the layer itself, goes into the layer; Shift+Tab to its last stop
    d.body.focus();
    assert.equal(press(d.body, 'Tab'), true);
    assert.equal(d.activeElement.id, 'first');
    ov.focus();
    assert.equal(d.activeElement, ov);
    assert.equal(press(ov, 'Tab', { shiftKey: true }), true);
    assert.equal(d.activeElement.id, 'last');
    // and still round at the ends
    assert.equal(press(d.activeElement, 'Tab'), true);
    assert.equal(d.activeElement.id, 'first');

    // a modal open over the builder (the shared-block picker, an x-trap dialog outside the layer) with the
    // focus dropped on the body: the key is that dialog's, the layout behind it stays as it is
    const modal = d.createElement('div');
    modal.setAttribute('aria-modal', 'true');
    d.body.append(modal);
    globalThis.window.getComputedStyle = dom.window.getComputedStyle.bind(dom.window);
    modal.getClientRects = () => [{}];
    const before = did.length;
    assert.equal(press(d.body, 'z', { ctrlKey: true }), false);
    press(d.body, 'Escape');
    assert.equal(did.length, before, 'nothing done behind the dialog');
    modal.getClientRects = () => [];
    // the builder's own layer is a modal too: it never counts as one open over the builder
    b.$refs.ov.setAttribute('aria-modal', 'true');
    b.$refs.ov.getClientRects = () => [{}];
    press(d.body, 'z', { ctrlKey: true });
    assert.deepEqual(did.at(-1), ['step', -1], 'once it is closed the keys are the builder\'s again');
    modal.remove();

    b.open = false;
    const atClose = did.length;
    press(d.body, 'z', { ctrlKey: true });
    assert.equal(did.length, atClose, 'closed: nothing');
});

test('after «Thêm Khối», «Nhân bản» by Ctrl+D or a step, the focus is never left on the page\'s body', async (t) => {
    const { b, doc, el } = liveBuilder(t, { count: 3 });
    const ov = el('ov', { contains: (x) => x !== doc.body });
    b.$refs.ov = ov;
    const rows = {};
    b.$root = { querySelector: (q) => rows[q] ?? null };

    // «Thêm Khối»: its button is off while the block goes in (the browser drops the focus): back on it
    const addBtn = el('addBtn');
    doc.activeElement = addBtn;
    b.$wire = { addBlock: async () => { doc.activeElement = doc.body; b.$refs.live.dataset.pbCount = '4'; return 3; } };
    await b.add('hero');
    assert.equal(doc.activeElement, addBtn);

    // its button gone meanwhile: the row of the block that went in; no row in view: the layer
    rows['[data-pb-pick="4"]'] = el('row4');
    b.$wire = { addBlock: async () => { doc.activeElement = doc.body; addBtn.isConnected = false; b.$refs.live.dataset.pbCount = '5'; return 4; } };
    doc.activeElement = addBtn;
    await b.add('hero');
    assert.equal(doc.activeElement.name, 'row4');
    b.$wire = { addBlock: async () => { doc.activeElement = doc.body; return null; } };
    b.sel = null;
    doc.activeElement = addBtn;
    await b.add('hero');
    assert.equal(doc.activeElement, ov);

    // the member went elsewhere meanwhile: left there
    const other = el('other');
    b.$wire = { addBlock: async () => { doc.activeElement = other; return 3; } };
    await b.add('hero');
    assert.equal(doc.activeElement, other);

    // Ctrl+D with the focus on the page's body (the rail's button not in view): the copy's row
    rows['[data-pb-pick="2"]'] = el('row2');
    b.$wire = { duplicateBlock: async () => 2 };
    doc.activeElement = doc.body;
    await b.dup(1);
    assert.equal(doc.activeElement.name, 'row2');
});

test('a step that takes away the row with the focus gives it to the chosen row or the layer, and a screen reader hears it went', async (t) => {
    const { b } = undoRig(t);
    const body = { tagName: 'BODY' };
    document.body = body;
    window.getComputedStyle = () => ({ visibility: 'visible' });
    const el = (name) => ({ name, isConnected: true, disabled: false, focus() { document.activeElement = this; }, getClientRects: () => [{}], closest: () => null });
    const ov = el('ov');
    ov.contains = (x) => x !== body;
    b.$refs = { ov };
    const rows = {};
    b.$root = { querySelector: (q) => rows[q] ?? null };
    b.sel = 1;
    await b.dup(1); // the copy is chosen: block 2
    assert.equal(b.sel, 2);
    const row2 = el('row2');
    row2.focus();
    const restore = b.$wire.restoreLayout;
    b.$wire.restoreLayout = async (...a) => {
        // the row with the focus leaves the page: the browser puts the focus on the body
        row2.isConnected = false;
        document.activeElement = body;

        return restore(...a);
    };
    assert.equal(await b.step(-1), true);
    assert.equal(b.said, 'UNDONE');
    assert.equal(b.sel, null, 'none was chosen then');
    assert.equal(document.activeElement, ov, 'no row of it in view: the layer, where Ctrl+Shift+Z and Tab still work');

    // a click on an empty part of the builder (Safari focuses no button on a click): the focus on the body
    rows[`[data-pb-pick="${b.hist.future.at(-1).sel}"]`] = el('chosenRow');
    document.activeElement = body;
    b.$wire.restoreLayout = restore;
    assert.equal(await b.step(1), true);
    assert.equal(b.said, 'REDONE');
    assert.equal(b.sel, b.hist.now.sel);
    assert.equal(document.activeElement.name, 'chosenRow', 'the row of the block chosen then');
});

test('a step or a delete whose call did not come back says so in plain words; a redo says redo', async (t) => {
    const { b } = undoRig(t);
    await b.remove(0);
    const restore = b.$wire.restoreLayout;
    const fail = (status) => {
        b.$wire.restoreLayout = async () => {
            throw { status, body: null, json: null, errors: null };
        };
    };
    for (const [status, text] of [[null, 'LOST'], [419, 'E419'], [403, 'E403'], [500, 'ERROR'], [413, 'ERROR']]) {
        fail(status);
        assert.equal(await b.step(-1), false);
        assert.deepEqual([b.toast.text, b.toast.tone], [text, 'error'], `status ${status}`);
        assert.equal(b.canUndo(), true, 'the history stays');
        assert.equal(b.said, '', 'nothing said as done');
        assert.equal(b.stepStuck, true, 'a held key stops sending the step');
    }
    b.$wire.restoreLayout = restore;
    assert.equal(await b.step(-1), true);
    assert.equal(b.stepStuck, false, 'a step that went frees the held key again');
    await b.remove(0);
    b.$wire.restoreLayout = async () => null;
    assert.equal(await b.step(-1), false);
    assert.equal(b.stepStuck, true, 'refused by the editor: a held key stops too');
    b.$wire.restoreLayout = restore;
    assert.equal(await b.step(-1), true);
    assert.equal(b.stepStuck, false);

    // refused because the page changed meanwhile (another change landed first): a redo says it could not
    // be redone, an undo that it could not be undone
    b.$wire.restoreLayout = async () => {
        b.$wire.blocks = [...b.$wire.blocks, { type: 'faq', props: {} }];
        b.$wire.layoutVersion++;

        return null;
    };
    assert.equal(await b.step(1), false);
    assert.equal(b.toast.text, 'RSTALE');
    assert.equal(await b.step(-1), false);
    assert.equal(b.toast.text, 'STALE');
    // a layout the editor does not take: the same words both ways (they name no direction)
    b.$wire.restoreLayout = async () => null;
    assert.equal(await b.step(-1), false);
    assert.equal(b.toast.text, 'REFUSED');

    // a delete lost on the way says so, and nothing is taken back by a «Hoàn tác» that is not there
    b.$wire.removeBlock = async () => {
        throw { status: null };
    };
    b.toast = null;
    await b.remove(0);
    assert.deepEqual([b.toast.text, b.toast.undo ?? false], ['LOST', false]);
});

// A load posted into a frame that already holds a page is a step of the tab's history in Chrome, so the
// builder's «Thu nhỏ» (history.back) walked the frame back to a posted page («Confirm Form Resubmission»)
// and left the address on ?builder=1. Each load now goes into a frame put back in its place.
test('a frame put back in its place keeps its element, name and position, with a new window', () => {
    const dom = new JSDOM('<div id="box"><iframe name="pb-frame-a" id="a"></iframe><iframe name="pb-frame-b" id="b"></iframe></div>');
    const { document } = dom.window;
    const a = document.getElementById('a');
    const was = a.contentWindow;
    const win = freshFrame(a);
    assert.equal(document.getElementById('a'), a, 'the same element');
    assert.deepEqual(Array.from(document.getElementById('box').children, (el) => el.id), ['a', 'b'], 'in the same place');
    assert.equal(a.name, 'pb-frame-a');
    assert.ok(win, 'it has a window');
    assert.notEqual(win, was, 'a new one: the old page and its history steps are gone');
    assert.equal(win, a.contentWindow);
    const b = document.getElementById('b');
    freshFrame(b);
    assert.deepEqual(Array.from(document.getElementById('box').children, (el) => el.id), ['a', 'b'], 'the last child stays last');
    dom.window.close();
});

/** A «Mã trang» part inside a stand-in builder (the builder's code, toast, flush, closeCode and lost). */
function codePart(wire) {
    const part = pageCode({ say: { count: ':n đoạn', copied: 'COPIED', copy_fail: 'BLOCKED', call_err: 'CALL' } });
    Object.assign(part, {
        code: true,
        toast: null,
        toastSeq: 0,
        closed: 0,
        flushed: 0,
        $refs: {},
        $nextTick: (f) => f(),
        $wire: wire,
        flush: async () => {
            part.flushed++;
        },
        closeCode() {
            this.code = false;
            this.closed++;
        },
        lost() {
            this.toast = { text: 'LOST', tone: 'error' };
        },
    });

    return part;
}

test('«Mã trang» reads the text afresh after the fields still being sent, and says when it cannot', async () => {
    let n = 0;
    const part = codePart({ pageCode: async () => (n++ === 0 ? { text: 'T', segments: 3, data: null } : Promise.reject(new Error('lost'))) });
    await part.load();
    assert.equal(part.flushed, 1);
    assert.equal(part.state, 'ready');
    assert.equal(part.text, 'T');
    assert.equal(part.countText(), '3 đoạn');
    assert.equal(part.data, null, 'no technical tab without data');
    await part.load();
    assert.equal(part.state, 'error');
});

test('«Mã trang» checks a paste once typing stops and keeps only the newest answer', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const asked = [];
    const answers = [];
    const part = codePart({ checkPageCode: (text) => new Promise((go) => { asked.push(text); answers.push(go); }) });

    part.paste = 'a';
    part.typedPaste();
    part.paste = 'ab';
    part.typedPaste();
    assert.equal(part.checking, true);
    t.mock.timers.tick(CODE_WAIT);
    assert.deepEqual(asked, ['ab'], 'one call for the last text');
    part.paste = 'abc';
    part.typedPaste();
    t.mock.timers.tick(CODE_WAIT);
    answers[0]({ ok: true, tone: 'ok', lines: ['OLD'] });
    await Promise.resolve();
    assert.equal(part.report, null, 'an older answer is dropped');
    answers[1]({ ok: false, tone: 'error', lines: ['NO'] });
    await new Promise((go) => setImmediate(go));
    assert.deepEqual(part.report.lines, ['NO']);
    assert.equal(part.canApply(), false, 'an error blocks «Áp dụng»');

    part.paste = '   ';
    part.typedPaste();
    assert.equal(part.report, null);
    assert.equal(part.checking, false);
});

test('«Áp dụng» sends the paste, then empties the box and closes the drawer; a refusal stays with its words', async () => {
    const sent = [];
    let answer = { ok: true, tone: 'ok', lines: ['OK'] };
    const part = codePart({ applyPageCode: async (text) => (sent.push(text), answer) });
    part.paste = '[#a.b] x';
    part.report = { ok: true, tone: 'ok', lines: ['OK'] };
    await part.apply();
    assert.deepEqual(sent, ['[#a.b] x']);
    assert.equal(part.paste, '');
    assert.equal(part.closed, 1);

    answer = { ok: false, tone: 'error', lines: ['GONE'] };
    part.paste = '[#a.b] y';
    part.report = { ok: true, tone: 'ok', lines: ['OK'] };
    await part.apply();
    assert.equal(part.closed, 1);
    assert.deepEqual(part.report.lines, ['GONE']);
    assert.equal(part.paste, '[#a.b] y');
});

test('«Sao chép» says when the browser blocks the clipboard and selects the text instead', async () => {
    const part = codePart({});
    let selected = false;
    part.$refs.out = { focus() {}, select() { selected = true; } };
    part.text = 'T';
    const had = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', { value: { clipboard: { writeText: async () => { throw new Error('denied'); } } }, configurable: true });
    try {
        await part.copy();
    } finally {
        if (had) {
            Object.defineProperty(globalThis, 'navigator', had);
        }
    }
    assert.equal(part.toast.text, 'BLOCKED');
    assert.equal(part.toast.tone, 'error');
    assert.equal(selected, true);
});

// A click on the page also marks the field that holds what was clicked (board 27).
const field = (value, src = '') => ({ value, src });

test('the field for what was clicked: the exact words first, then the words held once HTML and spacing are set aside', () => {
    const fields = [field('Dịch vụ của chúng tôi'), field('Dịch vụ'), field('<p>Chúng tôi <strong>làm</strong>\n web</p>')];
    assert.equal(matchField(fields, { text: '  Dịch vụ ', img: '' }), 1, 'exact (trimmed) beats a longer value holding it');
    assert.equal(matchField(fields, { text: 'Chúng tôi làm web', img: '' }), 2, 'HTML stripped');
    assert.equal(matchField(fields, { text: 'làm web', img: '' }), 2, 'held inside a value');
    assert.equal(matchField([field('Xem'), field('Xem thêm')], { text: 'Xem thêm chi tiết', img: '' }), 1,
        'words that hold a value: the value that covers most of them');
    assert.equal(matchField([field('Đọc'), field('ab')], { text: 'ab cd', img: '' }), -1, 'a value under 3 characters is never found inside the words');
    assert.equal(matchField([field('Giới thiệu')], { text: 'Liên hệ', img: '' }), -1, 'no match: nothing (never a guess)');
    assert.equal(matchField([field('ab cd')], { text: 'b', img: '' }), -1, 'words under 3 characters are found only exactly');
    assert.equal(matchField([], { text: 'x', img: '' }), -1);
    assert.equal(matchField([field('Tom & Jerry')], { text: 'Tom & Jerry', img: '' }), 0);
    assert.equal(matchField([field('Tom &amp; Jerry, ngày')], { text: 'Tom & Jerry', img: '' }), 0, 'entities read as their characters');
});

test('the field for what was clicked: the shortest value holding the words wins; a picture by its file name', () => {
    const fields = [field('Thiết kế website chuyên nghiệp cho doanh nghiệp'), field('Thiết kế website chuyên nghiệp'), field('website chuyên nghiệp nhé')];
    assert.equal(matchField(fields, { text: 'website chuyên', img: '' }), 2, 'shortest');
    const pics = [field('', '/m/abc/hero-111111111111.webp?w=320'), field('', '/m/abc/team-222222222222.webp?w=320')];
    assert.equal(matchField(pics, { text: '', img: 'team-222222222222.webp' }), 1);
    assert.equal(matchField(pics, { text: '', img: 'other-3.webp' }), -1);
    assert.equal(matchField([field('Đội ngũ'), ...pics], { text: '', img: 'hero-111111111111.webp' }), 1, 'words are not looked at for a picture');
});

test('a hint is believed only as words or a file name of bounded length; a bad one is dropped, the choice kept', () => {
    assert.deepEqual(fieldHint({ text: 'Xin chào', img: '' }), { text: 'Xin chào', img: '' });
    assert.deepEqual(fieldHint({ img: 'a.webp' }), { text: '', img: 'a.webp' });
    for (const bad of [null, 'x', [], { text: 5 }, { text: 'x'.repeat(301) }, { img: 'x'.repeat(201) }, { text: '  ', img: '' }, { text: 'x', img: {} }]) {
        assert.equal(fieldHint(bad), null, JSON.stringify(bad));
    }
    const at = (data) => trusted(msg({ nonce: 'a'.repeat(32), type: 'select', i: 1, kb: false, ...data }), ctx);
    assert.deepEqual(at({ hint: { text: 'Xin chào', img: '' } }).hint, { text: 'Xin chào', img: '' });
    const big = at({ hint: { text: 'x'.repeat(5000), img: '' } });
    assert.deepEqual([big.i, 'hint' in big], [1, false], 'oversize: the block is chosen, no field looked for');
    assert.equal('hint' in at({ hint: { text: ['x'] } }), false, 'not a string');
    assert.equal(trusted(msg({ nonce: 'a'.repeat(32), type: 'select', i: 1, hint: { text: 'Xin chào' } }, { origin: 'https://evil.test' }), ctx), null, 'another origin: nothing');
});

test('the frame says what was under the pointer in the chosen block: the smallest element with words, a picture\'s file name; never from the keyboard', async (t) => {
    const { w, doc, sent, tell, layer } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    // block 1 is at 100..200: a heading over the top half, a picture under it
    const sec = doc.querySelector('[data-pb-i="1"]');
    sec.innerHTML = '<div><h2>  Dịch vụ <em>web</em> </h2><img src="https://cdn.test/m/abc/team-222222222222.webp?w=640"></div>';
    const rect = (el, top, h) => (el.getBoundingClientRect = () => ({ top, left: 0, right: 1000, bottom: top + h, width: 1000, height: h }));
    rect(sec.firstChild, 100, 100);
    rect(sec.querySelector('h2'), 100, 50);
    sec.querySelector('em').getBoundingClientRect = () => ({ top: 110, left: 400, right: 450, bottom: 130, width: 50, height: 20 });
    rect(sec.querySelector('img'), 150, 50);
    const pick = layer().querySelector('.pbx-pick[data-i="1"]');
    const click = (x, y, detail = 1) => pick.dispatchEvent(new w.MouseEvent('click', { bubbles: true, detail, clientX: x, clientY: y }));
    const last = () => sent.filter((s) => s.m.type === 'select').at(-1).m;

    click(100, 120);
    assert.deepEqual(last().hint, { text: 'Dịch vụ web', img: '' }, 'the heading, spacing folded');
    click(420, 120);
    assert.deepEqual(last().hint, { text: 'web', img: '' }, 'the smallest element there');
    click(100, 170);
    assert.deepEqual(last().hint, { text: '', img: 'team-222222222222.webp' });
    pick.click();
    assert.equal('hint' in last(), false, 'a keyboard pick says nothing more');
    assert.equal(last().kb, true);
    click(100, 120);
    assert.notEqual(trusted({ origin: ORIGIN, source: loadingWin, data: { ...last(), nonce: 'b'.repeat(32) } }, { ...ctx, frames: { shown: frames.loading, loading: null } }), null, 'the editor believes it');
});

function panelDom(t) {
    const dom = new JSDOM(`<!doctype html><body><div id="pb-right"><div class="pb-form">
        <label>Tiêu đề <input type="text" wire:model="blocks.1.props.title"></label>
        <label>Mô tả <textarea wire:model.blur="blocks.1.props.text"></textarea></label>
        <label>Ảnh <span data-picker-home><img class="image-prop__preview" src="/m/abc/team-222222222222.webp?w=320"><button type="button" wire:click="openBlockImagePicker('1.props.image')">Chọn</button></span></label>
        <fieldset class="prop-list"><div class="prop-list__item"><label>Nhãn <input type="text" wire:model="blocks.1.props.items.0.label"></label></div></fieldset>
        <label>Khác <input type="text" wire:model="blocks.10.props.title"></label>
        <label>Kiểu <input type="radio" wire:model="blocks.1.props.align" value="Dịch vụ"></label>
    </div></div><button id="out">x</button></body>`, { url: `${ORIGIN}/admin`, pretendToBeVisual: true });
    const w = dom.window;
    const d = w.document;
    d.querySelector('[wire\\:model="blocks.1.props.title"]').value = 'Dịch vụ';
    d.querySelector('textarea').value = '<p>Chúng tôi <b>làm</b> web</p>';
    d.querySelector('[wire\\:model="blocks.1.props.items.0.label"]').value = 'Gói Cơ bản';
    d.querySelector('[wire\\:model="blocks.10.props.title"]').value = 'Dịch vụ';
    const scrolled = [];
    w.Element.prototype.getClientRects = function () {
        return [{}];
    };
    w.Element.prototype.scrollIntoView = function (o) {
        scrolled.push([this.textContent.trim().split(/\s/)[0], o]);
    };
    w.matchMedia = (q) => ({ matches: q.includes('reduce') });
    const names = ['window', 'document', 'Node', 'requestAnimationFrame'];
    for (const name of names) {
        globalThis[name] = name === 'window' ? w : name === 'document' ? d : w[name];
    }
    t.after(() => {
        for (const name of names) {
            delete globalThis[name];
        }
        w.close();
    });

    return { w, d, panel: d.getElementById('pb-right'), scrolled };
}

test('the panel reads block i\'s fields by wire:model only, a picture by its «Chọn ảnh» call', (t) => {
    const { panel } = panelDom(t);
    const fields = fieldsIn(panel, 1);
    assert.deepEqual(fields.map((f) => f.value), ['Dịch vụ', '<p>Chúng tôi <b>làm</b> web</p>', '', 'Gói Cơ bản'],
        'not block 10, not a choice button');
    assert.equal(fields[2].src, '/m/abc/team-222222222222.webp?w=320');
    assert.equal(fields[3].at.className, 'prop-list__item', 'a list\'s field is marked by its item card');
    assert.equal(fields[0].at.tagName, 'LABEL');
});

test('a click on the page marks the field holding it and shows it; the mark goes at a click elsewhere or the next choice', async (t) => {
    const { w, d, panel, scrolled } = panelDom(t);
    const marked = () => Array.from(d.querySelectorAll('.pb-hit')).map((el) => el.textContent.trim().split(/\s/)[0]);

    let at = await markHint(panel, 1, { text: 'Dịch vụ', img: '' });
    assert.deepEqual(marked(), ['Tiêu'], 'block 1\'s field, not block 10\'s');
    assert.deepEqual(scrolled.at(-1), ['Tiêu', { block: 'nearest', behavior: 'auto' }], 'no motion when the system asks for less');

    // a click inside the field keeps it; elsewhere takes it away
    at.querySelector('input').dispatchEvent(new w.Event('pointerdown', { bubbles: true }));
    assert.deepEqual(marked(), ['Tiêu']);
    d.getElementById('out').dispatchEvent(new w.Event('pointerdown', { bubbles: true }));
    assert.deepEqual(marked(), []);

    at = await markHint(panel, 1, { text: 'làm web', img: '' });
    assert.deepEqual(marked(), ['Mô']);
    await markHint(panel, 1, { text: 'Gói Cơ bản', img: '' });
    assert.deepEqual(marked(), ['Nhãn'], 'the next choice moves the mark: one at a time; a list item\'s card');
    await markHint(panel, 1, { text: '', img: 'team-222222222222.webp' });
    assert.deepEqual(marked(), ['Ảnh']);
    assert.equal(await markHint(panel, 1, { text: 'Không có ở đây', img: '' }), null);
    assert.deepEqual(marked(), [], 'no match: nothing marked');
    assert.equal(await markHint(panel, 1, { text: 'Dịch vụ', img: '' }, () => false), null, 'the block was let go meanwhile');
    assert.deepEqual(marked(), []);
    d.getElementById('out').focus();
    await markHint(panel, 1, { text: 'Dịch vụ', img: '' });
    d.querySelector('textarea').focus();
    assert.deepEqual(marked(), [], 'the focus moved elsewhere (the keyboard)');
});

test('the form not drawn yet: the mark waits a few frames for it, then gives up', async (t) => {
    const { w, panel } = panelDom(t);
    let shown = false;
    w.Element.prototype.getClientRects = function () {
        return shown ? [{}] : [];
    };
    const later = markHint(panel, 1, { text: 'Dịch vụ', img: '' });
    await new Promise((r) => w.requestAnimationFrame(() => w.requestAnimationFrame(r)));
    shown = true;
    assert.equal((await later)?.tagName, 'LABEL');
    shown = false;
    assert.equal(await markHint(panel, 1, { text: 'Dịch vụ', img: '' }), null);
});

test('the form still on its way from the server: the mark waits for the redraw that brings it', async (t) => {
    const { w, panel } = panelDom(t);
    const form = panel.firstElementChild;
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: [{ type: 'cta' }, { type: 'hero' }] };
    b.$nextTick = (f) => f();
    b.$refs = {};
    b.forms = { redrawn() {} };
    const frames = (n) => new Promise((r) => (n === 0 ? r() : w.requestAnimationFrame(() => frames(n - 1).then(r))));
    let chosen = true;
    for (const left of [false, true]) {
        form.remove();
        const later = markHint(panel, 1, { text: 'Dịch vụ', img: '' }, () => chosen);
        await frames(40);
        b.changed();
        await frames(40);
        assert.equal(w.document.querySelector('.pb-hit'), null, 'a redraw without the form: it waits on');
        panel.append(form);
        chosen = !left;
        b.changed();
        assert.equal((await later)?.tagName ?? null, left ? null : 'LABEL', left ? 'another block is chosen by then' : 'its form came');
    }
});

test('a press on words or a picture of the chosen block keeps it chosen; one on a bare part lets it go', async (t) => {
    const { w } = panelDom(t);
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: [{ type: 'cta' }, { type: 'hero' }] };
    b.$nextTick = (f) => f();
    b.$refs = {};
    const win = {};
    const nonce = 'n'.repeat(32);
    b.count = 2;
    b.shown = 'a';
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const click = (hint) => b.message({ origin: ORIGIN, source: win, data: { type: 'select', nonce, i: 1, kb: false, ...(hint && { hint }) } });
    const seen = [{ text: 'Dịch vụ', img: '' }, { text: 'Dịch vụ', img: '' }, { text: '', img: 'team-222222222222.webp' }, null, null].map((hint) => {
        click(hint);

        return b.sel;
    });
    assert.deepEqual(seen, [1, 1, 1, null, 1]);
    await new Promise((r) => w.requestAnimationFrame(r));
});

test('the builder marks a field for a pointer\'s click on the page only; a keyboard pick keeps its focus and marks nothing', async (t) => {
    const { w, d } = panelDom(t);
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: [{ type: 'cta' }, { type: 'hero' }] };
    b.$nextTick = (f) => f();
    b.$refs = {};
    const win = {};
    const nonce = 'n'.repeat(32);
    b.count = 2;
    b.shown = 'a';
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const click = (data) => b.message({ origin: ORIGIN, source: win, data: { type: 'select', nonce, ...data } });
    const frame = () => new Promise((r) => w.requestAnimationFrame(r));
    const marked = () => d.querySelectorAll('.pb-hit').length;

    click({ i: 1, kb: false, hint: { text: 'Dịch vụ', img: '' } });
    assert.equal(b.sel, 1);
    await frame();
    assert.equal(marked(), 1);
    click({ i: 0, kb: true, hint: { text: 'Dịch vụ', img: '' } });
    await frame();
    assert.deepEqual([b.sel, marked()], [0, 0], 'from the keyboard: chosen, nothing marked');
    click({ i: 1, kb: false, hint: { text: 'x'.repeat(301), img: '' } });
    await frame();
    assert.deepEqual([b.sel, marked()], [1, 0], 'a hint too long: chosen, nothing marked');
});

// The panel's fields in board 27's groups (FieldGroups.php + bsFieldGroups).
test('field groups: the first opens at the start; a member\'s toggles stay until a click on the page opens only one', () => {
    const g = fieldGroups('text');
    assert.deepEqual([g.isOpen('text'), g.isOpen('btn')], [true, false]);
    g.toggle('btn');
    g.toggle('text');
    assert.deepEqual([g.isOpen('text'), g.isOpen('btn')], [false, true], 'each group on its own');
    g.toggle('media');
    assert.deepEqual([g.isOpen('btn'), g.isOpen('media')], [true, true], 'several may be open');
    g.only('media');
    assert.deepEqual([g.isOpen('text'), g.isOpen('btn'), g.isOpen('media')], [false, false, true]);
    g.only(null);
    assert.deepEqual([g.isOpen('text'), g.isOpen('media')], [true, false], 'no field: the first again');
});

function groupsDom(t) {
    const dom = new JSDOM(`<!doctype html><body><div id="pb-right"><div class="pb-form"><div class="block-props" data-pb-groups="1">
        <div class="pb-grp" data-pb-grp="text"><button type="button" aria-controls="g-text">Chữ</button><div id="g-text">
            <label>Tiêu đề <input type="text" wire:model="blocks.1.props.heading"></label></div></div>
        <div class="pb-grp" data-pb-grp="btn"><button type="button" aria-controls="g-btn">Nút bấm</button><div id="g-btn" style="display: none">
            <label>Chữ trên nút <input type="text" wire:model="blocks.1.props.cta_label"></label></div></div>
    </div></div></div><button id="out">x</button></body>`, { url: `${ORIGIN}/admin`, pretendToBeVisual: true });
    const w = dom.window;
    const d = w.document;
    d.querySelector('[wire\\:model="blocks.1.props.heading"]').value = 'Gia công cơ khí chính xác';
    d.querySelector('[wire\\:model="blocks.1.props.cta_label"]').value = 'Nhận báo giá';
    // shown = not inside an element hidden with display: none (as Alpine's x-show hides a group)
    w.Element.prototype.getClientRects = function () {
        return this.closest('[style*="display: none"]') ? [] : [{}];
    };
    const scrolled = [];
    w.Element.prototype.scrollIntoView = function () {
        scrolled.push(this.textContent.trim());
    };
    w.matchMedia = () => ({ matches: false });
    const box = d.querySelector('[data-pb-groups]');
    // bsFieldGroups on the box, drawing x-show by hand
    const g = fieldGroups('text');
    const draw = () => d.querySelectorAll('[data-pb-grp]').forEach((el) => {
        el.lastElementChild.style.display = g.isOpen(el.dataset.pbGrp) ? '' : 'none';
    });
    box.addEventListener('pb-grp', (e) => {
        g.only(e.detail);
        draw();
    });
    const names = ['window', 'document', 'Node', 'requestAnimationFrame'];
    for (const name of names) {
        globalThis[name] = name === 'window' ? w : name === 'document' ? d : w[name];
    }
    t.after(() => {
        for (const name of names) {
            delete globalThis[name];
        }
        w.close();
    });

    return { d, panel: d.getElementById('pb-right'), g, draw, scrolled };
}

test('a click on the page opens the group of the field it marks, closes the others, then shows the field', async (t) => {
    const { d, panel, g, scrolled } = groupsDom(t);
    const at = await markHint(panel, 1, { text: 'Nhận báo giá', img: '' });
    assert.equal(at?.textContent.trim(), 'Chữ trên nút');
    assert.deepEqual([g.isOpen('btn'), g.isOpen('text')], [true, false]);
    assert.equal(d.getElementById('g-btn').style.display, '', 'the group shows');
    assert.deepEqual(scrolled, ['Chữ trên nút'], 'scrolled to once its group shows');
    assert.ok(at.classList.contains('pb-hit'));
});

test('a member\'s own toggle is kept until the next click on the page; a click with no field opens the first group only', async (t) => {
    const { panel, g, draw } = groupsDom(t);
    g.toggle('btn');
    draw();
    assert.deepEqual([g.isOpen('text'), g.isOpen('btn')], [true, true], 'kept: nothing on the page was clicked');
    assert.equal(await markHint(panel, 1, { text: 'Không có ở đây', img: '' }), null);
    assert.deepEqual([g.isOpen('text'), g.isOpen('btn')], [true, false]);
    g.toggle('text');
    g.toggle('btn');
    draw();
    assert.equal(await markHint(panel, 1, null), null, 'a click with no hint');
    assert.deepEqual([g.isOpen('text'), g.isOpen('btn')], [true, false]);
    assert.equal((await markHint(panel, 1, { text: 'Gia công cơ khí chính xác', img: '' }))?.textContent.trim(), 'Tiêu đề');
    assert.deepEqual([g.isOpen('text'), g.isOpen('btn')], [true, false]);
});

// «Soạn thảo»: the builder's side of the writing areas (proseAreas itself needs Jodit and a browser)
function proseRig(t) {
    globalThis.window = { location: { origin: ORIGIN } };
    globalThis.document = { activeElement: null, dispatchEvent: () => {} };
    t.after(() => {
        delete globalThis.window;
        delete globalThis.document;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    const log = [];
    const pv = {
        sync: () => log.push('sync'),
        flush: () => log.push('flush'),
        destroy: () => log.push('destroy'),
        focus: (i) => log.push(['focus', i]),
    };
    b.$nextTick = (f) => f();
    b.$refs = { prose: {}, h1fo: { focus: () => log.push('h1fo') } };
    b.$root = { querySelector: () => null };
    b.$wire = { $commit: async () => log.push('commit') };
    b.liveCount = () => 3;
    b.fitFrame = () => {};
    b.load = () => log.push('load');
    b.pvWait = Promise.resolve(pv);
    b.closeDrawer = () => {};

    return { b, log, pv };
}

test('«Soạn thảo» opens on the writing areas with the caret in the block asked, and closes sending what was written first', async (t) => {
    const { b, log, pv } = proseRig(t);
    await b.openProse(1);
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(b.writing, true);
    assert.equal(b.pv, pv);
    assert.deepEqual(log.filter((x) => Array.isArray(x)), [['focus', 1]]);

    log.length = 0;
    await b.pvSync();
    assert.deepEqual(log, ['sync'], 'a second sync follows the cards the editor drew');

    log.length = 0;
    await b.closeProse(2);
    assert.equal(b.writing, false);
    assert.equal(b.pv, null);
    assert.ok(log.indexOf('flush') < log.indexOf('destroy'), 'the areas are flushed before they go');
    assert.equal(b.sel, 2);
    assert.equal(b.showNext, true);
});

test('«Soạn thảo» is not opened twice, and a close with nothing open does nothing', async (t) => {
    const { b, log } = proseRig(t);
    await b.openProse(0);
    const was = b.pv;
    await b.openProse(0);
    assert.equal(b.pv, was);
    b.writing = false;
    log.length = 0;
    await b.closeProse();
    assert.deepEqual(log, []);
});

test('leaving the builder while «Soạn thảo» is open flushes and destroys the writing areas', async (t) => {
    const { b, log } = proseRig(t);
    await b.openProse(0);
    log.length = 0;
    globalThis.window.removeEventListener = () => {};
    globalThis.document.documentElement = { classList: { remove: () => {} } };
    const asks = [];
    b.pace = { stop: () => log.push('stop'), ask: (ms) => asks.push(ms) };
    // the last flush fires the field's input, as a writing area with unsent text does
    b.pv.flush = () => {
        log.push('flush');
        b.typed({ target: { closest: () => null } });
    };
    b.open = true;
    b.destroy();
    assert.deepEqual(log, ['flush', 'destroy', 'stop']);
    assert.equal(b.open, false);
    assert.deepEqual(asks, []);
    assert.equal(b.writing, false);
    assert.equal(b.pv, null);
});

test('a writing area that finished loading after «Soạn thảo» closed is destroyed, not kept', async (t) => {
    const { b, log } = proseRig(t);
    b.writing = true;
    const p = b.pvSync();
    b.writing = false;
    await p;
    assert.equal(b.pv ?? null, null);
    assert.deepEqual(log, ['destroy']);
});

test('typing in a writing area of «Soạn thảo» sends nothing and marks nothing; elsewhere it does', (t) => {
    const { b } = proseRig(t);
    const asks = [];
    b.pace = { ask: (ms) => asks.push(ms) };
    b.open = true;
    b.writing = true;
    const inArea = { target: { closest: (s) => (s === '[data-pv-area]' ? {} : null) } };
    b.dirty = false;
    b.typed(inArea);
    assert.equal(b.dirty, false);
    assert.deepEqual(asks, []);

    const field = { target: { closest: () => null } };
    b.typed(field);
    assert.equal(b.dirty, true);
    assert.deepEqual(asks, [], 'while writing no preview call follows');
    b.writing = false;
    b.typed(field);
    assert.equal(asks.length, 1);
});

test('a page that cannot be shown says so, and leaves «Mã trang» closed', (t) => {
    const { b } = liveBuilder(t);
    b.say = (key) => key;
    b.startOff = () => {};
    assert.equal(b.code, false);
    b.failed(422, 0);
    assert.deepEqual([b.state, b.code, b.errText()], ['error', false, 'err_422']);
    b.openCode();
    assert.deepEqual([b.code, b.errText()], [true, 'err_422'], 'the drawer opened by hand keeps the message');
    b.failed(0, 0);
    assert.deepEqual([b.code, b.errText()], [true, 'err_time'], 'a later error does not close it');
});

test('no script gives an object the same name twice: the last one would win silently', () => {
    const dir = new URL('../../resources/js/', import.meta.url);
    let read = 0;
    for (const file of readdirSync(dir).filter((f) => f.endsWith('.js'))) {
        for (const [, body] of readFileSync(new URL(file, dir), 'utf8').matchAll(/\n    return \{\n([\s\S]*?)\n    \};/g)) {
            const names = [...body.matchAll(/^        (?:async )?((?:[gs]et )?[\w$]+)(?:,$|: |\()/gm)].map((m) => m[1]);
            read += names.length;
            assert.deepEqual(names.filter((n, i) => names.indexOf(n) !== i), [], file);
        }
    }
    assert.ok(read > 500, `names read: ${read}`);
});

test('a key pressed while a letter is being composed is the keyboard\'s, not the builder\'s', (t) => {
    const dom = new JSDOM('<!doctype html><body><div id="ov"><div id="area" contenteditable="true" tabindex="0"></div><button id="last"></button></div></body>');
    const d = dom.window.document;
    globalThis.Element = dom.window.Element;
    globalThis.document = d;
    t.after(() => {
        delete globalThis.Element;
        delete globalThis.document;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.open = true;
    b.writing = true;
    b.$refs = { ov: d.getElementById('ov') };
    b.stops = () => [d.getElementById('area'), d.getElementById('last')];
    const did = [];
    b.escape = () => did.push('escape');
    d.addEventListener('keydown', (e) => b.key(e));
    d.getElementById('last').focus();
    const press = (key, init = {}) => {
        const e = new dom.window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init });
        d.getElementById('area').dispatchEvent(e);

        return e.defaultPrevented;
    };
    for (const init of [{ isComposing: true }, { keyCode: 229 }]) {
        assert.equal(press('Escape', init), false);
        assert.equal(press('Tab', init), false);
    }
    assert.deepEqual(did, []);
    assert.equal(press('Escape'), true);
    assert.deepEqual(did, ['escape']);
});

test('Escape in «Soạn thảo» steps back to the page', async (t) => {
    const { b, log } = proseRig(t);
    await b.openProse(0);
    b.code = false;
    b.menu = false;
    b.drawer = null;
    b.escape();
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(b.writing, false);
    assert.ok(log.includes('flush'));
});

test('«Soạn thảo» keeps the writing engine it waited for, even read back through a wrapper as Alpine does', async (t) => {
    const { b, log, pv } = proseRig(t);
    let kept = null;
    Object.defineProperty(b, 'pv', {
        configurable: true,
        get: () => (kept ? new Proxy(kept, {}) : null),
        set: (v) => {
            kept = v;
        },
    });
    b.writing = true;
    await Promise.all([b.pvSync(), b.pvSync()]);
    assert.equal(kept, pv);
    assert.ok(!log.includes('destroy'));
});

test('the bar\'s «Soạn thảo» opens the writing areas with no block in context and the focus left on it; «Trình dựng» closes', async (t) => {
    const { b, log } = proseRig(t);
    globalThis.window.getComputedStyle = () => ({ visibility: 'visible' });
    const btn = (name) => ({ getClientRects: () => [1], closest: () => null, focus: () => log.push(name) });
    const prose = btn('prose-tab');
    const layout = btn('builder-tab');

    await b.mode(false, layout);
    assert.equal(b.writing, false, '«Trình dựng» while the layout shows does nothing');

    await b.mode(true, prose);
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(b.writing, true);
    assert.equal(b.pvCtx, false, 'no block in context: «Quay lại bố cục» stays hidden, the pair shows');
    assert.deepEqual(log.filter((x) => Array.isArray(x)), [], 'no writing area takes the caret');

    log.length = 0;
    await b.mode(false, layout);
    assert.equal(b.writing, false);
    assert.equal(log.at(-1), 'builder-tab', 'the focus stays on the button pressed');
});

test('«Soạn thảo» opened from a block is in that block\'s context until it closes; from the bar a layout card focuses its block', async (t) => {
    const { b, log } = proseRig(t);
    globalThis.window.getComputedStyle = () => ({ visibility: 'visible' });
    const el = (name) => ({ getClientRects: () => [1], closest: () => null, focus: () => log.push(name) });

    await b.openProse(1, el('panel'));
    assert.equal(b.pvCtx, true);
    await b.closeProse();
    assert.equal(b.pvCtx, false);
    assert.equal(log.at(-1), 'panel', 'back on «Mở khung lớn»');

    b.$root = { querySelector: (q) => (q === '[data-pb-pick="2"]' ? el('pick-2') : null) };
    await b.mode(true, el('prose-tab'));
    log.length = 0;
    await b.closeProse(2);
    assert.equal(b.sel, 2);
    assert.equal(log.at(-1), 'pick-2');

    // «Về Trình dựng» on the card of a block's text: that block, the caret in the same text in the panel
    b.textFocus = (i) => log.push(`text-${i}`);
    await b.openProse(1, el('panel'));
    log.length = 0;
    await b.closeProse(1, true);
    assert.equal(b.sel, 1);
    assert.equal(log.at(-1), 'text-1');
    assert.equal(log.includes('panel'), false);
});


test('a slide shown with the page\'s arrows or dots is believed only as a block and a place in its list', () => {
    const ok = { type: 'slide', nonce: 'a'.repeat(32), i: 2, n: 4 };
    assert.deepEqual(trusted(msg(ok), ctx), ok);
    assert.equal(trusted(msg({ ...ok, i: 3 }), ctx), null, 'no such block');
    assert.equal(trusted(msg({ ...ok, n: -1 }), ctx), null);
    assert.equal(trusted(msg({ ...ok, n: 1.5 }), ctx), null);
    assert.equal(trusted(msg({ ...ok, n: 100 }), ctx), null);
    assert.equal(trusted(msg(ok, { source: loadingWin }), ctx), null, 'the frame still loading');
});

test('a card of the right panel names its block, list and place', () => {
    assert.deepEqual(itemOf('3.slides.1'), { i: 3, list: 'slides', n: 1 });
    for (const bad of ['', '3.slides', 'x.slides.1', '3.Slides.1', '3.slides.1.cta', null, undefined]) {
        assert.equal(itemOf(bad), null, String(bad));
    }
});

test('a slide chosen on the page marks its own card in «Nội dung»', async () => {
    const dom = new JSDOM(`<div id="p">${[0, 1].map((n) => `<div class="prop-list__item" data-pb-item="0.slides.${n}"><label>Tiêu đề<input wire:model="blocks.0.props.slides.${n}.heading" value="Ảnh ${n}"></label></div>`).join('')}</div>`, { pretendToBeVisual: true });
    const w = dom.window;
    const saved = { requestAnimationFrame: globalThis.requestAnimationFrame, document: globalThis.document, window: globalThis.window };
    globalThis.requestAnimationFrame = (fn) => setTimeout(fn, 0);
    globalThis.document = w.document;
    globalThis.window = w;
    w.HTMLElement.prototype.getClientRects = function () { return [{}]; };
    w.matchMedia = () => ({ matches: false });
    w.HTMLElement.prototype.scrollIntoView = function () {};
    try {
        const at = await markItem(w.document.getElementById('p'), 0, 'slides', 1);
        assert.equal(at?.dataset.pbItem, '0.slides.1');
        assert.ok(at.classList.contains('pb-hit'));
        assert.equal(w.document.querySelectorAll('.pb-hit').length, 1);
    } finally {
        Object.assign(globalThis, saved);
    }
});

// A slider of three drawn slides (the second slide of the list is not drawn, as one past the fifth is not) in block 0, with the
// slider's own dots, which show their slide as sf-slider.js does.
const SLIDER = `<section class="sf-slider" data-sf-slider data-interval="0" data-pb-i="0"><div class="sf-slider__controls">${[0, 1, 2].map((k) => `<button data-sf-dot="${k}"></button>`).join('')}</div><div class="sf-slider__viewport">${[0, 2, 3].map((n, k) => `<div class="sf-slide${k === 0 ? ' is-active' : ''}" data-pb-slide="${n}"></div>`).join('')}</div></section><section data-pb-i="1"><p>x</p></section>`;
const SL_SAY = { ...SAY, slPrev: 'Ảnh trước', slNext: 'Ảnh sau', slGo: 'Xem ảnh :n/:total', slOf: 'Ảnh :n/:total', slGroup: 'Chọn ảnh', slTip: 'Ảnh :n/:total — bấm chấm hoặc mũi tên để xem ảnh khác' };

async function sliderBridge(t) {
    const b = await bridge(t, [0, 1], { html: SLIDER });
    b.doc.querySelectorAll('[data-sf-dot]').forEach((dot) => dot.addEventListener('click', () => {
        b.doc.querySelectorAll('.sf-slide').forEach((s, k) => s.classList.toggle('is-active', String(k) === dot.dataset.sfDot));
    }));
    b.tell({ type: 'init', names: ['Băng chuyển ảnh', 'Đoạn văn'], say: SL_SAY });

    return { ...b, box: () => b.layer().querySelector('.pbx-sl[data-i="0"]'), active: () => b.doc.querySelector('.sf-slide.is-active').dataset.pbSlide };
}

test('a slider gets arrows, a named dot per slide and «Ảnh n/N» on the layer, over its block\'s button', async (t) => {
    const { layer, box } = await sliderBridge(t);
    const kids = Array.from(layer().children);
    assert.ok(kids.indexOf(box()) > kids.indexOf(layer().querySelector('.pbx-pick[data-i="0"]')), 'drawn over the block\'s own button');
    assert.equal(layer().querySelectorAll('.pbx-sl').length, 1, 'only the slider');
    assert.deepEqual(Array.from(box().querySelectorAll('button'), (b) => b.getAttribute('aria-label')), ['Ảnh trước', 'Ảnh sau', 'Xem ảnh 1/3', 'Xem ảnh 2/3', 'Xem ảnh 3/3']);
    assert.equal(box().querySelector('.pbx-sl-count').textContent, 'Ảnh 1/3');
    assert.equal(box().querySelector('.pbx-sl-count').getAttribute('aria-live'), 'polite');
    assert.equal(box().querySelector('.pbx-sl-dots').getAttribute('aria-label'), 'Chọn ảnh');
    assert.deepEqual(Array.from(box().querySelectorAll('.pbx-sl-dot'), (d) => d.getAttribute('aria-current')), ['true', 'false', 'false']);
});

test('the arrows and dots show another slide, wrap round, and say the slide\'s place in the list', async (t) => {
    const { sent, box, active, w } = await sliderBridge(t);
    const slides = () => sent.filter((s) => s.m.type === 'slide').map((s) => [s.m.i, s.m.n]);
    box().querySelector('.pbx-sl-next').click();
    assert.equal(active(), '2');
    box().querySelector('.pbx-sl-dot:nth-child(3)').click();
    assert.equal(active(), '3');
    assert.equal(box().querySelector('.pbx-sl-count').textContent, 'Ảnh 3/3');
    box().querySelector('.pbx-sl-next').click();
    assert.equal(active(), '0', 'past the last comes the first');
    box().querySelector('.pbx-sl-prev').click();
    assert.equal(active(), '3', 'before the first comes the last');
    assert.deepEqual(slides(), [[0, 2], [0, 3], [0, 0], [0, 3]]);
    assert.equal(sent.filter((s) => s.m.type === 'insert' || s.m.type === 'select').length, 0, 'not a block chosen, nothing inserted');
    void w;
});

test('the editor\'s slide is shown, unless the page does not draw it', async (t) => {
    const { tell, active, sent, box } = await sliderBridge(t);
    tell({ type: 'slide', i: 0, n: 3 });
    assert.equal(active(), '3');
    assert.equal(box().querySelector('.pbx-sl-count').textContent, 'Ảnh 3/3');
    tell({ type: 'slide', i: 0, n: 1 });
    assert.equal(active(), '3', 'slide 2 of the list is not drawn');
    tell({ type: 'slide', i: 1, n: 0 });
    tell({ type: 'slide', i: 5, n: 0 });
    assert.equal(active(), '3');
    assert.equal(sent.filter((s) => s.m.type === 'slide').length, 0, 'the editor is not told back');
});

// board 27 keeps the slide each slider shows by the block's id (pvSlide[b.id]): a page drawn again after
// the blocks moved shows it on the same slider, wherever that slider went; a block without an id keeps none
test('the slide a slider shows follows its block when the blocks move or one is removed', (t) => {
    globalThis.window = { location: { origin: ORIGIN }, getComputedStyle: () => ({ getPropertyValue: () => '0px', fontSize: '16px' }) };
    globalThis.document = { documentElement: {}, getElementById: () => null, activeElement: null };
    globalThis.requestAnimationFrame = (f) => f();
    t.after(() => {
        delete globalThis.window;
        delete globalThis.document;
        delete globalThis.requestAnimationFrame;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: [{ type: 'hero_slider' }, { type: 'text' }, { type: 'hero_slider' }] };
    const told = [];
    b.tell = (type, data) => told.push([type, data]);
    const slides = () => told.filter(([type]) => type === 'slide').map(([, data]) => data);
    b.count = 3;
    b.names = ['Băng chuyển ảnh', 'Đoạn văn', 'Băng chuyển ảnh'];
    b.ids = ['slider-first', 'text-block', 'slider-second'];
    const win = {};
    const nonce = 'n'.repeat(32);
    b.shown = 'a';
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const fromPage = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce } });

    fromPage({ type: 'slide', i: 0, n: 2 });
    fromPage({ type: 'slide', i: 2, n: 1 });
    assert.deepEqual(b.slideAt, { 'slider-first': 2, 'slider-second': 1 });

    // the first slider moved to the end, the second to the top: each page drawn again shows each its own slide
    b.ids = [b.ids[2], b.ids[1], b.ids[0]];
    b.hello();
    assert.deepEqual(slides(), [{ i: 2, n: 2 }, { i: 0, n: 1 }]);

    // the first slider removed: only the other is told, at its place
    told.length = 0;
    b.ids = [b.ids[0], b.ids[1]];
    b.count = 2;
    b.hello();
    assert.deepEqual(slides(), [{ i: 0, n: 1 }]);

    // a block with no id (or a malformed one) keeps no slide, so none is shown on another block later
    b.ids = [null, 'Bad id'];
    b.frames.a.print = b.printNow();
    fromPage({ type: 'slide', i: 0, n: 3 });
    fromPage({ type: 'slide', i: 1, n: 3 });
    assert.equal(Object.values(b.slideAt).includes(3), false);
    told.length = 0;
    b.hello();
    assert.deepEqual(slides(), []);
});

test('a slide chosen on the page opens the group of «Nội dung» that holds its card', async () => {
    const card = (n) => `<div class="prop-list__item" data-pb-item="0.slides.${n}"><label>Tiêu đề<input wire:model="blocks.0.props.slides.${n}.heading" value="Ảnh ${n}"></label></div>`;
    const dom = new JSDOM(`<div id="p"><div data-pb-groups="0"><div data-pb-grp="btn"><label>Nút<input wire:model="blocks.0.props.autoplay" value="0"></label></div><div data-pb-grp="list">${card(0)}${card(1)}</div></div></div>`, { pretendToBeVisual: true });
    const w = dom.window;
    const saved = { requestAnimationFrame: globalThis.requestAnimationFrame, document: globalThis.document, window: globalThis.window };
    globalThis.requestAnimationFrame = (fn) => setTimeout(fn, 0);
    globalThis.document = w.document;
    globalThis.window = w;
    w.HTMLElement.prototype.getClientRects = function () { return [{}]; };
    w.matchMedia = () => ({ matches: false });
    w.HTMLElement.prototype.scrollIntoView = function () {};
    const opened = [];
    w.document.querySelector('[data-pb-groups]').addEventListener('pb-grp', (e) => opened.push(e.detail));
    try {
        const at = await markItem(w.document.getElementById('p'), 0, 'slides', 1);
        assert.equal(at?.dataset.pbItem, '0.slides.1');
        assert.deepEqual(opened, ['list']);
    } finally {
        Object.assign(globalThis, saved);
    }
});

test('the dots of a slider say which slide shows and how to see another (board 27 dotsLabel)', async (t) => {
    const { box } = await sliderBridge(t);
    assert.equal(box().querySelector('.pbx-sl-dots').title, 'Ảnh 1/3 — bấm chấm hoặc mũi tên để xem ảnh khác');
    box().querySelector('.pbx-sl-next').click();
    assert.equal(box().querySelector('.pbx-sl-dots').title, 'Ảnh 2/3 — bấm chấm hoặc mũi tên để xem ảnh khác');
});

test('a block dragged to another place takes the chosen block along, or moves it one place to close the gap', () => {
    // [A B C D E], C chosen
    assert.equal(followSort(2, 2, 0), 0, 'the chosen block dragged: it stays chosen where it went');
    assert.equal(followSort(2, 0, 4), 1, 'a block before it goes past it: one place up');
    assert.equal(followSort(2, 0, 2), 1, 'dropped on its place: one place up');
    assert.equal(followSort(2, 4, 0), 3, 'a block after it goes before it: one place down');
    assert.equal(followSort(2, 4, 2), 3);
    assert.equal(followSort(2, 0, 1), 2, 'two blocks before it swap: it stays');
    assert.equal(followSort(2, 3, 4), 2, 'two blocks after it swap: it stays');
    assert.equal(followSort(null, 0, 3), null, 'none chosen: none chosen');
    assert.equal(followSort(2, 1, 1), 2, 'dropped where it was: nothing moves');
    assert.equal(followSort(2, '1', 3), 2, 'a place that is not a number changes nothing');
});

test('a dropped row is one call with the busy guard of the buttons; a drop while a change is out draws the rows again', async (t) => {
    const { b } = liveBuilder(t);
    const calls = [];
    let answer;
    b.$wire = {
        layoutVersion: 0,
        sortBlocks: (from, to) => (calls.push(['sortBlocks', from, to]), new Promise((r) => {
            answer = () => {
                b.$wire.layoutVersion++;
                r();
            };
        })),
        $refresh: async () => calls.push(['$refresh']),
    };
    b.sel = 2;
    const tick = () => new Promise((r) => setTimeout(r, 0));
    // the rows' keys come as text ('0' is a key, where 0 would be none to the sort plugin)
    const first = b.sorted('0', '3');
    await tick();
    assert.equal(b.busy, true);
    await b.sorted(1, 2);
    assert.deepEqual(calls, [['sortBlocks', 0, 3], ['$refresh']], 'the second drop is not sent: the rows are drawn again');
    answer();
    await first;
    assert.equal(b.busy, false);
    assert.equal(b.sel, 1, 'the chosen block moved one place up as the dragged one went past it');
    await b.sorted(2, 2);
    assert.equal(calls.length, 2, 'dropped where it was: no call');

    // a drag never starts from a handle while a change is out
    let stopped = 0;
    const handle = { closest: (s) => (s === '[x-sort\\:handle]' ? handle : null) };
    const ev = { target: handle, preventDefault: () => stopped++, stopPropagation: () => stopped++ };
    b.busy = true;
    b.held(ev);
    assert.equal(stopped, 2);
    b.busy = false;
    b.held(ev);
    assert.equal(stopped, 2, 'not busy: the drag starts');
});

test('«Sao chép khối» and «Dán khối đã sao chép» are one call each, the pasted block chosen and shown', async (t) => {
    const { b } = liveBuilder(t);
    const calls = [];
    b.$wire = {
        copyBlock: async (i) => calls.push(['copyBlock', i]),
        pasteBlock: async () => (calls.push(['pasteBlock']), 4),
    };
    b.$refs.live.dataset.pbCount = '5';
    await b.copy(1);
    await b.copy('1');
    await b.paste();
    assert.deepEqual(calls, [['copyBlock', 1], ['pasteBlock']]);
    assert.equal(b.sel, 4);
    assert.equal(b.showNext, true);
    // refused (nothing copied, the page is full): no block chosen in its stead
    b.$wire.pasteBlock = async () => null;
    b.sel = 1;
    await b.paste();
    assert.equal(b.sel, 1);
    // busy: nothing sent
    b.busy = true;
    await b.paste();
    await b.copy(0);
    assert.equal(calls.length, 2);
});

test('a drop the editor did not take, or whose call was lost, draws the rows again in its order; the focus comes back', async (t) => {
    const { b, doc, el } = liveBuilder(t);
    b.say = (key) => key;
    const ov = el('ov', { contains: (x) => x !== doc.body });
    b.$refs.ov = ov;
    const rows = { '[data-pb-pick="2"]': el('row2'), '[data-pb-pick="0"]': el('row0') };
    b.$root = { querySelector: (q) => rows[q] ?? null };
    const calls = [];
    b.$wire = {
        layoutVersion: 4,
        // refused: the editor keeps its order (no new version of the layout)
        sortBlocks: async (from, to) => calls.push(['sortBlocks', from, to]),
        $refresh: async () => calls.push(['$refresh']),
    };
    b.sel = 2;
    doc.activeElement = doc.body;
    await b.sorted(0, 1);
    assert.deepEqual(calls, [['sortBlocks', 0, 1], ['$refresh']], 'refused: the rows are drawn again');
    assert.equal(b.toast, null, 'refused: nothing is said to have moved');
    assert.equal(b.sel, 2, 'refused: the chosen block stays where it is');
    assert.equal(doc.activeElement.name, 'row2', 'the focus the drag dropped goes to the chosen row');

    // the call lost on the way: said in plain words, the rows drawn again
    b.$wire.sortBlocks = async () => {
        calls.push(['sortBlocks']);
        throw { status: 419 };
    };
    doc.activeElement = doc.body;
    await b.sorted(0, 1);
    assert.deepEqual(calls.slice(2), [['sortBlocks'], ['$refresh']]);
    assert.equal(b.toast.text, 'err_419');
    assert.equal(b.busy, false);
    assert.equal(doc.activeElement.name, 'row2');

    // no connection at all: the redraw fails too, and nothing more is thrown
    b.$wire.$refresh = async () => {
        throw new Error('offline');
    };
    await b.sorted(0, 1);
    assert.equal(b.busy, false);

    // taken: no redraw (the answer drew the rows); the chosen block followed, the focus on its row
    b.$wire = {
        layoutVersion: 4,
        sortBlocks: async (from, to) => {
            calls.push(['sortBlocks', from, to]);
            b.$wire.layoutVersion++;
        },
        $refresh: async () => calls.push(['$refresh']),
    };
    calls.length = 0;
    doc.activeElement = doc.body;
    await b.sorted(2, 0);
    assert.deepEqual(calls, [['sortBlocks', 2, 0]]);
    assert.deepEqual([b.toast.text, b.toast.tone], ['moved', 'success']);
    assert.equal(b.sel, 0);
    assert.equal(doc.activeElement.name, 'row0');
    // the member's focus elsewhere is left there
    const other = el('other');
    doc.activeElement = other;
    await b.sorted(0, 1);
    assert.equal(doc.activeElement, other);
});

test('a drop, a paste and a copy record their step before choosing a block: «Hoàn tác» chooses the block chosen before', async (t) => {
    const { b, land } = undoRig(t);
    // as on the page: Livewire's end of an update reloads on the next frame, and Alpine's watch of the
    // chosen block writes it into the step on screen a moment after it changes
    const frames = [];
    globalThis.requestAnimationFrame = (f) => frames.push(f);
    let sel = null;
    Object.defineProperty(b, 'sel', {
        configurable: true,
        get: () => sel,
        set: (v) => {
            const was = sel;
            sel = v;
            if (v !== was) {
                queueMicrotask(() => {
                    if (b.hist) {
                        b.hist.now.sel = v;
                    }
                });
            }
        },
    });
    const drawn = async () => {
        await settle();
        frames.splice(0).forEach((f) => f());
        await settle();
    };
    b.$wire.sortBlocks = async (from, to) => land(() => {
        const blocks = [...b.$wire.blocks];
        blocks.splice(to, 0, ...blocks.splice(from, 1));
        b.$wire.blocks = blocks;
    });
    b.$wire.pasteBlock = async () => land(() => {
        b.$wire.blocks = [...b.$wire.blocks, { type: 'faq', props: {} }];

        return b.$wire.blocks.length - 1;
    });

    // [cta, hero], hero chosen, dragged to the top
    b.sel = 1;
    await drawn();
    await b.sorted(1, 0);
    await drawn();
    assert.equal(b.sel, 0);
    assert.equal(b.hist.past.at(-1).sel, 1, 'the step before keeps hero chosen where it was');
    assert.equal(b.hist.now.sel, 0);
    assert.equal(await b.step(-1), true);
    await drawn();
    assert.deepEqual(b.$wire.blocks.map((x) => x.type), ['cta', 'hero']);
    assert.equal(b.sel, 1, '«Hoàn tác» chooses hero in its old place');

    // a paste: the pasted block chosen, the step before keeps its own choice
    await b.paste();
    await drawn();
    assert.equal(b.sel, 2);
    assert.equal(b.hist.past.at(-1).sel, 1);
    assert.equal(b.hist.now.sel, 2);

    // a copy («Nhân bản»): the same
    b.sel = 0;
    await drawn();
    await b.dup(0);
    await drawn();
    assert.equal(b.sel, 1);
    assert.equal(b.hist.past.at(-1).sel, 0);
});

test('a row picked while a drop is on its way stays the member\'s choice, at its block\'s new place', async (t) => {
    const { b } = liveBuilder(t);
    let answer;
    b.$wire = {
        layoutVersion: 0,
        sortBlocks: () => new Promise((r) => {
            answer = () => {
                b.$wire.layoutVersion++;
                r();
            };
        }),
        $refresh: async () => {},
    };
    // [A B C D], C chosen; A dragged to the end
    b.$refs.live.dataset.pbCount = '4';
    b.sel = 2;
    const drop = b.sorted(0, 3);
    await settle();
    // B picked meanwhile, on its row as drawn before the answer (its place then: 1)
    b.pick(1);
    answer();
    await drop;
    assert.equal(b.sel, 0, 'B is chosen, at its new place [B C D A]; not C, the block chosen at the drop');
});

test('a formatted text added from «Thêm Khối» records its step before it is chosen', async (t) => {
    const { b } = liveBuilder(t);
    b.say = (key) => key;
    b.pvSync = async () => {};
    const seen = [];
    b.track = () => seen.push(b.sel);
    b.$wire = { addBlock: async () => (seen.push('added'), 3) };
    b.sel = 1;
    await b.addProse();
    await settle();
    assert.deepEqual(seen.slice(seen.indexOf('added')), ['added', 1], 'the step before keeps the block chosen then');
    assert.equal(b.sel, 3);
});

test('a copy tells the member\'s other tabs, and a tab told so asks the editor what is copied now', async (t) => {
    const { b } = liveBuilder(t);
    const sent = [];
    const calls = [];
    b._clip = { postMessage: (m) => sent.push(m) };
    b.$wire = { builderOpen: true, copyBlock: async () => {}, refreshClip: async () => calls.push('refreshClip') };
    await b.copy(0);
    assert.deepEqual(sent, [1], 'told, with nothing of the block in it');

    // a copy that never reached the editor tells nobody
    b.say = (key) => key;
    b.$wire.copyBlock = async () => {
        throw { status: 500 };
    };
    await b.copy(0);
    assert.equal(sent.length, 1);

    await b.clipMoved();
    assert.deepEqual(calls, ['refreshClip']);
    // the builder is closed: opening it reads what is copied
    b.$wire.builderOpen = false;
    await b.clipMoved();
    assert.equal(calls.length, 1);
    // no connection: nothing thrown
    b.$wire = { builderOpen: true, refreshClip: async () => { throw new Error('offline'); } };
    await b.clipMoved();
});

test('a key, a click, words typed and anything added on the page in the frame count as the member’s own action', (t) => {
    let acted = 0;
    const page = globalThis.document;
    globalThis.window = { location: { origin: ORIGIN }, bsPersonActed: () => (acted += 1) };
    globalThis.document = { getElementById: () => null, querySelector: () => null, querySelectorAll: () => [], removeEventListener: () => {} };
    t.after(() => {
        delete globalThis.window;
        globalThis.document = page;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    const win = {};
    const nonce = 'n'.repeat(32);
    b.count = 2;
    b.shown = 'a';
    b.frames.a = { win, nonce, rev: b.rev, print: '' };
    b.escape = () => {};
    b.$nextTick = () => {};
    b.choose = () => {};
    b.insertAt = () => {};
    b.addPress = () => {};
    b.onType = () => {};
    const say = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce } });

    say({ type: 'rects', rects: [] });
    say({ type: 'scroll', i: 0, off: 0 });
    assert.equal(acted, 0);
    say({ type: 'key', key: 'Escape' });
    say({ type: 'select', i: 0 });
    say({ type: 'insert', at: 0 });
    assert.equal(acted, 3);
    say({ type: 'add', i: 0, path: 'btn' });
    say({ type: 'text', i: 0, ask: 1, text: 'x', path: '', of: 1, card: false, y: 0 });
    say({ type: 'typed', ask: 1, text: 'xy' });
    say({ type: 'done', ask: 1, text: 'xy', back: false });
    assert.equal(acted, 7);
});

test('a call refused because the website stopped being open says nothing: the frame’s box does', (t) => {
    globalThis.window = { bsClosedRefusal: '<h1>closed</h1>' };
    t.after(() => delete globalThis.window);
    const b = builder({ preview: '/p', say: { err_403: 'no right' }, lib: {} });

    b.lost({ status: 403, body: '<h1>closed</h1>' });
    assert.equal(b.toast, null);
    b.lost({ status: 403, body: '<h1>no right</h1>' });
    assert.equal(b.toast.text, 'no right');
});

test('forms refused because the website stopped being open say nothing, and are asked for again once an update lands', async (t) => {
    globalThis.window = { bsClosedRefusal: '<h1>closed</h1>' };
    t.after(() => delete globalThis.window);
    const told = [];
    const asked = [];
    let answer = '<h1>closed</h1>';
    const keeper = formsKeeper({
        drawn: () => false,
        call: (open) => {
            asked.push(open);

            return Promise.reject({ status: 403, body: answer });
        },
        told: (status) => told.push(status),
    });

    keeper.sync(true);
    await settle();
    assert.deepEqual(told, [null]);
    assert.deepEqual(asked, [true], 'not sent again by itself');

    answer = '<h1>no right</h1>'; // the website is open again: an update landed
    keeper.redrawn();
    await settle();
    assert.deepEqual(asked, [true, true]);
    assert.deepEqual(told, [null, 403], 'another refusal keeps its words');
});

// blocks of the frame's page laid out by `at` ([top, height] each, the strip of its name included; the page
// scrolled to its top)
const layOut = (f, at) => {
    Array.from(f.doc.querySelectorAll('[data-pb-i]')).forEach((el, k) => {
        const [top, h] = at[k];
        el.getBoundingClientRect = () => {
            const strip = Number.parseFloat(el.style.marginTop) || 0;

            return { top: top + strip, left: 0, right: 1000, bottom: top + h, width: 1000, height: h - strip };
        };
    });
};
const pickOf = (f, i) => f.layer().querySelector(`.pbx-pick[data-i="${i}"]`).style;

test('each named block has a room for its name above it, on its own margin, as tall as the name is drawn', async (t) => {
    const f = await bridge(t, [], { html: '<header class="site-header"></header><main><section data-pb-i="0" style="margin-top: -40px">a</section><section data-pb-i="1" style="margin-top: 10px">b</section><section data-pb-i="1">b2</section><section data-pb-i="2">c</section><div data-pb-i="3" data-pb-empty="draft"></div></main>' });
    const els = Array.from(f.doc.querySelectorAll('[data-pb-i]'));
    const margins = () => els.map((el) => el.style.marginTop);
    // before the editor's first word every place has one, so the page is not moved once more under its reader;
    // the first block is not pulled up over the page's title here
    assert.deepEqual(margins(), ['36px', '46px', '', '36px', '']);
    const init = { type: 'init', names: ['A', 'B', null, 'D'], say: SAY };
    f.tell(init);
    assert.deepEqual(margins(), ['36px', '46px', '', '', ''], 'written text has no name, a shared block one for all its blocks');
    assert.equal(els[4].style.minHeight, '44px', 'a block that shows nothing is a line of its own, its name in it');
    assert.equal(f.doc.querySelectorAll('main > *').length, 6, 'nothing is put between two blocks (the room after the last is the one of «Thêm khối»)');
    f.tell({ type: 'scale', s: 0.5 });
    assert.deepEqual(margins(), ['72px', '82px', '', '', '']);
    assert.equal(els[4].style.minHeight, '88px');
    f.tell({ ...init, boost: 16 });
    assert.equal(margins()[1], `${10 + 1.4 * 28 * 2}px`, 'larger words, a taller strip');
});

test('a first block pulled up over the header keeps its name below the header; what is read stays in place as the rooms change', async (t) => {
    const f = await bridge(t, [0, 1]);
    const head = f.doc.createElement('header');
    head.className = 'site-header';
    f.doc.body.prepend(head);
    head.getBoundingClientRect = () => ({ top: 0, bottom: 80, height: 80, width: 1000, left: 0, right: 1000 });
    const [a, b] = f.doc.querySelectorAll('[data-pb-i]');
    const px = (el) => Number.parseFloat(el.style.marginTop) || 0;
    a.style.marginTop = '';
    // the website draws the first block 40px up over the header
    a.getBoundingClientRect = () => ({ top: 40 + px(a), bottom: 340 + px(a), height: 300, width: 1000, left: 0, right: 1000 });
    f.tell({ type: 'init', names: ['A', 'B'], say: SAY });
    assert.equal(a.getBoundingClientRect().top - 36, 80, 'the name begins where the header ends');

    // read from the middle of the page: the rooms above grow, the page follows
    const to = [];
    f.w.scrollTo = (o) => to.push(o.top);
    Object.defineProperty(f.w, 'scrollY', { value: 500, configurable: true });
    a.getBoundingClientRect = () => ({ top: -500 + px(a), bottom: -200 + px(a), height: 300, width: 1000, left: 0, right: 1000 });
    b.getBoundingClientRect = () => ({ top: -200 + px(a) + px(b), bottom: 400 + px(a) + px(b), height: 600, width: 1000, left: 0, right: 1000 });
    const was = b.getBoundingClientRect().top;
    f.tell({ type: 'scale', s: 0.5 });
    const by = b.getBoundingClientRect().top - was;
    assert.ok(by >= 36);
    assert.deepEqual(to, [500 + by]);
});

test('a block the next one is drawn over ends where that one begins, with 44 real pixels left to press', async (t) => {
    const f = await bridge(t, [0, 1, 2]);
    layOut(f, [[0, 300], [258, 200], [470, 100]]);
    f.tell({ type: 'init', names: ['Băng tiêu đề', 'Số liệu', 'Giới thiệu'], say: SAY });
    assert.deepEqual([pickOf(f, 0).top, pickOf(f, 0).height], ['0px', '258px'], 'ends at the band of figures');
    assert.deepEqual([pickOf(f, 1).top, pickOf(f, 1).height], ['258px', '200px'], 'the one on top keeps its own box');
    assert.equal(f.layer().querySelector('.pbx-ins[data-i="1"]').style.top, '258px', 'the line stays at the next block\'s top');

    layOut(f, [[0, 300], [10, 200], [220, 30]]);
    f.tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    assert.equal(pickOf(f, 0).height, '80px', 'never less than its name and 44');
    layOut(f, [[0, 60], [10, 200], [220, 30]]);
    f.tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    assert.equal(pickOf(f, 0).height, '60px', 'nor taller than it is');

    f.tell({ type: 'scale', s: 0.5 });
    layOut(f, [[0, 300], [10, 200], [220, 30]]);
    f.tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    assert.equal(pickOf(f, 0).height, '160px', 'at half size, the same on the screen');
});

test('a block ends at the first of the later blocks drawn over it, also past a shared block that shows nothing', async (t) => {
    const f = await bridge(t, [0, 1, 2], { empty: [1] });
    layOut(f, [[0, 300], [300, 0], [260, 200]]);
    f.tell({ type: 'init', names: ['Băng tiêu đề', 'Khối chung', 'Số liệu'], say: SAY });
    assert.equal(pickOf(f, 0).height, '260px');
    layOut(f, [[0, 300], [280, 100], [240, 200]]);
    f.tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    assert.equal(pickOf(f, 0).height, '240px', 'the highest of two');
});

test('«Chèn khối» shows at the line the mouse is near and at the chosen block\'s top and bottom, never for a finger', async (t) => {
    const f = await bridge(t, [0, 1, 2]);
    f.tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    const lines = (cls) => Array.from(f.layer().querySelectorAll('.pbx-ins')).filter((el) => el.classList.contains(cls)).map((el) => Number(el.dataset.i));
    const at = (y, pointerType) => {
        const e = new f.w.MouseEvent('pointermove', { clientX: 500, clientY: y, bubbles: true });
        Object.defineProperty(e, 'pointerType', { value: pointerType });
        f.w.dispatchEvent(e);
    };
    assert.deepEqual(lines('is-near'), []);
    at(146, 'mouse');
    assert.deepEqual(lines('is-near'), [1]);
    at(186, 'mouse');
    assert.deepEqual(lines('is-near'), [], 'the middle of a block');
    at(146, 'mouse');
    at(136, 'touch');
    assert.deepEqual(lines('is-near'), [], 'a finger shows none');

    // the page moves under a still mouse
    const frame = () => new Promise((done) => f.w.requestAnimationFrame(() => f.w.requestAnimationFrame(done)));
    const scrollTo = async (y) => {
        Object.defineProperty(f.w, 'scrollY', { value: y, configurable: true });
        f.w.dispatchEvent(new f.w.Event('scroll'));
        await frame();
    };
    at(146, 'mouse');
    await scrollTo(40);
    assert.deepEqual(lines('is-near'), [], 'now over the middle of a block');
    await scrollTo(136);
    assert.deepEqual(lines('is-near'), [2], 'the line that came under it');
    at(100, 'touch');
    await scrollTo(0);
    assert.deepEqual(lines('is-near'), [], 'a finger went by last: none');

    f.tell({ type: 'select', i: 1, show: false });
    assert.deepEqual(lines('is-on'), [1, 2]);
    f.tell({ type: 'select', i: 2, show: false });
    assert.deepEqual(lines('is-on'), [2, 3], 'the last block: its top and the end');
    f.tell({ type: 'select', i: null });
    assert.deepEqual(lines('is-on'), []);
});

test('a block shown on choosing starts below the toolbar that lies over the page', async (t) => {
    const f = await bridge(t, [0, 1, 2]);
    const to = [];
    f.w.scrollTo = (o) => to.push(o.top);
    Object.defineProperty(f.w, 'innerHeight', { value: 400, configurable: true });
    layOut(f, [[0, 500], [500, 500], [1000, 500]]);
    f.tell({ type: 'scale', s: 0.5 });
    f.tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    f.tell({ type: 'select', i: 1, show: true, over: 30 });
    assert.deepEqual(to, [500 - 24 - 60], 'thirty pixels on the screen are sixty of the page at half size');
    f.tell({ type: 'select', i: 2, show: true, over: 'x' });
    assert.equal(to.at(-1), 1000 - 24, 'anything but a number counts for nothing');
    f.tell({ type: 'select', i: 0, show: true, over: 30 });
    assert.equal(to.length, 2, 'the first block, at the top already: nothing moves');
});

test('the frame opens at the phone\'s size in a window as narrow as one, unless the member chose a size', (t) => {
    const kept = {};
    globalThis.window = { innerWidth: 390, localStorage: { getItem: (k) => kept[k] ?? null } };
    t.after(() => { delete globalThis.window; });
    assert.equal(keptDevice(), 'phone');
    window.innerWidth = 641;
    assert.equal(keptDevice(), 'desktop');
    kept['bswebsaas:pb:device'] = 'tablet';
    window.innerWidth = 390;
    assert.equal(keptDevice(), 'tablet', 'the member\'s own choice stays');
});

// a colour set card of the right panel as the editor's listeners see it
const card = (set, { i = 1, keyboard = false } = {}) => {
    const el = { dataset: { pbLook: String(i), pbSet: set }, matches: () => keyboard, isConnected: true };
    el.closest = () => el;
    el.contains = (to) => to === el;

    return el;
};
const hear = (b, type, target, more = {}) => b.lookHear({ type, target, relatedTarget: null, pointerType: 'mouse', ...more });

test('a colour set under the mouse shows on the chosen block of the page until the pointer leaves', (t) => {
    const { b, told } = liveBuilder(t);
    let asked = 0;
    b.$wire = new Proxy({}, { get: () => () => { asked++; } });
    b.sel = 1;
    const looks = () => told.filter((m) => m.type === 'look').map((m) => [m.i, m.set]);
    const soft = card('soft');
    hear(b, 'pointerover', soft);
    hear(b, 'pointerover', soft, { relatedTarget: soft }); // from one part of the card to another
    assert.deepEqual(looks(), [[1, 'soft']]);
    hear(b, 'pointerout', soft);
    const dark = card('dark');
    hear(b, 'pointerover', dark);
    hear(b, 'focusout', soft, { relatedTarget: dark }); // the focus left on a card pressed before goes
    assert.deepEqual(looks().slice(1), [[1, null], [1, 'dark']]);
    hear(b, 'pointerover', { closest: () => null }); // its leave was not heard: the card is gone, or changed
    assert.deepEqual(looks().slice(1), [[1, null], [1, 'dark'], [1, null]]);
    hear(b, 'pointerout', soft); // nothing is shown: nothing to end
    hear(b, 'pointerover', soft, { pointerType: 'touch' }); // a tap only chooses
    hear(b, 'pointerover', card('soft', { i: 2 })); // not the chosen block's card
    hear(b, 'pointerover', { closest: () => null });
    assert.equal(looks().length, 4);
    b.rev++; // the page on screen is behind the blocks
    hear(b, 'pointerover', soft);
    assert.equal(looks().length, 4);
    assert.equal(asked, 0, 'the editor is not asked');
});

// the same with the editor's updates: each one sent is ended by hand, the blocks as `blocks` leaves them
const trying = (t) => {
    const live = liveBuilder(t);
    const { b, told } = live;
    globalThis.requestAnimationFrame = (f) => f();
    t.after(() => { delete globalThis.requestAnimationFrame; });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'T', prose: false, blocks: ['hero', 'cta', 'faq'] };
    b.track = () => {};
    b.readNames = () => {};
    b.askStale = () => {};
    b.open = true;
    b.sel = 1;
    b.frames.a.print = b.printNow();
    const update = () => {
        const cb = {};
        b.committing({ component: { id: 'ed' }, succeed: (f) => (cb.s = f), respond: (f) => (cb.r = f) });

        return { lost: () => cb.r(), done: (blocks = b.$wire.blocks) => { b.$wire.blocks = blocks; cb.r(); cb.s(); } };
    };
    // the next page, drawn from the blocks as they are
    const drawn = () => {
        live.ready();
        b.frames.a.print = b.printNow();
    };

    return { b, update, drawn, looks: () => told.filter((m) => m.type === 'look').map((m) => m.set) };
};

test('a pressed set stays on the page until the page drawn with it is in, wherever the pointer, the focus and the choice go', (t) => {
    const { b, update, drawn, looks } = trying(t);
    const dark = card('dark', { keyboard: true });
    hear(b, 'pointerover', dark);
    hear(b, 'click', dark);
    const u = update();
    hear(b, 'pointerout', dark);
    hear(b, 'focusin', dark);
    hear(b, 'focusout', dark);
    hear(b, 'pointerover', { closest: () => null });
    b.lookOff(); // another block chosen, a drawer
    u.done(['hero', 'cta dark', 'faq']);
    assert.deepEqual(looks(), ['dark'], 'saved: the page on its way shows it');
    b.failed(0, 0);
    assert.deepEqual(looks(), ['dark'], 'the page did not come: what is saved stays shown');
    drawn();
    assert.equal(b.looking, null);
    assert.deepEqual(looks(), ['dark']);
    // no preview on (a tap): the press holds nothing
    hear(b, 'click', dark);
    assert.equal(b.looking, null);
});

test('a set pressed for nothing ends once the page is right again, the pointer gone or not', (t) => {
    for (const end of ['lost', 'done']) {
        const { b, update, looks } = trying(t);
        const dark = card('dark');
        hear(b, 'pointerover', dark);
        hear(b, 'click', dark);
        const u = update();
        const other = update();
        hear(b, 'pointerout', dark);
        other[end]();
        assert.deepEqual(looks(), ['dark'], 'another update ended: the press is still on its way');
        u[end]();
        assert.deepEqual(looks(), ['dark', null], end);

        hear(b, 'pointerover', dark);
        hear(b, 'click', dark);
        update()[end]();
        assert.deepEqual(looks().slice(2), ['dark', null], 'still pointed at');
        hear(b, 'pointerout', dark);
        assert.deepEqual(looks().slice(2), ['dark', null]);
    }
});

test('a press undone under a still pointer shows the old colours: before its page is in, and after two fast presses', (t) => {
    const early = trying(t);
    const dark = card('dark');
    hear(early.b, 'pointerover', dark);
    hear(early.b, 'click', dark);
    early.update().done(['hero', 'cta dark', 'faq']);
    early.update().done(['hero', 'cta', 'faq']);
    early.b.keepRev();
    assert.deepEqual(early.looks(), ['dark', null]);

    const { b, update, drawn, looks } = trying(t);
    const soft = card('soft');
    hear(b, 'pointerover', soft);
    hear(b, 'click', soft);
    const one = update();
    hear(b, 'pointerout', soft, { relatedTarget: dark });
    hear(b, 'pointerover', dark, { relatedTarget: soft });
    hear(b, 'click', dark);
    const two = update();
    one.done(['hero', 'cta soft', 'faq']);
    two.done(['hero', 'cta dark', 'faq']);
    drawn();
    update().done(['hero', 'cta soft', 'faq']);
    drawn();
    assert.deepEqual(looks(), ['soft']);
});

test('a page drawn for an earlier edit is told the set whose press is still on its way', (t) => {
    const { b, update, drawn, looks } = trying(t);
    const dark = card('dark');
    hear(b, 'pointerover', dark);
    const words = update();
    hear(b, 'click', dark);
    const press = update();
    words.done(['hero', 'cta typed', 'faq']);
    drawn();
    assert.deepEqual(looks(), ['dark', 'dark']);
    hear(b, 'pointerout', dark);
    press.done(['hero', 'cta typed dark', 'faq']);
    drawn();
    assert.deepEqual(looks(), ['dark', 'dark']);
    assert.equal(b.looking, null);
});

test('a mouse at rest over what scrolls under it does not end the set the keyboard is on', (t) => {
    const { b, looks } = trying(t);
    const soft = card('soft', { keyboard: true });
    hear(b, 'focusin', soft);
    hear(b, 'pointerover', { closest: () => null });
    assert.deepEqual(looks(), ['soft']);
    hear(b, 'focusout', soft);
    assert.deepEqual(looks(), ['soft', null]);
});

test('closing the builder ends a pressed set too', (t) => {
    const { b, looks } = trying(t);
    window.history = { state: { bsBuilder: 1 }, back() {} };
    b.startOff = () => {};
    b.pvOff = () => {};
    b.disarm = () => {};
    hear(b, 'pointerover', card('dark'));
    hear(b, 'click', card('dark'));
    b.close();
    assert.deepEqual(looks(), ['dark', null]);
    assert.equal(b.looking, null);
});

test('a card reached while the page waits for the editor shows its set once the page is right, if it is still pointed at', (t) => {
    const { b, update, drawn, looks } = trying(t);
    const soft = card('soft');
    const dark = card('dark', { keyboard: true });
    hear(b, 'pointerover', soft);
    hear(b, 'click', soft);
    let u = update();
    hear(b, 'pointerout', soft, { relatedTarget: dark });
    hear(b, 'pointerover', dark, { relatedTarget: soft });
    u.done(['hero', 'cta soft', 'faq']);
    assert.deepEqual(looks(), ['soft']);
    drawn();
    assert.deepEqual(looks(), ['soft', 'dark']);
    hear(b, 'pointerout', dark);
    // the keyboard's focus, on an update that changes nothing
    u = update();
    hear(b, 'focusin', dark);
    assert.deepEqual(looks().slice(2), [null]);
    u.done();
    assert.deepEqual(looks().slice(3), ['dark']);
    // pressed and drawn, then undone under a still pointer: the old colours are seen, not the card's
    hear(b, 'click', dark);
    update().done(['hero', 'cta dark', 'faq']);
    drawn();
    update().done(['hero', 'cta soft', 'faq']);
    drawn();
    assert.deepEqual(looks().slice(4), []);
    // left meanwhile, or taken away by the redraw: nothing to show
    u = update();
    hear(b, 'pointerover', soft);
    hear(b, 'pointerout', soft);
    u.lost();
    u = update();
    hear(b, 'pointerover', soft);
    soft.isConnected = false;
    u.lost();
    assert.deepEqual(looks().slice(4), []);
});

test('choosing another block or a drawer ends a set being tried', (t) => {
    const { b, looks } = trying(t);
    const watch = {};
    Object.assign(window, { addEventListener() {}, innerWidth: 1366, localStorage: { getItem: () => null } });
    b.preview = null;
    b.watchSave = () => {};
    b.$watch = (key, f) => { watch[key] = f; };
    b.typeTell = () => {};
    let listed = null;
    b.itemsOf = function () { listed = this; };
    b.init();
    assert.equal(listed, b, 'the lists’ presses go through the builder itself');
    for (const [key, to] of [['sel', 2], ['drawer', 'left']]) {
        b.sel = 1;
        hear(b, 'pointerover', card('dark'));
        b[key] = to;
        watch[key](to);
        assert.deepEqual(looks().splice(-2), ['dark', null], key);
        assert.equal(b.looking, null, key);
    }
});

test('the keyboard’s focus previews a set as the mouse does; a focus by press does not; Escape ends it, and a page drawn anew is told it again', (t) => {
    const { b, told, ready } = liveBuilder(t);
    b.sel = 1;
    const looks = () => told.filter((m) => m.type === 'look').map((m) => m.set);
    hear(b, 'focusin', card('brand'));
    assert.deepEqual(looks(), []);
    const brand = card('brand', { keyboard: true });
    hear(b, 'focusin', brand);
    hear(b, 'focusout', brand);
    assert.deepEqual(looks(), ['brand', null]);
    hear(b, 'focusin', brand);
    b.deselect = () => {};
    b.escape();
    assert.deepEqual(looks().slice(2), ['brand', null]);
    ready();
    assert.deepEqual(looks().slice(4), [], 'ended by Escape: the next page is not told');
    hear(b, 'focusin', brand);
    ready();
    assert.deepEqual(looks().slice(4), ['brand', 'brand'], 'the new page shows the blocks as they are, the focus is still on the card');
});

test('«Nhân bản» pressed in a row gives the focus to the same button of the copy, whose row is the chosen one', async (t) => {
    const { b, doc, el } = liveBuilder(t);
    const mine = el('mine', { closest: (s) => (s === '.pb-row' ? {} : null) });
    const copy = el('copy');
    b.$root = { querySelector: (s) => (s === '[data-pb-dup="2"]' ? copy : null) };
    b.$refs.live.dataset.pbCount = '4';
    b.$wire = { duplicateBlock: async (i) => i + 1 };
    doc.activeElement = mine;
    await b.dup(1);
    assert.equal(b.sel, 2);
    assert.equal(doc.activeElement, copy);
});

test('a row\'s button that is no longer drawn does not keep the focus from the chosen row', (t) => {
    const { b, doc, el } = liveBuilder(t);
    const gone = el('gone', { getClientRects: () => [], closest: (s) => (s === '.pb-act' ? {} : null) });
    const row = el('row');
    b.$root = { querySelector: (s) => (s === '[data-pb-pick="1"]' ? row : null) };
    b.sel = 1;
    doc.activeElement = gone;
    b.focusBack(gone);
    assert.equal(doc.activeElement, row);
});

test('the second press of a double-click that chose a row is dropped, whatever lies there by then; any other press counts', (t) => {
    const { b } = liveBuilder(t);
    // a press on the rows as the browser sends it: the list hears it first, then the button unless it was stopped
    const press = (act, e) => {
        let went = true;
        b.again({ detail: 1, timeStamp: 0, clientX: 90, clientY: 500, ...e, stopPropagation() { went = false; } });
        if (went) {
            act();
        }

        return went;
    };
    const did = [];
    const button = () => did.push('dup');
    b.sel = 0;
    press(() => b.pick(2), { timeStamp: 1000 });
    assert.equal(press(button, { timeStamp: 1900, detail: 2 }), false, 'a slow double-click, as the computer is set');
    assert.equal(press(button, { timeStamp: 1950, detail: 3 }), false);
    assert.equal(b.sel, 2);
    assert.deepEqual(did, []);

    let focused = 0;
    const row = { closest: (q) => (q === 'button' ? { focus: () => (focused += 1) } : null) };
    press(() => b.pick(3), { timeStamp: 3000, target: row });
    assert.equal(press(button, { timeStamp: 3300, clientX: 96 }), false, 'a double tap: a finger\'s taps are not counted');
    assert.equal(focused, 1, 'the focus goes back to the row: Enter straight after presses no button under the pointer');
    assert.equal(press(button, { timeStamp: 3600 }), true, 'the same place later');

    press(() => b.pick(1), { timeStamp: 5000 });
    assert.equal(press(button, { timeStamp: 5150, clientY: 536 }), true, 'one press on a button straight after choosing');
    assert.equal(press(button, { timeStamp: 5250, clientY: 536, detail: 2 }), true, 'and pressed again quickly («Lên», «Lên»)');

    press(() => b.pick(2), { timeStamp: 7000, detail: 0 });
    assert.equal(press(button, { timeStamp: 7050, detail: 0 }), true, 'the keyboard is never held back');

    b.sel = 2;
    press(() => b.pick(2), { timeStamp: 9000 });
    assert.equal(b.sel, null, 'let go');
    assert.equal(press(() => b.pick(2), { timeStamp: 9200, detail: 2 }), true, 'nothing was chosen by that press');
});

test('how far the toolbar reaches is not measured while no block is chosen, nor for a page that shows none', (t) => {
    const { b, told } = liveBuilder(t);
    let reads = 0;
    b.$refs.bar = { style: { display: '' }, get offsetHeight() { reads++; return 50; } };
    b.$refs.barw = { getBoundingClientRect: () => ({ top: 100 }) };
    b.$refs.frame_a = { getBoundingClientRect: () => ({ top: 110 }) };
    b.scale = 0.5;
    b.sel = null;
    assert.equal(b.barOver(), 0);
    b.sel = 1;
    b.hello(false);
    const over = () => told.findLast((m) => m.type === 'select').over;
    assert.equal(over(), 0);
    assert.equal(reads, 0);
    b.hello(true);
    assert.equal(over(), 40);
});

test('the floating figures: the name at the block\'s bottom edge with what it lies over, no strip above, and the toolbar told', async (t) => {
    const html = '<section data-pb-i="0"><a href="/x">x</a></section><section data-pb-i="1" class="sf-band sf-stats--floating"><a href="/y">y</a></section>';
    const b = await bridge(t, [0, 1], { html });
    b.tell({ type: 'init', names: ['Banner', 'Số liệu nổi bật'], say: { ...SAY, floatOver: 'nổi lên khối trên' } });
    const [first, floating] = b.doc.querySelectorAll('[data-pb-i]');
    assert.notEqual(first.style.marginTop, '', 'another block keeps the strip of its name');
    assert.equal(floating.style.marginTop, '', 'the floating one stays where the website draws it');
    const pick = b.layer().querySelector('.pbx-pick[data-i="1"]');
    assert.ok(pick.classList.contains('pbx-pick--foot'));
    assert.equal(pick.querySelector('.pbx-tag').textContent, 'Số liệu nổi bật· nổi lên khối trên');
    assert.equal(b.layer().querySelector('.pbx-pick[data-i="0"] .pbx-float'), null);
    b.sent.length = 0;
    b.tell({ type: 'select', i: 1 });
    assert.equal(b.sent.filter((s) => s.m.type === 'rects').at(-1).m.foot, 36, 'how tall the strip of its name is there');
    b.tell({ type: 'select', i: 0 });
    assert.equal(b.sent.filter((s) => s.m.type === 'rects').at(-1).m.foot, 0);
});

test('«Lưu & thu nhỏ» says it is saving while its save is on the way, and a second press sends nothing', async (t) => {
    globalThis.window = { location: { origin: ORIGIN } };
    globalThis.document = { querySelector: () => null };
    t.after(() => {
        delete globalThis.window;
        delete globalThis.document;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    let sent = 0;
    let answer;
    b.$refs = { live: { dataset: { pbSave: 'save' } }, status: null };
    b.$wire = { save: () => {
        sent++;

        return new Promise((r) => {
            answer = r;
        });
    } };
    b.changes = () => 1;
    b.disarm = () => {};
    b.justStopped = () => false;
    b.unkeptStops = () => false;
    b.toBad = async () => {};
    const first = b.saveShrink();
    assert.equal(b.saving, true);
    await b.saveShrink();
    assert.equal(sent, 1);
    answer();
    await first;
    assert.equal(b.saving, false);
    assert.equal(b.busy, false);
});

test('the save state is read from the editor’s own pill: its state, the whole line and the phone’s short words', (t) => {
    const dom = new JSDOM(`<div data-entry-editor><div class="ped-bar">
        <span class="bs-save-state" data-s="saved"><span class="bs-save-state-l">Đã lưu lúc 09:40</span><span class="bs-save-state-s">Đã lưu 09:40</span></span>
        <span class="bs-save-state" data-s="dirty" style="display: none"><span class="bs-save-state-l"> 3 thay đổi chưa lưu </span><span class="bs-save-state-s">Chưa lưu</span></span>
    </div></div>`);
    let redrawn;
    globalThis.document = dom.window.document;
    globalThis.MutationObserver = class {
        constructor(f) {
            redrawn = f;
        }

        observe() {}
    };
    t.after(() => {
        delete globalThis.document;
        delete globalThis.MutationObserver;
        dom.window.close();
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.watchSave();
    assert.deepEqual([b.st, b.stText, b.stShort], ['saved', 'Đã lưu lúc 09:40', 'Đã lưu 09:40']);
    dom.window.document.querySelector('[data-s="dirty"]').style.display = '';
    redrawn();
    assert.deepEqual([b.st, b.stText, b.stShort], ['dirty', '3 thay đổi chưa lưu', 'Chưa lưu']);
});

test('what a step does with the focus once its call came back is left out when the member went elsewhere meanwhile', async (t) => {
    const V = { layoutVersion: 2, layoutEpoch: 0, blocks: [{}, {}] };
    // [what, its call, the control it was pressed on, where the focus goes when nobody moved it]
    for (const [name, act, call, from, to] of [
        ['down, on the toolbar', (b) => b.move(0, 1, true), 'moveDown', 'barDown', 'barDown'],
        ['down, on the row', (b) => b.move(0, 1), 'moveDown', 'rowDown', 'rowDown'],
        ['delete, on the row', (b) => b.remove(1), 'removeBlock', 'rowDrop', 'pick'],
        ['delete, on the toolbar', (b) => b.remove(1, true), 'removeBlock', 'barDrop', 'frame_a'],
        ['the only step undone', (b) => b.step(-1), 'restoreLayout', 'undo', 'redo'],
        ['«Hoàn tác» of a delete', (b) => { b.toast = { at: 2 }; return b.toastUndo(); }, 'restoreLayout', 'toast', 'undo'],
    ]) {
        for (const away of [false, true]) {
            const { b, doc, el } = liveBuilder(t);
            const its = Object.fromEntries(['barDown', 'rowDown', 'rowDrop', 'barDrop', 'pick', 'undo', 'redo', 'toast', 'other'].map((n) => [n, el(n)]));
            Object.assign(b.$refs, { undo: its.undo, redo: its.redo, bar: { querySelector: () => its.barDown, contains: () => false } });
            b.$root = { querySelector: (s) => (s.startsWith('[data-pb-move') ? its.rowDown : s.startsWith('[data-pb-pick') && call !== 'restoreLayout' ? its.pick : null) };
            b.$wire = { ...V, [call]: async () => { doc.activeElement = away ? its.other : doc.body; return 3; } };
            b.hist = history({ json: '[]', v: 1, sel: null }, 0);
            record(b.hist, { json: '[{}]', v: 2, sel: null });
            doc.activeElement = its[from];
            await act(b);
            await new Promise((r) => setTimeout(r));
            assert.equal(doc.activeElement.name, away ? 'other' : to, `${name}, ${away ? 'the member elsewhere' : 'nobody moved it'}`);
        }
    }
});

test('«Lên» and «Xuống» pressed again while the block is on its way move it as many places', async (t) => {
    const rig = (n, sel) => {
        const { b } = liveBuilder(t, { count: n });
        const calls = [];
        const land = [];
        const go = (name) => (i) => new Promise((ok, no) => {
            calls.push([name, i]);
            land.push({ ok, no });
        });
        b.$wire = { layoutVersion: 2, layoutEpoch: 0, blocks: Array.from({ length: n }, () => ({})), moveUp: go('up'), moveDown: go('down') };
        b.$root = { querySelector: () => null };
        b.hist = history({ json: '[]', v: 1, sel: null }, 0);
        b.sel = sel;
        const tick = () => new Promise((r) => setTimeout(r));

        return { b, calls, tick, next: async () => { while (!land.length) { await tick(); } land.shift().ok(); await tick(); await tick(); } };
    };

    const one = rig(6, 1);
    const all = one.b.move(1, 1);
    await one.tick();
    assert.deepEqual([one.b.moveOff(1), one.b.moveOff(2)], [false, true], 'the buttons of that block alone stay on');
    one.b.move(1, 1);
    one.b.move(1, 1);
    one.b.move(3, 1);
    await one.next();
    assert.deepEqual([one.b.sel, one.b.busy, one.b.moveOff(2), one.b.moveOff(1)], [2, true, false, true], 'they are where the block is now');
    await one.next();
    await one.next();
    await all;
    assert.deepEqual([one.calls, one.b.sel, one.b.busy, one.b.moving], [[['down', 1], ['down', 2], ['down', 3]], 4, false, null]);

    const back = rig(4, 1);
    const undone = back.b.move(1, 1);
    await back.tick();
    back.b.move(1, 1);
    back.b.move(1, -1);
    await back.next();
    await undone;
    assert.deepEqual([back.calls, back.b.sel], [[['down', 1]], 2], 'up and down take each other away');

    const end = rig(3, 1);
    const last = end.b.move(1, 1);
    await end.tick();
    for (let k = 0; k < 4; k++) {
        end.b.move(1, 1);
    }
    await end.next();
    await last;
    assert.deepEqual([end.calls.length, end.b.sel, end.b.busy], [1, 2, false], 'nothing past the end of the page');

    const past = rig(3, 1);
    const over = past.b.move(1, -1);
    await past.tick();
    past.b.move(1, -1);
    past.b.move(1, 1);
    await past.next();
    await past.next();
    await over;
    assert.deepEqual([past.calls, past.b.sel], [[['up', 1], ['down', 0]], 1], 'a press past the end takes nothing from the next one');

    const short = rig(4, 1);
    const gone = short.b.move(1, 1);
    await short.tick();
    short.b.move(1, 1);
    short.b.liveCount = () => 3;
    await short.next();
    await Promise.race([gone, short.tick().then(short.tick)]);
    assert.deepEqual([short.calls, short.b.sel, short.b.busy], [[['down', 1]], 2, false], 'a page that got shorter meanwhile ends the move');

    const other = rig(3, 0);
    const mine = other.b.move(0, 1);
    await other.tick();
    other.b.sel = 1;
    await other.next();
    await mine;
    assert.equal(other.b.sel, 0, 'the neighbour chosen meanwhile stays the chosen one, where it is now');

    const keys = rig(5, 1);
    const focused = [];
    keys.b.rowFocus = (at, step) => focused.push([at, step]);
    const held = keys.b.move(1, 1);
    await keys.tick();
    keys.b.move(1, 1);
    await keys.next();
    assert.deepEqual(focused, [[2, 1]], 'on its way still, the focus is already on the row where the block is');
    await keys.next();
    await held;
    await keys.tick();
    assert.deepEqual(focused, [[2, 1], [3, 1]]);

    const lost = rig(6, 1);
    const cut = lost.b.move(1, 1);
    await lost.tick();
    lost.b.move(1, 1);
    lost.b.$wire.moveDown = () => Promise.reject(new Error('gone'));
    await lost.next();
    await cut;
    assert.deepEqual([lost.b.sel, lost.b.busy, lost.b.moving], [2, false, null], 'a call that is lost leaves the block where the last one put it');
});

test('a panel field that says late that it changed does not close the words open on the page', (t) => {
    const { b } = liveBuilder(t);
    const sent = [];
    b.flush = async () => sent.push('flush');
    for (const [typing, dirty, want] of [[{ i: 0 }, false, 0], [{ i: 0 }, true, 1], [null, false, 1], [null, true, 1]]) {
        sent.length = 0;
        Object.assign(b, { typing, dirty });
        b.fieldLeft();
        assert.equal(sent.length, want, `typing ${!!typing}, unsent ${dirty}`);
    }
});

test('a block pressed on the page while «Chuyển xuống» is on its way is chosen once it landed', async (t) => {
    const { b, did, from, send } = pressed(t);
    const bar = document.body.appendChild(document.createElement('div'));
    bar.innerHTML = '<button data-pb-bar-down></button>';
    b.$refs.bar = bar;
    b.sel = 0;
    bar.firstChild.focus();
    let done;
    b.$wire.moveDown = () => new Promise((r) => (done = r));
    const moving = b.move(0, 1, true);
    await new Promise((r) => setTimeout(r));
    const land = send();
    b.$refs.frame_a.focus();
    from({ type: 'select', i: 2 });
    land(['bbbbbb', 'aaaaaa', 'cccccc']);
    done();
    await moving;
    assert.equal(document.activeElement, b.$refs.frame_a);
    b.pressLater(); // (as `busy` ends)
    assert.deepEqual(did, [['select', 2, false]]);
});

test('«Soạn thảo» and what it opens leave the focus where the member put it while they were on their way', async (t) => {
    for (const [act, away] of [['open', true], ['close', true], ['add', true], ['add', false]]) {
        const { b, log } = proseRig(t);
        const other = { focus() {}, isConnected: true };
        const was = document.activeElement;
        if (act !== 'open') {
            await b.openProse(1);
            await new Promise((r) => setTimeout(r));
        }
        log.length = 0;
        const taken = [];
        b.$refs.h1fo = { focus: () => taken.push('h1fo'), getClientRects: () => [{}] };
        b.flush = async () => {
            if (away) {
                document.activeElement = other;
            }
        };
        b.$wire = { ...b.$wire, addBlock: async () => 1 };
        await (act === 'open' ? b.openProse(1) : act === 'close' ? b.closeProse(2) : b.addProse());
        await new Promise((r) => setTimeout(r));
        assert.deepEqual([log.filter((x) => Array.isArray(x)), taken], [away ? [] : [['focus', 1]], []], act);
        document.activeElement = was;
    }
});

const DIALOG = {
    'p:a': ['bang gia', 'bang gia ban hang', 0, 2],
    'p:b': ['lien he', 'lien he ban hang', 0, 0],
    'p:c': ['ban do', 'ban do lien he', 1, 1],
    'type:cta': ['keu goi', 'keu goi hanh dong lien he', 'blank', 0],
};
const drawn = (v) => v.sections.map((s) => [s.head, s.keys]);

test('lists the most picked first, in their places, then by group, empty blocks or everything', () => {
    assert.deepEqual(drawn(dialogSections(DIALOG, 'hot', '')), [['hot', ['p:c', 'p:a']]]);
    assert.deepEqual(drawn(dialogSections(DIALOG, '0', '')), [['0', ['p:a', 'p:b']]]);
    assert.deepEqual(drawn(dialogSections(DIALOG, 'blank', '', true)), [['blank', ['type:cta']]]);
    assert.deepEqual(drawn(dialogSections(DIALOG, 'all', '', true)), [['0', ['p:a', 'p:b']], ['1', ['p:c']], ['blank', ['type:cta']]]);
    // nothing marked as often picked: everything, never an empty dialog
    assert.deepEqual(drawn(dialogSections({ x: ['x', 'x', 0, 0] }, 'hot', '')), [['0', ['x']]]);
});

test('a search looks through everything whatever chip is pressed, empty blocks under their own heading', () => {
    const v = dialogSections(DIALOG, 'blank', 'Liên hệ', true);
    assert.deepEqual(drawn(v), [['results', ['p:b', 'p:c']], ['blank', ['type:cta']]]);
    assert.equal(v.n, 3);
    assert.deepEqual(drawn(dialogSections(DIALOG, 'hot', 'lien he')), [['0', ['p:b']], ['1', ['p:c']]]);
    assert.equal(dialogSections(DIALOG, 'hot', 'khong co', true).n, 0);
});

test('moves the headings and cards into the order drawn and hides the rest', () => {
    const el = (data) => ({ dataset: data, hidden: false });
    const grid = { children: [el({ head: '0' }), el({ key: 'p:a' }), el({ key: 'p:b' }), el({ head: 'hot' }), el({ key: 'p:c' })] };
    grid.appendChild = (node) => grid.children.push(...grid.children.splice(grid.children.indexOf(node), 1));
    placeCards(grid, [{ head: 'hot', keys: ['p:c', 'p:a'] }]);
    const seen = grid.children.filter((node) => !node.hidden).map((node) => node.dataset.key ?? node.dataset.head);
    assert.deepEqual(seen, ['hot', 'p:c', 'p:a']);
});

test('draws a picture from the kinds of a block, for a whole page or the first three of a block', async () => {
    const { thumbSvg, thumbStyle } = await import('../../resources/js/builder-thumbs.js');
    const page = thumbSvg([['hero'], ['features', { heading: 1, items: 6 }], ['hero_slider', { list: 1, ads: 2 }], ['no_such_kind']], 190, { image: '#123456' });
    assert.match(page, /viewBox="0 0 160 190"/);
    assert.ok(page.includes('#123456'), 'the website colours are the ones drawn');
    assert.ok(!/NaN|undefined/.test(page));
    for (const file of ['templates.json', 'block-presets.json']) {
        const items = JSON.parse(readFileSync(new URL(`../../database/page-templates/${file}`, import.meta.url), 'utf8')).items;
        items.forEach((item) => assert.ok(!/NaN|undefined/.test(thumbSvg(item.body.vi.map((b) => [b.type, {}]), 90)), item.key));
    }
    assert.match(thumbStyle([['cta']], 90, {}), /^background:#fff url\("data:image\/svg\+xml,[^'"]+"\)/);
});

test('keeps the sentence about the page frame in the question, only when the editor sent one', () => {
    const say = { ask_title: 'a', ask_text: 'b', ask_text_some: 'c', ask_replace: 'd' };
    assert.equal(askFor('k', { n: 1, m: 2, frame: 'Khung đổi' }, say).frame, 'Khung đổi');
    assert.ok(!('frame' in askFor('k', { n: 1, m: 2 }, say)));
});
