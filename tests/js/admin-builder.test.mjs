// The full-screen page builder (resources/js/admin-builder.js): which frame messages it believes, how
// the page is scaled into the middle column, the search that ignores Vietnamese marks, the pacing of
// preview loads, what an empty written body is, how the right panel's forms follow the builder opening
// and closing; and what the frame's own script (resources/js/sf-builder-bridge.js) tells it. `node --test tests/js/admin-builder.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { blankHtml, builder, CODES, current, fit, fold, formsKeeper, insPick, makeNonce, pacer, rankTemplates, stamp, tplPick, trusted, WIDTHS } from '../../resources/js/admin-builder.js';

const ORIGIN = 'https://admin.example.test';
const shownWin = { name: 'shown' };
const loadingWin = { name: 'loading' };
const frames = { shown: { win: shownWin, nonce: 'a'.repeat(32) }, loading: { win: loadingWin, nonce: 'b'.repeat(32) } };
const ctx = { origin: ORIGIN, frames, count: 3 };
const msg = (data, { origin = ORIGIN, source = shownWin } = {}) => ({ origin, source, data });

test('believes a shown page only from this origin, from the frame on screen, with its nonce', () => {
    const ok = { type: 'scroll', nonce: 'a'.repeat(32), i: 1, off: 20 };
    assert.deepEqual(trusted(msg(ok), ctx), ok);
    assert.equal(trusted(msg(ok, { origin: 'https://evil.test' }), ctx), null, 'another origin');
    assert.equal(trusted(msg(ok, { origin: 'null' }), ctx), null, 'a sandboxed page');
    assert.equal(trusted(msg(ok, { source: loadingWin }), ctx), null, 'the frame still loading');
    assert.equal(trusted(msg(ok, { source: {} }), ctx), null, 'some other window');
    assert.equal(trusted(msg({ ...ok, nonce: 'b'.repeat(32) }), ctx), null, 'the loading frame’s nonce');
    assert.equal(trusted(msg({ ...ok, nonce: undefined }), ctx), null, 'no nonce');
    assert.equal(trusted(msg({ ...ok, type: 'eval' }), ctx), null, 'a type not listed');
    assert.equal(trusted(msg({ ...ok, type: 'eval', rects: [[0, 0, 1, 1]] }), ctx), null, 'a type not listed, shaped like one that is');
    assert.equal(trusted(msg('scroll'), ctx), null, 'not an object');
    assert.equal(trusted(null, ctx), null);
});

test('takes ready and error only from the frame loading, with that load’s nonce', () => {
    const ready = { type: 'ready', nonce: 'b'.repeat(32), n: 3, height: 2400 };
    assert.deepEqual(trusted(msg(ready, { source: loadingWin }), ctx), ready);
    assert.equal(trusted(msg(ready, { source: shownWin }), ctx), null, 'the frame on screen');
    assert.equal(trusted(msg({ ...ready, nonce: 'a'.repeat(32) }, { source: shownWin }), ctx), null, 'the frame on screen, with its own nonce');
    assert.equal(trusted(msg({ type: 'scroll', nonce: 'b'.repeat(32), i: 0, off: 0 }, { source: loadingWin }), ctx), null, 'a page still loading does not report');
    assert.equal(trusted(msg({ ...ready, nonce: 'a'.repeat(32) }, { source: loadingWin }), ctx), null, 'an older load');
    assert.equal(trusted(msg(ready, { source: loadingWin }), { ...ctx, frames: { shown: frames.shown, loading: null } }), null, 'nothing loading');

    const err = { type: 'error', nonce: 'b'.repeat(32), code: 429, retry: 30 };
    assert.deepEqual(trusted(msg(err, { source: loadingWin }), ctx), err);
});

test('drops numbers out of range or not whole', () => {
    const at = (data, source = shownWin) => trusted(msg({ nonce: source === shownWin ? 'a'.repeat(32) : 'b'.repeat(32), ...data }, { source }), ctx);
    assert.equal(at({ type: 'ready', n: 4, height: 10 }, loadingWin), null, 'more blocks than the page has');
    assert.equal(at({ type: 'ready', n: 1.5, height: 10 }, loadingWin), null);
    assert.equal(at({ type: 'ready', n: 1, height: -1 }, loadingWin), null);
    assert.equal(at({ type: 'ready', n: '1', height: 10 }, loadingWin), null, 'a string');
    assert.equal(at({ type: 'scroll', i: 1, off: Number.NaN }), null);
    assert.equal(at({ type: 'scroll', i: 1, off: 1e12 }), null);
    assert.equal(at({ type: 'select', i: 3 }), null, 'past the last block');
    assert.notEqual(at({ type: 'select', i: 2 }), null);
    assert.equal(at({ type: 'insert', at: 4 }), null);
    assert.equal(at({ type: 'key', key: 'Enter' }), null);
    assert.notEqual(at({ type: 'key', key: 'Escape' }), null);
    assert.equal(at({ type: 'rects', rects: [[0, 0, 10]] }), null);
    assert.equal(at({ type: 'rects', rects: [[0, 0, 10, 10], [0, 0, 1, 1], [0, 0, 1, 1], [0, 0, 1, 1]] }), null, 'more rects than blocks');
    assert.notEqual(at({ type: 'rects', rects: [[0, 0, 10, 10]] }), null);
});

test('knows only the refusal codes the preview gives, and a wait only with 429', () => {
    const at = (data) => trusted(msg({ type: 'error', nonce: 'b'.repeat(32), ...data }, { source: loadingWin }), ctx);
    assert.deepEqual(CODES, [403, 404, 413, 419, 422, 429, 500, 503], 'BuilderFrameError::CODES');
    for (const code of CODES) {
        assert.notEqual(at({ code, retry: code === 429 ? 5 : 0 }), null, String(code));
    }
    assert.equal(at({ code: 418, retry: 0 }), null, 'a code the preview never gives');
    assert.equal(at({ code: 0, retry: 0 }), null);
    assert.equal(at({ code: 429, retry: 0 }), null, 'a 429 says how long');
    assert.equal(at({ code: 429, retry: 301 }), null);
    assert.equal(at({ code: 422, retry: 5 }), null, 'a wait without 429');
});

