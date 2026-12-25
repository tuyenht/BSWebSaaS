// The top bar's «Kết quả nhanh» (design board 01: the drop-down under the search field from 640px, the
// phone's full-screen search below it). The bar's own part (admin-top-search.js, in app.js) downloads this
// file the first time the member types, focuses the field or presses Ctrl/⌘K, then hands it the part's
// state (`view`, the Alpine data), which it fills:
//  - asked 250 ms after typing stops, from two characters (fewer find nothing on the server); a new word
//    drops the request still on its way (AbortController + a counter), so an older answer never replaces
//    a newer one;
//  - with fewer than two characters in the field nothing is asked: the board's hints show instead
//    (status 'hint'; the drop-down's only, the phone list stays closed);
//  - while an answer is awaited the board's «Đang tìm…» shows in place of the rows (status 'loading');
//  - rows in the server's order (screens first, then content), each with the board's tile, its title and
//    one line under it: «Trang · đã đăng» for a page (the section and its status), «Bài viết · Tin tức ·
//    đã đăng» for a post, «Sản phẩm» for a product, the server's line for the rest (a website of the
//    platform console with its status after it: «Website · anvinh.vn · đang chạy»);
//  - the field is a combobox: ↑ ↓ choose a row (the focus stays in the field), Enter opens the chosen row,
//    or the results page with the words when none is chosen; Esc and Tab are the bar part's;
//  - a lost or refused answer shows the board's «Chưa tìm được — …» with «Thử lại» instead of rows (the
//    words stay); «Thử lại», typing or focusing the field again asks again.
//  - a 429 («searching too often») shows the board's «Tìm hơi nhanh — đợi một chút.» (status 'limit', no «Thử lại»):
//    `view.wait` counts down from the server's Retry-After seconds, the words stay in the field and, when it
//    reaches 0, they are asked again by themselves as typing would; nothing is sent while it counts.
// Texts and addresses come from the page (data-quick on the part's root); rows are text only (x-text).

export const WAIT = 250;
export const MIN_LENGTH = 2;
/** Seconds to wait when a 429 does not say how long (the limit is per minute) and the most it may ask for. */
export const WAIT_FALLBACK = 30;
export const WAIT_MAX = 120;

/** The seconds of a 429's Retry-After header, kept within 1..WAIT_MAX; the fallback when it is missing or not a number. */
export function retryAfter(value) {
    const seconds = Number.parseInt(String(value ?? ''), 10);

    return Number.isFinite(seconds) && seconds > 0 ? Math.min(seconds, WAIT_MAX) : WAIT_FALLBACK;
}

const TILES = {
    screens: ['screen', 'primary'],
    products: ['product', 'success'],
    members: ['member', 'info'],
    settings: ['settings', 'info'],
    customers: ['customer', 'primary'],
    sites: ['site', 'success'],
    staff: ['staff', 'info'],
};

/**
 * The drop-down's rows from the server's answer ({ groups: [{ key, label, type, hits: [{ title, url, meta, status }] }] }).
 *
 * @param {{ groups?: Array<{ key: string, label: string, type?: ?string, hits: Array<{ title: string, url: string, meta: ?string, status: ?string }> }> }} answer
 * @param {{ status?: Record<string, string>, post?: string, sites?: Record<string, string> }} text
 * @param {string} lang
 */
