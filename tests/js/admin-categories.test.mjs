// The Chuyên mục screen's browser part (resources/js/admin-categories.js) — its editor drawer, which
// keeps its state in Alpine, the leave guard and the dialogs' texts — in a DOM without a browser:
// `node --test tests/js/admin-categories.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>');
globalThis.window = dom.window;
globalThis.document = dom.window.document;
let factory = null;
window.Alpine = { data: (name, fn) => (factory = fn), $data: () => null };
const went = [];
window.Livewire = { navigate: (url) => went.push(url) };
await import('../../resources/js/admin-categories.js');

const texts = new Proxy({}, { get: (o, k) => (k === 'saveMove' ? 'Lưu và chuyển :n bài' : k === 'cxLine' ? ':n bài sẽ chuyển từ :from sang :section' : k === 'langProg' ? ':done/:total phiên bản đủ' : k === 'bandItems' ? ':n ô' : k === 'bandItem' ? ':n ô (one)' : String(k)) });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const node = (key, parent, name, more = {}) => ({
    key, parent, name, names: { vi: name }, slugs: { vi: key.toLowerCase() }, descriptions: {}, seoTitles: {}, seoDescriptions: {}, trail: [],
    listTemplate: null, detailTemplate: null, cover: null, items: 0, locked: false, editable: true, movable: true, ...more,
});

// The screen over rows [node, level]; `wire` answers its server calls.
function screen(rows, wire = {}, more = {}) {
    document.body.innerHTML = '';
    const root = document.createElement('div');
    rows.forEach(([n, lv]) => {
        const el = document.createElement('div');
        el.setAttribute('data-tree-row', '');
        el.dataset.k = n.key;
        el.dataset.lv = String(lv);
        el.dataset.node = JSON.stringify(n);
        root.append(el);
    });
    document.body.append(root);
    const calls = [];
    const c = factory({ section: 'posts', label: 'Tin tức', main: 'vi', locales: ['vi'], langNames: { vi: 'Tiếng Việt' }, bases: { vi: 'web.vn/' }, layouts: ['grid'], products: false, canManage: true, limits: { depth: 3, slug: 120, name: 120 }, texts, ...more });
    const $wire = new Proxy({}, {
        get: (o, k) => (k in o ? o[k] : async (...a) => {
            calls.push([k, ...a]);
            return wire[k] ? wire[k](...a) : { ok: true };
        }),
    });
    Object.assign(c, { $root: root, $el: root, $wire, $watch: () => {}, $nextTick: (fn) => Promise.resolve().then(fn) });
    c.init();
    return { c, calls };
}

const R = node('01R', null, 'Tin tức', { locked: true });
const A = node('01A', '01R', 'Tin công ty', { items: 4 });
const B = node('01B', '01R', 'Kiến thức');

test('a dirty drawer stops a link inside the admin and asks first; leaving then goes on', async () => {
    went.length = 0;
    const { c } = screen([[R, 1], [A, 2], [B, 2]]);
    c.openEdit('01A');
    c.fName = 'Tin công ty mới';
    const e = new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: new URL('https://web.vn/admin/pages') } });
    document.dispatchEvent(e);
    assert.equal(e.defaultPrevented, true);
    assert.equal(c.ask.title, 'unsavedTitle');
    c.askOk();
    assert.equal(c.pan, null);
    assert.deepEqual(went, ['https://web.vn/admin/pages']);
    c.destroy();
});

test('a dirty drawer makes closing the tab ask; a clean one, a history move or a gone screen do not', () => {
    const { c } = screen([[R, 1], [A, 2]]);
    c.openEdit('01A');
    const unload = () => {
        const e = new window.Event('beforeunload', { cancelable: true });
        window.dispatchEvent(e);
        return e.defaultPrevented;
    };
    assert.equal(unload(), false, 'nothing changed yet');
    c.fName = 'Tin công ty mới';
    assert.equal(unload(), true);
    const back = new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: 'https://web.vn/x', history: true } });
    document.dispatchEvent(back);
    assert.equal(back.defaultPrevented, false);
    c.destroy();
    assert.equal(unload(), false, 'the guard goes with the screen');
});

test('a template the theme no longer has stays visible as its own choice', () => {
    const { c } = screen([[R, 1], [node('01G', '01R', 'Cũ', { listTemplate: 'old-list', detailTemplate: 'grid' }), 2]]);
    c.openEdit('01G');
    assert.equal(c.goneTpl('listTemplate'), 'old-list');
    assert.equal(c.goneTpl('detailTemplate'), null);
    assert.equal(c.pan.d.listTemplate, 'old-list');
});

test('a parent in another section is asked about before Save, then moved with the consent', async () => {
    const targets = {
        ok: true, items: 4, groups: [
            { section: 'posts', label: 'Tin tức', current: true, locked: false, options: [{ key: '01R', name: '', level: 1, root: true, current: true, ok: false, confirm: false }] },
            { section: 'services', label: 'Dịch vụ', current: false, locked: false, options: [
                { key: '01S', name: '', level: 1, root: true, current: false, ok: true, confirm: true },
                { key: '01T', name: 'Sâu', level: 3, root: false, current: false, ok: false, reason: 'depth_exceeded', confirm: false },
            ] },
        ],
    };
    const { c, calls } = screen([[R, 1], [A, 2]], { moveTargets: () => targets, save: () => ({ ok: true }), move: () => ({ ok: true, undo: 'u1' }) });
    c.openEdit('01A');
    await wait(5);
    assert.deepEqual(c.parentGroups.map((g) => [g.label, g.options.map((o) => o.key)]), [['Tin tức', ['01R']], ['Dịch vụ', ['01S']]]);
    c.pan.d.parent = '01S';
    assert.deepEqual(c.panCxLines, ['4 bài sẽ chuyển từ Tin tức sang Dịch vụ']);
    assert.equal(c.saveText, 'Lưu và chuyển 4 bài');
    await c.save();
    assert.equal(calls.filter((x) => x[0] === 'save').length, 0, 'nothing is saved before the answer');
    assert.equal(c.ask.ok, 'Lưu và chuyển 4 bài');
    c.askOk();
    await wait(10);
    const move = calls.find((x) => x[0] === 'move');
    assert.deepEqual(move.slice(1, 3), ['posts', '01A']);
    assert.equal(move[3], '01S');
    assert.equal(move[5], true, 'the move carries the consent');
});

// The sentences of a section change, as the language file has them (tests/Feature/Admin/LegalDocumentsKindsTest.php holds the file).
const CX = {
    cxLine: ':n bài: :from → :section', cxTrashLine: 'Thùng rác: :from → :section', cxLeaveLine: ':n bài rời :from', cxLeaveTrashNote: 'Rời loại này: Thùng rác rời :from',
    cxLeaveTrashLine: 'Thùng rác rời :from', cxLeaveTitle: 'Có :n bài sẽ rời', cxLeaveTrashTitle: 'Thùng rác sẽ rời', mvLock: 'Khóa: :why', cxOk: 'Chuyển :n bài sang :section', mvGoUnder: 'Chuyển ngay dưới :section',
    saveMove: 'Lưu và chuyển :n bài', save: 'Lưu', delOk: 'Xóa chuyên mục', delLead: 'Có :what.', inTrash: 'bài trong Thùng rác', delLeadNone: 'Không có :none', noPosts: 'Chưa có bài', pickTarget: 'Chọn nơi nhận',
    netFail: 'Mất mạng', mergeInto: 'Gộp vào', attached: 'đang gắn', scopeLegend: 'Phạm vi làm việc', fxMenu: ':n liên kết theo ":name"', fxMenuOne: ':n liên kết (một) theo ":name"', fxMenuLost: ':n liên kết sẽ mất.', fxMenuLostOne: ':n liên kết (một) sẽ mất.', fxMenuLostBelow: ':n liên kết sẽ mất, cùng :m con.', fxMenuLostBelowOne: ':n liên kết (một) sẽ mất, cùng :m con.', fxMenuPick: 'Hãy chọn nơi chuyển.', fxMenuMerge: 'Hãy gộp.', delOkMany: 'Xóa :n chuyên mục',
    scopeAsk: 'Phạm vi của :n người, nhờ quản lý', scopePick: 'Phạm vi của :n người, chọn nơi nhận', scopeFollow: ':n người sẽ viết trong ":name"', scopeWider: ':n người viết được cả ":name" (rộng hơn)',
};
const words = new Proxy(CX, { get: (o, k) => (k in o ? o[k] : String(k)) });

