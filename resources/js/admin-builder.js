// The full-screen page builder over the content editor (board 27, Alpine.data 'bsBuilder', started by
// the shared lazy loader): top bar, «Thêm Khối» / «Bố cục» on the left, the page in a frame in the
// middle, the selected block's form on the right. Every change still goes through the editor's own
// Livewire methods (addBlock, moveUp, moveDown, removeBlock, clearProse, the save the leave dialog
// runs); this part only shows the page and keeps the view state (selection, panel, frame size).
//
// The frame is the website's own page drawn from the unsaved blocks: a hidden multipart form posts
// them to admin.entries.builder-preview into the hidden one of two frames, which takes the place of
// the shown one when its page says `ready` with the nonce of that load (no white flash; the old page
// stays usable meanwhile). A refused load is a small page that says `error` with its code. A message
// is believed only from this origin, from the frame it names, with that frame's nonce, of a listed
// type and with whole numbers in range; anything else is dropped without a word.
// Each load goes into a frame put back in its place first (freshFrame), so it starts on a blank page
// that the post replaces: a frame's loads never become steps of the tab's history, and the browser's
// Back (or «Thu nhỏ», which goes back) leaves the builder instead of walking a frame back to a page
// it could only show by sending the blocks again. Loads wait 600 ms
// after the last keystroke and at least 2 s after the one before (the server allows 40 a minute),
// and none is sent when what would be sent did not change.
//
// The page is drawn at the device's true width (1080 / 834 / 390) and scaled down with a transform
// inside a clipping box when the middle column is narrower, so the page inside never re-flows and
// the column never scrolls sideways.

import { mainParts } from './admin-builder-main.js';
import { frame, panelParts, take, wentOn } from './admin-builder-panel.js';
import { addParts, addShape } from './admin-builder-add.js';
import { typeParts, typeShape } from './admin-builder-type.js';
import { guardLeave } from './admin-leave.js';

export const WIDTHS = { desktop: 1080, tablet: 834, phone: 390 };
export const CODES = [403, 404, 413, 419, 422, 429, 500, 503]; // BuilderFrameError::CODES
export const DEBOUNCE = 600;
export const GAP = 2000;
export const TIMEOUT = 8000;
const SLOW = 300;
const TYPES = ['ready', 'rects', 'select', 'insert', 'scroll', 'key', 'error', 'slide', 'text', 'typed', 'done', 'notype', 'add', 'pressed', 'down'];
// a press lasts no longer: the next page waits that long after the pointer went down on the one shown
const PRESS = 700;
// How long a page that took the place of another one is «just shown» (ms). It may be shorter, or have something else
// where the pointer is: a press that soon was aimed at what stood there before, and nobody has seen the new one yet
export const SETTLE = 300;
const MAX_SLIDES = 100;
const KEEP = 'bswebsaas:pb:device';
const MAX_PX = 10_000_000;
const MAX_BLOCKS = 100; // ValidPageJson::MAX_BLOCKS

