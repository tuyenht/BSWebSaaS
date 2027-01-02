// Typing on the page itself, in the page builder's preview frame (board 27, .pb3-ie): used only by
// sf-builder-bridge.js, which loads it once a block is chosen, so a visitor's page never holds any of it.
//
// A click on words of the chosen block asks the editor (`about`: the words, the field the page drew them
// from (its marks, sf-builder-bridge.js; none for words the theme says by itself), how many of the
// block's texts say the same and, when several do, the field of each in the page's order). Only the editor
// knows its fields: it answers `edit` when it is certain which one these are, and nothing here changes before that. The words then become a
// text box in their own place: Enter ends (a new line in a field of several lines), Escape puts the old
// words back, leaving ends. Every change goes up as `typed`, all of the text each time, so letters put
// together by an input method (Vietnamese Telex, VNI) are never added twice; `done` says the last of it.
// Text goes in and out as text only. When it ends the page is put back as it was: the same nodes, inert.
// An `edit` that carries `bar` (a button's words; the editor decides and gives its words) has a small bar
// by the text box (board 27, .pb3-iebar): «Xong» ends as Enter does; «Liên kết tới…» and «Biểu tượng» end
// as a press outside does and their `done` says `link` or `icon`. A press of a mouse or a finger on it is
// named in `done` (x, y), so that neither side takes what goes on from it (a double click, quick taps) for a
// press of its own; each press this page stops is said (`pressed`), so the editor counts from the last one.

// A figure, a price or a contact line stands in an element the page names itself (`data-pb-f`, BuilderPreview): the
// whole element is the text box, though its unit is an element of its own. The editor reads what was typed.

import { CAP, clean, sameFields, TWINS } from './builder-words.js';

const ASK = 5000; // the longest text asked about
const QUICK = 500; // presses at one place this close together are one double (or triple) press
const NEAR = 30; // one place, in pixels on the screen
// the bar's glyphs (Remix Icon: link, emotion-line, check-line)
const LINK = 'M18.36 15.54 16.95 14.12l1.41-1.41a5 5 0 1 0-7.07-7.07L9.88 7.05 8.46 5.64l1.42-1.42a7 7 0 0 1 9.9 9.9zm-2.82 2.82-1.42 1.42a7 7 0 0 1-9.9-9.9l1.42-1.42 1.41 1.41-1.41 1.41a5 5 0 1 0 7.07 7.07l1.41-1.41zm-.71-10.6 1.41 1.41-7.07 7.07-1.41-1.41z';
const ICON = 'M12 22C6.48 22 2 17.52 2 12S6.48 2 12 2s10 4.48 10 10-4.48 10-10 10zm0-2a8 8 0 1 0 0-16 8 8 0 0 0 0 16zm-4-7h8a4 4 0 0 1-8 0zm0-2a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3zm8 0a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3z';
const DONE = 'M10 15.17 19.19 5.98 20.61 7.39 10 18 3.64 11.64 5.05 10.22z';
const glyph = (d) => `<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="${d}"/></svg>`;

// the text nodes a visitor reads in `root` (the words only a screen reader hears are not typed in)
function words(root) {
    const out = [];
    const walk = document.createTreeWalker(root, 4 /* text */);
    while (walk.nextNode()) {
        const n = walk.currentNode;
        if (n.data.trim() !== '' && !n.parentElement?.closest('.sr-only, script, style, noscript, template')) {
            out.push(n);
        }
    }

    return out;
}

// what the text box holds, as text: a line break as the browser made it is one line end
function read(el) {
    let out = '';
    const go = (box) => {
        for (const n of box.childNodes) {
            if (n.nodeType === 3) {
                out += n.data;
            } else if (n.nodeName === 'BR') {
                out += '\n';
            } else if (n.nodeType === 1) {
                if (/^(DIV|P)$/.test(n.nodeName) && out !== '' && !out.endsWith('\n')) {
                    out += '\n';
                }
                go(n);
            }
        }
    };
    go(el);

    return out === '\n' ? '' : out.replace(/\r\n?/g, '\n');
}

/**
 * `layer` is the bridge's layer of buttons, `send` its way up, `press(i, x, y)` what a click at that
 * point of block i does (a click that ended the typing goes on to do what it was meant for), or one carried over
 * from the page before (`press(i, x, y, el, true)`), `field` the
 * name of the field a text node was drawn from ('' for words the page says by itself).
 */
