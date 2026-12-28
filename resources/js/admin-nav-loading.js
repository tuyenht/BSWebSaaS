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
// one goes back to its button). The save bars and the phone's bulk bar stay above the layer (the bulk bar is
// hidden under the failed card, whose buttons it could cover): a page with unsaved changes is held by its
// leave guard before any navigation starts.
// Only the page asked for last may open: when a newer navigation starts, the older page's request is dropped.
// Left alone: a navigation a leave guard stopped (preventDefault on livewire:navigate), a step back to a
// page Livewire keeps in its cache (it shows at once), and an answer that is an error page.
//
// The page could not be fetched (connection reset, server out of reach, answer cut off, the browser went
// offline): the layer shows «Chưa mở được trang» instead (failed), at once, also before its 0.4 s. «Thử lại»
// opens the same page again as an ordinary visit; «Ở lại trang này» and Escape clear it. From then on nothing
// opens a page by itself, whatever answers late:
// - watchFetch() drops every page request still on its way when the card shows. Livewire answers a dropped
//   prefetch by asking for that page again at once, so a page dropped is refused until the visitor opens it
//   again (a press on its link, or a new navigation to it);
// - Livewire is always told «cancelled», never the network's own error: while offline it would answer that
//   with a full page load, which loses the page on screen for the browser's own error page.
// A step back or forward to a page Livewire no longer keeps changes the address before the page is asked for.
// When that page does not come, the browser goes back to the entry of the page on screen (goHome), so no entry
// is lost however often a step fails; «Thử lại» then opens the failed page like any link. The way back is known
// because every entry is numbered in history.state (watchHistory). Without a number (a place reached by a
// plain #link, an entry older than this module) the address is written over the entry the browser stands on:
// that entry is lost.
// Everything the card changed is undone before Livewire keeps the page for Back (livewire:navigating).
// `node --test tests/js/admin-nav-loading.test.mjs`; with the real Livewire: admin-nav-loading-livewire.test.mjs.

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
// Livewire page requests (X-Livewire-Navigate) still waiting for their whole answer: { key, drop }
const requests = new Set();
// the pages (path + query) whose request was dropped: not asked for again until the visitor opens them again
const refused = new Set();
// Livewire keeps the status of the last page answer; with an error page it answers a step through the
// history with a full page load
let errorPage = false;
// the address of the page on its way, for «Thử lại», and the link that was pressed to open it (or null)
let destination = null;
let opener = null;
// the parts of the content area made inert under the failed card
const covered = new Set();
// puts them back when the page is redrawn, or a dialog closes, under the card
let watcher = null;
// an open dialog keeps the focus: «Thử lại» gets it once the dialog has closed
let focusLater = false;
// the content area while it carries our tabindex
let focusable = null;
// where the page on screen lives ({ href, state }): the address now, the one before the last step through the
// history, and, while the page of such a step is on its way, the one to go back to if it does not come
let here = null;
let left = null;
let home = null;
// the timer of a way back that has started and not arrived yet, and the address of a link pressed meanwhile
let returning = null;
let held = null;
// that way back: how many entries it goes, and the number of the entry it ends on
let way = null;
const RETURN_MS = 1000; // the browser has had time to get there
const STEP_MS = 50; // no other step of the same moment is still to come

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

const DIALOG = '[role="dialog"], [role="alertdialog"]';

function drawn(el) {
    for (let x = el; x; x = x.parentElement) {
        if (window.getComputedStyle(x).display === 'none') {
            return false;
        }
    }
    return true;
}

// the dialogs and drawers open inside the content area: they stand above the layer and stay usable
function openDialogs() {
    return [...document.querySelectorAll('[data-nav-area] :is(' + DIALOG + ')')].filter(drawn);
}

// Neither Tab nor the pointer may reach what the card covers. The card itself, the session notices and the
// open dialogs are all inside <main>, so no one element can be inert for the rest: the parts beside the way
// down to them are. A redraw takes the attribute off the elements it draws, so watch() calls this again
// after one; it only changes what is not already so. An open dialog's dimmed page (an empty box beside it)
// still closes it.
function cover() {
    const keep = [...document.querySelectorAll('.nvb-veil, [data-nav-area] > [x-data^="bsSession("]'), ...openDialogs()];
    const wanted = new Set();
    const walk = (parent) => {
        for (const el of parent.children) {
            if (keep.includes(el) || el.matches('template, script, style')) {
                continue;
            }
            if (keep.some((k) => el.contains(k))) {
                walk(el);
            } else if (! el.matches('div:empty:not([tabindex], [contenteditable])')) {
                wanted.add(el);
            }
        }
    };
    document.querySelectorAll('[data-nav-area]').forEach(walk);
    covered.forEach((el) => {
        if (! wanted.has(el)) {
            el.removeAttribute('inert');
            covered.delete(el);
        }
    });
    wanted.forEach((el) => {
        if (! el.hasAttribute('inert')) {
            el.setAttribute('inert', '');
            covered.add(el);
        }
    });
}

