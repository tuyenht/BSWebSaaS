// The side menu's pages load while the pointer rests on a link (or the link holds keyboard focus, or a
// finger touches it), so a
// click often finds its page already here. Links marked data-nav-warm (the side menus and the logo links,
// never the entry of the page being shown) are fetched after WARM_DELAY_MS, exactly as Livewire asks for a
// page (same address, X-Livewire-Navigate). When Livewire's own request for that page comes (on the press,
// or the click), it gets the kept answer instead of a new trip to the server, but only when:
// - the kept answer was asked for less than FRESH_MS ago;
// - no write was on its way when it was asked for, and none has started since. A write is any request that
//   is not a GET or HEAD (every Livewire update, every fetch or XHR POST/PUT/PATCH/DELETE) and a classic
//   form post. A hover while a write is on its way asks for nothing, and every write that starts makes
//   every kept answer unusable, so a list opened after a save always shows the save;
// - it arrives whole and in the 2xx range: a failed or refused one is never used, Livewire's request then
//   goes to the server as it was sent;
// - the server did not mark it «X-Bs-Nav-Warm: skip». The warm request says it is one (X-Bs-Nav-Warm: 1);
//   when the session holds a message flashed for the next page (a «saved» notice), the server keeps the
//   message for the next request and marks the answer (KeepFlashOnNavWarm): that answer shows the
//   message, and the page the user opens shows it again, so it is never used.
// Each answer is used once, and forgotten FRESH_MS after it was asked for (an answer never used has its
// body cancelled). One request per page while its answer is fresh, however often the pointer moves over
// the link. Livewire's own hover cache (wire:navigate.hover) is not used: it keeps a page 30 s
// and has no way to drop one after a save.
// `node --test tests/js/admin-nav-warm.test.mjs`.

export const WARM_DELAY_MS = 60;
export const FRESH_MS = 10000;
const WARM_HEADER = 'X-Bs-Nav-Warm';

// kept answers by page (origin + path + query): { at, seq, promise, timer }
const kept = new Map();
// hover/focus timers by page
const timers = new Map();
// writes on their way, and how many writes have started so far
let writes = 0;
let writeSeq = 0;
// the fetch the warm-up and every request it does not answer go to
let base = null;

// origin + path + query of a URL or a URI string
function pageKey(url) {
    const u = new URL(url, document.baseURI);
    return u.origin + u.pathname + u.search;
}

const isRead = (method) => /^(GET|HEAD)$/i.test(method ?? 'GET');

function wrote() {
    writes += 1;
    writeSeq += 1;
}

function written() {
    writes -= 1;
}

// an answer nobody will read: its body is not downloaded any further
function discard(response) {
    try {
        response.body?.cancel?.()?.catch?.(() => {});
    } catch {
        // already read or locked: nothing left to stop
    }
}

// forget `entry` if it is still the one kept for `key`, and cancel its answer's body (an entry handed to
// Livewire is no longer kept, so its answer is left alone)
function drop(key, entry) {
    if (kept.get(key) !== entry) {
        return;
    }
    kept.delete(key);
    clearTimeout(entry.timer);
    entry.promise.then(discard, () => {});
}

// the kept answer for `key` while it may be used, else null (an unusable one is forgotten)
function usable(key) {
    const entry = kept.get(key);
    if (entry && (entry.seq !== writeSeq || Date.now() - entry.at >= FRESH_MS)) {
        drop(key, entry);
        return null;
    }
    return entry ?? null;
}

