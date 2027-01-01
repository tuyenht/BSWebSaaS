// «Đang mở trang…» while a wire:navigate page is on its way (resources/js/admin-nav-loading.js):
// `node --test tests/js/admin-nav-loading.test.mjs`. Livewire is a stand-in here; the same rules are checked
// with the real one in admin-nav-loading-livewire.test.mjs.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!doctype html><html><body>
  <div id="shell">
    <aside>
      <a id="posts" href="/admin/content?section=posts" wire:navigate aria-label="Tin tức"><svg></svg><span class="sidebar-label">Tin tức</span><span class="sidebar-label">3</span></a>
      <a id="logo" href="/admin" wire:navigate data-nav-title="Tổng quan" aria-label="Bảo Sơn"><img alt="Bảo Sơn"></a>
      <a id="icon" href="/admin/help" wire:navigate.hover aria-label="Trợ giúp"><svg></svg></a>
      <a id="plain" href="/admin/other">Không điều hướng</a>
    </aside>
    <p role="status" aria-live="polite" class="sr-only" data-nvb-live data-opening="Đang mở trang…" data-opening-named="Đang mở trang :name…" data-slow="Mạng chậm, vẫn đang mở trang…"></p>
    <div class="nvb-bar"></div>
    <main data-nav-area>
      <div class="nvb-veil" aria-hidden="true">
        <div class="nvb-t2" data-nvb-to></div>
        <div class="nvb-t1" role="alert" data-nvb-failed data-text="Chưa mở được trang"></div>
        <button type="button" data-nvb-retry><svg></svg><span>Thử lại</span></button>
        <button type="button" data-nvb-stay>Ở lại trang này</button>
      </div>
      <div id="session" x-data="bsSession({})"><button type="button">Tiếp tục</button></div>
      <div id="already" inert></div>
      <a id="row" href="/admin/content/01ABC/edit" wire:navigate>
        <span>Bài   viết
          mới</span>
      </a>
    </main>
  </div>