export function quickRows(answer, text = {}, lang = 'vi') {
    const rows = [];
    for (const group of Array.isArray(answer?.groups) ? answer.groups : []) {
        const content = String(group.key || '').startsWith('type:');
        const post = content && group.type === 'post';
        const [icon, tone] = TILES[group.key] || [post ? 'post' : 'page', 'primary'];
        // a post's line starts with «Bài viết», unless its section is named so already
        const lead = post && text.post && String(text.post).toLocaleLowerCase(lang) !== String(group.label || '').toLocaleLowerCase(lang) ? text.post : '';
        for (const hit of Array.isArray(group.hits) ? group.hits : []) {
            if (!hit || typeof hit.url !== 'string' || hit.url === '') {
                continue;
            }
            let kind = hit.meta || group.label;
            if (content) {
                // the row's own words where visitors have something else than its status says; a language's name in them keeps its capital
                const status = hit.statusText || (hit.status ? (text.status || {})[hit.status] : '');
                kind = [lead, group.label, status ? status.charAt(0).toLocaleLowerCase(lang) + status.slice(1) : ''].filter((part) => part).join(' · ');
            } else if (group.key === 'products') {
                kind = group.label;
            } else if (group.key === 'sites' && text.sites?.[hit.status]) {
                kind += ` · ${text.sites[hit.status].toLocaleLowerCase(lang)}`;
            }
            rows.push({ id: `${rows.length}`, icon, tone, title: String(hit.title || ''), kind: String(kind || ''), url: hit.url });
        }
    }

    return rows;
}

/** The next row ↑ ↓ choose: round from the last to the first and back; none when there is no row. */
export function step(active, count, by) {
    if (count < 1) {
        return -1;
    }
    if (active < 0) {
        return by > 0 ? 0 : count - 1;
    }

    return (active + by + count) % count;
}

/**
 * Attach the drop-down to the bar part's state.
 *
 * @param {{ q: string, rows: Array<object>, status: string, active: number, drop: boolean, quickUrl: string, allUrl: string, text: object, lang: string }} view
 * @param {{ fetch?: Function, setTimeout?: Function, clearTimeout?: Function, AbortController?: Function, navigate?: (url: string) => void }} env
 */