test('a category whose posts are all in the Trash is asked about without a number on any button', async () => {
    const targets = { ok: true, items: 0, groups: [
        { section: 'posts', label: 'Tin tức', current: true, locked: false, options: [{ key: '01R', name: '', level: 1, root: true, current: true, ok: false, confirm: false }] },
        { section: 'services', label: 'Dịch vụ', current: false, locked: false, options: [{ key: '01S', name: '', level: 1, root: true, current: false, ok: true, confirm: true }] },
    ] };
    const { c } = screen([[R, 1], [A, 2]], { moveTargets: () => targets }, { texts: words });
    await c.openMv('01A');
    c.mvPick(c.mv.groups[1].options[0], c.mv.groups[1]);
    assert.equal(c.mvBtn, 'Chuyển ngay dưới Dịch vụ');
    c.mvGo();
    assert.deepEqual([c.ask.lines, c.ask.ok], [['Thùng rác: Tin tức → Dịch vụ'], 'Chuyển ngay dưới Dịch vụ']);
    c.askClose();
    c.openEdit('01A');
    await wait(5);
    c.pan.d.parent = '01S';
    assert.deepEqual([c.panCxLines, c.saveText], [['Thùng rác: Tin tức → Dịch vụ'], 'Lưu']);
});

test('a place a document type cannot go to gives its reason as the sentence it is; the other locks say "Khóa" first', () => {
    const { c } = screen([[R, 1], [A, 2]], {}, { texts: words });
    assert.equal(c.mvSub({ ok: false, reason: 'section_locked', message: 'Loại văn bản chỉ chuyển được trong mục Văn bản.' }), 'Loại văn bản chỉ chuyển được trong mục Văn bản.');
    assert.equal(c.mvSub({ ok: false, reason: 'path_taken', message: 'Trùng.' }), 'Khóa: Trùng.');
});

test('the delete dialog says which section the posts go to, or that they leave, and only of the choice the server answered', async () => {
    const targets = [
        { section: 'posts', label: 'Tin tức', options: [{ key: '01B', name: 'B', level: 2, ok: true }] },
        { section: 'services', label: 'Dịch vụ', options: [{ key: '01S', name: '', level: 1, root: true, ok: true }] },
    ];
    for (const items of [0, 4]) {
        const answer = (s, k, children, target, merge, how) => {
            const leaves = how === 'detach' || target !== '01B';
            return { ok: true, children: 0, categories: 1, items, leavingItems: leaves ? items : 0, sectionChange: leaves, held: items === 0, inTrash: items === 0, menuLinks: 0, limitedMembers: 0, governed: false, kindRequired: false, targets };
        };
        const { c, calls } = screen([[R, 1], [A, 2]], { deletePreview: answer, delete: () => ({ ok: true, items, categories: 1 }) }, { texts: words });
        await c.openDel('01A');
        assert.equal(c.delLead, items ? 'Có 4 nounPosts.' : 'Có bài trong Thùng rác.');
        assert.equal(c.delSecLine, '', 'no place picked: nothing is said to leave');
        await c.delGo();
        assert.equal(c.del.err, 'Chọn nơi nhận');

        c.del.target = '01S';
        assert.equal(c.delSecLine, '', 'the server has not answered for this place yet');
        await c.delLoad();
        const goes = items ? '4 bài: Tin tức → Dịch vụ' : 'Thùng rác: Tin tức → Dịch vụ';
        assert.equal(c.delSecLine, goes);
        await c.delGo();
        assert.deepEqual(c.ask.lines, [goes]);
        c.askClose();

        await c.openDel('01A');
        c.del.target = '01B';
        await c.delLoad();
        assert.equal(c.delSecLine, '');

        c.delPick('items', 'detach');
        await wait(5);
        assert.equal(c.delSecLine, items ? '4 bài rời Tin tức' : 'Rời loại này: Thùng rác rời Tin tức');
        await c.delGo();
        assert.deepEqual([c.ask.title, c.ask.lines], items ? ['Có 4 bài sẽ rời', ['4 bài rời Tin tức']] : ['Thùng rác sẽ rời', ['Thùng rác rời Tin tức']]);
        assert.equal(calls.filter((x) => x[0] === 'delete').length, 0, 'nothing is deleted before the answer');
        c.askOk();
        await wait(5);
        assert.deepEqual(calls.find((x) => x[0] === 'delete').slice(3), [null, 'detach', null, true, 0]);
    }
});

// A category's place in the delete dialog: under the section («01A») or under another category («01K»).
const K = node('01K', '01A', 'Tin nội bộ');
const PLACES = [
    { section: 'posts', label: 'Tin tức', options: [{ key: '01A', name: 'Tin công ty', level: 2, ok: true }, { key: '01B', name: 'Kiến thức', level: 2, ok: true }] },
    { section: 'services', label: 'Dịch vụ', options: [{ key: '01S', name: '', level: 1, root: true, ok: true }] },
];
const preview = (more = {}) => ({ ok: true, children: 0, categories: 1, items: 0, leavingItems: 0, sectionChange: false, held: false, inTrash: false, menuLinks: 0, limitedMembers: 0, mayMoveLimits: true, governed: false, kindRequired: false, targets: PLACES, ...more });
const removals = (calls) => calls.filter((x) => x[0] === 'delete' || x[0] === 'merge');
const later = () => {
    let done;
    const wait = new Promise((r) => (done = r));
    return { wait, done };
};
// The dialogs' screen: `answer(children, target, how, merge)` is the server's preview.
const dialogs = (answer, more = {}) => screen([[R, 1], [A, 2], [K, 3], [B, 2]], {
    deletePreview: (s, k, children, target, merge, how) => answer(children, how === 'detach' ? null : target, how, merge),
    delete: () => ({ ok: true, items: 0, categories: 1 }), merge: () => ({ ok: true, items: 0, categories: 1 }), ...more,
}, { texts: words });

test('an empty category is deleted with the place the dialog names, so its menu links and limits go there', async () => {
    const { c, calls } = dialogs((children, target) => preview({ menuLinks: target ? 2 : 0 }));
    await c.openDel('01K');
    assert.equal(c.delAsksPlace, false, 'nothing is filed there and nobody is limited to it');
    assert.ok(c.delFx.includes('2 liên kết theo "Tin công ty"'));
    await c.delGo();
    assert.deepEqual(removals(calls), [['delete', 'posts', '01K', null, 'reassign', '01A', false, 0]]);
});

test('an empty category right under its section names no place, promises no menu link and sends none', async () => {
    const { c, calls } = dialogs((children, target) => preview({ menuLinks: target ? 2 : 0 }));
    await c.openDel('01A');
    assert.equal(c.delFx.some((x) => x.includes('liên kết')), false);
    await c.delGo();
    assert.deepEqual(removals(calls), [['delete', 'posts', '01A', null, null, null, false, 0]]);
});

// The server's menu figures are the same whatever place is picked: the browser chooses what to say.
const MENUS = { menuLinks: 3, menuLost: 2, menuLostBelow: 0 };
const menuLines = (c) => c.delFx.filter((x) => x.includes('liên kết'));
const FOLLOW = (name) => `3 liên kết theo "${name}"`;

