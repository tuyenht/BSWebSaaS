// The builder's right panel (resources/js/admin-builder-panel.js): its two tabs from the keyboard, a list
// that shows one item at a time, where the focus goes after an item is added, moved or removed, and a
// click on the page opening the tab and the item of the field it marks (with admin-builder.js).
// `node --test tests/js/admin-builder-panel.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { builder, markHint } from '../../resources/js/admin-builder.js';
import { frameEmpty, panelParts, reachable } from '../../resources/js/admin-builder-panel.js';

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
    for (let i = 0; i < 200 && focused()[1] !== 'open'; i++) { // as long as a busy machine needs
        await new Promise((r) => setTimeout(r, 5));
    }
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
    p.$wire.moveItemDown = async () => {};
    await p.itemMove(0, 'items', 0, 1);
    assert.equal(p.itemAt(0, 'items'), 1);
});

test('quick presses are all done, in order, each on the item it was pressed on', async (t) => {
    const { p, calls } = panel(t, 4);
    p.itemMove(0, 'items', 3, -1);
    p.itemMove(0, 'items', 3, -1); // the row still shows it last
    p.itemDrop(0, 'items', 0);
    await p.itemMove(0, 'items', 3, -1);
    assert.deepEqual(calls, [['up', 0, 'items', 3], ['up', 0, 'items', 2], ['drop', 0, 'items', 0]],
        'first in the list by then: the last press has nothing left to move past');
    calls.length = 0;
    p.itemDrop(0, 'items', 1);
    p.itemMove(0, 'items', 1, 1);
    await p.itemDrop(0, 'items', 2);
    assert.deepEqual(calls, [['drop', 0, 'items', 1], ['drop', 0, 'items', 1]], 'the item removed is not moved, the one after it is found');
});

test('a second press on «Thêm mục» while the first is on its way adds no second item', async (t) => {
    const { p, calls } = panel(t, 1);
    p.itemAdd(0, 'items');
    await p.itemAdd(0, 'items');
    await new Promise((r) => setTimeout(r, 30));
    assert.equal(calls.length, 1);
    await p.itemAdd(0, 'items');
    assert.equal(calls.length, 2);
});

test('the open item follows its block, and «Hoàn tác» closes it and drops the presses waiting', async (t) => {
    const { p, calls } = panel(t, 3);
    p.itemOpen(0, 'items', 2);
    p.itemFollow((i) => i + 1);
    p.itemLeft(1);
    assert.deepEqual(p.item, { i: 1, list: 'items', n: 2 });
    p.itemFollow(() => null);
    assert.equal(p.item, null);
    p.itemOpen(0, 'items', 2);
    const press = p.itemDrop(0, 'items', 1);
    p.itemReset();
    await press;
    assert.equal(p.item, null);
    assert.deepEqual(calls, []);
});

