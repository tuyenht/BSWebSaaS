// The session dialog (resources/js/admin-session.js) without a browser: which step and buttons it
// offers with and without unsaved text kept on this device, what «Xoá và thoát» does after the
// session ended (asks the server first: signs out only a session still signed in, clears only the
// kept records, opens the sign-in without a page to come back to; clears nothing and stays when the
// server cannot say, or says nothing within EXIT_WAIT_MS, or still says signed in after the sign-out),
// a "Tiếp tục làm việc" answered 419 or by a redirect, the end said at 0:00, Esc, the end giving way to newer activity from another tab or another script's request,
// where the focus goes when kept text goes meanwhile, the one-time notice the sign-in page reads, and
// the form token a page that stays takes over from its redrawn component. `node --test tests/js/admin-session.test.mjs`.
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

const { netOff, netReached, SURE_MS } = await import('../../resources/js/admin-online.js');
const { sessionGuard, takeFormToken, takeWiped, WIPED_KEY, EXIT_WAIT_MS } = await import('../../resources/js/admin-session.js');

const store = window.localStorage;
const KEPT = 'bs-entry-kept:m1:e1:vi';

// Every guard a test made: its clock stops after the test (the end giving way starts it again).
const made = [];
// The line itself: an answer, or no network.
let line = () => answer();
afterEach(() => {
    line = () => answer();
    netReached();
    made.splice(0).forEach((g) => {
        window.clearInterval(g._timer);
        g.destroy?.();
    });
});

const STATE = '/admin/session/state';
const LOGOUT = '/admin/logout';

// What the server answers: an object, or a function returning one (or throwing: no network).
function answer({ status = 200, body = null, type = 'basic', redirected = false } = {}) {
    return { ok: status >= 200 && status < 300, status, type, redirected, json: async () => body };
}
const SIGNED_OUT = () => answer({ body: { signedIn: false, token: null } });
const SIGNED_IN = () => answer({ body: { signedIn: true, token: 'fresh-token' } });
const SIGNED_OFF_REDIRECT = () => answer({ status: 0, type: 'opaqueredirect' }); // the sign-out's redirect, not followed
// The session as the server keeps it: signed in until the sign-out request reaches it.
const LIVE_UNTIL_SIGNED_OUT = (log) => (log.fetch.some((f) => f.url === LOGOUT) ? SIGNED_OUT() : SIGNED_IN());
// A request that hangs: no answer until its signal gives up.
const STALLED = (log, init) => new Promise((resolve, reject) => {
    init.signal.addEventListener('abort', () => reject(init.signal.reason));
});

// Alpine's $watch: runs `fn` with each new value of the component's `key`.
function watch(key, fn) {
    let value = this[key];
    Object.defineProperty(this, key, { get: () => value, set: (v) => { if (v !== value) { value = v; fn(v); } }, configurable: true, enumerable: true });
}

// One guard as Alpine would hold it: the dialog's buttons, the hidden sign-out form, and every
// request or navigation it makes written down. `answers` sets what the server says per address.
function guard({ answers = {}, words = {} } = {}) {
    document.body.innerHTML = `<div id="dlg"><button id="sec">sec</button><button id="first" data-te-first>first</button></div>
        <form id="out" data-bs-signout method="POST" action="/admin/logout"></form>`;
    const log = { fetch: [], tokens: [], inits: [], submit: 0, went: [], replaced: [] };
    const server = { [STATE]: SIGNED_OUT, [LOGOUT]: SIGNED_OFF_REDIRECT, ...answers };
    window.fetch = globalThis.fetch = async (url, init) => {
        if (init?.method === 'HEAD') { // whether the line is there (admin-online.js), no request of the dialog's own
            return line();
        }
        log.fetch.push({ url, method: init?.method });
        log.tokens.push(init?.headers?.['X-CSRF-TOKEN'] ?? null);
        log.inits.push(init);
        const reply = server[url];
        return reply ? reply(log, init) : { ok: true, status: 204 };
    };
    const form = document.getElementById('out');
    form.requestSubmit = () => {
        log.submit += 1;
        form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    };
    const g = sessionGuard({ lifetime: 600, warn: true, ping: '/admin/session/ping', expired: '/admin/session/expired', state: STATE, logout: LOGOUT, words });
    Object.assign(g, {
        $refs: { dlg: document.getElementById('dlg'), logoutForm: form },
        $nextTick: (fn) => fn(),
        $watch: watch,
    });
    g.go = (url, replace = false) => {
        log.went.push(url);
        log.replaced.push(replace);
    };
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

test('«Xoá và thoát» over a session the server says is over: one question, no sign-out request, only the kept records go, the sign-in opens with a one-time flag and no page to come back to', async () => {
    store.clear();
    window.sessionStorage.clear();
    store.setItem(KEPT, '{}');
    store.setItem('bs-entry-kept:m2:e9:en', '{}');
    store.setItem('bs-ui', '{"fontSize":"lg"}');
    const { g, log } = guard();
    ended(g);
    const activity = store.getItem('bs-admin-activity');
    g.secondary();
    await g.wipe();
    assert.deepEqual(Object.keys(store).sort(), ['bs-admin-activity', 'bs-ui']);
    assert.deepEqual(log.fetch, [{ url: STATE, method: undefined }]);
    assert.equal(log.submit, 0);
    // no `to=`: whoever signs in next on this device starts at the first page, not on this member's;
    // the page left is dropped from this tab's history (Back does not return to it)
    assert.deepEqual(log.went, ['/admin/session/expired?signin=1']);
    assert.deepEqual(log.replaced, [true]);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), '1');
    // asking is a read, not activity: no tab's countdown starts over for it
    assert.equal(store.getItem('bs-admin-activity'), activity);
});

