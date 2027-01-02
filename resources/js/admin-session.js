// The admin's error pages and the frame's connection notices (design board 25 "Trang lỗi quản trị").
//
// 1. Alpine.data('bsSession') — partials/session-guard.blade.php, in every admin frame:
//    - the session ends after `lifetime` seconds without a request to the server. Every page load,
//      every Livewire answer and every "Tiếp tục làm việc" writes the time to localStorage, so work
//      in any tab of this admin counts. Two minutes before the end a dialog counts down; Esc or
//      "Tiếp tục làm việc" keeps the session (one small request), "Đăng xuất" signs out. At 0:00 the
//      dialog says the session ended; "Đăng nhập lại" (Esc too) opens the sign-in, coming back here
//      after, and the text the editor keeps on this device stays for «Khôi phục».
//      Unsaved text kept on this device (admin-kept-keys.js) changes the second button: before the
//      end "Đăng xuất" asks first (signing out clears that text); after it «Xoá chữ và thoát» (shown
//      only then) asks, then asks the server whether the session is still signed in (the countdown
//      sees only this browser's requests: a storefront page, a preview or a download renews the
//      session too). Signed out: the text goes from this browser and the sign-in opens, with no
//      sign-out request (it would be refused). Still signed in: the normal sign-out request first,
//      with the form token that answer carries. The sign-in says once that the text was cleared and
//      remembers no page to come back to, so the next person to sign in starts at the first page.
//      When the server cannot say (no answer within 8 seconds counts as none), or still says signed in
//      after the sign-out, nothing is cleared and the dialog stays, so the member never believes they
//      left while still signed in: a red line above the two buttons says so (role="alert", on every
//      try), and the red button is busy while it waits. Esc while asking goes back a step.
//      Tab stays inside the dialog; focus goes back where it was when it closes.
//      The end is only what this browser can see, so for the dialog it gives way to anything newer:
//      activity from another tab (signed in again there, or used the admin) closes the ended dialog
//      and the countdown starts over. Requests other scripts make to the server under this session
//      (quick search, theme, uploads, a page loaded ahead on hover) count too: they hand their answer
//      to window.bsSessionTouch.
//    - offline: the strip "Mất kết nối…" with "Kiểm tra lại"; back online "Đã kết nối lại." for 3s. Whether the
//      line is lost is what a request found out (admin-online.js), never the browser's word alone.
//    - a notice the server left for this page (an unknown address sent here) shows once as a toast.
// 2. Livewire: a 419 answer (the page's form token expired) opens "Phiên đã hết hạn" instead of
//    the browser's own "This page has expired" box. "Tiếp tục làm việc" answered 419 does the same.
//    A 403 of a website that stopped being open (header X-Bs-Site-Closed) opens Alpine.data('bsSiteClosed')
//    (partials/site-closed.blade.php, on a website's pages): the box «Website đang tạm ngưng», and once it
//    is closed a strip at the top of the page (along the bottom edge in the full-screen page builder). Both
//    go once a later update goes through.
//    Both dialogs hold the focus with their own x-trap, so a form dialog behind them gives it up.
//    A page that stays while its session is made new (a new password, a new sign-in email) carries the
//    new form token in data-csrf on its component; the page takes it over (takeFormToken).
// 3. Error pages (errors/partials/view): "Tải lại trang", the 429 countdown that keeps "Thử lại" off
//    until the wait is over, "Sao chép mã" for the fault's reference, and on "Phiên đã hết hạn" the
//    same «Xoá chữ và thoát» as the dialog when this device keeps unsaved text (expiredExit).

import { clearAll as clearKept, hasAny as hasKept, keys as keptKeys, when as keptWhen } from './admin-kept-keys.js';
import { askNet, netOff, netReached } from './admin-online.js';

const ACTIVITY_KEY = 'bs-admin-activity';
// How long the exit waits for each answer before it counts as none (a request that hangs).
export const EXIT_WAIT_MS = 8000;
// Set by «Xoá và thoát» for the sign-in page of this tab to say once that the text was cleared.
export const WIPED_KEY = 'bs-wiped';

// Text the entry editor keeps on this device (admin-kept.js) goes when the member signs out: every
// form marked data-bs-signout (the user menu; the session dialog's "Đăng xuất" submits it too).
document.addEventListener('submit', (e) => {
    if (e.target instanceof Element && e.target.hasAttribute('data-bs-signout')) {
        clearKept();
    }
});
const WARN_SECONDS = 120;
// A dialog's own focus trap (x-trap) starts 15 ms after the dialog is drawn; until then a dialog behind
// that holds the focus takes it back.
const TRAP_STARTS_MS = 30;
// A dialog may open while the page in the builder's preview frame has the focus, where a browser loses the first
// call (bsTake, admin-builder-panel.js, there while the builder's script is).
export const takeFocus = (el) => (globalThis.bsTake ?? ((to) => to?.focus()))(el);
// How long the live region holds the strip's sentence: long enough to be announced.
const SAID_MS = 5000;

// Only a page of the signed-in admin counts its requests: a request on the sign-in page keeps no
// sign-in alive, so it must not close another tab's ended dialog.
let signedIn = false;

