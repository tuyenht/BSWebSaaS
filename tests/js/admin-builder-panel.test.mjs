// The builder's right panel (resources/js/admin-builder-panel.js): its two tabs from the keyboard, a list
// that shows one item at a time, where the focus goes after an item is added, moved or removed, and a
// click on the page opening the tab and the item of the field it marks (with admin-builder.js).
// `node --test tests/js/admin-builder-panel.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { builder, markHint } from '../../resources/js/admin-builder.js';
import { panelParts, reachable } from '../../resources/js/admin-builder-panel.js';

const row = (n, last) => `<div class="prop-list__item" data-pb-item="0.items.${n}"><div class="pb-it">
    <button data-pb-itb="open"></button><button data-pb-itb="up"${n === 0 ? ' disabled' : ''}></button>
    <button data-pb-itb="down"${n === last ? ' disabled' : ''}></button><button data-pb-itb="del"></button></div>
    <div><label>Tên<input wire:model="blocks.0.props.items.${n}.title" value="Mục số ${n}"></label></div></div>`;
const rows = (count) => Array.from({ length: count }, (_, n) => row(n, count - 1)).join('') + '<button data-pb-item-add="0.items"></button>';

// a panel over a page whose list the fake editor changes and draws again
function panel(t, count) {
    const dom = new JSDOM(`<div id="pb-right"><div data-pb-insp="0">
        <div role="tablist"><button data-pb-itab="content"></button><button data-pb-itab="look"></button></div>
        <div data-pb-pane="content" id="c">${rows(count)}</div>
        <div data-pb-pane="look" data-picker-home><img src="/m/nen-111111111111.webp"><span><button wire:click="openBlockImagePicker('0.props.bg_image')"></button></span></div>
        </div></div>`, { pretendToBeVisual: true });
    const w = dom.window;
    w.HTMLElement.prototype.getClientRects = () => [{}];
    w.HTMLElement.prototype.scrollIntoView = () => {};
    w.matchMedia = () => ({ matches: false });
    const names = { window: w, document: w.document, Node: w.Node, Element: w.Element, requestAnimationFrame: (fn) => setTimeout(fn, 0) };
    const saved = Object.fromEntries(Object.keys(names).map((k) => [k, globalThis[k]]));
    Object.assign(globalThis, names);
    t.after(() => {
        Object.assign(globalThis, saved);
        w.close();
    });
    const box = w.document.getElementById('c');
    const items = Array.from({ length: count }, () => ({}));
    const calls = [];
    const draw = () => {
        box.innerHTML = rows(items.length);
    };
    const p = panelParts();
    p.$nextTick = (fn) => Promise.resolve().then(() => fn?.());
    p.$wire = {
        blocks: [{ props: { items } }],
        async addItem(...a) { calls.push(['add', ...a]); items.push({}); draw(); },
        async removeItem(...a) { calls.push(['drop', ...a]); items.splice(a[2], 1); draw(); },
        async moveItemUp(...a) { calls.push(['up', ...a]); draw(); },
        async moveItemDown(...a) { calls.push(['down', ...a]); draw(); },
    };
    const focused = () => {
        const el = w.document.activeElement;

        return [el?.closest('[data-pb-item]')?.dataset.pbItem ?? null, el?.dataset.pbItb ?? el?.dataset.pbItab ?? el?.dataset.pbItemAdd ?? el?.tagName];
    };

    return { p, w, calls, focused };
}

test('the builder starts on «Nội dung», and the arrow keys, Home and End move between the tabs with the focus', async (t) => {
    assert.equal(builder({ say: {} }).inspTab, 'content');
    const { p, w, focused } = panel(t, 1);
    let stopped = 0;
    const press = async (key) => {
        p.inspKey({ key, currentTarget: w.document.querySelector('[role=tablist]'), preventDefault: () => { stopped++; } });
        await new Promise((r) => setTimeout(r, 0));

        return [p.inspTab, focused()[1]];
    };
    assert.deepEqual(await press('ArrowRight'), ['look', 'look']);
    assert.deepEqual(await press('ArrowRight'), ['content', 'content'], 'round again');
    assert.deepEqual(await press('ArrowLeft'), ['look', 'look']);
    assert.deepEqual(await press('Home'), ['content', 'content']);
    assert.deepEqual(await press('End'), ['look', 'look']);
    assert.equal(stopped, 5);
    await press('Tab');
    assert.equal(stopped, 5, 'any other key is left alone');
});

