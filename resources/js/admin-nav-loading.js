// «Đang mở trang…» while a wire:navigate page is on its way (design board 01, nvb-; the parts are
// <x-bs-admin::nav-loading>, the styles admin-nav-loading.css). Board timings:
// - the moment the navigation starts: the 3px bar at the top of the content area, which is aria-busy;
// - after VEIL_MS: the frosted layer over the content area with the name of the page being opened, and the
//   status line reads «Đang mở trang <name>…»;
// - after SLOW_MS: «Mạng chậm, vẫn đang mở…».
// No time limit and nothing is cancelled here: a new link starts over for the new page, and the new page
// (livewire:navigated) clears everything. The state is data-nav-load on <html> (busy · veil · slow).
// The start sends bs-nav-start on window, as board 01's _navTo closes what is open: the frame's drawer, the
// top bar's menus and search list, and the lists' and editors' menus and popovers close on it (focus inside
// one goes back to its button). The save bars and the phone's bulk bar stay above the layer: a page with
// unsaved changes is held by its leave guard before any navigation starts.
// Left alone: a navigation a leave guard stopped (preventDefault on livewire:navigate), and a step back to
// a page Livewire keeps in its cache (it shows at once). While offline Livewire stays on the page without a
// word, so nothing is shown then, and going offline mid-way clears it (the frame's offline strip says why).
// A request for the page that fails while online (connection reset, server out of reach) leaves Livewire on
// the old page without livewire:navigated either: watchFetch() sees it and clears everything too. The board
// draws no failure state, so the page simply stays as it was.
// `node --test tests/js/admin-nav-loading.test.mjs`.

// The side menu's hover warm-up wraps the window's fetch first (it is imported, so it runs before this
// module), so a page it serves passes through watchFetch() below like any Livewire page request.
import './admin-nav-warm.js';

export const VEIL_MS = 400;
export const SLOW_MS = 8000;
export const NAME_MAX = 80;

let veilTimer = null;
let slowTimer = null;
// the wire:navigate link last pressed: the name of the page it opens is its own label
let pressed = null;
// the page on its way (path + query, from livewire:navigate), or null when unknown
let target = null;
// Livewire page requests (X-Livewire-Navigate) still waiting for their answer, by page (path + query)
const inFlight = new Map();

// the wire:navigate link an event happened on (wire:navigate or a modifier such as wire:navigate.hover), or null
export function navLinkOf(target) {
    const el = target && typeof target.closest === 'function' ? target.closest('a[href]') : null;
    return el && el.getAttributeNames().some((n) => n === 'wire:navigate' || n.startsWith('wire:navigate.')) ? el : null;
}

// The page name a link shows: its data-nav-title (a logo link names the page it opens), else the menu row's
// label, else its visible words, else its accessible name. Spaces folded; a very long one cut with «…».
export function labelOf(link) {
    if (! link) {
        return '';
    }
    const menu = link.querySelector('.sidebar-label');
    const candidates = [
        link.getAttribute('data-nav-title'),
        menu ? menu.textContent : null,
        link.textContent,
        link.getAttribute('aria-label'),
        link.getAttribute('title'),
    ];
    for (const raw of candidates) {
        const text = (raw ?? '').replace(/\s+/g, ' ').trim();
        if (text !== '') {
            const chars = Array.from(text);
            return chars.length > NAME_MAX ? chars.slice(0, NAME_MAX - 1).join('').trimEnd() + '…' : text;
        }
    }
    return '';
}

// path + query of a URL or a URI string, or null
function pageKey(url) {
    if (! url) {
        return null;
    }
    try {
        const u = new URL(url.href ?? String(url), document.baseURI);
        return u.origin + u.pathname + u.search;
    } catch {
        return null;
    }
}

function sameTarget(link, url) {
    if (! link || ! url) {
        return false;
    }
    try {
        const a = new URL(link.href, document.baseURI);
        const b = new URL(url.href ?? String(url), document.baseURI);
        return a.origin === b.origin && a.pathname === b.pathname && a.search === b.search;
    } catch {
        return false;
    }
}

function live() {
    return document.querySelector('[data-nvb-live]');
}

function say(text) {
    const el = live();
    if (el && el.textContent !== text) {
        el.textContent = text;
    }
}

function stopTimers() {
    clearTimeout(veilTimer);
    clearTimeout(slowTimer);
    veilTimer = null;
    slowTimer = null;
}

