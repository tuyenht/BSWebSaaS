// The lists of a header or footer row (<details class="sf-rw__pop">) in the storefront script: Escape closes the
// one that is open and gives the focus back to its button; a click outside, or the focus moving on, closes it too.
// In a DOM without a browser: `node --test tests/js/sf-rows-lists.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

let load = 0;

async function start(lists = true) {
    const pop = (id) => `<details class="sf-rw__pop" id="${id}"><summary id="${id}-b">Số khác</summary><ul><li><a id="${id}-a" href="/x">Một</a></li></ul></details>`;
    const dom = new JSDOM(`<!doctype html><html lang="vi"><body><header>${lists ? pop('a') + pop('b') : ''}</header><main><details id="faq" open><summary>Câu hỏi</summary></details><a id="behind" href="/">Trang</a></main></body></html>`, { url: 'https://a.test/' });
    const w = dom.window;
    w.matchMedia = () => ({ matches: false, addEventListener() {} });
    for (const name of ['window', 'document', 'location', 'navigator', 'CustomEvent', 'matchMedia', 'localStorage']) {
        Object.defineProperty(globalThis, name, { value: w[name], configurable: true, writable: true });
    }
    await import(`../../resources/js/storefront.js?lists=${++load}`);
    const d = w.document;
    return { d, el: (id) => d.getElementById(id), key: (id, type, key) => d.getElementById(id).dispatchEvent(new w.KeyboardEvent(type, { key, bubbles: true, cancelable: true })) };
}

test('Escape closes the open list and the focus goes back to its button', async () => {
    const p = await start();
    let heard = 0;
    p.d.addEventListener('keydown', () => heard++);
    p.el('a').open = true;
    p.el('a-a').focus();
    p.key('a-a', 'keydown', 'Escape');
    assert.equal(p.el('a').open, false);
    assert.equal(p.d.activeElement, p.el('a-b'));
    assert.equal(heard, 0, 'the phone menu around it stays open');
    p.key('a-b', 'keydown', 'Escape');
    assert.equal(heard, 1, 'a closed list leaves the key to the page');
});

test('a click outside closes it, one inside does not, and another list takes its place', async () => {
    const p = await start();
    p.el('a').open = true;
    p.el('a-a').addEventListener('click', (event) => event.preventDefault());
    p.el('a-a').click();
    assert.equal(p.el('a').open, true);
    p.el('b-b').click();
    assert.equal(p.el('a').open, false);
    p.el('b').open = true;
    p.el('behind').addEventListener('click', (event) => event.preventDefault());
    p.el('behind').click();
    assert.equal(p.el('b').open, false);
});

test('the focus moving on closes it, moving inside does not', async () => {
    const p = await start();
    p.el('a').open = true;
    p.key('a-a', 'keyup', 'Tab');
    assert.equal(p.el('a').open, true);
    p.key('behind', 'keyup', 'Tab');
    assert.equal(p.el('a').open, false);
});

test('a page without rows keeps its own <details> as they are', async () => {
    const p = await start(false);
    p.key('behind', 'keyup', 'Tab');
    p.el('behind').dispatchEvent(new p.d.defaultView.MouseEvent('click', { bubbles: true, cancelable: true }));
    assert.equal(p.el('faq').open, true);
});