// An answer the server gave under this session, except "not signed in" (401), "the page's form token
// expired with the session" (419) and "the screen is locked" (423): a locked screen keeps no session alive.
function keptAlive(status) {
    return status > 0 && status !== 401 && status !== 419 && status !== 423;
}

// Any answer proves the line: a strip still up goes.
function heard(status) {
    if (status > 0) {
        netReached();
    }
}

// Another script's request reached the server (quick search, theme, uploads, a page loaded ahead):
// it calls window.bsSessionTouch?.(answer) with the answer (or { status }). A redirected answer does
// not count: an admin address answers with a redirect to the sign-in once the session is gone.
window.bsSessionTouch = (answer) => {
    heard(answer?.status);
    window.bsScreenRefused?.(answer); // an upload's answer never passes fetch (admin-screen-lock.js)
    if (signedIn && !answer?.redirected && keptAlive(answer?.status)) {
        markActivity();
    }
};

function readActivity() {
    try {
        const at = Number(localStorage.getItem(ACTIVITY_KEY));
        // a time ahead of this clock (another clock, or a written value) would hold the countdown off for good
        return Number.isFinite(at) && at > 0 && at <= Date.now() + 60_000 ? at : null;
    } catch {
        return null;
    }
}

function markActivity() {
    const now = Date.now();
    try {
        localStorage.setItem(ACTIVITY_KEY, String(now));
    } catch {
        // Private mode / blocked storage: this tab still keeps its own clock.
    }
    document.dispatchEvent(new CustomEvent('bs-session-activity', { detail: { at: now } }));
    return now;
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

// The form token `root` (a Livewire component's element, just redrawn) carries in data-csrf becomes the
// page's. Livewire and every script here read the frame's meta tag, which only a full load writes; the
// plain forms (sign out) that carried the token before get it too. Nothing happens on a frame without
// that tag: Livewire reads data-csrf itself there. Going back to a page kept from before brings its old
// token back with it, so the tokens replaced are remembered and replaced again (takeFormTokenAgain).
const replacedTokens = new Set();
let formToken = null;

export function takeFormToken(root) {
    const token = root?.getAttribute?.('data-csrf');
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (!token || !meta || meta.content === token) {
        return;
    }
    replacedTokens.add(meta.content);
    replacedTokens.delete(token);
    formToken = token;
    putFormToken(meta);
}

function putFormToken(meta) {
    meta.content = formToken;
    document.querySelectorAll('input[name="_token"]').forEach((input) => {
        if (replacedTokens.has(input.value)) {
            input.value = formToken;
        }
    });
}

function takeFormTokenAgain() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta && replacedTokens.has(meta.content)) {
        putFormToken(meta);
    }
}

function returnPath() {
    return window.location.pathname + window.location.search;
}

export function expiredUrl(base, signIn = false) {
    return `${base}?to=${encodeURIComponent(returnPath())}${signIn ? '&signin=1' : ''}`;
}

// Whether this host's session is still signed in to this admin, asked at the moment of the exit:
// { signedIn, token } (the token only when signed in), or null when the server gave no usable answer.
// A plain read, not activity: the countdown does not start over for it. It says it is the exit
// (X-Bs-Exit): a "signed out" answer then also makes the server forget the page to come back to
// (SessionController::state), so the next person to sign in here starts at the first page. The lock of the screen
// asks without it (`exit` false).
export async function serverState(url, exit = true) {
    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json', ...(exit ? { 'X-Bs-Exit': '1' } : {}) },
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual',
            signal: AbortSignal.timeout(EXIT_WAIT_MS),
        });
        if (!response.ok) {
            return null;
        }
        const body = await response.json();
        if (body?.signedIn === false) {
            return { signedIn: false, token: null };
        }
        if (body?.signedIn === true && typeof body.token === 'string' && body.token !== '') {
            return { signedIn: true, token: body.token };
        }
    } catch {
        // no network, or an answer that is not the state
    }

    return null;
}

// The user menu's sign-out request, with the session's current form token. True once the server
// answered it (it answers with a redirect to the sign-in, not followed here); the exit then asks
// serverState again, since a redirect alone does not prove the session ended.
export async function signOut(url, token) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': token, Accept: 'text/html' },
            credentials: 'same-origin',
            redirect: 'manual',
            signal: AbortSignal.timeout(EXIT_WAIT_MS),
        });

        return response.type === 'opaqueredirect' || response.ok;
    } catch {
        return false;
    }
}

