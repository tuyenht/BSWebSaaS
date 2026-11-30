// The full-screen page builder (resources/js/admin-builder.js): which frame messages it believes, how
// the page is scaled into the middle column, the search that ignores Vietnamese marks, the pacing of
// preview loads, what an empty written body is, how the right panel's forms follow the builder opening
// and closing; and what the frame's own script (resources/js/sf-builder-bridge.js) tells it. `node --test tests/js/admin-builder.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { blankHtml, CODES, fit, fold, formsKeeper, makeNonce, pacer, rankTemplates, tplPick, trusted, WIDTHS } from '../../resources/js/admin-builder.js';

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

// The frame's script, run against a stand-in page: `marks` are the data-pb-i of its marked elements in
// order; what it posts to the editor is collected, and its window listeners can be fired until the
// test ends (the script reads `window` when it sends).
let runs = 0;
async function bridge(t, marks) {
    const sent = [];
    const on = {};
    const els = marks.map((i, k) => ({ dataset: { pbI: String(i) }, getBoundingClientRect: () => ({ top: k * 100 }) }));
    const parent = { postMessage: (m, to) => sent.push({ m, to }) };
    globalThis.window = {
        parent,
        location: { origin: ORIGIN, hash: '' },
        scrollY: 0,
        scrollTo() {},
        addEventListener: (type, f) => (on[type] ??= []).push(f),
    };
    globalThis.document = {
        readyState: 'complete',
        documentElement: { scrollHeight: 900 },
        querySelector: (q) => (q === 'meta[name="bs-pb"]' ? { content: 'b'.repeat(32) } : null),
        querySelectorAll: () => els,
        addEventListener() {},
    };
    t.after(() => {
        delete globalThis.window;
        delete globalThis.document;
    });
    await import(`../../resources/js/sf-builder-bridge.js?run=${++runs}`);

    return { sent, fire: (type, e) => (on[type] ?? []).forEach((f) => f(e)) };
}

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
    const { sent, fire } = await bridge(t, [0]);
    const keys = () => sent.filter((s) => s.m.type === 'key').length;
    const outside = { closest: () => null };
    const inDialog = { closest: (q) => (q.includes('dialog[open]') ? {} : null) };

    fire('keydown', { key: 'Escape', defaultPrevented: false, target: outside });
    assert.equal(keys(), 1);
    fire('keydown', { key: 'Escape', defaultPrevented: true, target: outside });
    assert.equal(keys(), 1, 'a widget of the page took it');
    fire('keydown', { key: 'Escape', defaultPrevented: false, target: inDialog });
    assert.equal(keys(), 1, 'the focus is in an open dialog of the page (the photo viewer)');
    fire('keydown', { key: 'Enter', defaultPrevented: false, target: outside });
    assert.equal(keys(), 1, 'only Escape');
    fire('keydown', { key: 'Escape', defaultPrevented: false, target: null });
    assert.equal(keys(), 2, 'a key with no element target still steps back');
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