// Ask the server for `link`'s page the way Livewire's navigate does, unless a fresh answer is kept.
export function warm(link) {
    const url = new URL(link.href, document.baseURI);
    const key = pageKey(url);
    if (! base || writes > 0 || key === pageKey(location.href) || usable(key)) {
        return;
    }
    const entry = { at: Date.now(), seq: writeSeq };
    entry.promise = base.call(window, url.pathname + url.search, { headers: { 'X-Livewire-Navigate': '1', [WARM_HEADER]: '1' } }).then((response) => {
        // the page came under this session, used or not: it counts for the session dialog (admin-session.js)
        window.bsSessionTouch?.(response);
        if (! response.ok || response.headers.get(WARM_HEADER) === 'skip') {
            discard(response);
            throw new Error(response.status);
        }
        return response;
    });
    // a failed answer is forgotten (and, unused, is nobody's error)
    entry.promise.catch(() => drop(key, entry));
    entry.timer = setTimeout(() => drop(key, entry), FRESH_MS);
    kept.set(key, entry);
}

// Put the warm-up on the window's fetch (before any other watcher, so they see the answers it serves as
// Livewire's own requests), and watch XHR for writes.
export function installWarm(win) {
    const original = win.fetch;
    if (original.bsNavWarm) {
        return;
    }
    base = original;
    const warmed = function (input, init) {
        if (! isRead(init?.method ?? input?.method)) {
            wrote();
            const request = original.apply(this, arguments);
            request.then(written, written);
            return request;
        }
        if (! new Headers(init?.headers).has('X-Livewire-Navigate')) {
            return original.apply(this, arguments);
        }
        const key = pageKey(input);
        clearTimeout(timers.get(key));
        timers.delete(key);
        const entry = usable(key);
        if (! entry) {
            return original.apply(this, arguments);
        }
        kept.delete(key);
        clearTimeout(entry.timer);
        // the very Response the server sent (url after redirects, status, headers, body); if the kept
        // request failed, Livewire's own request as it was sent
        return entry.promise.catch(() => original.call(this, input, init));
    };
    warmed.bsNavWarm = true;
    win.fetch = warmed;

    // An XHR write ends at its loadend, when send() throws, or when open() is called again while it is on
    // its way (that stops it without a loadend); each send counts once, with its own ending.
    const xhr = win.XMLHttpRequest.prototype;
    const { open, send } = xhr;
    xhr.open = function (method) {
        // open() first: one that throws (a bad method or address) leaves a write on its way still counted
        const opened = open.apply(this, arguments);
        this.bsEnd?.();
        this.bsWrite = ! isRead(method);
        return opened;
    };
    xhr.send = function () {
        if (! this.bsWrite) {
            return send.apply(this, arguments);
        }
        wrote();
        let ended = false;
        const end = () => {
            if (! ended) {
                ended = true;
                written();
                this.removeEventListener('loadend', end);
            }
        };
        this.addEventListener('loadend', end);
        try {
            const sent = send.apply(this, arguments);
            this.bsEnd = end;
            return sent;
        } catch (error) {
            end();
            throw error;
        }
    };
}

// the pointer or the focus came onto a marked link from outside it (enter), or left it
export function onHover(e, enter) {
    const link = e.target.closest?.('a[href][data-nav-warm]');
    if (! link || link.contains(e.relatedTarget)) {
        return;
    }
    const key = pageKey(link.href);
    clearTimeout(timers.get(key));
    timers.delete(key);
    if (enter) {
        timers.set(key, setTimeout(() => {
            timers.delete(key);
            warm(link);
        }, WARM_DELAY_MS));
    }
}

// a finger on a marked link: a touch screen has no hover (the mouse events it sends come only after the
// finger lifts, just before the click), so the page is asked for at once, while the finger is still down
export function onTouch(e) {
    const link = e.target.closest?.('a[href][data-nav-warm]');
    if (link) {
        warm(link);
    }
}

// a form sent the classic way (not through fetch) is a write too
export function onSubmit(e) {
    if (! isRead(e.submitter?.getAttribute('formmethod') ?? e.target.getAttribute('method'))) {
        writeSeq += 1;
    }
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    installWarm(window);
    for (const [type, enter] of [['mouseover', true], ['focusin', true], ['mouseout', false], ['focusout', false]]) {
        document.addEventListener(type, (e) => onHover(e, enter), true);
    }
    document.addEventListener('touchstart', onTouch, { capture: true, passive: true });
    document.addEventListener('submit', onSubmit, true);
}