// «Xoá và thoát» once the session ended, in the session dialog and on the "Phiên đã hết hạn" page: this
// browser's countdown ended, but only the server knows whether the session did, so it asks first.
//  - signed out: a sign-out request would only be refused; the kept text goes;
//  - still signed in: the normal sign-out request with the token that answer carries, then it asks again
//    and the text goes only once the server says signed out;
//  - no answer within EXIT_WAIT_MS (no network, a server fault, a request that hangs), a sign-out that
//    did not go through, or a server that still says signed in after it: nothing is cleared.
// `here()` is asked after each wait: false (the member went back, the dialog closed) stops the exit
// there, after the request in flight, with nothing more sent or cleared.
// 'wiped' (the text went, and the sign-in of this tab says so once), 'failed' or 'left'.
export async function exitWiping({ state, logout }, here) {
    let answer = await serverState(state);
    if (!here()) {
        return 'left';
    }
    if (answer?.signedIn) {
        const sent = await signOut(logout, answer.token);
        if (!here()) {
            return 'left';
        }
        answer = sent ? await serverState(state) : null;
        if (!here()) {
            return 'left';
        }
    }
    if (answer === null || answer.signedIn) {
        return 'failed';
    }
    clearKept();
    try {
        window.sessionStorage.setItem(WIPED_KEY, '1');
    } catch {
        // storage blocked: the sign-in opens without the notice
    }

    return 'wiped';
}

