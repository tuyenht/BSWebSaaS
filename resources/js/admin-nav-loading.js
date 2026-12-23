// «Đang mở trang…» while a wire:navigate page is on its way (design board 01, nvb-; the parts are
// <x-bs-admin::nav-loading>, the styles admin-nav-loading.css). Board timings:
// - the moment the navigation starts: the 3px bar at the top of the content area, which is aria-busy;
// - after VEIL_MS: the frosted layer over the content area with the name of the page being opened, and the
//   status line reads «Đang mở trang <name>…»;
// - after SLOW_MS: «Mạng chậm, vẫn đang mở…».
// No time limit: a new link starts over for the new page, and the new page (livewire:navigated) clears
// everything. The state is data-nav-load on <html> (busy · veil · slow · failed).
// The start sends bs-nav-start on window, as board 01's _navTo closes what is open: the frame's drawer, the
// top bar's menus and search list, and the lists' and editors' menus and popovers close on it (focus inside
// one goes back to its button). The save bars and the phone's bulk bar stay above the layer: a page with
// unsaved changes is held by its leave guard before any navigation starts.
// Left alone: a navigation a leave guard stopped (preventDefault on livewire:navigate), a step back to a
// page Livewire keeps in its cache (it shows at once), and an answer that is an error page.
//
// The page could not be fetched (connection reset, server out of reach, answer cut off, the browser went
// offline): the layer shows «Chưa mở được trang» instead (failed), at once, also before its 0.4 s. «Thử lại»
// opens the same page again as an ordinary visit; «Ở lại trang này» and Escape clear it. Coming back online
// never navigates by itself. While offline Livewire would answer a failed request with a full page load,
// which loses the page on screen for the browser's own error page: watchFetch() hands it a cancelled
// request instead, and drops the requests still on their way when the browser goes offline.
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
// one function per page request (or its words) still waiting: calling it cancels that request for Livewire
const pending = new Set();
// the address of the page on its way, for «Thử lại», and the link that was pressed to open it (or null)
let destination = null;
let opener = null;
// the parts of the content area made inert under the failed card
let covered = [];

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

function state() {
    return document.documentElement.getAttribute('data-nav-load');
}

// Tab must not reach what the card covers. The session notices stay usable.
function cover() {
    document.querySelectorAll('[data-nav-area] > *').forEach((el) => {
        if (! el.matches('.nvb-veil, [x-data^="bsSession("]') && ! el.hasAttribute('inert')) {
            el.setAttribute('inert', '');
            covered.push(el);
        }
    });
}

// Undo what the failed card changed besides the state itself.
function unfail() {
    covered.forEach((el) => el.removeAttribute('inert'));
    covered = [];
    document.querySelectorAll('.nvb-veil').forEach((el) => el.setAttribute('aria-hidden', 'true'));
    document.querySelectorAll('[data-nvb-failed]').forEach((el) => {
        el.textContent = '';
    });
}

// The page on its way will not come: the failed card, with the focus on «Thử lại».
function fail() {
    stopTimers();
    document.documentElement.setAttribute('data-nav-load', 'failed');
    document.querySelectorAll('[data-nav-area][aria-busy]').forEach((el) => el.removeAttribute('aria-busy'));
    document.querySelectorAll('.nvb-veil').forEach((el) => el.removeAttribute('aria-hidden'));
    say('');
    // written now, not drawn with the page, so that the alert is read out
    document.querySelectorAll('[data-nvb-failed]').forEach((el) => {
        el.textContent = el.dataset.text ?? '';
    });
    cover();
    document.querySelector('[data-nvb-retry]')?.focus();
}

// «Ở lại trang này»: the layer goes, the focus returns to the link that was pressed, else to the content area.
export function stay() {
    if (state() !== 'failed') {
        return;
    }
    const link = opener;
    end();
    window.dispatchEvent(new CustomEvent('bs-nav-stay')); // the leave guards ask again (admin-leave.js)
    if (link?.isConnected && ! link.closest('[inert]') && link.getClientRects().length > 0) {
        link.focus();
        if (document.activeElement === link) {
            return;
        }
    }
    const area = document.querySelector('[data-nav-area]');
    if (area) {
        if (! area.hasAttribute('tabindex')) {
            area.setAttribute('tabindex', '-1');
            area.addEventListener('blur', () => area.removeAttribute('tabindex'), { once: true });
        }
        area.focus({ preventScroll: true });
    }
}