export function attach(view, env = {}) {
    const doFetch = env.fetch || ((...args) => globalThis.fetch(...args));
    const later = env.setTimeout || ((fn, ms) => globalThis.setTimeout(fn, ms));
    const cancel = env.clearTimeout || ((id) => globalThis.clearTimeout(id));
    const Abort = 'AbortController' in env ? env.AbortController : globalThis.AbortController;
    const navigate = env.navigate || ((url) => {
        if (globalThis.Livewire?.navigate) {
            globalThis.Livewire.navigate(url);
        } else {
            globalThis.location.assign(url);
        }
    });

    let timer = null;
    let request = null;
    let turn = 0;
    let asked = '';
    let wanted = '';
    let ticker = null;
    // 429s in a row: each one waits at least twice as long as the one before (a server that keeps
    // answering a short Retry-After is never asked every second)
    let strikes = 0;

    const drop = () => {
        turn++;
        request?.abort();
        request = null;
    };

    const send = (words) => {
        drop();
        const mine = turn;
        request = Abort ? new Abort() : null;
        const url = `${view.quickUrl}${view.quickUrl.includes('?') ? '&' : '?'}q=${encodeURIComponent(words)}`;
        doFetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: request?.signal })
            .then((res) => {
                // an answer under this session counts for the session dialog (admin-session.js)
                globalThis.bsSessionTouch?.(res);
                if (res.status === 429) {
                    const error = new Error('quick search 429');
                    error.wait = retryAfter(res.headers?.get?.('retry-after'));
                    throw error;
                }
                if (!res.ok || !String(res.headers?.get?.('content-type') || '').includes('json')) {
                    throw new Error(`quick search ${res.status}`);
                }

                return res.json();
            })
            .then((answer) => {
                if (mine !== turn) {
                    return;
                }
                request = null;
                strikes = 0;
                asked = words;
                view.rows = quickRows(answer, view.text, view.lang);
                view.active = -1;
                view.status = 'done';
            }, (error) => {
                if (mine !== turn || error?.name === 'AbortError') {
                    return;
                }
                request = null;
                asked = '';
                view.rows = [];
                view.active = -1;
                if (error?.wait) {
                    wait(error.wait);

                    return;
                }
                view.status = 'error';
            });
    };

    // Count down the seconds a 429 asked for; at 0 the words typed by then are asked again.
    const tick = () => {
        ticker = later(() => {
            ticker = null;
            view.wait -= 1;
            if (view.wait > 0) {
                tick();

                return;
            }
            view.wait = 0;
            if (!view.drop) {
                // the list was closed meanwhile (Esc, a click outside, the phone search shut): nothing is
                // asked behind the user's back; the next typing or focus asks again
                view.status = 'idle';

                return;
            }
            ctl.input();
        }, 1000);
    };

    const wait = (seconds) => {
        cancel(ticker);
        wanted = '';
        strikes += 1;
        view.wait = Math.min(120, Math.max(seconds, 2 ** strikes));
        view.status = 'limit'; // a list closed meanwhile stays closed
        tick();
    };

    const waiting = () => view.status === 'limit' && ticker !== null;

    const ctl = {
        // The field's words changed (or the field took the focus again): ask after the pause.
        input(again = false) {
            if (waiting()) {
                // the words stay as typed; they are asked when the countdown ends
                cancel(timer);
                timer = null;
                view.drop = true;

                return;
            }
            const words = String(view.q || '').trim().replace(/\s+/g, ' ');
            if (words.length < MIN_LENGTH) {
                cancel(timer);
                timer = null;
                drop();
                wanted = '';
                asked = '';
                view.rows = [];
                view.active = -1;
                view.status = 'hint';
                view.drop = true;

                return;
            }
            if (words === asked && view.status === 'done') {
                cancel(timer);
                timer = null;
                drop();
                wanted = '';
                view.drop = true;

                return;
            }
            if (again && view.status === 'loading' && words === wanted && (timer !== null || request !== null)) {
                view.drop = true;

                return;
            }
            // New words (or nothing live for these): drop the old answer and ask again after the pause.
            cancel(timer);
            drop();
            wanted = words;
            view.active = -1;
            view.status = 'loading';
            view.drop = true;
            timer = later(() => {
                timer = null;
                send(words);
            }, WAIT);
        },

        // «Thử lại» on the error line: ask again for the same words at once (no pause).
        retry() {
            if (waiting()) {
                return;
            }
            const words = String(view.q || '').trim().replace(/\s+/g, ' ');
            if (words.length < MIN_LENGTH) {
                ctl.input();

                return;
            }
            cancel(timer);
            timer = null;
            wanted = words;
            asked = '';
            view.rows = [];
            view.active = -1;
            view.status = 'loading';
            view.drop = true;
            send(words);
        },

        // ↑ ↓ Enter on the field. Returns true when the key was used.
        key(event) {
            const count = view.rows.length;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (view.status === 'idle' || view.status === 'hint') {
                    return false;
                }
                event.preventDefault();
                view.drop = true;
                view.active = step(view.active, count, event.key === 'ArrowDown' ? 1 : -1);

                return true;
            }
            if (event.key === 'Enter') {
                if (event.isComposing) {
                    return false;
                }
                const row = view.drop && view.active >= 0 ? view.rows[view.active] : null;
                if (row) {
                    event.preventDefault();
                    ctl.open(row.url);

                    return true;
                }
                const all = ctl.allUrl();
                if (all) {
                    event.preventDefault();
                    ctl.open(all);

                    return true;
                }
            }

            return false;
        },

        // The results page with the words (its start state when there are none, as board 01's
        // «searchAll»), or null when there is no results page to go to.
        allUrl() {
            const words = String(view.q || '').trim();
            if (!view.allUrl) {
                return null;
            }
            if (words === '') {
                return view.allUrl;
            }

            return `${view.allUrl}${view.allUrl.includes('?') ? '&' : '?'}q=${encodeURIComponent(words)}`;
        },

        open(url) {
            view.drop = false;
            view.active = -1;
            view.open = false;
            navigate(url);
        },

        destroy() {
            cancel(ticker);
            ticker = null;
            cancel(timer);
            timer = null;
            drop();
            wanted = '';
        },
    };

    return ctl;
}
