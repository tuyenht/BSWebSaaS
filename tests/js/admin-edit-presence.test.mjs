// The open editor's sign of life (resources/js/admin-edit-presence.js) under a fake clock: when a beat
// goes out and, above all, when none does (a hidden tab, ten minutes without an action), since every
// beat renews the sign-in; what starts it again; the goodbye and its form token; failures that stay
// silent. `node --test tests/js/admin-edit-presence.test.mjs`.
import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><head><meta name="csrf-token" content="tok-1"></head><body><input id="f"></body></html>', { url: 'https://a.test/admin/content/e1/edit' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.FormData = dom.window.FormData;
Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });

let visible = 'visible';
Object.defineProperty(document, 'visibilityState', { get: () => visible, configurable: true });

const { editPresence, BEAT_MS, IDLE_MS } = await import('../../resources/js/admin-edit-presence.js');

const MINUTE = 60_000;
const ANH = { name: 'Lê Hoa', since: '2026-12-24T10:42:00+07:00' };
let sent;      // every beat: { url, init }
let goodbyes;  // every goodbye: { url, body }
let told;      // what onOthers was told
let reply;     // the server's answer to a beat
let open;      // the editors a test opened
let touched;   // answers handed to the session dialog

beforeEach(() => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 1_800_000_000_000 });
    visible = 'visible';
    [sent, goodbyes, told, open, touched] = [[], [], [], [], []];
    reply = async () => ({ ok: true, status: 200, json: async () => ({ others: [ANH] }) });
    globalThis.fetch = (url, init) => {
        sent.push({ url, init });
        return reply(sent.length);
    };
    navigator.sendBeacon = (url, body) => goodbyes.push({ url, body: Object.fromEntries(body) });
    window.bsSessionTouch = (answer) => touched.push(answer.status);
});
afterEach(() => {
    open.forEach((editor) => editor.stop());
    mock.timers.reset();
});

function openEditor() {
    const editor = editPresence({ beatUrl: '/admin/edit-presence', leaveUrl: '/admin/edit-presence/leave', kind: 'entry', ulid: '01E1', onOthers: (others) => told.push(others) });
    open.push(editor);
    return editor;
}
const act = (name) => document.getElementById('f').dispatchEvent(new window.Event(name, { bubbles: true }));
const show = (state) => {
    visible = state;
    document.dispatchEvent(new window.Event('visibilitychange'));
};
const page = (name, persisted = false) => window.dispatchEvent(Object.assign(new window.Event(name), { persisted }));
// the clock moves second by second, so a timer set by a timer runs on time too
const pass = (ms) => {
    for (let left = ms; left > 0; left -= 1000) {
        mock.timers.tick(Math.min(1000, left));
    }
};
const settle = () => new Promise((resolve) => setImmediate(resolve));

test('beats on open and every 30 seconds, naming the item and carrying the form token', async () => {
    openEditor();
    assert.equal(sent.length, 1);
    assert.equal(sent[0].url, '/admin/edit-presence');
    assert.equal(sent[0].init.method, 'POST');
    assert.deepEqual(Object.fromEntries(sent[0].init.body), { _token: 'tok-1', kind: 'entry', ulid: '01E1' });

    pass(BEAT_MS - 1000);
    assert.equal(sent.length, 1);
    pass(1000);
    assert.equal(sent.length, 2);
    pass(4 * BEAT_MS);
    assert.equal(sent.length, 6);

    await settle();
    assert.deepEqual(told, [[ANH]], 'only the newest beat is answered to the editor');
    assert.equal(touched.length, 6, 'every answer renewed the sign-in, so the session dialog hears of it');
});

test('hands on the mark of what is stored, and none for an answer without one or a refused beat', async () => {
    const marks = [];
    const answers = [{ others: [ANH], mark: 'm1' }, { others: [] }];
    reply = async (n) => (n <= 2
        ? { ok: true, status: 200, json: async () => answers[n - 1] }
        : { ok: false, status: 404 });
    open.push(editPresence({ beatUrl: '/b', leaveUrl: '/l', kind: 'entry', ulid: '01E1', onOthers: (others, mark) => marks.push([others.length, mark]) }));
    await settle();
    pass(BEAT_MS);
    await settle();
    pass(BEAT_MS);
    await settle();
    assert.deepEqual(marks, [[1, 'm1'], [0, null], [0, null]]);
});