test('keeps the device width and scales down, never up, to the room there is', () => {
    assert.deepEqual(WIDTHS, { desktop: 1080, tablet: 834, phone: 390 });
    assert.deepEqual(fit(1200, 700, 1080), { s: 1, percent: 100, height: 700 });
    const half = fit(540, 600, 1080);
    assert.equal(half.s, 0.5);
    assert.equal(half.percent, 50);
    assert.equal(half.height, 1200, 'once scaled the frame fills the room’s height');
    assert.equal(fit(695, 500, 834).percent, 83);
    assert.equal(fit(0, 500, 390).s, 1, 'no room measured yet');
    assert.equal(fit(390, 10, 390).height, 240, 'never lower than a usable frame');
});

test('finds blocks without Vietnamese marks and in any case', () => {
    assert.equal(fold('Thư viện ảnh'), 'thu vien anh');
    assert.equal(fold('ĐỘI NGŨ'), 'doi ngu');
    assert.ok(fold('Liên hệ & bản đồ').includes(fold('lien he')));
    assert.equal(fold(null), '');
});

test('makes a new 32-digit hex nonce for each load', () => {
    let k = 0;
    const source = { getRandomValues: (a) => a.fill(k++ * 17 % 256) };
    const one = makeNonce(source);
    assert.match(one, /^[0-9a-f]{32}$/);
    assert.notEqual(makeNonce(source), one);
    assert.match(makeNonce(), /^[0-9a-f]{32}$/);
});

test('waits for the typing to stop and keeps two seconds between loads', () => {
    let now = 0;
    const timers = [];
    const p = pacer({
        now: () => now,
        later: (f, ms) => {
            const t = { f, at: now + ms, live: true };
            timers.push(t);
            return t;
        },
        cancel: (t) => {
            if (t) {
                t.live = false;
            }
        },
        gap: 2000,
    });
    const runs = [];
    const tick = (to) => {
        now = to;
        for (const t of timers) {
            if (t.live && t.at <= now) {
                t.live = false;
                t.f();
            }
        }
    };

    p.ask(600, () => runs.push(now));
    tick(300);
    p.ask(600, () => runs.push(now)); // a later keystroke restarts the wait
    tick(899);
    assert.deepEqual(runs, []);
    tick(900);
    assert.deepEqual(runs, [900]);

    p.ask(0, () => runs.push(now)); // straight after: held to the gap
    tick(1000);
    assert.deepEqual(runs, [900]);
    tick(2900);
    assert.deepEqual(runs, [900, 2900]);

    p.ask(600, () => runs.push(now));
    p.stop();
    tick(10000);
    assert.deepEqual(runs, [900, 2900], 'stopped');
});

test('reads a written body with nothing to see as empty', () => {
    assert.equal(blankHtml(''), true);
    assert.equal(blankHtml('<p>&nbsp;</p><p><br></p>'), true);
    assert.equal(blankHtml('<p>​</p>'), true);
    assert.equal(blankHtml('<p>Chào</p>'), false);
    assert.equal(blankHtml('<p><img src="a.jpg"></p>'), false);
    assert.equal(blankHtml('<hr>'), false);
});

// The frame's script, run in a page (jsdom) whose marked elements carry `marks` as data-pb-i, in order,
// each 100px high below the one before (an empty mark is 0 high: `empty` lists their positions). What it
// posts to the editor is collected; `tell` sends it a message as the editor would (or as anyone else
// would, with its options).
let runs = 0;
const GLOBALS = ['window', 'document', 'HTMLElement', 'Element', 'MutationObserver', 'requestAnimationFrame'];
async function bridge(t, marks, { empty = [] } = {}) {
    const nonce = 'b'.repeat(32);
    const body = marks.map((i, k) => (empty.includes(k) ? `<div data-pb-i="${i}" data-pb-empty="draft"></div>` : `<section data-pb-i="${i}"><a href="/x">x</a></section>`)).join('');
    const dom = new JSDOM(`<!doctype html><html><head><meta name="bs-pb" content="${nonce}"></head><body>${body}<form><button>s</button></form></body></html>`,
        { url: `${ORIGIN}/preview`, pretendToBeVisual: true });
    const w = dom.window;
    const sent = [];
    const parent = { postMessage: (m, to) => sent.push({ m, to }) };
    Object.defineProperty(w, 'parent', { value: parent, configurable: true });
    w.scrollTo = () => {};
    Array.from(w.document.querySelectorAll('[data-pb-i]')).forEach((el, k) => {
        const h = empty.includes(k) ? 0 : 100;
        const top = k * 100;
        el.getBoundingClientRect = () => ({ top, left: 0, right: 1000, bottom: top + h, width: 1000, height: h });
    });
    for (const name of GLOBALS) {
        globalThis[name] = name === 'window' ? w : name === 'document' ? w.document : w[name];
    }
    t.after(() => {
        for (const name of GLOBALS) {
            delete globalThis[name];
        }
        w.close();
    });
    await import(`../../resources/js/sf-builder-bridge.js?run=${++runs}`);
    const tell = (data, { origin = ORIGIN, source = parent, key = nonce } = {}) => {
        const e = new w.MessageEvent('message', { data: { ...data, nonce: key }, origin });
        Object.defineProperty(e, 'source', { value: source });
        w.dispatchEvent(e);
    };

    return { sent, w, doc: w.document, tell, layer: () => w.document.querySelector('.pbx') };
}
const SAY = { pick: 'Chọn khối :name', ins: 'Chèn khối vào đây', pill: 'Chèn khối', end: 'Thêm khối vào cuối trang' };

// The editor as formsKeeper sees it: each call waits until the test answers it; an answered open or
// close redraws data-pb-forms as the server would (when `draws` lets it), before the promise settles.
function fakeEditor({ draws = true } = {}) {
    const st = { drawn: false, calls: [], told: [], waiting: [] };
    st.keeper = formsKeeper({
        drawn: () => st.drawn,
        call: (open) => {
            st.calls.push(open);

            return new Promise((resolve, reject) => {
                st.waiting.push({
                    ok: () => {
                        if (draws) {
                            st.drawn = open;
                        }
                        resolve(open ? '/preview' : undefined);
                    },
                    fail: (status) => reject({ status, body: null, json: null, errors: null }),
                });
            });
        },
        told: (status) => st.told.push(status),
    });
    st.answer = async (how = 'ok', status = null) => {
        const w = st.waiting.shift();
        assert.ok(w, 'a call is waiting');
        if (how === 'ok') {
            w.ok();
        } else {
            w.fail(status);
        }
        await settle();
    };

    return st;
}
const settle = () => new Promise((r) => setImmediate(r));