test('the menu line follows the pick at once, before the server answers', async () => {
    let gate = null;
    const { c } = dialogs(async () => {
        if (gate) {
            await gate.wait;
        }
        return preview({ items: 3, ...MENUS });
    });
    await c.openDel('01A'); // a place is asked for and not picked yet
    assert.equal(c.del.target, '');
    assert.deepEqual(menuLines(c), [FOLLOW('…')]);
    assert.equal(c.delMenuChecking, false, 'not on the first load');

    gate = later();
    const pick = async (field, value, line) => {
        c.delPick(field, value);
        assert.deepEqual(menuLines(c), [line]);
        assert.equal(c.delMenuChecking, true);
        gate.done();
        await wait(5);
        assert.deepEqual([menuLines(c), c.delMenuChecking, c.del.changed], [[line], false, false]);
        gate = later();
    };
    await pick('target', '01B', FOLLOW('Kiến thức'));
    await pick('items', 'detach', '2 liên kết sẽ mất. Hãy chọn nơi chuyển.');
    await pick('items', 'reassign', FOLLOW('Kiến thức'));
    await pick('target', '', FOLLOW('…'));
});

test('menu items that would show nothing any more are said with what is under them, and a way to keep them only when there is one', async () => {
    const none = [{ section: 'posts', label: 'Tin tức', options: [{ key: '01B', name: 'B', level: 2, ok: false }] }];
    for (const [more, line] of [
        [{}, '2 liên kết sẽ mất. Hãy gộp.'],
        [{ menuLostBelow: 5 }, '2 liên kết sẽ mất, cùng 5 con. Hãy gộp.'],
        [{ menuLost: 1 }, '1 liên kết (một) sẽ mất. Hãy gộp.'],
        [{ menuLost: 1, menuLostBelow: 5 }, '1 liên kết (một) sẽ mất, cùng 5 con. Hãy gộp.'],
        [{ targets: none }, '2 liên kết sẽ mất.'],
        [{ menuLost: 0 }, undefined],
    ]) {
        const { c } = dialogs(() => preview({ ...MENUS, ...more }));
        await c.openDel('01A'); // empty and right under its section: no place to go
        assert.deepEqual(menuLines(c), line ? [line] : []);
    }
    const one = dialogs(() => preview({ menuLinks: 1, menuLost: 1 }));
    await one.c.openDel('01K');
    assert.deepEqual(menuLines(one.c), ['1 liên kết (một) theo "Tin công ty"']);
});

// Deleting with what is under it loses more than the first answer said.
const grows = (more = {}) => (children) => preview({ children: 1, categories: children === 'delete' ? 2 : 1, ...MENUS, menuLost: children === 'delete' ? 4 : 2, ...more });
const focusList = () => {
    const el = document.createElement('ul');
    el.id = 'cm-del-fx';
    el.tabIndex = -1;
    document.body.append(el);
    return el;
};

test('a line that changes under the person\'s eyes stops the first press, the next one deletes', async () => {
    const { c, calls } = dialogs(grows());
    await c.openDel('01A');
    c.delPick('children', 'delete');
    await wait(5);
    assert.equal(c.del.changed, true);
    const list = focusList();
    await c.delGo();
    await wait(1);
    assert.deepEqual([removals(calls).length, c.del.changed, c.del.busy, document.activeElement], [0, false, false, list]);
    await c.delGo();
    assert.equal(removals(calls).length, 0, 'the second press of a double click');
    await reading();
    await c.delGo();
    assert.equal(removals(calls).length, 1);
});

// the moment after the stop in which a press does nothing
const reading = () => wait(620);

test('a press while the figures are being checked waits for them, even with the pick back where it was', async () => {
    let gate = null;
    let lost = 2;
    let fails = false;
    const { c, calls } = dialogs(async () => {
        await gate?.wait;
        if (fails) {
            throw new Error('lost');
        }
        return preview({ children: 1, ...MENUS, menuLost: lost });
    });
    await c.openDel('01A');
    gate = later();
    lost = 7;
    c.delPick('children', 'delete');
    c.delPick('children', 'lift');
    assert.equal(c.delMenuChecking, true);
    const go = c.delGo();
    await wait(5);
    assert.equal(removals(calls).length, 0);
    gate.done();
    await go;
    assert.deepEqual([removals(calls).length, c.del.changed, c.del.busy, menuLines(c)], [0, true, false, ['7 liên kết sẽ mất. Hãy gộp.']]);

    // and when that answer is lost nothing is deleted either, however often it is pressed
    gate = later();
    fails = true;
    c.delPick('children', 'delete');
    c.delPick('children', 'lift');
    const again = c.delGo();
    gate.done();
    await again;
    await c.delGo();
    assert.deepEqual([removals(calls).length, c.del.err, c.del.busy], [0, 'Mất mạng', false]);
});

test('an answer that moves the pick keeps the sentence while items are still lost, and says nothing when a place takes them', async () => {
    let more = {};
    const { c } = dialogs((children) => preview({ items: 3, children: 1, ...MENUS, menuLost: children === 'delete' ? 4 : 2, ...more }));
    await c.openDel('01K');
    c.delPick('items', 'detach');
    await wait(5);
    more = { governed: true }; // taking out is locked meanwhile: the posts and the links move again
    c.delPick('children', 'delete');
    await wait(5);
    assert.deepEqual([c.del.items, menuLines(c), c.del.changed], ['reassign', [FOLLOW('Tin công ty')], false]);

    const gone = [{ section: 'posts', label: 'Tin tức', options: [{ key: '01B', name: 'B', level: 2, ok: false }] }];
    let kept = {};
    const empty = dialogs((children) => preview({ children: 1, ...MENUS, menuLost: children === 'delete' ? 4 : 2, ...kept }));
    await empty.c.openDel('01K');
    kept = { targets: gone }; // the picked place cannot be used any more
    empty.c.delPick('children', 'delete');
    await wait(5);
    assert.deepEqual([empty.c.del.target, menuLines(empty.c), empty.c.del.changed], ['', ['4 liên kết sẽ mất.'], true]);
});

test('nothing is said to be checked when no menu item is concerned', async () => {
    let gate = null;
    const { c } = dialogs(async () => {
        await gate?.wait;
        return preview({ children: 1, menuLinks: 0, menuLost: 0, menuLostBelow: 0 });
    });
    await c.openDel('01A');
    gate = later();
    c.delPick('children', 'delete');
    assert.deepEqual([c.del.checking, c.delMenuChecking], [true, false]);
    gate.done();
    await wait(5);
});

test('another pick takes the sentence away', async () => {
    let lost = false;
    const { c } = dialogs((children) => {
        if (lost) {
            throw new Error('lost');
        }
        return grows()(children);
    });
    await c.openDel('01A');
    c.delPick('children', 'delete');
    await wait(5);
    assert.equal(c.del.changed, true);
    lost = true;
    c.delPick('children', 'lift');
    assert.equal(c.del.changed, false);
    await wait(5);
    assert.deepEqual([c.del.changed, c.del.checking, c.del.err], [false, false, 'Mất mạng']);
});

test('a press that has to ask again stops when the line comes back different', async () => {
    const { c, calls } = dialogs(grows());
    await c.openDel('01A');
    c.del.children = 'delete';
    await c.delGo(); // the button says another thing now, too
    assert.deepEqual([removals(calls).length, c.del.changed, c.del.busy], [0, true, false]);

    // the same button, another line
    const same = dialogs((children) => preview({ children: 1, ...MENUS, menuLost: children === 'delete' ? 4 : 2 }));
    await same.c.openDel('01A');
    same.c.del.children = 'delete';
    await same.c.delGo();
    assert.deepEqual([removals(same.calls).length, same.c.del.changed, same.c.del.busy], [0, true, false]);
    await same.c.delGo();
    assert.equal(removals(same.calls).length, 0);
    await reading();
    await same.c.delGo();
    assert.equal(removals(same.calls).length, 1);
});

