// Typing on the page itself (board 27, .pb3-ie), the editor's half: the page says which words of the
// chosen block were clicked (sf-builder-type.js), this finds the plain-text field that holds them and
// writes what is typed into that field's own input in the right panel, so the field's checks, «chưa lưu»
// and «Hoàn tác» work as when it is typed there. While the words are being typed the page is not drawn
// again and no step is recorded; when it ends the field is sent once: one step.
//
// The field is never guessed: the page names the field it drew the words from (WordMarks), and that field holds
// them. Words said more than once in a block (three slides «Xem thêm») are told apart by the same names: only
// when the page draws every field that holds them, each once, a list's in the list's order, and nothing else says
// them. Anything else (one of them not drawn, words the theme says by itself) leaves the page as it was, the
// field only marked.
// The cards of a list the website fills by itself (posts, products) answer with where they come from.
// While a button's words are typed the page shows a small bar. Its «Liên kết tới…» ends the typing and
// leads here to that button's «Khi bấm nút» control in the right panel; its «Biểu tượng» ends it and opens
// the icon dialog for that button (builder/icon-picker).

// A figure, a price or a contact line (the server names them, PageFigures) is not written as it is typed: what
// stands there when the typing ends is read into the block's own values (builder-figures.js), sent once too.

import { figuresOf, kindOf, SAYS, shows, writesOf } from './builder-figures.js';
import { take, wentOn } from './admin-builder-panel.js';
import { CAP, clean, sameFields, TWINS } from './builder-words.js';

const WAIT = 500; // the page's last word on a text it was told to end
const QUICK = 500; // presses at one place this close together are one double (or triple) press
const NEAR = 30; // one place, in pixels on the screen
const BIG = 10_000_000;
const count = (v, lo, hi) => Number.isInteger(v) && v >= lo && v <= hi;

/** A message of the page about its words: its shape, or false (trusted() checked who sent it). */
export function typeShape(d, blocks) {
    if (!count(d.ask, 1, BIG) || typeof d.text !== 'string') {
        return false;
    }
    if (d.type === 'typed') {
        return d.text.length <= CAP;
    }
    if (d.type === 'done') {
        return d.text.length <= CAP && typeof d.back === 'boolean' && (d.link === undefined || d.link === true)
            && (d.icon === undefined || (d.icon === true && d.link === undefined))
            && ((d.x === undefined && d.y === undefined) || (count(d.x, -BIG, BIG) && count(d.y, -BIG, BIG)));
    }

    return count(d.i, 0, blocks - 1) && d.text.length <= CAP && typeof d.card === 'boolean' && count(d.y, -BIG, BIG)
        && typeof d.path === 'string' && d.path.length <= 300 && (d.text === '' ? d.path === '' && d.of === 0 : count(d.of, 1, 5000))
        && (d.paths === undefined || (Array.isArray(d.paths) && d.paths.length === d.of && d.of <= TWINS && d.paths.every((p) => typeof p === 'string' && p.length <= 300)));
}

/** Every value of a block's props that says `text`: { path, field } (`items.2.title`, `items.*.title`). */
function holders(props, text) {
    const out = [];
    const go = (v, path, field, deep) => {
        if (v !== null && typeof v === 'object') {
            if (deep < 6) {
                for (const [k, x] of Object.entries(v)) {
                    go(x, path === '' ? k : `${path}.${k}`, field === '' ? k : `${field}.${/^\d+$/.test(k) ? '*' : k}`, deep + 1);
                }
            }
        } else if ((typeof v === 'string' || typeof v === 'number') && !/_icon(_pos)?$/.test(field) && clean(v) === text) {
            out.push({ path, field });
        }
    };
    go(props, '', '', 0);

    return out;
}

/**
 * The field of a block that holds the words clicked: its path, or null when it is not certain.
 * `texts` names the block type's plain-text fields; `path` is the field the page drew the words from,
 * `of` how many of the block's texts on the page say the same, `paths` their fields in the page's order when
 * there are several.
 */
export function fieldOf(props, texts, { text, path, of, paths }) {
    const same = text === '' || !Array.isArray(texts) ? [] : holders(props, text);
    if (same.length !== of || !same.some((h) => h.path === path) || !same.every((h) => texts.includes(h.field))) {
        return null;
    }

    return of === 1 || (Array.isArray(paths) && sameFields(same.map((h) => h.path), paths)) ? path : null;
}

