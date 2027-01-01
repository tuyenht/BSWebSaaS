// «Khóa màn hình» (board 01): the browser's half of a locked session. The server is the lock (ScreenLock,
// RequireUnlockedScreen); this covers the open tabs of the same admin and asks for the unlock. A tab that shows a
// page without the admin's frame (a preview) has no box: it stays as it is, and is refused when it is loaded again.
//
//  - lock() covers this tab first, then tells the server; a request that fails is sent again (when the
//    connection returns, every RETRY_MS, and after an unlock that did not succeed) while the cover stays, until
//    nobody is signed in or a later sign-in has opened its page. A page whose form token is no longer the session's
//    (a new password, or a sign-in in another tab, since it was opened) asks for the live one and sends again: what
//    shows as locked is locked, whoever is signed in by then. window.bsLockScreen is the menu's call.
//  - The lock is kept in localStorage as { key, locked, by, opened, at }: `key` names the session it is about, `by` the
//    member whose proof the server has just taken (an unlock alone writes it, everything else leaves it empty),
//    `opened` counts the unlocks of this browser, `at` is when that proof was given. Other tabs, a page
//    restored by Back and a page loaded before the server knew are covered by it. A tab opens again only for the
//    key it was covered for and by its own member's proof, so a later sign-in on this device never uncovers the page of an
//    earlier one, and a covered tab that is given another member's page is loaded again; signing out
//    leaves the lock kept for the same reason, and a page of another session replaces it. An unlock names the
//    member the page was drawn for, and the server refuses it for anyone else signed in since.
//  - An answer 423 with the header X-Bs-Screen-Locked covers the tab, unless a tab unlocked since the request was
//    sent: it then tells of a lock that is over. A page without the box (a sign-in page opened before the lock) is
//    loaded again and gets it. A lock page that arrives after an unlock covers the tabs once more.
//  - The cover is a native modal dialog, over whatever else is open, and the rest of the page is hidden and out of
//    reach (admin-screen-lock.css). Keys and focus events never get past the window while it is up, so no dialog's own
//    trap, shortcut or «close on Esc» behind it acts. What is typed and open stays as it is.
//
//  - Without use for the minutes the website's owner chose (IdleLock, `data-idle-lock` on the page), check() locks
//    the screen. Use is a key, words put in, a press, a touch, the wheel or a pointer that moves, in any admin tab of
//    this browser; the time of the last one is kept in localStorage as { key, minutes, page, at }, where the newest page (`page`: when
//    the server drew it) says the minutes for every tab. Times are compared, never ticks counted, and before
//    anything counts as use, so a computer that slept is locked by the first move. A time ahead of the clock is now.
//    Counting begins again with an unlock and with the first page of another session. The key that finds the time up
//    goes no further (one typed in the page builder's preview still acts there). A tab left from an earlier sign-in
//    follows the newest page's minutes, also when that says none.
//
// The state is the tab's, not the component's: wire:navigate changes the body, and the new page's box takes it over.

import { hasAny as hasKept } from './admin-kept-keys.js';
import { EXIT_WAIT_MS, expiredUrl, serverState, takeFocus } from './admin-session.js';

export const MARK = 'bs-admin-lock';
export const HEADER = 'X-Bs-Screen-Locked';
export const RETRY_MS = 15_000;
export const USE = 'bs-admin-use';
export const CHECK_MS = 5_000; // between two looks at the time, and between two writes of it
const SAME_MS = 1_000;
const COVERED = 'data-bs-covered';
const SHOWN_MS = 50;

let box = null; // the box of the page on show; none on a page without one
let boxes = 0;
let urls = {}; // the addresses the box asks
let covered = false;
let coveredFor = null; // the key it was covered for
let coveredBy = null; // the member whose page was covered
let leaving = false; // the page on show must not be shown: it is asked for again
let back = null; // where the focus was
let scrolled = [0, 0]; // and the page
let unlocks = 0; // this tab's own, for a browser that keeps nothing
const sentAt = new WeakMap(); // which unlock an answer's request came after
let pending = false; // the server has not taken the lock yet
let covers = 0; // a proof opens the cover it was typed on, never a later one
const proofs = []; // the covers whose proof is on its way
let presses = 0; // an answer to an earlier press says nothing of a later one
let sending = null;
let retry = null;
let idle = { key: null, minutes: 0, page: 0, at: 0 }; // as kept for the tabs; this tab's own where storage is refused
let shared = true;
let wrote = 0; // the last use written down: a page that only loads does not hold the next one back
let looked = 0;
let spot = null; // where the pointer was: the page moving under it is no use
let clock = null;

