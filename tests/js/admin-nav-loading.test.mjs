// «Đang mở trang…» while a wire:navigate page is on its way (resources/js/admin-nav-loading.js):
// `node --test tests/js/admin-nav-loading.test.mjs`.
import assert from 'node:assert/strict';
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
      <div class="nvb-veil"><div class="nvb-t2" data-nvb-to></div></div>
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
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

// the page's own fetch, which the module watches as it loads
const pageFetch = () => new Promise(() => {});
window.fetch = pageFetch;

mock.timers.enable({ apis: ['setTimeout'] });
const { VEIL_MS, SLOW_MS, NAME_MAX, begin, end, isNavigateRequest, labelOf, navLinkOf, onNavigate, onPress, watchFetch } = await import('../../resources/js/admin-nav-loading.js');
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

test('a navigation a leave guard stopped, a cached step back and an offline browser show nothing', () => {
    press($('posts'));
    const e = navigate('/admin/content?section=posts', { prevent: true });
    assert.equal(e.defaultPrevented, true);
    assert.equal(root.hasAttribute('data-nav-load'), false);

    navigate('/admin', { cached: true });
    assert.equal(root.hasAttribute('data-nav-load'), false);

    globalThis.navigator.onLine = false;
    navigate('/admin');
    assert.equal(root.hasAttribute('data-nav-load'), false);
    globalThis.navigator.onLine = true;
});

test('going offline mid-way clears it (Livewire stays on the page then)', () => {
    navigate('/admin');
    assert.equal(root.getAttribute('data-nav-load'), 'busy');
    window.dispatchEvent(new window.Event('offline'));
    assert.equal(root.hasAttribute('data-nav-load'), false);
    mock.timers.tick(SLOW_MS);
    assert.equal(root.hasAttribute('data-nav-load'), false, 'its timers are gone too');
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

test('a page request that fails while online clears everything (Livewire stays on the page without a word)', async () => {
    const { win, calls } = fakeWindow();
    press($('posts'));
    navigate('/admin/content?section=posts');
    livewireRequest(win, '/admin/content?section=posts');
    mock.timers.tick(VEIL_MS);
    assert.equal(root.getAttribute('data-nav-load'), 'veil');
    assert.equal(liveText(), 'Đang mở trang Tin tức…');

    calls[0].reject(networkError());
    await settle();
    assert.equal(root.hasAttribute('data-nav-load'), false, 'the layer and the bar go');
    assert.equal(area().hasAttribute('aria-busy'), false);
    assert.equal(liveText(), '');
    assert.equal(nameText(), '');
    mock.timers.tick(SLOW_MS);
    assert.equal(root.hasAttribute('data-nav-load'), false, 'the 8 s line never comes');
});

test('the page cut off on its way clears it too', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/settings');
    livewireRequest(win, '/admin/settings');
    calls[0].resolve({ text: () => Promise.reject(networkError()) });
    await settle();
    assert.equal(root.hasAttribute('data-nav-load'), false);
});

test('a failed prefetch that Livewire asks again for keeps it until that answer', async () => {
    const { win, calls } = fakeWindow();
    navigate('/admin/media');
    // the prefetch fails; Livewire's fallback asks for the same page at once (prefetchHtml → whenFailed)
    livewireRequest(win, '/admin/media', () => livewireRequest(win, '/admin/media'));
    calls[0].reject(networkError());
    await settle();
    assert.equal(calls.length, 2, 'Livewire asked again');
    assert.equal(root.getAttribute('data-nav-load'), 'busy', 'still on its way');

    calls[1].reject(networkError());
    await settle();
    assert.equal(root.hasAttribute('data-nav-load'), false);
});

test('a cancelled request, another page\'s prefetch, other requests and an offline failure leave it', async () => {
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
    assert.equal(root.getAttribute('data-nav-load'), 'busy');

    globalThis.navigator.onLine = false; // Livewire then opens the page natively
    livewireRequest(win, '/admin/content?section=posts');
    calls[3].reject(networkError());
    await settle();
    globalThis.navigator.onLine = true;
    assert.equal(root.getAttribute('data-nav-load'), 'busy');

    livewireRequest(win, '/admin/content?section=posts');
    calls[4].resolve({ text: () => Promise.resolve('<html></html>') });
    await settle();
    assert.equal(root.getAttribute('data-nav-load'), 'busy', 'an answer waits for the new page');
    navigated();
    assert.equal(root.hasAttribute('data-nav-load'), false);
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
    assert.equal(root.hasAttribute('data-nav-load'), false);
    mock.timers.tick(SLOW_MS);
    assert.equal(root.hasAttribute('data-nav-load'), false);
});

test('a failed prefetch with nothing on its way changes nothing', async () => {
    const { win, calls } = fakeWindow();
    livewireRequest(win, '/admin/help');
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