// The navigation to `name`'s page has started (name may be '').
export function begin(name = '') {
    stopTimers();
    const root = document.documentElement;
    root.setAttribute('data-nav-load', 'busy');
    document.querySelectorAll('[data-nav-area]').forEach((el) => el.setAttribute('aria-busy', 'true'));
    document.querySelectorAll('[data-nvb-to]').forEach((el) => {
        el.textContent = name;
    });
    say('');
    window.dispatchEvent(new CustomEvent('bs-nav-start'));
    veilTimer = setTimeout(() => {
        root.setAttribute('data-nav-load', 'veil');
        const el = live();
        if (el) {
            say(name !== '' ? (el.dataset.openingNamed ?? '').replace(':name', name) : (el.dataset.opening ?? ''));
        }
    }, VEIL_MS);
    slowTimer = setTimeout(() => {
        root.setAttribute('data-nav-load', 'slow');
        const el = live();
        if (el) {
            say(el.dataset.slow ?? '');
        }
    }, SLOW_MS);
}

// Nothing is on its way any more (the new page is in, or the browser went offline).
export function end() {
    stopTimers();
    pressed = null;
    target = null;
    document.documentElement.removeAttribute('data-nav-load');
    document.querySelectorAll('[data-nav-area][aria-busy]').forEach((el) => el.removeAttribute('aria-busy'));
    document.querySelectorAll('[data-nvb-to]').forEach((el) => {
        el.textContent = '';
    });
    say('');
}

// livewire:navigate, seen on window: after every listener on the document (a leave guard) has had its say.
export function onNavigate(e) {
    const detail = e?.detail ?? {};
    if (e?.defaultPrevented || detail.cached === true) {
        return;
    }
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
        return;
    }
    begin(sameTarget(pressed, detail.url) ? labelOf(pressed) : '');
    target = pageKey(detail.url);
}

// a Livewire page request (wire:navigate, a prefetch, a back/forward step not in its cache)
export function isNavigateRequest(input, init) {
    try {
        const headers = new Headers(init?.headers ?? (typeof Request !== 'undefined' && input instanceof Request ? input.headers : undefined));
        return headers.has('X-Livewire-Navigate');
    } catch {
        return false;
    }
}

function count(key, step) {
    const n = (inFlight.get(key) ?? 0) + step;
    if (n > 0) {
        inFlight.set(key, n);
    } else {
        inFlight.delete(key);
    }
}

// Page requests still on their way for the page being opened (every page's when that page is unknown):
// another page's prefetch never holds back a failure of this one.
function waiting() {
    if (target !== null) {
        return inFlight.get(target) ?? 0;
    }
    let n = 0;
    inFlight.forEach((v) => {
        n += v;
    });
    return n;
}

// A page request failed. Cancelled ones (a new link replaced it) and failures while offline are left to
// their own paths. A failed prefetch makes Livewire ask again at once, so wait a turn and clear only when no
// request for the page being opened is still on its way and the failed one was for that page.
function failed(error, uri) {
    if (error?.name === 'AbortError') {
        return;
    }
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
        return;
    }
    setTimeout(() => {
        if (! document.documentElement.hasAttribute('data-nav-load') || waiting() > 0) {
            return;
        }
        if (target === null || target === pageKey(uri)) {
            end();
        }
    }, 0);
}

// Watch the window's fetch for Livewire's page requests; every other request passes untouched.
export function watchFetch(win) {
    const original = win?.fetch;
    if (typeof original !== 'function' || original.bsNavWatched) {
        return;
    }
    const watched = function (input, init) {
        const request = original.apply(this, arguments);
        if (! isNavigateRequest(input, init)) {
            return request;
        }
        const uri = typeof input === 'string' || input instanceof URL ? input : input?.url;
        const key = pageKey(uri);
        count(key, 1);
        request.then((response) => {
            count(key, -1);
            // the page's words can still be cut off on their way
            const text = response?.text;
            if (typeof text === 'function') {
                response.text = function () {
                    return text.call(this).catch((error) => {
                        failed(error, uri);
                        throw error;
                    });
                };
            }
        }, (error) => {
            count(key, -1);
            failed(error, uri);
        });
        return request;
    };
    watched.bsNavWatched = true;
    win.fetch = watched;
}

// a press on a wire:navigate link (mouse, touch, Enter): remember the link for its label
export function onPress(e) {
    const link = navLinkOf(e?.target);
    if (link) {
        pressed = link;
    }
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    document.addEventListener('mousedown', onPress, true);
    document.addEventListener('click', onPress, true);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            onPress(e);
        }
    }, true);
    watchFetch(window);
    window.addEventListener('livewire:navigate', onNavigate);
    document.addEventListener('livewire:navigated', end);
    window.addEventListener('offline', end);
    window.addEventListener('pageshow', (e) => {
        if (e.persisted) {
            end();
        }
    });
}