test('a close still on its way when the builder reopens is put right once it lands', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer();
    assert.equal(ed.drawn, true);

    ed.keeper.sync(false); // «Thu nhỏ»
    await settle();
    ed.keeper.sync(true); // opened again before the close was answered: the forms still read as drawn
    await settle();
    assert.deepEqual(ed.calls, [true, false], 'one call at a time');
    await ed.answer(); // the close lands: nothing drawn while the builder is open
    assert.equal(ed.drawn, false);
    assert.deepEqual(ed.calls, [true, false, true], 'asks for the forms again');
    await ed.answer();
    assert.equal(ed.drawn, true);
    ed.keeper.redrawn();
    await settle();
    assert.deepEqual(ed.calls, [true, false, true], 'nothing more once it matches');
});

test('an open still on its way when the builder closes is undone once it lands', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    ed.keeper.sync(false);
    await settle();
    await ed.answer(); // the open lands after the builder closed
    assert.deepEqual(ed.calls, [true, false]);
    await ed.answer();
    assert.equal(ed.drawn, false, 'not drawn twice until a reload');
    assert.ok(!ed.told.some((s) => s !== null), 'no error said');
});

test('a refused open says why, asks no more by itself, and «Thử lại» asks again', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer('fail', 403);
    assert.deepEqual(ed.told, [403], 'the panel says why instead of staying blank');
    for (let i = 0; i < 3; i++) {
        ed.keeper.redrawn();
        await settle();
    }
    assert.deepEqual(ed.calls, [true], 'no redraw starts a loop');

    ed.keeper.retry();
    await settle();
    assert.deepEqual(ed.calls, [true, true]);
    await ed.answer();
    assert.equal(ed.drawn, true);
    assert.equal(ed.told.at(-1), null, 'the error goes once the forms are there');
});

test('an open that never reached the server says so and goes again at the next redraw', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer('fail', null);
    assert.deepEqual(ed.told, [0], 'no answer: the connection text');
    await settle();
    assert.deepEqual(ed.calls, [true], 'not tried again at once');
    ed.keeper.redrawn(); // the connection is back: an update of the editor landed
    await settle();
    assert.deepEqual(ed.calls, [true, true]);
    await ed.answer();
    assert.equal(ed.drawn, true);
    assert.equal(ed.told.at(-1), null);
});

test('a refused close says nothing, and a closed builder never asks for the forms', async () => {
    const ed = fakeEditor();
    ed.keeper.sync(true);
    await settle();
    await ed.answer();
    ed.keeper.sync(false);
    await settle();
    await ed.answer('fail', 403);
    assert.ok(!ed.told.some((s) => s !== null), 'a closed builder shows no error');
    ed.keeper.redrawn();
    await settle();
    assert.deepEqual(ed.calls, [true, false]);
});

test('a reply that draws nothing is not asked again on every redraw', async () => {
    const ed = fakeEditor({ draws: false });
    ed.keeper.sync(true);
    await settle();
    await ed.answer();
    for (let i = 0; i < 5; i++) {
        ed.keeper.redrawn();
        await settle();
    }
    assert.deepEqual(ed.calls, [true]);
    ed.keeper.sync(false);
    await settle();
    ed.keeper.sync(true); // opening again asks once more
    await settle();
    assert.deepEqual(ed.calls, [true, true]);
});

test('the frame says ready with the editor’s blocks it drew: a shared block’s blocks count as the one reference', async (t) => {
    // block 0, then a shared block (place 1) that brought three blocks, then block 2
    const { sent } = await bridge(t, [0, 1, 1, 1, 2]);
    const ready = sent.find((s) => s.m.type === 'ready');
    assert.equal(ready.m.n, 3);
    assert.equal(ready.to, ORIGIN, 'only to this origin');
    assert.deepEqual(trusted({ origin: ORIGIN, source: loadingWin, data: ready.m }, ctx), ready.m,
        'a page whose shared block holds several blocks is believed (three blocks in the editor)');

    // a page of one shared block of two blocks: one block in the editor
    const one = (await bridge(t, [0, 0])).sent.find((s) => s.m.type === 'ready');
    assert.equal(one.m.n, 1);
    assert.notEqual(trusted({ origin: ORIGIN, source: loadingWin, data: one.m }, { ...ctx, count: 1 }), null);
});

test('the frame passes Escape on only when the page itself did not use it', async (t) => {
    const { sent, w, doc } = await bridge(t, [0]);
    const keys = () => sent.filter((s) => s.m.type === 'key').length;
    const esc = (target, taken = false) => {
        const e = new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        if (taken) {
            e.preventDefault();
        }
        target.dispatchEvent(e);
    };
    esc(doc.body);
    assert.equal(keys(), 1);
    esc(doc.body, true);
    assert.equal(keys(), 1, 'a widget of the page took it');
    const dlg = doc.createElement('dialog');
    dlg.setAttribute('open', '');
    const inside = doc.createElement('button');
    dlg.append(inside);
    doc.body.append(dlg);
    esc(inside);
    assert.equal(keys(), 1, 'the focus is in an open dialog of the page (the photo viewer)');
    doc.body.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    assert.equal(keys(), 1, 'only Escape');
});

