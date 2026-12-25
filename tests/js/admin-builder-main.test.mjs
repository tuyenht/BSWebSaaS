// The main button of the page builder's bar (resources/js/admin-builder-main.js) and the parts under a block
// in «Bố cục» (admin-builder.js part). `node --test tests/js/admin-builder-main.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { builder, markPart } from '../../resources/js/admin-builder.js';
import { ARM, ARM_REST } from '../../resources/js/admin-builder-main.js';
import { restOf } from '../../resources/js/admin-builder-type.js';

// read before a test puts its own clock in
const later = globalThis.setTimeout;
const wait = (ms) => new Promise((done) => later(done, ms));

const SAY = { arm_toast: 'Còn :parts', arm_toast_err: 'Còn :parts, chưa bật chặn', arm_off: 'trở lại «:button»', call_lost: 'mất kết nối', err_403: 'không có quyền', ie_kept: 'giữ tiêu đề cũ', ie_lost: 'chữ chưa được giữ' };

function open(t, { ask = 0, main = 'publish', narrow = false } = {}) {
    const dom = new JSDOM(`<body><div id="r"><button id="main" data-pb-label="Cập nhật"></button><button data-pb-pick="1" id="row"></button>
        <ul class="pb-kids"><li><button id="kid"></button></li></ul>
        <div id="pb-right"><div data-pb-insp="1"><div data-pb-groups="1"><div data-pb-grp="text"><label id="h">Tiêu đề<input wire:model.live="blocks.1.props.heading"></label></div>
        <div data-pb-grp="list" data-pb-pane="content"><fieldset wire:key="list-1-items"><label>Tên<input wire:model="blocks.1.props.items.0.name"></label></fieldset></div>
        <div data-pb-text id="pv"><input type="hidden" wire:model="blocks.1.props.html"></div></div></div></div></div></body>`, { url: 'https://admin.example.test/', pretendToBeVisual: true });
    const w = dom.window;
    w.HTMLElement.prototype.getClientRects = () => [{}];
    w.HTMLElement.prototype.scrollIntoView = () => {};
    w.matchMedia = (q) => ({ matches: narrow && q === '(max-width: 1023px)' });
    const names = { window: w, document: w.document, Node: w.Node, Element: w.Element, requestAnimationFrame: (fn) => setTimeout(fn, 0) };
    Object.assign(globalThis, names);
    const b = builder({ preview: '/p', say: SAY, lib: {} });
    const $ = (id) => w.document.getElementById(id);
    b.$root = $('r');
    b.$refs = { main: $('main'), live: { dataset: { pbAsk: ask === null ? '' : String(ask), pbPrint: 'a', pbParts: `${ask} mục`, pbMain: main, pbCount: '3' } } };
    b.$nextTick = (f) => (f ? f() : Promise.resolve());
    b.open = true;
    b.sel = 1;
    const calls = [];
    const wire = (name) => async () => {
        calls.push(name);
    };
    b.$wire = { publish: wire('publish'), save: wire('save'), $commit: wire('$commit'), $errors: { any: () => false, messages: () => ({}) } };
    t.after(async () => {
        b.disarm();
        // the frames a mark still waits for run while the page is there
        await wait(80);
        Object.keys(names).forEach((k) => delete globalThis[k]);
        w.close();
    });

    return { b, calls, $, doc: w.document };
}

// the focus on the button, with the ring a browser draws for the keyboard or without it
function ring(el, shown) {
    const matches = el.matches.bind(el);
    el.matches = (q) => (q === ':focus-visible' ? shown : matches(q));
    el.focus();
}

test('the main button runs the action the server names, once however fast it is pressed, and stays in the builder', async (t) => {
    const { b, calls, $, doc } = open(t);
    let land;
    b.$wire.publish = () => (calls.push('publish'), new Promise((done) => (land = done)));
    b.dirty = true;
    $('main').focus();
    const first = b.runMain();
    const second = b.runMain();
    await new Promise((r) => setTimeout(r, 5));
    assert.equal(b.busy, true);
    await b.runMain();
    land();
    await Promise.all([first, second]);
    assert.deepEqual(calls, ['$commit', 'publish'], 'what was typed first, then one publication');
    assert.equal(b.open, true);
    assert.equal(b.sel, 1);
    assert.equal(b.busy, false);
    assert.equal(b.toast, null, 'the editor says it was published');
    assert.equal(doc.activeElement, $('main'));

    b.$refs.live.dataset.pbMain = 'save';
    await b.runMain();
    assert.equal(calls.at(-1), 'save');
    b.$refs.live.dataset.pbMain = '';
    await b.runMain();
    assert.equal(calls.length, 3, 'no action: nothing sent');
});

