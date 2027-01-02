// Picker «Google Drive» pane (board 13). The files are chosen in Google's own window; this island only
// sends that window to Google, asks the server how the pick stands and brings the chosen files into the
// library, one at a time. A large picture is made smaller first, unless «Tự thu nhỏ ảnh lớn» is off: it comes
// here through our server and goes up as one from the computer (media-picker-gdrive-large.js). The click on the source's tile has opened the window already (app.js), so the pane
// begins with waiting. One [data-gd-state] shows at a time: start (with a note when a pick ended without
// files), wait and list.
//
// A pick is known to the server by a code made here, new for every click, kept only in memory and sent in
// request bodies. Leaving the pane, «Hủy», «Mở lại» and destroy() forget it, stop the timers and drop the
// requests in flight; an answer that belongs to an earlier pick is ignored.
//
// The return page speaks on a BroadcastChannel. That is only a hint to ask now, and once Google has the
// window it is never asked whether it is closed (Google's pages cut the link). When the files of the pick are
// here the pane says so there, with the hash of the pick's code, and the return page of that pick closes
// itself. It says it again to a return page that speaks later. Every tab hears the channel: the code itself
// is never said on it.

import { shrinkSwitch } from './media-shrink-switch.js';

export const WINDOW_NAME = 'bs-drive-pick';
export const FEATURES = 'popup,width=600,height=720'; // as app.js opens it from the tile
export const CHANNEL = 'bs-drive-pick';
const BACK = 'back'; // what the return page says
const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
const EVERY = 2000; // between two questions while the tab is seen
const HIDDEN_EVERY = 8000;
const MAX_WAIT = 30000;
const TRIES = 4; // failed questions in a row before the pane says Google has not answered
// the form that opens the pick may still be on its way when the first question arrives
const START_GRACE = 15000;
// a request without an answer by then is given up; the server spends about 20 seconds on one file
const GIVE_UP = 20000;
const GIVE_UP_FILE = 60000;
const GIVE_UP_SEND = 180000; // a picture made smaller goes up from here, as fast as the person's line is
const AGAIN = ['fetch_failed', 'busy', 'storage_failed', 'upload_missing', 'upload_session_invalid', 'unexpected'];
const LOCKED = 'data-bs-covered'; // on <html> while the locked screen covers the tab (admin-screen-lock.js)

/** 40 letters or digits, each equally likely: a byte past the last whole run of the alphabet is drawn again. */
export function pickCode() {
    const limit = 256 - (256 % LETTERS.length);
    let code = '';
    while (code.length < 40) {
        for (const byte of crypto.getRandomValues(new Uint8Array(48))) {
            if (byte < limit && code.length < 40) {
                code += LETTERS[byte % LETTERS.length];
            }
        }
    }

    return code;
}

// read here, not from the upload pipeline: a shared chunk would cost the uploader one more request
const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

/** The name a pick has on the channel, as the return page knows it. It throws where the page may not hash (plain http). */
async function markOf(code) {
    const hash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(code));

    return Array.from(new Uint8Array(hash), (b) => b.toString(16).padStart(2, '0')).join('');
}

function fill(text, values) {
    return Object.entries(values).reduce((out, [key, value]) => out.replace(':' + key, () => String(value)), String(text));
}

/**
 * @param {HTMLElement} el the pane's island
 * @param {Window|null} [win] the window the click on the tile opened: null when the browser blocked it, none
 *                            when the pane came without that click
 */