test('the frame draws the builder’s buttons in the order of the blocks, with the editor’s words, over an inert page', async (t) => {
    const { doc, tell, layer } = await bridge(t, [0, 1, 1, 2]);
    assert.equal(layer().children.length, 0, 'nothing before the editor sends the names');
    assert.ok(Array.from(doc.body.children).filter((el) => el !== layer()).every((el) => el.inert === true), 'the page itself is inert');

    tell({ type: 'init', names: ['Ảnh bìa', 'Khối dùng chung A', null], say: SAY, boost: 2 });
    const buttons = Array.from(layer().querySelectorAll('button'));
    assert.deepEqual(buttons.map((b) => `${b.className}:${b.dataset.i}`),
        ['pbx-ins:0', 'pbx-pick:0', 'pbx-ins:1', 'pbx-pick:1', 'pbx-ins:2', 'pbx-ins pbx-end:3'],
        '«Chèn khối vào đây» above each block, then its own button, «Thêm khối vào cuối trang» last; written text has no button of its own');
    assert.equal(buttons[1].getAttribute('aria-label'), 'Chọn khối Ảnh bìa');
    assert.equal(buttons[1].getAttribute('aria-pressed'), 'false');
    assert.equal(buttons[1].textContent, 'Ảnh bìa');
    assert.equal(buttons[0].getAttribute('aria-label'), 'Chèn khối vào đây');
    assert.equal(buttons[5].textContent, 'Thêm khối vào cuối trang');
    assert.equal(layer().style.getPropertyValue('--pbx-b'), '2px');
    // the shared block's button covers its two elements together (100px each, from 100px)
    assert.equal(buttons[3].style.top, '100px');
    assert.equal(buttons[3].style.height, '200px');
    assert.equal(buttons[5].style.top, '400px', 'the end goes after the last block');

    tell({ type: 'init', names: ['<img src=x onerror=alert(1)>'], say: SAY });
    assert.equal(layer().querySelector('img'), null, 'a name is text, never markup');

    tell({ type: 'scale', s: 0.5 });
    assert.equal(layer().style.getPropertyValue('--pbx-i'), '2');
});

test('the frame believes only the editor: its window, this origin, the nonce', async (t) => {
    const { tell, layer } = await bridge(t, [0]);
    const init = { type: 'init', names: ['Ảnh bìa'], say: SAY };
    tell(init, { key: 'c'.repeat(32) });
    tell(init, { origin: 'https://evil.test' });
    tell(init, { source: {} });
    assert.equal(layer().children.length, 0);
    tell({ ...init, names: new Array(101).fill('x') });
    assert.equal(layer().children.length, 0, 'more blocks than a page holds');
    tell(init);
    assert.equal(layer().children.length, 3);
});

test('a block’s button chooses it, saying whether the keyboard pressed it; an insert button names its place', async (t) => {
    const { w, sent, tell, layer } = await bridge(t, [0, 1]);
    tell({ type: 'init', names: ['A', 'B'], say: SAY });
    const sentOf = (type) => sent.filter((s) => s.m.type === type).map((s) => s.m);
    const pick1 = layer().querySelector('.pbx-pick[data-i="1"]');
    pick1.dispatchEvent(new w.MouseEvent('click', { bubbles: true, detail: 1 }));
    pick1.click(); // Enter or Space: a click without a pointer
    assert.deepEqual(sentOf('select').map(({ i, kb }) => [i, kb]), [[1, false], [1, true]]);
    layer().querySelector('.pbx-ins[data-i="1"]').click();
    layer().querySelector('.pbx-end').click();
    assert.deepEqual(sentOf('insert').map((m) => m.at), [1, 2]);
    assert.ok(sent.every((s) => s.to === ORIGIN && s.m.nonce === 'b'.repeat(32)));

    tell({ type: 'select', i: 1 });
    assert.equal(layer().querySelector('.pbx-pick[data-i="1"]').getAttribute('aria-pressed'), 'true');
    // where the chosen block is seen goes back (its toolbar sits at its top right), once per change
    assert.deepEqual(sentOf('rects').at(-1).rects, [[0, 100, 1000, 100]]);
    const many = sentOf('rects').length;
    tell({ type: 'select', i: 1 });
    assert.equal(sentOf('rects').length, many + 1, 'the editor asked: it is answered, the same box too');
    w.dispatchEvent(new w.Event('scroll'));
    await new Promise((done) => w.requestAnimationFrame(() => done()));
    assert.equal(sentOf('rects').length, many + 1, 'a scroll that moved nothing says nothing');
    tell({ type: 'select', i: null });
    assert.equal(layer().querySelectorAll('[aria-pressed="true"]').length, 0);
    assert.deepEqual(sentOf('rects').at(-1).rects, [], 'nothing chosen: no box');

    tell({ type: 'focus', i: 1 });
    assert.equal(w.document.activeElement, pick1);
    tell({ type: 'focus', i: 2, ins: true });
    assert.equal(w.document.activeElement, layer().querySelector('.pbx-end'));
});

test('a shared block that shows nothing here still has a button; the page never follows a link or sends a form', async (t) => {
    const { w, doc, tell, layer } = await bridge(t, [0, 1], { empty: [1] });
    tell({ type: 'init', names: ['A', 'Khối đã xóa'], say: SAY });
    const gone = layer().querySelector('.pbx-pick[data-i="1"]');
    assert.equal(gone.hidden, false);
    assert.ok(gone.classList.contains('pbx-pick--empty'));

    const click = new w.MouseEvent('click', { bubbles: true, cancelable: true });
    doc.querySelector('a[href]').dispatchEvent(click);
    assert.equal(click.defaultPrevented, true);
    const send = new w.Event('submit', { bubbles: true, cancelable: true });
    doc.querySelector('form').dispatchEvent(send);
    assert.equal(send.defaultPrevented, true);
});

// «Mẫu trang dựng sẵn» (builder/templates): the dialog's search ranks as PageTemplateLibrary::search does,
// over the real library; a card inserts through the editor and closes, a refusal stays open with its reason.

const LIB = JSON.parse(readFileSync(new URL('../../database/page-templates/templates.json', import.meta.url), 'utf8')).items;
const libRows = () => {
    const groups = [];
    const rows = {};
    LIB.forEach((t) => {
        if (!groups.includes(t.group)) {
            groups.push(t.group);
        }
        rows[t.key] = [fold(t.label), fold(`${t.label} ${t.desc} ${t.group}`), groups.indexOf(t.group)];
    });
    return rows;
};
const keyOf = (label) => LIB.find((t) => t.label === label).key;
const first = (v) => Object.keys(v.order).find((k) => v.order[k] === 0);

test('ranks the template whose name holds the whole search first, without marks', () => {
    const rows = libRows();
    assert.equal(first(rankTemplates(rows, 'nha hang')), keyOf('Nhà hàng / quán cà phê'));
    assert.equal(first(rankTemplates(rows, 'Nhà hàng')), keyOf('Nhà hàng / quán cà phê'));
    assert.equal(first(rankTemplates(rows, 'nha khoa')), keyOf('Nha khoa'));
    const nhaHang = rankTemplates(rows, 'nha hang');
    assert.equal(nhaHang.gorder[rows[keyOf('Nhà hàng / quán cà phê')][2]], 0, 'its group comes first');
    assert.equal(rankTemplates(rows, '').n, LIB.length, 'an empty search lists every template');
    assert.equal(rankTemplates(rows, 'khong co nganh nay xyz').n, 0);
});