/** Lower case, no Vietnamese marks: «Tìm khối» finds «Thư viện ảnh» from «thu vien». */
export function fold(s) {
    return String(s ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd').trim();
}

/** A frame put back where it was: the browser drops the page it held and the history steps its loads
 * made, and gives it a new, blank one. The element (its name, its bindings) stays the same. */
export function freshFrame(el) {
    const parent = el.parentNode;
    if (parent) {
        const next = el.nextSibling;
        parent.removeChild(el);
        parent.insertBefore(el, next);
    }

    return el.contentWindow;
}

/** 128 random bits as 32 lower-case hex digits, new for every load of the frame. */
export function makeNonce(source = globalThis.crypto) {
    const bytes = new Uint8Array(16);
    source.getRandomValues(bytes);

    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * The frame's scale and height: the page keeps its device width, scaled down (never up) to the room
 * there is; its own height is the room's height divided by the scale, so once scaled it fills it.
 */
export function fit(roomWidth, roomHeight, width) {
    const s = width > 0 && roomWidth > 0 ? Math.min(1, roomWidth / width) : 1;

    return { s, percent: Math.round(s * 100), height: Math.max(240, Math.floor(Math.max(0, roomHeight) / s)) };
}

const whole = (v, lo, hi) => Number.isInteger(v) && v >= lo && v <= hi;
const pixels = (v, n) => Array.isArray(v) && v.length === n && v.every((x) => whole(x, 0, MAX_PX));

/**
 * The data of a message the editor may act on, or null. `frames.shown` / `frames.loading` are
 * { win, nonce, ids } of the frame on screen and the one loading; `count` is the number of blocks. A page names
 * places among the blocks it was drawn from (`ids`), which may be more than there are by now.
 */
export function trusted(event, { origin, frames, count: known }) {
    if (!event || event.origin !== origin) {
        return null;
    }
    const d = event.data;
    if (!d || typeof d !== 'object' || !TYPES.includes(d.type) || typeof d.nonce !== 'string') {
        return null;
    }
    const from = (f) => !!f && !!f.win && event.source === f.win && d.nonce === f.nonce;
    // a load's answer comes from the frame loading; what a shown page reports comes from the shown frame
    const page = d.type === 'ready' || d.type === 'error' ? frames.loading : frames.shown;
    if (!from(page)) {
        return null;
    }
    const count = Math.max(known, page.ids?.length ?? 0);
    switch (d.type) {
        case 'ready':
            return whole(d.n, 0, count) && whole(d.height, 0, MAX_PX) ? d : null;
        case 'error':
            return CODES.includes(d.code) && (d.code === 429 ? whole(d.retry, 1, 300) : d.retry === 0) ? d : null;
        case 'scroll':
            // (above the first block: short of it)
            return whole(d.i, 0, count) && whole(d.off, d.i === 0 ? -MAX_PX : 0, MAX_PX) ? d : null;
        case 'select':
            if (!whole(d.i, 0, count - 1)) {
                return null;
            }
            // what was under the pointer (fieldHint): one that is not a hint is dropped, the choice kept
            if (d.hint !== undefined && !fieldHint(d.hint)) {
                const { hint, ...rest } = d;

                return rest;
            }

            return d;
        case 'text':
            return typeShape(d, count) ? { ...d, hint: d.hint === undefined ? null : fieldHint(d.hint) } : null;
        case 'typed':
        case 'done':
            return typeShape(d, count) ? d : null;
        case 'notype':
        case 'pressed':
        case 'down':
            return d;
        case 'add':
            return addShape(d, count) ? d : null;
        case 'insert':
            return whole(d.at, 0, count) ? d : null;
        case 'slide':
            // a slider's arrow or dot on the page showed slide n of block i's list
            return whole(d.i, 0, count - 1) && whole(d.n, 0, MAX_SLIDES - 1) ? d : null;
        case 'key':
            // Escape and Tab; Ctrl/⌘ + Z, Y or D (shift: whether Shift was held, repeat: a key held down); Delete or Backspace on
            // a block's own button (i: which)
            if (d.key === 'Escape' || d.key === 'Tab') {
                return d;
            }
            if (['z', 'y', 'd'].includes(d.key)) {
                return typeof d.shift === 'boolean' && (d.repeat === undefined || typeof d.repeat === 'boolean') ? d : null;
            }
            return (d.key === 'Delete' || d.key === 'Backspace') && whole(d.i, 0, count - 1) ? d : null;
        default:
            return Array.isArray(d.rects) && d.rects.length <= count
                && d.rects.every((r) => pixels(r, 4)) && (d.pill == null || pixels(d.pill, 2)) ? d : null;
    }
}

// The frame's places (data-pb-i) are right only while the page it shows was drawn from the blocks as
// they are: `rev` counts the editor's updates (one more when an update is sent and when it lands),
// each frame keeps the `rev` and the print (language, title, blocks) it was drawn at. A click on the
// page counts only from a frame at the current `rev`.
export function current(frame, rev) {
    return !!frame && frame.rev === rev;
}

/** The ids of a list of blocks (BlockIds' shape), by place: null for one that has none, or whose id another has too. */
export function idsOf(blocks) {
    const ids = blocks.map((b) => (typeof b?.id === 'string' && /^[a-z0-9][a-z0-9_-]{5,39}$/.test(b.id) ? b.id : null));

    return ids.map((id) => (id !== null && ids.indexOf(id) === ids.lastIndexOf(id) ? id : null));
}

/**
 * Where what stood at `path` of a block's values `was` is in the values `now`: `items.2.title`, `slides.2`. An item
 * of a list has no id, so in a list that changed it is the one that says everything it said, if a single one did and
 * a single one does; or the one in its place, if it alone changed. null: not certain. A field of the block itself is
 * the same field, whatever it says.
 */
export function pathNow(was, now, path) {
    const [list, n, ...rest] = path.split('.');
    const [had, has] = [was?.[list], now?.[list]];
    if (n === undefined || (had && JSON.stringify(had) === JSON.stringify(has))) {
        return path;
    }
    if (!Array.isArray(had) || !Array.isArray(has) || had[n] === undefined) {
        return null;
    }
    const [old, all] = [had, has].map((items) => items.map((x) => JSON.stringify(x)));
    const same = (items) => items.flatMap((x, k) => (x === old[n] ? [k] : []));
    if (old.length === all.length && old.every((x, k) => k === Number(n) || x === all[k])) {
        return path;
    }

    return same(old).length === 1 && same(all).length === 1 ? [list, same(all)[0], ...rest].join('.') : null;
}

// the values of block i as the page of this frame was drawn with (printNow: its blocks are the last line)
const drawnWith = ({ print }, i) => (print === null ? null : JSON.parse(print.slice(print.lastIndexOf('\n') + 1))[i]?.props);

// A dialog gives the focus back to the frame it was opened from, which may have been put away meanwhile
// (hidden, it takes none): the one on screen has it then
export function focusShown(frames, shown) {
    frames.forEach((f) => {
        f.focus = (options) => Object.getPrototypeOf(f).focus.call(shown() ?? f, options);
    });
}

// An update that left the blocks as they were: the frame on screen and the one on its way, each drawn
// from this same print, are current again. A frame drawn from another print (the old page kept on
// screen after a failed load) is not.
export function stamp(frames, keys, print, rev) {
    for (const k of keys) {
        const f = k ? frames[k] : null;
        if (f && f.print !== null && f.print === print) {
            f.rev = rev;
        }
    }
}

// A block clicked on the page (board 27) also shows the field of its form that holds what was under
// the pointer: the page sends `hint`, the words there (`text`, at most 300 characters) or a picture's
// file name (`img`). The field is one whose value is those words; else one that holds them, or that
// they hold (3 characters at least), once HTML and spacing are set aside; else a picture field
// showing that file. Among several, the value closest in length wins: the shortest that holds the
// words, the longest the words hold. No field: nothing is marked, never a guess.

/** The hint of a `select` from the page ({ text, img }), or null when it is not one. */
export function fieldHint(h) {
    if (!h || typeof h !== 'object') {
        return null;
    }
    const { text = '', img = '' } = h;

    return typeof text === 'string' && typeof img === 'string' && text.length <= 300 && img.length <= 200
        && (text.trim() !== '' || img !== '') ? { text, img } : null;
}

const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', '#39': "'" };
const flat = (s) => String(s ?? '').replace(/\s+/g, ' ').trim();
const bare = (s) => String(s ?? '').replace(/<[^>]*>/g, '').replace(/&(amp|lt|gt|quot|apos|nbsp|#39);/g, (_, k) => ENT[k])
    .replace(/\s+/g, '').toLowerCase();

/** Which of `fields` ({ value, src }) holds the hint's words or picture: its index, or -1. */
export function matchField(fields, hint) {
    const text = flat(hint?.text);
    const want = bare(text);
    const img = String(hint?.img ?? '');
    const len = (f) => bare(f.value).length;
    // [does the field match, is `a` a better one than `b`]
    const tiers = [
        [(f) => text !== '' && flat(f.value) === text, () => false],
        [(f) => want.length >= 3 && bare(f.value).includes(want), (a, b) => len(a) < len(b)],
        [(f) => len(f) >= 3 && want.includes(bare(f.value)), (a, b) => len(a) > len(b)],
        [(f) => img !== '' && (String(f.src ?? '').includes(img) || String(f.value ?? '').includes(img)), (a, b) => len(a) < len(b)],
    ];
    for (const [ok, better] of tiers) {
        let best = -1;
        fields.forEach((f, k) => {
            if (ok(f) && (best < 0 || better(f, fields[best]))) {
                best = k;
            }
        });
        if (best >= 0) {
            return best;
        }
    }

    return -1;
}

/**
 * The fields of block i in the right panel: { value, src, at }, `at` being what is marked (the
 * field's label, or the item card of a list). Read by their wire:model (a picture field by its
 * «Chọn ảnh» call and the preview beside it), so the form's markup can change around them.
 */
export function fieldsIn(panel, i) {
    const own = `blocks.${i}.props.`;
    const pick = `openBlockImagePicker('${i}.props.`;
    const out = [];
    for (const el of panel.querySelectorAll('input, textarea, button')) {
        let value = '';
        let src = '';
        if (el.tagName === 'BUTTON') {
            src = (el.getAttribute('wire:click') ?? '').startsWith(pick) ? (el.closest('[data-picker-home]') ?? el.parentElement)?.querySelector('img')?.getAttribute('src') ?? '' : '';
            if (src === '') {
                continue;
            }
        } else {
            const model = Array.from(el.attributes).find((a) => a.name.startsWith('wire:model'))?.value ?? '';
            if (!model.startsWith(own) || ['radio', 'checkbox', 'hidden', 'file'].includes(el.type)) {
                continue;
            }
            value = el.value;
        }
        out.push({ value, src, at: el.closest('.prop-list__item') ?? el.closest('label, .pb-pic') ?? el, item: el.closest('[data-pb-item]')?.dataset.pbItem ?? '' });
    }

    return out;
}

// the one field marked (board 27): it stays until another block is chosen or a click lands elsewhere
// `due`: a field to mark whose block's form the server has not drawn yet, looked for again at each redraw
const hit = { el: null, run: 0, due: null };
const away = (e) => {
    if (hit.el && !(e.target instanceof Node && hit.el.contains(e.target))) {
        unmark();
    }
};
function unmark() {
    hit.due = null;
    if (!hit.el) {
        return;
    }
    hit.el.classList.remove('pb-hit');
    hit.el = null;
    document.removeEventListener('pointerdown', away, true);
    document.removeEventListener('focusin', away, true);
}

/**
 * The groups of a block's fields in the right panel (board 27, Alpine.data 'bsFieldGroups', one per
 * block's form; FieldGroups.php draws them): `first` opens at the start. A member's own toggles stay
 * until the next click on the page, which opens only the group of the field it marks (`only(key)`,
 * from markHint's `pb-grp` event) or, with no field marked, only the first again (`only(null)`).
 * Kept in the browser: opening or closing a group asks the server nothing.
 */
export function fieldGroups(first) {
    return {
        opened: { [first]: true },

        isOpen(key) {
            return this.opened[key] === true;
        },

        toggle(key) {
            this.opened = { ...this.opened, [key]: !this.isOpen(key) };
        },

        only(key) {
            this.opened = { [typeof key === 'string' && key !== '' ? key : first]: true };
        },
    };
}

/**
 * Block i was chosen by a click on the page with `hint`: once its form is drawn and shown (a few
 * frames, or the redraw that brings the forms), the field holding the hint is marked and scrolled into view; a form in groups
 * opens the field's group and closes the others, or opens only its first group when no field holds
 * the hint (a click with no hint too). `still()` says whether block i is still the one chosen.
 * Returns a promise of the field marked (or null).
 */
export function markHint(panel, i, hint, still = () => true) {
    return markWith(panel, i, (fields) => (hint ? matchField(fields, hint) : -1), still);
}

/**
 * Item n of list `list` of block i in the right panel (a slide shown with the page's arrows or dots,
 * board 27): its card marked and scrolled into view, its group opened, like markHint.
 */
export function markItem(panel, i, list, n, still = () => true) {
    const want = `${i}.${list}.${n}`;

    return markWith(panel, i, (fields) => fields.findIndex((f) => f.item === want), still);
}

/**
 * Part `prop` of block i in the right panel (a line under the block in «Bố cục»): its field, its list or its
 * writing area marked and scrolled into view, its group opened, like markHint.
 */
export function markPart(panel, i, prop, still = () => true) {
    const own = `blocks.${i}.props.${prop}`;

    return markWith(panel, i, () => {
        const box = panel.querySelector(`[wire\\:key="list-${i}-${prop}"]`);
        const field = box ? null : Array.from(panel.querySelectorAll('input, textarea, select')).find((el) => Array.from(el.attributes).some((a) => a.name.startsWith('wire:model') && a.value === own));

        return box ?? field?.closest('[data-pb-text], label, .pb-pic') ?? field ?? null;
    }, still);
}

/** The colour set card (`data-pb-look` block, `data-pb-set` set) an element is in, or null. */
const lookCard = (el) => el?.closest?.('[data-pb-look][data-pb-set]') ?? null;

// only the keyboard's focus previews a set: a tap or a click focuses a card too
const byKeyboard = (el) => {
    try {
        return el.matches(':focus-visible');
    } catch {
        return false;
    }
};

const LOOK_EVENTS = ['pointerover', 'pointerout', 'focusin', 'focusout', 'click'];

/** The item of a list a card of the right panel is (data-pb-item, «3.slides.1»): { i, list, n }, or null. */
export function itemOf(value) {
    const m = /^(\d{1,3})\.([a-z_]{1,40})\.(\d{1,3})$/.exec(String(value ?? ''));

    return m ? { i: Number(m[1]), list: m[2], n: Number(m[3]) } : null;
}

// the form of block i opens the group (its first one when no field is given), the tab and the item a field is in
function openAt(panel, i, at) {
    const tell = (el, name, detail) => el?.dispatchEvent(new el.ownerDocument.defaultView.CustomEvent(name, { detail }));
    tell(panel.querySelector(`[data-pb-groups="${i}"]`), 'pb-grp', at?.closest('[data-pb-grp]')?.dataset.pbGrp ?? null);
    if (at) {
        tell(panel.querySelector(`[data-pb-insp="${i}"]`), 'pb-at', { tab: at.closest('[data-pb-pane]')?.dataset.pbPane ?? 'content', item: itemOf(at.closest('[data-pb-item]')?.dataset.pbItem) });
    }
}

function markWith(panel, i, pick, still) {
    const run = ++hit.run;
    unmark();

    return new Promise((done) => {
        let tries = 0;
        const go = () => {
            if (run !== hit.run || !panel || !still()) {
                return done(null);
            }
            const fields = fieldsIn(panel, i);
            const box = panel.querySelector(`[data-pb-groups="${i}"]`);
            // the block's own part of the panel; a form in groups shows at least its group buttons (a field
            // in a closed group, tab or item is hidden)
            const insp = panel.querySelector(`[data-pb-insp="${i}"]`);
            const part = insp ?? box;
            if (!(part ? part.getClientRects().length > 0 : fields.some((f) => f.at.getClientRects().length > 0))) {
                if (++tries < 30) {
                    return requestAnimationFrame(go);
                }
                // not drawn at all: the forms are still on their way (a slow connection, the builder just opened)
                if (part || fields.length > 0) {
                    return done(null);
                }
                hit.due = () => {
                    hit.due = null;
                    tries = 0;
                    requestAnimationFrame(go);
                };

                return undefined;
            }
            // a place among the fields, or the element itself
            const k = pick(fields);
            const at = typeof k !== 'number' ? k : k < 0 ? null : fields[k].at;
            // its group, its tab and its item opened before it is scrolled to
            openAt(panel, i, at);
            if (!at) {
                return done(null);
            }
            at.classList.add('pb-hit');
            hit.el = at;
            document.addEventListener('pointerdown', away, true);
            document.addEventListener('focusin', away, true);
            // once its group shows (Alpine redraws on its next tick); a drawer slid out (narrow screens) is not scrolled
            requestAnimationFrame(() => {
                if (run === hit.run && shownEl(at)) {
                    at.scrollIntoView({ block: 'nearest', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
                }
                done(at);
            });
        };
        requestAnimationFrame(go);
    });
}

// «Hoàn tác» / «Làm lại» (board 27 undo/redo, .slice(-50)): the layouts the person went through, in the
// browser only. A step is { json, v, sel }: the layout as the editor holds it (JSON), the server's
// version of it (layoutVersion, never compared as text: the server counts) and the block chosen with
// it; on a page also `frame`, its «Khung trang» (JSON, frameOf). A step without one leaves the frame alone. `now` is the layout on screen; going back or forward puts `now` on the other side. At most 50
// steps back and 16 MB of layouts in all (the oldest go first); a new change drops the steps forward.
export const STEPS = 50;
export const BYTES = 16 * 1024 * 1024;

const weight = (step) => step.json.length * 2;

// the «Khung trang» the editor holds, as text; null where there is none (a post: the server's empty list)
export function frameOf(frame) {
    return frame && typeof frame === 'object' && !Array.isArray(frame) ? JSON.stringify(frame) : null;
}

export function history(now, epoch) {
    return { past: [], future: [], now, epoch };
}

export function record(h, step) {
    h.past.push(h.now);
    h.future = [];
    h.now = step;
    while (h.past.length > STEPS) {
        h.past.shift();
    }
    let total = h.past.reduce((n, s) => n + weight(s), weight(h.now));
    while (total > BYTES && h.past.length > 0) {
        total -= weight(h.past.shift());
    }
}

// a step taken (dir −1 back, +1 forward) once the server put it back as version v
export function moved(h, dir, v) {
    const to = dir < 0 ? h.past.pop() : h.future.pop();
    if (!to) {
        return;
    }
    (dir < 0 ? h.future : h.past).push(h.now);
    h.now = { ...to, v };
}

/**
 * When the next load may go: `ask(delay, run)` runs it `delay` ms from now (a later ask replaces an
 * earlier one) but never sooner than `gap` ms after the last run.
 */
export function pacer({ now = () => Date.now(), later = (f, ms) => setTimeout(f, ms), cancel = (t) => clearTimeout(t), gap = GAP } = {}) {
    let timer = null;
    let last = -Infinity;

    return {
        ask(delay, run) {
            cancel(timer);
            const wait = Math.max(0, delay, last + gap - now());
            timer = later(() => {
                timer = null;
                last = now();
                run();
            }, wait);
        },
        stop() {
            cancel(timer);
            timer = null;
        },
    };
}

/** True when a written body has nothing a visitor would see (as EntryProseBody::isBlank). */
export function blankHtml(html) {
    const s = String(html ?? '');
    if (/<(?:img|iframe|hr|table)\b/i.test(s)) {
        return false;
    }

    return s.replace(/<[^>]*>/g, '').replace(/&nbsp;|&#160;|[\s ​]/g, '') === '';
}

// A call refused because the website stopped being open: the answer admin-session.js said that of.
function websiteClosed(err) {
    return err?.status === 403 && typeof err.body === 'string' && err.body === globalThis.window?.bsClosedRefusal;
}

// The right panel's forms are drawn by the editor only while the builder is open (Editor::openBuilder /
// closeBuilder; `drawn()` reads data-pb-forms off the last redraw). Those calls are answered whenever
// the server answers, so after each answer and each redraw this asks again what should be drawn: a
// close still on its way when the builder reopens, or an open still on its way when it closes, is put
// right once it lands. One call at a time. A call answered without the change it asked for (a refusal,
// a reply that drew nothing) is not sent again by itself until the builder opens or closes again or
// the member presses «Thử lại», so no redraw starts a loop; a call that never reached the server
// (status null: offline, cancelled) is tried again at the next redraw. `told(status)` hears why an
// open failed while the builder is open (0: no answer), and null once that no longer holds.
// A website that stopped being open is no reason to tell: the frame's box and strip say it, and the call
// is tried again at the next redraw, which only an open website sends.
export function formsKeeper({ drawn, call, told }) {
    let want = false;
    let busy = false;
    let held = null;
    let lost = false;
    const run = () => {
        if (drawn() === want) {
            held = null;
            lost = false;
            told(null);

            return;
        }
        if (busy || held === want) {
            return;
        }
        const asked = want;
        busy = true;
        Promise.resolve()
            .then(() => call(asked))
            .then(
                () => {
                    busy = false;
                    if (drawn() !== asked) {
                        held = asked;
                    }
                    run();
                },
                (e) => {
                    busy = false;
                    const status = e && Number.isInteger(e.status) ? e.status : null;
                    const closed = websiteClosed(e);
                    held = asked;
                    lost = status === null || closed;
                    if (asked && want) {
                        told(closed ? null : (status ?? 0));
                    }
                    if (!lost) {
                        run();
                    }
                },
            );
    };

    return {
        // the builder opened (true) or closed (false)
        sync(open) {
            if (open !== want) {
                want = open;
                held = null;
                lost = false;
            }
            run();
        },
        // a redraw of the editor landed
        redrawn() {
            if (lost) {
                held = null;
                lost = false;
            }
            run();
        },
        retry() {
            held = null;
            lost = false;
            run();
        },
    };
}

/** The frame size the member chose last; none chosen yet: the phone's in a window as narrow as one, else the computer's. */
export function keptDevice() {
    const first = window.innerWidth <= 640 ? 'phone' : 'desktop';
    try {
        const v = window.localStorage.getItem(KEEP);

        return v && WIDTHS[v] ? v : first;
    } catch {
        return first;
    }
}

function keepDevice(v) {
    try {
        window.localStorage.setItem(KEEP, v);
    } catch {
        // a private window: the frame size is not remembered, nothing else changes
    }
}

const focusables = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), iframe, [tabindex]:not([tabindex="-1"])';
// on screen and reachable: a closed drawer is only hidden (visibility), its parts still have boxes
// where Ctrl/⌘ + Z is the field's own (a field, a text area, a writing area)
const typing = (t) => t instanceof Element && (t.isContentEditable || !!t.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"])'));
const PROSE = 'richtext_html'; // EntryProseBody::TYPE
const CLIP = 'bs-builder-clip'; // tells the member's other tabs that a block was copied
const shownEl = (el) => !!el && el.getClientRects().length > 0 && !el.closest('[inert]') && window.getComputedStyle(el).visibility !== 'hidden';

// Where the chosen block is after the block at `from` was dragged to `to` (the others close up): the
// server's sortBlocks does the same with the open form
export function followSort(sel, from, to) {
    if (!Number.isInteger(sel) || !Number.isInteger(from) || !Number.isInteger(to) || from === to) {
        return sel;
    }
    if (sel === from) {
        return to;
    }
    if (from < sel && sel <= to) {
        return sel - 1;
    }
    if (to <= sel && sel < from) {
        return sel + 1;
    }

    return sel;
}

/** Copies the text of a field that is copied only when it is left (.blur): on a tap the send comes before that. */
export function takeTyped(el) {
    if (el?._x_model && Array.from(el.attributes).some((a) => a.name.startsWith('wire:model.blur'))) {
        el._x_model.set(el.value);
    }
}

export function builder(cfg) {
    return {
        // typing on the page itself (admin-builder-type.js)
        ...typeParts({ mark: { hint: markHint, item: markItem, open: openAt, shown: shownEl } }),
        ...addParts({ on: cfg.adds?.on === true, pics: cfg.adds?.pics === true, max: cfg.adds?.max ?? 0 }),
        typeCfg: cfg.texts ?? {},
        figCfg: cfg.figures ?? {},
        open: false,
        drawer: null,
        tab: 'lib',
        sel: null,
        q: '',
        ...panelParts(),
        ...mainParts(),
        device: 'desktop',
        menu: false,
        // «Mã trang» (bsPageCode below): its drawer is open
        code: false,
        busy: false,
        // the block «Lên» / «Xuống» is moving: { at: where it is now, to: where the presses so far take it }
        moving: null,
        // «Lưu & thu nhỏ» alone is on its way: its button says «Đang lưu…»
        saving: false,
        count: 0,
        view: 'empty',
        state: 'idle',
        slow: false,
        errCode: 0,
        retryIn: 0,
        scale: 1,
        // the colour set the page shows on trial, { i: its block, set, held: pressed, so it stays until the page
        // answers }, or null; and the card under the pointer or the keyboard's focus, until it is pressed
        looking: null,
        lookAt: null,
        // the part of the chosen block in view, in the frame's pixels ([x, y, w, h], from its page), and a
        // count that goes up when the frame moves on the screen: where the toolbar goes at full size
        box: null,
        moved: 0,
        barFocus: false,
        barWant: false,
        lastAt: {},
        // [right, bottom] of «Chèn khối» on the chosen block's top line, in the page's view
        pill: null,
        // the chosen block lies over the one above (the floating figures): its toolbar goes to its bottom,
        // above the strip of its name; how tall that strip is, else 0
        foot: 0,
        // a row was chosen by the last press on the rows (`at`: that press)
        fresh: false,
        at: null,
        // «Hoàn tác» / «Làm lại»: the history (history() above), a step being put back, the editor's
        // updates still on their way (and who waits for them), the message at the bottom (x-bs-admin::toast)
        hist: null,
        restoring: false,
        pending: 0,
        waits: [],
        // the last press on the page that came while an update was on its way (pressLater)
        later: null,
        stamping: 0,
        toast: null,
        toastSeq: 0,
        // what a screen reader hears after «Hoàn tác» / «Làm lại» (x-bs-admin::sr-live)
        said: '',
        // the last step was refused or its call lost: a held Ctrl+Z does not send it again
        stepStuck: false,
        dirty: false,
        flushing: null,
        line: '',
        st: 'saved',
        stText: '',
        stShort: '',
        address: '',
        preview: cfg.preview || null,
        opener: null,
        frames: { a: { win: null, nonce: null, rev: 0, print: null }, b: { win: null, nonce: null, rev: 0, print: null } },
        // how many updates of the editor were sent or have landed: a page drawn before the last one may
        // show the blocks at other places, so what is clicked on it is not acted on until it is current
        rev: 0,
        shown: null,
        // when that page took the place of another one (performance.now()), and whether the pointer went down on the
        // toolbar just after (barHear)
        shownAt: null,
        barSoon: false,
        barMove: null, // «Lên» or «Xuống» when the press before was on it
        loading: null,
        lastPrint: null,
        scroll: null,
        formsErr: null,
        names: [],
        // each block's own id (BlockIds, null when it has none), from the last redraw
        ids: [],
        // the slide each slider shows on the page (its block's id => place in its list, board 27 pvSlide
        // by b.id), so a page drawn again shows it again, also after the blocks moved
        slideAt: {},
        icons: [],
        // the places of the blocks hidden from visitors, and of the shared blocks, from the last
        // redraw; and what the page says over a hidden one
        hiddenAt: [],
        sharedAt: [],
        offSay: '',
        offShort: '',
        // where the focus goes on the next page drawn, set when a block went in or was removed from the
        // toolbar; dropped as soon as the member is elsewhere (typing, a panel, a failed load, closing)
        refocus: null,
        // the chosen block is scrolled into view on the next page drawn that holds it (after «Sửa nội
        // dung» on a block of the editor, or a block added from «Thêm Khối»)
        showNext: false,
        // «Soạn thảo» (builder/prose) is in the middle column in place of the page, and its writing areas
        // (proseAreas, admin-rich-editor.js, loaded the first time it opens)
        writing: false,
        pv: null,
        pvFrom: null,
        // opened from one block's «Mở khung lớn» (board 27 blockCtx): «Quay lại bố cục» shows and
        // the bar's «Soạn thảo | Trình dựng» hides
        pvCtx: false,
        pvWait: null,

        init() {
            this.device = keptDevice();
            this.itemsOf();
            this.forms = formsKeeper({
                drawn: () => this.$refs.live?.dataset.pbForms === '1',
                call: (open) => (open ? this.$wire.openBuilder() : this.$wire.closeBuilder()),
                told: (status) => {
                    this.formsErr = status;
                },
            });
            this.count = this.liveCount();
            this.readNames();
            this.pace = pacer();
            this._msg = (e) => this.message(e);
            this._pop = () => {
                if (this.open && !new URL(window.location.href).searchParams.has('builder')) {
                    this.close(false);
                }
            };
            this._open = (e) => this.start(e.detail && e.detail.opener, true, e.detail || {});
            this._placed = (e) => this.placed(e);
            window.addEventListener('message', this._msg);
            // (asked by the page itself as the pointer goes down on it: sf-builder-bridge.js)
            window.pbJustShown = (e) => this.justShown(e);
            this._item = (e) => this.panelItem(e);
            window.addEventListener('focusin', this._item);
            this._looks = (e) => this.lookHear(e);
            LOOK_EVENTS.forEach((type) => window.addEventListener(type, this._looks, { passive: true }));
            window.addEventListener('pointerdown', this._item);
            window.addEventListener('popstate', this._pop);
            this._iconShut = (e) => this.iconShut(e.detail?.i, e.detail?.path, e.detail?.done === true);
            window.addEventListener('bs-icon-shut', this._iconShut);
            // a figure typed on the page is in no field, so the editor's own question does not know of it: not while it
            // is typed, nor when it could not be sent
            this._stay = guardLeave({ dirty: () => (!!this.typing?.kind && this.typing.said !== this.typing.was) || (!!this.unsentFor && this.dirty) });
            window.addEventListener('bs-builder-open', this._open);
            window.addEventListener('bs-ins-done', this._placed);
            window.addEventListener('bs-ref-placed', this._placed);
            // a block copied in another tab: this one asks the editor what is copied now (the message holds nothing)
            if (typeof window.BroadcastChannel === 'function') {
                this._clip = new window.BroadcastChannel(CLIP);
                this._clip.onmessage = () => this.clipMoved();
            }
            focusShown([this.$refs.frame_a, this.$refs.frame_b].filter(Boolean), () => this.$refs['frame_' + this.shown]);
            this.$watch('busy', () => this.pressLater());
            this.$watch('drawer', () => this.lookOff());
            this.$watch('sel', (i) => {
                this.lookOff();
                this.itemLeft(i);
                // nothing chosen: no toolbar is waited for any more
                if (i === null) {
                    this.barWant = false;
                }
                // the block chosen with the layout on screen comes back with it. A change of the layout records
                // its step (track) before it chooses a block, so the step before keeps its own choice
                if (this.hist) {
                    this.hist.now.sel = i;
                }
                // the text being typed on the page ends with the choice of its block
                if (this.typing && this.typing.i !== i) {
                    this.typeStop();
                }
                this.pop = null;
                this.tell('select', { i, show: true, over: this.barOver() });
                // once the press has shown its answer: only the ring under the mouse needs it
                setTimeout(() => this.typeTell(), 60);
            });
            const lw = window.Livewire;
            if (lw && typeof lw.hook === 'function') {
                this._off = lw.hook('commit', (commit) => this.committing(commit));
            }
            if (typeof ResizeObserver === 'function') {
                this._ro = new ResizeObserver(() => {
                    this.fitFrame();
                    this.placeMenu();   // the phone turned with «⋯» open
                });
                this._ro.observe(this.$refs.center);
            }
            this.watchSave();
            this.track();
            const at = new URL(window.location.href);
            if (this.preview && at.searchParams.get('builder') === '1') {
                // opened from an item of «Kiểm tra trước khi đăng» in another language: on that item's block
                const want = at.searchParams.get('pbsel');
                if (want !== null) {
                    at.searchParams.delete('pbsel');
                    window.history.replaceState(window.history.state, '', at);
                }
                this.$nextTick(() => this.start(null, false, /^\d+$/.test(want ?? '') ? { sel: Number(want) } : {}));
            }
        },

        // a block went in from «Chọn khối để chèn» or the shared block picker opened from it: chosen, with the
        // focus on its own button on the page once the page is drawn again. A template put on a page that has
        // blocks (at: null) leaves none chosen (board 27 applyTemplate). The step is recorded first
        placed(e) {
            const at = e.detail?.at;
            if (!this.open || !(Number.isInteger(at) || at === null)) {
                return;
            }
            e.preventDefault();
            this.track();
            this.count = this.liveCount();
            this.itemReset(); // a group brings several blocks, a template another layout: no press waits, no item stays open
            if (at === null) {
                this.sel = null;

                return;
            }
            this.sel = Math.min(at, Math.max(0, this.count - 1));
            this.leaveFor(this.sel);
        },

        destroy() {
            window.removeEventListener('message', this._msg);
            window.removeEventListener('focusin', this._item);
            LOOK_EVENTS.forEach((type) => window.removeEventListener(type, this._looks));
            window.removeEventListener('pointerdown', this._item);
            this.barOff?.();
            clearTimeout(this.barWait);
            window.removeEventListener('bs-icon-shut', this._iconShut);
            this._stay?.();
            window.removeEventListener('popstate', this._pop);
            window.removeEventListener('bs-builder-open', this._open);
            window.removeEventListener('bs-ins-done', this._placed);
            window.removeEventListener('bs-ref-placed', this._placed);
            this._clip?.close();
            this.disarm(true);
            // closed first, so the last writing-area push cannot schedule a request on a component that is gone
            this.open = false;
            this.pvOff();
            if (typeof this._off === 'function') {
                this._off();
            }
            if (this._ro) {
                this._ro.disconnect();
            }
            if (this._mo) {
                this._mo.disconnect();
            }
            this.pace.stop();
            clearTimeout(this._timer);
            clearTimeout(this._slow);
            document.documentElement.classList.remove('pb-lock');
        },

        // each block's name and glyph as «Bố cục» shows them (null for a written body), from the last redraw
        readNames() {
            const read = (key, from = this.$refs.live) => {
                try {
                    const v = JSON.parse(from?.dataset[key] ?? '[]');

                    return Array.isArray(v) ? v : [];
                } catch {
                    return [];
                }
            };
            this.names = read('pbNames');
            this.icons = read('pbIcons');
            this.ids = read('pbIds');
            this.hiddenAt = read('pbHiddenAt', this.$refs.hid);
            this.sharedAt = read('pbSharedAt', this.$refs.hid);
            this.offSay = this.$refs.hid?.dataset.pbSay ?? '';
            this.offShort = this.$refs.hid?.dataset.pbSayShort ?? '';
        },

        // whether block i is hidden from visitors, and whether its toolbar offers «Ẩn / hiện với khách»
        // (board 27: not for a shared block's place, unless it is hidden already)
        isHidden(i) {
            return this.hiddenAt.includes(i);
        },
        canHide(i) {
            return Number.isInteger(i) && (this.isHidden(i) || !this.sharedAt.includes(i));
        },

        // a colour set under the mouse or the keyboard's focus (board 27): the chosen block on the page
        // shows it until the pointer or the focus leaves. A pressed one stays until the page drawn with it is
        // in, so the old colours never come back in between. Only the page is told: nothing is saved, no step
        // is recorded and the editor is not asked
        lookHear(e) {
            const card = lookCard(e.target);
            if (e.type === 'click') {
                if (card) {
                    // a pressed card has nothing more to try until it is entered again, or «Hoàn tác» would seem to do
                    // nothing under a still pointer
                    this.lookAt = null;
                    if (this.looking) {
                        this.looking.held = true;
                    }
                }
            } else if (!card) {
                // also when the card itself is gone, or can no longer be tried; a mouse at rest (the panel scrolls
                // under it) ends nothing of the card the keyboard is on
                if (e.type === 'pointerover' && !(lookCard(this.lookAt) && byKeyboard(this.lookAt))) {
                    this.lookOff();
                }
            } else if (!card.contains(e.relatedTarget)) {
                // (a move between the parts of one card is neither an entry nor a leave)
                if (e.type === 'pointerout' || e.type === 'focusout') {
                    // the focus leaving a card pressed before ends nothing of the one pointed at now
                    if (card === this.lookAt) {
                        this.lookOff();
                    }
                } else if (e.type === 'pointerover' ? e.pointerType !== 'touch' : byKeyboard(card)) {
                    this.lookOn(card);
                }
            }
        },

        lookOn(card) {
            this.lookAt = card;
            const i = Number(card.dataset.pbLook);
            const set = card.dataset.pbSet;
            // the page's places are right only while it shows the blocks as they are: until then the card waits (lookBack)
            if (i === this.sel && current(this.frames[this.shown], this.rev) && (this.looking?.i !== i || this.looking.set !== set)) {
                this.looking = { i, set, held: false };
                this.tell('look', { i, set });
            }
        },

        // nothing is pointed at any more; `all`: a pressed set ends too
        lookOff(all = false) {
            this.lookAt = null;
            if (this.looking && (all || !this.looking.held)) {
                this.tell('look', { i: this.looking.i, set: null });
                this.looking = null;
            }
        },

        // the page on screen shows the blocks as they are, with no update on its way: a set pressed for nothing
        // (refused, lost, undone, the one it had) ends, and the card pointed at meanwhile shows
        lookBack() {
            if (this.pending > 0 || !current(this.frames[this.shown], this.rev)) {
                return;
            }
            if (this.looking) {
                this.looking.held = false;
            }
            if (this.lookAt?.isConnected && Number(this.lookAt.dataset.pbLook) === this.sel) {
                this.lookOn(this.lookAt);
            } else {
                this.lookOff();
            }
        },

        // a message to the page on screen, which drops anything without its nonce. One drawn before the blocks
        // changed is told of a block where it shows it, of none when it does not
        tell(type, data = {}) {
            const f = this.shown ? this.frames[this.shown] : null;
            if (f && f.win && this.view === 'frame') {
                if (Number.isInteger(data.i) && data.ins !== true && type !== 'scroll' && f.ids && !this.typeCurrent(f, this.rev)) {
                    const id = idsOf(this.blocksNow())[data.i] ?? null;
                    const i = id === null ? -1 : f.ids.indexOf(id);
                    data = { ...data, i: i < 0 && type === 'select' ? null : i };
                }
                f.win.postMessage({ ...data, type, nonce: f.nonce }, window.location.origin);
            }
        },

        // what the page needs to draw its buttons: the blocks' names, the words, the admin's text size
        hello(show = false) {
            const root = window.getComputedStyle(document.documentElement);
            const boost = root.getPropertyValue('--user-text-boost').trim();
            const px = Number.parseFloat(boost) * (boost.endsWith('rem') ? Number.parseFloat(root.fontSize) : 1);
            // a page the blocks have changed again since: the names of the blocks it shows, none for one that is gone
            const f = this.frames[this.shown];
            const now = f?.ids && !this.typeCurrent(f, this.rev) ? idsOf(this.blocksNow()) : null;
            const names = now ? f.ids.map((id) => (id === null ? null : this.names[now.indexOf(id)] ?? null)) : this.names;
            this.tell('init', {
                names: names.slice(0, MAX_BLOCKS),
                say: {
                    pick: this.say('pick'), ins: this.say('ins'), insAt: this.say('ins_at'), pill: this.say('ins_pill'), end: this.say('end'),
                    slPrev: this.say('sl_prev'), slNext: this.say('sl_next'), slGo: this.say('sl_go'), slOf: this.say('sl_of'), slGroup: this.say('sl_group'), slTip: this.say('sl_tip'),
                    off: this.offSay,
                    offShort: this.offShort,
                    floatOver: this.say('float_over'),
                    noLink: this.say('no_link'), badLink: this.say('bad_link'),
                },
                boost: Number.isFinite(px) ? Math.max(0, Math.min(16, Math.round(px))) : 0,
            });
            this.tell('scale', { s: this.scale });
            this.tell('select', { i: this.sel, show, over: show ? this.barOver() : 0 });
            this.typeTell();
            for (const [id, n] of Object.entries(this.slideAt)) {
                const i = this.ids.indexOf(id);
                if (i >= 0 && i < this.count) {
                    this.tell('slide', { i, n });
                }
            }
        },

        // the id block i holds (BlockIds' shape), or null: a block without one has no slide remembered
        blockId(i) {
            const id = this.ids[i];

            return typeof id === 'string' && /^[a-z0-9][a-z0-9_-]{5,39}$/.test(id) ? id : null;
        },

        // slide n of block i's list is the one its page shows
        keepSlide(i, n) {
            const id = this.blockId(i);
            if (id !== null && this.slideAt[id] !== n) {
                this.slideAt = { ...this.slideAt, [id]: n };
            }
        },

        // a card of a slider's list chosen in the right panel (focus or click in it): the page shows that slide
        panelItem(e) {
            const it = itemOf(e.target instanceof Element ? e.target.closest('#pb-right [data-pb-item]')?.dataset.pbItem : null);
            const id = it && it.list === 'slides' ? this.blockId(it.i) : null;
            if (it && it.list === 'slides' && (id === null || this.slideAt[id] !== it.n)) {
                this.keepSlide(it.i, it.n);
                this.tell('slide', { i: it.i, n: it.n });
            }
        },

        liveCount() {
            const n = Number.parseInt(this.$refs.live?.dataset.pbCount ?? '0', 10);

            return Number.isNaN(n) ? 0 : n;
        },

        say(key, words = {}) {
            return String(cfg.say[key] ?? '').replace(/:(\w+)/g, (m, k) => (k in words ? String(words[k]) : m));
        },

        // «Mở trình dựng toàn màn hình»: content not saved yet is saved first (Editor::openBuilder); saved
        // content opens at once, and the same call has the editor draw every block's form for the right
        // panel (it draws none while the builder is closed).
        async start(opener, push = true, want = {}) {
            if (this.open || this.busy) {
                return;
            }
            this.opener = opener || document.activeElement;
            // a text-only page's band opens as its layout (Editor::openBuilder): the builder waits for it
            if (!this.preview || this.$wire?.proseHead) {
                this.busy = true;
                let url = null;
                try {
                    url = await this.$wire.openBuilder();
                } catch {
                    url = null;
                }
                this.busy = false;
                if (!url) {
                    this.toBad(document, document.getElementById('entry-title'));

                    return;
                }
                this.preview = url;
            }
            this.open = true;
            this.offSaid = false;
            this.forms.sync(true);
            document.documentElement.classList.add('pb-lock');
            if (push) {
                // after the first save's own address change (Editor::persist replaces the URL)
                requestAnimationFrame(() => {
                    const u = new URL(window.location.href);
                    u.searchParams.set('builder', '1');
                    window.history.pushState({ ...(window.history.state || {}), bsBuilder: 1 }, '', u);
                });
            }
            this.count = this.liveCount();
            this.readNames();
            // «Sửa nội dung» on a block of the editor opens with that block chosen and shown; «Thêm khối» on
            // «Thêm Khối». At 1023px and below the panels are drawers: the one with the block's form, or
            // with the blocks to add, opens.
            let side = null;
            if (Number.isInteger(want.sel) && want.sel >= 0 && want.sel < this.count) {
                this.sel = want.sel;
                this.tab = 'outline';
                this.showNext = true;
                side = 'right';
            } else if (want.tab === 'lib') {
                this.tab = 'lib';
                side = 'left';
            }
            // at 1023px and below the panels are drawers: the one asked for opens with the layer, so its close
            // button is drawn by the time the focus goes to it
            const drawn = side !== null && window.matchMedia('(max-width: 1023px)').matches;
            if (drawn) {
                this.openDrawer(side, this.$refs.h1fo);
            }
            this.$nextTick(() => {
                this.fitFrame();
                this.load();
                if (!drawn) {
                    this.$refs.h1fo?.focus();
                }
            });
        },

        // Leaving the builder: the browser's Back closes it as «Thu nhỏ» does, with the changes kept.
        close(back = true) {
            if (!this.open) {
                return;
            }
            if (this.typing) {
                this.typeEnd(null);
            }
            this.lookOff(true);
            this.pop = null;
            this.open = false;
            this.disarm(true);
            this.drawer = null;
            this.menu = false;
            this.refocus = null;
            this.startOff();
            this.showNext = false;
            this.pvOff();
            this.pace.stop();
            document.documentElement.classList.remove('pb-lock');
            this.forms.sync(false);
            if (back) {
                if (window.history.state && window.history.state.bsBuilder) {
                    window.history.back();
                } else {
                    const u = new URL(window.location.href);
                    u.searchParams.delete('builder');
                    window.history.replaceState(window.history.state, '', u);
                }
            }
            const o = this.opener;
            this.opener = null;
            this.$nextTick(() => {
                (shownEl(o) ? o : document.querySelector('[data-pb-open]'))?.focus();
            });
        },

        changes() {
            const n = Number.parseInt(this.$refs.live?.dataset.pbChanges ?? '0', 10);

            return Number.isNaN(n) ? 0 : n;
        },

        // «Thu nhỏ»: unsent typing goes first, so the count is true; live content with changes asks.
        async shrink() {
            if (this.busy) {
                return;
            }
            if (this.typing) {
                await this.typeStop();
            }
            try {
                await this.$wire.$commit();
            } catch {
                // offline: the editor's own bar says so; the question below still guards the changes
            }
            if (this.changes() > 0 && this.$refs.live?.dataset.pbLive === '1') {
                // «Còn thay đổi chưa lưu»: «Ở lại» / «Thoát không lưu» (the changes stay in the editor,
                // unsaved; its own leave question still guards them) / «Lưu & thoát»
                const answer = await window.bsConfirm({
                    icon: 'warning',
                    danger: false,
                    title: this.say('leave_title'),
                    text: this.say('leave_text'),
                    confirm: this.say('leave_save'),
                    deny: this.say('leave_nosave'),
                    cancel: this.say('leave_stay'),
                    focusCancel: false,
                });
                if (answer === 'confirm') {
                    await this.saveShrink();
                } else if (answer === 'deny') {
                    this.close();
                }

                return;
            }
            this.close();
        },

        // «Lưu & thu nhỏ» / «Lưu & thoát»: the save the editor's leave dialog runs; closes once nothing
        // is left to save and no field is in error, else stays with the focus on the field to fix.
        async saveShrink() {
            const save = this.$refs.live?.dataset.pbSave ?? 'save';
            // '': content locked for this member, no save to run
            if (this.busy || save === '' || this.justStopped()) {
                return;
            }
            this.busy = true;
            this.saving = true;
            this.disarm();
            let sent = true;
            if (this.typing) {
                await this.typeStop();
            }
            if (this.unkeptStops()) {
                // the message goes with the builder: it is said before the builder closes
                this.busy = false;
                this.saving = false;

                return;
            }
            try {
                await this.$wire[save]();
            } catch {
                sent = false;
            }
            this.busy = false;
            this.saving = false;
            if (sent && this.changes() === 0 && !document.querySelector('[data-entry-editor] [aria-invalid="true"]')) {
                this.close();

                return;
            }
            await this.toBad(this.$root, this.$refs.status);
        },

        // The focus on the first field to fix, also one that is hidden: its block is chosen, its part of the
        // panel and what folds it open first. One that cannot be shown leaves it to the next that is, then to
        // `other`.
        async toBad(root, other = null) {
            await frame();
            const fields = () => Array.from(root.querySelectorAll('[aria-invalid="true"]:not([disabled])'));
            const bad = fields()[0];
            const insp = this.open ? bad?.closest('[data-pb-insp]') : null;
            if (insp) {
                const i = Number(insp.dataset.pbInsp);
                if (this.writing) {
                    await this.closeProse(i);
                }
                this.sel = i;
                if (this.drawer !== 'right' && window.matchMedia('(max-width: 1023px)').matches) {
                    this.openDrawer('right');
                }
                openAt(this.$root, i, bad);
            }
            for (let fold = bad?.closest('details'); fold; fold = fold.parentElement?.closest('details')) {
                fold.open = true;
            }
            // once it shows, and after a drawer that opens has given the focus to its close button
            await this.$nextTick();
            await frame();
            await frame();
            (shownEl(bad) ? bad : fields().find(shownEl) ?? other)?.focus();
        },

        // An update of this editor is sent (Livewire's commit hook): on its way it may move the blocks, so
        // the page on screen waits for it; once it landed the page is reloaded (changed); however it ended
        // (refused, cancelled, the network lost) a page still drawn from the blocks as they are is usable again.
        committing({ component, succeed, respond }) {
            if (!component || !this.$wire || component.id !== this.$wire.$id) {
                return;
            }
            this.rev++;
            this.typeSent();
            this.pending++;
            let ended = false;
            succeed(() => {
                this.unsentFor = null; // what an earlier send lost went with this one
                requestAnimationFrame(() => this.changed());
            });
            respond(() => {
                if (!ended) {
                    ended = true;
                    this.pending = Math.max(0, this.pending - 1);
                    if (this.pending === 0) {
                        this.waits.splice(0).forEach((go) => go());
                    }
                }
                this.stamping++;
                requestAnimationFrame(() => {
                    this.stamping--;
                    this.keepRev();
                });
            });
        },

        // A Livewire update of the editor landed: read the new count, keep the selection in range, reload.
        changed() {
            this.track();
            this.rev++;
            this.count = this.liveCount();
            this.readNames();
            this.askStale();
            if (this.sel !== null && this.sel >= this.count) {
                this.sel = this.count > 0 ? this.count - 1 : null;
            }
            this.forms.redrawn();
            hit.due?.();
            if (this.open) {
                this.keepRev();
                if (this.writing) {
                    this.pvSync();
                } else {
                    this.load();
                }
            }
        },

        // what the frame is sent for the blocks as they are now (the language, the page's «Khung trang»,
        // the title, the blocks: last, where drawnWith reads them back)
        printNow(blocks = this.blocksNow()) {
            return `${this.$wire.locale}\n${frameOf(this.$wire.pageFrame) ?? ''}\n${this.$wire.title}\n${JSON.stringify(blocks)}`;
        },

        // an update that left the blocks as they were: the page on screen (or the one on its way) still
        // shows them where they are
        keepRev() {
            const print = this.printNow();
            // (while an update is on its way the blocks may still move)
            if (this.pending === 0) {
                stamp(this.frames, [this.shown, this.loading], print, this.rev);
            }
            // a page drawn while this update was on its way has its `rev` but not its blocks
            if (this.frames[this.shown]?.print === print) {
                this.lookBack();
            }
            this.pressLater();
        },

        // A press on the page while an update is on its way (the draft saves itself soon after a change) is acted
        // on once it has landed. The newest one counts, and none does once the member went on elsewhere: another
        // block chosen, the focus moved, a step of the editor started since (it may move the blocks; one under way
        // as the page was pressed ends first, with a choice of its own).
        // A page still on screen as it was pressed, which shows the blocks as they are, is answered as pressed. Any
        // other time (its next version waits for its turn, or came meanwhile) the press counts for the very block it
        // was made on, by its id, wherever that is now; a slide or words of an item, by all that item said (pathNow),
        // and the words only where they still stand. Not certain, or gone: nothing happens.
        // Words are typed in on a page that shows the blocks as they are: the next one makes the press again (`again`)
        pressLater() {
            const was = this.later;
            if (!was || this.pending + this.stamping > 0 || (this.busy && was.busy)) {
                return;
            }
            const frame = this.frames[this.shown];
            const at = globalThis.document?.activeElement;
            if (!this.open || this.busy || (this.sel !== was.sel && !was.busy) || (at !== was.at && !(this.nobodys(at) && this.nobodys(was.at)))) {
                this.later = null;

                return;
            }
            const right = this.typeCurrent(frame, this.rev);
            if (right && frame === was.frame) {
                this.later = null;
                this.pressed(was.d);

                return;
            }
            const { d, id } = was;
            const blocks = this.blocksNow();
            const i = was.end ? blocks.length : id === null ? -1 : idsOf(blocks).indexOf(id);
            const words = d.type === 'text' && i >= 0 && i === this.sel;
            if (words && !right) {
                return;
            }
            this.later = null;
            // not on a block that is gone, nor taking back a choice the step under way made of the same block
            if (i < 0 || (d.type === 'select' && d.kb !== true && i === this.sel && was.on !== id)) {
                return;
            }
            const path = words || d.type === 'slide' ? pathNow(drawnWith(was.frame, d.i), blocks[i].props, words ? d.path : `slides.${d.n}`) : '';
            if (path === null || (words && !this.typeStands(i, path, d.text))) {
                return;
            }
            if (words) {
                this.tell('again', { i, path, text: d.text });

                return;
            }
            this.count = this.liveCount();
            this.readNames();
            this.pressed(d.type === 'insert' ? { ...d, at: i } : d.type === 'slide' ? { ...d, i, n: Number(path.split('.')[1]) } : d.type === 'text' ? { type: 'select', i, kb: false, hint: d.hint } : { ...d, i });
        },

        // where the page is scrolled to, on a page drawn from the blocks `ids`: at the same block, or at the top of
        // the one that took the place of a block that is gone; above the first block it is the page's own head
        scrollAt(ids) {
            const { i, off, id } = this.scroll;
            const k = off < 0 || (id ?? null) === null ? i : ids.indexOf(id);

            return k < 0 ? { i: Math.min(i, ids.length - 1), off: 0 } : { i: k, off };
        },

        // the button of block i on the page has the focus once the next page is drawn (`path`: the one put there for
        // that field); block i goes by its id, as another change may move it before
        leaveFor(i, path = null) {
            const id = idsOf(this.blocksNow())[i] ?? null;
            this.refocus = { i, ins: false, ...(id === null ? {} : { id }), ...(path ? { path } : {}) };
        },

        // the right panel's forms could not be drawn (formsKeeper): why, in the words the frame's refusals use
        formsText() {
            return [403, 404, 419].includes(this.formsErr) ? this.say('err_' + this.formsErr) : this.say('forms_err');
        },

        formsRetry() {
            this.formsErr = null;
            this.forms.retry();
        },

        // typing in a field of the panel: the field's change goes to the editor when the field is left
        // (flush), a step of its own, never riding along with the next block change («Hoàn tác» would
        // take it back unsaid); the focus a block going in left for the next page is not taken back
        typed(e) {
            // typing in a writing area of «Soạn thảo» is sent when the area is left (its field's own input)
            if (typeof e?.target?.closest === 'function' && e.target.closest('[data-pv-area]')) {
                return;
            }
            this.refocus = null;
            this.startOff();
            if (!(typeof e?.target?.closest === 'function' && e.target.closest('input[type=search]'))) {
                this.dirty = true;
                this.disarm();
            }
            if (this.open && !this.writing) {
                this.pace.ask(DEBOUNCE, () => this.post());
            }
        },

        load() {
            this.pace.ask(0, () => this.post());
        },

        retry() {
            this.lastPrint = null;
            this.state = 'idle';
            this.pace.ask(0, () => this.post());
        },

        blocksNow() {
            const w = this.$wire;
            if (w.prose) {
                const html = String(w.bodyHtml ?? '');
                // a text-only page's band (Editor::proseHead) stays in front of its text
                const head = w.proseHead ? [w.proseHead] : [];

                return blankHtml(html) ? head : [...head, { type: 'richtext_html', props: { ...(w.proseLook || {}), html } }];
            }
            const b = w.blocks;

            return Array.isArray(b) ? b : Object.values(b || {});
        },

        post() {
            if (!this.open || !this.preview) {
                return;
            }
            // never drawn again under the letters being typed on it: once they end
            if (this.typing) {
                this.typing.late = true;

                return;
            }
            const blocks = this.blocksNow();
            if (blocks.length === 0) {
                this.view = 'empty';
                this.state = 'idle';
                this.lastPrint = null;

                return;
            }
            const print = this.printNow(blocks);
            if (print === this.lastPrint && this.state !== 'error') {
                this.keepRev();

                return;
            }
            this.lastPrint = print;
            this.view = 'frame';
            const slot = this.shown === 'a' ? 'b' : 'a';
            const nonce = makeNonce();
            const ids = idsOf(blocks);
            this.frames[slot] = { win: freshFrame(this.$refs['frame_' + slot]), nonce, rev: this.rev, print, ids, at: this.scroll };
            this.loading = slot;
            const form = this.$refs.form;
            form.elements.locale.value = this.$wire.locale;
            form.elements.title.value = this.$wire.title;
            form.elements.blocks.value = JSON.stringify(blocks);
            // (a page drawn before the field existed has none: the stored frame is drawn)
            if (form.elements.frame) {
                form.elements.frame.value = frameOf(this.$wire.pageFrame) ?? '';
            }
            form.elements.nonce.value = nonce;
            form.target = 'pb-frame-' + slot;
            // where the page was: the frame's script scrolls back there before it says ready
            const to = this.scroll ? this.scrollAt(ids) : null;
            form.action = this.preview + (to ? `#pb=${to.i}.${to.off}` : '');
            form.submit();
            clearTimeout(this._timer);
            clearTimeout(this._slow);
            this.slow = false;
            this.state = 'loading';
            this._slow = setTimeout(() => {
                this.slow = this.state === 'loading';
            }, SLOW);
            this._timer = setTimeout(() => this.failed(0, 0), TIMEOUT);
        },

        failed(code, retry) {
            this.refocus = null;
            // words pressed wait for a page that shows the blocks as they are: none comes by itself now
            if (this.later?.d.type === 'text') {
                this.later = null;
            }
            this.startOff();
            clearTimeout(this._timer);
            clearTimeout(this._slow);
            this.loading = null;
            this.slow = false;
            this.state = 'error';
            this.errCode = code;
            this.retryIn = retry;
        },

        errText() {
            if (this.errCode === 429) {
                return this.say('err_429', { s: this.retryIn });
            }

            return this.say(this.errCode ? 'err_' + this.errCode : 'err_time');
        },

        message(event) {
            const d = trusted(event, {
                origin: window.location.origin,
                frames: { shown: this.shown ? this.frames[this.shown] : null, loading: this.loading ? this.frames[this.loading] : null },
                count: Math.max(this.count, 1),
            });
            if (!d) {
                return;
            }
            // a key, a click, words typed or anything added on the page in the frame is the member's own action
            // (admin-session.js)
            if (['key', 'select', 'insert', 'add', 'text', 'typed', 'done'].includes(d.type)) {
                window.bsPersonActed?.();
                this.later = null;
            }
            if (d.type === 'ready') {
                clearTimeout(this._timer);
                clearTimeout(this._slow);
                if (this.typing) {
                    // the next page is ready while the one on screen is typed in: it takes its place after
                    this.typing.held = event;

                    return;
                }
                if (this.typeWaits(event)) {
                    return;
                }
                // the focus was in the page that is going: it goes on in the new one, at the same button
                const was = this.shown ? this.$refs['frame_' + this.shown] : null;
                const inPage = !!was && document.activeElement === was;
                this.shown = this.loading;
                this.shownAt = was && performance.now();
                this.loading = null;
                // a page drawn anew shows the blocks as they are; a press still on its way is not among them
                if (!this.looking?.held || this.pending === 0) {
                    this.looking = null;
                }
                this.slow = false;
                this.state = 'ready';
                // the chosen block shown once, by the first page that holds it
                const show = this.showNext && this.sel !== null && this.sel < d.n;
                if (show) {
                    this.showNext = false;
                }
                this.hello(show);
                // scrolled since this page was asked for: it opens where the one before it is now
                if (!show && this.scroll && this.scroll !== this.frames[this.shown].at) {
                    this.tell('scroll', this.scrollAt(this.frames[this.shown].ids));
                }
                if (this.looking) {
                    this.tell('look', { i: this.looking.i, set: this.looking.set });
                }
                this.lookBack();
                // a focus set when a block went in or was removed goes on only if nothing took it since
                // (nor on an item of a block that is not the chosen one any more)
                const { id = null, ...left } = this.refocus ?? {};
                const i = id === null ? left.i : idsOf(this.blocksNow()).indexOf(id);
                const kept = i >= 0 && (!left.path || i === this.sel) && this.focusFree() ? { ...left, i } : null;
                this.refocus = null;
                const back = kept ?? (inPage && this.sel !== null ? { i: this.sel, ins: false } : null);
                // «Liên kết tới…» or «Biểu tượng» on its way takes the focus where it leads: the page, which hears this
                // later, does not take it back. Once the member has chosen another block, it leads nowhere
                const link = this.linking > 0 && this.sel === this.linkFor.i && (this.ids[this.sel] ?? null) === this.linkFor.id;
                if (back !== null || inPage) {
                    this.$nextTick(() => {
                        if (link && !this.focusFree()) {
                            return;
                        }
                        this.$refs['frame_' + this.shown]?.focus();
                        if (back !== null && !link) {
                            this.tell('focus', back);
                        }
                    });
                }
                // a press that waited goes on here, if nothing more is on its way
                if (this.later && !link) {
                    this.$nextTick(() => this.pressLater());
                } else {
                    this.later = null;
                }
                this.addStart();
            } else if (d.type === 'error') {
                this.failed(d.code, d.retry);
            } else if (d.type === 'scroll') {
                this.scroll = { i: d.i, off: d.off, id: this.frames[this.shown].ids?.[d.i] ?? null };
            } else if (d.type === 'rects') {
                this.box = d.rects[0] ?? null;
                this.pill = d.pill ?? null;
                this.foot = Number(d.foot) || 0;
                // drawn, the toolbar has its real size: placed again, and given the focus it waited for
                this.$nextTick(() => {
                    this.moved++;
                    this.barFocusNow(this.box === null);
                });
            } else if (d.type === 'typed' || d.type === 'done') {
                this.typeSay(d);
            } else if (d.type === 'add') {
                this.addPress(d);
            } else if (d.type === 'pressed') {
                this.barOff?.more();
            } else if (d.type === 'down') {
                // a page that took its place before the pointer is up would get half the press, and none a click
                this.barUntil = Math.max(this.barUntil, Date.now() + PRESS);
            } else if (d.type === 'notype') {
                this.typeOff();
            } else if (d.type === 'key' && d.key === 'Escape') {
                this.escape(true);
            } else if (d.type === 'key' && ['z', 'y', 'd'].includes(d.key)) {
                // a held Ctrl+Z in the page stops after a refused step, as it does here
                if (!(d.repeat === true && this.stepStuck)) {
                    this.hotkey(d.key, d.shift);
                }
            } else if (d.type === 'key' && (d.key === 'Delete' || d.key === 'Backspace')) {
                if (this.typeCurrent(this.frames[this.shown], this.rev) && typeof this.names[d.i] === 'string') {
                    this.remove(d.i, true);
                }
            } else if (['text', 'slide', 'select', 'insert'].includes(d.type)) {
                const frame = this.frames[this.shown];
                if (d.type === 'text' ? this.typeHears() : this.typeCurrent(frame, this.rev)) {
                    this.pressed(d);
                } else {
                    const old = frame.ids ?? [];
                    const end = d.type === 'insert' && old.length > 0 && d.at === old.length;
                    this.later = { d, frame, end, id: old[d.at ?? d.i] ?? null, sel: this.sel, on: idsOf(this.blocksNow())[this.sel] ?? null, busy: this.busy, at: globalThis.document?.activeElement };
                    this.pressLater();
                }
            }
        },

        // a press on the page that counts: words, a slide's arrows or dots, a block, «Chèn khối»
        pressed(d) {
            this.refocus = null; // the focus goes on at what was pressed, not where the step before left it
            if (d.type === 'text') {
                this.typeAsk(d);
            } else if (d.type === 'slide') {
                // a slide shown with the page's arrows or dots: its block chosen, its card in «Nội dung» marked
                this.keepSlide(d.i, d.n);
                if (this.sel !== d.i) {
                    this.sel = d.i;
                }
                const panel = globalThis.document?.getElementById('pb-right');
                if (panel) {
                    markItem(panel, d.i, 'slides', d.n, () => this.sel === d.i);
                }
            } else {
                this.pop = null;
                if (d.type === 'select') {
                    this.choose(d.i, d.kb === true, !!d.hint && d.bare !== true);
                    // a pointer's click: the field holding what was under it (and its group), once the form shows
                    const panel = globalThis.document?.getElementById('pb-right');
                    if (d.kb !== true && d.area === true) {
                        unmark();
                        this.textFocus(d.i);
                    } else if (d.kb !== true && panel) {
                        markHint(panel, d.i, d.hint ?? null, () => this.sel === d.i);
                    } else {
                        unmark();
                    }
                } else {
                    this.insertAt(d.at);
                }
            }
        },

        setDevice(v) {
            if (!WIDTHS[v]) {
                return;
            }
            this.device = v;
            this.menu = false;
            keepDevice(v);
            this.$nextTick(() => this.fitFrame());
        },

        deviceLabel() {
            return this.say('dev_' + this.device);
        },

        fitFrame() {
            const c = this.$refs.center;
            if (!c || !this.open) {
                return;
            }
            const cs = window.getComputedStyle(c);
            const roomW = c.clientWidth - Number.parseFloat(cs.paddingLeft || '0') - Number.parseFloat(cs.paddingRight || '0');
            const line = this.$refs.line ? this.$refs.line.offsetHeight : 0;
            const roomH = c.clientHeight - Number.parseFloat(cs.paddingTop || '0') - Number.parseFloat(cs.paddingBottom || '0') - line - 8;
            const w = WIDTHS[this.device];
            const f = fit(roomW, roomH, w);
            this.scale = f.s;
            this.moved++;
            // on the column: the frame and the toolbar over it take the same width
            c.style.setProperty('--pb-w', w + 'px');
            c.style.setProperty('--pb-h', f.height + 'px');
            c.style.setProperty('--pb-s', String(f.s));
            this.line = this.say('scale', { device: this.deviceLabel(), w, n: f.percent });
            this.tell('scale', { s: f.s });
        },

        // The left and right panels are drawers at 1023px and below: open one, its close button takes the
        // focus; closing gives the focus back to the button that opened it.
        openDrawer(side, from) {
            this._drawerFrom = from || document.activeElement;
            this.drawer = side;
            this.menu = false;
            this.$nextTick(() => take(this.$refs[side === 'left' ? 'leftClose' : 'rightClose']));
        },

        closeDrawer() {
            if (!this.drawer) {
                return;
            }
            this.drawer = null;
            const o = this._drawerFrom;
            this._drawerFrom = null;
            this.$nextTick(() => {
                if (shownEl(o)) {
                    take(o);
                }
            });
        },

        // «⋯»'s open menu hangs from the right edge of «⋯», which stands at the left of the screen once enlarged text
        // has wrapped the bar: moved in as far as it would run out there
        placeMenu() {
            const box = this.$refs.menu;
            if (!this.menu || !box) {
                return;
            }
            box.style.marginRight = '';
            const left = box.getBoundingClientRect().left;
            if (left < 8) {
                box.style.marginRight = `${left - 8}px`;
            }
        },

        // «⋯»: opens on its first item; Escape or Tab closes it with the focus back on «⋯».
        toggleMenu() {
            this.menu = !this.menu;
            if (this.menu) {
                // the frame after the one that shows it: until then it has no place on the screen and takes no focus
                this.$nextTick(() => requestAnimationFrame(() => {
                    if (!this.menu) {
                        return;
                    }
                    this.placeMenu();
                    // the checked frame size when the sizes are shown (1023px and below), else the first item
                    const items = this.menuItems();
                    (items.find((el) => el.getAttribute('aria-checked') === 'true') || items[0])?.focus();
                }));
            }
        },

        // «Mã trang (chữ để dịch)» on «⋯»: the drawer opens with the focus inside it; closing it (✕, Escape,
        // a click outside) gives the focus back to «⋯»
        openCode() {
            this.menu = false;
            this.code = true;
        },

        closeCode() {
            if (!this.code) {
                return;
            }
            this.code = false;
            this.$nextTick(() => {
                if (shownEl(this.$refs.more)) {
                    take(this.$refs.more);
                }
            });
        },

        menuItems() {
            return this.$refs.menu ? Array.from(this.$refs.menu.querySelectorAll('[role^=menuitem]')).filter(shownEl) : [];
        },

        menuKey(e) {
            const items = this.menuItems();
            const at = items.indexOf(document.activeElement);
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                items[(at + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length]?.focus();
            } else if (e.key === 'Home' || e.key === 'End') {
                e.preventDefault();
                items[e.key === 'Home' ? 0 : items.length - 1]?.focus();
            } else if (e.key === 'Escape' || e.key === 'Tab') {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                }
                this.menu = false;
                this.$refs.more?.focus();
            }
        },

        hit(type) {
            const q = fold(this.q);

            return q === '' || fold((cfg.lib || {})[type]).includes(q);
        },

        hits(types) {
            return types.filter((t) => this.hit(t)).length;
        },

        pick(i) {
            this.sub = null;
            this.sel = this.sel === i ? null : i;
            this.fresh = this.sel !== null;
            if (this.fresh && window.matchMedia('(max-width: 1023px)').matches) {
                this.closeDrawer();
            }
        },

        // choosing a row moves the rows below the one that was open, so the second press of a double-click (or
        // of a double tap: the same place within half a second) would land on a button nobody aimed at: only
        // that press is dropped. A press anywhere else, and the keyboard (detail 0), always counts
        again(e) {
            const p = this.at;
            if (this.fresh && e.detail > 0 && (e.detail > 1 || (e.timeStamp - p.timeStamp < 500 && Math.hypot(e.clientX - p.clientX, e.clientY - p.clientY) < 20))) {
                e.stopPropagation();
                p.target?.closest?.('button')?.focus({ preventScroll: true }); // its mousedown moved the focus there
            } else {
                this.fresh = false;
                this.at = e;
            }
        },

        // an item of «Kiểm tra trước khi đăng»: its block chosen (never let go, as a row pressed again is)
        // («images.2»: the item of its list it is about, opened and marked)
        pfGo(i, at = null) {
            this.sel = i;
            this.inspTab = 'content';
            const it = itemOf(at === null ? null : `${i}.${at}`);
            const panel = globalThis.document?.getElementById('pb-right');
            if (it && panel) {
                markItem(panel, i, it.list, it.n, () => this.sel === i);
            }
            if (window.matchMedia('(max-width: 1023px)').matches) {
                this.closeDrawer();
            }
        },

        // a part under a block in «Bố cục» (board 27 selectSub): its block chosen (never let go), the panel on
        // «Nội dung» with the part's field marked, a list with all its items shown; at 1023px and below the
        // panel is a drawer: it opens
        part(i, prop) {
            this.sel = i;
            this.sub = { i, prop };
            this.inspTab = 'content';
            this.item = null;
            const panel = globalThis.document?.getElementById('pb-right');
            const mark = () => panel && markPart(panel, i, prop, () => this.sel === i);
            if (window.matchMedia('(max-width: 1023px)').matches) {
                this.openDrawer('right', this.$refs.h1fo);
                // once the drawer has given the focus to its close button: a focus elsewhere takes the mark away
                this.$nextTick(() => frame().then(mark));
            } else {
                mark();
            }
        },

        // a part of a columns block under its row: its block chosen, the panel on «Nội dung» with that part's
        // fields; at 1023px and below the drawer opens
        colPart(i, n) {
            this.sel = i;
            this.sub = null;
            this.inspTab = 'content';
            this.colOpen = null;
            this.item = { i, list: 'items', n };
            if (window.matchMedia('(max-width: 1023px)').matches) {
                this.openDrawer('right', this.$refs.h1fo);
            }
        },

        // a block chosen on the page itself: chosen as in «Bố cục» (pressed again, let go, unless the press was on
        // words or a picture of it, $keep: their field is what was meant); from the keyboard the focus moves on to
        // its toolbar
        choose(i, kb, keep = false) {
            this.later = null;
            this.sub = null;
            this.sel = this.sel === i && !kb && !keep ? null : i;
            // chosen from the keyboard: the focus goes to its toolbar once it shows (at full size, once the
            // page said where the block is)
            this.barWant = kb && this.sel !== null;
            this.$nextTick(() => this.barFocusNow(false));
        },

        barFocusNow(never) {
            if (!this.barWant) {
                return;
            }
            const first = this.$refs.bar?.querySelector('button:not([disabled])');
            if (first && first.getClientRects().length > 0) {
                this.barWant = false;
                take(first);
            } else if (never) {
                this.barWant = false;
            }
        },

        // «Chèn khối vào đây» / «Thêm khối vào cuối trang» on the page: «Chọn khối để chèn» for that place
        insertAt(at) {
            // where the focus goes once a block went in is set when it went in (bs-ins-done / bs-ref-placed);
            // a dialog closed without one gives the focus back to the frame, still on this button
            window.dispatchEvent(new CustomEvent('bs-ins-pick', { detail: { at } }));
        },

        // the focus is still where a block going in or out left it: nowhere, on the page, or on the toolbar
        focusFree() {
            const a = document.activeElement;

            return this.nobodys(a) || !!this.$refs.bar?.contains(a);
        },

        // the member put the focus elsewhere than on `was`, which had it as a call went out: it stays there. (From one
        // page to the next one is no move)
        leftFor(was) {
            return wentOn(was) && !(this.nobodys(was) && this.nobodys(document.activeElement));
        },

        // the focus on nothing, or on the page: one page takes the place of the other in the middle of it
        nobodys(a) {
            return !a || a === globalThis.document?.body || a === this.$refs?.frame_a || a === this.$refs?.frame_b;
        },

        // the focus went into a panel: the page drawn next does not take it back
        focusIn(e) {
            if (e && e.target && typeof e.target.closest === 'function' && e.target.closest('#pb-left, #pb-right')) {
                this.refocus = null;
                this.startOff();
            }
        },

        // «Nhân bản»: the copy goes right after its block and is chosen; the button pressed (disabled
        // while the copy is made, which drops the focus) has the focus again
        async dup(i, fromBar = false) {
            if (this.busy || !Number.isInteger(i)) {
                return;
            }
            const was = document.activeElement;
            this.busy = true;
            let at = null;
            try {
                await this.flush();
                at = await this.$wire.duplicateBlock(i);
            } catch (err) {
                at = null;
                this.lost(err);
            } finally {
                this.busy = false;
            }
            if (Number.isInteger(at)) {
                this.track();
                this.count = this.liveCount();
                this.itemFollow((k) => (k >= at ? k + 1 : k));
                this.sel = at;
            }
            this.$nextTick(() => {
                if (this.leftFor(was)) {
                    return;
                }
                // a row's buttons show on the chosen row alone: the copy's own, where the press came from one
                const row = Number.isInteger(at) ? at : i;
                const to = fromBar ? this.$refs.bar?.querySelector('[data-pb-bar-dup]') : (was?.closest?.('.pb-row') ? this.$root.querySelector(`[data-pb-dup="${row}"]`) : null);
                if (shownEl(to) && !to.disabled) {
                    to.focus();
                } else if (fromBar) {
                    // the toolbar of the copy shows once the page says where it is: the focus goes to it then
                    this.barWant = true;
                    this.barFocusNow(false);
                } else {
                    // Ctrl+D, or the row's button gone: the copy's row, else the layer (its keys still work)
                    this.focusBack(null);
                }
            });
        },

        // «Ẩn / hiện với khách»: the block stays in its place and says so; one step of «Hoàn tác». The state
        // wanted is sent, so a press that arrives twice changes nothing more
        async hide(i, off, fromBar = false) {
            if (this.busy || !Number.isInteger(i)) {
                return;
            }
            const was = document.activeElement;
            this.busy = true;
            try {
                await this.flush();
                await this.$wire.hideBlock(i, off);
                this.track();
            } catch (err) {
                this.lost(err);
            } finally {
                this.busy = false;
            }
            this.$nextTick(() => {
                const to = fromBar ? this.$refs.bar?.querySelector('[data-pb-bar-hide]') : null;
                const a = document.activeElement;
                if (shownEl(to) && !to.disabled && (!a || a === document.body || a === was)) {
                    to.focus();
                } else {
                    this.focusBack(was);
                }
            });
        },

        // After a call: the focus a disabled button or a row taken away dropped (on the page's body, where
        // the builder's keys would not reach) goes back to the button pressed when it is there again, else
        // to the chosen block's row, else to the layer itself. Focus anywhere else is the member's: kept.
        focusBack(was) {
            const a = document.activeElement;
            // a button of a row no longer chosen is not drawn any more: as good as gone
            if (a && a !== document.body && a.isConnected !== false && !(a.closest?.('.pb-act') && !shownEl(a))) {
                return;
            }
            const ov = this.$refs.ov;
            const row = this.sel !== null ? this.$root.querySelector(`[data-pb-pick="${this.sel}"]`) : null;
            const to = [was, row].find((el) => el && el !== document.body && el.isConnected !== false && (!ov || ov.contains(el)) && !el.disabled && shownEl(el));
            (to ?? ov)?.focus();
        },

        // A call of the editor that did not come back (Livewire rejects it: no connection, an expired
        // session, no right any more, a server fault): said at the bottom, in plain words, until closed
        lost(err) {
            // the website stopped being open: the frame's box says so (admin-session.js), not «no right»
            if (websiteClosed(err)) {
                return;
            }
            this.toast = { text: this.say(lostKey(err)), tone: 'error', seq: ++this.toastSeq };
        },

        // the toolbar (board 27 tbKey): Escape, or Shift+Tab on its first button, back to the block's own
        // button on the page
        // Where the chosen block's toolbar goes (board 27): at full size, in the block's top right corner
        // (6px in, .pb3-itb), following it as the page scrolls, gone while it is out of view; drawn
        // smaller, at the top right over the frame at its real size (.pb3-sctb), as the stylesheet puts it.
        // the toolbar of a block that can be chosen, in the frame view; at full size only while its block is
        // in view, but never taken away from under the keyboard's focus
        barShown() {
            return this.sel !== null && !this.typing && this.view === 'frame' && typeof this.names[this.sel] === 'string'
                && (!this.barIn() || this.box !== null || this.barFocus);
        },

        // Whether the pointer went down (`e`) while the page on screen was just shown in the place of another one. The
        // time the browser took to say so is taken off, on the clock of the window it is from
        justShown(e) {
            return this.shownAt !== null && performance.now() - this.shownAt - (e.view?.performance.now() - e.timeStamp || 0) < SETTLE;
        },

        // a pointer's press on the toolbar, heard before its buttons: the toolbar follows its block, so just after the
        // page changed another button, or it at all, may have come under the pointer. «Lên» or «Xuống» pressed again and
        // again goes on: it is the button of the press before, and it moves the same block
        barHear(e) {
            if (e.type === 'pointerdown') {
                const move = e.target?.closest('[data-pb-bar-up], [data-pb-bar-down]') ?? null;
                this.barSoon = this.justShown(e) && (move === null || move !== this.barMove);
                this.barMove = move;
                if (this.barSoon) {
                    setTimeout(() => (this.barSoon = false), 1000); // this press is over by then
                }
            } else if (this.barSoon && e.detail > 0) {
                e.stopPropagation();
            }
        },

        barIn() {
            return this.scale >= 1;
        },

        // how far down the page the toolbar reaches when it lies over the top of a frame drawn smaller, in
        // real pixels (read even while it is not shown yet): a block shown on choosing starts below it
        barOver() {
            if (this.sel === null || this.barIn()) {
                return 0;
            }
            const bar = this.$refs.bar;
            const wrap = this.$refs.barw;
            const frame = this.shown ? this.$refs['frame_' + this.shown] : null;
            if (!bar?.style || !wrap || !frame) {
                return 0;
            }
            const was = bar.style.display;
            bar.style.display = '';
            const h = bar.offsetHeight;
            bar.style.display = was;

            return Math.max(0, Math.ceil(h - frame.getBoundingClientRect().top + wrap.getBoundingClientRect().top));
        },

        barAt() {
            void this.moved;
            const b = this.box;
            const frame = this.shown ? this.$refs['frame_' + this.shown] : null;
            const wrap = this.$refs.barw;
            if (!this.barIn() || !frame || !wrap) {
                return {};
            }
            if (!b) {
                // its block went out of view while the focus is on it: it stays where it was
                return this.lastAt;
            }
            const f = frame.getBoundingClientRect();
            const w = wrap.getBoundingClientRect();
            // its own size once drawn (a first guess before): it stays inside the frame, held at the
            // frame's bottom or left edge when the block is there
            const bar = this.$refs.bar;
            const bh = bar?.offsetHeight || 48;
            const bw = bar?.offsetWidth || 190;
            const right = Math.min(w.right - (f.left + b[0] + b[2]) + 6, w.right - f.left - bw - 6);
            // below «Chèn khối» of the block's top line where the two would meet (a phone's width)
            const p = this.pill;
            const under = p && w.right - right - bw < f.left + p[0] ? p[1] : 0;
            const at = this.foot ? b[1] + b[3] - this.foot - bh - 6 : Math.max(b[1] + 6, under);
            const top = Math.min(f.top - w.top + at, f.bottom - w.top - bh - 6);

            this.lastAt = {
                top: Math.round(Math.max(f.top - w.top, top)) + 'px',
                right: Math.max(0, Math.round(right)) + 'px',
            };

            return this.lastAt;
        },

        barKey(e) {
            const first = this.$refs.bar?.querySelector('button:not([disabled])');
            if (e.key === 'Escape' || (e.key === 'Tab' && e.shiftKey && document.activeElement === first)) {
                const f = this.shown ? this.$refs['frame_' + this.shown] : null;
                if (f && this.sel !== null) {
                    e.preventDefault();
                    e.stopPropagation();
                    f.focus();
                    this.tell('focus', { i: this.sel, ins: false });
                }
            }
        },

        // the layout as the editor holds it, as restoreLayout takes it back: the blocks, or the written
        // body as its one formatted-text block with its look (none when empty)
        snapNow() {
            const w = this.$wire;
            if (w.prose) {
                const html = typeof w.bodyHtml === 'string' ? w.bodyHtml : '';
                const look = w.proseLook && typeof w.proseLook === 'object' && !Array.isArray(w.proseLook) ? w.proseLook : {};
                const head = w.proseHead ? [w.proseHead] : [];

                return JSON.stringify(html === '' ? head : [...head, { type: PROSE, props: { ...look, html } }]);
            }

            return JSON.stringify(Array.isArray(w.blocks) ? w.blocks : []);
        },

        // an update of the editor landed: a new version of the layout is a step; a layout loaded whole
        // (another epoch: a pending change applied, the form kept after a lost session) starts again
        track() {
            const w = this.$wire;
            // (what is typed on the page is one step, once it ends)
            if (!w || this.typing || !Number.isInteger(w.layoutVersion)) {
                return;
            }
            const v = w.layoutVersion;
            if (!this.hist || this.hist.epoch !== w.layoutEpoch) {
                if (this.hist) {
                    this.itemReset(); // another layout altogether
                }
                this.hist = history({ json: this.snapNow(), frame: frameOf(w.pageFrame), v, sel: this.sel }, w.layoutEpoch);

                return;
            }
            if (this.restoring || v === this.hist.now.v) {
                return;
            }
            const json = this.snapNow();
            const frame = frameOf(w.pageFrame);
            if (json === this.hist.now.json && frame === (this.hist.now.frame ?? null)) {
                // the same layout again (words typed, saved by itself meanwhile, then taken back): no step
                this.hist.now = { ...this.hist.now, v };

                return;
            }
            record(this.hist, { json, frame, v, sel: this.sel });
        },

        // every update of the editor on its way has landed (or failed)
        // the field's change on its way first (the click that left the field waits for it, so the two
        // never go as one request). A press anywhere in the builder sends it as the pointer goes down:
        // the panel's own buttons (wire:click: Lên/Xuống, «Thêm mục»…) then find it on its way and
        // Livewire holds theirs until it lands, even on a tap where change and click come together
        async flush() {
            if (this.typing) {
                await this.typeStop();
            }
            if (this.dirty) {
                this.dirty = false;
                takeTyped(globalThis.document?.activeElement);
                // offline: the editor's own bar says so; the field stays unsent, so the next call sends
                // it first again
                this.unsentFor = null;
                const sent = this.$wire.$commit().catch((err) => {
                    this.dirty = true;
                    this.unsentFor = err ?? {}; // why, for whoever has to say so
                });
                this.flushing = sent;
                sent.then(() => {
                    if (this.flushing === sent) {
                        this.flushing = null;
                    }
                });
            }
            if (this.flushing) {
                await this.flushing;
            }
            await this.settle();
            this.track();
        },

        // A field of a panel changed. Firefox says so late when the member goes from the field to words on the page: what
        // the field holds was sent as those words opened, and with nothing left to send they stay open
        fieldLeft() {
            return this.typing && !this.dirty ? null : this.flush();
        },

        settle() {
            return this.pending === 0 ? Promise.resolve() : new Promise((go) => this.waits.push(go));
        },

        canUndo() {
            return !!this.hist && this.hist.past.length > 0;
        },

        canRedo() {
            return !!this.hist && this.hist.future.length > 0;
        },

        // «Hoàn tác» (dir −1) / «Làm lại» (+1): one call puts the step back, only from the version the
        // server last told (restoreLayout); refused, the history stays and the message says why
        async step(dir) {
            if (this.busy || !this.hist) {
                return false;
            }
            this.busy = true;
            this.startOff();
            const from = document.activeElement;
            let ok = false;
            try {
                // a field left by this very click is sent first, and is a step of its own
                await this.flush();
                const h = this.hist;
                const to = dir < 0 ? h.past[h.past.length - 1] : h.future[h.future.length - 1];
                if (!to) {
                    return false;
                }
                const base = h.now.v;
                let v = null;
                let failed = null;
                this.restoring = true;
                try {
                    v = await this.$wire.restoreLayout(to.json, base, to.frame ?? null);
                } catch (err) {
                    v = null;
                    failed = err ?? {};
                } finally {
                    this.restoring = false;
                }
                if (Number.isInteger(v) && this.hist === h) {
                    moved(h, dir, v);
                    ok = true;
                    this.stepStuck = false;
                    this.toast = null;
                    this.count = this.liveCount();
                    this.readNames();
                    this.itemReset();
                    this.sel = to.sel !== null && to.sel < this.count && typeof this.names[to.sel] === 'string' ? to.sel : null;
                    // a screen reader hears that it went (the page itself changes without a word); emptied
                    // first so the same words twice are read twice
                    this.said = '';
                    this.$nextTick(() => {
                        this.said = this.say(dir < 0 ? 'undone' : 'redone');
                    });
                } else if (failed !== null) {
                    // the call did not come back: not the step's fault, the history stays as it was
                    this.stepStuck = true;
                    this.track();
                    this.lost(failed);
                } else {
                    // the editor refused it: a newer version there (another change came first), or a layout
                    // it does not take
                    this.stepStuck = true;
                    this.track();
                    const stale = this.$wire.layoutVersion !== base;
                    this.toast = { text: this.say(stale ? (dir < 0 ? 'undo_stale' : 'redo_stale') : 'undo_refused'), tone: 'error', seq: ++this.toastSeq };
                }
            } finally {
                this.busy = false;
            }
            // the button pressed stays under the focus; one that has nothing more to do gives it to the other;
            // a row the step took away gives it to the chosen row or the layer
            this.$nextTick(() => {
                const mine = dir < 0 ? this.$refs.undo : this.$refs.redo;
                if (from === mine && !this.leftFor(from) && (dir < 0 ? !this.canUndo() : !this.canRedo())) {
                    (dir < 0 ? this.$refs.redo : this.$refs.undo)?.focus();
                }
                this.focusBack(from);
            });

            return ok;
        },

        toastOff(seq) {
            if (this.toast && this.toast.seq === seq) {
                this.toast = null;
            }
        },

        // «Hoàn tác» of «Đã xóa khối “…”»: only while that delete is still the last step, else it just closes
        async toastUndo() {
            const t = this.toast;
            const was = document.activeElement;
            this.toast = null;
            if (!t || !this.hist || this.hist.now.v !== t.at) {
                return;
            }
            if (await this.step(-1)) {
                this.$nextTick(() => {
                    // (the step itself may have given it to the layer: focusBack)
                    if (this.leftFor(was) && document.activeElement !== this.$refs.ov) {
                        return;
                    }
                    const row = this.sel !== null ? this.$root.querySelector(`[data-pb-pick="${this.sel}"]`) : null;
                    (shownEl(row) ? row : this.$refs.undo)?.focus();
                });
            }
        },

        // Ctrl/⌘ + Z back, + Shift + Z or + Y forward, + D a copy of the chosen block (board 27 :132)
        hotkey(k, shift) {
            if (k === 'd') {
                if (this.sel !== null && typeof this.names[this.sel] === 'string') {
                    this.dup(this.sel);
                }

                return;
            }
            this.step(k === 'y' || shift ? 1 : -1);
        },

        // the block a Delete key means: the focus on its own button in «Bố cục» (or a button of its row),
        // or on the chosen block's toolbar; nowhere else (an older person's stray key deletes nothing)
        blockAt(t) {
            if (!(t instanceof Element)) {
                return null;
            }
            // a part of the block, under its row: Delete there would take the whole block
            if (t.closest('.pb-kids')) {
                return null;
            }
            const pick = t.closest('[data-pb-pick]') || t.closest('.pb-row')?.querySelector('[data-pb-pick]');
            if (pick) {
                const i = Number(pick.dataset.pbPick);

                return Number.isInteger(i) ? i : null;
            }

            return this.$refs.bar && this.$refs.bar.contains(t) ? this.sel : null;
        },

        deselect() {
            const was = this.sel;
            this.later = null;
            this.sel = null;
            // in the drawer of a narrow screen the block's row is out of sight: the focus stays in the drawer
            this.$nextTick(() => (this.drawer === 'right' ? this.$refs.rightClose : this.$root.querySelector(`[data-pb-pick="${was}"]`))?.focus());
        },

        // «Mở khung lớn» on the writing area of a block's panel: «Soạn thảo» in place of the page, the
        // caret in that block's area (board 27 editProseFor). From the bar's «Soạn thảo» (no block, $i
        // null) the focus stays on that button
        async openProse(i, from = null) {
            if (this.busy || this.writing) {
                return;
            }
            const was = document.activeElement;
            await this.flush();
            const opener = this.drawer ? this._drawerFrom : null;
            this.writing = true;
            this.pvFrom = from;
            this.pvCtx = Number.isInteger(i);
            if (this.drawer) {
                this.closeDrawer();
            }
            this.$nextTick(async () => {
                await this.pvSync();
                // (a drawer that closed gave the focus to what opened it)
                if (Number.isInteger(i) && !wentOn(was, opener)) {
                    this.pv?.focus(i);
                }
            });
        },

        // the bar's «Soạn thảo | Trình dựng» (board 27 setTab): the focus stays on the button pressed
        async mode(writing, el = null) {
            if (writing) {
                await this.openProse(null, el);
            } else if (this.writing) {
                this.pvFrom = el;
                await this.closeProse();
            }
        },

        // the writing areas follow the cards the editor drew
        async pvSync() {
            if (!this.writing) {
                return;
            }
            if (!this.pv) {
                // the writing engine is the shared frame's, loaded by app.js (admin-rich-editor.js)
                this.pvWait ??= new Promise((done) => {
                    document.dispatchEvent(new CustomEvent('bs-prose-areas', { detail: { root: this.$refs.prose, done } }));
                });
                const pv = await this.pvWait;
                this.pvWait = null;
                if (!this.writing) {
                    pv.destroy();

                    return;
                }
                // every caller that waited got the same engine; keep the first. (this.pv comes back
                // wrapped by Alpine, so comparing it with pv would always differ.)
                if (!this.pv) {
                    this.pv = pv;
                }

                return;
            }
            this.pv.sync();
        },

        pvOff() {
            this.writing = false;
            this.pvCtx = false;
            if (this.pv) {
                // what was typed since the last blur goes into its field before the areas go
                this.pv.flush();
                this.pv.destroy();
                this.pv = null;
            }
        },

        // «Quay lại bố cục», or a layout block's card (board 27 pv.onEdit): back to the page, what was
        // written sent first; from a card with that block chosen and shown; $text («Về Trình dựng» on the card
        // of a block's text): the caret in that text's area in the panel
        async closeProse(sel = null, text = false) {
            if (!this.writing) {
                return;
            }
            const was = document.activeElement;
            this.pv?.flush();
            await this.flush();
            // opened from the bar, a layout block's card puts the focus on that block, not back on the bar
            const from = Number.isInteger(sel) && !this.pvCtx ? null : this.pvFrom;
            this.pvFrom = null;
            this.pvOff();
            if (Number.isInteger(sel) && sel >= 0 && sel < this.liveCount()) {
                this.sel = sel;
                this.showNext = true;
            }
            this.$nextTick(() => {
                this.fitFrame();
                this.load();
                if (this.leftFor(was)) {
                    return;
                }
                if (text) {
                    this.textFocus(sel);

                    return;
                }
                const pick = this.sel !== null ? this.$root.querySelector(`[data-pb-pick="${this.sel}"]`) : null;
                (shownEl(from) ? from : shownEl(pick) ? pick : this.$refs.h1fo)?.focus();
            });
        },

        // «Thêm đoạn văn bản»: a formatted-text block at the end of the page, chosen, the caret in it
        async addProse() {
            if (this.busy) {
                return;
            }
            const was = document.activeElement;
            this.busy = true;
            let at = null;
            try {
                this.pv?.flush();
                await this.flush();
                at = await this.$wire.addBlock(PROSE);
            } catch (err) {
                at = null;
                this.lost(err);
            } finally {
                this.busy = false;
            }
            if (!Number.isInteger(at)) {
                return;
            }
            this.track();
            this.count = this.liveCount();
            this.itemFollow((k) => (k >= at ? k + 1 : k));
            this.sel = at;
            this.toast = { text: this.say('pv_added'), tone: 'success', seq: ++this.toastSeq };
            this.$nextTick(async () => {
                await this.pvSync();
                if (!wentOn(was)) {
                    this.pv?.focus(at);
                }
            });
        },

        // a drag starts only from a row's handle and never while a change is on its way (the rows it
        // would move are about to be drawn again)
        held(e) {
            if (this.busy && e && e.target && typeof e.target.closest === 'function' && e.target.closest('[x-sort\\:handle]')) {
                e.preventDefault();
                e.stopPropagation();
            }
        },

        // a row of «Bố cục» dropped somewhere else: one call (the same busy guard as «Lên» / «Xuống»); the
        // chosen block stays chosen where it went. The drag already moved the row on screen: a drop the
        // editor did not take (refused, the call lost) draws the rows again in the order it keeps
        async sorted(from, to) {
            const a = Number(from);
            const b = Number(to);
            if (!Number.isInteger(a) || !Number.isInteger(b) || a === b) {
                return;
            }
            if (this.busy) {
                await this.redraw();

                return;
            }
            const was = document.activeElement;
            this.busy = true;
            let done = false;
            try {
                await this.flush();
                const v = this.$wire.layoutVersion;
                await this.$wire.sortBlocks(a, b);
                done = this.$wire.layoutVersion !== v;
            } catch (err) {
                this.lost(err);
            } finally {
                this.busy = false;
            }
            if (done) {
                this.track();
                // a row picked while the call was out was picked among the rows as drawn before it landed
                // (Livewire redraws them before the call returns): it follows its block, as the chosen one does
                this.itemFollow((k) => followSort(k, a, b));
                this.sel = followSort(this.sel, a, b);
                this.toast = { text: this.say('moved'), tone: 'success', seq: ++this.toastSeq };
            } else {
                await this.redraw();
            }
            this.$nextTick(() => this.focusBack(was));
        },

        // the rows drawn again from the editor, as it holds them (a lost connection leaves them as they are)
        async redraw() {
            try {
                await this.$wire.$refresh();
            } catch {
                // the editor's own bar says the connection is lost
            }
        },

        // «Sao chép khối»: the block is kept on the server (this member, this website, 24 hours); the
        // editor says so, or why not. The button pressed has the focus again
        async copy(i) {
            if (this.busy || !Number.isInteger(i)) {
                return;
            }
            const was = document.activeElement;
            this.busy = true;
            try {
                await this.flush();
                await this.$wire.copyBlock(i);
                this._clip?.postMessage(1);
            } catch (err) {
                this.lost(err);
            } finally {
                this.busy = false;
            }
            this.$nextTick(() => this.focusBack(was));
        },

        // «Dán khối đã sao chép» shows, or changes its name, here too; a lost call leaves it as it was (the
        // paste itself reads what is copied on the server)
        async clipMoved() {
            if (!this.$wire.builderOpen) {
                return;
            }
            try {
                await this.$wire.refreshClip();
            } catch {
                // the editor's own bar says the connection is lost
            }
        },

        // «Dán khối đã sao chép»: like a block of «Thêm Khối», the copy goes at the end and is chosen
        async paste() {
            if (this.busy) {
                return;
            }
            const was = document.activeElement;
            this.busy = true;
            let at = null;
            try {
                await this.flush();
                at = await this.$wire.pasteBlock();
            } catch (err) {
                at = null;
                this.lost(err);
            } finally {
                this.busy = false;
            }
            if (Number.isInteger(at)) {
                this.track();
                this.count = this.liveCount();
                this.itemFollow((k) => (k >= at ? k + 1 : k));
                this.sel = at;
                this.showNext = true;
            }
            this.$nextTick(() => this.focusBack(was));
        },

        // «Thêm Khối»: the block goes at the end and is chosen, shown on the next page; a refused one (the
        // page holds the most blocks: the editor says why) or a lost call chooses nothing
        async add(type) {
            if (this.busy) {
                return;
            }
            const was = document.activeElement;
            this.busy = true;
            let at = null;
            try {
                await this.flush();
                at = await this.$wire.addBlock(type);
            } catch (err) {
                at = null;
                this.lost(err);
            } finally {
                this.busy = false;
            }
            if (Number.isInteger(at)) {
                this.track();
                this.count = this.liveCount();
                this.itemFollow((k) => (k >= at ? k + 1 : k));
                this.sel = at;
                this.showNext = true;
            }
            // the button pressed was off while the block went in, which dropped the focus: back on it
            this.$nextTick(() => this.focusBack(was));
        },

        // «Lên» and «Xuống» are off while something else is on its way; those of the block being moved stay on, so
        // pressing one again and again moves it as many places
        moveOff(i) {
            return this.busy && this.moving?.at !== i;
        },

        async move(i, step, fromBar = false) {
            if (!Number.isInteger(i)) {
                return;
            }
            // (a press past either end of the page has nowhere to go)
            const there = (k) => Math.max(0, Math.min(this.liveCount() - 1, k));
            if (this.busy) {
                if (this.moving?.at === i) {
                    this.moving.to = there(this.moving.to + step);
                }

                return;
            }
            let was = document.activeElement;
            this.busy = true;
            this.moving = { at: i, to: there(i + step) };
            let done = false;
            let at = i;
            try {
                while (!done || at !== this.moving.to) {
                    await this.flush();
                    step = Math.sign(this.moving.to - at) || step;
                    const from = at;
                    const to = there(from + step);
                    if (done && to === from) {
                        break; // the page got shorter meanwhile: the place asked for is gone
                    }
                    await this.$wire[step < 0 ? 'moveUp' : 'moveDown'](from);
                    done = true;
                    this.track();
                    this.itemFollow((k) => followSort(k, from, to));
                    this.sel = followSort(this.sel, from, to);
                    at = to;
                    this.moving.at = at;
                    if (!fromBar && at !== this.moving.to) {
                        // the row's buttons went along: the focus too, so the next Enter counts as well
                        this.$nextTick(() => {
                            if (!this.leftFor(was)) {
                                this.rowFocus(at, step);
                                was = document.activeElement;
                            }
                        });
                    }
                }
            } catch (err) {
                this.lost(err);
            } finally {
                this.moving = null;
                this.busy = false;
            }
            this.$nextTick(() => {
                if (!done) {
                    this.focusBack(was);

                    return;
                }
                if (this.leftFor(was)) {
                    return;
                }
                if (fromBar) {
                    // the same button while it still moves the block, else the other one
                    const bar = this.$refs.bar;
                    const same = bar?.querySelector(step < 0 ? '[data-pb-bar-up]' : '[data-pb-bar-down]');
                    (same && !same.disabled ? same : bar?.querySelector(step < 0 ? '[data-pb-bar-down]' : '[data-pb-bar-up]'))?.focus();

                    return;
                }
                this.rowFocus(at, step);
            });
        },

        // the focus on «Lên» / «Xuống» of the block at `at` in the list, or on its name when that button is off or not shown
        rowFocus(at, step) {
            const to = this.$root.querySelector(`[data-pb-move="${at}:${step}"]`);
            (shownEl(to) && !to.disabled ? to : this.$root.querySelector(`[data-pb-pick="${at}"]`))?.focus();
        },

        // «Xóa» (board 27, L13): no question in the builder; «Đã xóa khối “…”» with «Hoàn tác» instead.
        // Once at a time: a second press while one is on its way would remove the block that took its place.
        // $ref: the ulid of the shared block it means, so a repeat after the first one went through takes nothing
        async remove(i, fromBar = false, ref = null) {
            if (this.busy || !Number.isInteger(i)) {
                return;
            }
            const name = this.names[i];
            const was = document.activeElement;
            this.busy = true;
            let done = false;
            let before = null;
            try {
                await this.flush();
                before = this.hist?.now.v ?? null;
                await this.$wire.removeBlock(i, ref, true);
                done = true;
            } catch (err) {
                done = false;
                this.lost(err);
            } finally {
                this.busy = false;
            }
            if (!done) {
                this.$nextTick(() => this.focusBack(was));

                return;
            }
            this.track();
            // only a delete that happened says so: a block already gone, or a call Livewire dropped,
            // changes nothing, and its «Hoàn tác» would take back the step before it
            if (this.hist && this.hist.now.v !== before) {
                this.toast = { text: this.say('removed', { name: typeof name === 'string' ? name : '' }), tone: 'success', undo: true, seq: ++this.toastSeq, at: this.hist.now.v };
            }
            this.itemFollow((k) => (k === i ? null : k > i ? k - 1 : k));
            if (this.sel === i) {
                this.sel = null;
            } else if (this.sel !== null && this.sel > i) {
                this.sel--;
            }
            const left = this.leftFor(was);
            if (fromBar && !left && !this.writing) {
                // on the page: the block that took its place has the focus on the next drawn page
                this.leaveFor(Math.min(i, this.blocksNow().length - 1));
            }
            this.$nextTick(() => {
                if (left || this.leftFor(was)) {
                    return;
                }
                const n = this.liveCount();
                // from a card of «Soạn thảo»: the focus stays in it, on «Quay lại bố cục» (or on the bar's
                // «Soạn thảo» when it was opened from there)
                if (this.writing) {
                    const back = this.$refs.prose?.querySelector('[data-pv-back]');
                    (shownEl(back) ? back : this.$refs.pvTab)?.focus();

                    return;
                }
                if (fromBar) {
                    // on the page that is drawn next (leaveFor), or «Thêm khối vào cuối trang»
                    const f = this.shown ? this.$refs['frame_' + this.shown] : null;
                    take(n > 0 && f ? f : this.$refs.tabLib);

                    return;
                }
                const to = n > 0 ? this.$root.querySelector(`[data-pb-pick="${Math.min(i, n - 1)}"]`) : this.$refs.tabLib;
                to?.focus();
            });
        },

        // The save state beside the title (the editor's own pill: saved, waiting, saving, offline, error),
        // read where the editor draws it so both always say the same.
        watchSave() {
            const bar = document.querySelector('[data-entry-editor] .ped-bar');
            if (!bar) {
                return;
            }
            const read = () => {
                const pills = Array.from(bar.querySelectorAll('.bs-save-state[data-s]'));
                const pill = pills.reverse().find((p) => p.style.display !== 'none' && p.getAttribute('data-s')) || null;
                if (pill) {
                    this.st = pill.getAttribute('data-s');
                    this.stText = (pill.querySelector('.bs-save-state-l')?.textContent || '').trim();
                    this.stShort = pill.querySelector('.bs-save-state-s')?.textContent;
                }
            };
            read();
            this._mo = new MutationObserver(read);
            this._mo.observe(bar, { subtree: true, childList: true, attributes: true, characterData: true, attributeFilter: ['data-s', 'style'] });
        },

        statusPress() {
            if (this.st === 'offline') {
                document.querySelector('[data-entry-editor] .ped-retry')?.click();
            } else if (this.st === 'error') {
                this.toBad(this.$root);
            }
        },

        // Escape: closes the menu, then the drawer, then lets the chosen block go (from the page itself the
        // focus stays where it is)
        escape(fromPage = false) {
            this.lookOff();
            this.barWant = false;
            if (this.pop) {
                this.popOff();
            } else if (this.code) {
                this.closeCode();
            } else if (this.menu) {
                this.menu = false;
                take(this.$refs.more);
            } else if (this.drawer) {
                this.closeDrawer();
            } else if (this.writing) {
                // «Soạn thảo» steps back to the page, as «Quay lại bố cục» does
                this.closeProse();
            } else if (this.sel !== null) {
                if (fromPage) {
                    this.sel = null;
                } else {
                    this.deselect();
                }
            }
        },

        stops() {
            // while «Mã trang» is open, Tab goes round its drawer only
            const box = this.code && this.$refs.code ? this.$refs.code : this.$refs.ov;

            return Array.from(box.querySelectorAll(focusables)).filter((el) => shownEl(el) && !el.hasAttribute('data-pb-edge'));
        },

        edge() {
            this.stops()[0]?.focus();
        },

        // Escape walks back one step; Tab stays inside the builder (a dialog over the page) unless
        // another dialog is on top of it (a picker opened from a field takes the keys itself). Heard on the
        // whole document while the builder is open (shell: keydown.document), so a key pressed with the
        // focus dropped on the page's body (a button off while its call was out, a row taken away, a click
        // on an empty part) still acts; a key in any other part of the page is not the builder's.
        key(e) {
            // while a letter is being composed every key is the keyboard's: Escape takes the letter back, Tab
            // walks its choices (Safari says so by the key's code only)
            if (e.isComposing || e.keyCode === 229) {
                return;
            }
            const ov = this.$refs.ov;
            const t = e.target;
            const loose = !(t instanceof Element) || t === document.body || t === document.documentElement;
            if (!this.open || (!loose && ov && !ov.contains(t))) {
                return;
            }
            // focus dropped on the body while another dialog is open over the builder (the shared-block
            // picker): the key is that dialog's, not the layout's behind it
            if (loose && Array.from(document.querySelectorAll('[aria-modal="true"]')).some((m) => m !== ov && !ov?.contains(m) && shownEl(m))) {
                return;
            }
            const mod = (e.ctrlKey || e.metaKey) && !e.altKey;
            const k = typeof e.key === 'string' && e.key.length === 1 ? e.key.toLowerCase() : e.key;
            const box = t instanceof Element ? t.closest('dialog, [role="dialog"], [role="alertdialog"]') : null;
            const inDialog = !!box && box !== ov;
            if (mod && ['z', 'y', 'd'].includes(k)) {
                if (!e.defaultPrevented && !typing(t) && !inDialog) {
                    e.preventDefault();
                    // a key held down repeats: one copy, not one for every repeat (undo and redo may repeat,
                    // each is one step the other way takes back, until a step is refused or its call lost:
                    // the repeats do not send it again)
                    if (!(e.repeat && (k === 'd' || this.stepStuck))) {
                        this.hotkey(k, e.shiftKey);
                    }
                }

                return;
            }
            if ((k === 'Delete' || k === 'Backspace') && !mod && !e.altKey && !e.shiftKey && !inDialog && !e.defaultPrevented) {
                const i = this.blockAt(t);
                if (i !== null && typeof this.names[i] === 'string') {
                    e.preventDefault();
                    // held down, the key repeats onto the block that took the place: only the first press
                    // deletes
                    if (!e.repeat) {
                        this.remove(i, !!this.$refs.bar?.contains(t));
                    }
                }

                return;
            }
            if (e.key === 'Escape' && !e.defaultPrevented) {
                if (this.pop || this.code || this.menu || this.drawer || this.writing || this.sel !== null) {
                    e.preventDefault();
                }
                this.escape();

                return;
            }
            if (e.key !== 'Tab') {
                return;
            }
            const all = this.stops();
            if (all.length === 0) {
                return;
            }
            const first = all[0];
            const last = all[all.length - 1];
            const at = document.activeElement;
            if (!at || at === document.body || at === ov) {
                // the focus on the layer itself or dropped: Tab goes to the first stop, Shift+Tab to the last
                e.preventDefault();
                (e.shiftKey ? last : first).focus();
            } else if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        },
    };
}

/**
 * «Mẫu trang dựng sẵn» (builder/templates): which templates match a search and in what order, as
 * PageTemplateLibrary::search ranks them. `rows` maps each key, in the library's order, to
 * [folded name, folded name + description + group, group index]. Every word must be in the second;
 * the best first: the whole search in the name (100), every word starting a word of the name (50),
 * 10 for each word in the name; ties keep the library's order. Groups go by their best template.
 */
export function rankTemplates(rows, query) {
    const q = fold(query);
    const words = q === '' ? [] : q.split(/\s+/);
    const hits = {};
    const best = {};
    Object.keys(rows).forEach((k, at) => {
        const [name, hay, g] = rows[k];
        if (!words.every((w) => hay.includes(w))) {
            return;
        }
        let s = 0;
        if (words.length > 0) {
            const toks = name.split(/[^a-z0-9]+/);
            s = (name.includes(q) ? 100 : 0) + (words.every((w) => toks.some((t) => t.startsWith(w))) ? 50 : 0) + 10 * words.filter((w) => name.includes(w)).length;
        }
        hits[k] = { s, at };
        if (!(g in best) || s > best[g].s) {
            best[g] = { s, at };
        }
    });
    const rank = (m) => {
        const o = {};
        Object.keys(m).sort((a, b) => m[b].s - m[a].s || m[a].at - m[b].at).forEach((k, i) => {
            o[k] = i;
        });
        return o;
    };

    return { order: rank(hits), gorder: rank(best), n: Object.keys(hits).length };
}

/**
 * What the two dialogs of ready-made pages and blocks list (board 27), by the chip pressed or the search:
 * `rows` maps each key, in the library's order, to [folded name, folded name + description + group,
 * group index ('blank' for an empty block), place among the most picked (0: not one)]. Returns the
 * sections in the order drawn, each under its heading (`head`: a group index, 'hot', 'results' or
 * 'blank'), and how many cards they hold. A search looks through everything whatever chip is pressed: the
 * templates ranked and by group (rankTemplates), the blocks (`flat`) in one list, the empty ones after.
 */
export function dialogSections(rows, chip, query, flat = false) {
    const keys = Object.keys(rows);
    const q = fold(query);
    const out = (sections) => {
        const kept = sections.filter((one) => one.keys.length > 0);

        return { sections: kept, n: kept.reduce((n, one) => n + one.keys.length, 0) };
    };
    const blank = (k) => rows[k][2] === 'blank';
    const groups = [...new Set(keys.filter((k) => !blank(k)).map((k) => rows[k][2]))];
    const inGroup = (g, from = keys) => ({ head: String(g), keys: from.filter((k) => rows[k][2] === g) });

    if (q !== '') {
        const words = q.split(/\s+/);
        if (flat) {
            const hits = keys.filter((k) => words.every((w) => rows[k][1].includes(w)));

            return out([{ head: 'results', keys: hits.filter((k) => !blank(k)) }, inGroup('blank', hits)]);
        }
        const { order, gorder } = rankTemplates(rows, q);
        const ranked = Object.keys(order).sort((a, b) => order[a] - order[b]);

        return out(Object.keys(gorder).sort((a, b) => gorder[a] - gorder[b]).map((g) => inGroup(Number(g), ranked)));
    }
    if (chip === 'hot') {
        const hot = keys.filter((k) => rows[k][3] > 0).sort((a, b) => rows[a][3] - rows[b][3]);
        if (hot.length > 0) {
            return out([{ head: 'hot', keys: hot }]);
        }
        chip = 'all';
    }
    if (chip === 'all') {
        return out([...groups.map((g) => inGroup(g)), inGroup('blank')]);
    }

    return out([inGroup(chip === 'blank' ? 'blank' : Number(chip))]);
}

/**
 * Puts the headings (`data-head`) and cards (`data-key`) of a dialog's list in the order of `sections` and
 * hides the rest: moved, not restyled, so the keyboard goes through them as they are seen.
 */
export function placeCards(grid, sections) {
    const parts = [...grid.children];
    const byId = new Map(parts.map((el) => [el.dataset.head !== undefined ? 'h:' + el.dataset.head : 'k:' + el.dataset.key, el]));
    const shown = new Set();
    sections.forEach(({ head, keys }) => ['h:' + head, ...keys.map((k) => 'k:' + k)].forEach((id) => {
        const el = byId.get(id);
        if (el) {
            grid.appendChild(el);
            el.hidden = false;
            shown.add(el);
        }
    }));
    parts.forEach((el) => {
        if (!shown.has(el)) {
            el.hidden = true;
        }
    });
}

// The small pictures: their drawing is fetched when a dialog first opens, and drawn then, never with the page.
const pictures = (cfg, height) => ({
    draw: null,

    async paint() {
        try {
            this.draw ??= (await import('./builder-thumbs.js')).thumbStyle;
        } catch {
            // a lost download: the cards keep their words, the next opening tries again
        }
    },

    pic(key) {
        return this.draw && cfg.thumbs?.[key] ? this.draw(cfg.thumbs[key], height, cfg.colours) : '';
    },

    place(grid, sections) {
        placeCards(grid, sections);
    },
});

/**
 * A sentence with its :name, :page, :n and :m filled in one pass (a name holding ":n" stays as written).
 */
export function fill(text, vars) {
    return String(text).replace(/:(name|page|n|m)\b/g, (all, k) => (k in vars ? String(vars[k]) : all));
}

/**
 * The question before a template goes onto a page that has blocks (board 27): its title, its
 * sentence and the replace button's words, from the editor's numbers (applyPageTemplate's `ask`), with
 * the layout's version it was asked on (`v`, sent back with the answer) and the blocks it counted (`n`).
 * A template's count that is not known says «các khối» as the board does (ask_text_some), never «0 khối».
 */
export function askFor(key, ask, say) {
    const known = Number.isInteger(ask.m) && ask.m > 0;
    const vars = { n: ask.n, m: known ? ask.m : '', name: ask.name, page: ask.page };

    // a page that could not be brought back (`why`): nothing promises «Hoàn tác», and the page is not
    // replaced; `both`: the template cannot go at its end either
    const why = ask.why || '';
    const text = why ? (known ? say.ask_text_big : say.ask_text_big_some) : (known ? say.ask_text : say.ask_text_some);

    return {
        key,
        v: Number.isInteger(ask.v) ? ask.v : null,
        n: ask.n,
        ...(why ? { why, both: ask.both === true } : {}),
        ...(ask.frame ? { frame: ask.frame } : {}),
        title: fill(say.ask_title, vars),
        text: fill(text, vars),
        ok: fill(say.ask_replace, vars),
        danger: true,
    };
}

/** Which words say why a call of the editor did not come back: no answer, 403 / 404 / 419, or a fault there. */
export function lostKey(err) {
    const code = err?.status;

    return !Number.isInteger(code) || code === 0 ? 'call_lost' : ([403, 404, 419].includes(code) ? 'err_' + code : 'call_error');
}

/**
 * The template dialog: open on bs-tpl-pick, a card applies its template through the editor
 * (applyPageTemplate) and the dialog closes; a refusal stays open with its reason. On a page that has
 * blocks the editor asks first: the question takes the dialog's place, once the dialog has given the
 * focus back to the button that opened it (the question's own trap takes it from there and gives it
 * back there). «Thêm vào cuối trang» / «Thay toàn bộ N khối» apply it so, naming the layout's version
 * the question was asked on: when the page changed since, the editor applies nothing and asks again,
 * and the question shows the blocks counted anew and says the page changed. Either way no block is
 * chosen after it (bs-ins-done with no place). «Huỷ» and Escape change
 * nothing; while an answer is on its way every button of the question shows it is busy (they wait for
 * it); a refusal stays in the question with its reason.
 */
export function tplPick(cfg) {
    return {
        ...pictures(cfg, 190),
        tp: false,
        q: '',
        chip: 'hot',
        busy: null,
        error: '',
        ask: null,
        v: { sections: [], n: 0 },

        init() {
            this.$watch('q', () => {
                this.calc();
                this.error = '';
            });
            this.$watch('chip', () => this.calc());
            this.calc();
        },

        open() {
            this.q = '';
            this.chip = 'hot';
            this.error = '';
            this.ask = null;
            this.calc();
            this.tp = true;
            this.paint();
        },

        calc() {
            this.v = dialogSections(cfg.rows, this.chip, this.q);
        },

        live() {
            if (this.busy !== null) {
                return cfg.say.going;
            }
            if (this.error !== '') {
                return this.error;
            }

            return this.v.n === 0 ? cfg.say.none.replace(':q', this.q.trim()) : cfg.say.hits.replace(':n', this.v.n);
        },

        none() {
            return cfg.say.none.replace(':q', this.q.trim());
        },

        async apply(k, mode = null, v = null) {
            if (this.busy !== null) {
                return;
            }
            this.busy = k;
            this.error = '';
            let r = null;
            let lost = 'call_error';
            try {
                r = await this.$wire.applyPageTemplate(k, mode, v);
            } catch (err) {
                // the website stopped being open: the frame's box says so, not the dialog
                lost = websiteClosed(err) ? null : lostKey(err);
            } finally {
                this.busy = null;
            }
            if (r && r.ask && typeof r.ask === 'object') {
                if (mode === null) {
                    this.tp = false;
                    await this.$nextTick();
                } else {
                    // an answer on a page that changed since the question: asked again, with the blocks it has now
                    this.error = fill(cfg.say.ask_stale, { n: r.ask.n });
                }
                this.ask = { ...askFor(k, r.ask, cfg.say), stale: this.error };

                return;
            }
            if (r && typeof r.at === 'number') {
                this.tp = false;
                this.ask = null;
                if (mode !== null) {
                    window.dispatchEvent(new CustomEvent('bs-ins-done', { detail: { at: null }, cancelable: true }));
                }

                return;
            }
            this.error = r && typeof r.error === 'string' ? r.error : (cfg.say[lost] ?? '');
        },

        // «Thêm vào cuối trang» ('append') / «Thay toàn bộ N khối» ('replace') in the question
        choose(mode) {
            if (this.ask === null || this.busy !== null || (mode === 'replace' ? this.ask.why : this.ask.both)) {
                return undefined;
            }

            return this.apply(this.ask.key, mode, this.ask.v);
        },

        // «Huỷ», Escape or the backdrop: nothing was sent, nothing changes (not while a choice is on its way)
        cancelAsk() {
            if (this.busy !== null) {
                return;
            }
            this.ask = null;
            this.error = '';
        },
    };
}

/**
 * «Mã trang» (builder/code, board 27): the drawer the builder's `code` opens. On each opening it reads
 * this version's text afresh (the editor's pageCode, after the fields still being sent); «Sao chép»
 * puts it on the clipboard. What is pasted is checked by the editor as it is typed (checkPageCode,
 * 400 ms after the last change; only the newest answer counts) and «Áp dụng» puts it into the unsaved
 * form (applyPageCode), then closes the drawer. Lives inside the builder (its `code`, `toast`,
 * `flush`, `closeCode`).
 */
export const CODE_WAIT = 400;

export function pageCode(cfg) {
    return {
        say: cfg.say,
        tab: 'text',
        state: 'idle',
        text: '',
        segs: 0,
        data: null,
        paste: '',
        report: null,
        checking: false,
        applying: false,
        seq: 0,
        timer: null,

        init() {
            this.$watch('code', (on) => {
                if (on) {
                    this.start();
                } else {
                    clearTimeout(this.timer);
                }
            });
        },

        async start() {
            this.tab = 'text';
            this.$nextTick(() => this.$refs.x?.focus());
            await this.load();
        },

        async load() {
            this.state = 'loading';
            try {
                await this.flush();
                const r = await this.$wire.pageCode();
                if (!r || typeof r.text !== 'string') {
                    throw new Error('shape');
                }
                this.text = r.text;
                this.segs = Number.isInteger(r.segments) ? r.segments : 0;
                this.data = typeof r.data === 'string' ? r.data : null;
                this.state = 'ready';
            } catch {
                this.state = 'error';
            }
        },

        countText() {
            return this.say.count.replace(':n', String(this.segs));
        },

        async copy() {
            try {
                await navigator.clipboard.writeText(this.text);
                this.toast = { text: this.say.copied, tone: 'success', seq: ++this.toastSeq };
            } catch {
                this.toast = { text: this.say.copy_fail, tone: 'error', seq: ++this.toastSeq };
                this.$refs.out?.focus();
                this.$refs.out?.select();
            }
        },

        typedPaste() {
            clearTimeout(this.timer);
            const mine = ++this.seq;
            if (this.paste.trim() === '') {
                this.report = null;
                this.checking = false;

                return;
            }
            this.checking = true;
            this.timer = setTimeout(() => this.check(mine), CODE_WAIT);
        },

        async check(mine) {
            let r = null;
            try {
                r = await this.$wire.checkPageCode(this.paste);
            } catch (err) {
                r = websiteClosed(err) ? null : { ok: false, tone: 'error', lines: [this.say.call_err] };
            }
            if (mine !== this.seq) {
                return;
            }
            this.checking = false;
            this.report = r && Array.isArray(r.lines) ? r : null;
        },

        canApply() {
            return !this.checking && !this.applying && !!this.report && this.report.ok === true;
        },

        clearPaste() {
            clearTimeout(this.timer);
            this.seq++;
            this.paste = '';
            this.report = null;
            this.checking = false;
            this.$nextTick(() => this.$refs.paste?.focus());
        },

        async apply() {
            if (!this.canApply()) {
                return;
            }
            this.applying = true;
            let r = null;
            try {
                await this.flush();
                r = await this.$wire.applyPageCode(this.paste);
            } catch (err) {
                this.lost(err);
            } finally {
                this.applying = false;
            }
            if (r && r.ok === true) {
                this.seq++;
                this.paste = '';
                this.report = null;
                this.closeCode();
            } else if (r && Array.isArray(r.lines)) {
                this.report = r;
            }
        },
    };
}

/**
 * «Chọn khối để chèn» (builder/insert): opened for a place on the page (bs-ins-pick); a block, empty or
 * ready-made, goes in there through the editor and the dialog closes, telling the builder where it went
 * (bs-ins-done); «Khối dùng chung» hands the same place to the shared block picker (bs-ref-pick). When
 * nothing went in the dialog stays open and says why.
 */
export function insPick(cfg) {
    return {
        ...pictures(cfg, 90),
        ip: false,
        q: '',
        chip: 'hot',
        v: { sections: [], n: 0 },
        at: null,
        busy: null,
        error: '',
        why: '', // what a call that did not come back says
        say: cfg.say,

        init() {
            this.$watch('q', () => {
                this.calc();
                this.error = '';
            });
            this.$watch('chip', () => this.calc());
            this.calc();
        },

        open(detail) {
            const at = detail && detail.at;
            this.at = Number.isInteger(at) && at >= 0 ? at : null;
            this.error = '';
            this.q = '';
            this.chip = 'hot';
            this.calc();
            this.ip = true;
            this.paint();
        },

        calc() {
            this.v = dialogSections(cfg.rows ?? {}, this.chip, this.q, true);
        },

        live() {
            if (this.busy !== null) {
                return this.say.going;
            }
            if (this.q.trim() === '') {
                return '';
            }

            return this.v.n === 0 ? this.none() : this.say.hits.replace(':n', this.v.n);
        },

        none() {
            return (this.say.none ?? '').replace(':q', this.q.trim());
        },

        shared() {
            const at = this.at;
            this.ip = false;
            // after the dialog has given the focus back, so the picker returns it to the same place
            this.$nextTick(() => window.dispatchEvent(new CustomEvent('bs-ref-pick', { detail: { at } })));
        },

        async run(key, call) {
            if (this.busy !== null) {
                return;
            }
            this.busy = key;
            this.error = '';
            this.why = this.say.failed;
            let r = null;
            try {
                r = await call();
            } catch (err) {
                r = undefined;
                if (websiteClosed(err)) {
                    this.why = ''; // the frame's box says it, not the dialog
                }
            } finally {
                this.busy = null;
            }

            return r;
        },

        done(at) {
            this.ip = false;
            window.dispatchEvent(new CustomEvent('bs-ins-done', { detail: { at }, cancelable: true }));
        },

        // an empty block: the editor refuses one only when the page holds the most blocks
        async empty(type) {
            const r = await this.run(type, () => this.$wire.addBlock(type, this.at));
            if (Number.isInteger(r)) {
                this.done(r);
            } else if (r !== undefined) {
                this.error = this.say.full;
            } else {
                this.error = this.why;
            }
        },

        async preset(key) {
            const r = await this.run(key, () => this.$wire.insertBlockPreset(key, this.at));
            if (r && Number.isInteger(r.at)) {
                this.done(r.at);
            } else {
                this.error = r && typeof r.error === 'string' ? r.error : this.why;
            }
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsBuilder', builder);
    window.Alpine.data('bsTplPick', tplPick);
    window.Alpine.data('bsInsPick', insPick);
    window.Alpine.data('bsPageCode', pageCode);
    window.Alpine.data('bsFieldGroups', fieldGroups);
}