test('with items to look at it asks once more for ten seconds; a double press is still the first', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, calls } = open(t, { ask: 2 });
    await b.runMain();
    assert.deepEqual(calls, []);
    assert.equal(b.armed, true);
    assert.equal(b.tab, 'outline');
    assert.deepEqual([b.toast.text, b.toast.tone, b.toast.fault], ['Còn 2 mục', 'warn', false]);

    t.mock.timers.tick(ARM_REST - 1);
    await b.runMain();
    assert.deepEqual(calls, [], 'the second half of a double press');

    t.mock.timers.tick(ARM);
    assert.equal(b.armed, false);
    assert.equal(b.said, 'trở lại «Cập nhật»', 'heard');
    await b.runMain();
    assert.deepEqual(calls, [], 'after ten seconds it asks again');

    t.mock.timers.tick(ARM_REST);
    await b.runMain();
    assert.deepEqual(calls, ['publish']);
    assert.equal(b.armed, false);
    assert.equal(b.toast, null, '«Bấm lại…» is gone with the question');
    b.said = '';
    t.mock.timers.tick(ARM);
    assert.equal(b.said, '', 'the time of a press that went through says nothing');
});

test('the ten seconds stand still under the pointer or the focus, and run on with what was left', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, calls } = open(t, { ask: 1 });
    await b.runMain();
    assert.equal(b.paused, false);
    t.mock.timers.tick(4000);
    b.hold('pointer', true);
    assert.equal(b.paused, true);
    t.mock.timers.tick(ARM * 6);
    assert.equal(b.armed, true, 'a pointer left there for a minute');

    // two reasons: it runs on once both have gone
    b.hold('focus', true);
    b.hold('pointer', false);
    t.mock.timers.tick(ARM);
    assert.deepEqual([b.armed, b.paused], [true, true]);
    b.hold('focus', false);
    assert.equal(b.paused, false);
    t.mock.timers.tick(5999);
    assert.equal(b.armed, true);
    t.mock.timers.tick(1);
    assert.equal(b.armed, false, 'six seconds were left, not ten');
    assert.equal(b.said, 'trở lại «Cập nhật»');

    // the same event twice does not give time back
    await b.runMain();
    t.mock.timers.tick(9000);
    b.hold('focus', false);
    b.hold('pointer', false);
    t.mock.timers.tick(1000);
    assert.equal(b.armed, false);
    assert.deepEqual(calls, []);
});

test('pressed with the pointer or the focus already there, the time stands still from the first moment; a press then is the second one', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, calls, $ } = open(t, { ask: 1 });
    b.hold('pointer', true);
    await b.runMain();
    assert.deepEqual([b.armed, b.paused, b.said], [true, true, ''], 'nothing said aloud for it');
    t.mock.timers.tick(ARM_REST - 1);
    await b.runMain();
    assert.deepEqual(calls, [], 'still the second half of a double press');
    t.mock.timers.tick(ARM * 3);
    await b.runMain();
    assert.deepEqual(calls, ['publish']);
    assert.deepEqual([b.armed, b.paused], [false, false]);
    b.hold('pointer', false);
    t.mock.timers.tick(ARM);
    assert.equal(b.said, '', 'leaving a button that asks nothing starts nothing');

    // the focus is read as the question is asked: pressed by the keyboard, its ring is on the button
    ring($('main'), true);
    await b.runMain();
    assert.equal(b.paused, true);
    b.hold('focus', false);
    t.mock.timers.tick(ARM);
    assert.equal(b.armed, false);
});

test('the focus a mouse or a finger leaves on the button holds nothing: the time runs once the pointer has left', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, $, doc } = open(t, { ask: 1 });
    ring($('main'), false);
    b.hold('pointer', true);
    await b.runMain();
    assert.equal(doc.activeElement, $('main'));
    assert.deepEqual([b.armed, b.paused], [true, true]);
    b.hold('pointer', false);
    assert.equal(b.paused, false);
    t.mock.timers.tick(ARM);
    assert.equal(b.armed, false, 'the focus is still there, without its ring');
});

test('closed while the first press is on its way, the builder asks nothing', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, calls } = open(t, { ask: 1 });
    b.flush = async () => {
        b.disarm(true);
        b.open = false;
    };
    await b.runMain();
    assert.deepEqual([b.armed, b.toast ?? null], [false, null]);
    b.open = true;
    b.flush = async () => {};
    await b.runMain();
    assert.equal(b.armed, true, 'opened again, the press is a first one');
    assert.deepEqual(calls, []);
});