export function sessionGuard(cfg) {
    return {
        open: false,
        ended: false,
        kept: false,
        asking: false,
        // «Xoá và thoát» is waiting for the server (the red button is aria-busy, repeat clicks do nothing)
        exiting: false,
        // the last «Xoá và thoát» could not get the server's word: the red line above the two buttons
        exitFailed: false,
        // the last «Tiếp tục làm việc» got no word, or a fault, from a server that is there: the red line above the buttons
        extendFailed: false,
        clock: '2:00',
        net: 'none',
        live: '',
        lastAt: Date.now(),
        _timer: null,
        _okTimer: null,
        _returnFocus: null,
        _busy: false,
        // which «Xoá và thoát» run is current: going back, closing or asking again ends the older one
        _exitRun: 0,
        // the exit run with a request in flight (0: none)
        _wipeRun: 0,
        // what this component listens to, taken off by destroy()
        _off: [],

        init() {
            signedIn = Boolean(cfg.ping);
            this.lastAt = markActivity();
            // for what must not go on behind the «session ended» dialog (the picker's camera)
            const mark = (on) => document.documentElement.toggleAttribute('data-bs-session-ended', on);
            this.$watch('ended', mark);
            this._off.push(() => mark(false));

            const onActivity = (event) => this.seen(event.detail?.at ?? Date.now());
            const onStorage = (event) => {
                if (event.key === ACTIVITY_KEY) {
                    this.seen(readActivity() ?? Date.now());
                }
            };
            const onOffline = () => this.offline();
            const onOnline = () => this.online();
            for (const [on, type, run] of [[document, 'bs-session-activity', onActivity], [window, 'storage', onStorage], [window, 'bs-net-off', onOffline], [window, 'bs-net-on', onOnline]]) {
                on.addEventListener(type, run);
                this._off.push(() => on.removeEventListener(type, run));
            }

            this.startClock();
            if (netOff()) {
                this.net = 'off';
            }
            if (cfg.words?.notice && typeof window.bsToast === 'function') {
                window.bsToast({ text: cfg.words.notice });
            }
        },

        // Declared here, never set in init(): a key a component does not declare is written on the page shell
        // around it, where the next component's would replace it.
        destroy() {
            window.clearInterval(this._timer);
            window.clearTimeout(this._okTimer);
            this._off.splice(0).forEach((off) => off());
        },

        startClock() {
            if (cfg.warn) {
                window.clearInterval(this._timer);
                this._timer = window.setInterval(() => this.tick(), 1000);
            }
        },

        // Activity here or in another tab: the countdown starts over and an open dialog closes. After
        // the end too: newer activity means the session is in use again (the member signed in again in
        // another tab, or a request there kept it), so the exit is never offered over a live session.
        // True when the dialog gave way.
        seen(at) {
            if (at <= this.lastAt) {
                return false;
            }
            this.lastAt = at;
            if (this.ended && Date.now() - at >= cfg.lifetime * 1000) {
                // newer than what this tab saw, but itself older than a session lasts: still over
                return false;
            }
            if (this.ended) {
                this.startClock();
            }
            if (this.open) {
                this.close();
            }

            return true;
        },

        // The end as this tab saw it, checked against every tab's latest activity once more (a storage
        // event can come late, or never to a tab the browser froze). True when newer activity was found:
        // the dialog has closed and the step asked for must not run.
        caughtUp() {
            const at = readActivity();

            return at !== null && this.seen(at);
        },

        tick() {
            const left = Math.ceil(cfg.lifetime - (Date.now() - this.lastAt) / 1000);
            if (left > WARN_SECONDS) {
                return;
            }
            const shown = Math.max(0, left);
            this.clock = `${Math.floor(shown / 60)}:${String(shown % 60).padStart(2, '0')}`;
            if (shown === 0 && !this.ended) {
                this.ended = true;
                window.clearInterval(this._timer);
                const asked = this.asking;
                this.kept = hasKept();
                this.asking = this.asking && this.kept;
                // The step that asked, or the second button (shown after the end only with kept text),
                // has gone: the focus must not fall to the page behind.
                if (this.open && (asked !== this.asking || !this.kept)) {
                    this.focusFirst();
                }
                // The title and the question change under the focus, where a screen reader does not
                // read them again: say the end, and the step's new question while it asks.
                if (this.open) {
                    this.announce([cfg.words?.ended, this.asking ? cfg.words?.endedAsk : null].filter(Boolean).join('. '));
                }
            }
            if (!this.open) {
                this.show();
            }
        },

        show() {
            this._returnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            this.kept = hasKept();
            this.asking = false;
            this.exitFailed = false;
            this.extendFailed = false;
            this.open = true;
            this.focusFirst();
            // again once the dialog's own trap is on: a form dialog behind gave the focus back to itself
            this.$nextTick(() => window.setTimeout(() => this.open && this.focusFirst(), TRAP_STARTS_MS));
        },

        // The dialog is read now: a click on a step's button removes that step (and the button) before
        // the next tick, so the lookup must not start from it.
        focusFirst() {
            const dlg = this.$refs.dlg;
            this.$nextTick(() => takeFocus((dlg ?? this.$refs.dlg)?.querySelector('[data-te-first]')));
        },

        close() {
            this._exitRun++;
            this.exiting = false;
            this.open = false;
            this.ended = false;
            this.asking = false;
            this.exitFailed = false;
            const back = this._returnFocus;
            this._returnFocus = null;
            this.$nextTick(() => back?.isConnected && back.focus());
        },

        // At 0:00 the dialog has already said the session ended: "Đăng nhập lại" opens the sign-in
        // straight away (the server remembers this page to come back to), never a second notice.
        // No answer: once more by itself when the line turns out to be there, then the red line; the strip
        // says it when the line is lost.
        async extend(again = false) {
            if (this.ended || !cfg.ping) {
                this.go(expiredUrl(cfg.expired, this.ended));
                return;
            }
            if (this._busy) {
                return;
            }
            this._busy = true;
            const step = ++this._exitRun; // signing out, going back a step or a newer press is the newer choice
            const here = () => step === this._exitRun && this.open && !this.ended;
            this.extendFailed = false;
            try {
                const response = await fetch(cfg.ping, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
                    credentials: 'same-origin',
                    // a redirect is not followed: it goes to the sign-in, whose page would read as "kept"
                    redirect: 'manual',
                    // a ping that hangs gives up like the exit's requests, so it never holds the exit back
                    signal: AbortSignal.timeout(EXIT_WAIT_MS),
                });
                netReached(); // an answer, a redirect not followed (status 0) too
                // This page's form token is no longer the session's: the session ended, or it is another
                // one (signed in again in another tab). Like a Livewire 419, the page that says so and
                // signs in again, never this dialog's end, which would offer the exit over a live session.
                // A redirect means the same: the session was signed out (a password change, a device
                // removed) and the server sends the request to the sign-in.
                if (response.status === 419 || response.type === 'opaqueredirect') {
                    this.go(expiredUrl(cfg.expired));
                    return;
                }
                if (response.status === 401) {
                    this.ended = true;
                    window.clearInterval(this._timer);
                    return;
                }
                if (response.ok) {
                    this.lastAt = markActivity();
                    this.close();
                    this.announce(cfg.words?.extended);
                } else if (here()) {
                    this.extendFailed = true;
                }
            } catch {
                askNet().then((there) => {
                    if (there === false || !here()) {
                        return;
                    }
                    if (again) {
                        this.extendFailed = true;
                    } else {
                        this.extend(true);
                    }
                });
            } finally {
                this._busy = false;
            }
        },

        logout() {
            this.announce(cfg.words?.logout);
            this.$refs.logoutForm?.requestSubmit();
        },

        // The second button: "Đăng xuất" before the end, «Xoá chữ và thoát» after it. Both clear the
        // text kept on this device, so with any kept they ask first; with none, "Đăng xuất" signs out
        // at once (and «Xoá chữ và thoát» is not shown).
        secondary() {
            this._exitRun++;
            this.exiting = false;
            this.extendFailed = false;
            this.exitFailed = false;
            if (this.ended && this.caughtUp()) {
                return;
            }
            this.kept = hasKept();
            if (this.kept) {
                this.asking = true;
                this.focusFirst();
                return;
            }
            if (!this.ended) {
                this.logout();
                return;
            }
            // The kept text went meanwhile (another tab signed out or cleared it): the button goes with
            // it, the focus to the main one.
            this.focusFirst();
        },

        // «Quay lại»: the step before, focus on its main button.
        back() {
            this._exitRun++;
            this.exiting = false;
            this.exitFailed = false;
            this.asking = false;
            this.focusFirst();
        },

        // the current exit run still waits for an answer (a run the member left does not count)
        exitWaits() {
            return this._wipeRun !== 0 && this._wipeRun === this._exitRun;
        },

        // «Xoá và đăng xuất» signs out as before (the form clears the kept text). «Xoá và thoát»: the
        // exit that asks the server first (exitWiping). When the server cannot say, nothing is cleared
        // and the dialog stays on this step with the red line above its two buttons (role="alert", so a
        // screen reader says it on every try: it goes while the next try waits); «Xoá và thoát» tries
        // again, «Quay lại» or Esc goes back and the line goes with it. The frame's lost-connection
        // strip shows too when the line is lost. Activity from another tab while it waits (the dialog closed, the clock started
        // over), or the member going back a step: it stops there; the last choice wins.
        // Wiped: the sign-in opens and says once that the text was cleared. No page to come back to:
        // whoever signs in next on this device starts at the first page, not on the last member's
        // screen, and Back does not return to this one.
        async wipe() {
            if (!this.ended) {
                this.announce(cfg.words?.logoutWiped);
                this.$refs.logoutForm?.requestSubmit();
                return;
            }
            // a ping in flight, or the current exit still waiting, blocks a second exit; an exit the
            // member already left («Quay lại», asking again) does not: this click starts the current run
            if (this._busy || this.exitWaits()) {
                return;
            }
            // still this run, on the step that asked, after each wait: going back and asking again
            // starts a new question, never this run's answer
            const run = ++this._exitRun;
            this._wipeRun = run;
            this.exiting = true;
            this.exitFailed = false;
            const here = () => run === this._exitRun && this.open && this.ended && this.asking;
            try {
                const result = await exitWiping(cfg, here);
                if (result === 'failed') {
                    askNet(); // the strip is for a lost line, not for a server that answered with a fault
                    this.exitFailed = true;
                } else if (result === 'wiped') {
                    this.go(`${cfg.expired}?signin=1`, true);
                }
            } finally {
                if (this._wipeRun === run) {
                    this._wipeRun = 0;
                    this.exiting = false;
                }
            }
        },

        // `replace`: the page left is dropped from this tab's history (the exit).
        go(url, replace = false) {
            if (replace) {
                window.location.replace(url);
            } else {
                window.location.assign(url);
            }
        },

        onKey(event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                if (this.asking) {
                    this.back();
                } else {
                    this.extend();
                }
            } else if (event.key !== 'Tab') {
                event.stopPropagation(); // no shortcut of the page behind answers a key pressed here
            }
        },

        offline() {
            window.clearTimeout(this._okTimer);
            this.net = 'off';
        },

        online() {
            if (this.net !== 'off') {
                return;
            }
            this.net = 'ok';
            this.announce(cfg.words?.back);
            window.clearTimeout(this._okTimer);
            this._okTimer = window.setTimeout(() => {
                this.net = 'none';
            }, 3000);
        },

        // "Kiểm tra lại": asks now; the strip stays (and says so) while the line is down.
        async recheck() {
            if (await askNet() === false) {
                this.announce(cfg.words?.still);
            }
        },

        announce(text) {
            if (!text) {
                return;
            }
            this.live = '';
            this.$nextTick(() => {
                this.live = text;
            });
        },
    };
}

