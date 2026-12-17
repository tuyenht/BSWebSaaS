// The one-row toolbar of the admin lists (resources/js/admin-list-tools.js): how many filter buttons stand on the
// row before «Lọc thêm», and where an opened panel goes so that no edge hides it.
// `node --test tests/js/admin-list-tools.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.window = { innerWidth: 1000, innerHeight: 700 };
await import('../../resources/js/admin-list-tools.js');
const { fitCount, placeLeft } = globalThis.window.bsListTools;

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