test('«Xoá và thoát» over a session still signed in (renewed by a request this tab never saw): the normal sign-out with the token the answer carries, then the same exit', async () => {
    store.clear();
    window.sessionStorage.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard({ answers: { [STATE]: LIVE_UNTIL_SIGNED_OUT } });
    ended(g);
    g.secondary();
    await g.wipe();
    // and asks once more: only the server saying "signed out" ends the exit
    assert.deepEqual(log.fetch, [{ url: STATE, method: undefined }, { url: LOGOUT, method: 'POST' }, { url: STATE, method: undefined }]);
    assert.equal(log.tokens[1], 'fresh-token');
    assert.equal(store.getItem(KEPT), null);
    assert.deepEqual(log.went, ['/admin/session/expired?signin=1']);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), '1');
});

test('«Xoá và thoát» when the server cannot say (no network, a fault, a strange answer): nothing cleared, no sign-out, nowhere to go; the dialog stays on its step', async () => {
    const failures = {
        network: () => {
            throw new TypeError('Failed to fetch');
        },
        fault: () => answer({ status: 500 }),
        unavailable: () => answer({ status: 503 }),
        redirected: () => answer({ status: 0, type: 'opaqueredirect' }),
        notState: () => answer({ body: { message: 'x' } }),
        noToken: () => answer({ body: { signedIn: true, token: '' } }),
        notJson: () => ({ ok: true, status: 200, json: async () => JSON.parse('<!doctype html>') }),
    };
    for (const [name, reply] of Object.entries(failures)) {
        store.clear();
        window.sessionStorage.clear();
        store.setItem(KEPT, '{}');
        const { g, log } = guard({ answers: { [STATE]: reply } });
        ended(g);
        g.secondary();
        await g.wipe();
        assert.deepEqual(log.fetch, [{ url: STATE, method: undefined }], name);
        assert.equal(store.getItem(KEPT), '{}', name);
        assert.deepEqual(log.went, [], name);
        assert.equal(window.sessionStorage.getItem(WIPED_KEY), null, name);
        assert.equal(g.open && g.ended && g.asking, true, name);
        assert.equal(g.net, 'none', `${name}: the line is there, so no strip says it is lost`);
    }
});

test('«Xoá và thoát» whose sign-out does not go through stays, and trying again asks the server once more', async () => {
    for (const refused of [() => answer({ status: 419 }), () => answer({ status: 500 }), () => {
        throw new TypeError('Failed to fetch');
    }]) {
        store.clear();
        window.sessionStorage.clear();
        store.setItem(KEPT, '{}');
        let state = SIGNED_IN;
        const { g, log } = guard({ answers: { [STATE]: () => state(), [LOGOUT]: refused } });
        ended(g);
        g.secondary();
        await g.wipe();
        assert.equal(store.getItem(KEPT), '{}');
        assert.deepEqual(log.went, []);
        assert.equal(g.net, 'none');
        assert.equal(g.asking, true);
        // the session ended meanwhile: the second try leaves with no sign-out request
        state = SIGNED_OUT;
        await g.wipe();
        assert.deepEqual(log.fetch.map((f) => f.url), [STATE, LOGOUT, STATE]);
        assert.equal(store.getItem(KEPT), null);
        assert.deepEqual(log.went, ['/admin/session/expired?signin=1']);
    }
});

test('a second click on «Xoá và thoát» while the first is asking sends nothing more', async () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard({ answers: { [STATE]: LIVE_UNTIL_SIGNED_OUT } });
    ended(g);
    g.secondary();
    await Promise.all([g.wipe(), g.wipe()]);
    assert.deepEqual(log.fetch.map((f) => f.url), [STATE, LOGOUT, STATE]);
    assert.equal(log.went.length, 1);
});

// AbortSignal.timeout as the exit uses it, made to give up at once: which waits were asked for.
function quickTimeouts() {
    const real = AbortSignal.timeout;
    const asked = [];
    AbortSignal.timeout = (ms) => {
        asked.push(ms);
        const c = new AbortController();
        setTimeout(() => c.abort(new DOMException('The operation timed out.', 'TimeoutError')), 5);
        return c.signal;
    };
    return { asked, restore: () => (AbortSignal.timeout = real) };
}