// 2. Alpine.data('bsSupportBar') — partials/support-bar.blade.php, while platform staff are signed in
// as a member: counts down the seconds the server says are left (never the device clock), turns into "Sắp hết giờ" for the
// last two minutes, and at 0:00 reloads the page so the server ends the session on record.
function supportBar({ left, words }) {
    const start = performance.now();
    return {
        words,
        left,
        timer: null,
        sizer: null,
        init() {
            this.tick();
            this.timer = setInterval(() => this.tick(), 1000);
            // The bar wraps on a narrow screen or a large text size; the topbar and everything that sticks
            // under it follow its real height (the stylesheet's 3rem is the one-line height).
            const root = document.documentElement.style;
            this.sizer = new ResizeObserver(() => root.setProperty('--support-bar-h', Math.ceil(this.$el.getBoundingClientRect().height) + 'px'));
            this.sizer.observe(this.$el);
        },
        destroy() {
            clearInterval(this.timer);
            this.sizer?.disconnect();
            document.documentElement.style.removeProperty('--support-bar-h');
        },
        tick() {
            this.left = Math.max(0, left - Math.floor((performance.now() - start) / 1000));
            if (this.left === 0) {
                clearInterval(this.timer);
                window.location.reload();
            }
        },
        get warn() {
            return this.left <= 120;
        },
        get clock() {
            const mm = String(Math.floor(this.left / 60)).padStart(2, '0');
            return mm + ':' + String(this.left % 60).padStart(2, '0');
        },
        get aria() {
            return this.words.aria.replace(':m', String(Math.floor(this.left / 60))).replace(':s', String(this.left % 60));
        },
    };
}

// Alpine.data('bsWiped') — the sign-in page after «Xoá và thoát»: «Đã xoá chữ chưa lưu trên máy này.»
// once (the flag goes as it is read, so a reload or the next sign-in does not repeat it).
export function takeWiped() {
    try {
        if (window.sessionStorage.getItem(WIPED_KEY) !== '1') {
            return false;
        }
        window.sessionStorage.removeItem(WIPED_KEY);

        return true;
    } catch {
        return false;
    }
}

function wipedNotice() {
    return {
        on: false,
        init() {
            this.on = takeWiped();
        },
    };
}

// Whether a person asked for a request: a pointer, key or field event of theirs in the last second (not on
// the paused-website box itself), and more in it than a poll or the editor saving by itself.
let actedAt = -Infinity;

export function noteAction(event) {
    if (event.isTrusted && !event.target?.closest?.('[data-stale-ui]')) {
        actedAt = Date.now();
    }
}

// pointerup, dragend and drop: a drag held for longer than the second ends the person's action with one of them.
['pointerdown', 'pointerup', 'keydown', 'click', 'input', 'change', 'dragend', 'drop'].forEach((type) => document.addEventListener(type, noteAction, true));