test('ranks by the whole search in the name, then words starting a word, then words inside, then the order', () => {
    const rows = {
        e: ['nhahang', 'nhahang', 2], // both words inside, «hang» starts no word: 2 × 10
        a: ['bao hanh nha', 'bao hanh nha', 0], // «hang» nowhere: not a match
        b: ['hang nha', 'hang nha', 0], // every word starts a word: 50 + 2 × 10
        c: ['nha hang', 'nha hang', 1], // the whole search: 100 + 50 + 2 × 10
        d: ['khac', 'khac nha hang', 2], // only in the description: 0
        f: ['nhahang moi', 'nhahang moi', 2], // the same as e, later in the library: after it
    };
    const v = rankTemplates(rows, 'nha hang');
    assert.deepEqual(Object.keys(v.order).sort((x, y) => v.order[x] - v.order[y]), ['c', 'b', 'e', 'f', 'd']);
    assert.deepEqual(Object.keys(v.gorder).sort((x, y) => v.gorder[x] - v.gorder[y]), ['1', '0', '2']);
});

test('closes the dialog when the editor inserted the template, keeps it open with the reason when not', async () => {
    const cfg = { rows: libRows(), say: { none: 'none :q', hits: ':n', going: 'going', failed: 'failed' } };
    const part = tplPick(cfg);
    part.$watch = () => {};
    part.$wire = { applyPageTemplate: async () => ({ at: 3 }) };
    part.open();
    await part.apply(keyOf('Nha khoa'));
    assert.equal(part.tp, false);

    part.$wire = { applyPageTemplate: async () => ({ error: 'Ảnh trong Thùng rác' }) };
    part.open();
    await part.apply(keyOf('Nha khoa'));
    assert.equal(part.tp, true);
    assert.equal(part.error, 'Ảnh trong Thùng rác');
    assert.equal(part.live(), 'Ảnh trong Thùng rác');

    part.$wire = { applyPageTemplate: async () => { throw new Error('offline'); } };
    await part.apply(keyOf('Nha khoa'));
    assert.equal(part.error, 'failed');
    assert.equal(part.busy, null);
});

// «Chọn khối để chèn» (builder/insert): everything goes in at the place it was opened for; the builder
// hears where it went; a refusal keeps the dialog open with the reason.
test('the insert dialog puts a block at its place and tells the builder; a refusal stays open with the reason', async (t) => {
    const heard = [];
    globalThis.window = new EventTarget();
    for (const type of ['bs-ins-done', 'bs-ref-pick']) {
        window.addEventListener(type, (e) => heard.push([type, e.detail.at]));
    }
    t.after(() => delete globalThis.window);
    const calls = [];
    const part = insPick({ say: { full: 'full', failed: 'failed', going: 'going' } });
    part.$nextTick = (f) => f();
    part.$wire = {
        addBlock: async (type, at) => (calls.push(['addBlock', type, at]), at),
        insertBlockPreset: async (key, at) => (calls.push(['preset', key, at]), { at }),
    };

    part.open({ at: 2 });
    assert.equal(part.ip, true);
    await part.empty('hero');
    assert.equal(part.ip, false);
    part.open({ at: 0 });
    await part.preset('preset:hero-sales');
    assert.deepEqual(calls, [['addBlock', 'hero', 2], ['preset', 'preset:hero-sales', 0]]);
    assert.deepEqual(heard, [['bs-ins-done', 2], ['bs-ins-done', 0]]);

    part.open({ at: 'x' });
    assert.equal(part.at, null, 'a place that is not a whole number: the end');
    part.open({ at: 1 });
    part.shared();
    assert.equal(part.ip, false);
    assert.deepEqual(heard.at(-1), ['bs-ref-pick', 1], 'the shared block picker gets the same place');

    part.$wire = { addBlock: async () => null, insertBlockPreset: async () => ({ error: 'Ảnh trong Thùng rác' }) };
    part.open({ at: 1 });
    await part.empty('hero');
    assert.equal(part.ip, true);
    assert.equal(part.error, 'full', 'the editor refuses an empty block only for a full page');
    await part.preset('preset:hero-sales');
    assert.equal(part.error, 'Ảnh trong Thùng rác');
    part.$wire = { addBlock: async () => { throw new Error('offline'); } };
    await part.empty('hero');
    assert.equal(part.error, 'failed');
    assert.equal(part.busy, null);
    assert.equal(heard.length, 3, 'nothing heard for a refusal');
});

test('each «Chèn khối vào đây» is read with the block it goes before; a name is kept as typed', async (t) => {
    const { tell, layer } = await bridge(t, [0, 1, 2]);
    tell({ type: 'init', names: ['Ảnh bìa', 'Giá $& $1', null], say: { ...SAY, insAt: 'Chèn khối vào đây, trước khối :name' } });
    const label = (sel) => layer().querySelector(sel).getAttribute('aria-label');
    assert.equal(label('.pbx-ins[data-i="0"]'), 'Chèn khối vào đây, trước khối Ảnh bìa');
    assert.equal(label('.pbx-ins[data-i="1"]'), 'Chèn khối vào đây, trước khối Giá $& $1');
    assert.equal(label('.pbx-pick[data-i="1"]'), 'Chọn khối Giá $& $1');
    assert.equal(label('.pbx-ins[data-i="2"]'), 'Chèn khối vào đây', 'written text has no name to read');
    assert.equal(label('.pbx-end'), null);
});

test('a click on the page counts only from a page drawn from the blocks as they are now', () => {
    const frames = { a: { rev: 1, print: 'vi\nT\n[A,B]' }, b: { rev: 0, print: null } };
    assert.equal(current(frames.a, 1), true);
    assert.equal(current(frames.b, 1), false);
    assert.equal(current(null, 0), false);

    // a move is sent (rev 2) and lands (rev 3): the old page waits for the new one
    assert.equal(current(frames.a, 3), false);
    frames.b = { rev: 3, print: 'vi\nT\n[B,A]' };
    // the new page fails to load: an update that keeps the blocks [B,A] does not make the old page current
    stamp(frames, ['a', null], 'vi\nT\n[B,A]', 5);
    assert.equal(current(frames.a, 5), false, 'the old page still shows [A,B]');

    // an update that changed nothing: the page on screen and the one on its way are current again
    stamp(frames, ['a', 'b'], 'vi\nT\n[B,A]', 6);
    assert.equal(current(frames.b, 6), true);
    assert.equal(current(frames.a, 6), false);
    stamp(frames, ['a', 'b'], 'vi\nT\n[A,B]', 7);
    assert.equal(current(frames.a, 7), true);
    // a frame never drawn is never current
    const blank = { rev: 0, print: null };
    stamp({ blank }, ['blank'], null, 8);
    assert.equal(current(blank, 8), false);
});

