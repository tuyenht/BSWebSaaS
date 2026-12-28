// «Kết quả tìm kiếm»'s keys (resources/js/admin-search-page.js): where ↑ ↓ Esc send the focus.
// `node --test tests/js/admin-search-page.test.mjs`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bsSearchWait, step, waitText } from '../../resources/js/admin-search-page.js';

test('↓ from the field goes to the first row, then on row by row, and stops at the last', () => {
    assert.deepEqual(step('ArrowDown', -1, 3, true), { to: 0, clear: false });
    assert.deepEqual(step('ArrowDown', 0, 3, true), { to: 1, clear: false });
    assert.deepEqual(step('ArrowDown', 1, 3, true), { to: 2, clear: false });
    assert.equal(step('ArrowDown', 2, 3, true), null);
    // no rows: the caret stays in the field
    assert.equal(step('ArrowDown', -1, 0, true), null);
});

test('↑ goes back a row, and from the first row to the field', () => {
    assert.deepEqual(step('ArrowUp', 2, 3, true), { to: 1, clear: false });
    assert.deepEqual(step('ArrowUp', 0, 3, true), { to: 'input', clear: false });
    // in the field ↑ is the field's own
    assert.equal(step('ArrowUp', -1, 3, true), null);
});

test('Esc on a row goes back to the field; Esc in the field clears what is typed, once', () => {
    assert.deepEqual(step('Escape', 1, 3, true), { to: 'input', clear: false });
    assert.deepEqual(step('Escape', -1, 3, true), { to: null, clear: true });
    assert.equal(step('Escape', -1, 0, false), null);
});

test('keys outside the field and the rows, and every other key, are left alone', () => {
    assert.equal(step('ArrowDown', null, 3, true), null);
    assert.equal(step('Escape', null, 3, true), null);
    assert.equal(step('Enter', 0, 3, true), null);
    assert.equal(step('Tab', -1, 3, true), null);
});

test('«Tìm hơi nhanh»: the line and the button count the limiter\'s seconds down, and at 0 the page searches again', () => {
    let tick = null;
    let stopped = 0;
    let searched = 0;
    const part = bsSearchWait(3, { setInterval: (fn) => { tick = fn; return 1; }, clearInterval: () => { stopped++; } });
    part.$wire = { searchAgain: () => { searched++; } };
    part.init();
    const pair = ['Tìm lại sau 1 giây', 'Tìm lại sau __N__ giây'];
    assert.equal(part.say(pair), 'Tìm lại sau 3 giây');
    tick();
    assert.equal(part.say(pair), 'Tìm lại sau 2 giây');
    tick();
    assert.equal(part.say(['Search again in 1 second', 'Search again in __N__ seconds']), 'Search again in 1 second');
    assert.equal(searched, 0);
    tick();
    assert.equal(searched, 1);
    assert.equal(stopped, 1);
    assert.equal(part.timer, null);
    assert.equal(waitText(pair, 40), 'Tìm lại sau 40 giây');
});