test('after a refusal that changes the menu line the next press only reads it', async () => {
    let n = 2;
    const { c, calls } = dialogs(() => preview({ ...MENUS, menuLost: n }), {
        delete: () => (n === 4 ? { ok: true, items: 0, categories: 1 } : ((n = 4), { ok: false, message: 'Vừa đổi' })),
    });
    await c.openDel('01A');
    await c.delGo();
    assert.equal(c.del.changed, true);
    await c.delGo();
    assert.equal(removals(calls).length, 1);
    await reading();
    await c.delGo();
    assert.equal(removals(calls).length, 2);
});

test('an empty category that is somebody\'s limit asks for a place, under a legend of its own', async () => {
    const { c, calls } = dialogs(() => preview({ limitedMembers: 2 }));
    await c.openDel('01A');
    assert.deepEqual([c.delAsksPlace, c.delLegend, c.delScopeLine], [true, 'Phạm vi làm việc', 'Phạm vi của 2 người, chọn nơi nhận']);
    await c.delGo();
    assert.deepEqual([c.del.err, removals(calls).length], ['Chọn nơi nhận', 0]);

    c.del.target = '01B';
    await c.delLoad();
    assert.equal(c.delScopeLine, '2 người sẽ viết trong "Kiến thức"');
    await c.delGo();
    assert.deepEqual(removals(calls), [['delete', 'posts', '01A', null, 'reassign', '01B', false, 2]]);
});

test('a limit moved to a category above what goes is said to be wider, one moved elsewhere is not', async () => {
    const { c } = dialogs((children, target) => preview({ limitedMembers: 1, limitsWiden: target === '01A' }));
    await c.openDel('01K');
    assert.equal(c.delScopeLine, '1 người viết được cả "Tin công ty" (rộng hơn)');
    c.del.target = '01B';
    await c.delLoad();
    assert.equal(c.delScopeLine, '1 người sẽ viết trong "Kiến thức"');
});

test('after a refusal the dialog is drawn again as things are now, under the reason', async () => {
    let limited = 0;
    const { c, calls } = dialogs(() => preview({ limitedMembers: limited }), {
        delete: () => (limited ? { ok: true, items: 0, categories: 1 } : ((limited = 1), { ok: false, reason: 'limits_changed', message: 'Vừa thêm người' })),
    });
    await c.openDel('01K');
    assert.equal(c.delAsksPlace, false);
    await c.delGo();
    assert.deepEqual([c.del.err, c.del.busy, c.delAsksPlace, c.del.target], ['Vừa thêm người', false, true, '01A']);
    await c.delGo();
    assert.deepEqual(removals(calls).map((x) => x.at(-1)), [0, 1], 'what the person has read is sent');
    assert.equal(c.del, null);
});

test('while the dialog is drawn again after a refusal a second press sends nothing; a dialog closed meanwhile still says the outcome', async () => {
    const gate = later();
    let refused = false;
    const { c, calls } = dialogs(async () => {
        if (refused) {
            await gate.wait;
        }
        return preview();
    }, { delete: () => ((refused = true), { ok: false, message: 'Chưa xóa được' }) });
    await c.openDel('01K');
    const press = c.delGo();
    await wait(5);
    await c.delGo();
    gate.done();
    await press;
    assert.deepEqual([removals(calls).length, c.del.err, c.del.busy], [1, 'Chưa xóa được', false]);

    for (const answer of [{ ok: false, message: 'Chưa xóa được' }, { ok: true, items: 0, categories: 1 }]) {
        const sent = later();
        const two = dialogs(() => preview(), { delete: async () => (await sent.wait, answer) });
        const said = [];
        two.c.say = (text, kind) => said.push(kind);
        await two.c.openDel('01K');
        const going = two.c.delGo();
        two.c.delClose();
        sent.done();
        await going;
        assert.deepEqual([said, two.c.del], [[answer.ok ? 'success' : 'error'], null]);
    }
});

test('«Thử lại» after a lost connection deletes the category it was pressed for, not the one open by then', async () => {
    let lost = true;
    const { c, calls } = dialogs(() => preview(), { delete: () => {
        if (lost) {
            lost = false;
            throw new Error('offline');
        }
        return { ok: true, items: 0, categories: 1 };
    } });
    let retry;
    c.say = (text, kind, action) => (retry = action?.run ?? retry);
    await c.openDel('01K');
    await c.delGo();
    c.delClose();
    await c.openDel('01B');
    await retry();
    await wait(5);
    assert.deepEqual(removals(calls).map((x) => x[2] ?? x.args?.[1]), ['01K', '01K']);
});

test('the dialog of a category deleted meanwhile closes too when it was opened again', async () => {
    const sent = later();
    const { c } = dialogs(() => preview(), { delete: async () => (await sent.wait, { ok: true, items: 0, categories: 1 }) });
    await c.openDel('01K');
    const going = c.delGo();
    c.delClose();
    await c.openDel('01K');
    sent.done();
    await going;
    assert.equal(c.del, null);
});

test('an answer that comes late leaves the dialog of another category open', async () => {
    const sent = later();
    const { c } = dialogs(() => preview(), { delete: async () => (await sent.wait, { ok: true, items: 0, categories: 1 }) });
    await c.openDel('01K');
    const going = c.delGo();
    c.delClose();
    await c.openDel('01B');
    sent.done();
    await going;
    assert.equal(c.del.k, '01B');
});

test('«Thử lại» asks again before posts leave their section: the place may have been changed since', async () => {
    const { c, calls } = dialogs((children, target) => preview({ items: 4, leavingItems: target ? 4 : 0, sectionChange: Boolean(target) }), { delete: () => {
        throw new Error('offline');
    } });
    let retry;
    c.say = (text, kind, action) => (retry = action?.run ?? retry);
    await c.openDel('01K');
    c.del.target = '01S';
    await c.delLoad();
    await c.delGo();
    c.askOk();
    await wait(5);
    assert.deepEqual([c.ask, removals(calls).length], [null, 1]);
    await retry();
    await wait(5);
    assert.deepEqual([c.ask?.lines, removals(calls).length], [['4 bài: Tin tức → Dịch vụ'], 1]);
});

test('a dialog closed while it is drawn again after a refusal still says why', async () => {
    const gate = later();
    let refused = false;
    const { c } = dialogs(async () => {
        if (refused) {
            await gate.wait;
        }
        return preview();
    }, { delete: () => ((refused = true), { ok: false, message: 'Chưa xóa được' }) });
    const said = [];
    c.say = (text, kind) => said.push([text, kind]);
    await c.openDel('01K');
    const press = c.delGo();
    await wait(5);
    c.delClose();
    gate.done();
    await press;
    assert.deepEqual([said, c.del], [[['Chưa xóa được', 'error']], null]);
});

test('the legend counts what is filed, names the Trash, or says where a merge goes', async () => {
    let now = preview({ items: 4, limitedMembers: 1 });
    const { c } = dialogs(() => now);
    await c.openDel('01A');
    assert.equal(c.delLegend, '4 nounPosts đang gắn');
    now = preview({ held: true, inTrash: true });
    await c.openDel('01A');
    assert.deepEqual([c.delAsksPlace, c.delLegend], [true, 'bài trong Thùng rác']);
    now = preview();
    await c.openDel('01A', true);
    assert.deepEqual([c.delAsksPlace, c.delLegend], [true, 'Gộp vào']);
});

test('someone who may not move those limits is told before a place is picked, and nothing is sent', async () => {
    for (const merge of [false, true]) {
        const { c, calls } = dialogs(() => preview({ limitedMembers: 1, mayMoveLimits: false }));
        await c.openDel('01A', merge);
        assert.equal(c.delScopeLine, 'Phạm vi của 1 người, nhờ quản lý');
        await c.delGo();
        assert.equal(c.del.err, 'Phạm vi của 1 người, nhờ quản lý');
        c.del.target = '01B';
        await c.delLoad();
        assert.equal(c.delScopeLine, 'Phạm vi của 1 người, nhờ quản lý');
        await c.delGo();
        assert.equal(removals(calls).length, 0);
    }
});