test('one item is open at a time, and «Tất cả mục» goes back to its row', async (t) => {
    const { p, focused } = panel(t, 3);
    assert.equal(p.itemAt(0, 'items'), -1);
    p.itemOpen(0, 'items', 1);
    assert.equal(p.itemAt(0, 'items'), 1);
    assert.equal(p.itemAt(0, 'links'), -1, 'another list');
    assert.equal(p.itemAt(1, 'items'), -1, 'another block');
    p.itemLeft(0);
    assert.equal(p.itemAt(0, 'items'), 1, 'its own block still chosen');
    await p.itemsAll(0, 'items');
    await new Promise((r) => setTimeout(r, 5));
    assert.equal(p.item, null);
    assert.deepEqual(focused(), ['0.items.1', 'open']);
    p.itemOpen(0, 'items', 2);
    p.$wire.blocks[0].props.items.length = 2;
    assert.equal(p.itemAt(0, 'items'), -1, 'an item that is gone shows all of them');
    p.itemOpen(0, 'items', 1);
    p.itemLeft(1);
    assert.equal(p.item, null, 'another block chosen');
});

test('an added item opens at its first field', async (t) => {
    const { p, calls, focused } = panel(t, 1);
    await p.itemAdd(0, 'items');
    assert.deepEqual(calls, [['add', 0, 'items']]);
    assert.equal(p.itemAt(0, 'items'), 1);
    assert.deepEqual(focused(), ['0.items.1', 'INPUT']);
});

test('a moved item keeps the focus, and stays open when it was', async (t) => {
    const { p, calls, focused } = panel(t, 3);
    await p.itemMove(0, 'items', 2, -1);
    assert.deepEqual(focused(), ['0.items.1', 'up']);
    assert.equal(p.item, null);
    await p.itemMove(0, 'items', 1, -1);
    assert.deepEqual(focused(), ['0.items.0', 'down'], 'first now: its «Lên» cannot be pressed');
    p.itemOpen(0, 'items', 0);
    await p.itemMove(0, 'items', 0, 1);
    assert.equal(p.itemAt(0, 'items'), 1);
    assert.deepEqual(calls.map((c) => c[0]), ['up', 'up', 'down']);
});

test('after an item is removed the focus goes to the one in its place, the last one, then «Thêm mục»', async (t) => {
    const { p, focused } = panel(t, 3);
    p.itemOpen(0, 'items', 1);
    await p.itemDrop(0, 'items', 1);
    assert.equal(p.item, null);
    assert.deepEqual(focused(), ['0.items.1', 'open']);
    await p.itemDrop(0, 'items', 1);
    assert.deepEqual(focused(), ['0.items.0', 'open']);
    await p.itemDrop(0, 'items', 0);
    assert.deepEqual(focused(), [null, '0.items']);
});

test('a refused change leaves the list as it is, and the next one is taken', async (t) => {
    const { p } = panel(t, 2);
    p.itemOpen(0, 'items', 0);
    p.$wire.moveItemDown = async () => { throw new Error('419'); };
    await p.itemMove(0, 'items', 0, 1);
    assert.equal(p.itemAt(0, 'items'), 0);
    assert.equal(p.itemBusy, false);
});

test('a click on the page opens the tab and the item of the field it marks', async (t) => {
    const { p, w } = panel(t, 2);
    const root = w.document.getElementById('pb-right');
    root.querySelector('[data-pb-insp]').addEventListener('pb-at', (e) => p.panelAt(e.detail));
    p.inspTab = 'look';
    assert.ok(await markHint(root, 0, { text: 'Mục số 1', img: '' }));
    assert.equal(p.inspTab, 'content');
    assert.equal(p.itemAt(0, 'items'), 1);
    assert.ok(await markHint(root, 0, { text: '', img: 'nen-111111111111.webp' }));
    assert.equal(p.inspTab, 'look', 'the background picture is chosen on «Trình bày»');
    await markHint(root, 0, { text: 'Không có ở đây', img: '' });
    assert.equal(p.inspTab, 'look', 'nothing marked: the tab stays');
});

test('a phone-only choice shows the page at a phone’s width once, and says so', () => {
    const p = { ...panelParts(), device: 'desktop', toastSeq: 0, toast: null, setDevice(v) { this.device = v; } };
    p.showPhone('Đã chuyển');
    assert.equal(p.device, 'phone');
    assert.equal(p.toast.text, 'Đã chuyển');
    p.toast = null;
    p.showPhone('Đã chuyển');
    assert.equal(p.toast, null);
});

test('a phone number and an email are told apart from what is not one', () => {
    for (const v of ['', '0901 234 567', '+84 (28) 3812-3456', 'tel:0901234567', '19001234', '113']) {
        assert.ok(reachable('phone', v), v);
    }
    for (const v of ['chưa có', '09', 'a@b.vn', '0901x']) {
        assert.ok(!reachable('phone', v), v);
    }
    for (const v of ['', 'ten@congty.vn', 'mailto:ten@congty.vn', ' ten@congty.com.vn ']) {
        assert.ok(reachable('email', v), v);
    }
    for (const v of ['ten@congty', 'ten', '@congty.vn', 'ten cua toi@congty.vn', '0901234567']) {
        assert.ok(!reachable('email', v), v);
    }
});