// the real builder over an editor that takes one call at a time, 20 ms each, as Livewire queues them
function slow(t, blocks) {
    const names = {
        window: { location: { origin: 'https://x.test' }, matchMedia: () => ({ matches: false }) },
        requestAnimationFrame: (f) => setTimeout(f, 0),
        document: { activeElement: null, querySelectorAll: () => [], querySelector: () => null },
    };
    const saved = Object.fromEntries(Object.keys(names).map((k) => [k, globalThis[k]]));
    Object.assign(globalThis, names);
    t.after(() => Object.assign(globalThis, saved));
    const b = builder({ preview: '/p', say: {}, lib: {} });
    const calls = [];
    let line = Promise.resolve();
    const lands = (name, args, change) => {
        calls.push(`${name}(${args.join(', ')})`);
        const on = {};
        b.committing({ component: { id: 'ed' }, succeed: (f) => { on.done = f; }, respond: (f) => { on.back = f; } });
        const call = line.then(async () => {
            await new Promise((r) => setTimeout(r, 20));
            const was = JSON.stringify(b.$wire.blocks);
            const next = structuredClone(b.$wire.blocks);
            const out = change(next);
            if (JSON.stringify(next) !== was && out !== null) {
                b.$wire.blocks = next;
                b.$wire.layoutVersion++;
            }
            on.done();
            on.back();

            return Number.isInteger(out) ? out : (name === 'restoreLayout' ? out && b.$wire.layoutVersion : undefined);
        });
        line = call.catch(() => {});

        return call;
    };
    const swap = (l, x, y) => {
        if (l[x] !== undefined && l[y] !== undefined) {
            [l[x], l[y]] = [l[y], l[x]];
        }
    };
    const list = (all, i, k) => all[i]?.props[k] ?? [];
    Object.assign(b, {
        $nextTick: async (f) => f?.(),
        $refs: {},
        $root: { querySelector: () => null },
        liveCount: () => b.$wire.blocks.length,
        readNames: () => { b.names = b.$wire.blocks.map((x) => x.type); },
        load: () => {},
        forms: { redrawn: () => {} },
        $wire: {
            $id: 'ed', locale: 'vi', title: 'T', prose: false, layoutVersion: 0, layoutEpoch: 1, blocks,
            moveItemDown: (i, k, n) => lands('moveItemDown', [i, k, n], (all) => { swap(list(all, i, k), n, n + 1); }),
            removeItem: (i, k, n) => lands('removeItem', [i, k, n], (all) => { list(all, i, k).splice(n, 1); }),
            moveDown: (i) => lands('moveDown', [i], (all) => { swap(all, i, i + 1); }),
            removeBlock: (i) => lands('removeBlock', [i], (all) => { all.splice(i, 1); }),
            duplicateBlock: (i) => lands('duplicateBlock', [i], (all) => { all.splice(i + 1, 0, structuredClone(all[i])); return i + 1; }),
            pasteBlock: () => lands('pasteBlock', [], (all) => { all.unshift(letters('cta', '')); return 0; }),
            addBlock: (type) => lands('addBlock', [type], (all) => { all.unshift(letters(type, '')); return 0; }),
            restoreLayout: (json, base) => lands('restoreLayout', [], (all) => (base === b.$wire.layoutVersion ? { ok: all.splice(0, all.length, ...JSON.parse(json)) } : null)),
        },
    });
    b.readNames();
    b.count = blocks.length;
    b.sel = 0;
    b.open = true;
    b.track();

    return { b, calls, show: () => b.$wire.blocks.map((x) => `${x.type}:${x.props.items.join('')}`).join(' ') };
}
const letters = (type, items) => ({ type, props: { items: items.split('') } });
const beat = (ms) => new Promise((r) => setTimeout(r, ms));

for (const [what, act, want] of [
    ['«Hoàn tác»', (b) => b.step(-1), ['features:ABCD faq:1234', 'restoreLayout()']],
    ['a block moved', (b) => b.move(0, 1), ['faq:1234 features:BACD', 'moveDown(0)']],
    ['a block removed', (b) => b.remove(0), ['faq:1234', 'removeBlock(0)']],
    ['a block copied above it', (b) => b.dup(0), ['features:BACD features:BACD faq:1234', 'duplicateBlock(0)']],
    ['a block pasted above it', (b) => b.paste(), ['cta: features:BACD faq:1234', 'pasteBlock()']],
    ['a block added above it', (b) => b.add('cta'), ['cta: features:BACD faq:1234', 'addBlock(cta)']],
    ['a block put in from «Chọn khối để chèn»', async (b) => b.placed({ detail: { at: await b.$wire.addBlock('cta', 0) }, preventDefault: () => {} }), ['cta: features:BACD faq:1234', 'addBlock(cta)']],
]) {
    test(`a press waiting behind another is dropped after ${what}: no other item is removed`, async (t) => {
        const { b, calls, show } = slow(t, [letters('features', 'ABCD'), letters('faq', '1234')]);
        b.itemMove(0, 'items', 0, 1);
        const press = b.itemDrop(0, 'items', 0);
        await beat(5);
        await act(b);
        await press;
        await beat(30);
        assert.deepEqual([show(), calls.at(-1)], want);
        assert.equal(calls.length, 2, 'the press waiting was never sent');
        // the next one goes on as usual
        await b.itemDrop(0, 'items', 0);
        assert.equal(calls.length, 3);
    });
}