export function typing({ layer, send, press, at, field }) {
    let asked = 0;
    let want = null;
    let on = null;
    let list = { i: -1, texts: [], twins: new Map(), figs: [] };
    const pickOf = (i) => layer.querySelector(`.pbx-pick[data-i="${i}"]`);

    // the one text node of `el` that can be typed in, or null: `el` holds it itself, or is the link or
    // the question around it. What only decorates it (a button's arrow) is not its words
    const only = (el) => {
        const nodes = words(el).filter((n) => {
            const mark = n.parentElement.closest('[aria-hidden="true"]');

            return !mark || mark === el || !el.contains(mark);
        });
        const box = nodes[0]?.parentElement;

        return nodes.length === 1 && (box === el || el.matches('a, summary')) && !box.closest('button, select, textarea, svg') ? nodes[0] : null;
    };

    // the figure `el` stands in, and what the page shows of what was asked about
    const figure = (el) => (el.tagName === 'IMG' ? null : el.closest('[data-pb-f]'));
    const shown = (w) => clean(w.fig ? w.fig.textContent : w.node.data);

    // the texts of block i that say exactly this
    const wordsOf = (i) => Array.from(document.querySelectorAll(`[data-pb-i="${i}"]`)).flatMap(words);
    const alike = (i, text) => wordsOf(i).filter((n) => clean(n.data) === text);

    // the words under a click at (x, y), `el` being the smallest element there
    const about = (i, el, x, y) => {
        want = null;
        const fig = figure(el);
        const node = fig ? words(fig)[0] : el.tagName === 'IMG' ? null : only(el);
        const text = node ? shown({ fig, node }) : '';
        const root = el.closest('[data-pb-i]');
        const li = el.closest('li');
        const out = { ask: ++asked, text: '', path: '', of: 0, card: !!li && !!root && root.contains(li), y: Math.round(el.getBoundingClientRect().top) };
        if (fig && node && text.length <= ASK) {
            Object.assign(out, { text, path: fig.dataset.pbF, of: 1 });
            want = { ask: asked, i, node, fig, text, x, y };
        } else if (node && text.length <= ASK) {
            const same = alike(i, text);
            Object.assign(out, { text, path: field(node), of: same.length });
            if (same.length > 1 && same.length <= TWINS) {
                out.paths = same.map(field);
            }
            want = { ask: asked, i, node, text, x, y };
        }

        return out;
    };

    // everything but the way down to `el` stays inert; what was changed, to be put back
    const free = (el) => {
        const undo = [];
        const set = (n, v) => {
            if (!!n.inert !== v) {
                n.inert = v;
                undo.push(() => {
                    n.inert = !v;
                });
            }
        };
        for (let n = el; n && n !== document.body; n = n.parentElement) {
            for (const s of n.parentElement?.children ?? []) {
                if (s !== n && s !== layer) {
                    set(s, true);
                }
            }
            set(n, false);
        }

        return undo;
    };

    const attrs = (el, all) => {
        const was = Object.keys(all).map((k) => [k, el.getAttribute(k)]);
        Object.entries(all).forEach(([k, v]) => el.setAttribute(k, v));

        return () => was.forEach(([k, v]) => (v === null ? el.removeAttribute(k) : el.setAttribute(k, v)));
    };

    // the caret where the click was, else after the last letter
    const caret = (el, x, y) => {
        const sel = document.getSelection();
        const p = document.caretPositionFromPoint?.(x, y);
        const r = p ? null : document.caretRangeFromPoint?.(x, y);
        const [node, off] = p ? [p.offsetNode, p.offset] : r ? [r.startContainer, r.startOffset] : [null, 0];
        if (node && el.contains(node)) {
            sel?.collapse(node, off);
        } else {
            sel?.selectAllChildren(el);
            sel?.collapseToEnd();
        }
    };

    const full = () => {
        let s = read(on.el);
        // a space the browser typed as a non-breaking one is a space; the field's own are kept
        s = on.nbsp ? s : s.replace(/\u00a0/g, ' ');

        return on.multi ? s : s.replace(/\n+/g, ' ');
    };
    const value = () => full().slice(0, on.max);

    // letters an input method put together past the field's length: the new ones go, just before the caret,
    // never the end of what was there
    const cut = () => {
        const over = full().length - on.max;
        const sel = document.getSelection();
        const n = sel?.focusNode;
        if (over > 0 && n?.nodeType === 3 && on.el.contains(n)) {
            const to = sel.focusOffset;
            const from = Math.max(0, to - over);
            // half of a letter made of two (an emoji) goes with the other half
            const pair = from > 0 && /[\udc00-\udfff]/.test(n.data[from] ?? '') ? 1 : 0;
            n.deleteData(from - pair, to - from + pair);
        }
    };

    const tell = (e) => {
        if (e?.isComposing && full().length > on.max) {
            return; // said once the word is whole and cut to fit
        }
        const text = value();
        on.el.classList.toggle('pbx-type--empty', text.trim() === '');
        if (text !== on.last) {
            on.last = text;
            send({ type: 'typed', ask: on.ask, text });
        }
        placeBar();
    };

    // the text box is over: the page's own nodes back, inert, with the new words when they changed
    const finish = () => {
        const t = on;
        if (!t) {
            return;
        }
        const back = t.back === true;
        const text = back ? t.text : value();
        on = null;
        t.off.abort();
        const same = clean(text) === t.text;
        t.node.data = same ? t.data : text;
        if (t.wrap) {
            t.el.replaceWith(t.node);
        } else {
            t.el.replaceChildren(...t.kids);
        }
        if (t.fig && !same) {
            words(t.el).filter((n) => n !== t.node).forEach((n) => {
                n.data = ''; // the unit is in the words typed, until the page is drawn again
            });
        }
        t.undo.forEach((go) => go());
        t.bar?.remove();
        pickOf(t.i)?.classList.remove('pbx-pass');
        send({ type: 'done', ask: t.ask, text, back, ...(t.to ? { [t.to]: true } : {}), ...t.at });
        if (t.focus) {
            pickOf(t.i)?.focus({ preventScroll: true });
        }
    };

    const end = (back, focus) => {
        if (!on) {
            return;
        }
        on.back = back;
        on.focus = focus;
        // leaving the box ends what an input method was putting together, with its letters in the text
        if (document.activeElement === on.el) {
            on.el.blur();
        }
        finish();
    };

    // the focus left the box or the bar: going from one to the other is no end
    const leave = (e) => {
        if (e.relatedTarget !== on.el && !on.bar?.contains(e.relatedTarget)) {
            finish();
        }
    };

    // Escape and Tab: Tab goes from the box to the bar's buttons, Shift+Tab back. Before the box, after the
    // last button and in a text without a bar it ends the typing
    const walk = (e) => {
        e.preventDefault();
        const stops = [on.el, ...(on.bar?.querySelectorAll('button') ?? [])];
        const to = e.key === 'Tab' ? stops[stops.indexOf(e.currentTarget === on.el ? on.el : e.target.closest('button')) + (e.shiftKey ? -1 : 1)] : null;
        if (to) {
            to.focus();
        } else {
            end(e.key === 'Escape', true);
        }
    };

    // the bar by the text box, at real size: centred on the block, under a block's own button (so the
    // title stays in sight) and over one of a list (board 27 ieTopOf); the other side when only that one is
    // in view, or the page ends there
    const placeBar = () => {
        const bar = on?.bar;
        if (!bar) {
            return;
        }
        const s = Number(layer.style.getPropertyValue('--pbx-i')) || 1;
        const wide = document.documentElement.clientWidth;
        bar.style.maxWidth = `${wide / s - 8}px`;
        const at = on.el.getBoundingClientRect();
        const block = (on.el.closest('[data-pb-i]') ?? on.el).getBoundingClientRect();
        const size = bar.getBoundingClientRect();
        const over = at.top - 6 * s - size.height;
        const under = at.bottom + 6 * s;
        const inView = (y) => y >= 0 && y + size.height <= window.innerHeight;
        let [top, other] = on.under ? [under, over] : [over, under];
        if (top + window.scrollY < 0 || (!inView(top) && inView(other) && other + window.scrollY >= 0)) {
            top = other;
        }
        const left = Math.max(4 * s, Math.min(block.left + block.width / 2 - size.width / 2, wide - size.width - 4 * s));
        Object.assign(bar.style, { left: left + window.scrollX + 'px', top: top + window.scrollY + 'px' });
    };

    // The presses that go on from `first`, one on the bar (a double click, quick taps at one place), land on
    // what the bar covered: they do nothing there, nor take the focus. The next press of its own is heard
    const alone = (first) => {
        const off = new AbortController();
        const near = NEAR * (Number(layer.style.getPropertyValue('--pbx-i')) || 1);
        let last = first.timeStamp;
        let again = false;
        const hear = (e) => {
            const quick = e.timeStamp - last < QUICK && Math.hypot(e.clientX - first.clientX, e.clientY - first.clientY) < near;
            const down = e.type === 'pointerdown';
            if (down) {
                again = quick;
            }
            if (down ? quick : e.detail > 1 || (e.detail > 0 && (again || quick))) {
                last = e.timeStamp;
                if (down) {
                    send({ type: 'pressed' });
                }
                e.preventDefault();
                e.stopImmediatePropagation();
            } else if (!down && e.detail > 0) {
                off.abort();
            }
        };
        ['pointerdown', 'mousedown', 'click'].forEach((kind) => window.addEventListener(kind, hear, { capture: true, signal: off.signal }));
    };

    const barButton = (path, name, press) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.innerHTML = glyph(path);
        if (name !== '') {
            b.append(name);
        }
        b.addEventListener('click', (e) => {
            // a key or a screen reader has no place on the screen, and nothing goes on from it
            if (on && e.detail > 0) {
                on.at = { x: Math.round(e.clientX), y: Math.round(e.clientY) };
                alone(e);
            }
            press();
        });

        return b;
    };

    const barFor = (words) => {
        if (!words || !['name', 'link', 'icon', 'done', 'tip'].every((k) => typeof words[k] === 'string')) {
            return null;
        }
        const bar = document.createElement('div');
        bar.className = 'pbx-bar';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', words.name);
        const done = barButton(DONE, '', () => end(false, true));
        done.className = 'pbx-bar__done';
        done.title = words.tip;
        done.setAttribute('aria-label', words.done);
        // ends the typing for what the editor shows next in place of the words
        const goTo = (to) => () => {
            if (on) {
                on.to = to;
                end(false, false);
            }
        };
        bar.append(barButton(LINK, words.link, goTo('link')), barButton(ICON, words.icon, goTo('icon')), done);
        // a press on it leaves the focus, and the letters an input method is putting together, in the box
        bar.addEventListener('pointerdown', (e) => e.preventDefault());
        bar.addEventListener('mousedown', (e) => e.preventDefault());
        bar.addEventListener('focusout', (e) => on?.bar === bar && leave(e));
        // Enter and Space press the button with the focus, as anywhere; no key here is the page's or the builder's
        bar.addEventListener('keydown', (e) => {
            e.stopPropagation();
            if (e.key === 'Escape' || e.key === 'Tab') {
                walk(e);
            }
        });

        return bar;
    };

    // how many letters still fit, the selected ones being replaced
    const room = () => on.max - value().length + String(document.getSelection() ?? '').length;

    const put = (text) => {
        if (on.multi) {
            text.split('\n').forEach((line, k) => {
                if (k > 0) {
                    document.execCommand('insertLineBreak');
                }
                if (line !== '') {
                    document.execCommand('insertText', false, line);
                }
            });
        } else if (text !== '') {
            document.execCommand('insertText', false, text);
        }
    };

    const keys = (e) => {
        // the page and the builder take no key typed here (an arrow turns no slider)
        e.stopPropagation();
        if (e.isComposing || e.keyCode === 229) {
            return;
        }
        if (e.key === 'Escape' || e.key === 'Tab') {
            walk(e);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (on.multi) {
                put('\n');
            } else {
                end(false, true);
            }
        }
    };

    const before = (e) => {
        const kind = e.inputType ?? '';
        if (!on.multi && (kind === 'insertParagraph' || kind === 'insertLineBreak')) {
            // the Enter of an on-screen keyboard, which names no key
            e.preventDefault();
            if (!e.isComposing) {
                end(false, true);
            }
        } else if (kind.startsWith('format') || kind === 'insertFromDrop' || (typeof e.data === 'string' && !e.isComposing && e.data.length > room())) {
            e.preventDefault();
        }
    };

    const paste = (e) => {
        e.preventDefault();
        const text = String(e.clipboardData?.getData('text/plain') ?? '').replace(/\r\n?/g, '\n');
        put((on.multi ? text : text.replace(/\s*\n\s*/g, ' ')).slice(0, Math.max(0, room())));
    };

    // a press outside ends the typing; its click then does what a click there does (the box had taken the
    // block's own button away from under the pointer)
    const outside = (e) => {
        if (on.el.contains(e.target) || on.bar?.contains(e.target)) {
            return;
        }
        const i = on.i;
        end(false, false);
        if (layer.contains(e.target)) {
            return;
        }
        const gone = new AbortController();
        const opt = { capture: true, signal: gone.signal };
        document.addEventListener('pointerdown', () => gone.abort(), opt);
        document.addEventListener('click', (c) => {
            gone.abort();
            const r = pickOf(i)?.getBoundingClientRect();
            if (!layer.contains(c.target) && c.detail > 0 && r && c.clientX >= r.left && c.clientX <= r.right && c.clientY >= r.top && c.clientY <= r.bottom) {
                press(i, c.clientX, c.clientY);
            }
        }, opt);
    };

    // the words just added to block i, drawn from field `path`: asked about as a click on them is, all of
    // them chosen once they open, so the first letter takes their place. The last line of a field of lines
    // carries its name, so a line just added is the one
    const start = (i, path) => {
        const node = wordsOf(i).findLast((n) => field(n) === path);
        const text = node ? clean(node.data) : '';
        if (on || text === '' || text.length > ASK) {
            return;
        }
        want = { ask: ++asked, i, node, text, all: true };
        send({ type: 'text', i, ask: asked, text, path, of: Math.max(1, alike(i, text).length), card: false, own: true, y: Math.round(node.parentElement.getBoundingClientRect().top) });
    };

    // the words of field `path` (of no field: that say `text`), pressed on the page before this one: pressed here
    const again = (i, path, text) => {
        const el = wordsOf(i).find((n) => (path === '' ? clean(n.data) === text : field(n) === path || figure(n.parentElement)?.dataset.pbF === path))?.parentElement;
        const r = el?.getBoundingClientRect();
        if (r && !on) {
            press(i, r.left + r.width / 2, r.top + r.height / 2, el, true);
        }
    };

    // the editor's answer: these words may be typed in. Checked again here; what cannot be opened is said
    // at once, so the editor never waits for a text box that is not there
    const edit = (d) => {
        const w = want?.ask === d.ask ? want : null;
        // a newer click goes on waiting for its own answer
        want = w ? null : want;
        const right = w && !on && w.node.isConnected && shown(w) === w.text
            && typeof d.value === 'string' && d.value.length <= CAP && clean(d.value) === w.text
            && typeof d.multi === 'boolean' && typeof d.name === 'string' && typeof d.ph === 'string'
            && (d.max === null || (Number.isInteger(d.max) && d.max > 0));
        if (!right) {
            if (Number.isInteger(d.ask)) {
                send({ type: 'done', ask: d.ask, text: '', back: true });
            }

            return;
        }
        ring.hidden = true;
        const box = w.fig ?? w.node.parentElement;
        // words beside other elements (a mark, an arrow) get a box of their own for the time
        const wrap = !w.fig && Array.from(box.childNodes).some((n) => n !== w.node && !(n.nodeType === 8 || (n.nodeType === 3 && n.data.trim() === '')));
        const el = wrap ? document.createElement('span') : box;
        const kids = Array.from(box.childNodes);
        const data = w.node.data;
        if (wrap) {
            w.node.replaceWith(el);
        }
        el.textContent = w.text;
        const line = window.getComputedStyle(el).whiteSpace === 'nowrap' ? 'pbx-type pbx-type--line' : 'pbx-type';
        const undo = [attrs(el, {
            contenteditable: 'plaintext-only', role: 'textbox', 'aria-multiline': String(d.multi), 'aria-label': d.name.slice(0, 200),
            'data-pbx-ph': d.ph.slice(0, 200), spellcheck: 'false',
            // a figure's box is hidden from a screen reader (its copy is read): not while it is typed in
            ...(w.fig ? { 'aria-hidden': 'false' } : {}),
            ...(typeof d.tip === 'string' && d.tip !== '' ? { title: d.tip.slice(0, 200) } : {}),
            style: `${el.getAttribute('style') ?? ''};--pbx-i:${layer.style.getPropertyValue('--pbx-i') || 1}`, class: `${el.getAttribute('class') ?? ''} ${line}`.trim(),
        })];
        if (el.contentEditable !== 'plaintext-only') {
            // a browser without it: any text box, with formatting refused (before, paste)
            el.setAttribute('contenteditable', 'true');
        }
        const link = el.closest('a');
        if (link) {
            undo.push(attrs(link, { draggable: 'false' }));
        }
        undo.push(...free(el));
        const off = new AbortController();
        on = {
            ask: w.ask, i: w.i, el, node: w.node, fig: w.fig, data, kids, wrap, text: w.text, last: w.text, undo, off,
            multi: d.multi, max: Math.min(Math.max(d.max ?? CAP, w.text.length), CAP), nbsp: d.value.includes('\u00a0'),
            bar: barFor(d.bar), under: d.bar?.under === true,
        };
        if (on.bar) {
            layer.append(on.bar);
        }
        pickOf(w.i)?.classList.add('pbx-pass');
        const opt = { signal: off.signal };
        el.addEventListener('keydown', keys, opt);
        el.addEventListener('beforeinput', before, opt);
        el.addEventListener('input', tell, opt);
        el.addEventListener('compositionend', () => {
            cut();
            tell();
        }, opt);
        el.addEventListener('paste', paste, opt);
        el.addEventListener('drop', (e) => e.preventDefault(), opt);
        el.addEventListener('blur', leave, opt);
        document.addEventListener('pointerdown', outside, { ...opt, capture: true });
        // a link or a question the words are in neither opens nor folds while they are typed
        document.addEventListener('click', (e) => {
            if (!layer.contains(e.target)) {
                e.preventDefault();
                e.stopPropagation();
            }
        }, { ...opt, capture: true });
        el.focus({ preventScroll: true });
        if (on && (w.all || d.all === true)) {
            document.getSelection()?.selectAllChildren(el);
            const r = el.getBoundingClientRect();
            if (r.top < 0 || r.bottom > window.innerHeight) {
                el.scrollIntoView({ block: 'center', behavior: 'instant' });
            }
        } else if (on) {
            caret(el, w.x, w.y);
        }
        placeBar();
    };

    // the words of the chosen block that can be typed in, as the editor told: a ring around them under the
    // mouse, and the pointer of a text (board 27, .pb3-ie:hover)
    const ring = document.createElement('span');
    ring.className = 'pbx-ring';
    ring.hidden = true;
    const hover = (pick, el) => {
        const fig = on || !el ? null : figure(el);
        const node = on || !el || fig || el.tagName === 'IMG' ? null : only(el);
        const text = node === null ? '' : clean(node.data);
        const same = node !== null && field(node) !== '' ? alike(list.i, text) : [];
        const yes = fig ? list.figs.includes(fig.dataset.pbF) : same.length === 1 ? list.texts.includes(text) : same.length > 1 && list.twins.has(text) && sameFields(list.twins.get(text), same.map(field));
        ring.hidden = !yes;
        layer.querySelectorAll('.pbx-text').forEach((b) => b.classList.remove('pbx-text'));
        if (!yes) {
            return;
        }
        pick.classList.add('pbx-text');
        if (!ring.isConnected) {
            layer.append(ring);
        }
        const r = (fig ?? el).getBoundingClientRect();
        Object.assign(ring.style, { left: r.left + window.scrollX + 'px', top: r.top + window.scrollY + 'px', width: r.width + 'px', height: r.height + 'px' });
    };
    let moved = null;
    layer.addEventListener('pointermove', (e) => {
        if (!moved) {
            requestAnimationFrame(() => {
                const pick = moved.pointerType === 'mouse' ? moved.target.closest?.('.pbx-pick') : null;
                hover(pick, pick && Number(pick.dataset.i) === list.i ? at(list.i, moved.clientX, moved.clientY) : null);
                moved = null;
            });
        }
        moved = e;
    }, { passive: true });

    return {
        about,
        start,
        again,
        edit,
        stop: (d) => {
            if (on && d.ask === on.ask) {
                end(false, false);
            }
        },
        texts: (d) => {
            if (Number.isInteger(d.i) && Array.isArray(d.list) && d.list.length <= 300) {
                const twins = (Array.isArray(d.twins) ? d.twins : []).filter((w) => Array.isArray(w) && typeof w[0] === 'string' && Array.isArray(w[1]) && w[1].every((p) => typeof p === 'string'));
                list = { i: d.i, texts: d.list.filter((s) => typeof s === 'string'), twins: new Map(twins), figs: Array.isArray(d.figs) ? d.figs : [] };
            }
        },
        // the page moved or changed its size
        place: placeBar,
        // the buttons were built again (their words changed): the one over the text lets it through still
        built: () => {
            if (on) {
                pickOf(on.i)?.classList.add('pbx-pass');
            }
        },
    };
}
