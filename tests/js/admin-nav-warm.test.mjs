// The side menu's hover warm-up (resources/js/admin-nav-warm.js): a page fetched on hover is handed to
// Livewire only while fresh and only when no write was sent since it was asked for.
// `node --test tests/js/admin-nav-warm.test.mjs`.
import assert from 'node:assert/strict';
import { afterEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!doctype html><html><body>
  <aside>
    <a id="list" href="/admin/content?section=posts" wire:navigate data-nav-warm><span class="sidebar-label">Danh sách</span></a>
    <a id="media" href="/admin/media" wire:navigate data-nav-warm>Thư viện</a>
    <a id="here" href="/admin/content/01ABC/edit" wire:navigate data-nav-warm>Trang này</a>
    <a id="plain" href="/admin/users" wire:navigate>Không làm nóng</a>
  </aside>
  <form id="classic" method="post" action="/admin/x"></form>
  <form id="search" action="/admin/search"></form>
</body></html>`, { url: 'https://a.test/admin/content/01ABC/edit' });
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
globalThis.location = window.location;
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

// The network: every request waits until the test answers it.
const calls = [];
function network(input, init) {
    let settle;
    const promise = new Promise((resolve, reject) => {
        settle = { resolve, reject };
    });
    calls.push({ input, init, promise, ...settle });
    return promise;
}
window.fetch = network;

// XHR sends are recorded, never sent.
const xhrs = [];
class FakeXHR extends window.EventTarget {
    open(method, url) {
        if (method === 'bad method') {
            throw new window.DOMException('bad method', 'SyntaxError');
        }
        this.url = url;
    }
    send() {
        if (this.refuse) {
            throw new window.DOMException('not opened', 'InvalidStateError');
        }
        xhrs.push(this);
    }
}
window.XMLHttpRequest = FakeXHR;

mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 1_000_000 });
const { FRESH_MS, WARM_DELAY_MS } = await import('../../resources/js/admin-nav-warm.js');
const doc = window.document;
const $ = (id) => doc.getElementById(id);
const NAV = { headers: { 'X-Livewire-Navigate': '1' } };

// a server answer; `body.cancelled` tells whether its body was cancelled
function response(url, { status = 200, body = '<html>page</html>', skip = false } = {}) {
    const headers = new window.Headers({ 'Content-Security-Policy': "script-src 'nonce-abc'" });
    if (skip) {
        headers.set('X-Bs-Nav-Warm', 'skip');
    }
    const stream = { cancelled: 0, cancel: async () => { stream.cancelled += 1; } };
    return { ok: status >= 200 && status < 300, status, url, headers, body: stream, text: async () => body };
}

function hover(el, ms = WARM_DELAY_MS) {
    el.dispatchEvent(new window.MouseEvent('mouseover', { bubbles: true, relatedTarget: doc.body }));
    mock.timers.tick(ms);
}

function leave(el) {
    el.dispatchEvent(new window.MouseEvent('mouseout', { bubbles: true, relatedTarget: doc.body }));
}

// Livewire's navigate request for a page, as sendNavigateRequest sends it
function livewire(uri) {
    return window.fetch(uri, { ...NAV, signal: new AbortController().signal });
}

const turn = () => new Promise((r) => setImmediate(r));

afterEach(() => {
    leave($('list'));
    leave($('media'));
    // whatever a test kept is too old for the next one
    mock.timers.tick(FRESH_MS);
    calls.length = 0;
    xhrs.length = 0;
});

test('a hover of 60 ms asks for the page once, the way Livewire asks', () => {
    hover($('list'), WARM_DELAY_MS - 1);
    assert.equal(calls.length, 0, 'nothing before the delay');
    mock.timers.tick(1);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].input, '/admin/content?section=posts');
    assert.equal(new window.Headers(calls[0].init.headers).get('X-Livewire-Navigate'), '1');
    assert.equal(new window.Headers(calls[0].init.headers).get('X-Bs-Nav-Warm'), '1', 'the server knows it is a warm-up');

    // the pointer moves about inside the link and comes back: still one request
    for (let i = 0; i < 5; i++) {
        leave($('list'));
        hover($('list'));
        $('list').querySelector('span').dispatchEvent(new window.MouseEvent('mouseover', { bubbles: true, relatedTarget: $('list') }));
        mock.timers.tick(WARM_DELAY_MS);
    }
    assert.equal(calls.length, 1, 'one request per page while its answer is fresh');
});

test('leaving before the delay, a link without the mark, and the page being shown ask for nothing', () => {
    hover($('list'), WARM_DELAY_MS - 10);
    leave($('list'));
    mock.timers.tick(100);
    hover($('plain'));
    hover($('here'));
    assert.equal(calls.length, 0);
});

test('keyboard focus warms the page too', () => {
    $('media').dispatchEvent(new window.FocusEvent('focusin', { bubbles: true }));
    mock.timers.tick(WARM_DELAY_MS);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].input, '/admin/media');
});

test('a fresh answer is handed to Livewire as it came: url after redirects, status, headers, body; once', async () => {
    hover($('list'));
    const sent = response('https://a.test/admin/content?section=posts&page=1');
    calls[0].resolve(sent);
    await turn();
    mock.timers.tick(2000);

    const got = await livewire('/admin/content?section=posts#top');
    assert.equal(calls.length, 1, 'no second trip to the server');
    assert.equal(got, sent);
    assert.equal(got.url, 'https://a.test/admin/content?section=posts&page=1');
    assert.equal(got.status, 200);
    assert.equal(got.headers.get('Content-Security-Policy'), "script-src 'nonce-abc'");
    assert.equal(await got.text(), '<html>page</html>');

    const again = livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2, 'used once: the next request goes to the server');
    calls[1].resolve(response('https://a.test/admin/content?section=posts'));
    await again;
});

test('Livewire asking while the warm request is still on its way waits for it, no second request', async () => {
    hover($('list'));
    const pending = livewire('/admin/content?section=posts');
    assert.equal(calls.length, 1);
    const sent = response('https://a.test/admin/content?section=posts');
    calls[0].resolve(sent);
    assert.equal(await pending, sent);
});

test('after FRESH_MS the kept answer is not used', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    mock.timers.tick(FRESH_MS - WARM_DELAY_MS - 1);
    // still fresh one millisecond before the limit (counted from when it was asked for)
    hover($('media'));
    calls[1].resolve(response('https://a.test/admin/media'));
    await turn();
    mock.timers.tick(FRESH_MS - 1 - WARM_DELAY_MS);
    const fresh = livewire('/admin/media');
    assert.equal(calls.length, 2, 'the media page, asked for FRESH_MS - 1 ago, is used');
    await fresh;

    mock.timers.tick(WARM_DELAY_MS + 1);
    const late = livewire('/admin/content?section=posts');
    assert.equal(calls.length, 3, 'the list, asked for FRESH_MS ago, goes to the server');
    calls[2].resolve(response('https://a.test/admin/content?section=posts'));
    await late;
});

test('the age limit is checked when Livewire asks, not only by timers', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    // the clock moves past the limit without the timers firing
    const realNow = Date.now();
    mock.timers.setTime(realNow + FRESH_MS);
    const late = livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2, 'too old: asked again');
    calls[1].resolve(response('https://a.test/admin/content?section=posts'));
    await late;
});

test('a save after the hover: the list goes to the server (Livewire update, finished)', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();

    const save = window.fetch('/livewire/update', { method: 'POST', body: '{}' });
    calls[1].resolve(response('https://a.test/livewire/update'));
    await save;
    await turn();

    const got = livewire('/admin/content?section=posts');
    assert.equal(calls.length, 3, 'the list is asked for again after the save');
    calls[2].resolve(response('https://a.test/admin/content?section=posts'));
    await got;
});

test('a save still on its way: nothing kept is used, and no warm-up starts', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    const save = window.fetch(new Request('https://a.test/livewire/update', { method: 'POST' }));
    assert.equal(calls.length, 2);

    leave($('media'));
    hover($('media'));
    assert.equal(calls.length, 2, 'no warm-up while a write is on its way');

    livewire('/admin/content?section=posts');
    assert.equal(calls.length, 3, 'the list goes to the server while the save is on its way');
    calls[1].resolve(response('https://a.test/livewire/update'));
    await save;
});

test('a hover during a save asks for nothing; the hover after it does', async () => {
    const save = window.fetch('/livewire/update', { method: 'POST' });
    calls[0].resolve(response('https://a.test/livewire/update'));
    // the hover starts in the same turn the save is sent: it is refused while the save is on its way
    hover($('list'));
    assert.equal(calls.length, 1);
    await save;
    await turn();
    // what a warm-up sent during the save would have kept must not be used now
    livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2, 'the list goes to the server');
    calls[1].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    leave($('list'));
    hover($('list'));
    assert.equal(calls.length, 3, 'after the save the hover asks again');
});

test('a save that failed still drops what was kept', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    const save = window.fetch('/livewire/update', { method: 'POST' });
    calls[1].reject(new TypeError('Failed to fetch'));
    await assert.rejects(save);
    await turn();
    livewire('/admin/content?section=posts');
    assert.equal(calls.length, 3);
});

test('an XHR upload and a classic form post count as writes; a GET form does not', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    const xhr = new window.XMLHttpRequest();
    xhr.open('post', '/admin/media/upload');
    xhr.send();
    livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2, 'dropped by the XHR upload');
    xhr.dispatchEvent(new window.Event('loadend'));

    leave($('media'));
    hover($('media'));
    calls[2].resolve(response('https://a.test/admin/media'));
    await turn();
    $('search').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    livewire('/admin/media');
    assert.equal(calls.length, 3, 'a GET form leaves it');

    leave($('media'));
    hover($('media'));
    calls[3].resolve(response('https://a.test/admin/media'));
    await turn();
    $('classic').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    livewire('/admin/media');
    assert.equal(calls.length, 5, 'a POST form drops it');
});

test('a failed warm request is never handed over: Livewire asks the server', async () => {
    hover($('list'));
    calls[0].reject(new TypeError('Failed to fetch'));
    await turn();
    livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2);

    // failing while Livewire waits on it: Livewire's request goes out again and gets the server's answer
    leave($('media'));
    hover($('media'));
    const pending = livewire('/admin/media');
    assert.equal(calls.length, 3);
    calls[2].reject(new TypeError('Failed to fetch'));
    await turn();
    assert.equal(calls.length, 4, 'asked again');
    const real = response('https://a.test/admin/media');
    calls[3].resolve(real);
    assert.equal(await pending, real);
});

test('a refused warm answer (not 2xx) is not handed over', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts', { status: 500 }));
    await turn();
    livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2);

    // refused while Livewire waits on it: asked again, the server's new answer is used
    leave($('media'));
    hover($('media'));
    const pending = livewire('/admin/media');
    assert.equal(calls.length, 3);
    calls[2].resolve(response('https://a.test/admin/media', { status: 503 }));
    await turn();
    assert.equal(calls.length, 4, 'asked again');
    const real = response('https://a.test/admin/media');
    calls[3].resolve(real);
    assert.equal(await pending, real);
});

test('a Livewire request that passes through cancels a hover still waiting for its delay', () => {
    hover($('list'), 10);
    livewire('/admin/content?section=posts');
    mock.timers.tick(WARM_DELAY_MS);
    assert.equal(calls.length, 1, 'only the press request, no warm-up after it');
});

test('other GET requests pass through untouched and are not writes', async () => {
    hover($('list'));
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    window.fetch('/admin/search?q=a', { headers: { Accept: 'application/json' } });
    assert.equal(calls.length, 2);
    await livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2, 'the kept list is still used');
});

test('an answer the server marked skip (a flashed message kept for the next page) is never handed over', async () => {
    hover($('list'));
    const skipped = response('https://a.test/admin/content?section=posts', { skip: true });
    calls[0].resolve(skipped);
    await turn();
    livewire('/admin/content?section=posts');
    assert.equal(calls.length, 2, 'the page the user opens comes from the server, with its message');
    assert.equal(skipped.body.cancelled, 1, 'its body is not downloaded');
    assert.equal(new window.Headers(calls[1].init.headers).has('X-Bs-Nav-Warm'), false, "Livewire's own request is not a warm-up");

    // marked skip while Livewire waits on it: Livewire's request goes to the server
    leave($('media'));
    hover($('media'));
    const pending = livewire('/admin/media');
    assert.equal(calls.length, 3);
    calls[2].resolve(response('https://a.test/admin/media', { skip: true }));
    await turn();
    assert.equal(calls.length, 4, 'asked again');
    const real = response('https://a.test/admin/media');
    calls[3].resolve(real);
    assert.equal(await pending, real);
});

test('an unused answer is forgotten FRESH_MS after it was asked for, its body cancelled; a used one is left alone', async () => {
    hover($('list'));
    const unused = response('https://a.test/admin/content?section=posts');
    calls[0].resolve(unused);
    hover($('media'));
    const used = response('https://a.test/admin/media');
    calls[1].resolve(used);
    await turn();
    assert.equal(await livewire('/admin/media'), used);

    mock.timers.tick(FRESH_MS - WARM_DELAY_MS - 1);
    await turn();
    assert.equal(unused.body.cancelled, 0, 'kept while fresh');
    mock.timers.tick(1);
    await turn();
    assert.equal(unused.body.cancelled, 1, 'dropped by its timer, without anyone asking');
    assert.equal(used.body.cancelled, 0, 'the answer Livewire took is never cancelled');
});

test('an answer dropped by a save has its body cancelled', async () => {
    hover($('list'));
    const kept = response('https://a.test/admin/content?section=posts');
    calls[0].resolve(kept);
    await turn();
    const save = window.fetch('/livewire/update', { method: 'POST' });
    calls[1].resolve(response('https://a.test/livewire/update'));
    await save;
    livewire('/admin/content?section=posts');
    await turn();
    assert.equal(kept.body.cancelled, 1);
});

test('a save that starts after the warm request is sent and ends before it returns: the list goes to the server', async () => {
    hover($('list'));
    assert.equal(calls.length, 1, 'warm request sent');
    const save = window.fetch('/livewire/update', { method: 'POST', body: '{}' });
    calls[1].resolve(response('https://a.test/livewire/update'));
    await save;
    await turn();
    // the warm answer arrives after the save ended: it may show the list from before the save
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    await turn();
    const got = livewire('/admin/content?section=posts');
    assert.equal(calls.length, 3, 'a second trip to the server');
    calls[2].resolve(response('https://a.test/admin/content?section=posts'));
    await got;
});

test('an XHR write whose send() throws is not left counted', () => {
    const xhr = new window.XMLHttpRequest();
    xhr.open('post', '/admin/media/upload');
    xhr.refuse = true;
    assert.throws(() => xhr.send(), { name: 'InvalidStateError' });
    hover($('list'));
    assert.equal(calls.length, 1, 'no write on its way: the hover warms');
});

test('an XHR write stopped by open() ends there; a reused XHR counts each send once', () => {
    const xhr = new window.XMLHttpRequest();
    xhr.open('post', '/admin/media/upload');
    xhr.send();
    // open() on a request on its way stops it, and no loadend comes
    xhr.open('get', '/admin/media/list');
    hover($('list'));
    assert.equal(calls.length, 1, 'the stopped write no longer counts');
    leave($('list'));

    xhr.open('post', '/admin/media/upload');
    xhr.send();
    hover($('media'));
    assert.equal(calls.length, 1, 'the new send is on its way: no warm-up');
    xhr.dispatchEvent(new window.Event('loadend'));
    // a late loadend for the same send (or open() after it ended) does not count twice
    xhr.dispatchEvent(new window.Event('loadend'));
    xhr.open('post', '/admin/media/upload');
    xhr.send();
    xhr.dispatchEvent(new window.Event('loadend'));
    leave($('media'));
    hover($('media'));
    assert.equal(calls.length, 2, 'every write ended: the hover warms');
    const again = new window.XMLHttpRequest();
    again.open('post', '/admin/media/upload');
    again.send();
    leave($('media'));
    mock.timers.tick(FRESH_MS);
    hover($('media'));
    assert.equal(calls.length, 2, 'the count is exact, not below zero: a write on its way still blocks');
    again.dispatchEvent(new window.Event('loadend'));
});

test('a failed answer Livewire took does not drop the newer one kept for the same page', async () => {
    hover($('list'));
    const pending = livewire('/admin/content?section=posts');
    // the pointer comes back while Livewire waits: a new warm request for the same page
    leave($('list'));
    hover($('list'));
    assert.equal(calls.length, 2);
    calls[0].reject(new TypeError('Failed to fetch'));
    await turn();
    assert.equal(calls.length, 3, "Livewire's request goes to the server");
    calls[2].resolve(response('https://a.test/admin/content?section=posts'));
    await pending;
    const newer = response('https://a.test/admin/content?section=posts');
    calls[1].resolve(newer);
    await turn();
    assert.equal(await livewire('/admin/content?section=posts'), newer, 'the newer answer is still kept');
    assert.equal(calls.length, 3);
    assert.equal(newer.body.cancelled, 0);
});

test('an open() that throws leaves an XHR write on its way still counted', () => {
    const xhr = new window.XMLHttpRequest();
    xhr.open('post', '/admin/media/upload');
    xhr.send();
    assert.throws(() => xhr.open('bad method', '/x'), { name: 'SyntaxError' });
    hover($('list'));
    assert.equal(calls.length, 0, 'the write is still on its way: no warm-up');
    leave($('list'));
    xhr.dispatchEvent(new window.Event('loadend'));
    hover($('list'));
    assert.equal(calls.length, 1, 'the write ended: the hover warms');
});

test('a finger on a marked link asks for the page at once, and the click that follows uses it', async () => {
    // the finger lands on the link's label, inside the link
    $('list').firstElementChild.dispatchEvent(new window.Event('touchstart', { bubbles: true }));
    assert.equal(calls.length, 1, 'asked for while the finger is down, with no hover delay');
    // the mouse events a touch screen sends after the finger lifts ask for nothing more
    hover($('list'));
    assert.equal(calls.length, 1, 'one request per page');
    const got = livewire('/admin/content?section=posts');
    calls[0].resolve(response('https://a.test/admin/content?section=posts'));
    assert.equal((await got).url, 'https://a.test/admin/content?section=posts');
    assert.equal(calls.length, 1, 'the click used the kept answer');
});

test('a touch outside a marked link asks for nothing', () => {
    doc.body.dispatchEvent(new window.Event('touchstart', { bubbles: true }));
    assert.equal(calls.length, 0);
});

test('every warm answer, used or not, is handed to the session dialog (admin-session.js decides what counts)', async () => {
    const handed = [];
    window.bsSessionTouch = (res) => handed.push(res);
    try {
        hover($('list'));
        const page = response('https://a.test/admin/content?section=posts');
        calls[0].resolve(page);
        await turn();
        leave($('list'));
        mock.timers.tick(FRESH_MS);
        hover($('media'));
        const refused = response('https://a.test/admin/media', { status: 500 });
        calls[1].resolve(refused);
        await turn();
        assert.deepEqual(handed, [page, refused]);
    } finally {
        delete window.bsSessionTouch;
    }
});