test('the insert pill says «Chèn khối», its tip where; the box sent is the chosen block in view, none out of it', async (t) => {
    const { w, sent, tell, layer } = await bridge(t, [0, 1, 2]);
    tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    const ins = layer().querySelector('.pbx-ins[data-i="1"]');
    assert.equal(ins.textContent, 'Chèn khối');
    assert.equal(ins.title, 'Chèn khối vào đây');
    assert.equal(layer().querySelector('.pbx-end').textContent, 'Thêm khối vào cuối trang');

    const boxes = () => sent.filter((s) => s.m.type === 'rects').map((s) => s.m.rects);
    tell({ type: 'select', i: 1 });
    // scrolled 150px down: the top half of block 1 (100–200) is above the page's view
    Object.defineProperty(w, 'scrollY', { value: 150, configurable: true });
    w.dispatchEvent(new w.Event('scroll'));
    await new Promise((done) => w.requestAnimationFrame(() => done()));
    assert.deepEqual(boxes().at(-1), [[0, 0, 1000, 50]]);
    // scrolled past it: no box, the toolbar goes with the block
    Object.defineProperty(w, 'scrollY', { value: 400, configurable: true });
    w.dispatchEvent(new w.Event('scroll'));
    await new Promise((done) => w.requestAnimationFrame(() => done()));
    assert.deepEqual(boxes().at(-1), []);
});

// The builder itself (its Alpine part, without Alpine): what a click on the page does while the editor's
// updates come and go. `changed` stands in for the landed update as the real one ends (count + keepRev),
// the rest is the builder's own code.
test('the builder acts on a click on the page only while that page shows the blocks as they are', (t) => {
    globalThis.window = { location: { origin: ORIGIN } };
    globalThis.requestAnimationFrame = (f) => f();
    t.after(() => {
        delete globalThis.window;
        delete globalThis.requestAnimationFrame;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: [{ type: 'cta' }, { type: 'hero' }] };
    const did = [];
    b.choose = (i) => did.push(['select', i]);
    b.insertAt = (at) => did.push(['insert', at]);
    let landed = 0;
    b.changed = function () {
        landed++;
        this.rev++;
        this.keepRev();
    };
    const win = {};
    const nonce = 'n'.repeat(32);
    b.count = 2;
    b.shown = 'a';
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const click = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce } });
    const update = (id = 'ed') => {
        const cb = {};
        b.committing({ component: { id }, succeed: (f) => (cb.succeed = f), respond: (f) => (cb.respond = f) });

        return cb;
    };

    click({ type: 'select', i: 1 });
    assert.deepEqual(did, [['select', 1]], 'the page is current');

    // an update on its way: the page waits
    let u = update();
    click({ type: 'select', i: 0 });
    click({ type: 'insert', at: 2 });
    assert.equal(did.length, 1, 'nothing taken while an update is on its way');
    // another component's update is none of the page's business
    const rev = b.rev;
    assert.deepEqual(update('other'), {});
    assert.equal(b.rev, rev);

    // lost to the network: no success, only the end; the blocks are as they were, the page is current again
    u.respond();
    click({ type: 'insert', at: 2 });
    assert.deepEqual(did.at(-1), ['insert', 2]);

    // an update that moves the blocks lands: the page on screen shows the old order, nothing is taken
    u = update();
    b.$wire.blocks = [{ type: 'hero' }, { type: 'cta' }];
    u.succeed();
    u.respond();
    assert.equal(landed, 1);
    click({ type: 'select', i: 0 });
    assert.equal(did.length, 2);

    // the new page is in: drawn from the blocks as they are, at the current count
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    click({ type: 'select', i: 0 });
    assert.deepEqual(did.at(-1), ['select', 0]);

    // an update that changed nothing lands: the page stays current
    u = update();
    u.succeed();
    u.respond();
    click({ type: 'select', i: 1 });
    assert.deepEqual(did.at(-1), ['select', 1]);
});

test('a new page says no box until it is told the chosen block; a box is cut to the page\'s view', async (t) => {
    const { w, sent, tell } = await bridge(t, [0, 1, 2]);
    tell({ type: 'init', names: ['A', 'B', 'C'], say: SAY });
    const boxes = () => sent.filter((s) => s.m.type === 'rects').map((s) => s.m.rects);
    assert.deepEqual(boxes(), [], 'nothing chosen yet: the editor keeps its toolbar where it is');
    // the chosen block out of view on the new page: the answer is said, empty (no toolbar left behind)
    Object.defineProperty(w, 'scrollY', { value: 5000, configurable: true });
    tell({ type: 'select', i: 2 });
    assert.deepEqual(boxes(), [[]]);
    Object.defineProperty(w, 'scrollY', { value: 0, configurable: true });
    Object.defineProperty(w, 'scrollX', { value: 300, configurable: true });
    tell({ type: 'select', i: 2 });
    // block 2 is 1000 wide from x 0; the page is scrolled 300 sideways: only what is in view
    assert.deepEqual(boxes().at(-1), [[0, 200, Math.min(700, w.innerWidth), 100]]);
});