// Alpine hands each call a `this` of its own, so two of them are compared by their element.
function onShow(one) {
    return box !== null && box.$root === one.$root;
}

function readMark() {
    try {
        const mark = JSON.parse(window.localStorage.getItem(MARK));

        return typeof mark?.key === 'string' ? { key: mark.key, by: mark.by ?? null, locked: mark.locked === true, opened: Number(mark.opened) || 0, at: Number(mark.at) || 0 } : null;
    } catch {
        return null;
    }
}

// `by`: the member who has just proved who they are, on an unlock alone; `at`: when.
function writeMark(key, locked, by = null, at = undefined) {
    if (by !== null) {
        learn();
        idle.at = Math.max(idle.at, at);
        keepUse();
    }
    try {
        window.localStorage.setItem(MARK, JSON.stringify({ key, locked, by, opened: (readMark()?.opened ?? 0) + (by === null ? 0 : 1), at }));
    } catch {
        // storage blocked: the other tabs are covered by their next answer from the server
    }
}

// A record whose `page` is ahead of the server's time is believed until that time is reached.
function readUse() {
    try {
        const kept = shared ? JSON.parse(window.localStorage.getItem(USE)) : null;

        return [kept?.minutes, kept?.page, kept?.at].every((n) => Number.isFinite(n) && n >= 0) ? kept : null;
    } catch {
        return null;
    }
}

function keepUse() {
    if (!idle.minutes && !readUse()) {
        return; // off, and nothing to take back
    }
    wrote = idle.at;
    try {
        window.localStorage.setItem(USE, JSON.stringify(idle));
        shared = true;
    } catch {
        shared = false; // this tab counts for itself
    }
}

// The newest page's minutes and the last use in any tab. Answers the time it is.
function learn() {
    const now = Date.now();
    const kept = readUse();
    const at = Math.max(idle.at, kept?.at ?? 0);
    idle = { ...(kept?.page >= idle.page ? kept : idle), at: Math.min(at, now) };
    let changed = at > now;
    document.querySelectorAll('[data-idle-lock]').forEach((el) => {
        const [minutes, page] = el.getAttribute('data-idle-lock').split(':').map(Number);
        if (box && page > idle.page) {
            idle = { key: box.key, minutes, page, at: idle.key === box.key && idle.minutes ? idle.at : now };
            changed = true;
        }
    });
    if (changed || (idle.at > (kept?.at ?? 0) && Math.abs(now - wrote) >= CHECK_MS)) {
        keepUse();
    }
    if (!idle.minutes) {
        window.clearInterval(clock);
        clock = null;
    } else {
        clock ??= window.setInterval(check, CHECK_MS);
    }

    return now;
}

// Locks when the time without use is up. True while it is being counted.
function check() {
    if (!box || box.alone || covered || leaving) {
        return false;
    }
    const now = learn();
    // a tab left from an earlier sign-in lets the live session's tabs lock first
    const wait = idle.key === box.key ? 0 : 2 * CHECK_MS;
    if (idle.minutes && now - idle.at >= idle.minutes * 60_000 + wait) {
        window.bsLockScreen();

        return false;
    }

    return idle.minutes > 0;
}

// What the page must not get when it is the use that finds the time up: a key, or a click with no press before it.
const HELD = ['keydown', 'click'];

/** Something the person did. Events of scripts, and a pointer that rests while the page moves, are none. */
export function used(event) {
    const now = Date.now();
    const open = !covered;
    if (Math.abs(now - looked) < SAME_MS || !event.isTrusted) {
        return;
    }
    if (event.type === 'pointermove') {
        const was = spot;
        spot = `${event.screenX}:${event.screenY}`;
        if (was === null || was === spot) {
            return;
        }
    }
    looked = now;
    if (check()) {
        idle.at = now;
        if (Math.abs(now - wrote) >= CHECK_MS) {
            keepUse();
        }
    } else if (open && covered && HELD.includes(event.type)) {
        event.stopImmediatePropagation(); // neither a shortcut or a button of the page nor a letter in the box
        event.preventDefault();
    }
}