// Everything the dialog says to a screen reader, in order (an empty text is said by no one).
function heard(g) {
    const said = [];
    const announce = g.announce.bind(g);
    g.announce = (text) => {
        if (text) {
            said.push(text);
        }
        announce(text);
    };
    return said;
}

const FAILED = 'Could not reach the server, nothing cleared, try again';

test('«Xoá và thoát» whose question hangs gives up after EXIT_WAIT_MS: nothing cleared, no sign-out, the red line shown, the red button busy only while it waits and a repeat click ignored', async () => {
    const timers = quickTimeouts();
    try {
        store.clear();
        window.sessionStorage.clear();
        store.setItem(KEPT, '{}');
        const { g, log } = guard({ answers: { [STATE]: STALLED }, words: { exitFailed: FAILED } });
        const said = heard(g);
        ended(g);
        g.secondary();
        const waiting = g.wipe();
        assert.equal(g.exiting, true); // the Blade binds aria-busy="true" on the red button to it
        await g.wipe(); // a second click while it waits
        assert.equal(log.fetch.length, 1);
        await waiting;
        assert.equal(EXIT_WAIT_MS, 8000);
        assert.deepEqual(timers.asked, [8000, 8000]); // the last one asks for the line
        assert.ok(log.inits[0].signal instanceof AbortSignal);
        assert.deepEqual(log.fetch.map((f) => f.url), [STATE]);
        assert.equal(store.getItem(KEPT), '{}');
        assert.deepEqual(log.went, []);
        assert.equal(window.sessionStorage.getItem(WIPED_KEY), null);
        assert.equal(g.open && g.ended && g.asking, true);
        assert.equal(g.exiting, false);
        // the red line above the two buttons says it (role="alert"); the live region says nothing more
        assert.equal(g.exitFailed, true);
        assert.deepEqual(said, []);
    } finally {
        timers.restore();
    }
});

test('«Xoá và thoát» whose sign-out hangs gives up after EXIT_WAIT_MS: nothing cleared, the red line shown', async () => {
    const timers = quickTimeouts();
    try {
        store.clear();
        window.sessionStorage.clear();
        store.setItem(KEPT, '{}');
        const { g, log } = guard({ answers: { [STATE]: SIGNED_IN, [LOGOUT]: STALLED }, words: { exitFailed: FAILED } });
        const said = heard(g);
        ended(g);
        g.secondary();
        await g.wipe();
        assert.deepEqual(timers.asked, [8000, 8000, 8000]); // the last one asks for the line
        assert.ok(log.inits[1].signal instanceof AbortSignal);
        assert.deepEqual(log.fetch.map((f) => f.url), [STATE, LOGOUT]);
        assert.equal(store.getItem(KEPT), '{}');
        assert.deepEqual(log.went, []);
        assert.equal(g.asking && g.exiting === false, true);
        assert.equal(g.exitFailed, true);
        assert.deepEqual(said, []);
    } finally {
        timers.restore();
    }
});

test('every failed try of «Xoá và thoát» shows the red line again: it goes while the next try waits', async () => {
    store.clear();
    store.setItem(KEPT, '{}');
    let seen = null;
    const { g, log } = guard({ answers: { [STATE]: () => ((seen = g.exitFailed), answer({ status: 500 })) } });
    ended(g);
    g.secondary();
    await g.wipe();
    assert.equal(seen, false);
    assert.equal(g.exitFailed, true);
    await g.wipe();
    // hidden while the second try asked, so the line that comes back is a new alert
    assert.equal(seen, false);
    assert.equal(g.exitFailed, true);
    assert.deepEqual(log.fetch.map((f) => f.url), [STATE, STATE]);
    assert.equal(store.getItem(KEPT), '{}');
});

test('no shortcut of the page behind answers a key pressed in the session dialog; Tab still moves inside it', () => {
    const { g } = guard();
    ended(g);
    const stopped = [];
    for (const key of ['Enter', '/', 'a', 'Delete', 'Tab']) {
        g.onKey({ key, ctrlKey: key === 'Enter', preventDefault: () => assert.fail('the browser keeps its own keys'), stopPropagation: () => stopped.push(key) });
    }
    assert.deepEqual(stopped, ['Enter', '/', 'a', 'Delete']);
    assert.equal(g.open, true);
});

test('«Quay lại», Esc and asking again drop the red line; a successful try never shows it', async () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g } = guard({ answers: { [STATE]: () => answer({ status: 500 }) } });
    ended(g);
    g.secondary();
    await g.wipe();
    assert.equal(g.exitFailed, true);
    g.back();
    assert.equal(g.exitFailed, false);
    g.secondary();
    await g.wipe();
    assert.equal(g.exitFailed, true);
    g.onKey({ key: 'Escape', preventDefault() {} });
    assert.equal(g.asking, false);
    assert.equal(g.exitFailed, false);
    g.secondary();
    await g.wipe();
    g.secondary(); // the second button again (the step re-asked) starts clean
    assert.equal(g.exitFailed, false);

    const ok = guard();
    ended(ok.g);
    ok.g.secondary();
    await ok.g.wipe();
    assert.equal(ok.g.exitFailed, false);
});