test('"Bỏ gắn" does not stand where a limit goes too, nor where nothing is left to take out', async () => {
    const { c, calls } = dialogs((children, target) => preview(children === 'delete'
        ? { children: 1, categories: 2, items: 3, limitedMembers: 1, menuLinks: target ? 1 : 0 }
        : { children: 1, items: 3, menuLinks: target ? 1 : 0 }));
    await c.openDel('01K');
    c.delPick('items', 'detach');
    await wait(5);
    assert.deepEqual([c.delMove, c.delFx.some((x) => x.includes('liên kết'))], [false, false]);
    c.delPick('children', 'delete');
    await wait(5);
    assert.deepEqual([c.delMove, c.del.p.menuLinks], [true, 1], 'the figures are the ones of the choice that stands');
    await c.delGo();
    assert.deepEqual(removals(calls), [['delete', 'posts', '01K', 'delete', 'reassign', '01A', false, 1]]);

    const other = dialogs((children, target) => preview(children === 'delete' ? { children: 1, categories: 2, items: 3 } : { children: 1, menuLinks: target ? 1 : 0 }));
    await other.c.openDel('01K');
    other.c.delPick('children', 'delete');
    await wait(5);
    other.c.delPick('items', 'detach');
    await wait(5);
    assert.equal(other.c.delMove, false);
    other.c.delPick('children', 'lift');
    await wait(5);
    assert.deepEqual([other.c.delAsksPlace, other.c.delMove, other.c.del.p.menuLinks], [false, true, 1]);
});

test('a place that goes with the category is dropped, and no sentence names it any more', async () => {
    const { c } = dialogs((children, target) => preview({ children: 1, items: 3, menuLinks: target ? 2 : 0, targets: children === 'delete' ? PLACES.slice(1) : PLACES }));
    await c.openDel('01K');
    assert.ok(c.delFx.includes('2 liên kết theo "Tin công ty"'));
    c.delPick('children', 'delete');
    await wait(5);
    assert.deepEqual([c.del.target, c.del.p.menuLinks, c.delFx.some((x) => x.includes('liên kết'))], ['', 0, false]);
});

test('pressed before the answer for the place picked, or after it was lost, the dialog asks the server again and then the question', async () => {
    const goes = (children, target) => preview({ items: 4, leavingItems: target === '01S' ? 4 : 0, sectionChange: target === '01S' });
    const slow = later();
    let mode = 'ok';
    const { c, calls } = dialogs(async (children, target) => {
        if (mode === 'lost') {
            throw new Error('lost');
        }
        if (mode === 'slow') {
            mode = 'ok';
            await slow.wait;
        }
        return goes(children, target);
    });
    await c.openDel('01K');
    mode = 'slow';
    c.del.target = '01S';
    const first = c.delLoad();
    await c.delGo();
    assert.deepEqual(c.ask.lines, ['4 bài: Tin tức → Dịch vụ'], 'the question comes although the first answer is still out');
    slow.done();
    await first;
    c.askClose();

    await c.openDel('01K');
    mode = 'lost';
    c.del.target = '01S';
    await c.delLoad();
    assert.equal(c.del.err, 'Mất mạng');
    await c.delGo();
    assert.deepEqual([c.del.err, c.ask, removals(calls).length], ['Mất mạng', null, 0], 'still lost: nothing is asked and nothing goes');
    mode = 'ok';
    await c.delGo();
    assert.deepEqual([c.ask.lines, removals(calls).length], [['4 bài: Tin tức → Dịch vụ'], 0]);
    c.askOk();
    await wait(5);
    assert.deepEqual(removals(calls), [['delete', 'posts', '01K', null, 'reassign', '01S', true, 0]]);
});

test('a press made before the figures were there, or of a button that says something else now, deletes nothing', async () => {
    let lost = true;
    const { c, calls } = dialogs((children) => {
        if (lost) {
            throw new Error('lost');
        }
        return preview(children === 'delete' ? { children: 1, categories: 2 } : { children: 1 });
    });
    await c.openDel('01K');
    assert.equal(c.del.p, null);
    lost = false;
    await c.delGo();
    assert.deepEqual([c.del.p.children, removals(calls).length], [1, 0], 'the figures come first');

    c.del.children = 'delete';
    await c.delGo();
    assert.deepEqual([c.delBtn, removals(calls).length], ['Xóa 2 chuyên mục', 0]);
    await c.delGo();
    assert.deepEqual(removals(calls), [['delete', 'posts', '01K', 'delete', 'reassign', '01A', false, 0]]);
});

test('two presses while the server is asked again delete once; a choice changed meanwhile deletes nothing', async () => {
    const gate = later();
    let slow = false;
    const { c, calls } = dialogs(async () => {
        if (slow) {
            await gate.wait;
        }
        return preview({ items: 4 });
    });
    await c.openDel('01K');
    slow = true;
    c.del.target = '01B';
    const presses = [c.delGo(), c.delGo()];
    gate.done();
    await Promise.all(presses);
    assert.deepEqual(removals(calls), [['delete', 'posts', '01K', null, 'reassign', '01B', false, 0]]);

    const again = later();
    let hold = false;
    const two = dialogs(async () => {
        if (hold) {
            await again.wait;
        }
        return preview({ items: 4 });
    });
    await two.c.openDel('01K');
    hold = true;
    two.c.del.target = '01B';
    const press = two.c.delGo();
    two.c.delPick('target', '01S');
    again.done();
    await press;
    await wait(5);
    assert.deepEqual([removals(two.calls).length, two.c.del.busy], [0, false]);
});

test('an answer that comes late, or fails late, never replaces the one for the later choice', async () => {
    for (const fails of [false, true]) {
        const slow = later();
        const { c, calls } = dialogs(async (children, target) => {
            if (target === '01B') {
                await slow.wait;
                if (fails) {
                    throw new Error('lost');
                }
            }
            return preview({ items: 4, menuLinks: target === '01B' ? 9 : 1 });
        });
        await c.openDel('01K');
        c.del.target = '01B';
        const first = c.delLoad();
        c.del.target = '01S';
        await c.delLoad();
        slow.done();
        await first;
        assert.deepEqual([c.del.p.menuLinks, c.del.err, calls.filter((x) => x[0] === 'deletePreview').length], [1, '', 3]);
    }
});

test('no menu link is promised a place once the items are only taken out, whatever became of the answer', async () => {
    let lost = false;
    const { c } = dialogs((children, target) => {
        if (lost) {
            throw new Error('lost');
        }
        return preview({ items: 4, menuLinks: target ? 2 : 0 });
    });
    await c.openDel('01K');
    assert.ok(c.delFx.includes('2 liên kết theo "Tin công ty"'));
    lost = true;
    c.delPick('items', 'detach');
    await wait(5);
    assert.deepEqual([c.del.err, c.delFx.some((x) => x.includes('liên kết'))], ['Mất mạng', false]);
});

test('the note on the approval workflow is for posts: a document type has its own reason on "Bỏ gắn"', async () => {
    let now = preview({ items: 4, governed: true });
    const { c } = dialogs(() => now);
    assert.equal(c.delGovNote, false);
    await c.openDel('01A');
    assert.equal(c.delGovNote, true);
    now = preview({ items: 4, governed: true, kindRequired: true });
    await c.openDel('01A');
    assert.equal(c.delGovNote, false);
    now = preview({ items: 4 });
    await c.openDel('01A');
    assert.equal(c.delGovNote, false);
});