</body></html>`, { url: 'https://a.test/admin/content' });
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
globalThis.CustomEvent = window.CustomEvent;
globalThis.DOMException ??= window.DOMException;
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

// the page's own fetch, which the module watches as it loads
const pageFetch = () => new Promise(() => {});
window.fetch = pageFetch;

mock.timers.enable({ apis: ['setTimeout'] });
const { VEIL_MS, SLOW_MS, NAME_MAX, begin, end, isNavigateRequest, labelOf, navLinkOf, onNavigate, onPress, watchFetch } = await import('../../resources/js/admin-nav-loading.js');
const { guardLeave } = await import('../../resources/js/admin-leave.js');
const doc = window.document;
const $ = (id) => doc.getElementById(id);
const root = doc.documentElement;
const area = () => doc.querySelector('[data-nav-area]');
const liveText = () => doc.querySelector('[data-nvb-live]').textContent;
const nameText = () => doc.querySelector('[data-nvb-to]').textContent;

// a livewire:navigate as Livewire sends it: cancelable, from the document, bubbling to window
function navigate(href, { cached = false, prevent = false } = {}) {
    const guard = (e) => prevent && e.preventDefault();
    doc.addEventListener('livewire:navigate', guard);
    const e = new window.CustomEvent('livewire:navigate', { cancelable: true, bubbles: true, detail: { url: new window.URL(href, 'https://a.test'), history: cached, cached } });
    doc.dispatchEvent(e);
    doc.removeEventListener('livewire:navigate', guard);
    return e;
}

const state = () => root.getAttribute('data-nav-load');
const veil = () => doc.querySelector('.nvb-veil');
const alertText = () => doc.querySelector('[data-nvb-failed]').textContent;
const focused = () => doc.activeElement.getAttributeNames().find((n) => n.startsWith('data-nvb-'));
doc.querySelector('[data-nvb-retry]').id = 'retry';
doc.querySelector('[data-nvb-stay]').id = 'stay';

const visits = [];
window.Livewire = { navigate: (url) => { visits.push(url); navigate(url); } };

function offline() {
    globalThis.navigator.onLine = false;
    window.dispatchEvent(new window.Event('bs-net-off')); // admin-online.js
}

function online() {
    globalThis.navigator.onLine = true;
    window.dispatchEvent(new window.Event('online'));
}

function press(el) {
    el.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, button: 0 }));
}

function navigated() {
    doc.dispatchEvent(new window.CustomEvent('livewire:navigated', { bubbles: true }));
}

test('the board timings: bar at once, layer at 0.4 s, slow line at 8 s, no time limit', () => {
    press($('posts'));
    navigate('/admin/content?section=posts');
    assert.equal(root.getAttribute('data-nav-load'), 'busy');
    assert.equal(area().getAttribute('aria-busy'), 'true');
    assert.equal(nameText(), 'Tin tức');
    assert.equal(liveText(), '', 'nothing is read out before the layer shows');

    mock.timers.tick(VEIL_MS - 1);
    assert.equal(root.getAttribute('data-nav-load'), 'busy');
    mock.timers.tick(1);
    assert.equal(root.getAttribute('data-nav-load'), 'veil');
    assert.equal(liveText(), 'Đang mở trang Tin tức…');

    mock.timers.tick(SLOW_MS - VEIL_MS - 1);
    assert.equal(root.getAttribute('data-nav-load'), 'veil');
    mock.timers.tick(1);
    assert.equal(root.getAttribute('data-nav-load'), 'slow');
    assert.equal(liveText(), 'Mạng chậm, vẫn đang mở trang…');

    mock.timers.tick(10 * 60 * 1000);
    assert.equal(root.getAttribute('data-nav-load'), 'slow', 'never gives up on its own');
    assert.equal(area().getAttribute('aria-busy'), 'true');

    navigated();
    assert.equal(root.hasAttribute('data-nav-load'), false);
    assert.equal(area().hasAttribute('aria-busy'), false);
    assert.equal(liveText(), '');
    assert.equal(nameText(), '');
});

test('a new link mid-way starts over for the new page', () => {
    press($('posts'));
    navigate('/admin/content?section=posts');
    mock.timers.tick(VEIL_MS + 100);
    assert.equal(root.getAttribute('data-nav-load'), 'veil');

    press($('row'));
    navigate('/admin/content/01ABC/edit');
    assert.equal(root.getAttribute('data-nav-load'), 'busy', 'the layer waits its 0.4 s again');
    assert.equal(nameText(), 'Bài viết mới');
    mock.timers.tick(VEIL_MS);
    assert.equal(liveText(), 'Đang mở trang Bài viết mới…');
    // the first navigation's slow timer is gone
    mock.timers.tick(SLOW_MS - VEIL_MS - VEIL_MS - 200);
    assert.equal(root.getAttribute('data-nav-load'), 'veil');
    navigated();
});

test('a page reached without a pressed link shows no name', () => {
    press($('posts'));
    navigate('/admin/settings'); // e.g. Livewire.navigate() after a save, to another page
    assert.equal(nameText(), '');
    mock.timers.tick(VEIL_MS);
    assert.equal(liveText(), 'Đang mở trang…');
    navigated();
});

test('a navigation a leave guard stopped and a cached step back show nothing', () => {
    press($('posts'));
    const e = navigate('/admin/content?section=posts', { prevent: true });
    assert.equal(e.defaultPrevented, true);
    assert.equal(root.hasAttribute('data-nav-load'), false);

    navigate('/admin', { cached: true });
    assert.equal(root.hasAttribute('data-nav-load'), false);
});

test('going offline with nothing on its way shows nothing', () => {
    offline();
    assert.equal(root.hasAttribute('data-nav-load'), false);
    online();
});

test('the start tells the frame to close its drawer', () => {
    let closed = 0;
    const on = () => { closed += 1; };
    window.addEventListener('bs-nav-start', on);
    navigate('/admin');
    window.removeEventListener('bs-nav-start', on);
    assert.equal(closed, 1);
    end();
});

test('the page name comes from the link itself', () => {
    assert.equal(labelOf($('posts')), 'Tin tức', 'a menu row: its label, not its badge');
    assert.equal(labelOf($('logo')), 'Tổng quan', 'a logo link: the page it opens, not the brand');
    assert.equal(labelOf($('icon')), 'Trợ giúp', 'an icon link: its accessible name');
    assert.equal(labelOf($('row')), 'Bài viết mới', 'spaces folded');
    assert.equal(labelOf(null), '');

    const long = doc.createElement('a');
    long.textContent = 'x'.repeat(NAME_MAX + 20);
    const cut = labelOf(long);
    assert.equal(Array.from(cut).length, NAME_MAX);
    assert.ok(cut.endsWith('…'));
});

test('only wire:navigate links are remembered', () => {
    assert.equal(navLinkOf($('posts').querySelector('svg')), $('posts'));
    assert.equal(navLinkOf($('icon')), $('icon'), 'a modifier (wire:navigate.hover) counts');
    assert.equal(navLinkOf($('plain')), null);

    onPress({ target: $('plain') });
    press($('posts'));
    onPress({ target: $('plain') });
    navigate('/admin/content?section=posts');
    assert.equal(nameText(), 'Tin tức', 'a press elsewhere does not forget the link');
    end();
});

test('a page brought back from the browser cache is cleared', () => {
    begin('Tin tức');
    const e = new window.Event('pageshow');
    Object.defineProperty(e, 'persisted', { value: true });
    window.dispatchEvent(e);
    assert.equal(root.hasAttribute('data-nav-load'), false);
});

test('onNavigate tolerates an event with no detail', () => {
    onNavigate({ defaultPrevented: false });
    assert.equal(root.getAttribute('data-nav-load'), 'busy');
    end();
});

// A window whose fetch answers from a queue the test controls, watched as the module watches the real one.
function fakeWindow() {
    const calls = [];
    const win = {
        fetch(input, init) {
            let settle;
            const promise = new Promise((resolve, reject) => {
                settle = { resolve, reject };
            });
            calls.push({ input, init, promise, ...settle });
            return promise;
        },
    };
    watchFetch(win);
    return { win, calls };
}
const NAV = { headers: { 'X-Livewire-Navigate': '1' } };
// what is left of the current turn, then the module's one-turn wait
const settle = async () => {
    await new Promise((r) => setImmediate(r));
    mock.timers.tick(1);
};
const networkError = () => new TypeError('Failed to fetch');
const abortError = () => Object.assign(new Error('The operation was aborted.'), { name: 'AbortError' });

// Livewire's page request (sendNavigateRequest): a failure goes to its error callback, which may ask again
function livewireRequest(win, uri, onError = () => {}) {
    return (async () => {
        try {
            const response = await win.fetch(uri, NAV);
            await response.text();
        } catch (error) {
            onError(error);
        }
    })();
}

test('a page request that fails while online shows the failed card', async () => {
    const { win, calls } = fakeWindow();
    press($('posts'));
    navigate('/admin/content?section=posts');
    livewireRequest(win, '/admin/content?section=posts');
    mock.timers.tick(VEIL_MS);
    assert.equal(liveText(), 'Đang mở trang Tin tức…');

    calls[0].reject(networkError());
    await settle();
    assert.equal(state(), 'failed');
    assert.equal(alertText(), 'Chưa mở được trang');
    assert.equal(veil().hasAttribute('aria-hidden'), false, 'screen readers reach the card');
    assert.equal(area().hasAttribute('aria-busy'), false);
    assert.equal(liveText(), '', 'the alert speaks, not the status line');
    assert.ok(focused() === 'data-nvb-retry', '«Thử lại» has the focus');
    mock.timers.tick(SLOW_MS);
    assert.equal(state(), 'failed', 'the 8 s line never comes');
    navigated();
});

test('it shows before the layer\'s 0.4 s, covers the content from the keyboard and undoes it all', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/settings');
    livewireRequest(win, '/admin/settings');
    calls[0].reject(networkError());
    await settle();
    assert.equal(state(), 'failed');
    assert.equal($('row').hasAttribute('inert'), true, 'covered content is out of the Tab order');
    assert.equal($('session').hasAttribute('inert'), false, 'the session notices stay usable');
    assert.equal(veil().hasAttribute('inert'), false);
    mock.timers.tick(VEIL_MS);
    assert.equal(state(), 'failed', 'the pending 0.4 s does not put the loading layer back');

    navigated();
    assert.equal(state(), null);
    assert.equal(alertText(), '');
    assert.equal(veil().getAttribute('aria-hidden'), 'true');
    assert.equal($('row').hasAttribute('inert'), false);
    assert.equal($('already').hasAttribute('inert'), true, 'what was inert before stays so');
});

test('the page cut off on its way shows it too', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/settings');
    livewireRequest(win, '/admin/settings');
    calls[0].resolve({ text: () => Promise.reject(networkError()) });
    await settle();
    assert.equal(state(), 'failed');
    navigated();
});

test('a failed prefetch that Livewire asks again for keeps loading until that answer', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/media');
    // the prefetch fails; Livewire's fallback asks for the same page at once (prefetchHtml → whenFailed)
    livewireRequest(win, '/admin/media', () => livewireRequest(win, '/admin/media'));
    calls[0].reject(networkError());
    await settle();
    assert.equal(calls.length, 2, 'Livewire asked again');
    assert.equal(state(), 'busy', 'still on its way');

    calls[1].reject(networkError());
    await settle();
    assert.equal(state(), 'failed');
    navigated();
});

test('«Thử lại» opens the same page again as an ordinary visit, with the layer as usual', async () => {
    const { win, calls } = fakeWindow();
    press($('posts'));
    navigate('/admin/content?section=posts');
    livewireRequest(win, '/admin/content?section=posts');
    calls[0].reject(networkError());
    await settle();

    visits.length = 0;
    $('retry').querySelector('svg').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    assert.deepEqual(visits, ['https://a.test/admin/content?section=posts']);
    assert.equal(state(), 'busy');
    assert.equal(area().getAttribute('aria-busy'), 'true');
    assert.equal(nameText(), 'Tin tức');
    assert.equal(alertText(), '');
    assert.equal($('row').hasAttribute('inert'), false);
    mock.timers.tick(VEIL_MS);
    assert.equal(state(), 'veil');
    navigated();
});

test('a leave guard holds the first visit and does not ask again on «Thử lại»', async () => {
    const { win, calls } = fakeWindow();
    let asked = 0;
    let go = null;
    const off = guardLeave({ dirty: () => true, ask: (goOn) => { asked += 1; go = goOn; }, win: window, doc, navigate: (url) => window.Livewire.navigate(url) });
    press($('posts'));
    navigate('/admin/content?section=posts');
    assert.equal(state(), null, 'held');
    go();
    assert.equal(state(), 'busy');
    livewireRequest(win, '/admin/content?section=posts');
    calls[0].reject(networkError());
    await settle();
    assert.equal(state(), 'failed');
    $('retry').click();
    assert.equal(state(), 'busy');
    assert.equal(asked, 1);
    off();
    navigated();
});

async function failOn(href, link) {
    const { win, calls } = fakeWindow();
    if (link) {
        press(link);
    }
    navigate(href);
    livewireRequest(win, href);
    calls[0].reject(networkError());
    await settle();
    assert.equal(state(), 'failed');
}

test('«Ở lại trang này» clears it and gives the focus back to the link that was pressed', async () => {
    const link = $('row');
    link.getClientRects = () => [{}];
    await failOn('/admin/content/01ABC/edit', link);
    let stayed = 0;
    window.addEventListener('bs-nav-stay', () => (stayed += 1), { once: true });
    $('stay').click();
    assert.equal(stayed, 1, 'the leave guards are told');
    assert.equal(state(), null);
    assert.equal(veil().getAttribute('aria-hidden'), 'true');
    assert.ok(doc.activeElement === link);
    delete link.getClientRects;
});

test('«Ở lại trang này» goes to the content area when the link is hidden, gone or not the one', async () => {
    await failOn('/admin/content?section=posts', $('posts')); // jsdom draws nothing: no client rects
    $('stay').click();
    assert.ok(doc.activeElement === area());
    area().blur();
    assert.equal(area().hasAttribute('tabindex'), false);

    $('posts').getClientRects = () => [{}];
    press($('posts'));
    await failOn('/admin/settings'); // not the page that link opens
    $('stay').click();
    assert.ok(doc.activeElement === area());
    delete $('posts').getClientRects;
    area().blur();
});

function escape(target, { prevented = false } = {}) {
    const e = new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
    if (prevented) {
        e.preventDefault();
    }
    target.dispatchEvent(e);
}

test('Escape does what «Ở lại trang này» does, but leaves menus and dialogs their own', async () => {
    await failOn('/admin/settings');
    escape($('posts')); // in the side menu
    escape($('retry'), { prevented: true });
    const dialog = doc.createElement('div');
    dialog.setAttribute('role', 'dialog');
    $('session').append(dialog);
    escape(dialog);
    escape(doc.body); // a drawer closes on Escape wherever the focus is: one key, one thing
    assert.equal(state(), 'failed');
    dialog.remove();
    escape($('retry'));
    assert.equal(state(), null);
});

test('another link, a finished visit and a page back from the browser cache clear the failed state', async () => {
    await failOn('/admin/settings');
    press($('posts'));
    navigate('/admin/content?section=posts');
    assert.equal(state(), 'busy');
    assert.equal(alertText(), '');
    assert.equal($('row').hasAttribute('inert'), false);
    navigated();

    await failOn('/admin/settings');
    navigated();
    assert.equal(state(), null);

    await failOn('/admin/settings');
    const e = new window.Event('pageshow');
    Object.defineProperty(e, 'persisted', { value: true });
    window.dispatchEvent(e);
    assert.equal(state(), null);
    assert.equal(alertText(), '');

    // a step back from Livewire's cache, and a link a guard holds (its question is in the content area)
    for (const options of [{ cached: true }, { prevent: true }]) {
        await failOn('/admin/settings');
        navigate('/admin', options);
        assert.equal(state(), null);
        assert.equal($('row').hasAttribute('inert'), false);
    }
});

test('going offline on the way shows the card, drops the request and never navigates by itself', async () => {
    const { win, calls } = fakeWindow();
    const errors = [];
    navigate('/admin/media');
    livewireRequest(win, '/admin/media', (e) => errors.push(e.name));
    offline();
    assert.equal(state(), 'failed');
    assert.ok(focused() === 'data-nvb-retry');
    await settle();
    assert.deepEqual(errors, ['AbortError'], 'Livewire drops it quietly instead of a full page load');

    visits.length = 0;
    online();
    let answered = false;
    calls[0].resolve({ text: () => { answered = true; return Promise.resolve('<html></html>'); } });
    await settle();
    assert.equal(answered, false, 'the late answer never reaches Livewire');
    assert.deepEqual(visits, []);
    assert.equal(state(), 'failed');
    navigated();
});

test('going offline while the words are still coming drops them too', async () => {
    const { win, calls } = fakeWindow();
    const errors = [];
    navigate('/admin/media');
    livewireRequest(win, '/admin/media', (e) => errors.push(e.name));
    calls[0].resolve({ text: () => new Promise(() => {}) });
    await settle();
    offline();
    await settle();
    assert.deepEqual(errors, ['AbortError']);
    assert.equal(state(), 'failed');
    online();
    navigated();
});

test('a dropped request that fails later says nothing about the retry', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/media');
    livewireRequest(win, '/admin/media');
    offline();
    online();
    $('retry').click();
    assert.equal(state(), 'busy');
    calls[0].reject(networkError());
    await settle();
    assert.equal(state(), 'busy');
    navigated();
});

test('a link pressed while offline shows the layer, then the card when the page cannot be fetched', async () => {
    const { win, calls } = fakeWindow();
    const errors = [];
    offline();
    press($('posts'));
    navigate('/admin/content?section=posts');
    assert.equal(state(), 'busy');
    livewireRequest(win, '/admin/content?section=posts', (e) => errors.push(e.name));
    calls[0].reject(networkError());
    await settle();
    assert.deepEqual(errors, ['AbortError']);
    assert.equal(state(), 'failed');
    online();
    assert.equal(state(), 'failed');
    navigated();
});

test('a cancelled request, another page\'s prefetch and other requests leave it', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/content?section=posts');

    livewireRequest(win, '/admin/content?section=posts');
    calls[0].reject(abortError()); // a new link replaced it
    livewireRequest(win, '/admin/help'); // a hover prefetch of another link
    calls[1].reject(networkError());
    const update = win.fetch('/livewire/update', { method: 'POST' }); // not a page request
    assert.equal(update, calls[2].promise, 'handed back untouched');
    update.catch(() => {});
    calls[2].reject(networkError());
    await settle();
    assert.equal(state(), 'busy');

    livewireRequest(win, '/admin/content?section=posts');
    calls[3].resolve({ text: () => Promise.resolve('<html></html>') });
    await settle();
    assert.equal(state(), 'busy', 'an answer waits for the new page');
    navigated();
    assert.equal(state(), null);
});

test('an error page from the server is left to Livewire', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/media');
    let html = null;
    win.fetch('/admin/media', NAV).then((r) => r.text()).then((t) => { html = t; });
    calls[0].resolve({ status: 500, text: () => Promise.resolve('500') });
    await settle();
    assert.equal(html, '500');
    assert.equal(state(), 'busy');
    navigated();
});

test('another page\'s request still on its way does not hold back the failure of the page being opened', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/content?section=posts');
    livewireRequest(win, '/admin/help'); // a hover prefetch of another link, still on its way
    livewireRequest(win, '/admin/content?section=posts');
    calls[1].reject(networkError());
    await settle();
    calls[0].resolve({ text: () => Promise.resolve('<html></html>') });
    await settle();
    assert.equal(state(), 'failed');
    navigated();
});

test('a failed prefetch with nothing on its way changes nothing', async () => {
    const { win, calls } = fakeWindow();
    livewireRequest(win, '/admin/profile');
    calls[0].reject(networkError());
    await settle();
    assert.equal(root.hasAttribute('data-nav-load'), false);
});

test('only requests carrying X-Livewire-Navigate are page requests; fetch is watched once', () => {
    assert.equal(isNavigateRequest('/a', NAV), true);
    assert.equal(isNavigateRequest('/a', { headers: new Headers({ 'x-livewire-navigate': '1' }) }), true);
    assert.equal(isNavigateRequest(new Request('https://a.test/a', NAV)), true);
    assert.equal(isNavigateRequest('/a'), false);
    assert.equal(isNavigateRequest('/a', { headers: { 'X-Livewire': '1' } }), false);

    const { win } = fakeWindow();
    const once = win.fetch;
    watchFetch(win);
    assert.equal(win.fetch, once);
    watchFetch({});
});

test('the module watches the window\'s own fetch as it loads', () => {
    assert.notEqual(window.fetch, pageFetch);
    assert.equal(window.fetch.bsNavWatched, true);
});

// Livewire's press: a prefetch, and the navigation's own request as soon as that one fails
function livewirePress(win, uri, opened) {
    const get = async (onError) => {
        try {
            const response = await win.fetch(uri, NAV);
            await response.text();
            opened.push(uri);
        } catch (error) {
            onError(error);
        }
    };
    return get(() => get(() => {}));
}
const words = { status: 200, text: () => Promise.resolve('<html></html>') };

test('once the card shows no request opens a page any more, until the visitor asks for one', async () => {
    const { win, calls } = fakeWindow();
    const opened = [];
    navigate('/admin/media');
    livewirePress(win, '/admin/media', opened);
    press($('posts'));
    navigate('/admin/content?section=posts');
    livewirePress(win, '/admin/content?section=posts', opened);
    offline();
    online();
    await settle();
    assert.equal(state(), 'failed');
    assert.equal(calls.length, 2, 'neither page is asked for again');
    $('stay').click();
    calls.forEach((call) => call.resolve(words));
    await settle();
    assert.deepEqual(opened, []);

    // a press on the link asks again, before the navigation starts
    press($('posts'));
    livewirePress(win, '/admin/content?section=posts', opened);
    assert.equal(calls.length, 3);
    calls[2].resolve(words);
    await settle();
    assert.deepEqual(opened, ['/admin/content?section=posts']);
    // the other page is still refused, and comes back with a navigation to it
    livewirePress(win, '/admin/media', opened);
    assert.equal(calls.length, 3);
    navigate('/admin/media');
    livewirePress(win, '/admin/media', opened);
    assert.equal(calls.length, 4);
    navigated();
});

test('the page is as it was before the card when Livewire keeps it for Back', async () => {
    await failOn('/admin/settings');
    doc.dispatchEvent(new window.CustomEvent('livewire:navigating', { bubbles: true }));
    assert.equal(state(), null);
    assert.equal($('row').hasAttribute('inert'), false);
    assert.equal(veil().getAttribute('aria-hidden'), 'true');
    assert.equal(alertText(), '');

    await failOn('/admin/settings');
    $('stay').click();
    assert.equal(area().getAttribute('tabindex'), '-1');
    doc.dispatchEvent(new window.CustomEvent('livewire:navigating', { bubbles: true }));
    assert.equal(area().hasAttribute('tabindex'), false);
    navigated();
});

const turn = () => new Promise((r) => setImmediate(r)); // the page's own watching runs

test('an open drawer stays usable and keeps the focus; the card has it once the drawer closes', async () => {
    const page = doc.createElement('div');
    page.innerHTML = `<h1 id="head">Chuyên mục</h1>
      <div id="drawer"><div id="dim"></div><div id="panel" role="dialog" aria-modal="true"><button id="close">Đóng</button><a id="open">Sửa</a></div></div>
      <div id="closed" style="display: none"><div role="dialog" aria-modal="true"><button>Đóng</button></div></div>`;
    area().append(page);
    $('open').tabIndex = 0;
    $('open').focus();
    await failOn('/admin/settings');
    const inert = (id) => $(id).closest('[inert]') !== null;
    assert.equal(inert('panel'), false);
    assert.equal(inert('dim'), false, 'a tap on the dimmed page still closes the drawer');
    assert.deepEqual([inert('head'), inert('row'), inert('closed')], [true, true, true]);
    assert.ok(doc.activeElement === $('open'), 'the focus stays in the drawer');

    $('drawer').remove();
    await turn();
    assert.equal(state(), 'failed');
    assert.equal(inert('head'), true);
    assert.ok(focused() === 'data-nvb-retry');

    // a dialog that opens under the card (a session about to end, an answer to a request sent before)
    $('closed').style.display = '';
    await turn();
    assert.equal(inert('closed'), false);
    $('closed').style.display = 'none';
    await turn();
    assert.equal(inert('closed'), true);

    $('stay').click();
    await turn();
    assert.equal(doc.querySelectorAll('[inert]').length, 1, 'only what was inert before');
    page.remove();
});

test('a redraw under the card does not free the content', async () => {
    await failOn('/admin/settings');
    $('row').removeAttribute('inert'); // Livewire's redraw takes off what the server did not send
    const added = doc.createElement('button');
    area().append(added);
    await turn();
    assert.equal($('row').hasAttribute('inert'), true);
    assert.equal(added.hasAttribute('inert'), true);
    $('stay').click();
    assert.equal(added.hasAttribute('inert'), false);
    $('row').setAttribute('inert', '');
    await turn();
    assert.equal($('row').hasAttribute('inert'), true, 'nothing is watched after the card');
    $('row').removeAttribute('inert');
    added.remove();
});

// /admin/media · /admin/content on screen, and a step back to the first that fails
async function failedStep(on) {
    window.history.replaceState({}, '', '/admin/media');
    window.history.pushState(on, '', '/admin/content');
    window.history.back();
    await new Promise((r) => window.addEventListener('popstate', r, { once: true }));
    assert.equal(window.location.pathname, '/admin/media');
    doc.dispatchEvent(new window.CustomEvent('livewire:navigate', { cancelable: true, bubbles: true, detail: { url: new window.URL(window.location.href), history: true, cached: false } }));
    const { win, calls } = fakeWindow();
    livewireRequest(win, '/admin/media');
    calls[0].reject(networkError());
}

test('a step back that fails goes back to the entry of the page on screen, and Livewire has its note of it', async () => {
    const heard = [];
    const lw = (e) => {
        const go = new window.CustomEvent('alpine:navigate', { cancelable: true, bubbles: true });
        doc.dispatchEvent(go);
        heard.push([e.state?.alpine?.snapshotIdx, e.state?.alpine?.documentId, go.defaultPrevented]);
    };
    const on = { alpine: { snapshotIdx: 'key', documentId: 7 } };
    await failedStep(on);
    window.addEventListener('popstate', lw);
    await settle();
    for (let i = 0; i < 1000 && window.location.pathname !== '/admin/content'; i++) {
        await turn();
    }
    await turn();
    mock.timers.tick(50);
    window.removeEventListener('popstate', lw);
    assert.equal(state(), 'failed');
    assert.equal(window.location.pathname, '/admin/content');
    const { bsNav, ...rest } = window.history.state;
    assert.ok(Number.isInteger(bsNav), 'the entry is numbered');
    assert.deepEqual(rest, on);
    assert.deepEqual(heard, [['none', 7, true], ['key', 7, true]], 'no navigation starts on them');

    visits.length = 0;
    $('retry').click();
    assert.deepEqual(visits, ['https://a.test/admin/media']);
    assert.equal(window.location.pathname, '/admin/content', 'Livewire changes it when the page is in');
    navigated();
});

test('a browser that never says it is back: the address is written, and the link that waited is sent', async () => {
    const go = mock.method(window.history, 'go', () => {});
    await failedStep({ alpine: { snapshotIdx: 'key', documentId: 7 } });
    await settle();
    assert.equal(state(), 'failed');
    assert.deepEqual(go.mock.calls.map((call) => call.arguments), [[1]]);
    visits.length = 0;
    $('retry').click();
    mock.timers.tick(1000);
    mock.timers.tick(1000);
    assert.deepEqual(go.mock.calls.map((call) => call.arguments), [[1], [1], [1]], 'asked again twice');
    assert.equal(window.location.pathname, '/admin/media');
    mock.timers.tick(1000);
    go.mock.restore();
    assert.equal(window.location.pathname, '/admin/content');
    assert.deepEqual(visits, ['https://a.test/admin/media', 'https://a.test/admin/media']);
    assert.equal(state(), 'busy');
    navigated();
});

test('a newer navigation drops the request of the page before it, and keeps that of the same page', async () => {
    const { win, calls } = fakeWindow();
    const opened = [];
    navigate('/admin/media');
    livewirePress(win, '/admin/media', opened);
    press($('icon'));
    livewirePress(win, '/admin/help', opened); // another link's prefetch
    navigate('/admin/media'); // pressed twice
    navigate('/admin/profile');
    livewirePress(win, '/admin/profile', opened);
    calls.slice(0, 2).forEach((call) => call.resolve(words));
    await settle();
    assert.deepEqual(opened, ['/admin/help']);
    assert.equal(state(), 'busy');

    navigate('/admin/profile');
    calls[2].resolve(words);
    await settle();
    assert.deepEqual(opened, ['/admin/help', '/admin/profile']);
    navigated();
});

for (const [name, mark, view] of [['bulk bar of a list', 'data-bulk-bar', 'components/list/bulk'], ['save bar of a form', 'data-set-savebar', 'components/save-bar'], ['save bar of the price list', 'data-bulk-bar', 'livewire/platform/pricing/index']]) test(`the ${name} is hidden while the failed card shows, and only then`, () => {
    const file = (path) => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
    assert.match(file(`app/Modules/Admin/resources/views/${view}.blade.php`), new RegExp(`<div [^\\n]*${mark}[ \\n]`));
    const style = doc.createElement('style');
    style.textContent = file('resources/css/admin-nav-loading.css');
    const bar = doc.createElement('div');
    bar.setAttribute(mark, '');
    doc.head.append(style);
    area().append(bar);
    for (const [on, seen] of [['busy', 'visible'], ['veil', 'visible'], ['slow', 'visible'], ['failed', 'hidden']]) {
        root.setAttribute('data-nav-load', on);
        assert.equal(window.getComputedStyle(bar).visibility, seen, on);
    }
    root.removeAttribute('data-nav-load');
    assert.equal(window.getComputedStyle(bar).visibility, 'visible');
    bar.remove();
    style.remove();
});

test('a step to another place on the page under the card puts the leave guard on again', async () => {
    let asked = 0;
    let go = null;
    const off = guardLeave({ dirty: () => true, ask: (goOn) => { asked += 1; go = goOn; }, win: window, doc, navigate: (url) => window.Livewire.navigate(url) });
    navigate('/admin/settings');
    go();
    offline();
    online();
    assert.equal(state(), 'failed');
    navigate('/admin/content', { cached: true });
    navigated();
    assert.equal(navigate('/admin/settings').defaultPrevented, true);
    assert.equal(asked, 2);
    off();
    end();
});

test('a step to another place on the page while another page is on its way puts the leave guard on again', async () => {
    let asked = 0;
    let go = null;
    const off = guardLeave({ dirty: () => true, ask: (goOn) => { asked += 1; go = goOn; }, win: window, doc, navigate: (url) => window.Livewire.navigate(url) });
    navigate('/admin/settings');
    go();
    assert.equal(state(), 'busy');
    navigated();
    assert.equal(navigate('/admin/settings').defaultPrevented, true);
    assert.equal(asked, 2);
    off();
    end();
});

test('a page back from the browser cache puts the leave guard on again', async () => {
    let asked = 0;
    let go = null;
    const off = guardLeave({ dirty: () => true, ask: (goOn) => { asked += 1; go = goOn; }, win: window, doc, navigate: (url) => window.Livewire.navigate(url) });
    navigate('/admin/settings');
    go();
    const e = new window.Event('pageshow');
    Object.defineProperty(e, 'persisted', { value: true });
    window.dispatchEvent(e);
    assert.equal(navigate('/admin/settings').defaultPrevented, true);
    assert.equal(asked, 2);
    off();
    end();
});
