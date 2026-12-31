// Which records the entry editor keeps on this device (admin-kept.js), and the one way to clear them.
// Split out so every admin page carries only this much: the session dialog asks whether anything is
// kept before it offers «Xoá chữ và thoát», and every sign-out clears the same records. Only
// app.js's own parts (admin-session.js, admin-screen-lock.js) import it; admin-kept.js keeps its own copy of PREFIX, the lookup and when()
// so the editor's lazy part does not load the app chunk (tests/js/admin-kept.test.mjs checks they agree).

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

/**
 * The time a record was kept at as the editor's «Khôi phục» band writes it (admin-kept.js when()):
 * «14:05», or «31/12/2026 14:05» when it was not today, in the site's zone and day format.
 * `cfg` = { zone, format: auto|dmy|mdy|iso|long, lang }. '' for a time or zone it cannot read.
 */
export function when(iso, cfg) {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return '';
    }
    try {
        const zone = cfg.zone || undefined;
        const time = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: zone }).format(d);
        const part = (date, opts) => Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: zone, ...opts }).formatToParts(date).map((p) => [p.type, p.value]));
        const day = (date) => {
            const p = part(date, { year: 'numeric', month: '2-digit', day: '2-digit' });

            return `${p.year}-${p.month}-${p.day}`;
        };
        if (day(d) === day(new Date())) {
            return time;
        }
        const p = part(d, { year: 'numeric', month: '2-digit', day: '2-digit' });
        let text = `${p.day}/${p.month}/${p.year}`;
        if (cfg.format === 'mdy') {
            text = `${p.month}/${p.day}/${p.year}`;
        } else if (cfg.format === 'iso') {
            text = `${p.year}-${p.month}-${p.day}`;
        } else if (cfg.format === 'long') {
            text = new Intl.DateTimeFormat(cfg.lang || 'vi', { dateStyle: 'long', timeZone: zone }).format(d);
        }

        return `${text} ${time}`;
    } catch {
        return '';
    }
}