test('a merge into another section says so and asks before anything moves', async () => {
    const { c, calls } = dialogs((children, target) => preview({ items: 4, leavingItems: target === '01S' ? 4 : 0, sectionChange: target === '01S' }));
    await c.openDel('01K', true);
    assert.equal(c.delSecLine, '');
    c.del.target = '01B';
    await c.delLoad();
    assert.equal(c.delSecLine, '');
    c.del.target = '01S';
    await c.delLoad();
    assert.equal(c.delSecLine, '4 bài: Tin tức → Dịch vụ');
    await c.delGo();
    assert.deepEqual([c.ask.lines, removals(calls).length], [['4 bài: Tin tức → Dịch vụ'], 0]);
    c.askOk();
    await wait(5);
    assert.deepEqual(removals(calls), [['merge', 'posts', '01K', '01S', true, 0]]);
});

test('the search and "Chuyển đến…" wait on their own timers', async () => {
    const { c, calls } = screen([[R, 1], [A, 2], [B, 2]], { search: () => ({ ok: true, keys: ['01A'] }), moveTargets: () => ({ ok: true, items: 0, groups: [] }) });
    c.q = 'tin';
    c.search();
    await c.openMv('01B');
    c.mv.q = 'ki';
    c.mvQuery();
    await wait(320);
    assert.equal(calls.filter((x) => x[0] === 'search').length, 1, 'the search still ran');
    assert.equal(calls.filter((x) => x[0] === 'moveTargets').length, 2);
});

test('typed text is put into a sentence as typed', () => {
    const { c } = screen([[R, 1]]);
    assert.equal(c.fill('Không có chuyên mục nào khớp ":q"', { q: "$& và $'" }), 'Không có chuyên mục nào khớp "$& và $\'"');
});

test('an emptied slug is made again from the name when the field is left; a name the browser cannot read stays blank for the server', () => {
    const { c } = screen([[R, 1], [A, 2]]);
    c.openEdit('01A');
    c.fSlug = '';
    c.slugBlur();
    assert.equal(c.fSlug, 'tin-cong-ty');
    assert.equal(c.slugBad, false);
    c.fSlug = '';
    c.fName = '!!!';
    c.fSlug = '';
    c.slugBlur();
    assert.equal(c.fSlug, '');
    assert.equal(c.slugBad, false);
    c.destroy();
});

test('the drawer shows the source and the open version as pills; «+N» lists every version with its state, finds one by name or code and opens it', async () => {
    const langs = { locales: ['vi', 'en', 'ja', 'zh'], langNames: { vi: 'Tiếng Việt', en: 'Tiếng Anh', ja: 'Tiếng Nhật', zh: 'Tiếng Trung' }, bases: { vi: 'web.vn/', en: 'web.vn/en/', ja: 'web.vn/ja/', zh: 'web.vn/zh/' } };
    const both = node('01M', '01R', 'Tin công ty', { names: { vi: 'Tin công ty', en: 'Company news', ja: 'ニュース' }, slugs: { vi: 'tin-cong-ty', en: 'company-news' } });
    const { c } = screen([[R, 1], [both, 2]], {}, langs);
    c.openEdit('01M');
    assert.deepEqual(langs.locales.filter((l) => c.langShown(l)), ['vi'], 'the source alone while it is open');
    assert.equal(c.langMore, 3);
    assert.equal(c.langProg, '2/4 phiên bản đủ', 'the line is the text with its numbers');
    assert.deepEqual(langs.locales.map((l) => c.langState(l)), ['stFull', 'stFull', 'stMiss', 'stEmpty'], 'a name without its link still lacks a field');
    assert.equal(c.lineWarn, false, 'the source never warns');

    c.langToggle();
    assert.equal(c.langOpen, true);
    const group = document.createElement('div');
    const inside = document.createElement('button');
    group.append(inside);
    document.body.append(group);
    c.langLeave({ relatedTarget: inside, currentTarget: group });
    assert.equal(c.langOpen, true, 'focus moving within the group keeps the panel');
    c.langLeave({ relatedTarget: null, currentTarget: group });
    assert.equal(c.langOpen, true, 'focus leaving the window keeps it too');
    c.langLeave({ relatedTarget: document.body, currentTarget: group });
    assert.equal(c.langOpen, false, 'focus moving out of the group shuts the panel');
    c.langToggle();
    c.langQ = 'trung';
    assert.deepEqual(langs.locales.filter((l) => c.langHit(l)), ['zh'], 'by name, without its accents');
    c.langQ = 'JA';
    assert.deepEqual(langs.locales.filter((l) => c.langHit(l)), ['ja'], 'or by code');
    assert.equal(c.langAnyHit(), true, 'a match keeps the panel without the empty message');
    c.langQ = 'khong co';
    assert.equal(c.langAnyHit(), false, 'nothing matches: the panel shows the shared no-result message');
    c.langQ = 'JA';
    c.langGo('zh');
    assert.equal(c.langOpen, false);
    assert.equal(c.langQ, '', 'the search starts empty next time');
    assert.equal(c.cur, 'zh');
    assert.deepEqual(langs.locales.filter((l) => c.langShown(l)), ['vi', 'zh'], 'the version opened joins the source');
    assert.equal(c.langMore, 2);
    assert.equal(c.lineWarn, true, 'a version without its name warns');
    c.fName = 'Xin wen';
    c.slugBlur();
    assert.equal(c.langState('zh'), 'stFull');
    assert.equal(c.lineWarn, false);

    c.langToggle();
    c.panClose();
    c.pan = null;
    c.openEdit('01M');
    assert.equal(c.langOpen, false, 'a drawer opened again starts with the panel shut');
    c.destroy();
});

test('the rows are read from the document, so a read made from inside the drawer (whose own root holds no rows) still finds them', () => {
    const { c } = screen([[R, 1], [A, 2]]);
    c.$root = document.createElement('div');
    c.$el = c.$root;
    assert.deepEqual(c.all().map((n) => n.key), ['01R', '01A']);
    c.destroy();
});

// ---- «Khối trên / dưới danh sách» --------------------------------------------------------------
const bands = {
    before_list: { mode: 'own', own: { vi: [{ name: 'Vì sao chọn An Vinh?', kind: 'Tính năng', items: 4 }, { name: 'Kêu gọi', kind: 'Kêu gọi', items: 0 }, { name: 'Đối tác', kind: 'Đối tác', items: 1 }] } },
    after_list: { mode: 'default', own: {} },
};
const site = { before_list: {}, after_list: { vi: [{ name: 'Chưa thấy vị trí phù hợp?', kind: 'Kêu gọi' }] } };
const J = node('01J', '01R', 'Tuyển dụng', { bands });
const bandCfg = { bandSite: site, bandUrl: 'https://web.vn/admin/taxonomies/__key__/bands/__slot__' };

test('each band says what it shows now and where it comes from, and warns before its own blocks are dropped', () => {
    const { c } = screen([[R, 1], [J, 2]], {}, bandCfg);
    c.openEdit('01J');
    const top = c.bandView('before_list');
    assert.deepEqual([top.kind, top.nowTitle, top.list, top.canEdit, top.editHint, top.dropWarn], ['own', 'bandOwnT', ['Vì sao chọn An Vinh? · Tính năng · 4 ô', 'Kêu gọi · Kêu gọi', 'Đối tác · Đối tác · 1 ô (one)'], true, 'bandHintOwnHas', false]);
    const bot = c.bandView('after_list');
    assert.deepEqual([bot.kind, bot.nowSub, bot.list, bot.editHint, bot.defSub], ['default', 'bandDefS', ['Chưa thấy vị trí phù hợp? · Kêu gọi'], 'bandHintDef', 'bandOptDefHas']);

    c.pan.d.bands.before_list = 'none';
    const hidden = c.bandView('before_list');
    assert.deepEqual([hidden.kind, hidden.canEdit, hidden.list, hidden.dropWarn, hidden.short], ['none', false, [], true, 'bandShortNone']);
    c.pan.d.bands.before_list = 'default';
    assert.deepEqual([c.bandView('before_list').kind, c.bandView('before_list').nowTitle, c.bandView('before_list').defSub], ['empty', 'bandEmptyDef', 'bandOptDefNone']);
    c.pan.d.bands.after_list = 'own';
    assert.deepEqual([c.bandView('after_list').kind, c.bandView('after_list').nowTitle, c.bandView('after_list').editHint], ['empty', 'bandEmptyOwn', 'bandHintOwnEmpty']);
});