// «Thử lại» gets the focus, unless a dialog is open: then once it has closed.
function focusCard() {
    const at = document.activeElement?.closest?.(DIALOG);
    focusLater = Boolean(at && drawn(at)) || openDialogs().some((el) => el.getAttribute('aria-modal') === 'true');
    if (! focusLater) {
        document.querySelector('[data-nvb-retry]')?.focus();
    }
}

function watch() {
    watcher = new window.MutationObserver(() => {
        cover();
        if (focusLater && (document.activeElement === document.body || document.activeElement?.closest('[data-nav-area]'))) {
            focusCard();
        }
        watcher.takeRecords(); // our own changes
    });
    document.querySelectorAll('[data-nav-area]').forEach((el) => {
        watcher.observe(el, { subtree: true, childList: true, attributes: true, attributeFilter: ['inert', 'class', 'style', 'hidden', 'role'] });
    });
}

// Undo what the failed card changed besides the state itself.
function unfail() {
    watcher?.disconnect();
    watcher = null;
    focusLater = false;
    covered.forEach((el) => el.removeAttribute('inert'));
    covered.clear();
    document.querySelectorAll('.nvb-veil').forEach((el) => el.setAttribute('aria-hidden', 'true'));
    document.querySelectorAll('[data-nvb-failed]').forEach((el) => {
        el.textContent = '';
    });
}

// Nothing asked for so far may open a page any more; with `key`, only that page may not.
function dropRequests(key = null) {
    [...requests].forEach((request) => {
        if (key === null || request.key === key) {
            refused.add(request.key);
            request.drop();
        }
    });
}

// The page on its way will not come: the failed card, with the focus on «Thử lại».
function fail() {
    stopTimers();
    document.documentElement.setAttribute('data-nav-load', 'failed');
    dropRequests();
    document.querySelectorAll('[data-nav-area][aria-busy]').forEach((el) => el.removeAttribute('aria-busy'));
    document.querySelectorAll('.nvb-veil').forEach((el) => el.removeAttribute('aria-hidden'));
    say('');
    // written now, not drawn with the page, so that the alert is read out
    document.querySelectorAll('[data-nvb-failed]').forEach((el) => {
        el.textContent = el.dataset.text ?? '';
    });
    cover();
    focusCard();
    watch();
    goHome();
}

const address = () => ({ href: window.location.href, state: window.history.state });

// Back to the entry of the page on screen, after a step through the history whose page did not come. The
// browser goes there a moment later (popstate, see watchHistory); a link pressed until then waits for it.
function goHome() {
    if (home === null || returning !== null) {
        return;
    }
    const rest = toHome(window.history.state);
    if (rest === 0 || rest === null) {
        settleHome();
    } else {
        goBy(rest, window.history.state.bsNav);
    }
}

// How far the entry of the page on screen is from `entry`; null when the two are not known to be of one series.
function toHome(entry) {
    const rest = home?.state?.bsNav - entry?.bsNav;
    return Math.abs(rest) < 1000 ? rest : null;
}

// `tries`: how often the browser may still be asked again, should it not say within a second that it is there.
function goBy(steps, from, tries = 2) {
    way = { steps, to: from + steps };
    wait(RETURN_MS, tries);
    window.history.go(steps);
}

// When no other step comes within `ms`: the way back is over if the browser stands at its end, else it goes on.
function wait(ms, tries = 2) {
    clearTimeout(returning);
    returning = setTimeout(() => {
        const at = window.history.state;
        const rest = toHome(at);
        if (rest === 0 || rest === null || tries === 0) {
            arrive();
        } else {
            goBy(rest, at.bsNav, tries - 1);
        }
    }, ms);
}

// A step seen while our way back is on its way. The visitor's own, pressed just before it, comes first and
// moves its end by as much: the way back is then finished from there, so that no other entry is taken for ours.
// The visitor's may also end on the entry of the page on screen with ours still to come, or come just after ours:
// that entry counts as reached once no other step follows.
function onTheWay(entry) {
    const rest = toHome(entry);
    if (rest === null) {
        arrive();
    } else if (rest === 0) {
        way.to = entry.bsNav + way.steps;
        wait(STEP_MS);
    } else if (entry.bsNav === way.to) {
        goBy(rest, entry.bsNav);
    } else {
        way.to = entry.bsNav + way.steps;
    }
}

function arrive() {
    clearTimeout(returning);
    returning = null;
    const url = held;
    held = null;
    settleHome();
    if (url !== null) {
        window.Livewire?.navigate(url);
    }
}