test('standing still does not keep a question whose page, findings or builder are gone', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b } = open(t, { ask: 1 });
    Object.assign(b, { track() {}, liveCount: () => 3, readNames() {}, keepRev() {}, load() {}, post() {}, pace: { ask() {}, stop() {} } });
    b.forms = { redrawn() {} };
    b.$wire.layoutVersion = 4;
    const ask = async () => {
        b.hold('pointer', true);
        await b.runMain();
        assert.deepEqual([b.armed, b.paused], [true, true]);
    };
    await ask();
    b.changed();
    assert.equal(b.armed, true, 'an answer that changed nothing');
    b.$wire.layoutVersion = 5;
    b.changed();
    assert.deepEqual([b.armed, b.paused], [false, false], 'the page changed');
    await ask();
    b.$refs.live.dataset.pbPrint = 'z';
    b.changed();
    assert.equal(b.armed, false, 'the check found something else');
    await ask();
    b.typed({ target: b.$root });
    assert.equal(b.armed, false, 'something is being typed');
    b.dirty = false;
    await ask();
    b.disarm(true);
    await b.runMain();
    assert.deepEqual([b.armed, b.paused], [true, false], 'closed and opened again, nothing is on the button');
});

test('where the website does not stop at errors, the message says so', async (t) => {
    const { b } = open(t, { ask: 2 });
    Object.assign(b.$refs.live.dataset, { pbSoft: '1', pbFault: '1' });
    await b.runMain();
    assert.deepEqual([b.toast.tone, b.toast.fault], ['warn', true]);
    assert.equal(b.toast.text, 'Còn 2 mục, chưa bật chặn');
});

test('an error in another language only: the usual words, with the error’s icon', async (t) => {
    const { b } = open(t, { ask: 1 });
    Object.assign(b.$refs.live.dataset, { pbSoft: '0', pbFault: '1' });
    await b.runMain();
    assert.deepEqual([b.toast.text, b.toast.tone, b.toast.fault], ['Còn 1 mục', 'warn', true]);
});

test('«Bỏ chọn» in the drawer of a narrow screen leaves the focus on the drawer’s close button', async (t) => {
    const { b, $, doc } = open(t, { narrow: true });
    b.$refs.rightClose = $('kid');
    b.drawer = 'right';
    b.deselect();
    await wait(30);
    assert.equal(b.sel, null);
    assert.equal(doc.activeElement, $('kid'));
    b.sel = 1;
    b.drawer = null;
    b.deselect();
    await wait(30);
    assert.equal(doc.activeElement, $('row'));
});

test('the second press agrees to what was named only: other items ask again', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, calls } = open(t, { ask: 1 });
    await b.runMain();
    b.dirty = true;
    b.$wire.$commit = async () => {
        calls.push('$commit');
        Object.assign(b.$refs.live.dataset, { pbAsk: '4', pbPrint: 'b', pbParts: '4 mục' });
    };
    t.mock.timers.tick(ARM_REST);
    await b.runMain();
    assert.deepEqual(calls, ['$commit'], 'the page has other items now');
    assert.equal(b.armed, true);
    assert.equal(b.toast.text, 'Còn 4 mục');
    // as many items, but not the same ones
    b.$refs.live.dataset.pbPrint = 'c';
    t.mock.timers.tick(ARM_REST);
    await b.runMain();
    assert.deepEqual(calls, ['$commit']);
    t.mock.timers.tick(ARM_REST);
    await b.runMain();
    assert.deepEqual(calls, ['$commit', 'publish']);
});

test('what was typed did not reach the editor: said, and nothing is published', async (t) => {
    const { b, calls } = open(t);
    b.dirty = true;
    b.$wire.$commit = async () => {
        calls.push('$commit');
        throw { status: 0 };
    };
    await b.runMain();
    assert.deepEqual(calls, ['$commit', '$commit']);
    assert.deepEqual([b.toast.text, b.toast.tone, b.dirty, b.busy], ['mất kết nối', 'error', true, false]);
});

test('text the server refused is said with its own reason, not as a lost connection', async (t) => {
    const { b, calls } = open(t);
    b.dirty = true;
    b.$wire.$commit = async () => {
        throw { status: 403 };
    };
    await b.runMain();
    assert.deepEqual([calls, b.toast.text], [[], 'không có quyền']);
    b.$wire.$commit = async () => {};
    await b.runMain();
    assert.deepEqual(calls, ['publish']);
});

