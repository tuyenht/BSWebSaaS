// The session dialog (resources/js/admin-session.js) without a browser: which step and buttons it
// offers with and without unsaved text kept on this device, what «Xoá và thoát» does after the
// session ended (clears only the kept records, sends nothing, opens the sign-in without a page to come
// back to), Esc, the end giving way to newer activity from another tab or another script's request,
// where the focus goes when kept text goes meanwhile, and the one-time notice the sign-in page reads. `node --test tests/js/admin-session.test.mjs`.
import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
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

// Every guard a test made: its clock stops after the test (the end giving way starts it again).
const made = [];
afterEach(() => {
    made.splice(0).forEach((g) => {
        window.clearInterval(g._timer);
        g.destroy?.();
    });
});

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
    made.push(g);

    return { g, log };
}

// The countdown reaches 0:00 (the clock's own tick, which reads the kept records again).
function ended(g) {
    g.lastAt = Date.now() - 601_000;
    store.setItem('bs-admin-activity', String(g.lastAt)); // this tab's last activity, as every tab sees it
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

test('«Xoá và thoát» clears only the kept records, sends no request and opens the sign-in with a one-time flag and no page to come back to', () => {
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
    // no `to=`: whoever signs in next on this device starts at the first page, not on this member's
    assert.deepEqual(log.went, ['/admin/session/expired?signin=1']);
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

// The guard as a page starts it (init: its listeners and its clock), for the tests that need them.
function started({ ping = '/admin/session/ping' } = {}) {
    const base = guard();
    const g = sessionGuard({ lifetime: 600, warn: true, ping, expired: '/admin/session/expired', words: {} });
    Object.assign(g, { $refs: base.g.$refs, $nextTick: (fn) => fn(), go: base.g.go });
    g.init();
    g.show();
    made.push(g);

    return { g, log: base.log };
}

function otherTab(at = Date.now()) {
    store.setItem('bs-admin-activity', String(at));
    window.dispatchEvent(new window.StorageEvent('storage', { key: 'bs-admin-activity' }));
}

test('after the end, the member signing in again in another tab closes this tab\'s dialog and starts the countdown over', () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g } = started();
    try {
        ended(g);
        g.secondary();
        assert.equal(g.asking, true);
        otherTab();
        assert.equal(g.open, false);
        assert.equal(g.ended, false);
        assert.equal(g.asking, false);
        // the clock runs again: the warning comes back only two minutes before the new end
        g.tick();
        assert.equal(g.open, false);
        g.lastAt = Date.now() - 500_000;
        g.tick();
        assert.equal(g.open, true);
        assert.equal(g.ended, false);
    } finally {
        g.destroy();
    }
});

test('a tab that missed the other tab\'s news (frozen, late storage event) checks again before the exit: nothing cleared, nowhere to go', () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard();
    ended(g);
    g.secondary();
    store.setItem('bs-admin-activity', String(Date.now())); // written by another tab, no event here
    g.wipe();
    assert.equal(g.open, false);
    assert.equal(g.ended, false);
    assert.equal(store.getItem(KEPT), '{}');
    assert.deepEqual(log.went, []);
    assert.equal(log.fetch.length, 0);
    assert.equal(log.submit, 0);
    // the same check before «Xoá chữ và thoát» asks
    for (const act of ['secondary']) {
        const t = guard();
        ended(t.g);
        store.setItem('bs-admin-activity', String(Date.now()));
        t.g[act]();
        assert.equal(t.g.open, false, act);
        assert.equal(t.g.asking, false, act);
        assert.deepEqual(t.log.went, [], act);
    }
});

test('activity newer than this tab saw but itself older than a session lasts does not undo the end', () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard();
    g.lastAt = Date.now() - 1_200_000;
    g.tick();
    assert.equal(g.ended, true);
    store.setItem('bs-admin-activity', String(Date.now() - 700_000));
    g.secondary();
    assert.equal(g.ended, true);
    assert.equal(g.asking, true);
    g.wipe();
    assert.deepEqual(log.went, ['/admin/session/expired?signin=1']);
});