test('a press made while a block is on its way waits for it, and is sent when nothing changed place', async (t) => {
    const { b, calls, show } = slow(t, [letters('features', 'ABCD'), letters('faq', '1234')]);
    b.$wire.moveDown = async (i) => { calls.push(`moveDown(${i})`); await beat(20); throw new Error('500'); };
    b.lost = () => {};
    const moving = b.move(0, 1);
    const press = b.itemDrop(0, 'items', 1);
    await beat(5);
    assert.deepEqual(calls, ['moveDown(0)']);
    await moving;
    await press;
    assert.deepEqual(calls, ['moveDown(0)', 'removeItem(0, items, 1)']);
    assert.equal(show(), 'features:ACD faq:1234');
});

test('a press waiting while the page is loaded anew is dropped, before the editor is drawn again', async (t) => {
    const { b, calls, show } = slow(t, [letters('features', 'ABCD')]);
    b.itemMove(0, 'items', 0, 1);
    const press = b.itemDrop(0, 'items', 1);
    await beat(5);
    // «Tải bản mới nhất» sent behind the first press
    b.pending++;
    await beat(40);
    Object.assign(b.$wire, { blocks: [letters('faq', '1234')], layoutEpoch: 2, layoutVersion: 9 });
    b.pending--;
    await press;
    assert.deepEqual(calls, ['moveItemDown(0, items, 0)']);
    assert.equal(show(), 'faq:1234');
});

test('a press behind a refused one waits for a dialog’s block sent right after the refusal', async (t) => {
    const { b, calls, show } = slow(t, [letters('features', 'ABCD')]);
    b.$wire.moveItemDown = async () => { calls.push('refused'); await beat(20); throw new Error('500'); };
    b.itemMove(0, 'items', 0, 1);
    const press = b.itemDrop(0, 'items', 0);
    await beat(30);
    b.placed({ detail: { at: await b.$wire.addBlock('cta', 0) }, preventDefault: () => {} });
    await press;
    assert.deepEqual(calls, ['refused', 'addBlock(cta)']);
    assert.equal(show(), 'cta: features:ABCD');
});

test('a press that breaks does not hold up the next one', async (t) => {
    const { p, calls } = panel(t, 3);
    const count = p.itemCount;
    p.itemCount = () => { throw new Error('broken'); };
    await assert.rejects(p.itemMove(0, 'items', 0, 1));
    p.itemCount = count;
    await p.itemDrop(0, 'items', 0);
    assert.deepEqual(calls, [['drop', 0, 'items', 0]]);
});

test('a phone or email message follows the value: it goes while typing, and a value from elsewhere is judged at once', (t) => {
    const { p, w } = panel(t, 1);
    const root = w.document.createElement('div');
    root.innerHTML = '<input type="tel">';
    w.document.body.append(root);
    let path = null;
    let changed = null;
    const f = { ...p.reach('phone', 'blocks.0.props.phone'), $nextTick: (fn) => fn(), $el: root, $wire: { $get: (v) => { path = v; } }, $watch: (get, fn) => { get(); changed = fn; } };
    f.init();
    assert.equal(path, 'blocks.0.props.phone');
    f.told('chưa có');
    assert.equal(f.bad, true);
    changed('0901 234 567');
    assert.equal(f.bad, false, '«Hoàn tác» put a right number back');
    root.querySelector('input').focus();
    changed('09');
    assert.equal(f.bad, false, 'nothing is said while it is typed');
});