export function createPickerGdrive(el, win) {
    const msgs = JSON.parse(el.dataset.msgs || '{}');
    const labels = JSON.parse(el.dataset.labels || '{}');
    const locale = document.documentElement.lang || 'vi';
    const find = (name) => el.querySelector(`[data-gd-${name}]`);
    const panes = [...el.querySelectorAll('[data-gd-state]')];
    const startBtn = find('start');
    const head = find('head');
    const moreBtn = find('more');
    const rowsEl = find('rows');
    const note = find('note');
    const maxBytes = Number(el.dataset.maxBytes) || Infinity;
    const shrinking = shrinkSwitch(el);

    let pick = null; // {code, folder, begunAt, abort: that of the request on its way, known: the server has it}
    let state = 'start';
    let step = null; // what the next tick asks: askStatus, askFiles or importNext
    let timer = null;
    let busyUntil = 0; // the server asked for a pause: a hint to ask now waits for it too
    let locked = false;
    let asking = false; // one request at a time
    let fails = 0;
    let pauses = 0; // «busy» answers in a row, which say nothing about the connection
    let rows = [];
    let owed = false; // a file settled since the page was last told
    let channel = null;
    let mark = null; // the pick whose files are here, by its name on the channel
    let gone = false;

    const icon = (name) => el.querySelector(`template[data-icon="${name}"]`)?.content.firstElementChild?.cloneNode(true) ?? null;
    const held = () => el.contains(document.activeElement) || document.activeElement === document.body;

    function size(bytes) {
        return bytes >= 1048576
            ? new Intl.NumberFormat(locale, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(bytes / 1048576) + ' MB'
            : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function show(next) {
        const move = next !== state && held();
        state = next;
        panes.forEach((p) => {
            p.hidden = p.dataset.gdState !== next;
        });
        if (move) {
            ({ start: startBtn, wait: find('wait-text'), list: head })[next].focus();
        }
    }

    function showNote(kind, iconName, text, role) {
        note.hidden = kind === null;
        note.dataset.k = kind ?? '';
        note.setAttribute('role', role ?? 'status');
        find('note-icon').replaceChildren(...(kind === null ? [] : [icon(iconName)]));
        find('note-text').textContent = text ?? '';
        const retry = iconName === 'offline';
        find('start-label').textContent = retry ? labels.retry : labels.start;
        el.querySelector('[data-gd-start-icon="open"]').hidden = retry;
        el.querySelector('[data-gd-start-icon="retry"]').hidden = !retry;
    }

    const NOTES = {
        blocked: ['warn', 'warn', 'alert'],
        cancelled: ['info', 'info', 'status'],
        expired: ['warn', 'time', 'alert'],
        tooMany: ['warn', 'warn', 'alert'],
        organisation: ['warn', 'building', 'alert'],
        silent: ['err', 'offline', 'alert'],
        stopped: ['warn', 'warn', 'alert'],
        notStarted: ['warn', 'warn', 'alert'],
    };

    /** Back to the start, the pick forgotten, with the sentence of what happened (none after «Hủy»). */
    function backToStart(name = null, count = 0) {
        forget();
        hangUp();
        owed = false;
        rows = [];
        rowsEl.replaceChildren();
        const [kind, iconName, role] = NOTES[name] ?? [null, null, null];
        show('start');
        showNote(kind, iconName, name === null ? '' : fill(labels[name], { count }), role);
    }

    function send(url, body, extra = {}) {
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body),
            ...extra,
        });
    }

    /** Stops everything of the pick in hand and tells the server to drop it. */
    function forget() {
        clearTimeout(timer);
        timer = null;
        step = null;
        locked = asking = false;
        busyUntil = fails = pauses = 0;
        if (pick) {
            const { code, abort } = pick;
            pick = null;
            abort?.abort();
            // keepalive: it also goes while the page is being left
            send(el.dataset.forgetUrl, { pick: code }, { keepalive: true }).catch(() => {});
        }
    }

    function hangUp() {
        channel?.close();
        channel = mark = null;
    }

    /** The files of the pick are here: its return page may close. */
    async function confirmFiles() {
        const mine = channel;
        const name = mine && await markOf(pick.code).catch(() => null);
        if (name && channel === mine) {
            mark = name;
            mine.postMessage(mark);
        }
    }

    /** What an answer says by its status alone, or null when its body has to be read. */
    function silent(res) {
        if (res.status === 423) {
            return { kind: 'locked' };
        }
        if (res.status === 429) {
            return { kind: 'busy', wait: (Number(res.headers.get('Retry-After')) || 2) * 1000 };
        }

        return res.redirected || [401, 403, 419].includes(res.status) ? { kind: 'stop' } : null;
    }

    /** One request of the pick in hand; null when its answer no longer matters. */
    function call(url, body, ms = GIVE_UP) {
        return timed(ms, async (signal) => {
            const res = await send(url, { pick: pick.code, ...body }, { signal });
            window.bsSessionTouch?.(res);
            const type = res.headers.get('Content-Type') || '';
            const said = silent(res);
            if (said) {
                return said;
            }
            if (res.status >= 500) {
                return { kind: 'server', data: await res.json().catch(() => ({})) };
            }
            if (type.includes('octet-stream')) {
                return { kind: 'ok', status: res.status, data: { bytes: await res.blob(), whole: Number(res.headers.get('X-Picture-Size')) } };
            }

            return type.includes('json') ? { kind: 'ok', status: res.status, data: await res.json() } : { kind: 'stop' };
        });
    }

    /** Runs `work` with a signal that ends it after `ms`, or with the pick in hand; null when its answer no longer matters. */
    async function timed(ms, work) {
        const mine = pick;
        const abort = mine.abort = new AbortController();
        const giveUp = setTimeout(() => abort.abort(), ms);
        let answer;
        try {
            answer = await work(abort.signal);
        } catch {
            answer = { kind: 'network' };
        } finally {
            clearTimeout(giveUp);
        }

        return pick === mine ? answer : null;
    }

    function later(next, wait) {
        clearTimeout(timer);
        step = next;
        timer = setTimeout(run, wait);
    }

    async function run() {
        clearTimeout(timer);
        timer = null;
        if (gone || !pick || !step || asking) {
            return;
        }
        if (document.documentElement.hasAttribute(LOCKED)) {
            locked = true;

            return;
        }
        locked = false;
        asking = true;
        const mine = pick;
        const next = step;
        step = null;
        await next();
        if (pick === mine) {
            asking = false;
        }
    }

    /** What every question does with an answer that carries none; true when it was one. */
    function noAnswer(answer, again) {
        if (answer.kind === 'locked') {
            locked = true;
            step = again; // the pick stays; the lock's end, or a return to the tab, asks again
        } else if (answer.kind === 'busy') {
            busyUntil = Date.now() + Math.min(MAX_WAIT, answer.wait * 2 ** pauses++);
            later(again, busyUntil - Date.now());
        } else if (answer.kind === 'stop') {
            backToStart('stopped');
        } else if ((answer.kind === 'network' || answer.kind === 'server') && ++fails >= TRIES) {
            backToStart('silent');
        } else if (answer.kind !== 'ok') {
            later(again, EVERY * fails);
        } else {
            return false;
        }

        return true;
    }

    /** A pick that has no files to give: its sentence, or false while it can still have them. */
    function ended(data) {
        if (data.state === 'cancelled') {
            backToStart('cancelled');
        } else if (data.state === 'expired') {
            backToStart('expired');
        } else if (data.state === 'failed') {
            backToStart(data.reason === 'too_many' ? 'tooMany' : data.reason === 'organisation' ? 'organisation' : 'silent', data.count);
        } else {
            return false;
        }

        return true;
    }

    const nextAsk = () => (document.hidden ? HIDDEN_EVERY : EVERY);

    async function askStatus() {
        const answer = await call(el.dataset.statusUrl, {});
        if (!answer || noAnswer(answer, askStatus)) {
            return;
        }
        fails = pauses = 0;
        const { data } = answer;
        pick.known ||= data.state !== 'expired';
        if (data.state === 'ready') {
            later(askFiles, 0);
        } else if (data.state === 'waiting' || (data.state === 'expired' && Date.now() - pick.begunAt < START_GRACE)) {
            later(askStatus, nextAsk());
        } else if (!pick.known) {
            // our server never took the start (too many, or the folder is gone): nothing ran out, nor is it Google
            backToStart('notStarted');
        } else if (!ended(data)) {
            backToStart('silent');
        }
    }

    async function askFiles() {
        const answer = await call(el.dataset.filesUrl, {});
        if (!answer || noAnswer(answer, askFiles)) {
            return;
        }
        fails = pauses = 0;
        const { data, status } = answer;
        if (status !== 200 || !Array.isArray(data.files)) {
            if (data.state === 'waiting') {
                later(askStatus, nextAsk());
            } else if (!ended(data)) {
                backToStart('silent');
            }

            return;
        }
        rows = data.files.map((f) => {
            const pdf = f.mime === 'application/pdf';
            const row = { index: f.index, name: f.name || fill(labels.nth, { n: f.index + 1 }), pdf, size: f.size, from: null, st: 'wait', msg: '', retry: false, job: null, el: null };
            if (shrinking()) {
                row.job = jobOf(f, row);
                row.ask = f.error === 'fetch_failed';
            }
            // a picture field takes no PDF, like its «Ảnh trong máy»
            const error = pdf && el.dataset.picturesOnly ? 'unsupported_type' : f.error ?? (!row.job && f.size > maxBytes ? 'too_large' : null);
            // a file Google could not be asked about is asked again by its import
            if (error && error !== 'fetch_failed') {
                Object.assign(row, { st: 'err', msg: fill(msgs[error] ?? msgs.unexpected, { size: size(f.size ?? 0) }) });
                owed = true;
            }

            return row;
        });
        rowsEl.replaceChildren();
        rows.forEach(draw);
        headline();
        show('list');
        confirmFiles();
        later(importNext, 0);
    }

    async function importNext() {
        const row = rows.find((r) => r.st === 'wait');
        if (!row) {
            finish();

            return;
        }
        row.st = 'run';
        draw(row);
        let answer = row.ask ? await learn(row) : undefined;
        if (answer === undefined && row.job) {
            answer = await smaller(row);
        }
        if (answer === undefined) {
            if (row.job) {
                row.job = null; // it comes as it is, also at a second try
                draw(row);
            }
            answer = await call(el.dataset.importUrl, { index: row.index, pictures: Boolean(el.dataset.picturesOnly) }, GIVE_UP_FILE);
        }
        if (!answer) {
            return;
        }
        if (answer.kind === 'locked' || answer.kind === 'busy') {
            row.st = 'wait';
            draw(row);
            if (answer.kind === 'locked') {
                locked = true;
                step = importNext;
            } else {
                busyUntil = Date.now() + answer.wait;
                later(importNext, answer.wait);
            }

            return;
        }
        const { data = {}, status } = answer;
        if (answer.kind === 'ok' && status === 200 && (data.ulid || data.from)) {
            if (data.from) {
                Object.assign(row, { size: data.size, from: data.from });
            }
            settle(row, 'done');
        } else if (answer.kind === 'ok' && status === 422 && data.reason !== 'pick_expired') {
            const known = fill(msgs[data.reason] ?? msgs.unexpected, { size: size(data.size ?? row.size ?? 0) });
            settle(row, 'err', msgs[data.reason] && data.reason !== 'too_large' ? known : data.message || known, AGAIN.includes(data.reason) || (row.ask && data.reason === 'too_large')); // not known yet: it may be one to make smaller
        } else if (answer.kind === 'network' || answer.kind === 'server') {
            settle(row, 'err', data.message || msgs.unexpected, true);
        } else {
            // the pick is over (or this page may no longer ask): nothing left of it can come
            const msg = answer.kind === 'stop' ? msgs.stopped : msgs.pick_expired;
            rows.forEach((r) => {
                if (r === row || r.st === 'wait') {
                    settle(r, 'err', msg);
                } else if (r.retry) {
                    r.retry = false;
                    draw(r);
                }
            });
        }
        later(importNext, 0);
    }

    /** What making a picture of the list smaller needs and has so far; null for a file that comes as it is. */
    function jobOf(f, { name }) {
        return f.large ? { name, type: f.mime, folder: pick.folder, parts: [], whole: null } : null;
    }

    /**
     * Asks once more about a file Google could not be asked about when the list was made: it may be a large picture.
     * An answer that holds up the row, as call() gives it, or undefined to go on with the file.
     */
    async function learn(row) {
        const answer = await call(el.dataset.filesUrl, {});
        if (!answer || answer.kind === 'locked' || answer.kind === 'busy') {
            return answer;
        }
        const f = answer.kind === 'ok' && answer.status === 200 && Array.isArray(answer.data.files) ? answer.data.files.find((said) => said.index === row.index) : null;
        if (f && !f.error) {
            Object.assign(row, { ask: false, name: f.name || row.name, size: f.size });
            row.job = jobOf(f, row);
            draw(row);
        } else if (f && f.error !== 'fetch_failed') {
            row.ask = false;
        }

        return undefined; // what is wrong with the file, or with the pick, its import says
    }

    /** A large picture made smaller and sent up: an answer as call() gives it, or undefined when it is to come as it is. */
    async function smaller(row) {
        const mine = pick;
        const wanted = () => pick === mine;
        let large;
        try {
            large = await import('./media-picker-gdrive-large.js');
        } catch {
            return wanted() ? { kind: 'network' } : null;
        }

        return wanted() ? large.bringSmaller(row.job, {
            cfg: el.dataset,
            part: async (part) => (document.documentElement.hasAttribute(LOCKED) ? { kind: 'locked' } : call(el.dataset.pictureUrl, { index: row.index, part }, GIVE_UP_FILE)),
            wanted,
            sending: () => draw(row),
            timed: (work) => timed(GIVE_UP_SEND, work),
            silent,
        }) : null;
    }

    function settle(row, st, msg = '', retry = false) {
        Object.assign(row, { st, msg, retry, job: retry ? row.job : null });
        owed = true;
        draw(row);
        headline();
    }

    function headline() {
        const running = rows.some((r) => r.st === 'wait' || r.st === 'run');
        const text = fill(running ? labels.headRun : labels.headDone, { n: rows.length, ok: rows.filter((r) => r.st === 'done').length });
        if (head.textContent !== text) {
            head.textContent = text; // a live region: said once per change
        }
        moreBtn.hidden = running;
    }

    function finish() {
        headline();
        if (!owed) {
            return;
        }
        owed = false;
        const failed = rows.filter((r) => r.st === 'err').length;
        if (!rows.some((r) => r.retry)) {
            forget();
        }
        window.Livewire?.dispatch('media-uploaded', { failed });
    }

    function make(tag, cls, text) {
        const node = document.createElement(tag);
        node.className = cls;
        if (text !== undefined) {
            node.textContent = text;
        }

        return node;
    }

    // a row is drawn whole from its state; names from Google go in as text only
    function draw(row) {
        const node = make('div', 'mp-up');
        node.dataset.st = row.st === 'wait' ? 'run' : row.st;
        const shrinks = row.st === 'run' && row.job && !row.job.made;
        if (shrinks) {
            node.dataset.rz = '';
        }
        const thumb = make('span', 'mp-upth');
        thumb.setAttribute('aria-hidden', 'true');
        thumb.append(icon(row.st === 'err' ? 'warn' : row.pdf ? 'pdf' : 'image'));
        const main = make('div', 'mp-upmain');
        const top = make('div', 'mp-upr');
        const name = make('span', 'mp-upnm');
        const dot = row.name.lastIndexOf('.');
        name.append(make('span', '', dot > 0 ? row.name.slice(0, dot) : row.name), make('span', '', dot > 0 ? row.name.slice(dot) : ''));
        const st = make('span', 'mp-ups');
        const [iconName, label] = { wait: ['running', labels.waiting], run: ['running', shrinks ? labels.shrinking : labels.running], done: ['done', labels.done], err: ['failed', labels.failed] }[row.st];
        st.append(icon(iconName), document.createTextNode(label));
        top.append(name, st);
        main.append(top);
        if (row.st === 'run' && !shrinks) {
            // the server tells nothing of how far one file is: no number
            const bar = make('div', 'mp-upbar mp-gbar');
            bar.setAttribute('role', 'progressbar');
            bar.setAttribute('aria-label', row.name);
            bar.append(make('span', ''));
            main.append(bar);
        } else if (row.st === 'err') {
            main.append(make('p', 'mp-upmsg', row.msg));
        } else if (row.st === 'done') {
            main.append(make('p', 'mp-upmeta', row.size === null ? labels.metaNoSize : fill(row.from ? labels.metaShrunk : labels.meta, { from: size(row.from), size: size(row.size) })));
        }
        node.append(thumb, main);
        if (row.st === 'err' && row.retry) {
            const again = make('button', 'mp-upx rt');
            again.type = 'button';
            again.setAttribute('aria-label', fill(labels.retryFile, { name: row.name }));
            again.append(icon('retry'), document.createTextNode(labels.retry));
            again.addEventListener('click', () => retryRow(row));
            node.append(again);
        }
        if (row.el) {
            const had = row.el.contains(document.activeElement);
            row.el.replaceWith(node);
            if (had) {
                (node.querySelector('button') ?? head).focus();
            }
        } else {
            rowsEl.append(node); // the order the files were chosen in
        }
        row.el = node;
    }

    function retryRow(row) {
        if (gone || !pick || row.st !== 'err') {
            return;
        }
        Object.assign(row, { st: 'wait', msg: '', retry: false });
        draw(row);
        headline();
        if (!asking && !rows.some((r) => r !== row && r.st === 'wait')) {
            later(importNext, 0);
        }
    }

    /** The click itself opens the window: nothing may be awaited before it, or the browser blocks it. */
    function begin(event) {
        // the second half of a double click starts nothing
        if (gone || event.detail > 1) {
            return;
        }
        if (!toGoogle(window.open('', WINDOW_NAME, FEATURES))) {
            startBtn.focus();
        }
    }

    /** A new pick in this window, still empty; false when there is none to use. */
    function toGoogle(win) {
        if (!win || win.closed) {
            backToStart(win ? 'cancelled' : 'blocked');

            return false;
        }
        const code = pickCode();
        const reopened = pick !== null && state === 'wait';
        forget();
        hangUp();
        rows = [];
        owed = false;
        rowsEl.replaceChildren();
        // the folder the media library shows now, as the uploader reads it; none elsewhere
        const folder = el.closest('[data-upload-folder]')?.dataset.uploadFolder ?? '';
        pick = { code, folder, begunAt: Date.now(), abort: null, known: false };
        submit(code, folder);
        try {
            // after the form: WebKit looks for the window by its name only while it has its opener
            win.opener = null;
        } catch {
            // the window is on Google's page already and has none
        }
        find('wait-hint').textContent = reopened ? labels.reopened : labels.waitHint;
        if (window.BroadcastChannel) {
            channel = new window.BroadcastChannel(CHANNEL);
            channel.onmessage = ({ data }) => {
                // what another picker confirms is not for this one, and an answer to it would never end
                if (data !== BACK) {
                    return;
                }
                if (mark) {
                    channel.postMessage(mark);
                }
                hint(true);
            };
        }
        showNote(null);
        show('wait');
        later(askStatus, EVERY);

        return true;
    }

    function submit(code, folder) {
        const form = document.createElement('form');
        form.method = 'post';
        form.action = el.dataset.startUrl;
        form.target = WINDOW_NAME;
        form.hidden = true;
        for (const [name, value] of Object.entries({ _token: csrfToken(), pick: code, folder })) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.append(input);
        }
        document.body.append(form);
        form.submit();
        form.remove();
    }

    /** A reason to ask now: the return page spoke (it may cover this tab, as on a phone), the tab came back, or the lock went. */
    function hint(spoken) {
        if (gone || !pick || !step || (document.hidden && spoken !== true) || (Date.now() < busyUntil && !locked)) {
            return;
        }
        if (step === askStatus || locked) {
            run();
        }
    }

    const lock = new window.MutationObserver(() => {
        if (locked && !document.documentElement.hasAttribute(LOCKED)) {
            run();
        }
    });
    lock.observe(document.documentElement, { attributes: true, attributeFilter: [LOCKED] });
    const leave = () => {
        if (pick) {
            backToStart();
        }
        hangUp();
    };
    document.addEventListener('visibilitychange', hint);
    window.addEventListener('focus', hint);
    window.addEventListener('pagehide', leave);
    startBtn.addEventListener('click', begin);
    moreBtn.addEventListener('click', begin);
    find('reopen').addEventListener('click', begin);
    find('cancel').addEventListener('click', () => {
        backToStart();
        startBtn.focus();
    });
    // Livewire may bring back the pane as an earlier island left it, with a pick that is over
    backToStart();
    if (win && document.documentElement.hasAttribute(LOCKED)) {
        win.close(); // behind the lock nothing begins
    } else if (win !== undefined) {
        toGoogle(win);
    }
    if (document.activeElement === document.body) {
        startBtn.focus();
    }

    return {
        destroy() {
            gone = true;
            forget();
            hangUp();
            lock.disconnect();
            document.removeEventListener('visibilitychange', hint);
            window.removeEventListener('focus', hint);
            window.removeEventListener('pagehide', leave);
        },
    };
}