// Changes with every unlock, here or in another tab. A count, so no clock is asked.
function lastUnlock() {
    return `${unlocks}:${readMark()?.opened ?? 0}`;
}

function cover(key) {
    if (!box) {
        return;
    }
    const first = !covered;
    if (first) {
        covered = true;
        covers += 1;
        coveredFor = key;
        coveredBy = box.member;
        back = document.activeElement;
        scrolled = [window.scrollX, window.scrollY];
    }
    document.documentElement.setAttribute(COVERED, '');
    box.raise(first);
}

function uncover() {
    if (!covered) {
        return;
    }
    unlocks += 1;
    pending = false;
    window.clearTimeout(retry);
    if (box.alone || leaving) {
        window.location.reload(); // the page asked for; the box stays until it is there

        return;
    }
    covered = false;
    document.documentElement.removeAttribute(COVERED);
    box.lower();
    window.scrollTo(...scrolled);
    const to = back;
    back = null;
    if (to?.isConnected && to !== document.body) {
        // the page stays where it is: a plain focus() scrolls, even to a button in the sticky topbar
        const give = () => to.focus({ preventScroll: true });
        give();
        // a part of the page that fades its changes takes the focus only once it has begun to show again
        window.setTimeout(() => !covered && document.activeElement === document.body && give(), SHOWN_MS);
    }
}

// `restored`: the page comes from the back/forward cache, as it was left.
function follow(restored = false) {
    const mark = readMark();
    if (!box || !mark) {
        return;
    }
    if (mark.locked) {
        cover(mark.key);
    } else if (covered) {
        if (mark.key === coveredFor && mark.by === box.member) {
            idle.at = Math.max(idle.at, mark.at || Date.now()); // when the proof was given, not when this tab hears of it
            uncover();
            check();
        }
    } else if (restored && mark.key !== box.key) {
        // another session since: only the server says what it may see
        leaving = true;
        document.documentElement.setAttribute(COVERED, '');
        window.location.reload();
    }
}

function post(url, body, token) {
    return window.fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': token ?? document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
        body: JSON.stringify({ member: coveredBy, ...body }),
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'manual',
        signal: AbortSignal.timeout(EXIT_WAIT_MS),
    });
}

// Refused for its form token, or sent on to the sign-in (the session is over: a browser that names where a request
// comes from needs no token, so none is refused), a request that still stands is sent once more with the live
// session's token. 401: nobody is signed in any more; 503: the server did not say.
async function ask(url, body, stands) {
    const answer = await post(url, body);
    if ((answer.status !== 419 && answer.type !== 'opaqueredirect') || !stands()) {
        return answer;
    }
    const live = await serverState(urls.state, false);
    if (!live?.signedIn) {
        return { ok: false, status: live ? 401 : 503, json: async () => null };
    }

    return stands() ? post(url, body, live.token) : answer;
}

// The lock is still to be told. An unlock in another tab, or a page opened by a later sign-in, ends it: the mark is no
// longer a locked one.
function untaken() {
    return pending && covered && readMark()?.locked !== false;
}

// The session the page belongs to is over, or another member's is there now.
function ended(status) {
    return status === 401 || status === 419;
}

function send() {
    pending = true;
    window.clearTimeout(retry);
    if (!untaken()) {
        pending = false;

        return;
    }
    if (proofs.includes(covers)) {
        return; // never behind a proof that may open the page: unlock() sends it when that one has not
    }
    const pressed = presses;
    sending ??= ask(urls.lock, null, untaken)
        .then((answer) => answer.ok || answer.status === 401 || (answer.status === 419 && !untaken()), () => false)
        .then((ok) => {
            sending = null;
            if (ok && pressed === presses) {
                pending = false;
            } else if (ok && pending && covered) {
                send();
            } else if (pending && covered) {
                retry = window.setTimeout(() => pending && covered && send(), RETRY_MS);
            }
        });
}

/** Covers the tabs of this admin and locks the session on the server. */
export function lock() {
    if (box) {
        presses += 1;
        cover(box.key);
        writeMark(box.key, true);
        send();
    }
}

/** Covers the tab when `answer` (a Response, or an XMLHttpRequest) says that the session is locked. */
export function refused(answer) {
    const header = answer?.status === 423 ? (answer.headers?.get?.(HEADER) ?? answer.getResponseHeader?.(HEADER)) : null;
    if (header !== '1') {
        return false;
    }
    // polls and saves go on behind the cover: their answers move no focus and write nothing
    if (box && !covered && (sentAt.get(answer) ?? lastUnlock()) === lastUnlock()) {
        cover(box.key);
        writeMark(coveredFor, true);
    }

    return true;
}

