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

function list(html) {
    doc.body.innerHTML = `<div id="root">${html}</div>`;
    const asked = [];
    // the getters stay live, as Alpine keeps them
    const it = parts.bsPlaceList();
    it.$root = doc.getElementById('root');
    it.$nextTick = (then) => then();
    it.$wire = { showError: () => asked.push('showError') };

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

test('the first named control that can be used takes the focus', () => {
    const { it } = list('<button id="up" disabled>a</button><button id="down">b</button>');
    it.focusOn(['gone', 'up', 'down']);
    assert.equal(doc.activeElement.id, 'down');
    it.focusOn(['gone']);
    assert.equal(doc.activeElement.id, 'down');
});

test('a control of a row the search leaves out is passed over', () => {
    const { it } = list('<div style="display: none"><button id="next">a</button></div><button id="add">b</button>');
    it.focusOn(['next', 'add']);
    assert.equal(doc.activeElement.id, 'add');
});

test('«nothing found» is worked out again once the only match is removed', () => {
    const { it, rows } = list(`${ROWS}<button id="add">b</button>`);
    it.q = 'da nang';
    const reads = [];
    const watched = new Proxy(it, { get: (on, name, self) => (reads.push(name), Reflect.get(on, name, self)) });
    assert.equal(watched.none, false);
    assert.ok(reads.includes('turn'), 'Alpine redraws only what was read');
    const before = it.turn;
    rows[1].remove();
    it.focusOn(['add']);
    assert.notEqual(it.turn, before);
    assert.equal(it.none, true);
});

test('the first field in error takes the focus; with none on the page the server is asked once', () => {
    const open = list(`${ROWS}<input id="a"><input id="b" aria-invalid="true">`);
    open.it.q = 'kho';
    open.it.firstError(false);
    assert.equal(doc.activeElement.id, 'b');
    assert.equal(open.it.q, '', 'no row stays filtered away');
    assert.deepEqual(open.asked, []);

    const closed = list(ROWS);
    closed.it.firstError(false);
    assert.deepEqual(closed.asked, ['showError']);
    closed.it.firstError(true);
    assert.deepEqual(closed.asked, ['showError'], 'its answer does not ask again');
});
