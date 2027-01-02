// The page builder's preview frame (admin.entries.builder-preview): runs only in a page that names the
// frame's nonce (<meta name="bs-pb">) inside a frame of the same origin, and speaks only to that parent,
// with the nonce in every message (the editor drops anything else). The editor cannot read the status
// of a form it sent into a frame, so a refused preview is a small page naming its code
// (<meta name="bs-pb-error">, with the seconds to wait for a 429): this passes it on as `error`.
//
// A drawn page first goes back to where the previous one was (`#pb=<block>.<pixels>` on the address
// the editor posted to: that many pixels below the top of that block, data-pb-i, or short of the first one), then says `ready`
// with how many of the editor's blocks it drew (distinct data-pb-i: every block a shared block brings
// carries its reference's place, so one reference of three blocks is one) and its height; after that
// it reports where it is scrolled to (`scroll`, at most once a frame) so the next version opens at the
// same place, and passes Escape on (the builder's own Escape steps back while the focus is in the
// page) unless the page used it: a widget that took it (defaultPrevented, seen on window after the
// page's own listeners) or the focus inside an open dialog of the page (the photo viewer, the menu).
//
// The page itself is never used here: everything in the body is inert, and a click on a link or a
// form sent is stopped before the page sees it. Over it, one layer outside the page's flow holds the
// builder's buttons, in the order of the blocks: above each block «Chèn khối vào đây» (`insert` at that
// place), then the block's own button covering it and the strip of its name above it (`select`; the page
// leaves that strip free, so the name covers no word of the page; a block drawn up over the one before
// it, as the floating figures are, has its name on that block's foot), and after the last «Thêm khối vào
// cuối trang» (`insert` at the end).
// The layer holds no words of its own: the editor sends them with the blocks' names (`init`), then
// which block is chosen (`select`), where the focus goes back to (`focus`) and how small the frame
// is drawn (`scale`: the buttons are drawn back at their real size). The buttons follow their blocks
// whenever the page may have moved them (its size, a picture loaded). Where the chosen block is seen
// goes back as `rects`: one box, the part of it in view, in the frame's own pixels (none when it is
// out of view or nothing is chosen), so the editor puts its toolbar at the block's top right.
// «Chèn khối» shows on the line the mouse is near, on the keyboard's focus and at the top and bottom of
// the chosen block; a screen whose main pointer is a finger shows them all (the stylesheet).
// A home slider of more than one slide (board 27, «Băng chuyển ảnh») gets its own arrows, a dot per
// slide and «Ảnh n/N» over it, on the layer (its own controls are hidden here, and it never turns by
// itself in this frame): a slide shown here is said as `slide` (the block and the slide's place in its
// list, data-pb-slide), and the editor's `slide` shows that slide.
// Words of the chosen block are typed in where they stand (sf-builder-type.js, loaded once a block is
// chosen): a click on them asks the editor (`text`), which answers `edit` when one of its plain-text fields
// holds them. Each text drawn from such a field names it with a mark no one sees (WordMarks): the marks are
// taken out of the page first, the names kept. A page that cannot load that part says so (`notype`).
// What can be added to the chosen block on the page (`adds`: a second button, a plan's line, a picture) is
// drawn by sf-builder-add.js, loaded when there is any; a press says the field's name (`add`), and the
// editor's `start` opens the words just added for typing.

const nonce = document.querySelector('meta[name="bs-pb"]')?.content;
const error = document.querySelector('meta[name="bs-pb-error"]');

function send(message) {
    window.parent.postMessage({ ...message, nonce }, window.location.origin);
}