test('another script\'s request under this session counts as activity (not 401, 419, a redirect, nor on a page without a member)', () => {
    store.clear();
    const { g } = started();
    try {
        const touch = (status, redirected = false) => window.bsSessionTouch({ status, redirected });
        store.setItem('bs-admin-activity', '5');
        touch(401);
        touch(419);
        touch(undefined);
        touch(0); // an XHR that never reached the server
        touch(200, true); // an admin address sent to the sign-in: the session is gone
        window.bsSessionTouch(undefined);
        assert.equal(store.getItem('bs-admin-activity'), '5');
        touch(422);
        assert.ok(Number(store.getItem('bs-admin-activity')) > 5);
        // after the end, such a request (the server answered: the session is in use) closes the dialog
        ended(g);
        touch(200);
        assert.equal(g.open, false);
        assert.equal(g.ended, false);
    } finally {
        g.destroy();
    }
    // the sign-in page: its requests keep no sign-in alive
    const t = started({ ping: null });
    try {
        store.setItem('bs-admin-activity', '5');
        window.bsSessionTouch({ status: 200 });
        assert.equal(store.getItem('bs-admin-activity'), '5');
    } finally {
        t.g.destroy();
    }
});

test('a Livewire answer counts only on a page of the signed-in admin, and not when it is 401 or 419', () => {
    let hook = null;
    window.Livewire = { interceptRequest: (fn) => (hook = fn) };
    document.dispatchEvent(new window.Event('livewire:init'));
    const answer = (status) => hook({ onResponse: (cb) => cb({ response: { status } }), onError: () => {} });
    store.clear();
    const { g } = started();
    try {
        store.setItem('bs-admin-activity', '5');
        answer(419);
        answer(401);
        assert.equal(store.getItem('bs-admin-activity'), '5');
        answer(200);
        assert.ok(Number(store.getItem('bs-admin-activity')) > 5);
    } finally {
        g.destroy();
    }
    const t = started({ ping: null });
    try {
        store.setItem('bs-admin-activity', '5');
        answer(200);
        assert.equal(store.getItem('bs-admin-activity'), '5');
    } finally {
        t.g.destroy();
        delete window.Livewire;
    }
});

test('kept text that goes while the dialog is open: the focus moves to the main button, never to the page', () => {
    // at 0:00, while asking: the step that asked goes with the text
    store.clear();
    store.setItem(KEPT, '{}');
    let { g } = guard();
    g.secondary();
    document.getElementById('sec').focus();
    store.removeItem(KEPT); // another tab signed out or cleared it
    ended(g);
    assert.equal(g.asking, false);
    assert.equal(document.activeElement?.id, 'first');

    // after the end, on «Xoá chữ và thoát» itself: the button goes with the text
    store.setItem(KEPT, '{}');
    ({ g } = guard());
    ended(g);
    document.getElementById('sec').focus();
    store.removeItem(KEPT);
    g.secondary();
    assert.equal(g.kept, false);
    assert.equal(g.asking, false);
    assert.equal(document.activeElement?.id, 'first');

    // at 0:00 with nothing kept, «Đăng xuất» (the button that had the focus) is not shown after the end
    store.clear();
    ({ g } = guard());
    document.getElementById('sec').focus();
    ended(g);
    assert.equal(document.activeElement?.id, 'first');
});

test('an activity time ahead of this clock is not trusted, so the countdown still ends', () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g } = guard();
    g.lastAt = Date.now() - 1_200_000;
    store.setItem('bs-admin-activity', String(Date.now() + 86_400_000)); // a day ahead
    window.dispatchEvent(new window.StorageEvent('storage', { key: 'bs-admin-activity' }));
    g.tick();
    assert.equal(g.ended, true);
    g.secondary();
    assert.equal(g.asking, true);
});