// The entry the browser stands on is that of the page on screen: its address, and Livewire's note of it.
function settleHome() {
    if (home === null) {
        return;
    }
    const { href, state: entry } = home;
    home = null;
    const url = new URL(href);
    // the step closed the page builder (admin-builder.js), so the address does not name it any more
    if (url.searchParams.has('builder') && ! document.documentElement.classList.contains('pb-lock')) {
        url.searchParams.delete('builder');
    }
    window.history.replaceState(entry, '', url.href);
    if (errorPage) {
        return;
    }
    // Livewire has already noted the page of the failed step as the one on screen, and would keep this page
    // under its name, or take another entry of that page for this one and leave it on screen under a wrong
    // address. The note changes only when Livewire hears a step through the history, so it hears this
    // entry's: one to a page it does not keep (sets the page's id), one to this page (sets its copy). The
    // navigation it would start on each is stopped before anyone sees it.
    const { documentId = Math.random(), snapshotIdx } = entry?.alpine ?? {};
    const stop = (e) => {
        e.preventDefault();
        e.stopImmediatePropagation();
    };
    window.addEventListener('alpine:navigate', stop, true);
    for (const idx of snapshotIdx ? ['none', snapshotIdx] : ['none']) {
        window.dispatchEvent(new window.PopStateEvent('popstate', { state: { alpine: { snapshotIdx: idx, documentId, url: url.href } } }));
    }
    window.removeEventListener('alpine:navigate', stop, true);
}

// The address changes with the page on screen: every change is noted, since a step through the history has
// already moved on when Livewire says that it starts. Every entry written gets its number beside what its
// writer keeps in it: one more than the entry it is added after. Next to an entry without one the numbers start
// afresh at a random one, so that two entries whose distance is not known are never close.
export function watchHistory(win) {
    here = address();
    for (const [method, more] of [['pushState', 1], ['replaceState', 0]]) {
        const original = win.history[method];
        win.history[method] = function (entry, title, url) {
            const bsNav = (win.history.state?.bsNav ?? Math.floor(Math.random() * 1e12)) + more;
            original.call(this, { ...entry, bsNav }, title, url);
            here = address();
        };
    }
    // before Livewire's own listener
    win.addEventListener('popstate', (e) => {
        if (returning !== null) {
            e.stopImmediatePropagation(); // our own way back: Livewire would open its copy of the page
            onTheWay(e.state); // the entry of this step: the browser may already be further
            return;
        }
        left = here;
        here = address();
    }, true);
}

// The focus goes to the link that was pressed when it can be seen, else to the content area.
function giveFocus(link) {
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
            focusable = area;
        }
        area.focus({ preventScroll: true });
    }
}

function unfocusable() {
    focusable?.removeAttribute('tabindex');
    focusable = null;
}

// The page on screen stays: a leave guard that had let the visitor go asks again (admin-leave.js).
function guardAgain() {
    window.dispatchEvent(new CustomEvent('bs-nav-stay'));
}

// «Ở lại trang này»: the layer goes, the focus returns to the link that was pressed, else to the content area.
export function stay() {
    if (state() !== 'failed') {
        return;
    }
    const link = opener;
    end();
    guardAgain();
    giveFocus(link);
    focusable?.addEventListener('blur', unfocusable, { once: true });
}

// «Thử lại»: the same page again, as an ordinary wire:navigate visit (its start clears the card). The focus
// leaves the button first: it is hidden next, and a leave guard gives the focus back to where it was.
export function retry() {
    if (state() === 'failed' && destination !== null) {
        const url = destination;
        unfail();
        giveFocus(opener);
        window.Livewire?.navigate(url);
    }
}

export function onClick(e) {
    if (e.target?.closest?.('[data-nvb-retry]')) {
        retry();
    } else if (e.target?.closest?.('[data-nvb-stay]')) {
        stay();
    }
}