export function screenLock({ page, key, member, home, lock: lockUrl, unlock: unlockUrl, state: stateUrl, password, app, words }) {
    return {
        alone: page,
        key,
        member,
        hasPassword: password,
        hasApp: app,
        chosenCode: false,
        value: '',
        show: false,
        wipe: false,
        // '' | missing | wrong | throttled | busy | offline | failed
        state: '',
        seconds: 0,
        _until: 0,
        _timer: null,
        _off: [],

        get byCode() {
            return this.hasApp && (this.chosenCode || !this.hasPassword);
        },
        get noWay() {
            return !this.hasApp && !this.hasPassword;
        },
        get off() {
            return this.state === 'throttled' || this.state === 'busy';
        },
        get message() {
            if (this.state === 'missing' || this.state === 'wrong') {
                return words[this.byCode ? (this.state === 'missing' ? 'codeMissing' : 'codeWrong') : this.state];
            }
            if (this.state === 'throttled') {
                return words.throttled.replace(':seconds', this.seconds);
            }

            return words[this.state] ?? '';
        },

        init() {
            box = this;
            urls = { lock: lockUrl, unlock: unlockUrl, state: stateUrl };
            boxes += 1;
            // a page left while covered comes back as it was drawn then, open but not modal
            this.$root.removeAttribute('open');
            this.listen();
            // A page drawn while an uncovered one is asked for again waits as well.
            leaving = (leaving && !covered) || (page && boxes > 1) || (covered && member !== coveredBy);
            if (leaving) {
                // Shown by wire:navigate, perhaps from an answer fetched earlier, or another member's page under this
                // one's cover: ask the server for the page itself. It also drops the pages Livewire keeps for Back.
                document.documentElement.setAttribute(COVERED, '');
                window.location.reload();

                return;
            }
            const mark = readMark();
            if (page || covered) {
                cover(key);
                if (!page) {
                    follow(); // opened while no box was on show
                }
            } else if (mark?.locked && mark.key === key) {
                // the page came before the server knew of the lock
                cover(key);
                send();
            }
            if (page || (mark && mark.key !== key && !covered)) {
                writeMark(key, page);
            }
            check();
            if (!covered) {
                document.documentElement.removeAttribute(COVERED);
            }
        },

        destroy() {
            window.clearInterval(this._timer);
            this._off.splice(0).forEach((off) => off());
            if (onShow(this)) {
                box = null;
            }
        },

        listen() {
            const dialog = this.$root;
            const on = (type, run) => {
                dialog.addEventListener(type, run);
                this._off.push(() => dialog.removeEventListener(type, run));
            };
            // What is open behind closes on a press outside it, and a paste or a drop belongs to the box alone.
            ['pointerdown', 'pointerup', 'mousedown', 'mouseup', 'touchstart', 'touchend', 'click', 'input', 'change', 'paste', 'copy', 'cut', 'dragover', 'drop', 'contextmenu']
                .forEach((type) => on(type, (event) => event.stopPropagation()));
            // the browser's own ways to close a dialog (Esc, the phone's Back) never uncover the page
            on('cancel', (event) => event.preventDefault());
            on('close', () => covered && onShow(this) && this.raise(false));
            // a dialog's trap behind marks everything beside it as hidden from screen readers
            const seen = new window.MutationObserver(() => covered && dialog.hasAttribute('aria-hidden') && dialog.removeAttribute('aria-hidden'));
            seen.observe(dialog, { attributes: true, attributeFilter: ['aria-hidden'] });
            this._off.push(() => seen.disconnect());
        },

        raise(fresh) {
            const dialog = this.$root;
            if (fresh) {
                Object.assign(this, { chosenCode: false, value: '', show: false, wipe: false, state: '' });
            }
            dialog.removeAttribute('aria-hidden');
            if (!dialog.open) {
                if (typeof dialog.showModal === 'function') {
                    dialog.showModal();
                } else {
                    dialog.setAttribute('open', '');
                }
            }
            this.focusFirst();
        },

        lower() {
            window.clearInterval(this._timer);
            Object.assign(this, { value: '', show: false, wipe: false, state: '' });
            const dialog = this.$root;
            if (typeof dialog.close === 'function') {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
            }
        },

        // The field, else the main button; the box itself while both are off.
        focusFirst() {
            this.$nextTick(() => {
                const first = ['[data-lock-first]', '[data-lock-go]'].map((name) => this.$root.querySelector(`${name}:not([disabled])`)).find(Boolean);
                if (covered && onShow(this)) {
                    takeFocus(first ?? this.$root);
                }
            });
        },

        // Tab goes round inside the box.
        tab(event) {
            event.preventDefault();
            const stops = Array.from(this.$root.querySelectorAll('button:not([disabled]), input:not([disabled]):not([type=hidden])'))
                .filter((el) => el.style.display !== 'none');
            const at = stops.indexOf(document.activeElement);
            const next = event.shiftKey ? (at <= 0 ? stops.length : at) - 1 : (at + 1) % stops.length;
            stops[next]?.focus();
        },

        typed() {
            if (!this.off) {
                this.state = '';
            }
        },

        other() {
            Object.assign(this, { chosenCode: !this.chosenCode, value: '', show: false, state: '' });
            this.focusFirst();
        },

        say(state) {
            this.state = state;
            this.focusFirst();
        },

        async unlock() {
            if (this.off) {
                return;
            }
            if (this.noWay) {
                this.leave();

                return;
            }
            const value = this.byCode ? this.value.replace(/\s+/g, '') : this.value;
            if (this.byCode ? !/^\d{6}$/.test(value) : value === '') {
                this.say('missing');

                return;
            }
            if (navigator.onLine === false) {
                this.say('offline');

                return;
            }
            const at = covers;
            const given = Date.now();
            const before = lastUnlock();
            const same = () => covered && covers === at; // a later cover has begun afresh
            this.state = 'busy';
            while (sending) {
                await sending; // a lock on its way must not arrive after the unlock
            }
            if (!same()) {
                if (!covered) {
                    this.state = '';
                }

                return;
            }
            const untold = pending; // the server has not taken the lock: it is sent again unless this opens the page
            pending = false;
            window.clearTimeout(retry);
            proofs.push(at);
            let answer = null;
            let body = null;
            try {
                answer = await ask(unlockUrl, { way: this.byCode ? 'code' : 'password', value }, same);
                body = await answer.json();
            } catch {
                // no answer, or one without a result: told apart by its status below
            }
            proofs.splice(proofs.indexOf(at), 1);
            const confirmed = body?.result === 'confirmed';
            // the server may have opened the session: it did, or its answer is lost
            const opened = !answer || answer.status === 200 || answer.status >= 500;
            // opened and locked again in another tab since, and this tab has not heard of it yet
            const again = confirmed && same() && lastUnlock() !== before && readMark()?.locked;
            if (!same() || again) {
                if (covered && opened) {
                    presses += 1; // perhaps after the later lock, which is told again
                    send();
                }
                if (again) {
                    this.value = '';
                    this.say('');
                }

                return;
            }
            // a page swapped in meanwhile: its box takes over what its own member has just confirmed
            const shown = onShow(this) ? this : (confirmed && box?.member === coveredBy ? box : null);
            if (shown) {
                shown.answered(answer?.status ?? 0, body, given);
            } else if (confirmed) {
                writeMark(coveredFor, false, coveredBy, given);
            }
            if (covered && (untold || pending || opened) && !confirmed && answer?.status !== 401) {
                send();
            }
        },

        answered(status, body, given) {
            if (status === 200 && body?.result === 'confirmed') {
                window.bsSessionTouch?.({ status });
                writeMark(coveredFor, false, coveredBy, given);
                uncover();
                check(); // an answer heard late: the time may be up since
            } else if (ended(status)) {
                window.location.assign(expiredUrl(document.querySelector('meta[name="bs-session-expired"]')?.content ?? ''));
            } else if (status === 422 && body?.result === 'throttled') {
                this.wait(body.seconds);
            } else if (status === 422 && body?.result === 'no_password') {
                this.hasPassword = false;
                this.other();
            } else if (status === 422 && body?.result === 'no_two_factor') {
                this.hasApp = false;
                this.other();
            } else if (status === 422) {
                this.say(body?.result === 'missing' ? 'missing' : 'wrong');
            } else if (status >= 400 && status < 500 && status !== 408 && status !== 429) {
                // no longer let in here: the server's own page says why. A sign-in page would only show the box again
                if (page) {
                    window.location.assign(home);
                } else {
                    window.location.reload();
                }
            } else {
                this.say('failed');
            }
        },

        wait(seconds) {
            this._until = Date.now() + Math.max(1, Number(seconds) || 1) * 1000;
            const tick = () => {
                this.seconds = Math.ceil((this._until - Date.now()) / 1000);
                if (this.seconds <= 0) {
                    window.clearInterval(this._timer);
                    if (this.state === 'throttled') {
                        this.say('');
                    }
                }
            };
            window.clearInterval(this._timer);
            tick();
            this._timer = window.setInterval(tick, 1000);
            this.say('throttled');
        },

        // «Đăng xuất» and «Đăng nhập lại»: text kept on this device goes with the sign-out, so that is asked first.
        leave() {
            if (hasKept()) {
                this.wipe = true;
                this.focusFirst();
            } else {
                this.signOut();
            }
        },

        stay() {
            this.wipe = false;
            this.focusFirst();
        },

        signOut() {
            this.$refs.out.requestSubmit();
        },
    };
}