/** The words a block's values say, each once. */
function wordsOf(props) {
    const out = new Set();
    const go = (v, deep) => {
        if (v !== null && typeof v === 'object' && deep < 6) {
            Object.values(v).forEach((x) => go(x, deep + 1));
        } else if (typeof v === 'string' && clean(v) !== '') {
            out.add(clean(v));
        }
    };
    go(props, 0);

    return Array.from(out).slice(0, 300);
}

/** The words of a block that can be typed in on the page, for the ring the mouse shows around them. */
export function typeable(props, texts) {
    return wordsOf(props).filter((text) => fieldOf(props, texts, { text, path: holders(props, text)[0]?.path, of: 1 }) !== null);
}

/** The words several of its fields say, for the same ring: [[words, the fields that hold them], …]. */
export function twinsOf(props, texts) {
    return wordsOf(props).map((text) => [text, holders(props, text)])
        .filter(([, same]) => same.length > 1 && same.length <= TWINS && same.every((h) => texts.includes(h.field)))
        .map(([text, same]) => [text, same.map((h) => h.path)]);
}

/** The input of a field in the right panel, by its wire:model; null when it is not drawn or not to be typed in. */
export function inputOf(panel, i, path) {
    const want = `blocks.${i}.props.${path}`;
    const el = Array.from(panel?.querySelectorAll('input[type="text"], input:not([type]), textarea') ?? [])
        .find((x) => Array.from(x.attributes).some((a) => a.name.startsWith('wire:model') && a.value === want));

    return el && !el.disabled && !el.readOnly ? el : null;
}

/** The same of a figure's field, whatever its type: the panel lets the member change it. */
export function figureInput(panel, i, path) {
    const el = Array.from(panel?.querySelectorAll('input') ?? [])
        .find((x) => Array.from(x.attributes).some((a) => a.name.startsWith('wire:model') && a.value === `blocks.${i}.props.${path}`));

    return el && !el.disabled && !el.readOnly ? el : null;
}

// a button's words: the path of its link control (`slides.2.cta_url` for `slides.2.cta_label`), else null
const linkOf = (path) => (/(^|\.)(cta|button)\w*_label$/.test(path) ? path.replace(/_label$/, '_url') : null);

/** The «Khi bấm nút» control of block i's button at `path` in the right panel (its data-pb-btn), or null. */
function buttonOf(panel, i, path) {
    return Array.from(panel?.querySelectorAll('[data-pb-btn]') ?? []).find((x) => x.dataset.pbBtn === `${i}.props.${path}`) ?? null;
}

// A press on the page's bar at (x, y) of this window: what goes on from it (a double click, quick taps at one
// place) lands here once a drawer, its scrim or the block's toolbar came over that place, and does nothing. The
// next press of its own is heard, and ends this; so does the function given back
function alone(x, y, stopped) {
    const kinds = ['pointerdown', 'mousedown', 'click'];
    let last = new Event('now').timeStamp; // the clock the presses are told by
    let again = false;
    const off = () => kinds.forEach((kind) => window.removeEventListener(kind, hear, true));
    const hear = (e) => {
        const quick = e.timeStamp - last < QUICK && Math.hypot(e.clientX - x, e.clientY - y) < NEAR;
        const down = e.type === 'pointerdown';
        if (down) {
            again = quick;
        }
        if (down ? quick : e.detail > 1 || (e.detail > 0 && (again || quick))) {
            last = e.timeStamp;
            stopped();
            e.preventDefault();
            e.stopImmediatePropagation();
        } else if (!down && e.detail > 0) {
            off();
        }
    };
    kinds.forEach((kind) => window.addEventListener(kind, hear, true));
    // the page stopped one: the quiet time goes on from it here too
    off.more = () => {
        last = new Event('now').timeStamp;
        stopped();
    };

    return off;
}

// the field's name as its label says it
function nameOf(el) {
    const label = el.labels?.[0] ?? el.closest('label');
    const words = Array.from(label?.childNodes ?? []).filter((n) => !(n.nodeType === 1 && (n === el || n.contains(el) || n.matches('small, p'))));

    return el.getAttribute('aria-label') || words.map((n) => n.textContent.replace(/\s+/g, ' ').trim()).find((s) => s !== '') || '';
}

