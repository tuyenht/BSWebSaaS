// The filter sheet of the official documents' list (resources/js/sf-legal.js), in a DOM without a browser
// (no popover and no layout there, so both are stood in for; no `popover` attribute, which would make
// its controls unfocusable there): `node --test tests/js/sf-legal.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

let load = 0;

async function page() {
    const dom = new JSDOM(`<!doctype html><body>
        <form class="sf-legal__find"><input name="q" value="15"><button type="button" id="filter">Lọc</button></form>
        <form class="sf-legal__form"><div id="sf-legal-sheet" role="group">
            <button type="button" id="close">x</button><input name="q" id="inner" value="15"><select id="year"></select>
            <button type="submit" id="apply">Lọc</button><a id="gone" href="/">hidden</a>
        </div></form>
        <a href="/behind" id="behind">behind</a>
    </body>`);
    const { window } = dom;
    const doc = window.document;
    const sheet = doc.getElementById('sf-legal-sheet');
    let open = false;
    let widen;
    const toggle = (to) => {
        const event = new window.Event('beforetoggle');
        event.newState = to ? 'open' : 'closed';
        sheet.dispatchEvent(event);
        open = to;
    };
    sheet.showPopover = () => toggle(true);
    sheet.hidePopover = () => toggle(false);
    sheet.matches = () => open;
    sheet.querySelectorAll('a, button, input, select').forEach((el) => {
        el.getClientRects = () => (el.id === 'gone' ? [] : [{}]);
    });
    window.matchMedia = () => ({ addEventListener: (type, listener) => (widen = listener) });
    globalThis.window = window;
    globalThis.document = doc;
    await import(`../../resources/js/sf-legal.js?run=${++load}`);

    return {
        doc,
        sheet,
        outer: doc.querySelector('.sf-legal__find input'),
        inner: doc.getElementById('inner'),
        isOpen: () => open,
        widen: (matches) => widen({ matches }),
        type: (input, words) => {
            input.value = words;
            input.dispatchEvent(new window.Event('input', { bubbles: true }));
        },
        tab: (shiftKey = false) => {
            const event = new window.KeyboardEvent('keydown', { key: 'Tab', shiftKey, bubbles: true, cancelable: true });
            doc.activeElement.dispatchEvent(event);

            return event.defaultPrevented ? doc.activeElement.id : 'browser';
        },
    };
}

test('the two search boxes always say the same, whichever is typed in', async () => {
    const { sheet, outer, inner, type } = await page();
    type(outer, '15/2026');
    assert.equal(inner.value, '15/2026');
    sheet.showPopover();
    type(inner, 'nội quy');
    assert.equal(outer.value, 'nội quy');
});

test('opening the sheet takes the words typed before the script ran', async () => {
    const { sheet, outer, inner } = await page();
    outer.value = 'sớm';
    sheet.showPopover();
    assert.equal(inner.value, 'sớm');
});

test('the open sheet is a modal dialog, the closed one a plain group', async () => {
    const { sheet } = await page();
    sheet.showPopover();
    assert.equal(sheet.getAttribute('role'), 'dialog');
    assert.equal(sheet.getAttribute('aria-modal'), 'true');
    sheet.hidePopover();
    assert.equal(sheet.getAttribute('role'), 'group');
    assert.equal(sheet.hasAttribute('aria-modal'), false);
});

test('Tab goes round the controls the open sheet shows, and is left alone while it is closed', async () => {
    const { doc, sheet, tab } = await page();
    doc.getElementById('filter').focus();
    assert.equal(tab(), 'browser');

    sheet.showPopover();
    assert.deepEqual([tab(), tab(), tab(), tab(), tab()], ['close', 'inner', 'year', 'apply', 'close']);
    assert.equal(tab(true), 'apply');
    doc.getElementById('behind').focus();
    assert.equal(tab(), 'close');
});

test('a window that grows past the sheet closes it, a narrower one does not', async () => {
    const { sheet, widen, isOpen } = await page();
    sheet.showPopover();
    widen(false);
    assert.equal(isOpen(), true);
    widen(true);
    assert.equal(isOpen(), false);
});