test('words typed on the page that were not kept: said, and the page is not published by that press', async (t) => {
    const typed = (b, last, text) => {
        b.typing = { ask: 1, i: 1, id: null, path: 'heading', was: 'Cũ', last, said: text, next: null, dirty: false, sent: false, late: false, held: null, go: null, timer: null,
            get rest() { return restOf(b.typeProps(1)?.props, this.path); } }; // nothing else of the block changes meanwhile
        b.tell = (type) => type === 'stop' && b.typeSay({ type: 'done', ask: 1, text, back: false });
        b.load = () => {};
    };
    const { b, calls, doc } = open(t, { ask: 1 });
    b.forms = { sync() {}, redrawn() {} };
    b.$root.append(doc.getElementById('pb-right'));
    doc.querySelector('[wire\\:model\\.live]').value = 'Cũ';

    const rest = () => wait(ARM_REST + 20);
    // what a field sends must be an event of the page's own document
    const { Event: own } = globalThis;
    globalThis.Event = doc.defaultView.Event;
    t.after(() => (globalThis.Event = own));

    typed(b, 'Cũ', ''); // a title is not left empty: the old one stays
    await b.runMain();
    assert.deepEqual([calls, b.armed, b.toast.text], [[], false, 'giữ tiêu đề cũ']);
    await b.runMain();
    assert.equal(b.armed, false, 'the second half of a double press is not another press');
    await rest();

    typed(b, 'chữ khác', 'Tiêu đề mới'); // the field holds something else than was typed
    await b.runMain();
    assert.deepEqual([calls, b.armed, b.toast.text], [[], false, 'chữ chưa được giữ']);
    await rest();

    await b.runMain();
    assert.equal(b.armed, true, 'the next press asks as usual');
    b.disarm();

    // a mouse or a finger: the typing ends as the button goes down, the click comes after; another message
    // may have come over the one that said it, or it closed by itself
    for (const [last, text, says, between] of [
        ['Cũ', '', 'giữ tiêu đề cũ', () => {}],
        ['chữ khác', 'Tiêu đề mới', 'chữ chưa được giữ', () => (b.toast = { text: 'Đã chuyển', tone: 'success', seq: ++b.toastSeq })],
        ['chữ khác', 'Tiêu đề mới', 'chữ chưa được giữ', () => b.toastOff(b.toast.seq)],
    ]) {
        typed(b, last, text);
        await b.flush();
        assert.equal(b.toast.text, says);
        between();
        await wait(80);
        await b.runMain();
        assert.deepEqual([calls, b.armed, b.toast.text], [[], false, says]);
        await rest();
    }

    // the same field typed again and kept: nothing left to stop for; another field kept is no answer
    const field = doc.querySelector('[wire\\:model\\.live]');
    for (const [path, stops] of [['items.0.name', true], ['heading', false]]) {
        typed(b, 'chữ khác', 'Tiêu đề mới');
        await b.flush();
        const input = path === 'heading' ? field : doc.querySelector('[wire\\:model="blocks.1.props.items.0.name"]');
        input.value = 'Cũ';
        typed(b, 'Cũ', 'Mới');
        b.typing.path = path;
        await b.flush();
        assert.equal(input.value, 'Mới');
        b.dirty = false;
        await b.runMain();
        // the words of the field that was kept are sent; nothing is published
        assert.deepEqual([calls.includes('publish'), b.armed], [false, ! stops], path);
        b.disarm();
        field.value = 'Cũ';
        await rest();
    }

    // two fields not kept: one of them typed again leaves the other to stop for
    typed(b, 'chữ khác', 'Tiêu đề mới');
    b.typing.path = 'items.0.name';
    await b.flush();
    typed(b, 'chữ khác', 'Tiêu đề mới');
    await b.flush();
    field.value = 'Cũ';
    typed(b, 'Cũ', 'Mới');
    await b.flush();
    assert.equal(b.unkept.size, 1);
    await b.runMain();
    assert.deepEqual([calls.includes('publish'), b.armed, b.unkept.size], [false, false, 0]);
    await rest();

    // «Lưu & thu nhỏ» closes the builder and its message: it stops once too
    field.value = 'Cũ';
    typed(b, 'chữ khác', 'Tiêu đề mới');
    await b.flush();
    await b.saveShrink();
    assert.deepEqual([calls.includes('save'), b.open, b.busy, b.toast.text], [false, true, false, 'chữ chưa được giữ']);
    await b.saveShrink();
    assert.equal(calls.includes('save'), false, 'the second half of a double press');
    await rest();
    b.close = () => calls.push('close');
    await b.saveShrink();
    assert.deepEqual(calls.slice(-2), ['save', 'close']);
});