test('the block toolbar: at the block, held inside the frame, kept while it has the focus', (t) => {
    globalThis.window = { location: { origin: ORIGIN } };
    t.after(() => delete globalThis.window);
    const b = builder({ preview: '/p', say: {}, lib: {} });
    const rect = (left, top, right, bottom) => ({ getBoundingClientRect: () => ({ left, top, right, bottom }) });
    // the frame 390 wide at x 400, y 200, 700 tall; the band over it spans 400..790 at y 180
    b.shown = 'a';
    b.$refs = { frame_a: rect(400, 200, 790, 900), barw: rect(400, 180, 790, 180), bar: { offsetHeight: 50, offsetWidth: 170 } };
    b.scale = 1;
    b.box = [0, 100, 390, 230];
    assert.deepEqual(b.barAt(), { top: '126px', right: '6px' }, '6px inside the block\'s top right');
    b.box = [0, 690, 390, 10];
    assert.deepEqual(b.barAt(), { top: '664px', right: '6px' }, 'held at the frame\'s bottom, never under it');
    b.box = [0, 100, 120, 200];
    assert.deepEqual(b.barAt(), { top: '126px', right: '214px' }, 'a narrow block at the left: held at the frame\'s left');
    b.scale = 0.5;
    assert.deepEqual(b.barAt(), {}, 'drawn smaller: over the frame\'s top right (its own place)');

    b.scale = 1;
    b.view = 'frame';
    b.names = ['A', 'B'];
    b.sel = 1;
    b.box = [0, 100, 390, 230];
    assert.equal(b.barShown(), true);
    const at = b.barAt();
    b.box = null;
    assert.equal(b.barShown(), false, 'its block out of view: gone');
    b.barFocus = true;
    assert.equal(b.barShown(), true, 'unless the focus is on it');
    assert.deepEqual(b.barAt(), at, 'then it stays where it was');
    b.sel = null;
    assert.equal(b.barShown(), false);
});

test('a block chosen from the keyboard: the focus goes to its toolbar once the toolbar shows', (t) => {
    globalThis.window = { location: { origin: ORIGIN } };
    t.after(() => delete globalThis.window);
    const b = builder({ preview: '/p', say: {}, lib: {} });
    let shown = false;
    let focused = 0;
    const first = { getClientRects: () => (shown ? [{}] : []), focus: () => focused++ };
    b.$refs = { bar: { querySelector: () => first } };
    b.$nextTick = (f) => f();
    const win = {};
    const nonce = 'n'.repeat(32);
    b.count = 2;
    b.shown = 'a';
    b.$wire = { locale: 'vi', title: 'T', blocks: [{ type: 'cta' }, { type: 'hero' }] };
    b.frames.a = { win, nonce, rev: b.rev, print: b.printNow() };
    const say = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce } });

    // at full size the toolbar waits for where the block is: no focus yet
    b.choose(1, true);
    assert.equal(focused, 0);
    shown = true;
    say({ type: 'rects', rects: [[0, 100, 390, 200]] });
    assert.equal(focused, 1, 'shown: the focus goes to its first button');
    say({ type: 'rects', rects: [[0, 120, 390, 200]] });
    assert.equal(focused, 1, 'once');

    // the block out of view: the wait ends, nothing jumps later
    shown = false;
    b.choose(0, true);
    say({ type: 'rects', rects: [] });
    shown = true;
    say({ type: 'rects', rects: [[0, 0, 390, 100]] });
    assert.equal(focused, 1);

    // with the mouse: the focus stays where it is
    b.choose(1, false);
    say({ type: 'rects', rects: [[0, 100, 390, 200]] });
    assert.equal(focused, 1);
});

// The builder with what its methods touch outside themselves faked: the window (a phone-or-tablet width
// when `narrow`), the document's focus, the editor's calls ($wire), the page in frame `a` (what is
// posted to it is collected in `told`) and a frame `b` loading the next page.
function liveBuilder(t, { narrow = false, count = 3 } = {}) {
    const body = { tagName: 'BODY', getClientRects: () => [], closest: () => null, focus() {} };
    const doc = { activeElement: body, body, documentElement: { classList: { add() {}, remove() {} } }, querySelector: () => null };
    globalThis.window = {
        location: { origin: ORIGIN, href: `${ORIGIN}/admin/content/x/edit` },
        matchMedia: (q) => ({ matches: narrow && q === '(max-width: 1023px)' }),
        getComputedStyle: () => ({ getPropertyValue: () => '0px', fontSize: '16px', visibility: 'visible' }),
    };
    globalThis.document = doc;
    t.after(() => {
        delete globalThis.window;
        delete globalThis.document;
    });
    const b = builder({ preview: '/p', say: {}, lib: {} });
    const told = [];
    const shownWin = { postMessage: (m) => told.push(m) };
    const loadingWin = { postMessage: (m) => told.push(m) };
    const el = (name, extra = {}) => ({ name, focus() { doc.activeElement = this; }, getClientRects: () => [{}], closest: () => null, disabled: false, ...extra });
    b.$refs = { live: { dataset: { pbCount: String(count) } }, frame_a: el('frame_a'), frame_b: el('frame_b'), h1fo: el('h1fo'), leftClose: el('leftClose'), rightClose: el('rightClose'), tabLib: el('tabLib') };
    b.$root = { querySelector: () => null };
    b.$nextTick = (f) => f();
    b.forms = { sync() {}, redrawn() {}, retry() {} };
    b.fitFrame = () => {};
    b.load = () => {};
    b.pace = { ask() {}, stop() {} };
    b.count = count;
    b.view = 'frame';
    b.shown = 'a';
    b.frames.a = { win: shownWin, nonce: 'a'.repeat(32), rev: 0, print: null };
    // the next page drawn, with `n` blocks: it says ready from frame b and takes the place of frame a
    const ready = (n = b.count) => {
        b.loading = 'b';
        b.frames.b = { win: loadingWin, nonce: 'b'.repeat(32), rev: b.rev, print: null };
        b.message({ origin: ORIGIN, source: loadingWin, data: { type: 'ready', nonce: 'b'.repeat(32), n, height: 900 } });
        // the new page is now frame a again, as the test sees it
        b.frames.a = { ...b.frames.b, win: shownWin };
        b.shown = 'a';
    };

    return { b, doc, el, told, ready, selects: () => told.filter((m) => m.type === 'select'), focuses: () => told.filter((m) => m.type === 'focus') };
}

test('a block action pressed again while the first is on its way does nothing: one block goes, not the next one too', async (t) => {
    const { b } = liveBuilder(t);
    const calls = [];
    const answers = [];
    b.$wire = { removeBlock: (i) => (calls.push(i), new Promise((r) => answers.push(r))) };
    const pressed = [b.remove(1), b.remove(1)]; // a double click: the second press while the first is out
    assert.deepEqual(calls, [1]);
    answers.forEach((r) => r());
    await Promise.all(pressed);
    assert.equal(b.busy, false);
    // a removal pressed while a copy is on its way does nothing either
    let copied;
    b.$wire.duplicateBlock = () => new Promise((r) => { copied = r; });
    const copy = b.dup(0);
    const late = b.remove(2);
    assert.deepEqual(calls, [1], 'nothing removed while the copy is out');
    copied(null);
    answers.forEach((r) => r());
    await Promise.all([copy, late]);
});