// Before anything else on the page hears them.
['keydown', 'keypress', 'keyup', 'focusin', 'focusout'].forEach((type) => window.addEventListener(type, (event) => {
    if (!covered || !box) {
        return;
    }
    event.stopImmediatePropagation();
    if (type === 'keydown' && event.key === 'Escape') {
        event.preventDefault();
    } else if (type === 'keydown' && event.key === 'Tab') {
        box.tab(event);
    } else if (type === 'focusin' && !box.$root.contains(event.target)) {
        box.focusFirst();
    }
}, true));

window.addEventListener('storage', (event) => {
    if (event.key === MARK) {
        follow();
    } else if (event.key === USE) {
        check(); // perhaps other minutes
    }
});
window.addEventListener('pageshow', (event) => {
    if (event.persisted && (leaving || (covered && !box))) {
        window.location.reload(); // left before the page it asked for was there
    } else if (event.persisted) {
        follow(true);
    }
});
['focus', 'pageshow'].forEach((type) => window.addEventListener(type, check));
document.addEventListener('visibilitychange', check);
// `input` and `click`: dictation and reading aids send no key and no press.
['keydown', 'input', 'pointerdown', 'click', 'pointermove', 'wheel', 'touchstart', 'touchmove'].forEach((type) => window.addEventListener(type, used, { capture: true, passive: !HELD.includes(type) }));
// The row of the setting, drawn again by «Lưu»: from there on it is counted, with no other sign of life.
new window.MutationObserver(check).observe(document.documentElement, { attributes: true, attributeFilter: ['data-idle-lock'], subtree: true });
window.addEventListener('online', () => {
    if (covered && pending && box) {
        send();
    }
});

