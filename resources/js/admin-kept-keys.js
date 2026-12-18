// Which records the entry editor keeps on this device (admin-kept.js), and the one way to clear them.
// Split out so every admin page carries only this much: the session dialog asks whether anything is
// kept before it offers «Xoá chữ và thoát», and every sign-out clears the same records. Only
// admin-session.js (app.js) imports it; admin-kept.js keeps its own copy of PREFIX and the lookup so the
// editor's lazy part does not load the app chunk (tests/js/admin-kept.test.mjs checks they agree).

export const PREFIX = 'bs-entry-kept:';

export function keys() {
    const found = [];
    try {
        for (let i = 0; i < window.localStorage.length; i += 1) {
            const k = window.localStorage.key(i);
            if (k && k.startsWith(PREFIX)) {
                found.push(k);
            }
        }
    } catch {
        // storage blocked: nothing is kept, so nothing to clear
    }

    return found;
}

export function remove(key) {
    try {
        window.localStorage.removeItem(key);
    } catch {
        // nothing to forget
    }
}

/** True when this device keeps unsaved text of anyone who signed in here. */
export function hasAny() {
    return keys().length > 0;
}

export function clearAll() {
    keys().forEach(remove);
}