test('a page not checked yet is checked first; with no answer it is not published', async (t) => {
    const { b, calls } = open(t, { ask: null });
    b.$wire.openBuilder = async () => {
        calls.push('openBuilder');
    };
    await b.runMain();
    assert.deepEqual(calls, ['openBuilder']);
    assert.equal(b.toast.tone, 'error');
    b.$wire.openBuilder = async () => {
        b.$refs.live.dataset.pbAsk = '2';
    };
    await b.runMain();
    assert.deepEqual(calls, ['openBuilder']);
    assert.equal(b.armed, true);
});

test('the ten seconds are over with the press, however long its call takes', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const { b, calls } = open(t, { ask: 1 });
    await b.runMain();
    let land;
    b.dirty = true;
    b.$wire.$commit = () => new Promise((done) => (land = done));
    t.mock.timers.tick(ARM - 100);
    const press = b.runMain();
    await wait(1);
    t.mock.timers.tick(500);
    land();
    await press;
    assert.deepEqual(calls, ['publish']);
    assert.equal(b.said ?? '', '');
});

test('nothing left to look at, or the builder closed: the button is itself again', async (t) => {
    const { b } = open(t, { ask: 1 });
    b.forms = { sync() {}, redrawn() {} };
    b.load = () => {};
    b.pace = { ask() {}, stop() {} };
    await b.runMain();
    assert.equal(b.armed, true);
    b.$refs.live.dataset.pbAsk = '0';
    b.changed();
    assert.equal(b.armed, false);
    b.$refs.live.dataset.pbAsk = '1';
    await b.runMain();
    b.close(false);
    assert.equal(b.armed, false);
});

test('a call that did not come back is said, with the page as it was; a refusal behind the builder is said too', async (t) => {
    const { b, $ } = open(t);
    b.$wire.publish = async () => {
        throw { status: 403 };
    };
    await b.runMain();
    assert.deepEqual([b.toast.text, b.toast.tone], ['không có quyền', 'error']);
    assert.equal(b.open, true);
    assert.equal(b.busy, false);

    // the page's link is behind the builder: its sentence is said here
    b.$wire.publish = async () => {};
    b.$wire.$errors = { any: () => true, messages: () => ({ slug: ['Đường dẫn đã có trang khác dùng.'] }) };
    await b.runMain();
    assert.deepEqual([b.toast.text, b.toast.tone], ['Đường dẫn đã có trang khác dùng.', 'error']);

    // a field of the builder gets the focus instead
    b.toast = null;
    const field = $('h').querySelector('input');
    field.setAttribute('aria-invalid', 'true');
    await b.runMain();
    assert.equal(b.toast, null);
    assert.equal(globalThis.document.activeElement, field);
});

test('a part under a block chooses the block, marks its field and shows a list with all its items', async (t) => {
    const { b, $, doc } = open(t);
    b.sel = 0;
    b.inspTab = 'look';
    b.item = { i: 1, list: 'items', n: 0 };
    b.part(1, 'heading');
    assert.deepEqual([b.sel, b.sub, b.inspTab, b.item], [1, { i: 1, prop: 'heading' }, 'content', null]);
    await wait(60);
    assert.ok($('h').classList.contains('pb-hit'));

    const panel = $('pb-right');
    assert.equal(await markPart(panel, 1, 'items'), panel.querySelector('fieldset'));
    assert.equal(await markPart(panel, 1, 'html'), $('pv'));
    assert.equal(await markPart(panel, 1, 'gone'), null);

    // pressed again it stays; another block chosen, or the block's own row, lets the part go
    b.part(1, 'heading');
    assert.equal(b.sel, 1);
    b.itemFollow((i) => i + 1);
    assert.deepEqual(b.sub, { i: 2, prop: 'heading' });
    b.itemLeft(0);
    assert.equal(b.sub, null);

    // Delete on a part does not take the whole block
    assert.equal(b.blockAt($('kid')), null);
    assert.equal(b.blockAt($('row')), 1);
    assert.equal(doc.querySelectorAll('.pb-hit').length <= 1, true);
});

test('on a narrow screen a part opens the panel’s drawer, its field marked once the close button has the focus', async (t) => {
    const { b, $ } = open(t, { narrow: true });
    b.$refs.rightClose = $('row');
    b.drawer = 'left';
    b.part(1, 'heading');
    assert.equal(b.drawer, 'right');
    await wait(80);
    assert.equal(globalThis.document.activeElement, $('row'));
    assert.ok($('h').classList.contains('pb-hit'));
});