// «Thử lại»: the same page again, as an ordinary wire:navigate visit (its start clears the card).
export function retry() {
    if (state() === 'failed' && destination !== null) {
        window.Livewire?.navigate(destination);
    }
}

export function onClick(e) {
    if (e.target?.closest?.('[data-nvb-retry]')) {
        retry();
    } else if (e.target?.closest?.('[data-nvb-stay]')) {
        stay();
    }
}

// Escape does what «Ở lại trang này» does, unless it belongs to a menu or dialog outside the card.
export function onEscape(e) {
    if (e.key !== 'Escape' || e.defaultPrevented || state() !== 'failed') {
        return;
    }
    const at = e.target;
    const inContent = at === document.body || at === document.documentElement || at?.closest?.('[data-nav-area]');
    if (inContent && ! at.closest('[role="dialog"], [role="alertdialog"]')) {
        stay();
    }
}

// The navigation to `name`'s page has started (name may be '').
export function begin(name = '') {
    stopTimers();
    unfail();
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

// Nothing is on its way any more (the new page is in, or the visitor stays on this one).
export function end() {
    stopTimers();
    unfail();
    pressed = null;
    target = null;
    destination = null;
    opener = null;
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
        // another page is about to show, or a guard is asking in the content area: the failed card goes
        if (state() === 'failed') {
            const link = pressed;
            end();
            pressed = link; // a guard may still send this link again
        }
        return;
    }
    const link = sameTarget(pressed, detail.url) ? pressed : null;
    begin(link ? labelOf(link) : '');
    target = pageKey(detail.url);
    destination = detail.url ? (detail.url.href ?? String(detail.url)) : null;
    opener = link;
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

// A page request failed. A cancelled one (a new link replaced it) says nothing. A failed prefetch makes
// Livewire ask again at once, so wait a turn and show the card only when no request for the page being opened
// is still on its way and the failed one was for that page.
function failed(error, uri) {
    if (error?.name === 'AbortError') {
        return;
    }
    setTimeout(() => {
        if (state() === null || state() === 'failed' || waiting() > 0) {
            return;
        }
        if (target === null || target === pageKey(uri)) {
            fail();
        }
    }, 0);
}

const offline = () => typeof navigator !== 'undefined' && navigator.onLine === false;
const cancelled = () => new DOMException('The page request was cancelled.', 'AbortError');

// `promise`, which can also be cancelled from outside (pending); a cancelled one says nothing later.
function cancellable(promise, uri, settled = () => {}) {
    return new Promise((resolve, reject) => {
        let done = false;
        const close = () => {
            done = true;
            pending.delete(cancel);
            settled();
        };
        const cancel = () => {
            close();
            reject(cancelled());
        };
        pending.add(cancel);
        promise.then((value) => {
            if (! done) {
                close();
                resolve(value);
            }
        }, (error) => {
            if (! done) {
                close();
                failed(error, uri);
                reject(offline() ? cancelled() : error);
            }
        });
    });
}

// The browser went offline while a page was on its way: the card, and its requests are dropped, so that
// none of them opens a page later on its own.
export function onOffline() {
    if (state() === null || state() === 'failed') {
        return;
    }
    fail();
    [...pending].forEach((cancel) => cancel());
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
        return cancellable(request, uri, () => count(key, -1)).then((response) => {
            // the page's words can still be cut off on their way
            const text = response?.text;
            if (typeof text === 'function') {
                response.text = function () {
                    return cancellable(text.call(this), uri);
                };
            }
            return response;
        });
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
    window.addEventListener('offline', onOffline);
    document.addEventListener('click', onClick);
    document.addEventListener('keydown', onEscape);
    window.addEventListener('pageshow', (e) => {
        if (e.persisted) {
            end();
        }
    });
}