test('removing a shared block sends the block it means, so a repeat after the first went through takes nothing', async (t) => {
    const { b } = liveBuilder(t);
    const sent = [];
    b.$wire = { removeBlock: async (...a) => { sent.push(a); } };
    await b.remove(1, false, '01ABC');
    await b.remove(2);
    assert.deepEqual(sent, [[1, '01ABC'], [2]]);
});

test('a block refused by «Thêm Khối» (the page is full) or lost on the way chooses no block', async (t) => {
    const { b } = liveBuilder(t, { count: 100 });
    b.$wire = { addBlock: async () => null };
    b.sel = null;
    await b.add('hero');
    assert.equal(b.sel, null, 'not the last block, as if it had just gone in');
    b.sel = 3;
    await b.add('hero');
    assert.equal(b.sel, 3, 'the chosen block stays chosen');
    b.$wire = { addBlock: async () => { throw new Error('offline'); } };
    await b.add('hero');
    assert.equal(b.sel, 3);
    assert.equal(b.busy, false);

    // added: the block where it went is chosen, and shown on the next page that holds it
    b.$refs.live.dataset.pbCount = '5';
    b.$wire = { addBlock: async () => 4 };
    await b.add('hero');
    assert.equal(b.sel, 4);
    assert.equal(b.count, 5);
    assert.equal(b.showNext, true);
});

test('the chosen block is shown once, by the first page that holds it, after «Sửa nội dung» or a block added', async (t) => {
    const { b, ready, selects } = liveBuilder(t, { count: 5 });
    await b.start(null, false, { sel: 4 });
    assert.equal(b.sel, 4);
    ready(3); // an older page, without block 4 yet
    assert.deepEqual(selects().at(-1), { i: 4, show: false, type: 'select', nonce: 'b'.repeat(32) });
    ready(5);
    assert.equal(selects().at(-1).show, true, 'scrolled to');
    ready(5);
    assert.equal(selects().at(-1).show, false, 'once: the member’s own scroll is kept after');

    b.close(false);
    assert.equal(b.showNext, false);
});

test('at 1023px and below «Sửa nội dung» opens the panel with the block’s form, «Thêm khối» the one with the blocks', async (t) => {
    const narrow = liveBuilder(t, { narrow: true });
    await narrow.b.start(null, false, { sel: 1 });
    assert.equal(narrow.b.drawer, 'right');
    assert.equal(narrow.doc.activeElement.name, 'rightClose', 'its close button takes the focus');
    narrow.b.close(false);
    await narrow.b.start(null, false, { tab: 'lib' });
    assert.equal(narrow.b.drawer, 'left');
    assert.equal(narrow.doc.activeElement.name, 'leftClose');
    narrow.b.close(false);
    await narrow.b.start(null, false);
    assert.equal(narrow.b.drawer, null, 'opened by itself: no panel');
});

test('on a wide screen the panels are there already: no drawer opens', async (t) => {
    const wide = liveBuilder(t);
    await wide.b.start(null, false, { sel: 1 });
    assert.equal(wide.b.drawer, null);
    assert.equal(wide.doc.activeElement.name, 'h1fo');
});

test('the focus a block going in left for the next page is not taken back once the member is elsewhere', (t) => {
    const { b, doc, el, ready, focuses } = liveBuilder(t);
    b.open = true;
    const placed = () => {
        b.refocus = { i: 1, ins: false };
    };

    // nothing touched since: the page drawn next has the focus on the block
    placed();
    doc.activeElement = doc.body;
    ready();
    assert.deepEqual(focuses().map((m) => m.i), [1]);

    // typing in the panel: dropped, the keys stay in the field
    placed();
    b.typed();
    ready();
    assert.equal(focuses().length, 1);

    // the focus went into a panel (a click on a field)
    placed();
    const field = el('field', { closest: (s) => (s === '#pb-left, #pb-right' ? {} : null) });
    b.focusIn({ target: field });
    ready();
    assert.equal(focuses().length, 1);

    // the focus is in a field when the page arrives, without a key yet
    placed();
    doc.activeElement = field;
    ready();
    assert.equal(focuses().length, 1);
    assert.equal(doc.activeElement, field, 'the field keeps it');

    // a failed load, or the builder closed: dropped, no later page takes it
    placed();
    b.failed(429, 5);
    doc.activeElement = doc.body;
    ready();
    assert.equal(focuses().length, 1);
    placed();
    b.close(false);
    b.open = true;
    ready();
    assert.equal(focuses().length, 1);
});

test('«Nhân bản» gives the focus back to the button pressed, which was disabled while the copy was made', async (t) => {
    const { b, doc, el } = liveBuilder(t);
    const barDup = el('barDup');
    const railDup = el('railDup');
    b.$refs.bar = { querySelector: (s) => (s === '[data-pb-bar-dup]' ? barDup : null), contains: () => false };
    b.$root = { querySelector: (s) => (s === '[data-pb-dup="1"]' ? railDup : null) };
    b.$refs.live.dataset.pbCount = '4';
    b.$wire = { duplicateBlock: async (i) => { doc.activeElement = doc.body; return i + 1; } };
    doc.activeElement = barDup;
    await b.dup(1, true);
    assert.equal(doc.activeElement, barDup);
    assert.equal(b.sel, 2);

    doc.activeElement = railDup;
    await b.dup(1);
    assert.equal(doc.activeElement, railDup);

    // refused (the page is full): the focus comes back all the same
    b.$wire = { duplicateBlock: async () => { doc.activeElement = doc.body; return null; } };
    doc.activeElement = railDup;
    await b.dup(1);
    assert.equal(doc.activeElement, railDup);

    // the member went on meanwhile: left there
    const other = el('other');
    b.$wire = { duplicateBlock: async () => { doc.activeElement = other; return 2; } };
    doc.activeElement = railDup;
    await b.dup(1);
    assert.equal(doc.activeElement, other);
});