test('a sign-out answered by a redirect while the server still says signed in is a failed exit', async () => {
    store.clear();
    window.sessionStorage.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard({ answers: { [STATE]: SIGNED_IN, [LOGOUT]: SIGNED_OFF_REDIRECT }, words: { exitFailed: FAILED } });
    const said = heard(g);
    ended(g);
    g.secondary();
    await g.wipe();
    assert.deepEqual(log.fetch.map((f) => f.url), [STATE, LOGOUT, STATE]);
    assert.equal(store.getItem(KEPT), '{}');
    assert.deepEqual(log.went, []);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), null);
    assert.equal(g.open && g.ended && g.asking, true);
    assert.equal(g.net, 'none');
    assert.equal(g.exitFailed, true);
    assert.deepEqual(said, []);
});

test('activity from another tab while «Xoá và thoát» waits stops it where the dialog closed', async () => {
    // during the question: nothing sent after it, nothing cleared, nothing said
    store.clear();
    store.setItem(KEPT, '{}');
    let g;
    const during = (reply) => () => {
        g.seen(Date.now());
        return reply();
    };
    let t = guard({ answers: { [STATE]: during(SIGNED_IN) }, words: { exitFailed: FAILED } });
    g = t.g;
    let said = heard(g);
    ended(g);
    g.secondary();
    await g.wipe();
    assert.equal(g.open, false);
    assert.deepEqual(t.log.fetch.map((f) => f.url), [STATE]);
    assert.equal(store.getItem(KEPT), '{}');
    assert.deepEqual(t.log.went, []);
    assert.deepEqual(said, []);
    assert.equal(g.exiting, false);

    // during the sign-out: no second question, nothing cleared, nowhere to go
    t = guard({ answers: { [STATE]: SIGNED_IN, [LOGOUT]: during(SIGNED_OFF_REDIRECT) }, words: { exitFailed: FAILED } });
    g = t.g;
    said = heard(g);
    ended(g);
    g.secondary();
    await g.wipe();
    assert.equal(g.open, false);
    assert.deepEqual(t.log.fetch.map((f) => f.url), [STATE, LOGOUT]);
    assert.equal(store.getItem(KEPT), '{}');
    assert.deepEqual(t.log.went, []);
    assert.deepEqual(said, []);
});

test('«Quay lại» while «Xoá và thoát» waits for the server\'s answer: no sign-out, nothing cleared, nowhere to go', async () => {
    store.clear();
    sessionStorage.clear();
    store.setItem(KEPT, '{}');
    let g;
    const backDuring = () => {
        g.back();
        return SIGNED_IN();
    };
    const t = guard({ answers: { [STATE]: backDuring }, words: { exitFailed: FAILED } });
    g = t.g;
    const said = heard(g);
    ended(g);
    g.secondary();
    await g.wipe();
    assert.deepEqual(t.log.fetch.map((f) => f.url), [STATE]);
    assert.equal(store.getItem(KEPT), '{}');
    assert.equal(sessionStorage.getItem(WIPED_KEY), null);
    assert.deepEqual(t.log.went, []);
    assert.deepEqual(said, []);
    assert.equal(g.open && g.ended && ! g.asking && g.exiting === false, true);
});

test('«Quay lại» then asking again while the first «Xoá và thoát» waits: the first run stops, nothing cleared', async () => {
    store.clear();
    sessionStorage.clear();
    store.setItem(KEPT, '{}');
    let g;
    const backAndAskAgain = () => {
        g.back();
        g.secondary();
        return SIGNED_IN();
    };
    const t = guard({ answers: { [STATE]: backAndAskAgain }, words: { exitFailed: FAILED } });
    g = t.g;
    const said = heard(g);
    ended(g);
    g.secondary();
    await g.wipe();
    assert.deepEqual(t.log.fetch.map((f) => f.url), [STATE]);
    assert.equal(store.getItem(KEPT), '{}');
    assert.equal(sessionStorage.getItem(WIPED_KEY), null);
    assert.deepEqual(t.log.went, []);
    assert.deepEqual(said, []);
    assert.equal(g.open && g.ended && g.asking && g.exiting === false, true);
});

test('a new «Xoá và thoát» after going back and asking again runs on its own; the older run sends nothing more', async () => {
    store.clear();
    sessionStorage.clear();
    store.setItem(KEPT, '{}');
    let g;
    let second;
    let calls = 0;
    const firstAnswer = () => {
        calls += 1;
        if (calls === 1) {
            g.back();
            g.secondary();
            second = g.wipe();
            return SIGNED_IN();
        }
        return SIGNED_OUT();
    };
    const t = guard({ answers: { [STATE]: firstAnswer }, words: { exitFailed: FAILED } });
    g = t.g;
    ended(g);
    g.secondary();
    await g.wipe();
    await second;
    assert.deepEqual(t.log.fetch.map((f) => f.url), [STATE, STATE]);
    assert.equal(store.getItem(KEPT), null);
    assert.equal(t.log.went.length, 1);
    assert.equal(g.exiting, false);
});