/** What an emptied text says in its place (board 27, data-ph), by the field's name: a key of `say`. */
export function emptyKey(path) {
    const field = path.split('.').findLast((k) => !/^\d+$/.test(k)) ?? '';
    const known = {
        heading: 'ie_title', title: 'ie_title', subheading: 'ie_sub', cta_label: 'ie_cta', button_label: 'ie_cta', cta2_label: 'ie_cta2', button2_label: 'ie_cta2',
        paragraphs: 'ie_para', label: 'ie_label', view_all_label: 'ie_all', description: 'ie_desc',
    };

    return Object.hasOwn(known, field) ? known[field] : 'ie_any';
}

// the box that holds a field of a block, and the field's key there
function holder(props, path) {
    const keys = path.split('.');
    const key = keys.pop();

    return [keys.reduce((box, k) => box?.[k], props), key];
}

// the item a figure stands in and its place, or the field itself: what must still be there when its typing ends
const placeOf = (props, path) => {
    const list = path.includes('.') ? props?.[path.split('.')[0]] : null;
    const [box, key] = holder(props, path);

    return JSON.stringify(list ? [list.length, box] : box?.[key]);
};

// everything a block says but one field: two that differ are not the same block with other words typed there
export function restOf(props, path) {
    const copy = JSON.parse(JSON.stringify(props ?? {}));
    const [box, key] = holder(copy, path);
    if (box) {
        delete box[key];
    }

    return JSON.stringify(copy);
}

/** One field of one block; a block without an id of its own goes by its place. */
const fieldKey = (t) => `${t.id ?? `#${t.i}`}|${t.path}`;

/**
 * The part of the builder that types on the page; `mark` marks a field of the right panel (markHint, markItem),
 * opens what holds it (openAt) and says whether it shows (shownEl).
 */
