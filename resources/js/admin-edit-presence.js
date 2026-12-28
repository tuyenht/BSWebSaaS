// An open editor tells the website «somebody is working on this» and learns who else is
// (EditPresenceController). An editor calls editPresence({...}) when it opens and stop() when it goes
// without the page going (wire:navigate); leaving the page is seen here.
//
// - A beat goes out on open and every 30 seconds, but only while the tab is the one being looked at AND
//   the person typed, clicked or scrolled in it within the last 10 minutes. Every beat renews the
//   sign-in like any request, so a forgotten tab must fall silent: its sign-in then ends as it always
//   did, and the colleagues stop seeing the person 90 seconds after the last beat.
// - The next action, or coming back to the tab within those 10 minutes, starts it again: at once when
//   the last beat is 30 seconds old, else when it will be.
// - Leaving the page sends a goodbye with sendBeacon, which cannot set a header, so the form token goes
//   in the body. A goodbye that is lost costs nothing: the 90 seconds pass.
// - A beat that fails (no network, too many, a server fault) says nothing and what onOthers was last told
//   stays. One that is refused (no longer a member, no longer allowed, in the trash, signed out) tells it
//   that nobody is there: the names are not this person's to see any more. The next beat is sent as
//   usual after either. Only the newest beat's answer counts.

export const BEAT_MS = 30_000;
export const IDLE_MS = 10 * 60_000;
const REFUSED = [0, 401, 403, 404, 419]; // 0: sent on to another page, as the sign-in does (`redirect: 'manual'`)

// What only a person does. Not `scroll` or `input`: a script causes those too (a page scrolled to a
// field, a field filled in), and it must not pass for somebody working.
const ACTIONS = ['keydown', 'beforeinput', 'pointerdown', 'wheel', 'touchmove'];
const LISTEN = { capture: true, passive: true };

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

/**
 * @param {object} editor
 * @param {string} editor.beatUrl
 * @param {string} editor.leaveUrl
 * @param {'entry'|'product'} editor.kind
 * @param {string} editor.ulid the item open in this editor
 * @param {(others: {name: string, since: string}[], mark: string|null) => void} [editor.onOthers] told after
 *   every answered beat; `since` is an ISO time in the website's own time zone, `mark` changes when what is
 *   stored of the item does (a page or a post only; null for a product, and when the beat was refused)
 * @returns {{ stop: () => void }}
 */
export function editPresence({ beatUrl, leaveUrl, kind, ulid, onOthers = () => {} }) {
    let lastAction = Date.now(); // opening the editor is an action
    let lastBeat = -Infinity;
    let timer = null;
    let request = null;
    let here = false; // a beat went out since the last goodbye

    const working = () => document.visibilityState === 'visible' && Date.now() - lastAction < IDLE_MS;

    function body() {
        const form = new FormData();
        form.append('_token', csrfToken());
        form.append('kind', kind);
        form.append('ulid', ulid);
        return form;
    }

    function hold() {
        clearTimeout(timer);
        timer = null;
    }

    function next() {
        timer = null;
        if (!working()) {
            return;
        }
        beat();
        timer = setTimeout(next, BEAT_MS);
    }

    function wake() {
        if (timer !== null || !working()) {
            return;
        }
        const wait = lastBeat + BEAT_MS - Date.now();
        if (wait > 0) {
            timer = setTimeout(next, wait);
        } else {
            next();
        }
    }

    async function beat() {
        lastBeat = Date.now();
        here = true;
        request?.abort(); // one that has not answered in 30 seconds
        const mine = new AbortController();
        request = mine;
        try {
            const response = await fetch(beatUrl, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                redirect: 'manual',
                body: body(),
                signal: mine.signal,
            });
            window.bsSessionTouch?.(response); // it renewed the sign-in: the session dialog counts from here
            if (!response.ok) {
                // it ended a support session because the website is not open: the page's box says so, before
                // the next click finds the person signed out
                const reader = response.status === 403 ? response.headers?.get('X-Bs-Site-Closed') : null;
                if (reader) {
                    window.dispatchEvent(new window.CustomEvent('bs-site-closed', {
                        cancelable: true, detail: { reader, person: false, from: document.activeElement },
                    }));
                }
                if (request === mine && REFUSED.includes(response.status)) {
                    onOthers([], null);
                }
                return;
            }
            const { others, mark = null } = await response.json();
            if (request === mine && Array.isArray(others)) {
                onOthers(others, mark);
            }
        } catch {
            // silent: the next beat tries again
        }
    }

    function goodbye() {
        hold();
        request?.abort();
        request = null;
        lastBeat = -Infinity; // the goodbye takes the person away, so a return is told at once
        if (here) {
            here = false;
            navigator.sendBeacon?.(leaveUrl, body());
        }
    }

    function onAction() {
        lastAction = Date.now();
        wake();
    }

    function onVisibility() {
        if (document.visibilityState === 'visible') {
            wake();
        } else {
            hold();
        }
    }

    // the page came back whole from the browser's back-forward cache: opened again. The browser says
    // visibilitychange first, so after a short absence that has already sent the beat.
    function onPageShow(event) {
        if (event.persisted) {
            onAction();
        }
    }

    ACTIONS.forEach((name) => document.addEventListener(name, onAction, LISTEN));
    document.addEventListener('visibilitychange', onVisibility);
    window.addEventListener('pagehide', goodbye);
    window.addEventListener('pageshow', onPageShow);
    wake();

    return {
        stop() {
            ACTIONS.forEach((name) => document.removeEventListener(name, onAction, LISTEN));
            document.removeEventListener('visibilitychange', onVisibility);
            window.removeEventListener('pagehide', goodbye);
            window.removeEventListener('pageshow', onPageShow);
            goodbye();
        },
    };
}