// The page builder's preview is another document: what the person does in it is told by the builder.
window.bsPersonActed = () => {
    actedAt = Date.now();
    window.bsScreenUsed?.(); // and counts as use (admin-screen-lock.js)
};

export function askedByPerson(messages) {
    const asked = Array.from(messages ?? []).flatMap((m) => Array.from(m.actions)).filter((a) => a.metadata?.type !== 'poll');
    // Livewire sends a `$commit` along with the editor's own save for every part inside it that reads the editor's values.
    const byItself = asked.some((a) => a.name === 'autosave') ? ['autosave', '$commit'] : [];

    return Date.now() - actedAt < 1000 && asked.some((a) => !byItself.includes(a.name));
}

// The box opens on the first refusal, whoever asked; once closed, again only for a person's own action.
export function siteClosed() {
    return {
        kind: null,
        shut: false,
        // the live region holds the strip's sentence only while it is being announced
        speaking: false,
        // where the focus goes back to, the first that can take it
        _back: [],
        _saidTimer: null,
        // what this component listens to, taken off by destroy()
        _off: [],

        init() {
            const onRefused = (event) => {
                event.preventDefault(); // Livewire's own box stays shut
                this.refused(event.detail);
            };
            const onOpen = () => this.opened();
            // The screen's own word on the refused request («not translated, try again later») would lie over
            // the box and tell the same refusal another way. The capture runs before what shows the toast.
            const onToast = (event) => {
                if (this.kind !== null && !this.shut) {
                    event.stopImmediatePropagation();
                }
            };
            for (const [type, run, capture] of [['bs-site-closed', onRefused, false], ['bs-site-open', onOpen, false], ['bs-toast', onToast, true]]) {
                window.addEventListener(type, run, capture);
                this._off.push(() => window.removeEventListener(type, run, capture));
            }
        },

        // declared here, as in sessionGuard
        destroy() {
            window.clearTimeout(this._saidTimer);
            this._off.splice(0).forEach((off) => off());
        },

        // `from`: what held the focus when the refused request was sent. The wait turns a button off, which
        // drops its focus; a person who went on to another field meanwhile goes back to that field.
        refused({ reader, person, from }) {
            const first = this.kind === null;
            const kind = ['owner', 'hold', 'member'].includes(reader) ? reader : 'closed';
            const changed = kind !== this.kind;
            this.kind = kind;
            if (first || (this.shut && person)) {
                this.shut = false;
                this._back = [document.activeElement, from].filter((el) => el instanceof HTMLElement && el !== document.body);
                this.focusFirst();
            } else if (changed) {
                if (this.shut) {
                    this.speak(); // the strip says something else now
                } else {
                    this.focusFirst(); // the buttons were redrawn
                }
            }
        },

        // An update sent after the last refusal went through: the website is open again.
        opened() {
            const boxWasUp = this.kind !== null && !this.shut;
            const onStrip = document.activeElement?.closest('.te-strip[data-stale-ui]');
            this.kind = null;
            this.shut = false;
            if (boxWasUp || onStrip) {
                this.giveBack(onStrip ? document.querySelector('h1') : null);
            }
        },

        later(run) {
            this.$nextTick(() => window.setTimeout(run, TRAP_STARTS_MS));
        },

        focusFirst() {
            this.later(() => takeFocus(this.$refs.dlg?.querySelector('[data-te-first]')));
        },

        // `title`: the page's heading, for a strip that goes with the focus when nothing kept can take it
        giveBack(title) {
            this.later(() => {
                if (!this._back.some((el) => (el.focus(), el === document.activeElement)) && title) {
                    title.tabIndex = -1;
                    title.focus({ preventScroll: true });
                }
            });
        },

        close() {
            this.shut = true;
            this.speak();
            this.giveBack();
        },

        speak() {
            this.speaking = false;
            window.clearTimeout(this._saidTimer);
            this.$nextTick(() => {
                this.speaking = true;
                this._saidTimer = window.setTimeout(() => {
                    this.speaking = false;
                }, SAID_MS);
            });
        },

        // In the page builder the strip lies along the bottom edge and the builder ends above it (the two
        // stylesheets), so they follow its height as it wraps; gone with the strip.
        measureStrip(strip) {
            if (typeof window.ResizeObserver !== 'function') {
                return;
            }
            const root = document.documentElement.style;
            new window.ResizeObserver(() => {
                if (strip.isConnected && strip.offsetHeight > 0) {
                    root.setProperty('--stale-strip-h', strip.offsetHeight + 'px');
                } else {
                    root.removeProperty('--stale-strip-h');
                }
            }).observe(strip);
        },

        reload() {
            window.location.reload();
        },

        onKey(event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation(); // a drawer behind must not close on what was typed in it
                this.close();
            } else if (event.key !== 'Tab') {
                event.stopPropagation(); // nor a shortcut of the page answer, such as «Ctrl + Enter» of the AI writer
            }
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('bsSession', sessionGuard);
    window.Alpine.data('bsSiteClosed', siteClosed);
    window.Alpine.data('bsSupportBar', supportBar);
    window.Alpine.data('bsWiped', wipedNotice);
});

