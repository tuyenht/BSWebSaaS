// The one-row toolbar of the admin lists (resources/js/admin-list-tools.js): how many filter buttons stand on the
// row before «Lọc thêm», and where an opened panel goes so that no edge hides it.
// `node --test tests/js/admin-list-tools.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('<!doctype html><html><body></body></html>');
for (const k of ['document', 'getComputedStyle']) {
    globalThis[k] = window[k];
}
globalThis.window = window;
await import('../../resources/js/admin-list-tools.js');
const { fitCount, placeLeft, fit } = globalThis.window.bsListTools;

test('every button stands on the row while there is room, an exact fit included', () => {
    assert.equal(fitCount([100, 100, 100], 8, 316, 90), 3);
    assert.equal(fitCount([], 8, 0, 90), 0);
});

test('the last ones leave first, and «Lọc thêm» takes its own room', () => {
    // 1px short: two buttons and «Lọc thêm» need 100 + 8 + 100 + 8 + 90 = 306
    assert.equal(fitCount([100, 100, 100], 8, 315, 90), 2);
    assert.equal(fitCount([100, 100, 100], 8, 305, 90), 1);
    assert.equal(fitCount([100, 100, 100], 8, 120, 90), 0);
});

test('a narrow button never jumps the queue past a wide one that did not fit', () => {
    assert.equal(fitCount([100, 300, 40], 8, 300, 90), 1);
});

test('with a section only the sheet holds, «Lọc thêm» keeps its room even when every button fits', () => {
    assert.equal(fitCount([100, 100], 8, 306, 90, true), 2);
    assert.equal(fitCount([100, 100], 8, 305, 90, true), 1);
});

test('a panel opens to the right, else to the left, else inside the room', () => {
    assert.equal(placeLeft({ left: 100, right: 200 }, 300, 8, 992), 0);
    assert.equal(placeLeft({ left: 800, right: 900 }, 300, 8, 992), -200);
    // neither side has 300: centred in 8…352, so it starts at 30
    assert.equal(placeLeft({ left: 150, right: 250 }, 300, 8, 352), -120);
    // wider than the room: from its start edge
    assert.equal(placeLeft({ left: 50, right: 100 }, 400, 8, 312), -42);
});

// «fit» in a DOM with stubbed widths: no layout engine, so each box says how wide it is and when it is on screen.
// Three section buttons of 100 (gap 8), «Lọc thêm» 90 wide (110 with a count), a room of `avail`.
const row = (avail, { open = null, counted = false } = {}) => {
    window.Alpine = { $data: (el) => ({ open: el.dataset.i === String(open) }) };
    const root = document.createElement('div');
    root.className = 'list-filters';
    root.style.columnGap = '8px';
    root.innerHTML = [0, 1, 2].map((i) => `<div data-lf-sec data-lf-host data-i="${i}"><button></button><div data-lf-pop></div></div>`).join('')
        + '<div data-lf-one style="font-size: 10px"><button data-lf data-more="Lọc thêm" data-more-on="Lọc thêm (:n)"><span data-lf-n>1</span></button></div>';
    document.body.append(root);
    const one = root.querySelector('[data-lf-one]');
    const box = (el, width, on) => {
        el.getBoundingClientRect = () => ({ width, left: 0, right: width, top: 0, bottom: 20, height: 20 });
        el.getClientRects = () => (on() ? [{}] : []);
    };
    box(root, avail, () => true);
    box(one, counted ? 110 : 90, () => root.dataset.fmore === '1');
    box(one.querySelector('[data-lf-n]'), 20, () => counted && root.dataset.fmore === '1');
    root.querySelectorAll('[data-lf-sec]').forEach((sec) => {
        box(sec, 100, () => !sec.hasAttribute('data-ov'));
        box(sec.querySelector('[data-lf-pop]'), 200, () => !sec.hasAttribute('data-ov') && sec.dataset.i === String(open));
    });
    return root;
};
const hidden = (root) => [...root.querySelectorAll('[data-lf-sec]')].filter((el) => el.hasAttribute('data-ov')).map((el) => el.dataset.i).join();

test('buttons that do not fit go, the last first', () => {
    const root = row(300);
    fit(root);
    assert.equal(root.dataset.fmore, '1');
    assert.equal(hidden(root), '1,2');
});

test('an open panel keeps its button on the row, and another one gives way', () => {
    const root = row(300, { open: 1 });
    fit(root);
    assert.equal(hidden(root), '0,2');
    assert.equal(root.querySelector('[data-lf-sec][data-i="1"] [data-lf-pop]').getClientRects().length, 1);
});

test('the open button stays when the room narrows under it, and goes once the panel is closed', () => {
    const root = row(220, { open: 2 });
    fit(root);
    assert.equal(hidden(root), '0,1');
    const closed = row(220);
    fit(closed);
    assert.equal(hidden(closed), '1,2');
});

test('a count that appears on «Lọc thêm» while a panel is open hides neither the panel nor the button', () => {
    const after = row(300, { open: 1, counted: true });
    fit(after);
    assert.equal(hidden(after), '0,2');
    assert.equal(after.querySelector('[data-lf-sec][data-i="1"] [data-lf-pop]').getClientRects().length, 1);
});

test('the open button stays even where it and «Lọc thêm» together are wider than the room', () => {
    const root = row(150, { open: 2 });
    fit(root);
    assert.equal(hidden(root), '0,1');
});