// Escape does what «Ở lại trang này» does, unless it belongs to an open dialog or a menu outside the card.
export function onEscape(e) {
    if (e.key !== 'Escape' || e.defaultPrevented || state() !== 'failed') {
        return;
    }
    const at = e.target;
    const inContent = at === document.body || at === document.documentElement || at?.closest?.('[data-nav-area]');
    if (inContent && openDialogs().length === 0) {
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

// Livewire is about to keep the page on screen for Back and to put the new one in: it is kept as it was
// before the layer or the card touched it.
export function onNavigating() {
    end();
    unfocusable();
    home = null;
}

// The new page is in, or only another place on the page on screen, whose leave guards then ask again. After a
// step to a place on the page of an earlier step that never came, neither is: the page on screen gets its
// address back.
export function onNavigated() {
    goHome();
    end();
    guardAgain();
}

// livewire:navigate, seen on window: after every listener on the document (a leave guard) has had its say.
export function onNavigate(e) {
    const detail = e?.detail ?? {};
    const key = pageKey(detail.url);
    const url = detail.url ? (detail.url.href ?? String(detail.url)) : null;
    if (! e?.defaultPrevented) {
        // the page still on its way is given up; the same link pressed twice keeps its request
        if (target !== null && (detail.history || home !== null || target !== key)) {
            dropRequests(target);
        }
        if (! detail.history) {
            goHome(); // a link starts from the entry of the page on screen
            if (returning !== null) {
                e.preventDefault();
                held = url;
                return;
            }
        } else if (! detail.cached) {
            home ??= left;
        }
        if (detail.cached !== true) {
            refused.delete(key); // a kept copy needs no request: one still coming for this page would replace it
        }
    }
    if (e?.defaultPrevented || detail.cached === true) {
        // another page is about to show, or a guard is asking in the content area: the failed card goes
        if (state() === 'failed') {
            const link = pressed;
            end();
            guardAgain();
            pressed = link; // a guard may still send this link again
        }
        return;
    }
    const link = key !== null && pageKey(pressed?.href) === key ? pressed : null;
    begin(link ? labelOf(link) : '');
    target = key;
    destination = url;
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

// Page requests still on their way for the page being opened (every page's when that page is unknown):
// another page's prefetch never holds back a failure of this one.
function waiting() {
    return [...requests].some((request) => target === null || request.key === target);
}

// A page request failed. A cancelled one (a new link replaced it) says nothing. A failed prefetch makes
// Livewire ask again at once, so wait a turn and show the card only when no request for the page being opened
// is still on its way and the failed one was for that page.
function failed(error, key) {
    if (error?.name === 'AbortError') {
        return;
    }
    setTimeout(() => {
        if (state() !== null && state() !== 'failed' && ! waiting() && (target === null || target === key)) {
            fail();
        }
    }, 0);
}

// The answer is no page (a file to save): Livewire leaves it to the browser and says nothing more. The browser
// has a moment to go there; when this page is still on screen after it, it is usable again and its guards ask again.
function leftToBrowser(key) {
    setTimeout(() => {
        if (state() !== null && state() !== 'failed' && target === key && ! waiting()) {
            end();
            guardAgain();
        }
    }, RETURN_MS);
}

const cancelled = () => new DOMException('The page request was cancelled.', 'AbortError');

// The browser went offline while a page was on its way: the card.
export function onOffline() {
    if (state() !== null && state() !== 'failed') {
        fail();
    }
}

// Watch the window's fetch for Livewire's page requests; every other request passes untouched.
export function watchFetch(win) {
    const original = win?.fetch;
    if (typeof original !== 'function' || original.bsNavWatched) {
        return;
    }
    const watched = function (input, init) {
        if (! isNavigateRequest(input, init)) {
            return original.apply(this, arguments);
        }
        const key = pageKey(typeof input === 'string' || input instanceof URL ? input : input?.url);
        if (refused.has(key)) {
            return Promise.reject(cancelled());
        }
        // on its way until the last of its words is in, or it fails, or it is dropped
        const request = { key };
        const dropped = new Promise((resolve, reject) => {
            request.drop = () => reject(cancelled());
        });
        const step = (promise) => Promise.race([dropped, promise]).catch((error) => {
            requests.delete(request);
            failed(error, key);
            throw cancelled();
        });
        requests.add(request);
        return step(original.apply(this, arguments)).then((response) => {
            const text = response.text;
            response.text = function () {
                return step(text.call(this)).then((words) => {
                    requests.delete(request);
                    errorPage = response.status < 200 || response.status > 299;
                    if (! /^\s*text\/html\s*(;|$)/i.test(response.headers?.get('Content-Type') ?? 'text/html')) {
                        leftToBrowser(key);
                    }
                    return words;
                });
            };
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
        refused.delete(pageKey(link.href));
    }
}

// The browser brought the page back from its own cache: nothing is on its way, and a leave guard that had let
// the visitor go is on again.
export function onPageShow(e) {
    if (! e.persisted) {
        return;
    }
    if (state() !== null) {
        dropRequests();
        goHome();
    }
    end();
    guardAgain();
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
    watchHistory(window);
    window.addEventListener('livewire:navigate', onNavigate);
    document.addEventListener('livewire:navigating', onNavigating);
    document.addEventListener('livewire:navigated', onNavigated);
    window.addEventListener('offline', onOffline);
    document.addEventListener('click', onClick);
    document.addEventListener('keydown', onEscape);
    window.addEventListener('pageshow', onPageShow);
}