document.addEventListener('livewire:navigated', takeFormTokenAgain);

// Refusals that named a reader so far. Only an update sent after the last of them shows, by going
// through, that the website is open again.
let refusals = 0;

// A Livewire answer is a request the server counted; a 419 means the form token expired with the
// session — open "Phiên đã hết hạn" (which signs in again and comes back) instead of Livewire's box.
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morphed', ({ el }) => takeFormToken(el));
    window.Livewire.interceptRequest(({ request, onResponse, onError }) => {
        const person = askedByPerson(request?.messages); // judged as it is sent, not when it is answered
        const from = document.activeElement; // read before the wait turns the pressed button off
        const sentAfter = refusals;
        onResponse(({ response }) => {
            heard(response.status);
            if (signedIn && keptAlive(response.status)) {
                markActivity();
            }
            if (refusals > 0 && sentAfter === refusals && response.ok && !response.redirected) {
                delete window.bsClosedRefusal; // a later refusal is the caller's own to tell
                window.dispatchEvent(new CustomEvent('bs-site-open'));
            }
        });
        onError(({ response, body, preventDefault }) => {
            const reader = response.status === 403 ? response.headers?.get('X-Bs-Site-Closed') : null;
            if (reader) {
                refusals++;
                window.bsClosedRefusal = body; // the caller's own catch of this answer says nothing more (page builder)
                const refused = new CustomEvent('bs-site-closed', { cancelable: true, detail: { reader, person, from } });
                if (!window.dispatchEvent(refused)) {
                    preventDefault();
                }
                return;
            }
            if (response.status !== 419) {
                return;
            }
            const base = document.querySelector('meta[name="bs-session-expired"]')?.content;
            if (base) {
                preventDefault();
                window.location.assign(expiredUrl(base));
            }
        });
    });
});

// ── Error pages ─────────────────────────────────────────────────────────────────────────────────

function liveRegion() {
    return document.querySelector('[data-te-live]') ?? document.querySelector('.te-in [aria-live]');
}

function sayOnPage(text) {
    const region = liveRegion();
    if (!region || !text) {
        return;
    }
    region.textContent = '';
    window.setTimeout(() => {
        region.textContent = text;
    }, 50);
}

// 429: the line, the button's tooltip and its state follow the wait; at 0 "Thử lại" turns on.
function startCountdown(view) {
    let left = Math.max(0, Number(view.dataset.teRetry) || 0);
    const line = view.querySelector('[data-te-line]');
    const button = view.querySelector('[data-te-action="retry"]');
    const why = view.querySelector('[data-te-why]');
    const fill = (template) => (template ?? '').replace('__N__', String(left));

    const draw = () => {
        if (left > 0) {
            if (line) {
                line.textContent = fill(view.dataset.teWait);
            }
            if (button) {
                button.setAttribute('aria-disabled', 'true');
                button.title = fill(view.dataset.teBtnWait);
            }
            return;
        }
        if (line) {
            line.textContent = view.dataset.teDone ?? '';
        }
        if (button) {
            button.removeAttribute('aria-disabled');
            button.removeAttribute('aria-describedby');
            button.title = view.dataset.teBtnReady ?? '';
        }
        if (why) {
            why.hidden = true;
        }
        sayOnPage(view.dataset.teLiveDone);
    };

    draw();
    if (left === 0) {
        return;
    }
    const timer = window.setInterval(() => {
        left -= 1;
        draw();
        if (left <= 0 || !view.isConnected) {
            window.clearInterval(timer);
        }
    }, 1000);
}

async function copyCode(button) {
    const code = button.dataset.teCopy ?? '';
    let copied = false;
    try {
        await navigator.clipboard.writeText(code);
        copied = true;
    } catch {
        copied = false;
    }
    const text = copied ? button.dataset.teCopied : button.dataset.teCopyFailed;
    if (copied && typeof window.bsToast === 'function') {
        window.bsToast({ text });
    }
    sayOnPage(text);
}

// The newest time this device kept unsaved text at (admin-kept.js writes { at, values }), or null.
function keptSince() {
    let newest = null;
    keptKeys().forEach((key) => {
        try {
            const at = Date.parse(JSON.parse(window.localStorage.getItem(key) ?? '')?.at);
            if (Number.isFinite(at) && (newest === null || at > newest)) {
                newest = at;
            }
        } catch {
            // not a record the editor wrote
        }
    });

    return newest;
}