test('the first field to fix is shown and focused, in a closed item and in a folded part of «Trình bày»', async (t) => {
    const { p, w } = panel(t, 2);
    const right = w.document.getElementById('pb-right');
    const insp = right.querySelector('[data-pb-insp]');
    insp.addEventListener('pb-at', (e) => p.panelAt(e.detail));
    const b = Object.assign(builder({ say: {} }), { $root: right, $refs: {}, $nextTick: p.$nextTick, open: true, drawer: null });
    let sel = null;
    Object.defineProperty(b, 'sel', { get: () => sel, set: (v) => { sel = v; }, configurable: true });
    const [first, second] = right.querySelectorAll('[data-pb-item] input');
    second.setAttribute('aria-invalid', 'true');
    second.getClientRects = () => (p.itemAt(0, 'items') === 1 ? [{}] : []);
    p.inspTab = 'look';
    await b.toBad(right);
    assert.equal(sel, 0);
    assert.equal(p.inspTab, 'content');
    assert.equal(p.itemAt(0, 'items'), 1);
    assert.equal(w.document.activeElement, second);

    second.removeAttribute('aria-invalid');
    right.querySelector('[data-pb-pane=look]').insertAdjacentHTML('beforeend', '<details><summary>Nâng cao</summary><input aria-invalid="true"></details>');
    await b.toBad(right);
    assert.equal(p.inspTab, 'look');
    assert.equal(right.querySelector('details').open, true);
    assert.equal(w.document.activeElement, right.querySelector('details input'));

    right.querySelector('details input').remove();
    await b.toBad(right, first);
    assert.equal(w.document.activeElement, first, 'nothing to fix: where the caller says');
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

test('a number and an address saved with their scheme show bare, also when the same value is set again', (t) => {
    const { p, w } = panel(t, 0);
    for (const [kind, saved, shown] of [['phone', 'tel:0900000000', '0900000000'], ['email', 'mailto:info@example.com', 'info@example.com']]) {
        const root = w.document.createElement('div');
        const input = w.document.createElement('input');
        root.append(input);
        w.document.body.append(root);
        let sent = 0;
        input.addEventListener('input', () => sent++);

        // as Alpine does it: an effect runs again, once the change is over, on every trigger of what it read;
        // a watcher reports only a value that differs
        const read = new Set();
        const due = new Set();
        let running = null;
        const effect = (fn) => { running = fn; fn(); running = null; };
        const trigger = () => read.forEach((fn) => due.add(fn));
        const props = new Proxy({ x: saved }, {
            get(to, key) { if (running) { read.add(running); } return to[key]; },
            set(to, key, v) { const same = to[key] === v; to[key] = v; if (!same) { trigger(); } return true; },
            deleteProperty(to, key) { delete to[key]; trigger(); return true; },
        });
        let ticks = [];
        const tick = () => {
            const again = [...due];
            due.clear();
            again.forEach(effect);
            ticks.splice(0).forEach((fn) => fn());
        };
        const f = {
            ...p.reach(kind, 'x'), $el: root, $nextTick: (fn) => ticks.push(fn), $wire: { $get: () => props.x },
            $watch: (get, fn) => {
                let last;
                let first = true;
                effect(() => {
                    const v = get();
                    if (!first && v !== last) { fn(v); }
                    first = false;
                    last = v;
                });
            },
        };
        input.value = saved;
        f.init();
        effect(() => f.shown?.()); // the field's x-effect
        tick();
        assert.equal(input.value, shown);

        // another setting of the block is dropped: its values are deleted and set again, the box with them
        delete props.x;
        props.x = saved;
        input.value = saved;
        tick();
        assert.equal(input.value, shown);

        input.focus();
        delete props.x;
        props.x = saved;
        input.value = saved;
        tick();
        assert.equal(input.value, saved, 'the box being typed in is left alone');
        input.blur();
        assert.equal(sent, 0);
    }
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

// «Bố cục cột»: the parts are one list, each naming its column; the fake editor answers as EditsColumnsBlock
function columns(t, places, cols = 2) {
    const dom = new JSDOM('<div id="pb-right"></div>', { pretendToBeVisual: true });
    const w = dom.window;
    const names = { window: w, document: w.document, requestAnimationFrame: (fn) => setTimeout(fn, 0) };
    const saved = Object.fromEntries(Object.keys(names).map((k) => [k, globalThis[k]]));
    Object.assign(globalThis, names);
    t.after(() => {
        Object.assign(globalThis, saved);
        w.close();
    });
    const props = { cols: String(cols), items: places.map(([col, text]) => ({ col: String(col), text })) };
    const calls = [];
    const inCol = (col) => props.items.map((x, n) => (x.col === String(col) ? n : -1)).filter((n) => n >= 0);
    const draw = () => {
        const columnsNow = Array.from({ length: Number(props.cols) }, (_, k) => k + 1);
        w.document.getElementById('pb-right').innerHTML = `<div data-pb-cols="0">${[2, 3, 4].map((n) => `<input type="radio" name="n" value="${n}"${String(n) === props.cols ? ' checked' : ''}>`).join('')}</div>` + columnsNow.map((c) => `<section data-pb-col="0.${c}">${inCol(c).map((n) => `<button data-pb-colpart="0.${n}"></button>`).join('')}<button data-pb-coladd="0.${c}"></button></section>`).join('')
            + props.items.map((x, n) => {
                const at = inCol(x.col);
                const off = { up: at[0] === n, down: at.at(-1) === n, left: x.col === '1', right: x.col === props.cols };

                return `<div data-pb-item="0.items.${n}"><button data-pb-colback></button>${x.text === 'line' ? '' : '<input>'}${Object.entries(off).map(([way, no]) => `<button data-pb-colmove="${way}"${no ? ' disabled' : ''}></button>`).join('')}</div>`;
            }).join('');
    };
    const answer = (name, change) => async (...a) => {
        calls.push([name, ...a.slice(1)].join(' '));
        await beat(10);
        const out = change(...a.slice(1));
        draw();

        return out;
    };
    const p = panelParts();
    p.$nextTick = () => Promise.resolve();
    p.$wire = {
        blocks: [{ props }],
        addColumnPart: answer('add', (kind, col) => (inCol(col).length >= 3 ? null : props.items.push({ col: String(col), text: kind }) - 1)),
        moveColumnPart: answer('move', (n, way) => {
            const [part] = props.items.slice(n, n + 1);
            if (way === 'left' || way === 'right') {
                props.items.splice(n, 1);

                return props.items.push({ ...part, col: String(Number(part.col) + (way === 'left' ? -1 : 1)) }) - 1;
            }
            const at = inCol(part.col);
            const to = at[at.indexOf(n) + (way === 'up' ? -1 : 1)];
            if (to === undefined) {
                return null;
            }
            [props.items[n], props.items[to]] = [props.items[to], props.items[n]];

            return to;
        }),
        removeItem: answer('drop', (list, n) => { props.items.splice(n, 1); }),
        setColumnCount: answer('cols', (cols) => { props.cols = cols; }),
        $set: async (path, value) => {
            calls.push(`set ${path} ${value}`);
            await beat(10);
            const [n, field] = path.split('.').slice(-2);
            props.items[n][field] = value;
        },
    };
    draw();
    const at = () => {
        const el = w.document.activeElement;
        const [name, value] = Object.entries({ ...el?.dataset })[0] ?? [];

        return [el?.closest('[data-pb-item]')?.dataset.pbItem ?? null, name ? `${name} ${value}`.trim() : el?.tagName];
    };

    return { p, calls, at, radios: () => [...w.document.querySelectorAll('[data-pb-cols] input')], words: () => props.items.map((x) => x.col + x.text).join(' ') };
}

test('a part is opened with the focus on the way back, which gives it back to the part', async (t) => {
    const { p, at } = columns(t, [[1, 'a'], [1, 'b']]);
    p.colToggle(0, 1);
    await p.colChoose(0, 1);
    assert.deepEqual([p.itemAt(0, 'items'), p.colOpen, at()], [1, null, ['0.items.1', 'pbColback']]);
    await p.colBack(0);
    assert.deepEqual([p.itemAt(0, 'items'), at()], [-1, [null, 'pbColpart 0.1']]);
});

test('a double press adds one part, opened with the focus in its first field', async (t) => {
    const { p, calls, at, words } = columns(t, [[1, 'a'], [2, 'b']]);
    p.colToggle(0, 1);
    await Promise.all([p.colAdd(0, 1, 'text'), p.colAdd(0, 1, 'text')]);
    assert.deepEqual([calls, words(), p.itemAt(0, 'items'), p.colOpen, at()], [['add text 1'], '1a 2b 1text', 2, null, ['0.items.2', 'INPUT']]);
    // a kind without fields: the way back
    await p.colAdd(0, 2, 'line');
    assert.deepEqual(at(), ['0.items.3', 'pbColback']);
});

test('a refused part leaves the list of kinds open and nothing chosen', async (t) => {
    const { p, words } = columns(t, [[1, 'a'], [1, 'b'], [1, 'c']]);
    p.colToggle(0, 1);
    await p.colAdd(0, 1, 'text');
    assert.deepEqual([words(), p.itemAt(0, 'items'), p.colOpen], ['1a 1b 1c', -1, { i: 0, col: 1 }]);
});

test('a moved part stays the one open, and quick presses all move that same part', async (t) => {
    const { p, at, words } = columns(t, [[1, 'a'], [2, 'x'], [1, 'b'], [1, 'c']]);
    await p.colChoose(0, 3);
    await Promise.all([p.colMove(0, 3, 'up'), p.colMove(0, 3, 'up')]);
    assert.deepEqual([words(), p.itemAt(0, 'items')], ['1c 2x 1a 1b', 0]);
    assert.deepEqual(at(), ['0.items.0', 'pbColmove down'], 'at the top the focus takes the first move left');
    // beside: last of the list, and the ones after it close up
    await Promise.all([p.colMove(0, 0, 'right'), p.colMove(0, 0, 'up')]);
    assert.deepEqual([words(), p.itemAt(0, 'items')], ['2c 1a 1b 2x', 0]);
});

test('a removed part closes, the focus on the one that took its place in the column, or on «Thêm phần tử»', async (t) => {
    const { p, at, words } = columns(t, [[1, 'a'], [2, 'x'], [1, 'b']]);
    await p.colChoose(0, 0);
    await p.colDrop(0, 0);
    assert.deepEqual([words(), p.itemAt(0, 'items'), at()], ['2x 1b', -1, [null, 'pbColpart 0.1']]);
    await p.colDrop(0, 1);
    assert.deepEqual([words(), at()], ['2x', [null, 'pbColadd 0.1']]);
});

test('another number of columns waits for the presses before it and drops the ones after it', async (t) => {
    const { p, calls } = columns(t, [[1, 'a'], [2, 'b'], [1, 'c']]);
    await Promise.all([p.colAdd(0, 1, 'text'), p.colsSet(0, '3'), p.colDrop(0, 0)]);
    assert.deepEqual([calls, p.itemAt(0, 'items')], [['add text 1', 'cols 3'], -1]);
});

test('of several numbers of columns pressed quickly the last one counts, and a list of another block keeps its presses', async (t) => {
    const { p, calls, radios } = columns(t, [[1, 'a']]);
    await Promise.all([p.colsSet(0, '3'), p.colsSet(0, '4')]);
    assert.deepEqual([calls, radios().map((el) => el.checked)], [['cols 4'], [false, false, true]]);
    // the first one is on its way already: once it lands, the newer one stays marked
    const first = p.colsSet(0, '3').then(() => assert.deepEqual(radios().map((el) => el.checked), [true, false, false]));
    await beat(5);
    await Promise.all([first, p.colsSet(0, '2'), p.colDrop(0, 0), p.itemDrop(1, 'items', 0)]);
    assert.deepEqual(calls, ['cols 4', 'cols 3', 'cols 2', 'drop items 0']);
    // three: the last one pressed is marked, not the one in between
    const one = p.colsSet(0, '3').then(() => assert.deepEqual(radios().map((el) => el.checked), [true, false, false]));
    await beat(5);
    await Promise.all([one, p.colsSet(0, '4'), p.colsSet(0, '2')]);
    assert.deepEqual(calls.slice(4), ['cols 3', 'cols 2']);
});

test('a number of columns that did not arrive leaves the block’s own number marked', async (t) => {
    const { p, radios } = columns(t, [[1, 'a']]);
    p.$wire.setColumnCount = async () => { throw new Error('lost'); };
    radios()[1].checked = true;
    await p.colsSet(0, '3');
    assert.deepEqual(radios().map((el) => el.checked), [true, false, false]);
});

test('a press still waiting is sent when the redraw before it took its button away', async (t) => {
    const { p, calls, words } = columns(t, [[1, 'a'], [1, 'b']], 3);
    p.itemsOf();
    // as Alpine runs a press: `$wire` is looked up from the button, which has none once it left the page
    let drawn = true;
    const press = new Proxy(p, { get: (o, k) => (k === '$wire' && !drawn ? undefined : o[k]) });
    const first = press.colMove(0, 0, 'right').then(() => { drawn = false; });
    await Promise.all([first, press.colMove(0, 0, 'right'), press.colPick(0, 0, 'level', 'h2'), press.itemDrop(0, 'items', 1)]);
    assert.deepEqual([calls, words()], [['move 0 right', 'move 1 right', 'set blocks.0.props.items.1.level h2', 'drop items 0'], '3a']);
});

test('so are a number of columns and a move in any list, and the number the block has is marked', async (t) => {
    const { p, calls, radios } = columns(t, [[1, 'a'], [1, 'b']], 3);
    p.itemsOf();
    let tracked = 0;
    p.track = function () { tracked += this.$wire ? 1 : 0; };
    p.$wire.moveItemDown = async (i, list, n) => { calls.push(`down ${n}`); };
    const press = new Proxy(p, { get: (o, k) => (k === '$wire' ? undefined : o[k]) });
    await press.itemMove(0, 'items', 0, 1);
    p.$wire.setColumnCount = async () => { throw new Error('lost'); };
    radios()[2].checked = true;
    await press.colsSet(0, '4');
    assert.deepEqual([calls, tracked, radios().map((el) => el.checked)], [['down 0'], 2, [false, true, false]]);
});

test('a size chosen while a part moves is written to that part', async (t) => {
    const { p, calls } = columns(t, [[1, 'a'], [1, 'b']]);
    await Promise.all([p.colMove(0, 1, 'up'), p.colPick(0, 1, 'level', 'h2')]);
    assert.deepEqual([calls, p.$wire.blocks[0].props.items.map((x) => x.level)], [['move 1 up', 'set blocks.0.props.items.0.level h2'], ['h2', undefined]]);
});

test('a frame is empty only when its page could be asked and holds no focus while this window has it', () => {
    const inner = { held: true, hasFocus: () => inner.held };
    const frame = { contentDocument: inner };
    const doc = { activeElement: frame, hasFocus: () => true };
    assert.equal(frameEmpty(doc), false, 'its page has the focus');
    inner.held = false;
    assert.equal(frameEmpty(doc), true);
    doc.hasFocus = () => false;
    assert.equal(frameEmpty(doc), false, 'the member is in another window');
    doc.hasFocus = () => true;
    frame.contentDocument = null;
    assert.equal(frameEmpty(doc), false, 'the page of another site');
    for (const at of [{}, null]) {
        doc.activeElement = at;
        assert.equal(frameEmpty(doc), false, 'on a control, or nowhere');
    }
});

test('a change of a list that landed leaves the focus where the member put it meanwhile; presses in a row keep theirs', async (t) => {
    const { p, w, focused } = panel(t, 4);
    const other = w.document.body.appendChild(w.document.createElement('input'));
    const btn = (n, b) => w.document.querySelector(`[data-pb-item="0.items.${n}"] [data-pb-itb="${b}"]`);
    for (const act of [() => p.itemMove(0, 'items', 2, -1), () => p.itemDrop(0, 'items', 1), () => p.itemAdd(0, 'items')]) {
        btn(2, 'up').focus();
        const done = act();
        other.focus();
        await done;
        assert.equal(w.document.activeElement, other);
        other.blur();
    }
    btn(2, 'up').focus();
    p.itemMove(0, 'items', 2, -1);
    await p.itemMove(0, 'items', 2, -1);
    assert.deepEqual(focused(), ['0.items.0', 'down']);
});

test('the slide the page shows stays the same one when the list of slides changes', async (t) => {
    const { p } = panel(t, 4);
    p.ids = ['aaaaaa'];
    p.slideAt = { aaaaaa: 2, bbbbbb: 1 };
    const shift = (to, list = 'slides') => p.itemShift({ i: 0, list }, to) ?? p.slideAt;
    assert.deepEqual(shift((k) => (k === 0 ? null : k - 1)), { aaaaaa: 1, bbbbbb: 1 });
    assert.deepEqual(shift((k) => k + 1, 'items'), { aaaaaa: 1, bbbbbb: 1 });
    assert.deepEqual(shift((k) => (k === 1 ? null : k)), { bbbbbb: 1 });
});