test('Save sends only the bands whose choice moved, with the mode it read; a new category starts on the website\'s default', async () => {
    const { c, calls } = screen([[R, 1], [J, 2]], {}, bandCfg);
    c.openEdit('01J');
    c.pan.d.bands.after_list = 'none';
    await c.save();
    assert.deepEqual(calls.filter((x) => x[0] === 'save').at(-1)[4].bands, { after_list: { mode: 'none', read: 'default' } });
    c.openEdit('01J');
    await c.save();
    assert.deepEqual(calls.filter((x) => x[0] === 'save').at(-1)[4].bands, {});
    c.openAdd('01R');
    assert.deepEqual(c.pan.d.bands, { before_list: 'default', after_list: 'default' });
    c.pan.d.names.vi = 'Dự án mới';
    c.pan.d.bands.before_list = 'none';
    await c.save();
    assert.deepEqual(calls.filter((x) => x[0] === 'save').at(-1)[4].bands, { before_list: { mode: 'none', read: 'default' } });
});

test('a call refused because the website closed is left to the page\'s box; any other failure is still said here', async () => {
    const closed = { status: 403, body: '<h1>closed</h1>' };
    let fails = closed;
    const no = () => Promise.reject(fails);
    const { c } = screen([[R, 1], [J, 2]], { save: no, move: no }, bandCfg);
    window.bsClosedRefusal = closed.body; // it stays on record until an update goes through again
    const outcome = async () => {
        c.toast = null;
        c.openEdit('01J');
        await c.save();
        const saved = [c.pan.err, c.pan.saving, c.toast];
        await c.doMove('01J', null, 0, false);
        const moved = c.toast?.text ?? null;
        c.toast = null;
        await c.addExample('Tin tức');
        return [...saved, moved, c.toast?.text ?? null];
    };
    assert.deepEqual(await outcome(), [null, false, null, null, null]);
    for (fails of [new TypeError('no network'), { status: 503, body: '' }, { status: 403, body: '<h1>no right</h1>' }]) {
        assert.deepEqual(await outcome(), ['network', false, null, 'netFail', 'netFail']);
    }
    delete window.bsClosedRefusal;
    fails = { status: 403 };
    assert.deepEqual(await outcome(), ['network', false, null, 'netFail', 'netFail']);
});

test('«Sửa trong Trình dựng trang» opens the band in the drawer\'s language; a new category is saved first, unsaved changes are asked about', async () => {
    went.length = 0;
    const { c, calls } = screen([[R, 1], [J, 2]], { save: () => ({ ok: true, key: '01N' }) }, bandCfg);
    c.openEdit('01J');
    c.editBand('after_list');
    assert.deepEqual(went, ['https://web.vn/admin/taxonomies/01J/bands/after_list?locale=vi']);
    assert.equal(c.toast.text, 'bandOpening');

    c.openEdit('01J');
    c.fName = 'Tuyển dụng mới';
    c.editBand('before_list');
    assert.equal(c.ask.title, 'unsavedTitle');
    c.askOk();
    assert.equal(c.pan, null);
    assert.equal(went.at(-1), 'https://web.vn/admin/taxonomies/01J/bands/before_list?locale=vi');
    assert.equal(calls.filter((x) => x[0] === 'save').length, 0, 'leaving without saving saves nothing');

    c.openAdd('01R');
    c.fName = 'Dự án';
    c.editBand('after_list');
    await wait(0);
    assert.equal(calls.filter((x) => x[0] === 'save').length, 1);
    assert.equal(went.at(-1), 'https://web.vn/admin/taxonomies/01N/bands/after_list?locale=vi');
    c.destroy();
});

test('back from the builder, the category\'s drawer opens again at the bands with the message', () => {
    const { c } = screen([[R, 1], [J, 2]], {}, { ...bandCfg, open: '01J', flash: 'Đã lưu' });
    assert.equal(c.pan.key, '01J');
    assert.equal(c.pan.more, true);
    assert.deepEqual([c.toast.text, c.toast.tone], ['Đã lưu', 'success']);
    const none = screen([[R, 1]], {}, { ...bandCfg, open: '01X', flash: 'Đã lưu' }).c;
    assert.equal(none.pan, null, 'a category gone meanwhile opens nothing');
});

// ---- «Dịch»: the names of the empty languages (admin-ai-fill.js) ----------------------------------
const names3 = { vi: 'Tiếng Việt', en: 'English', ja: '日本語' };
const aiW = {
    toMany: 'to :count', toOne: 'to :lang', busy: 'busy', off: 'off', failed: 'failed', quota: ':left left', quotaOut: 'none left', quotaTip: ':left for :count',
    need: 'need source', full: 'all filled', short: 'needs :words of :left', tip: ':words for :count, :rest after', done: 'did :count for :words', locked: 'locked', close: 'close',
};
const toasts = [];
document.addEventListener('bs-toast', (e) => toasts.push(e.detail));
const keptToast = { text: 'kept theirs', icon: 'error', stay: true, close: 'close' };
const gives = (code) => ({ ok: true, message: '', lines: [], words: 3, left: 900, texts: { name: code === 'ja' ? '会社ニュース' : 'Company news' } });

/** The screen in three languages with «Dịch» on; `answer(code)` is what the AI call gives back. */
function aiScreen(answer = gives, wire = {}, ai = {}, row = {}, more = {}) {
    toasts.length = 0;
    const asked = [];
    window.Livewire.find = () => ({ aiFill: (item, code, after) => { asked.push([item, code, after]); return Promise.resolve().then(() => answer(code)); } });
    const made = screen([[R, 1], [node('01A', '01R', 'Tin công ty', row), 2], [B, 2]], wire, {
        locales: ['vi', 'en', 'ja'], langNames: names3, bases: { vi: 'web.vn/', en: 'web.vn/en/', ja: 'web.vn/ja/' }, aiLines: true,
        ai: { main: 'name', on: true, locked: false, left: 1000, per: 3, limitWhy: 'outside', w: aiW, ...ai }, ...more,
    });
    return { ...made, asked };
}
const held = () => {
    let go;
    const gate = new Promise((r) => { go = r; });
    return { gate, go };
};

test('a run fills the names of the empty languages in the drawer only, with their links as for a typed name', async () => {
    const { c, calls, asked } = aiScreen();
    c.openEdit('01A');
    assert.equal(c.lineText, 'lineSrcAi');
    assert.equal(c.aiLabel(), 'to 2');
    assert.equal(c.aiTip(), '6 for 2, 994 after');
    assert.equal(c.aiQuotaTip(), '1.000 for 333');
    await c.aiRun();
    const item = { section: 'posts', key: '01A', parent: null, names: { vi: 'Tin công ty', en: '', ja: '' }, read: { vi: 'Tin công ty', en: '', ja: '' } };
    assert.deepEqual(asked, [[item, 'en', ['ja']], [{ ...item, names: { ...item.names, en: 'Company news' } }, 'ja', []]]);
    assert.deepEqual(c.pan.d.names, { vi: 'Tin công ty', en: 'Company news', ja: '会社ニュース' });
    assert.equal(c.pan.d.slugs.en, 'company-news');
    assert.equal(c.pan.d.slugs.ja, '');
    assert.deepEqual(calls.filter(([k]) => k === 'save'), []);
    assert.deepEqual(toasts, [{ text: 'did 2 for 6' }]);
    assert.equal(c.panDirty, true);
    assert.equal(c.langProg, '2/3 phiên bản đủ', 'a name whose link is still to come does not count');
    c.pickLang('ja');
    assert.deepEqual([c.langSt('ja'), c.langDot('ja'), c.langState('ja'), c.lineTone, c.lineText], ['ai', 'ai', 'stAi', 'ai', 'lineAi']);
    c.fSlug = 'kaisha-news';
    assert.deepEqual([c.langSt('ja'), c.langProg], ['ai', '3/3 phiên bản đủ']);
    c.destroy();
});