test('an older exit run that ends leaves the newer one busy: the red button stays busy until its own answer', async () => {
    store.clear();
    sessionStorage.clear();
    store.setItem(KEPT, '{}');
    let g;
    let second;
    let release;
    let calls = 0;
    const answers = () => {
        calls += 1;
        if (calls === 1) {
            g.back();
            g.secondary();
            second = g.wipe();
            return SIGNED_IN();
        }
        return new Promise((resolve) => {
            release = () => resolve(SIGNED_OUT());
        });
    };
    const t = guard({ answers: { [STATE]: answers } });
    g = t.g;
    ended(g);
    g.secondary();
    await g.wipe();
    assert.equal(g.exiting, true);
    assert.equal(g.exitWaits(), true);
    release();
    await second;
    assert.equal(g.exiting, false);
    assert.equal(t.log.went.length, 1);
});

test('a ping still in flight when the time runs out blocks «Xoá và thoát»: nothing is asked or cleared', async () => {
    store.clear();
    sessionStorage.clear();
    store.setItem(KEPT, '{}');
    const t = guard({ answers: { '/admin/session/ping': () => new Promise(() => {}) } });
    const g = t.g;
    g.open = true;
    g.extend();
    assert.equal(t.log.fetch.filter((f) => f.url === '/admin/session/ping').length, 1);
    ended(g);
    g.secondary();
    await g.wipe();
    assert.equal(t.log.fetch.some((f) => f.url === STATE), false);
    assert.equal(store.getItem(KEPT), '{}');
    assert.deepEqual(t.log.went, []);
});

test('going back drops the busy look at once; an exit left behind does not block «Tiếp tục làm việc» later', async () => {
    store.clear();
    sessionStorage.clear();
    store.setItem(KEPT, '{}');
    let release;
    const t = guard({ answers: { [STATE]: () => new Promise((resolve) => {
        release = () => resolve(SIGNED_IN());
    }) } });
    const g = t.g;
    ended(g);
    g.secondary();
    const left = g.wipe();
    assert.equal(g.exiting, true);
    g.back();
    assert.equal(g.exiting, false);
    // another tab's activity closes the dialog, it opens again, and the member chooses to keep working
    g.close();
    g.open = true;
    g.extend();
    assert.equal(t.log.fetch.filter((f) => f.url === '/admin/session/ping').length, 1);
    release();
    await left;
    assert.equal(t.log.fetch.some((f) => f.url === LOGOUT), false);
    assert.deepEqual(t.log.went, []);
});

test('a ping that hangs gives up after the same wait, so «Xoá và thoát» is not held back', async () => {
    const timers = quickTimeouts();
    try {
        store.clear();
        sessionStorage.clear();
        store.setItem(KEPT, '{}');
        const t = guard({ answers: { '/admin/session/ping': STALLED } });
        const g = t.g;
        g.open = true;
        await g.extend();
        assert.deepEqual(timers.asked, [EXIT_WAIT_MS, 8000]); // the last one asks for the line
        assert.equal(g._busy, false);
        ended(g);
        g.secondary();
        await g.wipe();
        assert.equal(t.log.fetch.some((f) => f.url === STATE), true);
        assert.equal(t.log.went.length, 1);
    } finally {
        timers.restore();
    }
});