test('falls silent ten minutes after the last action, so a forgotten tab lets the sign-in end', () => {
    openEditor();
    pass(IDLE_MS);
    const last = sent.length;
    assert.equal(last, IDLE_MS / BEAT_MS);

    pass(120 * MINUTE); // the whole idle life of a sign-in
    assert.equal(sent.length, last);
});

test('every kind of action keeps it beating past ten minutes and starts it again at once after them', () => {
    for (const name of ['keydown', 'beforeinput', 'pointerdown', 'wheel', 'touchmove']) {
        const editor = openEditor();
        pass(9 * MINUTE);
        act(name);
        const before = sent.length;
        pass(9 * MINUTE);
        assert.equal(sent.length - before, 18, name);

        pass(20 * MINUTE);
        const silent = sent.length;
        act(name);
        assert.equal(sent.length, silent + 1, `${name} after the silence`);
        pass(BEAT_MS);
        assert.equal(sent.length, silent + 2);
        editor.stop();
    }
});

test('what a script does on the page is not an action: a scroll or a filled field leaves it silent', () => {
    openEditor();
    pass(9 * MINUTE);
    act('scroll');
    act('input');
    pass(MINUTE);
    const last = sent.length;
    act('scroll');
    act('input');
    pass(10 * MINUTE);
    assert.equal(sent.length, last);
});

test('sends nothing while the tab is hidden, whatever happens in it, and goes on when it is looked at again', () => {
    openEditor();
    pass(10_000);
    show('hidden');
    pass(5 * MINUTE);
    act('keydown');
    assert.equal(sent.length, 1);

    show('visible');
    assert.equal(sent.length, 2, 'the last beat is old: at once');
    pass(10_000);
    show('hidden');
    show('visible');
    assert.equal(sent.length, 2, 'the last beat is 10 seconds old: when it is 30');
    pass(20_000);
    assert.equal(sent.length, 3);
});

test('only looking at a tab left alone for more than ten minutes does not start it: an action does', () => {
    openEditor();
    show('hidden');
    pass(11 * MINUTE);
    show('visible');
    pass(5 * MINUTE);
    assert.equal(sent.length, 1);
    act('pointerdown');
    assert.equal(sent.length, 2);
});

test('an editor opened in a tab behind the others waits until the tab is looked at', () => {
    visible = 'hidden';
    openEditor();
    pass(MINUTE);
    assert.equal(sent.length, 0);
    page('pagehide');
    assert.equal(goodbyes.length, 0, 'nobody was told it is here');
    show('visible');
    assert.equal(sent.length, 1);
});

test('many actions in a row never send more than one beat every 30 seconds', () => {
    openEditor();
    for (let i = 0; i < 60; i += 1) {
        act('keydown');
        show('hidden');
        show('visible');
        pass(1000);
    }
    assert.equal(sent.length, 3);
});

test('leaving the page says goodbye once, with the form token in the body, and drops the beat under way', () => {
    openEditor();
    page('pagehide');
    page('pagehide');
    assert.deepEqual(goodbyes, [{ url: '/admin/edit-presence/leave', body: { _token: 'tok-1', kind: 'entry', ulid: '01E1' } }]);
    assert.equal(sent[0].init.signal.aborted, true);
    pass(2 * MINUTE);
    assert.equal(sent.length, 1);
});

// what the browser says, in its order, when it keeps the page whole and when it brings it back
const leavePage = () => {
    page('pagehide', true);
    show('hidden');
};
const comeBack = () => {
    show('visible');
    page('pageshow', true);
};

