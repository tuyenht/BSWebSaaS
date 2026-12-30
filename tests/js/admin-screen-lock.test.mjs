// The browser's half of «Khóa màn hình» (resources/js/admin-screen-lock.js) without a browser: the cover comes before
// the request, a lost request is sent again, every way the lock is learnt covers the tab, and only the right unlock
// opens it. `node --test tests/js/admin-screen-lock.test.mjs`.
import assert from 'node:assert/strict';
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
let answer = () => new Response(null, { status: 204 });
window.fetch = async (url, options) => {
    sent.push({ url, body: options?.body ? JSON.parse(options.body) : null, covered: document.documentElement.hasAttribute('data-bs-covered') });

    return answer(url);
};
const handlers = {};
window.Alpine = { data() {} };
window.Livewire = { hook() {}, interceptRequest: (fn) => (handlers.requests ??= []).push(fn) };

const { HEADER, MARK, lock, refused, screenLock } = await import('../../resources/js/admin-screen-lock.js');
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
        page: false, key: 'k1', lock: '/lock', unlock: '/unlock', password: true, app: true,
        words: { missing: 'pw?', wrong: 'pw!', codeMissing: 'code?', codeWrong: 'code!', throttled: 'wait :seconds s', offline: 'offline' }, ...config,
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
const restored = () => window.dispatchEvent(Object.assign(new window.Event('pageshow'), { persisted: true }));

beforeEach(() => {
    online = true;
    sent.length = 0;
    answer = () => new Response(null, { status: 204 });
    window.localStorage.clear();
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

test('covers first, then tells the server, and gives the focus and the text back on unlocking', async () => {
    open();
    $('text').focus();
    window.scrollTo(0, 200);
    lock();
    window.scrollTo(0, 0); // the browser may move a page it hides
    assert.equal(covered(), true);
    assert.equal(dialog.open, true);
    assert.equal(document.activeElement, $('pw'));
    assert.deepEqual(mark(), { key: 'k1', locked: true });
    await settle();
    assert.deepEqual(sent, [{ url: '/lock', body: {}, covered: true }]);

    answer = () => json({ result: 'confirmed' }, 200);
    box.value = 'right ';
    await box.unlock();
    assert.deepEqual(sent.at(-1).body, { way: 'password', value: 'right ' });
    assert.equal(covered(), false);
    assert.equal(dialog.open, false);
    assert.equal(document.activeElement, $('text'));
    assert.equal(window.scrollY, 200);
    assert.equal($('text').value, 'typed');
    assert.equal(box.value, '');
    assert.deepEqual(mark(), { key: 'k1', locked: false });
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
    fromOtherTab({ key: 'k1', locked: true });
    assert.equal(covered(), true);
    assert.equal(sent.length, 0);
    fromOtherTab({ key: 'k2', locked: false }); // a later sign-in on this device
    assert.equal(covered(), true);
    fromOtherTab({ key: 'k1', locked: false });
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
    fromOtherTab({ key: 'k1', locked: false });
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
});

test('a page restored by Back is covered while locked, and stays so after a sign-out and another sign-in', () => {
    open();
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', locked: true }));
    restored();
    assert.equal(covered(), true);
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k9', locked: false }));
    restored();
    assert.equal(covered(), true);
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', locked: false }));
    restored();
    assert.equal(covered(), false);
});

test('a page drawn before the server knew is covered and the lock sent; one of a new session is not', async () => {
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', locked: true }));
    open();
    assert.equal(covered(), true);
    await settle();
    assert.deepEqual(sent.map((one) => one.url), ['/lock']);
    fromOtherTab({ key: 'k1', locked: false });

    box.destroy();
    window.localStorage.setItem(MARK, JSON.stringify({ key: 'k1', locked: true }));
    open({ key: 'k2' });
    assert.equal(covered(), false);
    assert.deepEqual(mark(), { key: 'k2', locked: false });
});

test('the box of the page that comes under the cover takes it over', () => {
    open();
    fromOtherTab({ key: 'k1', locked: true });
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
    assert.deepEqual(sent.at(-1).body, { way: 'code', value: '123456' });
    assert.equal(box.message, 'code!');
    online = false;
    await box.unlock();
    assert.equal(box.message, 'offline');
    online = true;
    answer = () => new Response('<h1>fault</h1>', { status: 500 });
    await box.unlock();
    assert.equal(box.message, 'offline');
    answer = () => json({ result: 'throttled', seconds: 1 });
    await box.unlock();
    assert.equal(box.message, 'wait 1 s');
    assert.equal(box.off, true);
    await new Promise((done) => setTimeout(done, 1200));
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
