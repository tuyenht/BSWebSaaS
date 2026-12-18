// The session dialog (resources/js/admin-session.js) without a browser: which step and buttons it
// offers with and without unsaved text kept on this device, what «Xoá và thoát» does after the
// session ended (clears only the kept records, sends nothing, opens the sign-in), Esc, and the
// one-time notice the sign-in page reads. `node --test tests/js/admin-session.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/entries/e1/edit?lang=vi', pretendToBeVisual: true });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.HTMLElement = dom.window.HTMLElement;
globalThis.Element = dom.window.Element;
globalThis.CustomEvent = dom.window.CustomEvent;
globalThis.localStorage = dom.window.localStorage;
globalThis.sessionStorage = dom.window.sessionStorage;
Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });

const { sessionGuard, takeWiped, WIPED_KEY } = await import('../../resources/js/admin-session.js');

const store = window.localStorage;
const KEPT = 'bs-entry-kept:m1:e1:vi';

// One guard as Alpine would hold it: the dialog's buttons, the hidden sign-out form, and every
// request or navigation it makes written down.
function guard() {
    document.body.innerHTML = `<div id="dlg"><button id="sec">sec</button><button id="first" data-te-first>first</button></div>
        <form id="out" data-bs-signout method="POST" action="/admin/logout"></form>`;
    const log = { fetch: [], submit: 0, went: [] };
    window.fetch = globalThis.fetch = async (url, init) => {
        log.fetch.push({ url, method: init?.method });
        return { ok: true, status: 204 };
    };
    const form = document.getElementById('out');
    form.requestSubmit = () => {
        log.submit += 1;
        form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    };
    const g = sessionGuard({ lifetime: 600, warn: true, ping: '/admin/session/ping', expired: '/admin/session/expired', words: {} });
    Object.assign(g, {
        $refs: { dlg: document.getElementById('dlg'), logoutForm: form },
        $nextTick: (fn) => fn(),
    });
    g.go = (url) => log.went.push(url);
    g.show();

    return { g, log };
}

// The countdown reaches 0:00 (the clock's own tick, which reads the kept records again).
function ended(g) {
    g.lastAt = Date.now() - 601_000;
    g.tick();
    assert.equal(g.ended, true);
}

test('with nothing kept, the ended dialog offers only «Đăng nhập lại», which keeps the session flow', () => {
    store.clear();
    const { g, log } = guard();
    ended(g);
    assert.equal(g.kept, false);
    // The Blade template shows the second button only for `! ended || kept`.
    assert.equal(!g.ended || g.kept, false);
    g.extend();
    assert.deepEqual(log.went, ['/admin/session/expired?to=%2Fadmin%2Fentries%2Fe1%2Fedit%3Flang%3Dvi&signin=1']);
    assert.equal(log.fetch.length, 0);
});

test('with kept text, the ended dialog offers «Xoá chữ và thoát», which asks first and focuses «Quay lại»', () => {
    store.clear();
    store.setItem(KEPT, JSON.stringify({ at: new Date().toISOString(), values: { title: 'x' } }));
    const { g } = guard();
    ended(g);
    assert.equal(g.kept, true);
    assert.equal(!g.ended || g.kept, true);
    g.secondary();
    assert.equal(g.asking, true);
    assert.equal(document.activeElement?.id, 'first');
});

test('the step that asks takes the focus although the clicked step, and its refs, are gone by the next tick', async () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g } = guard();
    g.$nextTick = (fn) => queueMicrotask(fn);
    ended(g);
    document.getElementById('sec').focus();
    g.secondary();
    g.$refs = {}; // Alpine removed the step with the clicked button: refs read from it are empty now
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(document.activeElement?.id, 'first');
});

test('«Xoá và thoát» clears only the kept records, sends no request and opens the sign-in with a one-time flag', () => {
    store.clear();
    window.sessionStorage.clear();
    store.setItem(KEPT, '{}');
    store.setItem('bs-entry-kept:m2:e9:en', '{}');
    store.setItem('bs-admin-activity', '1');
    store.setItem('bs-ui', '{"fontSize":"lg"}');
    const { g, log } = guard();
    ended(g);
    g.secondary();
    g.wipe();
    assert.deepEqual(Object.keys(store).sort(), ['bs-admin-activity', 'bs-ui']);
    assert.equal(log.fetch.length, 0);
    assert.equal(log.submit, 0);
    assert.deepEqual(log.went, ['/admin/session/expired?to=%2Fadmin%2Fentries%2Fe1%2Fedit%3Flang%3Dvi&signin=1']);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), '1');
});

test('«Đăng nhập lại» after the end leaves the kept text for «Khôi phục»', () => {
    store.clear();
    store.setItem(KEPT, '{"at":"x","values":{"blocks":[]}}');
    const { g, log } = guard();
    ended(g);
    g.extend();
    assert.equal(store.getItem(KEPT), '{"at":"x","values":{"blocks":[]}}');
    assert.equal(log.went.length, 1);
    assert.equal(log.fetch.length, 0);
});

test('Esc while asking goes back a step; Esc otherwise opens the sign-in once the session ended', () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard();
    ended(g);
    g.secondary();
    let prevented = 0;
    const esc = { key: 'Escape', preventDefault: () => (prevented += 1) };
    g.onKey(esc);
    assert.equal(g.asking, false);
    assert.equal(document.activeElement?.id, 'first');
    assert.equal(log.went.length, 0);
    assert.equal(store.getItem(KEPT), '{}');
    g.onKey(esc);
    assert.equal(log.went.length, 1);
    assert.equal(prevented, 2);
});

test('before the end, «Đăng xuất» signs out at once with nothing kept and asks first with kept text', () => {
    store.clear();
    let { g, log } = guard();
    g.secondary();
    assert.equal(g.asking, false);
    assert.equal(log.submit, 1);

    store.setItem(KEPT, '{}');
    store.setItem('other', 'x');
    ({ g, log } = guard());
    g.secondary();
    assert.equal(g.asking, true);
    assert.equal(log.submit, 0);
    // «Xoá và đăng xuất»: the sign-out form, whose submit clears the kept records (the user menu's way).
    g.wipe();
    assert.equal(log.submit, 1);
    assert.equal(store.getItem(KEPT), null);
    assert.equal(store.getItem('other'), 'x');
});

test('Esc before the end keeps the session (one small request)', async () => {
    store.clear();
    const { g, log } = guard();
    g.onKey({ key: 'Escape', preventDefault: () => {} });
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(log.fetch, [{ url: '/admin/session/ping', method: 'POST' }]);
    assert.equal(g.open, false);
});

test('the sign-in reads the cleared-text flag once', () => {
    window.sessionStorage.clear();
    assert.equal(takeWiped(), false);
    window.sessionStorage.setItem(WIPED_KEY, '1');
    assert.equal(takeWiped(), true);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), null);
    assert.equal(takeWiped(), false);
});