if (nonce && window.parent !== window && error) {
    const retry = Number.parseInt(error.dataset.retry ?? '', 10);
    send({ type: 'error', code: Number.parseInt(error.content, 10), retry: Number.isNaN(retry) ? 0 : retry });
} else if (nonce && window.parent !== window) {
    const MARK = /\u2063([\ufe00-\ufe0f]+)\u2063/g;
    // the same in an address made from a field's words (a map's search link)
    const MARK_IN_LINK = /%E2%81%A3(?:%EF%B8%8[0-9A-F])+%E2%81%A3/gi;
    const fields = new WeakMap();
    const unmark = () => {
        const walk = document.createTreeWalker(document.documentElement, 5 /* elements and text */);
        while (walk.nextNode()) {
            const n = walk.currentNode;
            if (n.nodeType === 1) {
                for (const a of Array.from(n.attributes)) {
                    const bare = a.value.replace(MARK, '').replace(MARK_IN_LINK, '');
                    if (bare !== a.value) {
                        a.value = bare;
                    }
                }
            } else if (n.data.includes('\u2063')) {
                const found = Array.from(n.data.matchAll(MARK), (m) => m[1]);
                n.data = n.data.replace(MARK, '');
                // words of two fields in one text belong to neither
                if (found.length === 1) {
                    const half = Array.from(found[0], (c) => (c.charCodeAt(0) - 0xfe00).toString(16)).join('');
                    fields.set(n, half.replace(/../g, (h) => String.fromCharCode(Number.parseInt(h, 16))));
                }
            }
        }
    };

    const blocks = () => Array.from(document.querySelectorAll('[data-pb-i]'));
    const top = (el) => el.getBoundingClientRect().top + window.scrollY;
    const round = (v) => Math.max(0, Math.round(v));

    const goTo = (i, off) => {
        const el = document.querySelector(`[data-pb-i="${i}"]`);
        if (el) {
            window.scrollTo({ top: round(top(el) + off), behavior: 'instant' });
        }
    };
    const restore = () => {
        const at = /^#pb=(\d{1,4})\.(-?\d{1,8})$/.exec(window.location.hash);
        if (at) {
            goTo(at[1], Number(at[2]));
        }
    };

    // the editor tries a colour set on block i (`look`, null: as before): the block is drawn as the page
    // will draw it once the set is chosen (StyleProps::wrapper, the sf-section partial), and put back
    // exactly. A photo behind the block keeps its own colours, as the page does
    const SETS = ['light', 'soft', 'brand', 'dark'];
    let looked = [];
    let left = null; // puts back a block whose wrapper waits for the focus to leave it
    const paint = (el, set) => {
        const add = ['sf-s', `sf-s--sch-${set}`].filter((c) => !el.classList.contains(c));
        const drop = SETS.map((s) => `sf-s--sch-${s}`).filter((c) => c !== `sf-s--sch-${set}` && el.classList.contains(c));
        el.classList.remove(...drop);
        el.classList.add(...add);
        looked.push(() => {
            el.classList.remove(...add);
            el.classList.add(...drop);
        });
    };
    // the older `bg` values a block's view paints itself go once a set is chosen
    const bare = (root) => {
        for (const el of [root, ...root.children]) {
            for (const [name, plain] of [['sf-band--surface', 'sf-band--none'], ['sf-band--tint', 'sf-band--none'], ['sf-band--dark', 'sf-band--none'], ['about-band--surface', null], ['about-band--tint', null]]) {
                if (el.classList.contains(name)) {
                    el.classList.remove(name);
                    if (plain) {
                        el.classList.add(plain);
                    }
                    looked.push(() => {
                        if (plain) {
                            el.classList.remove(plain);
                        }
                        el.classList.add(name);
                    });
                }
            }
        }
    };
    // moveBefore, where the browser has it, keeps what a plain move loses: a scrolled rail, a running animation, the focus
    const shift = (to, el, before) => (to.moveBefore ? to.moveBefore(el, before) : to.insertBefore(el, before));
    // a block with no wrapper of its own gets the one the page will print, which takes over its place
    const wrap = (el, set) => {
        const box = document.createElement('div');
        box.className = `sf-s sf-s--sch-${set}`;
        const marks = ['data-pb-i', 'data-pb-hidden'].filter((a) => el.hasAttribute(a));
        const move = (from, to) => marks.forEach((a) => {
            to.setAttribute(a, from.getAttribute(a));
            from.removeAttribute(a);
        });
        // the room of the block's name goes with its place, or the page would creep by it (keep)
        const hand = (from, to) => {
            const own = roomed.get(from);
            if (own) {
                roomed.set(to, [to.style.marginTop, to.style.minHeight]);
                to.style.marginTop = from.style.marginTop;
                to.style.minHeight = from.style.minHeight;
                [from.style.marginTop, from.style.minHeight] = own;
                roomed.delete(from);
            }
        };
        el.before(box);
        hand(el, box);
        move(el, box);
        shift(box, el, null);
        const unwrap = () => {
            if (!box.moveBefore && box.contains(document.activeElement)) {
                // words are being typed in it: only the colours go, the box once the focus has left
                box.className = '';
                left = unwrap;
                box.addEventListener('focusout', () => setTimeout(() => {
                    if (left === unwrap) {
                        unwrap();
                        keep(strips);
                        later();
                    }
                }), { once: true });

                return;
            }
            left = null;
            move(box, el);
            hand(box, el);
            shift(box.parentNode, el, box);
            box.remove();
        };
        looked.push(unwrap);
    };
    const look = (i, set) => {
        while (looked.length > 0) {
            looked.pop()();
        }
        left?.();
        for (const el of set === null ? [] : document.querySelectorAll(`[data-pb-i="${i}"]`)) {
            if (el.hasAttribute('data-pb-empty') || el.classList.contains('sf-s--image')) {
                continue;
            }
            const has = el.classList.contains('sf-s');
            const moves = !has && !el.matches('iframe') && el.querySelector('iframe') === null && !el.contains(document.activeElement);
            // moving a map would load it again: a plain band looks the same with the classes on itself
            if (has || moves || el.matches('.sf-band, .about-band')) {
                bare(el);
                (moves ? wrap : paint)(el, set);
            }
        }
        keep(strips);
        later();
    };

    const layer = document.createElement('div');
    layer.className = 'pbx';
    // room for «Thêm khối vào cuối trang» under the last block (board 27: the box comes after the
    // blocks, it covers nothing): the footer moves down by the box's height
    const gap = document.createElement('div');
    gap.className = 'pbx-gap';
    gap.setAttribute('aria-hidden', 'true');
    gap.inert = true;
    let count = 0;
    let names = [];
    let words = { pick: '', ins: '', insAt: '', pill: '', end: '', slPrev: '', slNext: '', slGo: '', slOf: '', slGroup: '', slTip: '', off: '', offShort: '', floatOver: '', noLink: '', badLink: '' };
    let chosen = null;
    let boxes = [];
    // how much larger than drawn the page is (1 / the frame's scale): real pixels to the page's own
    let inv = 1;
    // a new page has said nothing yet: until the editor tells it which block is chosen, the editor keeps
    // the toolbar where it was (no blink, no lost focus while the page reloads); its answer to the
    // editor's `select` is always said
    let told = '[]';

    // the floating figures: the website draws them up over the block above, so their name and the editor's
    // toolbar go to their bottom edge and no strip is left above them
    const floats = (el) => el.matches('.sf-stats--floating') || el.querySelector('.sf-stats--floating') !== null;

    // The strip of each block's name has a room of its own above the block (board 27 .pb3-pick), here only:
    // the block's own margin grows by the strip, so nothing is put between two blocks and the website's own
    // rules about neighbours stay true. A block that shows nothing here is a line of its own, its name in it.
    // Written text (no name) has none. Asked again when the names, the scale or the page's width change
    let boost = 0;
    let strip = 0;
    let wide = 0;
    let named = false; // the editor sent the names
    const roomed = new Map(); // element → its own inline margin and height
    const strips = () => {
        roomed.forEach(([margin, height], el) => {
            el.style.marginTop = margin;
            el.style.minHeight = height;
        });
        roomed.clear();
        wide = window.innerWidth;
        strip = Math.max(36, 1.4 * (12 + boost)) * inv;
        const done = new Set();
        for (const el of blocks()) {
            const i = Number.parseInt(el.dataset.pbI, 10);
            const empty = el.hasAttribute('data-pb-empty');
            const r = el.getBoundingClientRect();
            if (done.has(i) || (named && typeof names[i] !== 'string') || (!empty && r.width === 0 && r.height === 0)) {
                continue;
            }
            const first = done.size === 0;
            done.add(i);
            if (!empty && floats(el)) {
                continue;
            }
            roomed.set(el, [el.style.marginTop, el.style.minHeight]);
            if (empty) {
                el.style.minHeight = Math.max(44 * inv, strip) + 'px';
                continue;
            }
            // a first block the website pulls up lies under what is above it here (the page's title, the
            // header): its name would cover their words
            const own = Math.max(first ? 0 : -Infinity, Number.parseFloat(window.getComputedStyle(el).marginTop) || 0);
            el.style.marginTop = own + strip + 'px';
            // a header drawn over the page's top
            const head = first ? document.querySelector('.site-header, .sf-header')?.getBoundingClientRect() : null;
            const over = head && head.height > 0 ? head.bottom - (el.getBoundingClientRect().top - strip) : 0;
            if (over > 0) {
                el.style.marginTop = own + strip + over + 'px';
            }
        }
    };
    // what the reader sees stays where it is while the rooms change
    const keep = (change) => {
        const el = window.scrollY > 0 ? blocks().find((b) => b.getBoundingClientRect().bottom > 0) : null;
        const was = el?.getBoundingClientRect().top;
        change();
        const by = el ? Math.round(el.getBoundingClientRect().top - was) : 0;
        if (by !== 0) {
            window.scrollTo({ top: Math.max(0, window.scrollY + by), behavior: 'instant' });
        }
    };

    // the part of the chosen block in view, said only when it changed
    const tell = () => {
        const box = chosen === null ? null : boxes[chosen] ?? null;
        let rects = [];
        if (box) {
            const top = box.y - window.scrollY;
            const left = box.x - window.scrollX;
            const from = Math.max(0, top);
            const to = Math.min(window.innerHeight, top + box.h);
            const fromX = Math.max(0, left);
            const toX = Math.min(window.innerWidth, left + box.w);
            if (to > from && toX > fromX) {
                rects = [[round(fromX), round(from), round(toX - fromX), round(to - from)]];
            }
        }
        // a floating block has the strip of its name at its bottom edge: the toolbar is told how tall, to lie above it
        const name = box?.foot ? layer.querySelector(`.pbx-pick[data-i="${chosen}"] .pbx-tag`) : null;
        const foot = box?.foot ? round(name?.getBoundingClientRect().height || strip) : 0;
        // at full size the editor's toolbar lies in the block's corner: where «Chèn khối» of the block's top
        // line is, so the two never cover each other
        let pill = null;
        if (rects.length > 0 && inv === 1) {
            const r = layer.querySelector(`.pbx-ins[data-i="${chosen}"] .pbx-pill`)?.getBoundingClientRect();
            if (r && r.width > 0 && r.bottom > 0) {
                pill = [round(Math.max(0, r.right)), round(r.bottom)];
            }
        }
        const now = JSON.stringify(rects) + (pill ?? '') + (foot ? ` foot ${foot}` : '');
        if (now !== told) {
            told = now;
            send({ type: 'rects', rects, pill, foot });
        }
    };

    // each block's box on the page, the strip of its name included: every element of its place together (a shared block of three
    // blocks is one place); a place drawn nowhere (hidden at this width) has no box. A block a later one
    // is drawn over (a band of figures pulled up over the header) ends where the first of those begins, so
    // its ring never crosses it; 44 real pixels of it, or all of a lower one, are always left to press
    const measure = () => {
        const found = new Map();
        for (const el of blocks()) {
            const i = Number.parseInt(el.dataset.pbI, 10);
            const r = el.getBoundingClientRect();
            const empty = el.hasAttribute('data-pb-empty');
            const off = el.hasAttribute('data-pb-hidden');
            if (!Number.isInteger(i) || i < 0 || i >= count || (!empty && r.width === 0 && r.height === 0)) {
                continue;
            }
            const b = { x: r.left + window.scrollX, y: r.top + window.scrollY - (!empty && roomed.has(el) ? strip : 0), r: r.right + window.scrollX, b: r.bottom + window.scrollY, empty, off };
            const was = found.get(i);
            // a place is a floating one when its first element drawn is
            found.set(i, was ? { x: Math.min(was.x, b.x), y: Math.min(was.y, b.y), r: Math.max(was.r, b.r), b: Math.max(was.b, b.b), empty: was.empty && empty, off, foot: was.foot } : { ...b, foot: !empty && floats(el) });
        }
        const width = document.documentElement.clientWidth;
        found.forEach((b) => {
            b.b = b.empty ? Math.max(b.b, b.y + 44 * inv) : b.b;
        });
        const drawn = Array.from(found.keys()).sort((a, b) => a - b);
        drawn.forEach((i, k) => {
            const b = found.get(i);
            const over = drawn.slice(k + 1).map((j) => found.get(j)).filter((n) => n.y > b.y && n.y < b.b && n.x < b.r && n.r > b.x);
            if (over.length > 0 && !b.empty) {
                b.b = Math.max(Math.min(...over.map((n) => n.y)), Math.min(b.b, b.y + strip + 44 * inv));
            }
        });

        return Array.from({ length: count }, (_, i) => {
            const b = found.get(i);

            return b ? { x: round(b.x), y: round(b.y), w: round((b.empty ? width : b.r) - (b.empty ? 0 : b.x)), h: round(b.b - b.y), empty: b.empty, off: b.off, foot: b.foot } : null;
        });
    };

    const button = (kind, i) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'pbx-' + kind;
        b.dataset.i = String(i);
        const label = document.createElement('span');
        label.className = kind === 'pick' ? 'pbx-tag' : 'pbx-pill';
        b.append(label);
        if (kind === 'pick') {
            label.setAttribute('aria-hidden', 'true');
            b.setAttribute('aria-pressed', 'false');
        }

        return b;
    };

    // the slider of block i (one of more than one slide), its slides and the one shown
    const sliderOf = (i) => {
        const root = Array.from(document.querySelectorAll('[data-sf-slider]')).find((el) => el.closest('[data-pb-i]')?.dataset.pbI === String(i)) ?? null;
        const slides = root ? Array.from(root.querySelectorAll('[data-pb-slide]')) : [];

        return root && slides.length > 1 ? { root, slides, at: Math.max(0, slides.findIndex((el) => el.classList.contains('is-active'))) } : null;
    };
    const say = (text, n, total) => text.replace(':n', () => String(n)).replace(':total', () => String(total));
    // the slider's own control shows slide k (sf-slider.js moves it), then the layer says which
    const showSlide = (i, k) => {
        const s = sliderOf(i);
        if (!s) {
            return null;
        }
        const to = ((k % s.slides.length) + s.slides.length) % s.slides.length;
        s.root.querySelector(`[data-sf-dot="${to}"]`)?.click();
        paintSlider(i);
        add?.paint();

        return Number.parseInt(s.slides[to].dataset.pbSlide, 10);
    };
    const paintSlider = (i) => {
        const box = layer.querySelector(`.pbx-sl[data-i="${i}"]`);
        const s = sliderOf(i);
        if (!box || !s) {
            return;
        }
        const total = s.slides.length;
        box.querySelector('.pbx-sl-count').textContent = say(words.slOf, s.at + 1, total);
        box.querySelector('.pbx-sl-dots').title = say(words.slTip, s.at + 1, total);
        box.querySelectorAll('.pbx-sl-dot').forEach((dot, k) => dot.setAttribute('aria-current', k === s.at ? 'true' : 'false'));
    };
    const sliderControls = (i) => {
        const s = sliderOf(i);
        if (!s) {
            return null;
        }
        const total = s.slides.length;
        const box = document.createElement('div');
        box.className = 'pbx-sl';
        box.dataset.i = String(i);
        const go = (k) => {
            const n = showSlide(i, k);
            if (Number.isInteger(n)) {
                send({ type: 'slide', i, n });
            }
        };
        const arrow = (dir, label) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'pbx-sl-arr pbx-sl-' + dir;
            b.setAttribute('aria-label', label);
            b.title = label;
            b.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' + (dir === 'prev' ? 'M15 19l-7-7 7-7' : 'M9 5l7 7-7 7') + '"/></svg>';
            b.addEventListener('click', () => go((sliderOf(i)?.at ?? 0) + (dir === 'prev' ? -1 : 1)));

            return b;
        };
        const count = document.createElement('span');
        count.className = 'pbx-sl-count';
        count.setAttribute('aria-live', 'polite');
        const dots = document.createElement('div');
        dots.className = 'pbx-sl-dots';
        dots.setAttribute('role', 'group');
        dots.setAttribute('aria-label', words.slGroup);
        for (let k = 0; k < total; k++) {
            const d = document.createElement('button');
            d.type = 'button';
            d.className = 'pbx-sl-dot';
            const label = say(words.slGo, k + 1, total);
            d.setAttribute('aria-label', label);
            d.title = label;
            d.append(document.createElement('span'));
            d.addEventListener('click', () => go(k));
            dots.append(d);
        }
        box.append(arrow('prev', words.slPrev), arrow('next', words.slNext), count, dots);

        return box;
    };

    // the buttons for the names the editor sent: «Chèn khối vào đây» and the block's own button for
    // each block it can be chosen in (written text, a null name, has none), then the end
    const build = () => {
        // but the bar over typed words, which may have the focus (sf-builder-type.js)
        Array.from(layer.children).forEach((el) => el.classList.contains('pbx-bar') || el.remove());
        for (let i = 0; i < count; i++) {
            const ins = button('ins', i);
            // the pill says «Chèn khối»; its tip and its name say where (board 27:570)
            ins.lastChild.textContent = words.pill || words.ins;
            ins.title = words.ins;
            // read aloud with the block it goes before, so each place has a name of its own
            // (a function as the replacement: a `$` in a name stays as typed)
            ins.setAttribute('aria-label', typeof names[i] === 'string' && words.insAt ? words.insAt.replace(':name', () => names[i]) : words.ins);
            layer.append(ins);
            if (typeof names[i] === 'string') {
                const pick = button('pick', i);
                pick.firstChild.textContent = names[i];
                pick.setAttribute('aria-label', words.pick.replace(':name', () => names[i]));
                layer.append(pick);
                const sl = sliderControls(i);
                if (sl) {
                    layer.append(sl);
                    paintSlider(i);
                }
            }
        }
        const end = button('ins', count);
        end.classList.add('pbx-end');
        end.lastChild.textContent = words.end;
        layer.append(end);
        place();
        type?.built();
        add?.paint();
    };

    // «Chèn khối» at the top of the chosen block, and at its bottom (the next line drawn), stay shown
    const marks = () => {
        const lines = Array.from(layer.children).filter((el) => el.classList.contains('pbx-ins') && !el.hidden);
        const at = chosen === null ? -1 : lines.findIndex((el) => Number(el.dataset.i) === chosen);
        lines.forEach((el, k) => el.classList.toggle('is-on', at >= 0 && (k === at || k === at + 1)));
    };
    // the line the mouse is near (within the height of its pill): the lines themselves take no pointer, so
    // a finger never presses one that is not shown. Asked again when the page moves under a still mouse
    let mouse = null;
    const near = () => {
        const y = mouse ? mouse.clientY + window.scrollY : null;
        const x = mouse ? mouse.clientX + window.scrollX : 0;
        let best = null;
        let far = 20 * inv;
        for (const el of layer.children) {
            if (y === null || !el.classList.contains('pbx-ins') || el.classList.contains('pbx-end') || el.hidden) {
                continue;
            }
            const box = boxes[Number(el.dataset.i)];
            const off = box && x >= box.x && x <= box.x + box.w ? Math.abs(box.y - y) : Infinity;
            if (off <= far) {
                best = el;
                far = off;
            }
        }
        for (const el of layer.children) {
            if (el.classList.contains('is-near') !== (el === best)) {
                el.classList.toggle('is-near', el === best);
            }
        }
    };

    // a block hidden from visitors: veiled and striped, with a pill saying so, its own button still
    // choosing it; its button's name says it too
    const hush = (pick, off) => {
        const tag = pick.querySelector('.pbx-off');
        if (off === (tag !== null)) {
            return;
        }
        pick.classList.toggle('pbx-pick--off', off);
        const name = words.pick.replace(':name', () => names[Number(pick.dataset.i)] ?? '');
        pick.setAttribute('aria-label', off ? name + ' · ' + words.off : name);
        if (!off) {
            tag.remove();

            return;
        }
        const pill = document.createElement('span');
        pill.className = 'pbx-off';
        pill.setAttribute('aria-hidden', 'true');
        const long = document.createElement('span');
        long.textContent = words.off;
        pill.append(long);
        pill.dataset.short = words.offShort || words.off; // what a phone-wide page shows instead
        pick.append(pill);
    };

    // a floating block: its name at its bottom edge, saying it lies over the block above (board 27)
    const lift = (pick, foot) => {
        pick.classList.toggle('pbx-pick--foot', foot);
        const tag = pick.querySelector('.pbx-float');
        if (foot === (tag !== null) || words.floatOver === '') {
            return;
        }
        if (!foot) {
            tag.remove();

            return;
        }
        const note = document.createElement('span');
        note.className = 'pbx-float';
        note.textContent = '· ' + words.floatOver;
        pick.firstChild.append(note);
    };

    // Which buttons and words lead somewhere: on the block chosen or under the mouse each link has a small chain at its
    // corner; a button with no link yet (ButtonLink::UNSET), or whose link does not open (CLOSED), which visitors do not see, always says so. They hang on the
    // block's own button, take no pointer and are no words of its name. Links inside written text look like links already
    const links = () => {
        // all is measured before anything is written: the page is laid out once, however many links it has
        const wide = document.documentElement.clientWidth;
        // from where to where a part of the page is seen: a row that scrolls sideways hides the cards past its edges
        const edges = new Map([[document.body, [0, wide]]]);
        const seenIn = (el) => {
            if (!el) {
                return [0, wide];
            }
            if (!edges.has(el)) {
                const [from, to] = seenIn(el.parentElement);
                const r = ['auto', 'scroll', 'hidden', 'clip'].includes(window.getComputedStyle(el).overflowX) ? el.getBoundingClientRect() : null;
                edges.set(el, r ? [Math.max(from, r.left), Math.min(to, r.right)] : [from, to]);
            }

            return edges.get(el);
        };
        const all = Array.from(layer.querySelectorAll('.pbx-pick'), (pick) => {
            const box = boxes[Number(pick.dataset.i)];
            const found = [];
            const seen = new Map();
            for (const a of box ? document.querySelectorAll(`[data-pb-i="${pick.dataset.i}"] a[href]`) : []) {
                const said = { '#pb-nolink': words.noLink, '#pb-badlink': words.badLink }[a.getAttribute('href')] ?? null;
                const r = a.getBoundingClientRect();
                if (r.width === 0 || r.height === 0 || a.closest('.sf-prose, .richtext, .about__text, [data-pb-slide]:not(.is-active)')) {
                    continue;
                }
                const [from, to] = seenIn(a.parentElement);
                if (Math.min(r.right, to) - Math.max(r.left, from) <= 0) {
                    continue;
                }
                // a card whose picture and title lead to one place has one chain
                const card = a.closest('li, article');
                if (card && said === null) {
                    const led = seen.get(card) ?? new Set();
                    if (led.has(a.href)) {
                        continue;
                    }
                    seen.set(card, led.add(a.href));
                }
                const right = Math.min(r.right, to, wide - 4 * inv) + window.scrollX;
                found.push({ said, right, left: round(right - box.x) + 'px', top: round(r.top + window.scrollY - box.y) + 'px' });
            }

            return [pick, found];
        });
        const told = [];
        for (const [pick, found] of all) {
            const made = Array.from(pick.querySelectorAll('.pbx-link'));
            found.forEach(({ said, right, left, top }, n) => {
                const mark = made[n] ?? pick.appendChild(document.createElement('span'));
                mark.className = 'pbx-link' + (said === null ? '' : ' pbx-link--none');
                mark.setAttribute('aria-hidden', 'true');
                mark.textContent = said ?? '';
                Object.assign(mark.style, { left, top });
                if (said !== null) {
                    told.push([mark, right, parseFloat(left)]);
                }
            });
            made.slice(found.length).forEach((el) => el.remove());
        }
        // the words end at the button's right edge: where the frame is drawn small they would begin left of the page
        const over = told.map(([mark, right]) => 4 * inv - (right + 8 - mark.offsetWidth * inv - window.scrollX));
        told.forEach(([mark, , left], n) => over[n] > 0 && (mark.style.left = round(left + over[n]) + 'px'));
    };

    let queued = false;
    // the part that adds on the page (sf-builder-add.js), once the editor offered something to add
    let add = null;
    let addWait = null;
    let adds = null;
    const place = () => {
        queued = false;
        boxes = measure();
        let last = 0;
        for (const el of layer.children) {
            const i = Number(el.dataset.i);
            const box = boxes[i] ?? null;
            if (el.classList.contains('pbx-ring') || el.classList.contains('pbx-add') || el.classList.contains('pbx-bar')) {
                continue;
            }
            if (el.classList.contains('pbx-end')) {
                el.style.top = (gap.isConnected ? round(gap.getBoundingClientRect().top + window.scrollY) : last) + 'px';
                el.style.left = '0px';
                el.style.width = document.documentElement.clientWidth + 'px';
                continue;
            }
            el.hidden = box === null;
            if (box === null) {
                continue;
            }
            if (el.classList.contains('pbx-sl')) {
                // over the slider itself, which may be narrower than its block
                const r = sliderOf(i)?.root.getBoundingClientRect();
                el.hidden = !r || r.width === 0;
                if (r) {
                    el.style.left = round(r.left + window.scrollX) + 'px';
                    el.style.top = round(r.top + window.scrollY) + 'px';
                    el.style.width = round(r.width) + 'px';
                    el.style.height = round(r.height) + 'px';
                }
                continue;
            }
            last = Math.max(last, box.y + box.h);
            el.style.left = box.x + 'px';
            el.style.width = box.w + 'px';
            el.style.top = box.y + 'px';
            if (el.classList.contains('pbx-pick')) {
                el.style.height = box.h + 'px';
                el.classList.toggle('pbx-pick--empty', box.empty);
                hush(el, box.off);
                lift(el, box.foot);
            }
        }
        marks();
        near();
        links();
        add?.place();
        type?.place();
        tell();
    };

    const later = () => {
        if (!queued) {
            queued = true;
            requestAnimationFrame(place);
        }
    };

    const choose = (i, show, over = 0) => {
        chosen = i;
        if (i !== null) {
            typeLoad();
        }
        for (const el of layer.children) {
            if (el.classList.contains('pbx-pick')) {
                el.setAttribute('aria-pressed', Number(el.dataset.i) === i ? 'true' : 'false');
            }
        }
        marks();
        const box = i === null ? null : boxes[i];
        if (show && box) {
            // its top edge in view, below the editor's toolbar where that lies over the page's top (`over`)
            const room = 24 + over * inv;
            if (box.y < window.scrollY + Math.min(room, box.y) || box.y > window.scrollY + window.innerHeight - Math.max(40, room)) {
                window.scrollTo({ top: Math.max(0, box.y - room), behavior: 'instant' });
            }
        }
        tell();
    };

    const ready = () => {
        unmark();
        // how small the frame is drawn, before the editor says it: the page is not moved again as it comes on
        const drawn = window.frameElement?.getBoundingClientRect().width / window.innerWidth;
        inv = drawn > 0 && drawn < 0.99 ? 1 / drawn : 1;
        strips();
        restore();
        count = new Set(blocks().map((el) => el.dataset.pbI)).size;
        for (const el of document.body.children) {
            el.inert = true;
        }
        // after the last block, at the level of the first one (a shared block's own wrapper is passed)
        const all = blocks();
        let tail = all.at(-1) ?? null;
        while (tail && tail.parentElement && !tail.parentElement.contains(all[0])) {
            tail = tail.parentElement;
        }
        tail?.after(gap);
        document.body.append(layer);
        send({ type: 'ready', n: count, height: Math.round(document.documentElement.scrollHeight) });
        let where = false;
        window.addEventListener('scroll', () => {
            if (!where) {
                where = true;
                requestAnimationFrame(() => {
                    where = false;
                    scrolled();
                    near();
                    tell();
                });
            }
        }, { passive: true });
        if (typeof ResizeObserver === 'function') {
            const ro = new ResizeObserver(later);
            ro.observe(document.body);
            blocks().forEach((el) => ro.observe(el));
        }
        window.addEventListener('resize', () => {
            if (window.innerWidth !== wide) {
                keep(strips);
            }
            later();
        });
        // a block that rises into place as it is scrolled to (sf-in-rise) changes no size: its end is told here
        document.addEventListener('animationend', later);
        const follow = (e) => {
            mouse = e.type === 'pointermove' && e.pointerType === 'mouse' ? e : null;
            near();
        };
        window.addEventListener('pointermove', follow, { passive: true });
        document.documentElement.addEventListener('pointerleave', follow);
        // what the page adds to the body later (a widget's popup) is inert as well
        new MutationObserver((list) => {
            for (const m of list) {
                m.addedNodes.forEach((n) => {
                    if (n !== layer && n instanceof HTMLElement) {
                        n.inert = true;
                    }
                });
            }
        }).observe(document.body, { childList: true });
    };

    const scrolled = () => {
        const y = window.scrollY;
        let i = -1;
        let off;
        // (above the first block, where the page's own header is: that many pixels short of it)
        for (const el of blocks()) {
            const t = top(el);
            if (i >= 0 && t > y + 0.5) {
                break;
            }
            i = Number(el.dataset.pbI);
            off = Math.round(y - t);
        }
        send({ type: 'scroll', i, off }); // (the editor drops the -1 of a page without blocks)
    };

    // what lies under the pointer in block i, for the editor to find the field that holds it (board
    // 27): the smallest element of the block there with words or a picture, read from its box (the
    // page is inert under the layer, so nothing is hit-tested): its words (at most 300 characters)
    // or the picture's file name. Of boxes of one size, one within the other (a card with nothing but
    // its title), the inner one: it is what holds the words. The slides of a slider lie over each other: only the
    // one shown counts
    const at = (i, x, y) => {
        let best = null;
        let area = Infinity;
        for (const root of document.querySelectorAll(`[data-pb-i="${i}"]`)) {
            for (const el of [root, ...root.querySelectorAll('*')]) {
                if (el.closest('[data-pb-slide]:not(.is-active)')) {
                    continue;
                }
                const r = el.getBoundingClientRect();
                const a = r.width * r.height;
                if (a > 0 && (a < area || (a === area && best.contains(el))) && x >= r.left && x <= r.right && y >= r.top && y <= r.bottom
                    && (el.tagName === 'IMG' || el.textContent.trim() !== '')) {
                    best = el;
                    area = a;
                }
            }
        }

        // an ornament of a button or a link (an arrow, hidden from screen readers) is no words of its own
        const link = best?.closest('a, button');

        return link && best !== link && link.contains(best.closest('[aria-hidden="true"]')) ? link : best;
    };
    // the words a reader of the page sees on a button or a link: without its ornaments, nor what only a
    // screen reader says
    const plain = (el) => {
        const own = el.matches('a, button') ? el.cloneNode(true) : el;
        if (own !== el) {
            own.querySelectorAll('[aria-hidden="true"], .sr-only').forEach((x) => x.remove());
        }

        return own.textContent.replace(/\s+/g, ' ').trim() || el.textContent.replace(/\s+/g, ' ').trim();
    };
    const under = (best) => {
        if (!best) {
            return null;
        }
        if (best.tagName === 'IMG') {
            return { text: '', img: (best.currentSrc || best.src || '').split(/[?#]/)[0].split('/').pop().slice(0, 200) };
        }

        return { text: plain(best).slice(0, 300), img: '' };
    };

    // a pointer's click on block i says what was under it as well; on words or a card of the block already
    // chosen it asks to type there (`text`) instead of choosing it again
    // Just after this page took the place of another one (`soon`) a press may be aimed at what stood there before: it
    // only chooses a block, never opens anything. One carried over from the page before (`own`) knew its aim
    const spoken = (el) => Array.from(el?.childNodes ?? []).some((c) => c.nodeType === 3 && c.data.trim() !== '');
    let presses = 0;
    let soon = false;
    const press = (i, x, y, el = at(i, x, y), own = false) => {
        const held = soon && !own;
        if (held && i === chosen) {
            return;
        }
        const n = ++presses;
        if (i === chosen && el && !type && !typeGone) {
            // the part that types is still on its way: the last press goes on once it is here
            typeLoad().then(() => {
                if (n === presses && i === chosen) {
                    press(i, x, y, el, own);
                }
            });

            return;
        }
        const hint = under(el);
        if (i === chosen && typeGone && spoken(el)) {
            // words of the chosen block that cannot be typed in here: the block stays chosen, their field is marked
            send({ type: 'text', i, ask: n, text: '', path: '', of: 0, card: false, y: 0, hint });

            return;
        }
        // the block's formatted text (themes' about, richtext and richtext_html views): written in the panel's area
        const area = !held && !!el?.closest?.('.about__text, .about__signature, .richtext > :not(h2), .sf-prose:not(.sf-prose--article)');
        const say = i === chosen && el ? type?.about(i, el, x, y) : null;
        // the block itself or a box between its parts, and not words, a picture, a button or a field: a press there lets a chosen block go
        const on = (part) => {
            const r = part.getBoundingClientRect();

            return x >= r.left && x <= r.right && y >= r.top && y <= r.bottom;
        };
        const bare = !!el && !area && el.tagName !== 'IMG' && !el.closest('a, button, select, textarea') && (el.matches('[data-pb-i]') || !spoken(el))
            && !Array.from(el.querySelectorAll('input, select, textarea, iframe, video[controls]')).some(on);
        send({ ...(say?.text || say?.card ? { type: 'text', i, ...say } : { type: 'select', i, kb: false, ...(bare && { bare }) }), ...(hint && { hint }), ...(area && { area }) });
    };
    // the part that types on the page, loaded once: `type` when it is here; where it cannot be loaded a click
    // on words chooses the block, or keeps it chosen, and marks its field; the editor is told once
    let type = null;
    let typeGone = false;
    let typeWait = null;
    let texts = null;
    const typeLoad = () => {
        typeWait ??= import('./sf-builder-type.js').then(({ typing }) => {
            type = typing({ layer, send, press, at, field: (n) => fields.get(n) ?? '' });
            if (texts) {
                type.texts(texts);
            }
        }).catch(() => {
            typeGone = true;
            send({ type: 'notype' });
        });

        return typeWait;
    };
    layer.addEventListener('click', (e) => {
        const b = e.target.closest('button');
        // a slider's own arrows and dots answer by themselves (sliderControls)
        // and so do the ones that add (sf-builder-add.js) and the bar over typed words (sf-builder-type.js)
        if (!b || !layer.contains(b) || b.closest('.pbx-sl, .pbx-add, .pbx-bar')) {
            return;
        }
        const i = Number(b.dataset.i);
        if (b.classList.contains('pbx-pick')) {
            // a click from the keyboard (Enter, Space) has no pointer detail: the editor moves the focus on
            if (e.detail > 0) {
                press(i, e.clientX, e.clientY);
            } else {
                send({ type: 'select', i, kb: true });
            }
        } else {
            send({ type: 'insert', at: i });
        }
    });

    window.addEventListener('message', (e) => {
        const d = e.data;
        if (e.source !== window.parent || e.origin !== window.location.origin || !d || typeof d !== 'object' || d.nonce !== nonce) {
            return;
        }
        const whole = (v) => Number.isInteger(v) && v >= 0 && v < count;
        if (d.type === 'init' && Array.isArray(d.names) && d.names.length <= 100 && d.say && typeof d.say === 'object') {
            // the editor's list is the one that counts: a block that draws nothing here has no box
            count = d.names.length;
            names = d.names.map((n) => (typeof n === 'string' ? n.slice(0, 200) : null));
            words = Object.fromEntries(Object.keys(words).map((k) => [k, String(d.say[k] ?? '')]));
            boost = Number.isInteger(d.boost) && d.boost >= 0 && d.boost <= 16 ? d.boost : 0;
            layer.style.setProperty('--pbx-b', boost + 'px');
            named = true;
            keep(strips);
            build();
            choose(chosen, false);
        } else if (d.type === 'select' && (d.i === null || whole(d.i))) {
            // the editor asked: it always hears where the block is seen, nothing included (a new page)
            told = '';
            choose(d.i, d.show === true, Number.isInteger(d.over) && d.over >= 0 ? Math.min(300, d.over) : 0);
        } else if (d.type === 'look' && whole(d.i) && (d.set === null || SETS.includes(d.set))) {
            look(d.i, d.set);
        } else if (d.type === 'focus' && Number.isInteger(d.i) && d.i >= 0 && d.i <= count) {
            // back to a block's own button, to one put on its page (`path`), or to «Chèn khối vào đây» at that place (`ins`)
            const go = () => {
                const own = Array.from(layer.querySelectorAll('.pbx-add')).find((b) => b.dataset.path === d.path && b.dataset.i === String(d.i) && !b.hidden);
                const to = own ?? layer.querySelector(`.${d.ins === true ? 'pbx-ins' : 'pbx-pick'}[data-i="${d.i}"]`);
                if (to && !to.hidden) {
                    to.focus();
                }
            };
            // the buttons put on the page may still be on their way there
            typeof d.path === 'string' && addWait ? addWait.then(go) : go();
        } else if (d.type === 'slide' && whole(d.i) && Number.isInteger(d.n) && d.n >= 0) {
            // the editor chose slide n of block i's list: shown here, if the page draws it
            const s = sliderOf(d.i);
            const k = s ? s.slides.findIndex((el) => el.dataset.pbSlide === String(d.n)) : -1;
            if (k >= 0 && k !== s.at) {
                showSlide(d.i, k);
            }
        } else if (d.type === 'scale' && typeof d.s === 'number' && d.s > 0 && d.s <= 1) {
            inv = 1 / d.s;
            layer.style.setProperty('--pbx-i', String(inv));
            gap.style.setProperty('--pbx-i', String(inv));
            keep(strips);
            later();
        } else if (d.type === 'edit') {
            type?.edit(d);
        } else if ((d.type === 'start' || d.type === 'again') && whole(d.i)) {
            // words the editor put on the page, or ones pressed on the page before this one: pressed here
            const n = presses; // (unless another press came first)
            typeLoad().then(() => n === presses && type?.[d.type](d.i, d.path, d.text));
        } else if (d.type === 'scroll' && (d.off >= 0 || d.i === 0)) {
            // the page before this one was scrolled while this one was drawn
            goTo(d.i, d.off);
        } else if (d.type === 'adds' && Number.isInteger(d.i) && Array.isArray(d.list)) {
            adds = d;
            if (d.list.length > 0) {
                // a page that cannot load it shows no such button: the right panel has every field
                addWait ??= import('./sf-builder-add.js').then(({ adding }) => {
                    add = adding({ layer, send, field: (n) => fields.get(n) ?? '', inv: () => inv });
                }).catch(() => {});
            }
            addWait?.then(() => add?.set(adds));
        } else if (d.type === 'stop') {
            type?.stop(d);
        } else if (d.type === 'texts') {
            texts = d;
            type?.texts(d);
        }
    });

    // the page is never used: no link followed, no form sent (inert already keeps the pointer off it)
    // It is on screen a moment before the editor's `init` builds its buttons: a press begun by then is made on the
    // button that has come under it, once the page is where the editor told it to go (`scroll`, right after)
    let early = false;
    window.addEventListener('pointerdown', (e) => {
        early = !named;
        soon = !!window.parent.pbJustShown?.(e);
        if (soon) {
            setTimeout(() => (soon = false), 1000); // this press is over by then: a later click may come without one
        } else {
            presses++; // one held back does not take the place of the one carried over
        }
        send({ type: 'down' }); // the editor puts no other page under a press that has begun
    }, true);
    document.addEventListener('click', (e) => {
        if (!layer.contains(e.target)) {
            if (e.target.closest?.('a[href], area[href]')) {
                e.preventDefault();
            }
            if (early) {
                early = false;
                setTimeout(() => document.elementFromPoint(e.clientX, e.clientY)?.closest('.pbx button')?.dispatchEvent(new MouseEvent('click', e)), 50);
            }
        } else if (soon && e.detail > 0 && !e.target.closest('.pbx-pick')) {
            e.stopPropagation(); // what adds, inserts or shows a slide: not that soon (press)
        }
    }, true);
    document.addEventListener('submit', (e) => e.preventDefault(), true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready, { once: true });
    } else {
        ready();
    }

    // Who presses a block once and goes on typing means words, not the builder: from a letter on a block's button
    // until RUN ms after the last key, Space and Enter press nothing there, and Backspace and Delete remove nothing.
    // Space presses a button as it comes up, in one browser even when its way down was stopped.
    // The end of the run is kept on the editor's window: the page that takes the place of this one in the middle of
    // it goes on with it (each page counts its own time from its own start)
    const RUN = 1000;
    let held = false;
    const typed = (e) => performance.timeOrigin + e.timeStamp;
    const running = (e) => e.target.closest?.('.pbx-pick') && typed(e) < window.parent.pbRun;
    window.addEventListener('keyup', (e) => {
        if (e.key === ' ' && (held || running(e))) {
            held = false;
            e.preventDefault();
        }
    });

    // the builder's keys work with the focus on the page too: Ctrl/⌘ + Z, Y and D go up as they are;
    // Delete or Backspace only on a block's own button, naming it (the page itself takes no typing)
    window.addEventListener('keydown', (e) => {
        if (e.defaultPrevented) {
            return;
        }
        // Tab: the focus moves on in the page, a press waiting in the editor is given up
        if (e.key === 'Tab' || (e.key === 'Escape' && !e.target.closest?.('dialog[open],[role="dialog"]:not([hidden])'))) {
            send({ type: 'key', key: e.key });

            return;
        }
        const k = e.key?.length === 1 ? e.key.toLowerCase() : e.key;
        // a field of the page keeps its own Ctrl+Z
        const typing = e.target.closest?.('input,textarea,select') || e.target.isContentEditable;
        // a key held down repeats: a copy or a delete goes once, not onto every block that takes the place
        const mod = e.ctrlKey || e.metaKey;
        if (!typing && mod && !e.altKey && ['z', 'y', 'd'].includes(k)) {
            e.preventDefault();
            if (!(k === 'd' && e.repeat)) {
                send({ type: 'key', key: k, shift: e.shiftKey, repeat: e.repeat });
            }
        } else if (!mod && !e.altKey && e.target.closest?.('.pbx-pick')) {
            const drop = k === 'Delete' || k === 'Backspace';
            const mine = drop || k === ' ' || k === 'Enter';
            const run = running(e); // words are being typed
            // (229: a letter an input method is putting together)
            if (mine ? run : k.length === 1 || e.keyCode === 229) {
                window.parent.pbRun = typed(e) + RUN;
            }
            if (k === ' ') {
                held = run;
            }
            if (run ? mine : drop && !e.shiftKey) {
                e.preventDefault();
                if (!run && !e.repeat) {
                    send({ type: 'key', key: k, i: Number(e.target.dataset.i) });
                }
            }
        }
    });
}