// "Phiên đã hết hạn" (419) with the dialog's states (design board 25). Only this device knows whether it
// keeps unsaved text, so the server draws the page as for none («Đăng nhập lại» only) with the other
// states hidden, and this shows them when there is some: the line for kept text, «Xoá chữ và thoát»
// and the preview of «Khôi phục». «Xoá chữ và thoát» asks first in place of the buttons, focus on
// «Quay lại» (which goes back, focus on «Xoá chữ và thoát»); «Xoá và thoát» reads «Đang xoá…» and is
// aria-busy while it asks the server (exitWiping, as the dialog), repeat clicks do nothing. Wiped: the
// line says so, «Mở màn đăng nhập» takes the main button's place and the focus, with the preview of
// the sign-in's one-time notice. The server could not say: nothing cleared, this step stays with the
// red line (role="alert", inserted from its <template> so it is announced, as the dialog's x-if) above
// its two buttons; «Xoá và thoát» tries again, «Quay lại» drops it. The «Khôi phục» preview's time is
// the editor's: the site's zone and day format (data-te-kept-zone, data-te-kept-format).
// Nothing is asked of the server before «Xoá và thoát».
export function expiredExit(view) {
    const pick = (name) => view.querySelector(`[data-te-${name}]`);
    const line = view.querySelector('[data-te-line]');
    const login = pick('login');
    const acts = login?.closest('.te-acts');
    const open = pick('open-login');
    const leave = pick('exit-ask');
    const ask = pick('ask');
    const back = pick('ask-back');
    const go = pick('ask-go');
    const err = pick('ask-err');
    const wiped = pick('wiped');
    const restore = pick('restore');
    const cfg = { state: view.dataset.teExitState, logout: view.dataset.teExitLogout };
    let step = 'idle';
    let run = 0;
    if (!hasKept() || !line || !acts || !open || !leave || !ask || !back || !go || !err?.content || !wiped) {
        return;
    }

    // the newest kept time as the editor's «Khôi phục» band will show it: the site's zone and day format
    const since = keptSince();
    const stamp = since === null ? '' : keptWhen(since, { zone: view.dataset.teKeptZone, format: view.dataset.teKeptFormat, lang: document.documentElement.lang });
    const restoreLine = restore?.querySelector('[data-te-restore-line]');
    if (restoreLine && stamp !== '') {
        restoreLine.textContent = (restoreLine.dataset.teTpl ?? '').replace('__T__', stamp);
    }
    // the red line, inserted from its <template> when the server could not say and removed otherwise
    let failLine = null;
    const goLabel = go.querySelector('[data-te-go-label]');

    const draw = () => {
        const asking = step === 'ask' || step === 'busy' || step === 'fail';
        const done = step === 'done';
        line.textContent = (done ? view.dataset.teLineWiped : view.dataset.teLineKept) ?? line.textContent;
        acts.hidden = asking;
        login.hidden = done;
        open.hidden = !done;
        leave.hidden = done;
        ask.hidden = !asking;
        if (step === 'fail' && failLine === null) {
            failLine = err.content.firstElementChild?.cloneNode(true) ?? null;
            if (failLine) {
                err.after(failLine);
            }
        } else if (step !== 'fail' && failLine !== null) {
            failLine.remove();
            failLine = null;
        }
        if (step === 'busy') {
            go.setAttribute('aria-busy', 'true');
        } else {
            go.removeAttribute('aria-busy');
        }
        go.querySelector('[data-te-go-idle]')?.toggleAttribute('hidden', step === 'busy');
        go.querySelector('[data-te-go-busy]')?.toggleAttribute('hidden', step !== 'busy');
        if (goLabel) {
            goLabel.textContent = (step === 'busy' ? goLabel.dataset.teBusy : goLabel.dataset.teIdle) ?? goLabel.textContent;
        }
        wiped.hidden = !done;
        if (restore) {
            restore.hidden = done || stamp === '';
        }
    };

    leave.addEventListener('click', (event) => {
        event.preventDefault();
        step = 'ask';
        draw();
        back.focus();
    });
    back.addEventListener('click', (event) => {
        event.preventDefault();
        run += 1;
        step = 'idle';
        draw();
        leave.focus();
    });
    go.addEventListener('click', async (event) => {
        event.preventDefault();
        if (step === 'busy') {
            return;
        }
        const mine = ++run;
        step = 'busy';
        draw();
        const result = await exitWiping(cfg, () => mine === run && step === 'busy');
        if (result === 'left') {
            return;
        }
        step = result === 'wiped' ? 'done' : 'fail';
        draw();
        if (step === 'done') {
            // The address still names the page to come back to (?to=…): a reload, or Back from the
            // sign-in, would ask the server to keep it again for whoever signs in next on this device.
            window.history?.replaceState?.(window.history.state, '', window.location.pathname);
            open.focus();
            sayOnPage(view.dataset.teLineWiped);
        }
    });

    draw();
}

function initErrorPages() {
    document.querySelectorAll('[data-te-page]').forEach((view) => {
        if (view.dataset.teReady === '1') {
            return;
        }
        view.dataset.teReady = '1';

        if (view.dataset.teRetry !== undefined) {
            startCountdown(view);
        }
        if (view.dataset.teExitState !== undefined) {
            expiredExit(view);
        }

        view.addEventListener('click', (event) => {
            const action = event.target.closest('[data-te-action]');
            if (action) {
                event.preventDefault();
                if (action.getAttribute('aria-disabled') === 'true') {
                    return;
                }
                window.location.reload();
                return;
            }
            const copy = event.target.closest('[data-te-copy]');
            if (copy) {
                event.preventDefault();
                copyCode(copy);
            }
        });
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initErrorPages);
} else {
    initErrorPages();
}
document.addEventListener('livewire:navigated', initErrorPages);
