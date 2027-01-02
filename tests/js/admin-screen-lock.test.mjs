// The browser's half of «Khóa màn hình» (resources/js/admin-screen-lock.js) without a browser: the cover comes before
// the request, a lost request is sent again, every way the lock is learnt covers the tab, and only the right unlock
// opens it. A tab already covered is left alone by answers that come behind the cover. `node --test tests/js/admin-screen-lock.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const page = `<!doctype html><html><head><meta name="csrf-token" content="tok"><meta name="bs-session-expired" content="/admin/session-expired"></head><body>
<main><textarea id="text">typed</textarea></main>
<dialog data-lock-cover tabindex="-1"><input id="pw" data-lock-first><button id="go" data-lock-go>go</button><button id="out">out</button>
<form id="form" data-bs-signout></form></dialog></body></html>`;
const dom = new JSDOM(page, { url: 'https://a.test/admin/content', pretendToBeVisual: true });
const { window } = dom;
Object.assign(globalThis, { window, document: window.document, HTMLElement: window.HTMLElement, Element: window.Element, CustomEvent: window.CustomEvent, localStorage: window.localStorage, sessionStorage: window.sessionStorage });
let online = true;
Object.defineProperty(window.navigator, 'onLine', { get: () => online, configurable: true });
Object.defineProperty(globalThis, 'navigator', { value: window.navigator, configurable: true });

window.scrollTo = (x, y) => Object.assign(window, { pageXOffset: x, pageYOffset: y, scrollX: x, scrollY: y });
const sent = [];
const tokens = []; // the form token of each request to lock or unlock
let live = null; // what the server says of the session: { signedIn, token }, or null for no usable answer
let answer = () => new Response(null, { status: 204 });
window.fetch = async (url, options) => {
    if (url === '/state') {
        assert.equal(options.headers['X-Bs-Exit'], undefined, 'no exit');

        return live === null ? new Response('', { status: 503 }) : json(live, 200);
    }
    tokens.push(options?.headers?.['X-CSRF-TOKEN']);
    sent.push({ url, body: options?.body ? JSON.parse(options.body) : null, covered: document.documentElement.hasAttribute('data-bs-covered') });

    return answer(url);
};
globalThis.fetch = (...request) => window.fetch(...request); // one and the same in a browser
const handlers = {};
window.Alpine = { data() {} };
window.Livewire = { hook() {}, interceptRequest: (fn) => (handlers.requests ??= []).push(fn) };

// jsdom loads no page: where the script goes is noted. Its location cannot be replaced, so the script reads this one.
const moves = [];
const place = { pathname: '/admin/content', search: '', href: window.location.href, assign: (url) => moves.push(url), reload: () => moves.push('reload') };
globalThis.window = new Proxy({}, {
    get(_, name) {
        const value = name === 'location' ? place : window[name];

        return typeof value === 'function' && /^[a-z]/.test(String(name)) ? value.bind(window) : value;
    },
    set: (_, name, value) => Reflect.set(window, name, value),
});
window.XMLHttpRequest.prototype.send = () => {}; // no network
const timers = [window.setTimeout, window.clearTimeout];
const { HEADER, MARK, RETRY_MS, lock, refused, screenLock } = await import('../../resources/js/admin-screen-lock.js');
const { sessionGuard } = await import('../../resources/js/admin-session.js');
document.dispatchEvent(new window.Event('livewire:init'));

const dialog = document.querySelector('dialog');
const $ = (id) => document.getElementById(id);
const settle = async () => {
    for (let i = 0; i < 12; i += 1) {
        await new Promise((done) => setImmediate(done));
    }
};
const json = (body, status = 422) => new Response(JSON.stringify(body), { status });
const mark = () => JSON.parse(window.localStorage.getItem(MARK));
const covered = () => document.documentElement.hasAttribute('data-bs-covered');
const locked423 = () => new Response('', { status: 423, headers: { [HEADER]: '1' } });

let box = null;
function open(config = {}) {
    // Alpine gives every call a `this` of its own over the same data
    const data = screenLock({
        page: false, key: 'k1', member: 'm1', home: '/admin', lock: '/lock', unlock: '/unlock', state: '/state', password: true, app: true,
        words: { missing: 'pw?', wrong: 'pw!', codeMissing: 'code?', codeWrong: 'code!', throttled: 'wait :seconds s', offline: 'offline', failed: 'failed' }, ...config,
    });
    Object.assign(data, { $root: dialog, $nextTick: (fn) => fn(), $refs: { out: $('form') } });
    box = new Proxy(data, {});
    box.init.call(new Proxy(data, {}));

    return box;
}
function fromOtherTab(value) {
    window.localStorage.setItem(MARK, JSON.stringify(value));
    window.dispatchEvent(new window.StorageEvent('storage', { key: MARK }));
}
// The tests share one document. The page that was asked for would start anew: here a covered tab that gets its own
// member's page does, and is opened after the test.
function arrived() {
    open();
    fromOtherTab({ key: 'k1', by: null, locked: true });
    box.destroy();
    open();
}
const restored = () => window.dispatchEvent(Object.assign(new window.Event('pageshow'), { persisted: true }));

beforeEach(() => {
    online = true;
    sent.length = 0;
    tokens.length = 0;
    live = null;
    answer = () => new Response(null, { status: 204 });
    window.localStorage.clear();
    moves.length = 0;
});
afterEach(async () => {
    await settle();
    if (covered()) {
        answer = () => json({ result: 'confirmed' }, 200);
        box.state = '';
        box.hasPassword = true;
        box.chosenCode = false;
        box.value = 'right';
        await box.unlock();
    }
    assert.equal(covered(), false, 'left covered');
    box?.destroy();
    box = null;
});

// Stays the first test: only the first box of a document can be the lock page itself.
test('the lock page stays, whatever an earlier unlock left behind in this browser', async () => {
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', by: 'm1', locked: false, opened: 1 }));
    open({ page: true });
    await settle();
    assert.equal(covered(), true);
    assert.deepEqual(moves, []);
    assert.equal(mark().locked, true);
    box.destroy();
    arrived();
});

test('covers first, then tells the server, and gives the focus and the text back on unlocking', async () => {
    open();
    $('text').focus();
    window.scrollTo(0, 200);
    lock();
    window.scrollTo(0, 0); // the browser may move a page it hides
    assert.equal(covered(), true);
    assert.equal(dialog.open, true);
    assert.equal(document.activeElement, $('pw'));
    assert.deepEqual(mark(), { key: 'k1', by: null, locked: true, opened: 0 });
    await settle();
    assert.deepEqual(sent, [{ url: '/lock', body: { member: 'm1' }, covered: true }]);

    answer = () => json({ result: 'confirmed' }, 200);
    box.value = 'right ';
    await box.unlock();
    assert.deepEqual(sent.at(-1).body, { member: 'm1', way: 'password', value: 'right ' });
    assert.equal(covered(), false);
    assert.equal(dialog.open, false);
    assert.equal(document.activeElement, $('text'));
    assert.equal(window.scrollY, 200);
    assert.equal($('text').value, 'typed');
    assert.equal(box.value, '');
    const { at, ...rest } = mark();
    assert.deepEqual(rest, { key: 'k1', by: 'm1', locked: false, opened: 1 });
    assert.ok(Math.abs(Date.now() - at) < 5_000);
});

test('keeps the cover when the lock request is lost, and sends it again when the connection returns', async () => {
    open();
    answer = () => { throw new TypeError('no network'); };
    lock();
    await settle();
    assert.equal(covered(), true);
    assert.equal(sent.length, 1);
    answer = () => new Response(null, { status: 204 });
    window.dispatchEvent(new window.Event('online'));
    await settle();
    assert.equal(sent.length, 2);
    window.dispatchEvent(new window.Event('online'));
    await settle();
    assert.equal(sent.length, 2);
});

test('a lock the server did not take is sent again after an unlock that did not open the page, and not after one that did', async () => {
    open();
    answer = () => new Response('', { status: 500 });
    lock();
    await settle();
    answer = (url) => (url === '/lock' ? new Response(null, { status: 204 }) : json({ result: 'wrong' }));
    box.value = 'x';
    await box.unlock();
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/unlock', '/lock']);
    assert.equal(box.state, 'wrong');
    await box.unlock();
    await settle();
    assert.equal(sent.length, 4, 'the server has it now');

    box.state = '';
    answer = () => json({ result: 'confirmed' }, 200);
    await box.unlock();
    answer = () => new Response('', { status: 500 });
    lock();
    await settle();
    answer = () => json({ result: 'confirmed' }, 200);
    box.value = 'right';
    await box.unlock();
    await settle();
    assert.deepEqual(sent.slice(-2).map((one) => one.url), ['/lock', '/unlock']);
    assert.equal(covered(), false);
});

// ── a page whose form token is no longer the session's: a new password, or a sign-in in another tab ──

test('a lock pressed on a page with an old form token is told with the live one: what shows as locked is locked', async () => {
    open();
    answer = () => new Response(null, { status: tokens.at(-1) === 'tok' ? 419 : 204 });
    live = { signedIn: true, token: 'new' };
    lock();
    await settle();
    assert.deepEqual([sent.map((one) => one.url), tokens], [['/lock', '/lock'], ['tok', 'new']]);
    window.dispatchEvent(new window.Event('online'));
    await settle();
    assert.equal(sent.length, 2, 'the server has it');
    assert.equal(covered(), true);

    // the way back asks in the same manner, and the proof is looked at once
    answer = () => (tokens.at(-1) === 'tok' ? new Response('', { status: 419 }) : json({ result: 'confirmed' }, 200));
    box.value = 'right';
    await box.unlock();
    assert.deepEqual(tokens.slice(2), ['tok', 'new']);
    assert.deepEqual(sent.at(-1).body, { member: 'm1', way: 'password', value: 'right' });
    assert.equal(covered(), false);
    assert.deepEqual(moves, []);
});

test('an unlock sent on to the sign-in opens "session ended" once the server says nobody is signed in', async () => {
    const sentOn = { ok: false, status: 0, type: 'opaqueredirect', json: async () => { throw new SyntaxError('empty'); } };
    open();
    answer = () => new Response(null, { status: 204 });
    lock();
    await settle();

    // the server does not say: the box stays, to be tried again
    answer = () => sentOn;
    box.value = 'right';
    await box.unlock();
    assert.deepEqual(moves, []);
    assert.equal(box.state, 'failed');

    live = { signedIn: false };
    box.value = 'right';
    await box.unlock();
    assert.equal(moves.length, 1);
    assert.match(String(moves[0]), /expired/);
    assert.equal(covered(), true);
});

test('it is told later when the server does not say which token is live', async () => {
    open();
    answer = () => new Response(null, { status: tokens.at(-1) === 'tok' ? 419 : 204 });
    lock();
    await settle();
    assert.deepEqual(tokens, ['tok']);
    live = { signedIn: true, token: 'new' };
    window.dispatchEvent(new window.Event('online'));
    await settle();
    assert.deepEqual(tokens, ['tok', 'tok', 'new']);
    assert.equal(covered(), true);
});

test('a lock that was lost never locks a later sign-in whose page is open, nor what was unlocked since', async () => {
    open();
    answer = () => { throw new TypeError('no network'); };
    lock();
    await settle();
    let refuse;
    answer = () => new Promise((done) => (refuse = () => done(new Response('', { status: 419 }))));
    window.dispatchEvent(new window.Event('online'));
    await settle();
    fromOtherTab({ key: 'k2', by: null, locked: false }); // while the request is on its way
    refuse();
    await settle();
    live = { signedIn: true, token: 'new' };
    for (let i = 0; i < 2; i += 1) {
        window.dispatchEvent(new window.Event('online'));
        await settle();
    }
    assert.deepEqual(tokens, ['tok', 'tok']);
    assert.equal(covered(), true);
});

test('a lock ended while the live token is asked for is not sent again', async () => {
    open();
    answer = () => new Response(null, { status: tokens.at(-1) === 'tok' ? 419 : 204 });
    live = { signedIn: true, get token() { fromOtherTab({ key: 'k2', by: null, locked: false }); return 'new'; } };
    lock();
    await settle();
    assert.deepEqual(tokens, ['tok']);
});

test('a lock refused with the live token as well is still told later', async () => {
    open();
    answer = () => new Response(null, { status: 419 });
    live = { signedIn: true, token: 'new' };
    lock();
    await settle();
    answer = () => new Response(null, { status: 204 });
    window.dispatchEvent(new window.Event('online'));
    await settle();
    assert.equal(tokens.length, 3);
});

test('a lock still to be told is told after an unlock that was refused for the member', async () => {
    open();
    answer = () => new Response('', { status: 500 });
    lock();
    await settle();
    live = { signedIn: true, token: 'new' };
    answer = (url) => new Response(null, { status: url === '/lock' ? 204 : 419 });
    box.value = 'x';
    await box.unlock();
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/unlock', '/unlock', '/lock']);
});

test('locked again while the first request is unanswered: the server is told again, before any unlock', async () => {
    open();
    const answers = [];
    answer = (url) => (url === '/lock' ? new Promise((done) => answers.push(() => done(new Response(null, { status: 204 })))) : json({ result: 'confirmed' }, 200));
    lock();
    await settle();
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    assert.equal(covered(), false);
    lock();
    box.value = 'right';
    const unlocking = box.unlock();
    answers.shift()();
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/lock']);
    assert.equal(covered(), true);
    answers.shift()();
    await unlocking;
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/lock', '/unlock']);
    assert.equal(covered(), false);
});

test('a page swapped in while the right proof is on its way opens with it, another member’s never', async () => {
    for (const member of ['m1', 'm2']) {
        window.localStorage.clear();
        open();
        answer = () => new Response(null, { status: 204 });
        lock();
        await settle();
        let arrive;
        answer = () => new Promise((done) => (arrive = () => done(json({ result: 'confirmed' }, 200))));
        const first = box;
        first.value = 'right';
        const unlocking = first.unlock();
        await settle();
        first.destroy();
        first.$root = document.createElement('dialog'); // it went with the old page
        open({ member });
        arrive();
        await unlocking;
        assert.equal(covered(), member !== 'm1', member);
        assert.deepEqual([mark().locked, mark().by], [false, 'm1']);
        box.destroy();
    }
    arrived();
});

// The answer to `box.unlock()` is held back until `arrive()`.
function heldBack(body, status = 200) {
    const held = {};
    answer = () => new Promise((done) => (held.arrive = () => done(status === 204 ? new Response(null, { status }) : json(body, status))));

    return held;
}
// The box goes with the page it was drawn on.
function pageLeft() {
    box.destroy();
    box.$root = document.createElement('dialog');
}
// Member 1 opens the lock in another tab and signs out there; member 2 signs in, and locks a page of their own here.
function lockedByNext() {
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    assert.equal(covered(), false);
    pageLeft();
    open({ key: 'k2', member: 'm2' });
    fromOtherTab({ key: 'k2', by: null, locked: true, opened: 1 });
    assert.equal(covered(), true);
}

test('the late answer to one member never opens the page the next member has locked', async () => {
    open();
    lock();
    await settle();
    const held = heldBack({ result: 'confirmed' });
    box.value = 'right';
    const unlocking = box.unlock();
    await settle();
    lockedByNext();
    sent.length = 0;
    answer = () => new Response(null, { status: 204 });
    held.arrive();
    await unlocking;
    await settle();
    assert.equal(covered(), true);
    assert.deepEqual([mark().key, mark().locked, mark().by], ['k2', true, null]);
    assert.deepEqual(sent.map((one) => one.url), ['/lock'], 'the server is told once more that it is locked');
});

test('what one member typed is never sent in the name of the next', async () => {
    open();
    lock();
    await settle();
    sent.length = 0;
    answer = () => new Response(null, { status: 419 });
    live = { signedIn: true, get token() { lockedByNext(); return 'new'; } };
    box.value = 'of member 1';
    await box.unlock();
    assert.deepEqual(sent.map((one) => one.body.member), ['m1']);
    assert.equal(covered(), true);
    assert.deepEqual(moves, []);
});

test('an unlock pressed before a second lock does not open that one', async () => {
    open();
    const held = heldBack(null, 204);
    lock();
    await settle();
    box.value = 'right';
    const unlocking = box.unlock(); // waits for the lock on its way
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    assert.equal(covered(), false);
    answer = (url) => (url === '/lock' ? new Response(null, { status: 204 }) : json({ result: 'confirmed' }, 200));
    lock();
    held.arrive();
    await unlocking;
    await settle();
    assert.equal(covered(), true);
    assert.equal(box.off, false, 'and can be opened');
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/lock']);
});

// An unlock of member 1 is on its way; another tab opens the lock, and it is locked again here.
async function lockedAgain(second, status = 200) {
    open();
    lock();
    await settle();
    const held = heldBack(status === 200 ? { result: 'confirmed' } : {}, status);
    box.value = 'right';
    const first = box.unlock();
    await settle();
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    sent.length = 0;
    answer = second;
    lock();
    await settle();

    return { held, first };
}
const urlsSent = () => sent.map((one) => one.url);

test('a late proof under a second lock still on its way: the server is told of the lock once more', async () => {
    let taken;
    const { held, first } = await lockedAgain(() => new Promise((done) => (taken = () => done(new Response(null, { status: 204 })))));
    answer = () => new Response(null, { status: 204 });
    held.arrive();
    await first;
    taken();
    await settle();
    assert.deepEqual(urlsSent(), ['/lock', '/lock']);
    assert.equal(covered(), true);
});

test('a late proof while a second one is on its way: no lock behind a right one, one after a wrong one', async () => {
    for (const [result, status, after] of [['confirmed', 200, ['/lock', '/unlock']], ['wrong', 422, ['/lock', '/unlock', '/lock']]]) {
        window.localStorage.clear();
        const { held, first } = await lockedAgain(() => new Response(null, { status: 204 }));
        const next = heldBack({ result }, status);
        box.value = 'typed again';
        const second = box.unlock();
        await settle();
        answer = () => new Response(null, { status: 204 });
        held.arrive();
        await first;
        assert.equal(box.state, 'busy');
        next.arrive();
        await second;
        await settle();
        assert.deepEqual(urlsSent(), after);
        assert.equal(covered(), result === 'wrong');
        assert.equal(box.state, result === 'wrong' ? 'wrong' : '');
        if (result === 'confirmed') {
            box.destroy();
        }
    }
});

test('nothing sends the lock behind a proof on its way: not the connection’s return, not a page swapped in', async () => {
    for (const swapped of [false, true]) {
        window.localStorage.clear();
        const { held, first } = await lockedAgain(() => new Response(null, { status: 204 }));
        const next = heldBack({ result: 'confirmed' });
        box.value = 'typed again';
        const second = box.unlock();
        await settle();
        answer = () => new Response(null, { status: 204 });
        if (swapped) {
            pageLeft();
            open();
        }
        held.arrive();
        await first;
        window.dispatchEvent(new window.Event('online'));
        await settle();
        next.arrive();
        await second;
        await settle();
        assert.deepEqual(urlsSent(), ['/lock', '/unlock']);
        assert.equal(covered(), false);
        box.destroy();
    }
});

test('two proofs for one lock, the first one wrong: the lock waits for the second as well', async () => {
    open();
    answer = () => new Response('', { status: 500 });
    lock();
    await settle();
    sent.length = 0;
    const wrong = heldBack({ result: 'wrong' }, 422);
    box.value = 'x';
    const first = box.unlock();
    await settle();
    pageLeft();
    open();
    const right = heldBack({ result: 'confirmed' });
    box.value = 'right';
    const second = box.unlock();
    await settle();
    answer = () => new Response(null, { status: 204 });
    wrong.arrive();
    await first;
    await settle();
    right.arrive();
    await second;
    await settle();
    assert.deepEqual(urlsSent(), ['/unlock', '/unlock']);
    assert.equal(covered(), false);
});

test('a proof whose answer is lost may have opened the session: the server is told of the lock again', async () => {
    const lost = [() => Promise.reject(new Error('lost')), () => new Response('', { status: 502 }), () => new Response('{"resu', { status: 200 })];
    for (const [i, reply] of lost.entries()) {
        window.localStorage.clear();
        open();
        answer = (url) => (url === '/lock' ? new Response(null, { status: 204 }) : reply());
        lock();
        await settle();
        box.value = 'right';
        await box.unlock();
        await settle();
        assert.deepEqual(urlsSent(), ['/lock', '/unlock', '/lock'], `answer ${i}`);
        assert.equal(box.state, 'failed');
        assert.equal(covered(), true);
        sent.length = 0;
        answer = () => json({ result: 'confirmed' }, 200);
        await box.unlock();
        assert.equal(covered(), false);
        sent.length = 0;
        box.destroy();
    }
});

test('a late proof whose answer is lost under a later lock: the server is told of the lock again', async () => {
    const { held, first } = await lockedAgain(() => new Response(null, { status: 204 }), 502);
    held.arrive();
    await first;
    await settle();
    assert.deepEqual(urlsSent(), ['/lock', '/lock']);
    assert.equal(covered(), true);
    assert.equal(box.state, '');
});

test('a page that comes after the right answer had no box to go to is open', async () => {
    open();
    lock();
    await settle();
    const held = heldBack({ result: 'confirmed' });
    box.value = 'right';
    const unlocking = box.unlock();
    await settle();
    pageLeft();
    held.arrive();
    await unlocking;
    assert.equal(covered(), true);
    open();
    assert.equal(covered(), false);
});

test('a lock refused because nobody is signed in any more is not sent again', async () => {
    live = { signedIn: false, token: null };
    for (const status of [401, 419]) {
        open();
        sent.length = 0;
        answer = () => new Response('', { status });
        lock();
        await settle();
        window.dispatchEvent(new window.Event('online'));
        await settle();
        assert.equal(sent.length, 1, String(status));
        assert.equal(covered(), true);
        fromOtherTab({ key: 'k1', by: 'm1', locked: false });
        box.destroy();
    }
});

// ── another member signed in on this browser ──

test('a page that only comes on show writes no proof, and without one no other tab opens', () => {
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k2', by: null, locked: false }));
    open(); // the first member's page, kept for Back, in a tab that is not covered
    assert.deepEqual(mark(), { key: 'k1', by: null, locked: false, opened: 0 });
    lock();
    fromOtherTab({ key: 'k1', by: null, locked: false });
    assert.equal(covered(), true);
    fromOtherTab({ key: 'k1', locked: false });
    assert.equal(covered(), true);
});

test('an unlock by another member opens no page of the first one, whichever session the mark names', () => {
    open();
    lock();
    fromOtherTab({ key: 'k1', by: 'm2', locked: false, opened: 1 });
    assert.equal(covered(), true);
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    assert.equal(covered(), false);
});

test('a covered tab that is given another member’s page asks the server for it and opens nothing', async () => {
    open();
    lock();
    await settle();
    box.destroy();
    sent.length = 0;
    open({ key: 'k2', member: 'm2' });
    assert.deepEqual(moves, ['reload']);
    assert.equal(covered(), true);
    assert.equal(mark().key, 'k1');
    // A proof given before the new page is there is the first member's: written down as theirs, it opens no other's page.
    answer = () => json({ result: 'confirmed' }, 200);
    box.value = 'theirs';
    await box.unlock();
    assert.equal(sent.at(-1).body.member, 'm1');
    assert.equal(mark().by, 'm1');
    assert.deepEqual(moves, ['reload', 'reload']);
    assert.equal(covered(), true);
    restored(); // left before the new page was there, and shown again by Back
    assert.deepEqual(moves, ['reload', 'reload', 'reload']);
    box.destroy();
    open();
});

test('a lock pressed on a page left by an earlier member covers the later one’s tabs, and their unlock opens only theirs', async () => {
    open({ key: 'k2', member: 'm2' });
    fromOtherTab({ key: 'k1', by: null, locked: true });
    assert.equal(covered(), true);
    answer = () => json({ result: 'confirmed' }, 200);
    box.value = 'theirs';
    await box.unlock();
    assert.equal(sent.at(-1).body.member, 'm2');
    assert.equal(covered(), false);
    assert.deepEqual(mark(), { at: mark().at, key: 'k1', by: 'm2', locked: false, opened: 1 });
});

test('a page of the first member restored by Back while the later one is locked stays covered after their unlock', () => {
    open();
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k2', by: null, locked: true }));
    restored();
    assert.equal(covered(), true);
    fromOtherTab({ key: 'k2', by: 'm2', locked: false, opened: 1 });
    assert.equal(covered(), true);
});

test('a lock the server did not take is sent again also when another page came during the unlock', async () => {
    open();
    answer = () => new Response('', { status: 500 });
    lock();
    await settle();
    let arrive;
    answer = (url) => (url === '/unlock' ? new Promise((done) => (arrive = () => done(json({ result: 'wrong' })))) : new Response(null, { status: 204 }));
    box.value = 'x';
    const first = box;
    const unlocking = box.unlock();
    await settle();
    first.destroy();
    first.$root = document.createElement('dialog'); // it went with the old page
    open();
    arrive();
    await unlocking;
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/unlock', '/lock']);
});

test('nor when another tab opened this one while the unlock was on its way', async () => {
    open();
    answer = () => new Response('', { status: 500 });
    lock();
    await settle();
    let arrive;
    answer = () => new Promise((done) => (arrive = () => done(json({ result: 'wrong' }))));
    box.value = 'x';
    const unlocking = box.unlock();
    await settle();
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    arrive();
    await unlocking;
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/unlock']);
});

test('nor after an unlock refused because the session is over', async () => {
    live = { signedIn: false, token: null };
    open();
    answer = () => new Response('', { status: 500 });
    lock();
    await settle();
    answer = () => new Response('', { status: 419 });
    box.value = 'x';
    await box.unlock();
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/unlock']);
});

test('the lock on its way is answered before the unlock is sent', async () => {
    open();
    let arrive;
    answer = (url) => (url === '/lock' ? new Promise((done) => (arrive = () => done(new Response(null, { status: 204 })))) : json({ result: 'confirmed' }, 200));
    lock();
    box.value = 'right';
    const unlocking = box.unlock();
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock']);
    arrive();
    await unlocking;
    assert.deepEqual(sent.map((one) => one.url), ['/lock', '/unlock']);
    assert.equal(covered(), false);
});

test('another tab covers and uncovers this one', () => {
    open();
    fromOtherTab({ key: 'k1', by: null, locked: true });
    assert.equal(covered(), true);
    assert.equal(sent.length, 0);
    fromOtherTab({ key: 'k2', by: 'm2', locked: false }); // a later sign-in on this device
    assert.equal(covered(), true);
    fromOtherTab({ key: 'k2', by: 'm1', locked: false }); // also of the same member
    assert.equal(covered(), true);
    fromOtherTab({ key: 'k1', by: 'm1', locked: false });
    assert.equal(covered(), false);
});

test('any answer 423 with the header covers the tab, one sent before the last unlock does not', async () => {
    open();
    answer = () => new Response('', { status: 423 });
    await window.fetch('/admin/x');
    assert.equal(covered(), false);

    let late;
    answer = () => new Promise((done) => (late = () => done(locked423())));
    const old = window.fetch('/admin/slow');
    answer = () => locked423();
    await window.fetch('/admin/x');
    assert.equal(covered(), true);
    fromOtherTab({ key: 'k1', by: 'm1', locked: false });
    assert.equal(covered(), false);
    late();
    await old;
    assert.equal(covered(), false);

    // an upload: an XMLHttpRequest
    window.bsSessionTouch({ status: 423, getResponseHeader: (name) => (name === HEADER ? '1' : null) });
    assert.equal(covered(), true);
    assert.equal(refused({ status: 200 }), false);
});

test('Livewire opens no box of its own for a locked answer', () => {
    open();
    const held = (status, header) => {
        let prevented = false;
        const errors = [];
        handlers.requests.forEach((fn) => fn({ request: { messages: [] }, onResponse() {}, onError: (run) => errors.push(run) }));
        errors.forEach((run) => run({ response: { status, headers: { get: (name) => (name === HEADER ? header : null) } }, body: '', preventDefault: () => (prevented = true) }));

        return prevented;
    };
    assert.equal(held(423, '1'), true);
    assert.equal(held(423, null), false);
    assert.equal(held(500, null), false);
    assert.deepEqual(moves, []);

    // a sign-in page opened before the lock has no box: the server gives it one
    box.destroy();
    assert.equal(held(500, null), false);
    assert.equal(held(423, null), false);
    assert.deepEqual(moves, []);
    assert.equal(held(423, '1'), true);
    assert.deepEqual(moves, ['reload']);
});

test('on the lock page a refusal goes to the admin’s own page, which says why', async () => {
    window.scrollTo(0, 0);
    open(); // the first box of a visit is the one a reload would draw
    lock();
    await settle();
    const alone = screenLock({ page: true, key: 'k1', member: 'm1', home: '/admin', lock: '/lock', unlock: '/unlock', state: '/state', password: true, app: true, words: {} });
    alone.answered(403, null);
    assert.deepEqual(moves, ['/admin']);
});

test('a page restored by Back is covered while locked, and stays so after a sign-out and another sign-in', () => {
    open();
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', by: null, locked: true }));
    restored();
    assert.equal(covered(), true);
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k9', by: 'm2', locked: false }));
    restored();
    assert.equal(covered(), true);
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', by: 'm1', locked: false }));
    restored();
    assert.equal(covered(), false);
});

test('a page drawn before the server knew is covered and the lock sent; one of a new session is not', async () => {
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', by: null, locked: true }));
    open();
    assert.equal(covered(), true);
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock']);
    fromOtherTab({ key: 'k1', by: 'm1', locked: false });

    box.destroy();
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', by: null, locked: true }));
    open({ key: 'k2', member: 'm2' });
    assert.equal(covered(), false);
    assert.deepEqual(mark(), { key: 'k2', by: null, locked: false, opened: 0 });
});

test('the box of the page that comes under the cover takes it over', () => {
    open();
    fromOtherTab({ key: 'k1', by: null, locked: true });
    box.destroy();
    dialog.close?.();
    dialog.removeAttribute('open');
    document.documentElement.removeAttribute('data-bs-covered');
    open();
    assert.equal(covered(), true);
    assert.equal(dialog.open, true);
});

test('no key or focus gets past the box: Esc does nothing, Tab goes round inside', () => {
    open();
    const heard = [];
    ['keydown', 'focusin', 'click'].forEach((type) => document.addEventListener(type, () => heard.push(type)));
    lock();
    heard.length = 0;
    const press = (key, shiftKey = false) => {
        const event = new window.KeyboardEvent('keydown', { key, shiftKey, bubbles: true, cancelable: true });
        document.activeElement.dispatchEvent(event);

        return event.defaultPrevented;
    };
    assert.equal(press('Escape'), true);
    assert.equal(covered(), true);
    press('Tab');
    assert.equal(document.activeElement, $('go'));
    press('Tab');
    press('Tab');
    assert.equal(document.activeElement, $('pw'));
    press('Tab', true);
    assert.equal(document.activeElement, $('out'));
    $('text').focus();
    assert.equal(dialog.contains(document.activeElement), true);
    $('go').click();
    assert.deepEqual(heard, []);
    dialog.setAttribute('aria-hidden', 'true');

    return new Promise((done) => setTimeout(done)).then(() => assert.equal(dialog.hasAttribute('aria-hidden'), false));
});

test('says what is wrong: empty, wrong, too often, offline, and what the server did not answer', async () => {
    open();
    lock();
    await settle();
    await box.unlock();
    assert.equal(box.message, 'pw?');
    box.other();
    box.value = '12 34';
    await box.unlock();
    assert.equal(box.message, 'code?');
    assert.equal(sent.length, 1, 'neither was sent');

    answer = () => json({ result: 'wrong' });
    box.value = '123 456';
    await box.unlock();
    assert.deepEqual(sent.at(-1).body, { member: 'm1', way: 'code', value: '123456' });
    assert.equal(box.message, 'code!');
    online = false;
    const net = window.bsNetOff;
    window.bsNetOff = () => true;
    answer = () => { throw new TypeError('no answer'); };
    await box.unlock();
    assert.equal(box.message, 'offline');
    window.bsNetOff = net;
    await box.unlock();
    assert.equal(box.message, 'failed', 'only the browser says offline');
    answer = () => json({ result: 'wrong' });
    await box.unlock();
    assert.equal(box.message, 'code!', 'the browser says offline, the server answers: the unlock was sent');
    online = true;
    answer = () => new Response('<h1>fault</h1>', { status: 500 });
    await box.unlock();
    assert.equal(box.message, 'failed');
    answer = () => { throw new TypeError('no answer'); };
    await box.unlock();
    assert.equal(box.message, 'failed', 'the line is there');
    answer = () => json({ result: 'throttled', seconds: 1 });
    await box.unlock();
    assert.equal(box.message, 'wait 1 s');
    assert.equal(box.off, true);
    // a real countdown of 1 s, looked at once a second: a look a moment too early leaves the end to the next one
    for (let i = 0; box.off && i < 100; i++) { await new Promise((done) => setTimeout(done, 100)); }
    assert.equal(box.off, false);
    answer = () => json({ result: 'no_two_factor' });
    await box.unlock();
    assert.equal(box.hasApp, false);
    assert.equal(box.byCode, false);
});

test('signing out asks first only when this device keeps text, and leaves the lock kept', () => {
    open({ password: false, app: false });
    let out = 0;
    $('form').requestSubmit = () => (out += 1);
    lock();
    window.localStorage.setItem('bs-entry-kept:1', '{}');
    box.unlock(); // «Đăng nhập lại»
    assert.equal(box.wipe, true);
    assert.equal(out, 0);
    box.stay();
    assert.equal(box.wipe, false);
    window.localStorage.removeItem('bs-entry-kept:1');
    box.leave();
    assert.equal(out, 1);
    assert.equal(mark().locked, true);
    assert.equal(covered(), true);
});

// ── a page left while covered ──

test('a page left while covered and brought back after the unlock is open and usable, and «Mở khóa» never stays busy', async () => {
    dialog.setAttribute('open', '');
    document.documentElement.setAttribute('data-bs-covered', '');
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', by: 'm1', locked: false, opened: 1 }));
    open();
    assert.equal(dialog.hasAttribute('open'), false);
    assert.equal(covered(), false);
    box.value = 'right';
    await box.unlock();
    assert.equal(box.state, '');
    assert.equal(sent.length, 0);
});

test('a page brought back while still covered opens its box again as a modal one', () => {
    const modal = [];
    dialog.showModal = () => { modal.push(dialog.open); dialog.setAttribute('open', ''); };
    try {
        open();
        fromOtherTab({ key: 'k1', by: null, locked: true });
        box.destroy();
        open(); // its box is drawn open
        assert.deepEqual(modal, [false, false]);
        assert.equal(covered(), true);
        fromOtherTab({ key: 'k1', by: 'm1', locked: false });
    } finally {
        delete dialog.showModal;
    }
});

// ── answers behind the cover ──

test('an answer 423 in a covered tab moves no focus and writes nothing', async () => {
    open();
    lock();
    await settle();
    $('out').focus();
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', by: 'm1', locked: false, opened: 1 })); // the other tab's unlock, its event on the way
    answer = () => locked423();
    await window.fetch('/admin/poll');
    assert.equal(document.activeElement, $('out'));
    assert.equal(mark().locked, false);
    window.dispatchEvent(new window.StorageEvent('storage', { key: MARK }));
    assert.equal(covered(), false);
});

test('a late 423 to a request sent before another tab unlocked covers nothing; a later one covers', async () => {
    open(); // this tab never knew of the lock
    let late;
    answer = () => new Promise((done) => (late = () => done(locked423())));
    const old = window.fetch('/admin/slow');
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    late();
    window.bsSessionTouch(await old); // handed on by the script that asked
    assert.equal(covered(), false);
    assert.equal(mark().locked, false);
    answer = () => locked423();
    await window.fetch('/admin/x');
    assert.equal(covered(), true);
    assert.deepEqual(mark(), { key: 'k1', by: null, locked: true, opened: 1 });
});

test('the same for an upload, which is no fetch', () => {
    open();
    const xhr = new window.XMLHttpRequest();
    xhr.send();
    Object.defineProperty(xhr, 'status', { value: 423 });
    xhr.getResponseHeader = (name) => (name === HEADER ? '1' : null);
    fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
    window.bsSessionTouch(xhr);
    assert.equal(covered(), false);
});

test('a lock request the server did not take is sent again after a while, and no more once unlocked', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    window.setTimeout = globalThis.setTimeout;
    window.clearTimeout = globalThis.clearTimeout;
    try {
        open();
        answer = () => new Response('', { status: 500 });
        lock();
        await settle();
        assert.equal(sent.length, 1);
        t.mock.timers.tick(RETRY_MS - 1);
        await settle();
        assert.equal(sent.length, 1);
        t.mock.timers.tick(1);
        await settle();
        assert.equal(sent.length, 2);
        fromOtherTab({ key: 'k1', by: 'm1', locked: false, opened: 1 });
        t.mock.timers.tick(RETRY_MS * 2);
        await settle();
        assert.equal(sent.length, 2);
    } finally {
        window.setTimeout = timers[0];
        window.clearTimeout = timers[1];
    }
});

// ── the session's clock, and pages that must be loaded again ──

test('a refusal of a locked session does not count as activity', () => {
    let seen = 0;
    const count = () => (seen += 1);
    document.addEventListener('bs-session-activity', count);
    const guard = Object.assign(sessionGuard({ ping: '/ping', lifetime: 600, words: {} }), { $watch() {} });
    guard.init();
    seen = 0;
    window.bsSessionTouch({ status: 423 });
    assert.equal(seen, 0);
    window.bsSessionTouch({ status: 200 });
    assert.equal(seen, 1);
    guard.destroy();
    document.removeEventListener('bs-session-activity', count);
});

test('an unlock of a session that ended goes to the notice of it, another refusal loads the page again', async () => {
    open();
    lock();
    await settle();
    live = { signedIn: true, token: 'another member’s' };
    for (const [status, way] of [[401, 'assign'], [419, 'assign'], [403, 'reload'], [423, 'reload']]) {
        moves.length = 0;
        answer = () => new Response('', { status });
        Object.assign(box, { state: '', value: 'right' });
        await box.unlock();
        assert.deepEqual(moves, [way === 'assign' ? '/admin/session-expired?to=%2Fadmin%2Fcontent' : 'reload'], String(status));
        assert.equal(covered(), true);
    }
    for (const status of [408, 429, 503]) {
        moves.length = 0;
        answer = () => new Response('', { status });
        Object.assign(box, { state: '', value: 'right' });
        await box.unlock();
        assert.deepEqual([moves.length, box.state], [0, 'failed'], String(status));
    }
});

test('a lock page shown by wire:navigate asks the server for the page itself', () => {
    open({ page: true });
    assert.deepEqual(moves, ['reload']);
    assert.equal(covered(), true);
    assert.equal(sent.length, 0);
    arrived();
});

test('a page without the box is loaded again while the tab is covered, and left alone otherwise', () => {
    document.dispatchEvent(new window.Event('livewire:navigated'));
    assert.deepEqual(moves, []);
    open();
    fromOtherTab({ key: 'k1', by: null, locked: true });
    box.destroy();
    document.dispatchEvent(new window.Event('livewire:navigated'));
    assert.deepEqual(moves, ['reload']);
    restored(); // left before that page was there, and shown again by Back
    assert.deepEqual(moves, ['reload', 'reload']);
    open();
});

test('a restored page of another session is hidden and loaded again', async () => {
    open();
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k2', by: 'm2', locked: false }));
    restored();
    assert.deepEqual(moves, ['reload']);
    assert.equal(covered(), true);
    box.destroy();
    open(); // a page kept by Livewire, drawn before the one asked for is there
    assert.deepEqual(moves, ['reload', 'reload']);
    assert.equal(covered(), true);
    assert.equal(mark().key, 'k2');
    box.destroy(); // and one without the box, whose own attributes wire:navigate puts in place
    document.documentElement.removeAttribute('data-bs-covered');
    await settle();
    assert.equal(covered(), true);
    document.dispatchEvent(new window.Event('livewire:navigated'));
    assert.deepEqual(moves, ['reload', 'reload', 'reload']);
    arrived();
});

test('the style hides everything but the box while covered, and keeps it off the paper', () => {
    const css = readFileSync(new URL('../../resources/css/admin-screen-lock.css', import.meta.url), 'utf8');
    assert.match(css, /html\[data-bs-covered\] \{[^}]*& body > :not\(\[data-lock-cover\]\) \{\s*visibility: hidden !important;/);
    assert.match(css, /@media print \{\s*html\[data-bs-covered\] body > :not\(\[data-lock-cover\]\) \{\s*display: none !important;/);
    assert.match(readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8'), /@import '\.\/admin-screen-lock\.css'/);
});

test('what the page builder tells of its preview counts as use', () => {
    const own = window.bsScreenUsed;
    let told = 0;
    window.bsScreenUsed = () => (told += 1);
    window.bsPersonActed();
    window.bsScreenUsed = own;
    assert.equal(told, 1);
});
