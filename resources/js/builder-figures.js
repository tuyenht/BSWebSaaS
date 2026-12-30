// What is typed on the page in place of a figure, a price or a contact line (admin-builder-type.js), read
// into the values the block stores. The server lists these fields with their kind (PageFigures) and checks
// what is saved as it does for the panel's inputs; a phone number and an address are stored as
// typed (sections/contact prints them so and builds the link itself). Whole numbers only: nothing here is ever a fraction.

import { reachable } from './admin-builder-panel.js';
import { clean } from './builder-words.js';

const MOST = 999_999_999_999; // SectionProps::STAT_ITEM and a plan's price
const UNIT = 8; // the letters of a unit the page prints

/** What is said when words typed there are not kept, and what an emptied one says, by kind: keys of `say`. */
export const SAYS = {
    num: { bad: 'fig_num', ph: 'ph_num', max: 40 },
    price: { bad: 'fig_price', ph: 'ph_price', max: 40 },
    phone: { bad: 'bad_phone', ph: 'ie_any', max: 200 },
    email: { bad: 'bad_email', ph: 'ie_any', max: 254 },
};

const plain = (s) => clean(String(s ?? '').replace(/\s+/g, ' '));

// a whole number at the start of `s`, its thousands apart by one kind of sign or by none: [number, the rest]
function lead(s) {
    const m = /^(\d{1,3}(?:([., ])\d{3})(?:\2\d{3})*|\d+)(?!\d)(.*)$/.exec(s);
    // a digit after the number, across a sign: a fraction, or thousands not written as such
    if (!m || /^[\s.,]*\d/.test(m[3])) {
        return null;
    }
    const n = Number(m[1].replace(/\D/g, ''));

    return n <= MOST ? [n, m[3].trim()] : null;
}

/** «2.000+» → { value: 2000, suffix: '+' }; null when it does not begin with a whole number. */
export function numberOf(text) {
    const m = lead(plain(text));

    return m && { value: m[0], suffix: Array.from(m[1]).slice(0, UNIT).join('').trim() };
}

/** «3.500.000 đ» → 3500000, nothing → 0 (the page then says «Liên hệ»); null for anything else. */
export function priceOf(text) {
    const s = plain(text).replace(/\s*(₫|đ|đồng|vnđ|vnd)\.?$/iu, '');
    const m = lead(s);

    return s === '' ? 0 : m && m[1] === '' ? m[0] : null;
}

const bare = (kind, v) => {
    const s = String(v ?? '').trim();

    return kind === 'phone' ? s.replace(/^tel:/i, '').trim() : s.replace(/^mailto:/i, '').split('?')[0].trim();
};
const boxOf = (props, path) => path.split('.').slice(0, -1).reduce((o, k) => o?.[k], props);
const lastOf = (path) => path.split('.').pop();
const unitOf = (v) => Array.from(plain(v)).slice(0, UNIT).join('').trim();

/** The kind of the field `path` when the server offers it (`figures`: field → kind) and this block has it, typed by hand. */
export function kindOf(figures, props, path) {
    const kind = figures?.[path.replace(/\.\d+(?=\.|$)/g, '.*')];
    const box = boxOf(props, path);
    if (!Object.hasOwn(SAYS, kind ?? '') || !box || typeof box !== 'object') {
        return null;
    }

    // the years count themselves: they are changed in the right panel
    return kind === 'num' && !['', 'number'].includes(box.kind ?? '') ? null : kind;
}

/** The fields of a block that can be typed in so, by name. */
export function figuresOf(figures, props) {
    return Object.keys(figures ?? {}).flatMap((field) => {
        const [list, rest] = field.split('.*.');

        return rest === undefined ? [field] : (Array.isArray(props?.[list]) ? props[list] : []).map((_, n) => `${list}.${n}.${rest}`);
    }).filter((path) => kindOf(figures, props, path) !== null);
}

/** Whether the page's `text` is what the field holds: a page drawn from other values is not typed in. */
export function shows(kind, props, path, text) {
    const box = boxOf(props, path);
    const now = box?.[lastOf(path)];
    if (kind === 'num') {
        const m = numberOf(text);

        return m !== null && String(now ?? '').trim() !== '' && m.value === Number(now) && m.suffix === unitOf(box.suffix);
    }
    if (kind === 'price') {
        // no price: the page's own words stand there
        return Number(now) > 0 ? priceOf(text) === Number(now) : !priceOf(text);
    }

    return bare(kind, now) === text;
}

/** What `text` typed there writes: [[path, value], …], none when it says what is stored; null when it cannot be kept. */
export function writesOf(kind, props, path, text) {
    const box = boxOf(props, path);
    const now = box?.[lastOf(path)];
    if (kind === 'num') {
        const m = numberOf(text);
        if (m === null || (m.value === Number(now) && m.suffix === unitOf(box.suffix))) {
            return m && [];
        }

        return [[path, m.value], [path.replace(/value$/, 'suffix'), m.suffix]];
    }
    if (kind === 'price') {
        const n = priceOf(text);

        return n === null ? null : n === (Number(now) || 0) ? [] : [[path, n]];
    }
    const typed = plain(text);
    if (!reachable(kind, typed)) {
        return null;
    }
    const to = bare(kind, typed);
    // an address keeps the subject it was given
    const more = kind === 'email' && to !== '' ? /\?.*$/s.exec(String(now ?? ''))?.[0] ?? '' : '';

    return to === bare(kind, now) ? [] : [[path, to + more]];
}