test('an AI name goes stale when the source name changes, and is the person\'s own once they touch it', async () => {
    const { c } = aiScreen();
    c.openEdit('01A');
    await c.aiRun();
    c.fName = 'Tin nội bộ';
    c.pickLang('en');
    assert.deepEqual([c.langSt('en'), c.langDot('en'), c.lineTone, c.lineText], ['stale', 'stale', 'warn', 'lineStale']);
    assert.equal(c.langProg, '1/3 phiên bản đủ');
    c.fName = 'Internal news';
    assert.deepEqual([c.langSt('en'), c.langDot('en'), c.lineTone], ['full', null, 'src']);
    assert.deepEqual(c.aiRead(), { ja: '' });
    c.destroy();
});

test('a name already there is never sent as empty, and the button says why it is off', async () => {
    const { c, asked } = aiScreen(gives, {}, {}, { names: { vi: 'Tin công ty', en: 'News', ja: 'ニュース' }, slugs: { vi: 'a', en: 'news', ja: 'n' } });
    c.openEdit('01A');
    assert.equal(c.aiWhy(), 'all filled');
    c.fName = ' ';
    assert.equal(c.aiWhy(), 'need source');
    await c.aiRun();
    assert.deepEqual([asked.length, toasts[0].text], [0, 'need source']);
    c.destroy();
    const poor = aiScreen(gives, {}, { left: 5 });
    poor.c.openEdit('01A');
    assert.equal(poor.c.aiWhy(), 'needs 6 of 5');
    poor.c.destroy();
    const limited = aiScreen(gives, {}, {}, { editable: false });
    limited.c.openEdit('01A');
    assert.equal(limited.c.aiWhy(), 'outside');
    limited.c.destroy();
    const off = aiScreen(gives, {}, { on: false });
    off.c.openAdd('01R');
    assert.equal(off.c.aiWhy(), 'off');
    off.c.destroy();
});

test('a new category sends its place and no key', async () => {
    const { c, asked } = aiScreen();
    c.openAdd('01R');
    c.fName = 'Tuyển dụng';
    c.pickLang('en');
    assert.equal(c.lineText, 'lineEmptyAi');
    await c.aiRun();
    assert.deepEqual(asked, [[{ section: 'posts', key: null, parent: '01R', names: { vi: 'Tuyển dụng', en: '', ja: '' }, read: { vi: '', en: '', ja: '' } }, 'en', []]]);
    assert.equal(c.fName, 'Company news');
    assert.equal(c.$wire.seoName, 'Company news');
    assert.deepEqual(c.aiRead(), {});
    c.destroy();
});

test('while it runs the drawer asks before it closes; leaving drops what is still on its way', async () => {
    const { gate, go } = held();
    const { c, asked } = aiScreen((code) => gate.then(() => gives(code)));
    c.openEdit('01A');
    const run = c.aiRun();
    assert.deepEqual([c.aiHeld('vi'), c.langDot('en'), c.langDot('ja')], [true, 'busy', 'busy']);
    c.panClose();
    assert.equal(c.ask.title, 'unsavedTitle');
    c.askOk();
    assert.deepEqual([c.pan, c.aiBusy], [null, false]);
    c.openEdit('01A');
    go();
    await run;
    await wait(5);
    assert.equal(asked.length, 1);
    assert.deepEqual([c.pan.d.names.en, c.langSt('en'), toasts.length], [undefined, 'empty', 0]);
    assert.equal(c.aiLeft, 900);
    c.destroy();
});

test('staying goes on with the next language', async () => {
    const { gate, go } = held();
    const { c, asked } = aiScreen((code) => gate.then(() => gives(code)));
    c.openEdit('01A');
    const run = c.aiRun();
    c.panClose();
    go();
    await wait(5);
    assert.equal(asked.length, 1, 'no further language while the question is open');
    c.askClose();
    await run;
    assert.equal(asked.length, 2);
    c.destroy();
});

test('saving from the question waits for the language on its way, saves it and asks no further one', async () => {
    const { gate, go } = held();
    const { c, calls, asked } = aiScreen((code) => gate.then(() => gives(code)), { save: () => ({ ok: true, key: '01A', kept: 'kept theirs' }) });
    c.openEdit('01A');
    c.aiRun();
    c.panClose();
    c.askAltGo();
    assert.equal(c.pan.saving, true);
    assert.deepEqual(calls.filter(([k]) => k === 'save'), []);
    go();
    await wait(10);
    const [name, , key, , data] = calls.find(([k]) => k === 'save');
    assert.deepEqual([name, key, data.names, data.aiRead], ['save', '01A', { vi: 'Tin công ty', en: 'Company news' }, { en: '' }]);
    assert.deepEqual([asked.length, c.pan, c.aiBusy], [1, null, false]);
    assert.deepEqual([c.toast.text, toasts], ['saved', [keptToast]]);
    c.destroy();
});

test('a name kept for somebody else is said in a toast of its own until it is closed, also when the move after the save is refused', async () => {
    const save = () => ({ ok: true, key: '01A', kept: 'kept theirs' });
    const { c } = aiScreen(gives, { save, move: () => ({ ok: false, reason: 'depth_exceeded', message: 'too deep' }) });
    c.openEdit('01A');
    c.pan.d.parent = '01B';
    await c.save();
    assert.deepEqual([c.toast.text, c.toast.tone, toasts], ['too deep', 'error', [keptToast]]);
    c.destroy();
    const moved = aiScreen(gives, { save, move: () => ({ ok: true, undo: 'u1' }) }).c;
    moved.openEdit('01A');
    moved.pan.d.parent = '01B';
    await moved.save();
    assert.deepEqual([moved.toast.text, moved.toast.undo, toasts], ['saved', true, [keptToast]]);
    moved.destroy();
    const plain = aiScreen(gives, { save: () => ({ ok: true, key: '01A' }) }).c;
    plain.openEdit('01A');
    await plain.save();
    assert.deepEqual([plain.toast.text, toasts], ['saved', []]);
    plain.destroy();
});

test('saving on the way to the page builder leaves that toast for the builder', async () => {
    went.length = 0;
    const left = [];
    window.bsLeaveTo = (...a) => left.push(a);
    const answer = { ok: true, key: '01A', kept: 'kept theirs' };
    const { c } = aiScreen(gives, { save: () => answer, move: () => ({ ok: true }) }, {}, {}, bandCfg);
    const go = async (parent) => {
        c.openEdit('01A');
        c.fName = 'Tin nội bộ';
        c.pan.d.parent = parent;
        c.editBand('after_list');
        c.askAltGo();
        await wait(5);
    };
    const url = 'https://web.vn/admin/taxonomies/01A/bands/after_list?locale=vi';
    await go('01R');
    await go('01B');
    assert.deepEqual([left, went, toasts], [[[url, keptToast], [url, keptToast]], [], []]);
    delete answer.kept;
    await go('01R');
    assert.deepEqual([left.length, went], [2, [url]]);
    delete window.bsLeaveTo;
    c.destroy();
});

test('a refused save lets the run go on', async () => {
    const { gate, go } = held();
    const { c, asked } = aiScreen((code) => gate.then(() => gives(code)), { save: () => ({ ok: false, reason: 'name_invalid', message: 'no' }) });
    c.openEdit('01A');
    const run = c.aiRun();
    c.panClose();
    c.askAltGo();
    go();
    await run;
    assert.deepEqual([asked.length, c.pan.errText, c.pan.d.names.ja], [2, 'no', '会社ニュース']);
    c.destroy();
});