export function typeParts({ mark }) {
    return {
        // the text being typed on the page: { ask, i, id, path, was, last, … }, or null
        typing: null,
        // «Nội dung lấy tự động»: { i, src, edit, url, note, field, top }, or null
        pop: null,
        // the last click on words (a count), and whether one waits for what was typed before to be sent
        asks: 0,
        asking: false,
        // «Liên kết tới…» or «Biểu tượng» on its way (how many, and for which block): the focus goes where it
        // leads, not back to the page
        linking: 0,
        linkFor: null,
        // until when a press on the page's bar may go on as a double one, and what stops listening for it
        barUntil: 0,
        barOff: null,
        barWait: null,
        // the member was told that typing on the page is not available
        offSaid: false,
        // the fields whose words typed on the page were not kept, each with what was said of it, until a press
        // that saves or publishes was stopped by them, or the same field was typed again and kept
        unkept: new Map(),

        typeProps(i) {
            const b = this.blocksNow()[i];

            return b && typeof b === 'object' ? { type: b.type, props: b.props ?? {}, texts: cfgTexts(this.typeCfg, b.type), figures: this.figCfg?.[b.type] ?? {} } : null;
        },

        // whether words pressed on the page still stand in the item's field at `path` of block i, as typeAsk asks it.
        // (A field the page draws line by line says the line pressed. A field of the block itself is that field, whatever it says; words of no field are looked for by the page)
        typeStands(i, path, text) {
            const { props, figures } = this.typeProps(i);
            const [box, key] = holder(props, path);
            const kind = kindOf(figures, props, path);
            const said = clean(box?.[key]);

            return !path.includes('.') || (kind ? shows(kind, props, path, text) : [said, ...said.split('\n').map(clean)].includes(text));
        },

        typePanel() {
            return globalThis.document?.getElementById('pb-right') ?? null;
        },

        // the chosen block's words the page may put its ring around
        typeTell() {
            const b = this.sel === null || this.view !== 'frame' || typeof this.names[this.sel] !== 'string' ? null : this.typeProps(this.sel);
            this.tell('texts', { i: b ? this.sel : -1, list: b ? typeable(b.props, b.texts) : [], twins: b ? twinsOf(b.props, b.texts) : [], figs: b ? figuresOf(b.figures, b.props) : [] });
            this.tell('adds', { i: b ? this.sel : -1, list: b ? this.addsNow() : [] });
        },

        // The page on screen shows the blocks at their places: drawn from them as they are, or changed since
        // only by words typed on it (its next version is still on its way)
        typeCurrent(f, rev) {
            return !!f && (f.rev === rev || f.typed === true);
        },

        // a click on words is acted on: on a current page, or right after another one that still waits or was
        // just answered (a double click). The newest one counts, and typeAsk checks the field again
        typeHears() {
            return this.asking || !!this.typing || this.typeCurrent(this.frames[this.shown], this.rev);
        },

        // a click on words, or on a card, of the chosen block
        async typeAsk(d) {
            // the words the builder has just added itself: their field is known, whatever else says the same
            const own = this.addAsked(d);
            if (d.own === true && !own) {
                return; // the member has gone elsewhere since
            }
            const panel = this.typePanel();
            const id = this.ids[d.i] ?? null;
            const turn = ++this.asks;
            this.asking = false;
            this.offSaid = this.offSaid && d.text === '' && !d.card; // only a page that has the part names words
            this.pop = null;
            if (this.typing) {
                // the page asked again before it had the answer: it refuses that answer (`done`, back), then this one
                this.typing.next = d;

                return;
            }
            if (this.sel !== d.i || this.writing || typeof this.names[d.i] !== 'string') {
                return;
            }
            if (d.area === true && !own) {
                this.textFocus(d.i);

                return;
            }
            const b = this.typeProps(d.i);
            const from = d.card ? this.bound()[d.i] : null;
            if (from) {
                this.popOpen(d, from);

                return;
            }
            const frame = this.frames[this.shown];
            const kind = b && !own ? kindOf(b.figures, b.props, d.path) : null;
            // which of several equal words these are is known only on a page that shows the block as it is, and
            // only while the block stays the same: its items may have changed places meanwhile
            const twin = !own && d.of > 1;
            const as = twin ? JSON.stringify(b?.props) : '';
            const moved = () => twin && JSON.stringify(this.typeProps(d.i)?.props) !== as;
            const input = kind ? figureInput : inputOf;
            const at = globalThis.document?.activeElement;
            const fits = () => !kind || shows(kind, this.typeProps(d.i)?.props, d.path, d.text);
            const path = kind ? (!this.busy && this.typeCurrent(frame, this.rev) && fits() ? d.path : null) : b && !this.busy && (!twin || this.typeCurrent(frame, this.rev)) ? (own ? d.path : fieldOf(b.props, b.texts, d)) : null;
            const still = () => this.sel === d.i;
            if (path === null || !input(panel, d.i, path)) {
                if (panel) {
                    mark.hint(panel, d.i, d.hint ?? null, still);
                }

                return;
            }
            // what was typed before goes first, so each text is a step of its own
            this.asking = true;
            try {
                await this.flush();
            } finally {
                this.asking = this.asking && turn !== this.asks;
            }
            // (nor is the focus taken from a field the member went to meanwhile)
            if (turn !== this.asks || wentOn(at)) {
                return;
            }
            const el = input(panel, d.i, path);
            if (!el || !fits() || this.typing || !still() || this.busy || (this.ids[d.i] ?? null) !== id || this.frames[this.shown] !== frame || moved()) {
                return;
            }
            if (kind) {
                const props = this.typeProps(d.i).props;
                this.typing = { ask: d.ask, i: d.i, id, path, kind, as: placeOf(props, path), button: null, was: d.text, said: d.text, next: null, dirty: this.dirty, late: false, held: null, go: null, timer: null };
                // in place of the page's own words for no price the first letter stands alone
                this.tell('edit', { ask: d.ask, value: d.text, multi: false, max: SAYS[kind].max, name: nameOf(el), ph: this.say(SAYS[kind].ph), tip: kind === 'price' ? this.say(SAYS.price.bad) : '', all: kind === 'price' && !(Number(holder(props, path)[0]?.price) > 0) });
                const at = /^([a-z_]+)\.(\d+)/.exec(path);
                if (at) {
                    mark.item(panel, d.i, at[1], Number(at[2]), still);
                } else {
                    mark.hint(panel, d.i, { text: d.text.slice(0, 300), img: '' }, still);
                }

                return;
            }
            // a line just added is the last of its field: the lines before it stay as they are
            const pre = own ? el.value.slice(0, el.value.trimEnd().lastIndexOf('\n') + 1) : '';
            const value = el.value.slice(pre.length);
            if (clean(value) !== d.text) {
                return;
            }
            const item = /^([a-z_]+)\.(\d+)/.exec(path);
            const link = linkOf(path);
            const button = link !== null && buttonOf(panel, d.i, link) ? link : null;
            this.typing = { ask: d.ask, i: d.i, id, path, rest: restOf(this.typeProps(d.i)?.props, path), button, pre, was: value, last: el.value, said: value, next: null, dirty: this.dirty, sent: false, late: false, held: null, go: null, timer: null };
            this.tell('edit', {
                ask: d.ask, value, multi: pre === '' && el.tagName === 'TEXTAREA' && !own, max: el.maxLength > 0 ? el.maxLength - pre.length : null,
                name: nameOf(el), ph: this.say(emptyKey(path)),
                // the bar's words; it stands under a block's own button and over one of a list (board 27)
                ...(button === null ? {} : { bar: { name: this.say('tx_tools'), link: this.say('ie_link'), icon: this.say('ie_icon'), done: this.say('ie_done'), tip: this.say('ie_done_tip'), under: !path.includes('.') } }),
            });
            if (item) {
                mark.item(panel, d.i, item[1], Number(item[2]), still);
            } else {
                mark.hint(panel, d.i, { text: d.text.slice(0, 300), img: '' }, still);
            }
        },

        // the page could not load the part that types: said once, not at every drawing, until a page has it
        // again; a message that offers «Hoàn tác» or says what failed is left alone, the next drawing says it
        typeOff() {
            if (!this.offSaid && !this.toast?.undo && this.toast?.tone !== 'error') {
                this.offSaid = true;
                this.toast = { text: this.say('ie_off'), tone: 'info', sticky: true, seq: ++this.toastSeq }; // until closed
            }
        },

        // The field is still the one that was opened. Words said once in the block tell that by themselves; for
        // words another field says too, or said when it was opened (its item may be gone since), or for none at
        // all, the rest of the block has to be as it was: an item that takes another place meanwhile puts the
        // same words under the same name
        typeSame(t) {
            const props = this.typeProps(t.i)?.props ?? {};
            const [box, key] = holder(props, t.path);
            const words = clean(box?.[key]);

            return (words !== '' && holders(props, words).length < 2 && holders(JSON.parse(t.rest), words).length === 0)
                || restOf(props, t.path) === t.rest;
        },

        // the field being typed in, if it is still there and holds what was typed
        typeField(t) {
            const el = (this.ids[t.i] ?? null) === t.id && this.typeSame(t) ? inputOf(this.typePanel(), t.i, t.path) : null;

            return el && el.value === t.last ? el : null;
        },

        typeWrite(t, text) {
            const el = this.typeField(t);
            const whole = (t.pre ?? '') + text;
            if (el && el.value !== whole) {
                el.value = whole;
                t.last = el.value;
                el.dispatchEvent(new Event('input', { bubbles: true }));
            }

            return el;
        },

        typeUnkept(t, key) {
            this.unkept.delete(fieldKey(t));
            this.unkept.set(fieldKey(t), this.say(key));
            // words that were not kept are said until closed
            this.toast = { text: this.say(key), tone: key === 'ie_lost' ? 'error' : 'info', seq: ++this.toastSeq };
        },

        typeSay(d) {
            const t = this.typing;
            if (!t || d.ask !== t.ask) {
                return;
            }
            t.said = d.back ? t.was : d.text;
            if (d.type === 'typed' && t.kind) {
                this.dirty = true;
                this.disarm?.();
            } else if (d.type === 'typed') {
                this.typeWrite(t, d.text);
            } else {
                const to = (d.link || d.icon) && !d.back && t.button !== null ? { i: t.i, id: t.id, path: t.button, label: t.path, rest: t.rest, words: clean((t.pre ?? '') + d.text) } : null;
                if (d.x !== undefined) {
                    this.barPressed(d);
                }
                // said before the typing ends: a page that waited takes its place there
                if (to) {
                    this.linking++;
                    this.linkFor = to;
                }
                this.typeEnd(d.back ? null : d.text, d.back);
                if (to) {
                    this[d.icon ? 'typeIcon' : 'typeLink'](to).finally(() => {
                        this.linking--;
                    });
                }
            }
        },

        barPressed({ x, y }) {
            const at = this.$refs['frame_' + this.shown]?.getBoundingClientRect();
            this.barOff?.();
            this.barOff = alone((at?.left ?? 0) + x * this.scale, (at?.top ?? 0) + y * this.scale, () => {
                this.barUntil = Date.now() + QUICK;
            });
            this.barUntil = Date.now() + QUICK;
        },

        // a page drawn right after a press on the bar takes its place once that press cannot go on any more: the
        // page on screen knows it, the next one would take it for a press on what it has there
        typeWaits(event) {
            const rest = this.barUntil - Date.now();
            if (rest > 0) {
                clearTimeout(this.barWait);
                this.barWait = setTimeout(() => this.message(event), rest);
            }

            return rest > 0;
        },

        // What the member went to while «Liên kết tới…» or «Biểu tượng» was on its way stays: asked again after
        // every wait. A focus on the body or the page, and the one the drawer opened here (`at.close`) gave its
        // close button, is nobody's
        typeHeld(i, id) {
            const turn = this.asks;
            const at = { drawer: this.drawer, close: null };
            const still = () => {
                const a = document.activeElement;

                return this.open && turn === this.asks && this.sel === i && (this.ids[i] ?? null) === id && !this.typing && !this.busy && !this.writing
                    && this.drawer === at.drawer && (!a || a === document.body || a === this.$refs.frame_a || a === this.$refs.frame_b || a === at.close);
            };

            return { at, still };
        },

        // once what was typed is sent: that button is still the one it was pressed for
        typeStays({ i, label, rest, words }) {
            const [box, key] = holder(this.typeProps(i)?.props, label);

            return clean(box?.[key]) === words && this.typeSame({ i, path: label, rest });
        },

        // «Biểu tượng»: once what was typed is sent, the icon dialog for that button, with what it holds now
        async typeIcon({ i, id, path, ...of }) {
            const { still } = this.typeHeld(i, id);
            if (!still()) {
                return;
            }
            await this.flush();
            if (!still() || !this.typeStays({ i, ...of })) {
                return;
            }
            const [props, name] = holder(this.blocksNow()[i]?.props, path.replace(/_url$/, ''));
            const current = typeof props?.[`${name}_icon`] === 'string' ? props[`${name}_icon`] : '';
            const pos = props?.[`${name}_icon_pos`] === 'before' ? 'before' : 'after';
            window.dispatchEvent(new window.CustomEvent('bs-icon-pick', { detail: { set: 'buttons', button: `${i}.props.${path}`, i, current, pos } }));
        },

        // the icon dialog opened from the page closed: the focus on that item's icon (`path`), or the block's button, unless the member
        // has put it elsewhere. An icon that was chosen (`done`) draws the page again: the next one has the focus there too
        iconShut(i, path, done) {
            if (done && path) {
                this.leaveFor(i, path);
            }
            this.$nextTick(() => requestAnimationFrame(() => {
                const a = document.activeElement;
                // (the dialog fading away may still hold the focus: that is nobody's too)
                const free = !a || a === document.body || a === this.$refs.frame_a || a === this.$refs.frame_b || !!a.closest('[data-icon-picker]');
                if (this.open && this.sel === i && this.shown && free) {
                    this.$refs['frame_' + this.shown]?.focus();
                    this.tell('focus', { i, ins: false, ...(path ? { path } : {}) });
                }
            }));
        },

        // «Liên kết tới…»: once what was typed is sent and the panel drawn again, the button's control,
        // its group, tab and item opened, scrolled to, the focus on its current kind; in its drawer on a phone.
        // A second button left with no words and no address has no control: its words' own field then
        async typeLink({ i, id, path, label, ...of }) {
            const { at, still } = this.typeHeld(i, id);
            const drawn = () => new Promise((go) => this.$nextTick(() => requestAnimationFrame(go)));
            if (!still()) {
                return;
            }
            await this.flush();
            if (!still() || !this.typeStays({ i, label, ...of })) {
                return;
            }
            if (at.drawer !== 'right' && window.matchMedia('(max-width: 1023px)').matches) {
                this.openDrawer('right', this.$refs['frame_' + this.shown]);
                at.drawer = this.drawer;
                at.close = this.$refs.rightClose ?? null;
            }
            await drawn();
            const panel = this.typePanel();
            for (const find of [() => buttonOf(panel, i, path)?.querySelector('.btn-act__cur, .btn-act__go'), () => inputOf(panel, i, label)]) {
                const found = still() ? find() : null;
                if (!found) {
                    continue;
                }
                mark.open(panel, i, found);
                // once its group shows
                await drawn();
                const to = still() ? find() : null;
                if (mark.shown(to)) {
                    to.scrollIntoView({ block: 'nearest' });
                    take(to, { preventScroll: true });
                    // one with no link yet: what it can do is offered at once
                    if (to.matches('[data-pb-unset]')) {
                        to.click();
                    }

                    return;
                }
            }
        },

        // the next page that came while `t` was typed takes its place, unless something was written (`wrote`): it was
        // drawn before that and the save asks for another, while a change of page now would drop the next click
        typeHand(t, wrote) {
            if (t.held && !wrote) {
                this.message(t.held);
            } else if (t.held) {
                this.loading = null;
                this.state = 'ready';
                this.slow = false;
                this.lastPrint = null;
            }
        },

        // the typing ends with `text` (null: as last typed), or with the words from before (`back`): the field
        // is sent once, then the page is drawn again
        typeEnd(text, back = false) {
            const t = this.typing;
            if (!t) {
                return;
            }
            clearTimeout(t.timer);
            if (t.kind) {
                this.figureEnd(t, back ? t.was : clean(text ?? t.said), back);

                return;
            }
            let kept = true;
            let out = back ? t.was : clean(text ?? t.said);
            if (out === clean(t.was)) {
                out = t.was;
            } else if (out === '' && /^(heading|title)$/.test(t.path)) {
                // board 27: a title is not left empty
                out = t.was;
                this.typeUnkept(t, 'ie_kept');
                kept = false;
                t.late = true;
                t.redraw = true;
            }
            const el = this.typeWrite(t, out);
            this.typing = null;
            if (!el && out !== t.was) {
                // the field is gone or holds something else now: what was typed is written nowhere, and said so
                this.typeUnkept(t, 'ie_lost');
                kept = false;
                t.late = true;
                t.redraw = true;
            }
            const f = this.shown ? this.frames[this.shown] : null;
            if (el && (out !== t.was || t.sent)) {
                if (kept && out !== t.was) {
                    this.unkept.delete(fieldKey(t)); // typed anew
                }
                if (f) {
                    f.typed = this.typeCurrent(f, this.rev);
                }
                this.typeSends = true;
                this.dirty = true;
                el.dispatchEvent(new Event('change', { bubbles: true }));
            } else if (!t.dirty) {
                this.dirty = false;
            }
            if (t.redraw) {
                this.lastPrint = null;
            }
            this.typeHand(t, !!el && out !== t.was);
            if (t.late) {
                this.load();
            }
            t.go?.();
            if (back && t.next) {
                this.typeAsk(t.next);
            }
        },

        // the typing of a figure ends with `text`: what it says is written whole, or the page shows again what is stored
        figureEnd(t, text, back) {
            this.typing = null;
            this.dirty = t.dirty;
            const props = this.typeProps(t.i)?.props;
            const same = (this.ids[t.i] ?? null) === t.id && placeOf(props, t.path) === t.as;
            const writes = text === t.was ? [] : same ? writesOf(t.kind, props, t.path, text) : 'ie_lost';
            const kept = Array.isArray(writes) && writes.length > 0;
            if (typeof writes === 'string') {
                this.typeUnkept(t, writes);
            }
            if (kept) {
                this.unkept.delete(fieldKey(t));
                const f = this.shown ? this.frames[this.shown] : null;
                if (f) {
                    f.typed = this.typeCurrent(f, this.rev);
                }
                writes.forEach(([path, value]) => this.$wire.set(`blocks.${t.i}.props.${path}`, value, false));
                this.typeSends = true;
                this.dirty = true;
            }
            if (text !== t.was) {
                this.lastPrint = null; // drawn as the page writes it, whatever was typed
            }
            this.typeHand(t, kept);
            // what is written asks for the page once it has landed (changed): one drawn before that would drop the next click
            if (!kept && (t.late || text !== t.was)) {
                this.load();
            }
            if (kept) {
                this.flush().then(() => this.unsentFor && this.addLost(this.unsentFor));
            }
            t.go?.();
            if (back && t.next) {
                this.typeAsk(t.next);
            }
        },

        // something else goes on (a button, a save, another block): the page ends its text first and says the
        // last of it; a page that does not answer has said all but the last letters already («Liên kết tới…»
        // pressed at that very moment is then dropped with its late `done`: the words are kept, nothing is said)
        typeStop() {
            const t = this.typing;
            if (!t) {
                return Promise.resolve();
            }
            t.stop ??= new Promise((go) => {
                t.go = go;
                t.timer = setTimeout(() => this.typeEnd(null), WAIT);
                this.tell('stop', { ask: t.ask });
            });

            return t.stop;
        },

        // an update of the editor is sent: only the one that carries the words typed leaves the page's blocks
        // where they are
        typeSent() {
            const own = this.typeSends === true;
            this.typeSends = false;
            if (this.typing) {
                this.typing.sent = true;
            }
            if (!own) {
                Object.values(this.frames).forEach((f) => {
                    f.typed = false;
                });
            }
        },

        // where the cards of the blocks the website fills come from (BoundSources), by block
        bound() {
            try {
                return JSON.parse(this.$refs.live?.dataset.pbBound ?? '{}') ?? {};
            } catch {
                return {};
            }
        },

        // «Nội dung lấy tự động» (board 27:614), over the page near the card clicked
        popOpen(d, from) {
            const frame = this.$refs['frame_' + this.shown];
            const room = this.$refs.center?.getBoundingClientRect();
            const top = frame && room ? frame.getBoundingClientRect().top - room.top + d.y * this.scale - 56 : 48;
            this.pop = { ...from, i: d.i, top: 4 };
            this.$nextTick(() => {
                const box = this.$refs.pop;
                if (this.pop && box) {
                    this.pop.top = Math.round(Math.max(4, Math.min(top, (room?.height ?? 0) - box.offsetHeight - 8)));
                    take(box.querySelector('[data-pb-pop-x]'), { preventScroll: true });
                }
            });
        },

        // closed, the focus back on the block's own button on the page
        popOff(back = true) {
            const i = this.pop?.i;
            this.pop = null;
            if (back && Number.isInteger(i) && this.shown) {
                this.$refs['frame_' + this.shown]?.focus();
                this.tell('focus', { i, ins: false });
            }
        },

        popEdit() {
            this.toast = { text: this.pop?.note ?? '', tone: 'info', seq: ++this.toastSeq };
            this.popOff(false);
        },

        // a click on the page's formatted text: nothing is typed on the page there, the caret goes into the
        // text's area in the right panel (admin-text-area.js shows it), in its drawer on a phone
        textFocus(i) {
            const area = this.typePanel()?.querySelector(`[data-pb-insp="${i}"] [data-pb-text]`);
            if (area && this.drawer !== 'right' && window.matchMedia('(max-width: 1023px)').matches) {
                this.openDrawer('right', this.$refs['frame_' + this.shown]);
            }
            area?.dispatchEvent(new CustomEvent('bs-text-focus'));
        },

        // «Đổi nguồn lấy bài»: the block's own field for it in the right panel (BoundSources names it)
        popSource() {
            const want = `blocks.${this.pop?.i}.props.${this.pop?.field}`;
            this.popOff(false);
            const panel = this.typePanel();
            const el = Array.from(panel?.querySelectorAll('select, input') ?? [])
                .find((x) => Array.from(x.attributes).some((a) => a.name.startsWith('wire:model') && a.value === want));
            if (window.matchMedia('(max-width: 1023px)').matches) {
                this.openDrawer('right', this.$refs['frame_' + this.shown]);
            }
            const group = el?.closest('[data-pb-grp]');
            group?.closest('[data-pb-groups]')?.dispatchEvent(new CustomEvent('pb-grp', { detail: group.dataset.pbGrp }));
            el?.closest('[data-pb-insp]')?.dispatchEvent(new CustomEvent('pb-at', { detail: { tab: 'content', item: null } }));
            this.$nextTick(() => requestAnimationFrame(() => {
                el?.scrollIntoView({ block: 'nearest' });
                el?.focus();
            }));
        },
    };
}

const cfgTexts = (all, type) => (all && typeof all === 'object' && Array.isArray(all[type]) ? all[type] : []);
