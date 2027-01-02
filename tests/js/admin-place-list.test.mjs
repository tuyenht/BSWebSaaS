// The list of «Địa điểm & chi nhánh» (resources/js/admin-settings-nav.js, bsPlaceList): the box that finds a
// place, and where the focus goes. `node --test tests/js/admin-place-list.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://site.test/admin/settings/places' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
const doc = dom.window.document;
dom.window.HTMLElement.prototype.scrollIntoView = () => {};
// jsdom lays nothing out: an element counts as shown unless it, or what holds it, is display:none
Object.defineProperty(dom.window.HTMLElement.prototype, 'offsetParent', {
    get() {
        return this.closest('[style*="display: none"]') ? null : (this.parentElement ?? null);
    },
});
const parts = {};
dom.window.Alpine = { data: (name, make) => { parts[name] = make; } };
await import('../../resources/js/admin-settings-nav.js');
doc.dispatchEvent(new dom.window.Event('alpine:init'));

// the server's redraw, as Livewire tells it
const hooks = new Set();
dom.window.Livewire = {
    hook(name, run) {
        assert.equal(name, 'morphed');
        hooks.add(run);

        return () => hooks.delete(run);
    },
};
const redrawn = (el) => hooks.forEach((run) => run({ el }));
// what Alpine shows a frame later is there by then
const settled = () => new Promise((then) => { setTimeout(then, 5); });

function list(html) {
    doc.body.innerHTML = `<div id="root">${html}</div>`;
    const asked = [];
    // the getters stay live, as Alpine keeps them
    const it = parts.bsPlaceList();
    it.$root = doc.getElementById('root');
    it.$nextTick = (then) => then();
    it.$wire = { showError: () => asked.push('showError') };
    it.init();

    return { it, asked, rows: [...doc.querySelectorAll('[data-find]')] };
}

const ROWS = '<div data-find="Kho Hải Phòng Hai Phong warehouse Số 5 Lê Lợi"></div><div data-find="Văn phòng Đà Nẵng"></div>';

test('finds a place by any of its words, accents and case aside', () => {
    const { it, rows } = list(ROWS);
    const found = (q) => {
        it.q = q;

        return [rows.map((el) => it.hit(el)), it.none];
    };
    assert.deepEqual(found(''), [[true, true], false]);
    assert.deepEqual(found('hai phong'), [[true, false], false]);
    assert.deepEqual(found('ĐÀ NẴNG'), [[false, true], false]);
    assert.deepEqual(found('da nang'), [[false, true], false]);
    assert.deepEqual(found('warehouse'), [[true, false], false]);
    assert.deepEqual(found('cần thơ'), [[false, false], true]);
    assert.deepEqual(found('   '), [[true, true], false]);
});

test('a place found stays while it is renamed, and its new name is found next', () => {
    const { it, rows } = list(ROWS);
    it.q = 'da nang';
    assert.deepEqual([rows.map((el) => it.hit(el)), it.none], [[false, true], false]);
    rows[1].dataset.find = 'Văn phòng Huế';
    redrawn(doc.body);
    assert.deepEqual([rows.map((el) => it.hit(el)), it.none], [[false, true], false]);
    it.q = 'hue';
    assert.deepEqual([rows.map((el) => it.hit(el)), it.none], [[false, true], false]);
    it.q = 'da nang';
    assert.deepEqual([rows.map((el) => it.hit(el)), it.none], [[false, false], true]);
});

test('the head office is found like a place: the list is put away, and nobody says that nothing was found', () => {
    const { it, rows } = list(`<div data-hq data-find="Trụ sở chính Số 1 phố Mẫu"></div>${ROWS}`);
    it.q = 'tru so';
    assert.deepEqual([rows.map((el) => it.hit(el)), it.none, it.lost], [[true, false, false], true, false]);
    it.q = 'kho';
    assert.deepEqual([rows.map((el) => it.hit(el)), it.none, it.lost], [[false, true, false], false, false]);
    it.q = 'can tho';
    assert.deepEqual([rows.map((el) => it.hit(el)), it.none, it.lost], [[false, false, false], true, true]);
});

for (const between of ['', 'kho']) {
    test(`a renamed place is not found by its old name once «${between}» was searched`, () => {
        const { it, rows } = list(ROWS);
        const found = (q) => {
            it.q = q;

            return rows.map((el) => it.hit(el));
        };
        found('da nang');
        rows[1].dataset.find = 'Văn phòng Huế';
        assert.deepEqual(found('da nang'), [false, true]);
        found(between);
        assert.deepEqual(found('da nang'), [false, false]);
    });
}

test('a row is looked at again after a redraw', () => {
    const { it, rows } = list(ROWS);
    const reads = [];
    new Proxy(it, { get: (on, name, self) => (reads.push(name), Reflect.get(on, name, self)) }).hit(rows[0]);
    assert.ok(reads.includes('turn'), 'Alpine redraws only what was read');
});

test('the first named control that can be used takes the focus', async () => {
    const { it } = list('<button id="up" disabled>a</button><button id="down">b</button>');
    it.focusOn(['gone', 'up', 'down']);
    await settled();
    assert.equal(doc.activeElement.id, 'down');
    it.focusOn(['gone']);
    await settled();
    assert.equal(doc.activeElement.id, 'down');
});

test('a control of a row the search leaves out is passed over', async () => {
    const { it } = list('<div style="display: none"><button id="next">a</button></div><button id="add">b</button>');
    it.focusOn(['next', 'add']);
    await settled();
    assert.equal(doc.activeElement.id, 'add');
});

test('a control that is shown by the same action takes the focus once it is there', async () => {
    const { it } = list('<div id="rows" style="display: none"><button id="back">a</button></div><button id="add">b</button>');
    it.$nextTick = (then) => {
        setTimeout(() => doc.getElementById('rows').removeAttribute('style')); // Alpine's x-show
        then();
    };
    it.focusOn(['back', 'add']);
    await settled();
    assert.equal(doc.activeElement.id, 'back');
});

test('«nothing found» is worked out again when the server draws the list anew, and only for this list', () => {
    const { it, rows } = list(ROWS);
    it.q = 'da nang';
    const reads = [];
    const watched = new Proxy(it, { get: (on, name, self) => (reads.push(name), Reflect.get(on, name, self)) });
    assert.equal(watched.none, false);
    assert.ok(reads.includes('turn'), 'Alpine redraws only what was read');
    const before = it.turn;
    rows[1].remove();
    redrawn(doc.createElement('div'));
    assert.equal(it.turn, before);
    redrawn(doc.body);
    assert.notEqual(it.turn, before);
    assert.equal(it.none, true);

    const held = hooks.size;
    it.destroy();
    assert.equal(hooks.size, held - 1, 'a page left behind is not told any more');
});

test('the first field in error takes the focus; with none on the page the server is asked once', async () => {
    const open = list(`${ROWS}<input id="a"><input id="b" aria-invalid="true">`);
    open.it.q = 'kho';
    open.it.firstError(false);
    await settled();
    assert.equal(doc.activeElement.id, 'b');
    assert.equal(open.it.q, '', 'no row stays filtered away');
    assert.deepEqual(open.asked, []);

    const closed = list(ROWS);
    closed.it.firstError(false);
    await settled();
    assert.deepEqual(closed.asked, ['showError']);
    closed.it.firstError(true);
    await settled();
    assert.deepEqual(closed.asked, ['showError'], 'its answer does not ask again');
});