test('a page brought back by the Back button is an editor opened again: one beat at once, the next in 30 seconds', () => {
    openEditor();
    page('pageshow', false);
    assert.equal(sent.length, 1, 'the first showing of a page is not a return');
    pass(5000);
    leavePage();
    assert.equal(goodbyes.length, 1);
    pass(5000);
    assert.equal(sent.length, 1);

    comeBack();
    assert.equal(sent.length, 2, 'the last beat is 10 seconds old, but the goodbye has taken the person away');
    pass(BEAT_MS - 1000);
    assert.equal(sent.length, 2);
    pass(1000);
    assert.equal(sent.length, 3);
    leavePage();
    assert.equal(goodbyes.length, 2);
});

test('a page brought back after more than ten minutes is opened again too', () => {
    openEditor();
    leavePage();
    pass(11 * MINUTE);
    comeBack();
    assert.equal(sent.length, 2);
    pass(BEAT_MS);
    assert.equal(sent.length, 3);
});

test('stop() says goodbye and listens to nothing any more', () => {
    const editor = openEditor();
    editor.stop();
    assert.equal(goodbyes.length, 1);
    act('keydown');
    show('visible');
    page('pageshow', true);
    page('pagehide');
    pass(5 * MINUTE);
    assert.equal(sent.length, 1);
    assert.equal(goodbyes.length, 1);
});

test('a beat that fails says nothing, tells the editor nothing, and the next one goes out as usual', async () => {
    const answers = [
        async () => { throw new TypeError('no network'); },
        async () => ({ ok: false, status: 429, json: async () => ({ message: 'x' }) }),
        async () => ({ ok: false, status: 503, json: async () => ({ message: 'x' }) }),
        async () => ({ ok: true, status: 200, json: async () => { throw new SyntaxError('not JSON'); } }),
        async () => ({ ok: true, status: 200, json: async () => ({}) }),
        async () => ({ ok: true, status: 200, json: async () => ({ others: [ANH] }) }),
    ];
    reply = (n) => answers[n - 1]();
    openEditor();
    for (let i = 1; i < answers.length; i += 1) {
        await settle();
        assert.deepEqual(told, []);
        pass(BEAT_MS);
        assert.equal(sent.length, i + 1);
    }
    await settle();
    assert.deepEqual(told, [[ANH]]);
});

test('a beat refused because the website is not open says so to the page’s box, as nobody’s own action', async () => {
    const box = [];
    const hear = (event) => box.push(event.detail);
    window.addEventListener('bs-site-closed', hear);
    const header = (value) => ({ get: (name) => (name === 'X-Bs-Site-Closed' ? value : null) });
    reply = async (n) => ({ ok: false, status: n === 3 ? 404 : 403, headers: header(n === 1 ? null : 'closed') });
    openEditor();
    await settle();
    assert.deepEqual(box, []); // refused for another reason
    document.getElementById('f').focus();
    pass(BEAT_MS);
    await settle();
    assert.deepEqual(box, [{ reader: 'closed', person: false, from: document.getElementById('f') }]);
    assert.deepEqual(told, [[], []]);
    pass(BEAT_MS);
    await settle();
    assert.equal(box.length, 1);
    window.removeEventListener('bs-site-closed', hear);
});

for (const status of [0, 401, 403, 404, 419]) {
    test(`a beat refused with ${status} takes the names away, and the next one goes out as usual`, async () => {
        reply = async (n) => (n === 2 ? { ok: false, status, json: async () => ({}) } : { ok: true, status: 200, json: async () => ({ others: [ANH] }) });
        openEditor();
        await settle();
        pass(BEAT_MS);
        await settle();
        assert.deepEqual(told, [[ANH], []]);
        pass(BEAT_MS);
        await settle();
        assert.deepEqual(told, [[ANH], [], [ANH]]);
    });
}

test('an answer that comes after the next beat, or after the editor closed, is not told', async () => {
    const late = [];
    reply = () => new Promise((resolve) => late.push((others) => resolve({ ok: true, status: 200, json: async () => ({ others }) })));
    const editor = openEditor();
    pass(BEAT_MS);
    late[1]([]);
    await settle();
    late[0]([ANH]);
    await settle();
    assert.deepEqual(told, [[]]);

    pass(BEAT_MS);
    editor.stop();
    late[2]([ANH]);
    await settle();
    assert.deepEqual(told, [[]]);
});