test('Esc while «Xoá và thoát» waits for the sign-out: nothing cleared, nowhere to go, nothing more sent', async () => {
    store.clear();
    sessionStorage.clear();
    store.setItem(KEPT, '{}');
    let g;
    let prevented = 0;
    const escDuring = () => {
        g.onKey({ key: 'Escape', preventDefault: () => (prevented += 1) });
        return SIGNED_OFF_REDIRECT();
    };
    const t = guard({ answers: { [STATE]: SIGNED_IN, [LOGOUT]: escDuring }, words: { exitFailed: FAILED } });
    g = t.g;
    const said = heard(g);
    ended(g);
    g.secondary();
    await g.wipe();
    assert.equal(prevented, 1);
    assert.deepEqual(t.log.fetch.map((f) => f.url), [STATE, LOGOUT]);
    assert.equal(store.getItem(KEPT), '{}');
    assert.equal(sessionStorage.getItem(WIPED_KEY), null);
    assert.deepEqual(t.log.went, []);
    assert.deepEqual(said, []);
    assert.equal(g.open && g.ended && ! g.asking && g.exiting === false, true);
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
    Object.assign(g, { $refs: base.g.$refs, $nextTick: (fn) => fn(), $watch: watch, go: base.g.go });
    g.init();
    g.show();
    made.push(g);

    return { g, log: base.log };
}

test('<html> says the session has ended while the dialog says so, and no longer once the page is left', () => {
    const says = () => document.documentElement.hasAttribute('data-bs-session-ended');
    const { g } = started();
    assert.equal(says(), false);
    ended(g);
    assert.equal(says(), true);
    g.ended = false; // another tab renewed it
    assert.equal(says(), false);
    ended(g);
    g.destroy();
    assert.equal(says(), false);
});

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

test('a tab that missed the other tab\'s news (frozen, late storage event): the exit goes by the server\'s answer, and the dialog checks again before it asks', async () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard({ answers: { [STATE]: LIVE_UNTIL_SIGNED_OUT } });
    ended(g);
    g.secondary();
    store.setItem('bs-admin-activity', String(Date.now())); // written by another tab, no event here
    await g.wipe();
    // signed in again there: the session is live, so the exit signs it out
    assert.deepEqual(log.fetch.map((f) => f.url), [STATE, LOGOUT, STATE]);
    assert.equal(store.getItem(KEPT), null);
    assert.deepEqual(log.went, ['/admin/session/expired?signin=1']);
    // before «Xoá chữ và thoát» asks, the dialog itself gives way to the newer activity
    store.setItem(KEPT, '{}');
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

test('activity newer than this tab saw but itself older than a session lasts does not undo the end', async () => {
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
    await g.wipe();
    assert.deepEqual(log.went, ['/admin/session/expired?signin=1']);
});

test('"Tiếp tục làm việc" answered 419 opens "Phiên đã hết hạn" (like a Livewire 419), never this dialog\'s end', async () => {
    store.clear();
    const { g, log } = guard({ answers: { '/admin/session/ping': () => answer({ status: 419 }) } });
    await g.extend();
    assert.deepEqual(log.went, ['/admin/session/expired?to=%2Fadmin%2Fentries%2Fe1%2Fedit%3Flang%3Dvi']);
    assert.equal(g.ended, false);
    assert.equal(log.submit, 0);
});

test('"Tiếp tục làm việc" answered by a redirect (the session was signed out: a password change, a device removed) opens "Phiên đã hết hạn", never «extended»', async () => {
    store.clear();
    const { g, log } = guard({ answers: { '/admin/session/ping': () => answer({ status: 0, type: 'opaqueredirect' }) }, words: { extended: 'Extended' } });
    const said = heard(g);
    const before = store.getItem('bs-admin-activity');
    await g.extend();
    assert.equal(log.inits[0].redirect, 'manual');
    assert.deepEqual(log.went, ['/admin/session/expired?to=%2Fadmin%2Fentries%2Fe1%2Fedit%3Flang%3Dvi']);
    assert.deepEqual(said, []);
    assert.equal(g.ended, false);
    // not counted as activity
    assert.equal(store.getItem('bs-admin-activity'), before);
});

test('0:00 under an open dialog says the end, and the new question while it asks', () => {
    store.clear();
    let { g } = guard({ words: { ended: 'Ended', endedAsk: 'Clear and leave?' } });
    ended(g);
    assert.equal(g.live, 'Ended');

    store.setItem(KEPT, '{}');
    ({ g } = guard({ words: { ended: 'Ended', endedAsk: 'Clear and leave?' } }));
    g.secondary();
    assert.equal(g.asking, true);
    ended(g);
    assert.equal(g.asking, true);
    assert.equal(g.live, 'Ended. Clear and leave?');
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
    window.Livewire = { interceptRequest: (fn) => (hook = fn), hook() {} };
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

test('a page that stays takes the form token its redrawn component carries, for Livewire, the scripts and the forms', () => {
    const head = document.head.innerHTML;
    const body = document.body.innerHTML;
    document.head.innerHTML = '<meta name="csrf-token" content="old">';
    // Livewire's own script tag keeps the token of the full load: it is never the one to take
    document.body.innerHTML = '<div id="page" data-csrf="old"></div><div id="bell"></div>'
        + '<form><input type="hidden" name="_token" value="old"></form><form><input type="hidden" name="_token" value="another"></form>'
        + '<script type="text/plain" data-csrf="old"></script>';
    const hooks = {};
    window.Livewire = { interceptRequest() {}, hook: (name, work) => { hooks[name] = work; } };
    document.dispatchEvent(new window.CustomEvent('livewire:init'));
    const inPage = () => [document.querySelector('meta[name="csrf-token"]').content, ...[...document.querySelectorAll('input[name="_token"]')].map((input) => input.value)];
    const page = document.getElementById('page');

    hooks.morphed({ el: page });
    assert.deepEqual(inPage(), ['old', 'old', 'another']);

    page.setAttribute('data-csrf', 'new');
    hooks.morphed({ el: page });
    assert.deepEqual(inPage(), ['new', 'new', 'another']);

    // a component that carries none leaves the page's token alone
    hooks.morphed({ el: document.getElementById('bell') });
    assert.deepEqual(inPage(), ['new', 'new', 'another']);

    // back to a page kept from before: its old token is replaced again, a page with a token of its own is left alone
    const [meta, form] = [document.querySelector('meta[name="csrf-token"]'), document.querySelector('input[name="_token"]')];
    meta.content = form.value = 'old';
    document.dispatchEvent(new window.CustomEvent('livewire:navigated'));
    assert.deepEqual(inPage(), ['new', 'new', 'another']);
    meta.content = form.value = 'newest';
    document.dispatchEvent(new window.CustomEvent('livewire:navigated'));
    assert.deepEqual(inPage(), ['newest', 'newest', 'another']);

    // a frame without the tag: Livewire reads data-csrf itself
    document.querySelector('meta[name="csrf-token"]').remove();
    takeFormToken(page);
    assert.equal(document.querySelector('meta[name="csrf-token"]'), null);

    delete window.Livewire;
    document.head.innerHTML = head;
    document.body.innerHTML = body;
});

test('the dialog takes the focus with the builder’s own call where there is one: the page in its frame may hold it', () => {
    const { bsTake } = globalThis;
    const taken = [];
    globalThis.bsTake = (el) => taken.push(el.id);
    try {
        guard();
        assert.ok(taken.length > 0 && taken.every((id) => id === 'first'));
    } finally {
        globalThis.bsTake = bsTake;
    }
});

// The strip, on a guard that listens as in the page (Alpine calls init()).
function strip() {
    const { g } = guard({ words: { back: 'back', still: 'still' } });
    g.init();
    return g;
}
const NO_LINE = () => {
    throw new TypeError('Failed to fetch');
};
const browserSays = (type) => window.dispatchEvent(new window.Event(type));
const wait = (ms) => new Promise((go) => setTimeout(go, ms));

test('the browser says «offline» while the server answers: no strip, neither on the open page nor on the next one', async () => {
    const g = strip();
    browserSays('offline');
    await wait(20);
    assert.equal(g.net, 'none');
    Object.defineProperty(window.navigator, 'onLine', { get: () => false, configurable: true });
    try {
        assert.equal(strip().net, 'none', 'a page opened with the browser still saying offline');
    } finally {
        delete window.navigator.onLine;
    }
});

test('the line is lost: the strip, «Kiểm tra lại» says it still is, and the next answer of any request takes it down', async () => {
    const g = strip();
    line = NO_LINE;
    browserSays('offline');
    await wait(SURE_MS + 100);
    assert.equal(g.net, 'off');
    assert.equal(strip().net, 'off', 'the next page says so too');
    await g.recheck();
    assert.deepEqual([g.net, g.live], ['off', 'still']);
    window.bsSessionTouch({ status: 500 });
    assert.deepEqual([g.net, g.live], ['ok', 'back']);
});

test('«Kiểm tra lại» takes the strip down once the server answers, though the browser never says «online»', async () => {
    const g = strip();
    line = NO_LINE;
    browserSays('offline');
    await wait(SURE_MS + 100);
    line = () => answer({ status: 404 });
    await g.recheck();
    assert.deepEqual([g.net, netOff()], ['ok', false]);
});

test('«Tiếp tục làm việc» without an answer: the strip when the line is lost, one more try when it is there', async () => {
    let miss = 9;
    const answers = { '/admin/session/ping': () => (miss-- > 0 ? NO_LINE() : answer({ status: 204 })) };
    const lost = guard({ answers }).g;
    lost.init();
    lost.open = true;
    line = NO_LINE;
    await lost.extend();
    await wait(SURE_MS + 100);
    assert.deepEqual([lost.net, lost.open, miss], ['off', true, 8], 'not sent again while the line is lost');
    line = () => answer();
    miss = 0;
    await lost.extend();
    assert.deepEqual([lost.net, lost.open], ['ok', false], 'the answer itself takes the strip down');

    const { g, log } = guard({ answers });
    g.init();
    g.open = true;
    miss = 1;
    await g.extend();
    await wait(20);
    assert.deepEqual([g.net, g.open, log.fetch.length], ['none', false, 2]);
    g.open = true;
    miss = 9;
    await g.extend();
    await wait(20);
    assert.deepEqual([g.open, log.fetch.length, g.extendFailed], [true, 4, true], 'no third try, and it says so');
    miss = 0;
    await g.extend();
    assert.deepEqual([g.open, g.extendFailed], [false, false]);
    assert.equal(lost.extendFailed, false, 'a lost line is the strip\'s to say');
});

test('«Tiếp tục làm việc» answered with a fault says it was not kept for sure; the next press and «Đăng xuất» take the line away', async () => {
    store.clear();
    let status = 503;
    const { g } = guard({ answers: { '/admin/session/ping': () => answer({ status }) } });
    g.init();
    g.show();
    await g.extend();
    assert.deepEqual([g.open, g.extendFailed, g.net], [true, true, 'none']);
    store.setItem(KEPT, '{}');
    g.secondary();
    assert.deepEqual([g.asking, g.extendFailed], [true, false]);
    g.back();
    await g.extend();
    assert.equal(g.extendFailed, true);
    status = 204;
    await g.extend();
    assert.deepEqual([g.open, g.extendFailed], [false, false]);
    status = 503;
    g.show();
    await g.extend();
    g.close();
    g.show();
    assert.equal(g.extendFailed, false, 'a dialog that opens again starts clean');
    store.clear();
});

test('a fault that arrives after a newer choice puts no line on what the member sees now', async () => {
    for (const newer of [(g) => g.secondary(), (g) => { g.secondary(); g.back(); }, (g) => { g.close(); g.show(); }]) {
        store.clear();
        store.setItem(KEPT, '{}');
        let late;
        const { g, log } = guard({ answers: { '/admin/session/ping': () => new Promise((go) => { late = () => go(answer({ status: 503 })); }) } });
        g.init();
        g.show();
        const press = g.extend();
        await wait(5);
        newer(g);
        late();
        await press;
        assert.deepEqual([g.open, g.extendFailed, log.fetch.length], [true, false, 1]);
    }
    store.clear();
});

test('the line goes between the two tries: the strip says it, not the red line', async () => {
    store.clear();
    const { g, log } = guard({ answers: { '/admin/session/ping': NO_LINE } });
    g.init();
    g.show();
    let asked = 0;
    line = () => (asked++ === 0 ? answer() : NO_LINE());
    await g.extend();
    await wait(SURE_MS + 200);
    assert.deepEqual([g.net, g.extendFailed, log.fetch.length], ['off', false, 2]);
});

// What may come between the press and the answer about the line: each one is the newer word.
for (const [name, meanwhile, left] of [
    ['the time runs out', (g) => {
        g.lastAt = Date.now() - 601_000;
        store.setItem('bs-admin-activity', String(g.lastAt));
        g.tick();
    }, { open: true, ended: true, submit: 0 }],
    ['another tab kept the session and the dialog opens again', (g) => {
        g.seen(Date.now() + 5);
        assert.equal(g.open, false);
        g.show();
    }, { open: true, ended: false, submit: 0 }],
    ['«Đăng xuất» with no text kept', (g) => g.secondary(), { open: true, ended: false, submit: 1 }],
]) {
    test(`«Tiếp tục làm việc» is being checked and ${name}: nothing is sent again, no page opens, no line appears`, async () => {
        store.clear();
        const { g, log } = guard({ answers: { '/admin/session/ping': NO_LINE } });
        g.init();
        g.show();
        let there;
        line = () => new Promise((go) => { there = () => go(answer()); });
        await g.extend();
        meanwhile(g);
        there();
        await wait(20);
        assert.deepEqual([log.fetch.length, log.went], [1, []]);
        assert.deepEqual({ open: g.open, ended: g.ended, submit: log.submit }, left);
        assert.equal(g.extendFailed, false);
        store.clear();
    });
}

test('«Đăng xuất» chosen while «Tiếp tục làm việc» is checked wins: nothing is sent again, the question stays', async () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g, log } = guard({ answers: { '/admin/session/ping': NO_LINE } });
    g.init();
    g.show();
    let there;
    line = () => new Promise((go) => { there = () => go(answer()); });
    await g.extend();
    g.secondary();
    there();
    await wait(20);
    assert.deepEqual([log.fetch.length, g.open, g.asking], [1, true, true]);
    store.clear();
});

test('a word from the browser while «Tiếp tục làm việc» is checked does not swallow the press', async () => {
    let miss = 1;
    const { g, log } = guard({ answers: { '/admin/session/ping': () => (miss-- > 0 ? NO_LINE() : answer({ status: 204 })) } });
    g.init();
    g.show();
    const waiting = [];
    line = () => new Promise((go) => waiting.push(() => go(answer())));
    await g.extend();
    browserSays('offline');
    waiting.forEach((go) => go());
    await wait(20);
    assert.deepEqual([log.fetch.length, g.open, g.net], [2, false, 'none']);
});

test('a second press the server refuses ends the first one\'s own try', async () => {
    const replies = [NO_LINE, () => answer({ status: 503 })];
    const { g, log } = guard({ answers: { '/admin/session/ping': () => (replies.shift() ?? (() => answer({ status: 204 })))() } });
    g.init();
    g.show();
    let there;
    line = () => new Promise((go) => { there = () => go(answer()); });
    await g.extend();
    await g.extend();
    there();
    await wait(20);
    assert.deepEqual([log.fetch.length, g.open], [2, true]);
});

test('a failed «Xoá và thoát» shows the strip only when the line is lost', async () => {
    store.clear();
    store.setItem(KEPT, '{}');
    const { g } = guard({ answers: { [STATE]: NO_LINE } });
    g.init();
    g.show();
    ended(g);
    g.secondary();
    line = NO_LINE;
    await g.wipe();
    await wait(SURE_MS + 100);
    assert.deepEqual([g.net, g.exitFailed], ['off', true]);
    store.clear();
});

test('an answer heard while the browser\'s «offline» is being checked settles it', async () => {
    const g = strip();
    line = NO_LINE;
    browserSays('offline');
    await wait(20);
    window.bsSessionTouch({ status: 200 });
    await wait(SURE_MS + 100);
    assert.equal(g.net, 'none');
});
