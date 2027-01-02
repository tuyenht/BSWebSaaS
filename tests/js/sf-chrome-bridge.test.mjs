// What the preview frame of the header and footer tells the admin page and does for it
// (resources/js/sf-chrome-bridge.js). `node --test tests/js/sf-chrome-bridge.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const ORIGIN = 'https://site.test';
const NONCE = 'b'.repeat(32);
const wait = (ms) => new Promise((done) => setTimeout(done, ms));
let runs = 0;

const PAGE = `<header>
    <div data-ch="top" data-r="0,0,300,40"><div class="sf-container" data-wide="380,300"><span data-ch="top.0.tel" data-r="10,5,80,20"></span><span data-ch="top.0.gone" data-r="0,0,0,0"></span></div></div>
    <button data-menu-toggle aria-expanded="false"></button>
</header><main><a href="/x">x</a><form></form></main><footer><div data-ch="top" data-r="0,500,300,90"></div></footer>`;

/** The frame with $html in it; `sent`: what the admin page was told. */
async function frame(t, { html = PAGE, meta = `<meta name="bs-ch" content="${NONCE}">`, framed = true } = {}) {
    const dom = new JSDOM(`<!doctype html><html><head>${meta}</head><body>${html}</body></html>`, { url: `${ORIGIN}/preview`, pretendToBeVisual: true });
    const w = dom.window;
    const sent = [];
    const parent = { postMessage: (m, to) => sent.push({ ...m, to }) };
    if (framed) {
        Object.defineProperty(w, 'parent', { value: parent, configurable: true });
    }
    w.Element.prototype.getBoundingClientRect = function () {
        const [left, top, width, height] = (this.dataset?.r ?? '0,0,0,0').split(',').map(Number);

        return { left, top, width, height };
    };
    w.Element.prototype.getClientRects = () => [1];
    for (const [name, n] of [['scrollWidth', 0], ['clientWidth', 1]]) {
        Object.defineProperty(w.Element.prototype, name, { get() { return Number((this.dataset?.wide ?? '0,0').split(',')[n]); } });
    }
    w.ResizeObserver = class { observe() {} };
    const names = ['window', 'document', 'getComputedStyle', 'requestAnimationFrame', 'ResizeObserver'];
    const kept = names.map((n) => globalThis[n]);
    const put = (values) => names.forEach((n, k) => { globalThis[n] = values[k]; });
    put([w, w.document, w.getComputedStyle.bind(w), w.requestAnimationFrame.bind(w), w.ResizeObserver]);
    t.after(() => {
        put(kept);
        w.close();
    });
    await import(`../../resources/js/sf-chrome-bridge.js?run=${++runs}`);
    const tell = async (data, { source = parent, origin = ORIGIN, nonce = NONCE } = {}) => {
        const e = new w.MessageEvent('message', { data: { ...data, nonce }, origin });
        Object.defineProperty(e, 'source', { value: source });
        w.dispatchEvent(e);
        await wait(40);
    };

    return { w, doc: w.document, sent, tell };
}

test('says where each part that is seen stands, in the header or the footer, and how far a row runs over', async (t) => {
    const { sent } = await frame(t);

    assert.equal(sent.length, 1);
    assert.equal(sent[0].type, 'ready');
    assert.equal(sent[0].nonce, NONCE);
    assert.equal(sent[0].to, ORIGIN);
    assert.deepEqual(sent[0].boxes, [
        { ch: 'top', part: 'header', x: 0, y: 0, w: 300, h: 40, spill: 80 },
        { ch: 'top.0.tel', part: 'header', x: 10, y: 5, w: 80, h: 20 },
        { ch: 'top', part: 'footer', x: 0, y: 500, w: 300, h: 90, spill: 0 },
    ]);
});

test('says nothing in a page that is no preview, or not in a frame', async (t) => {
    assert.equal((await frame(t, { meta: '' })).sent.length, 0);
    assert.equal((await frame(t, { framed: false })).sent.length, 0);
});

test('keeps room under the row asked for, in its own part, and takes it away', async (t) => {
    const { doc, tell } = await frame(t);
    const foot = doc.querySelector('footer [data-ch]');

    await tell({ type: 'gap', part: 'footer', at: 'top', height: 120 });
    assert.equal(foot.nextElementSibling?.style.height, '120px');
    await tell({ type: 'gap' });
    assert.equal(foot.nextElementSibling, null);
});

test('opens and closes the phone menu, once, and only for the admin page', async (t) => {
    const { doc, tell } = await frame(t);
    const toggle = doc.querySelector('[data-menu-toggle]');
    let presses = 0;
    toggle.addEventListener('click', () => {
        presses++;
        toggle.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') !== 'true'));
    });

    await tell({ type: 'drawer', open: true }, { nonce: 'c'.repeat(32) });
    await tell({ type: 'drawer', open: true }, { origin: 'https://other.test' });
    await tell({ type: 'drawer', open: true }, { source: {} });
    assert.equal(presses, 0);
    await tell({ type: 'drawer', open: true });
    await tell({ type: 'drawer', open: true });
    assert.equal(presses, 1);
    await tell({ type: 'drawer', open: false });
    assert.equal(presses, 2);
});

test('follows no link and sends no form', async (t) => {
    const { w, doc } = await frame(t);

    assert.equal(doc.querySelector('a').dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true })), false);
    assert.equal(doc.querySelector('form').dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true })), false);
});
