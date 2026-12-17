// The click-to-load map (resources/js/sf-map.js): the server prints a placeholder with a real button and
// the map's address in data-src; the press puts a sandboxed, named frame in the same box and moves the
// focus to the block's heading (else the box). Run against a DOM without a browser: `node --test tests/js/sf-map.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

let load = 0;

const box = (src, focus = 'h-x') => `<h2 id="h-x">Liên hệ</h2><a class="sf-map__btn sf-map__open" href="https://www.google.com/maps/search/?api=1&amp;query=x" target="_blank" rel="noopener">Mở Google Maps</a>
<div class="sf-map__col"><div class="sf-map sf-map__box" data-sf-map data-src="${src}" data-title="Bản đồ xưởng"${focus ? ` data-focus="${focus}"` : ''}>
    <button type="button" class="sf-map__btn">Xem bản đồ</button><p class="sf-map__note">Bản đồ tải khi bạn bấm</p>
</div></div>`;

async function page(html) {
    const dom = new JSDOM(`<!doctype html><body>${html}</body>`, { url: 'https://example.test/' });
    globalThis.document = dom.window.document;
    globalThis.window = dom.window;
    await import(`../../resources/js/sf-map.js?run=${++load}`);

    return dom.window.document;
}

test('nothing is loaded before the press', async () => {
    const doc = await page(box('https://www.google.com/maps/embed?pb=1'));
    assert.equal(doc.querySelectorAll('iframe').length, 0);
    assert.ok(doc.querySelector('.sf-map__box button'));
});

test('the press puts a sandboxed, named frame in the same box and focuses the heading', async () => {
    const doc = await page(box('https://www.google.com/maps/embed?pb=1'));
    const map = doc.querySelector('[data-sf-map]');
    doc.querySelector('.sf-map__box button').click();

    const frame = map.querySelector('iframe');
    assert.ok(frame);
    assert.equal(frame.getAttribute('src'), 'https://www.google.com/maps/embed?pb=1');
    assert.equal(frame.title, 'Bản đồ xưởng');
    assert.equal(frame.getAttribute('sandbox'), 'allow-scripts allow-same-origin allow-popups');
    assert.equal(frame.className, 'sf-map__frame');
    assert.equal(map.children.length, 1);                       // the button and the note gave way
    assert.ok(map.classList.contains('sf-map__box--on'));
    assert.equal(doc.activeElement, doc.getElementById('h-x'));   // the heading, not the frame
    assert.ok(doc.getElementById('h-x').compareDocumentPosition(frame) & 4);   // the frame comes after it
    assert.ok(doc.querySelector('.sf-map__open'));              // the link stays
});

test('a block without a heading focuses the map region', async () => {
    for (const focus of ['', 'missing-id']) {
        const doc = await page(box('https://www.google.com/maps/embed?pb=1', focus));
        const map = doc.querySelector('[data-sf-map]');
        doc.querySelector('.sf-map__box button').click();
        assert.equal(doc.activeElement, map, focus);
        assert.ok(map.querySelector('iframe'));
    }
});

test('an address that is not a web link never becomes a frame', async () => {
    for (const src of ['javascript:alert(1)', '//evil.example/x', '']) {
        const doc = await page(box(src));
        doc.querySelector('.sf-map__box button').click();
        assert.equal(doc.querySelectorAll('iframe').length, 0, src);
    }
});