// wire:navigate puts another body and its <html> attributes in place: hidden again before it is painted.
new window.MutationObserver(() => {
    if ((covered || leaving) && !document.documentElement.hasAttribute(COVERED)) {
        document.documentElement.setAttribute(COVERED, '');
    }
}).observe(document.documentElement, { attributes: true, attributeFilter: [COVERED], childList: true });
document.addEventListener('livewire:navigated', () => {
    if ((covered || leaving) && !box) {
        window.location.reload(); // a page without the box
    }
});

const fetched = window.fetch;
window.fetch = async function (...request) {
    const sent = lastUnlock();
    const answer = await fetched.apply(this, request);
    sentAt.set(answer, sent);
    refused(answer);

    return answer;
};
// an upload is no fetch: its answer comes through bsSessionTouch
const upload = window.XMLHttpRequest.prototype.send;
window.XMLHttpRequest.prototype.send = function (...body) {
    sentAt.set(this, lastUnlock());

    return upload.apply(this, body);
};
window.bsScreenRefused = refused;
window.bsLockScreen = lock;
window.bsScreenUsed = () => used({ isTrusted: true });

document.addEventListener('alpine:init', () => window.Alpine.data('bsScreenLock', screenLock));
document.addEventListener('livewire:init', () => {
    window.Livewire.interceptRequest(({ onError }) => {
        onError(({ response, preventDefault }) => {
            const locked = response.status === 423 && response.headers?.get(HEADER) === '1';
            // Livewire's own box would open over the cover
            if (covered || locked) {
                preventDefault();
            }
            if (locked && !box) {
                window.location.reload();
            }
        });
    });
});
