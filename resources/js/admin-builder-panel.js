// The right panel of the full-screen page builder (board 27:733-846), mixed into 'bsBuilder'
// (admin-builder.js): the tabs «Nội dung» / «Trình bày», kept while the member goes from block to
// block, and the list whose items are shown one at a time. Kept in the browser: changing the tab or
// opening an item asks the server nothing. Adding, moving and removing an item go through the
// editor's own methods, then the focus goes to where the member would look next.

/** Whether a phone number or an email address looks right; an empty field is right (it is not shown). */
export function reachable(kind, value) {
    const v = String(value ?? '').trim();
    if (v === '') {
        return true;
    }
    if (kind === 'email') {
        return /^(mailto:)?[^\s@]+@[^\s@]+\.[^\s@.]+$/i.test(v);
    }

    return /^(tel:)?[+\d\s().-]+$/i.test(v) && v.replace(/\D/g, '').length >= 3;
}

/**
 * Whether the focus of `doc` is on a frame whose page does not hold it. In Firefox the first focus() called while
 * the page of a frame (the preview) holds the focus only takes it away from there: this page is left with the
 * empty frame as its focus, and the next call works. The page of another site (no contentDocument) cannot be asked.
 */
export const frameEmpty = (doc) => doc?.activeElement?.contentDocument?.hasFocus() === false && doc.hasFocus();

// el.focus(), from a press on the page in the frame too
export const take = (el, options) => {
    el?.focus(options);
    if (frameEmpty(globalThis.document)) {
        el?.focus(options);
    }
};

/**
 * Whether the member put the focus elsewhere while a call was out: on none of `mine`. A button turned off or taken
 * away meanwhile leaves the focus on the page's body, which is nobody's.
 */
export const wentOn = (...mine) => {
    const a = globalThis.document?.activeElement;

    return !!a && a !== globalThis.document.body && a.isConnected !== false && !mine.includes(a);
};

// a dialog whose trap asks for the focus and loses it so ($drawn, admin-drawn-trap.js): its marked control, else the
// first one that can take it. x-trap starts by a timer of 15 ms and calls focus() by one more: the second of these
// runs after both. A dialog closed by then has no control that takes the focus
const takeBack = (el) => setTimeout(() => setTimeout(() => frameEmpty(el.ownerDocument)
    && [el.querySelector('[autofocus]'), ...el.querySelectorAll('a[href], button, input, select, textarea')].some((c) => {
        c?.focus();

        return c && c === el.ownerDocument.activeElement;
    }), 25), 25);
globalThis.bsTakeBack = takeBack;
globalThis.bsTake = take;

export const frame = () => new Promise((done) => requestAnimationFrame(() => done()));

export function panelParts() {
    // the presses on the lists' buttons not landed yet, in order: { i, list, n?, by?, gone }; gone = the
    // blocks changed place, or another version came back, since it was pressed: it is not sent
    let waiting = [];
    let last = Promise.resolve();
    // the builder itself (itemsOf). A press is run in the name of the button pressed, and Alpine finds `$wire`
    // from that button: once a redraw took the button away, a press still waiting would find no editor
    let own = null;
    // Where a change of a list puts the focus once it landed, unless the member went elsewhere since the press
    // (`at`: what had it then). The presses waiting behind it find it where this one put it (`put`)
    let put = null;
    const now = () => globalThis.document?.activeElement;
    const give = (at, el) => {
        if (el && !wentOn(at, put)) {
            put = el;
            el.focus();
        }
    };
    const wire = (me) => (own ?? me).$wire;

    return {
        inspTab: 'content',
        item: null, // the list item opened: { i, list, n }, i = its block
        sub: null, // the part pressed under a block in «Bố cục»: { i, prop }
        colOpen: null, // the column of a columns block whose list of kinds is open: { i, col }

        // a phone number or an email field: told when what it holds does not look right. While it is typed
        // the message only goes away; a value that comes from elsewhere («Hoàn tác») is judged at once.
        // A value saved with `tel:` / `mailto:` is shown bare: only the box changes, so nothing is written
        reach(kind, path) {
            const prefix = kind === 'email' ? /^\s*mailto:/i : /^\s*tel:/i;
            return {
                bad: false,

                init() {
                    const field = this.$el.querySelector('input');
                    // sent while the focus was in it, the box holds the saved form until it is left
                    field.addEventListener?.('blur', () => this.shown());
                    this.$watch(() => this.$wire.$get(path), (v) => (field === globalThis.document.activeElement ? this.typed(v) : this.told(v)));
                },

                // run by the field's x-effect. A redraw can set the saved value again with the same text,
                // which puts it back in the box and which $watch does not report; an effect runs again
                shown() {
                    this.$wire.$get(path);
                    const field = this.$el.querySelector('input');
                    this.$nextTick(() => {
                        if (field !== globalThis.document.activeElement && prefix.test(field.value)) {
                            field.value = field.value.replace(prefix, '');
                        }
                    });
                },

                told(v) {
                    this.bad = !reachable(kind, v);
                },

                typed(v) {
                    this.bad = this.bad && !reachable(kind, v);
                },
            };
        },

        // the arrow keys, Home and End on the tabs
        inspKey(e) {
            const go = { ArrowRight: 'look', ArrowLeft: 'look', Home: 'content', End: 'look' }[e.key];
            if (!go) {
                return;
            }
            e.preventDefault();
            this.inspTab = e.key.startsWith('Arrow') && this.inspTab === 'look' ? 'content' : go;
            const list = e.currentTarget;
            this.$nextTick(() => list.querySelector(`[data-pb-itab="${this.inspTab}"]`)?.focus());
        },

        // the field a click on the page or a check before publishing marks: its tab and its item
        panelAt(at) {
            this.inspTab = at?.tab === 'look' ? 'look' : 'content';
            if (at?.item) {
                this.item = at.item;
            }
        },

        // another block chosen: its lists show all their items
        itemLeft(i) {
            if (this.sub && this.sub.i !== i) {
                this.sub = null;
            }
            if (this.colOpen && this.colOpen.i !== i) {
                this.colOpen = null;
            }
            if (this.item && this.item.i !== i) {
                this.item = null;
            }
        },

        // the blocks took other places (`to` gives a block's new one, null when it is gone): the item open
        // stays with its block, and no press waits
        itemFollow(to) {
            this.colOpen = null;
            if (this.sub) {
                const i = to(this.sub.i);
                this.sub = i === null ? null : { ...this.sub, i };
            }
            if (this.item) {
                const i = to(this.item.i);
                this.item = i === null ? null : { ...this.item, i };
            }
            this.itemsForget();
        },

        // another version of the page came back: its lists show all their items, and no press waits
        itemReset() {
            this.sub = null;
            this.colOpen = null;
            this.item = null;
            this.itemsForget();
        },

        itemsForget() {
            waiting.forEach((job) => {
                job.gone = true;
            });
        },

        // the item open in this list, or -1: all are shown (also when it is gone, after «Hoàn tác»)
        itemAt(i, list) {
            const it = this.item;
            if (!it || it.i !== i || it.list !== list) {
                return -1;
            }
            const items = this.$wire?.blocks?.[i]?.props?.[list];

            return items && typeof items === 'object' && it.n >= Object.keys(items).length ? -1 : it.n;
        },

        itemOpen(i, list, n) {
            this.item = this.itemAt(i, list) === n ? null : { i, list, n };
        },

        itemsAll(i, list) {
            const n = this.itemAt(i, list);
            this.item = null;
            this.itemFocus(i, list, n, ['open']);
        },

        itemMove(i, list, n, by) {
            return this.itemTurn({ i, list, n, by }, async (job) => {
                const to = job.n + by;
                // the presses before it took the item to the end
                if (to < 0 || to >= this.itemCount(job.i, list)) {
                    return;
                }
                if (await this.itemAsk(by < 0 ? 'moveItemUp' : 'moveItemDown', job, job.n)) {
                    const from = job.n;
                    this.itemShift(job, (k) => (k === from ? to : k === to ? from : k));
                    await this.itemFocus(job.i, list, to, by < 0 ? ['up', 'down'] : ['down', 'up'], job.at);
                }
            });
        },

        itemDrop(i, list, n) {
            return this.itemTurn({ i, list, n }, async (job) => {
                if (await this.itemAsk('removeItem', job, job.n)) {
                    const from = job.n;
                    this.itemShift(job, (k) => (k === from ? null : k > from ? k - 1 : k));
                    await this.itemFocus(job.i, list, from, ['open'], job.at);
                }
            });
        },

        // a second press before the item is there adds no second one
        async itemAdd(i, list) {
            if (waiting.some((job) => job.add && job.i === i && job.list === list)) {
                return;
            }
            await this.itemTurn({ i, list, add: true }, async (job) => {
                const before = this.itemCards(job.i, list).length;
                if (!await this.itemAsk('addItem', job)) {
                    return;
                }
                await this.$nextTick();
                await frame();
                const n = this.itemCards(job.i, list).length - 1;
                if (n < before) {
                    return;
                }
                this.item = { i: job.i, list, n };
                await this.$nextTick();
                await frame();
                const card = this.itemCards(job.i, list)[n];
                const first = [...(card?.querySelectorAll('input, textarea, select, button') ?? [])].find((el) => !el.disabled && !el.closest('.pb-it') && el.getClientRects().length > 0);
                give(job.at, first);
            });
        },

        // told by the builder as it starts
        itemsOf() {
            own = this;
        },

        // one change of a list at a time, in the order they were pressed; none is dropped for being quick.
        // An undo or a change of the blocks on its way (`busy`; `pending`: also one sent by a dialog, as
        // «Chọn khối để chèn» does) lands first: only then is it known whether the press still means the same item
        itemTurn(job, run) {
            job.at = now();
            waiting.push(job);
            const turn = last.then(async () => {
                try {
                    while ((this.busy || this.pending > 0) && !job.gone) {
                        await new Promise((done) => setTimeout(done, 30));
                    }
                    // the answer may have loaded another layout, which drops the presses waiting
                    (own ?? this).track?.();
                    if (!job.gone) {
                        await run(job);
                    }
                } finally {
                    waiting = waiting.filter((other) => other !== job);
                }
            });
            // one that broke does not hold up the next
            last = turn.catch(() => {});

            return turn;
        },

        // a refused change is told by the editor as any other
        async itemAsk(method, job, ...args) {
            try {
                await wire(this)[method](job.i, job.list, ...args);

                return true;
            } catch {
                // a dialog's block that waited behind it is sent now: known before the next press goes
                await new Promise((done) => setTimeout(done, 30));

                return false;
            } finally {
                waiting = waiting.filter((other) => other !== job);
            }
        },

        // a change landed: the item open and the presses waiting on this list follow their item
        itemShift({ i, list }, to) {
            const it = this.item;
            if (it && it.i === i && it.list === list) {
                const n = to(it.n);
                this.item = n === null ? null : { ...it, n };
            }
            // the slide the page shows is the same one after it (none when it is the one removed)
            const id = list === 'slides' ? this.ids?.[i] : null;
            if (Number.isInteger(this.slideAt?.[id])) {
                const { [id]: at, ...rest } = this.slideAt;
                this.slideAt = to(at) === null ? rest : { ...rest, [id]: to(at) };
            }
            waiting.forEach((job) => {
                if (job.i === i && job.list === list && Number.isInteger(job.n)) {
                    job.n = to(job.n);
                    job.gone ||= job.n === null;
                }
            });
        },

        itemCount(i, list) {
            return Object.keys(wire(this)?.blocks?.[i]?.props?.[list] ?? {}).length;
        },

        itemCards(i, list) {
            return [...(globalThis.document?.querySelectorAll(`#pb-right [data-pb-item^="${i}.${list}."]`) ?? [])];
        },

        // the first of these buttons that can be pressed on item n (the last item when there is none so
        // far), or «Thêm mục» when the list is empty
        async itemFocus(i, list, n, which, at = now()) {
            await this.$nextTick();
            await frame();
            const cards = this.itemCards(i, list);
            const card = cards[Math.min(Math.max(n, 0), cards.length - 1)];
            const to = which.map((b) => card?.querySelector(`[data-pb-itb="${b}"]`)).find((b) => b && !b.disabled)
                ?? globalThis.document?.querySelector(`#pb-right [data-pb-item-add="${i}.${list}"]`);
            give(at, to);
        },

        // A «Bố cục cột» block (builder/columns-panel): its parts are one list, `items`, and the part chosen
        // is the item open in it. The presses wait their turn like any list's; the editor answers with the
        // part's new place
        async colFocus(selector) {
            await this.$nextTick();
            await frame();
            take(globalThis.document?.querySelector(`#pb-right ${selector}`));
        },

        colChoose(i, n) {
            this.colOpen = null;
            this.item = { i, list: 'items', n };

            return this.colFocus(`[data-pb-item="${i}.items.${n}"] [data-pb-colback]`);
        },

        colBack(i) {
            const n = this.itemAt(i, 'items');
            this.item = null;

            return this.colFocus(`[data-pb-colpart="${i}.${n}"]`);
        },

        colToggle(i, col) {
            this.colOpen = this.colOpen?.i === i && this.colOpen?.col === col ? null : { i, col };
        },

        // an empty column pressed on the page: the panel shows its kinds; at 1023px and below in its drawer
        async colKinds(i, col) {
            this.sub = null;
            this.item = null;
            this.inspTab = 'content';
            this.colOpen = { i, col };
            if (this.drawer !== 'right' && window.matchMedia('(max-width: 1023px)').matches) {
                // closed, the focus goes to the heading: the page is drawn anew in the other frame by then
                this.openDrawer('right', this.$refs.h1fo);
            }
            await this.colFocus(`[data-pb-coladd="${i}.${col}"]`);
            // the kinds stand under the button
            globalThis.document?.querySelector(`#pb-right [data-pb-col="${i}.${col}"]`)?.scrollIntoView?.({ block: 'nearest' });
        },

        // the place of a picture's part with none chosen yet, pressed on the page: that part's fields, the
        // focus on «Chọn ảnh»; at 1023px and below in the panel's drawer
        async colPicture(i, n) {
            this.sub = null;
            this.colOpen = null;
            this.inspTab = 'content';
            this.item = { i, list: 'items', n };
            if (this.drawer !== 'right' && window.matchMedia('(max-width: 1023px)').matches) {
                this.openDrawer('right', this.$refs.h1fo);
            }
            await this.colFocus(`[data-pb-item="${i}.items.${n}"] [data-picker-home] button`);
        },

        // another number of columns: the places of the parts may change, so none stays chosen and no press on
        // a part or a column of this block made after it, on what is still drawn, is sent. Of several numbers
        // pressed one after another only the last is sent: one on the way may be smaller and move parts
        async colsSet(i, cols) {
            this.colOpen = null;
            this.item = null;
            const job = { i, list: 'items', cols };
            const newer = () => waiting.filter((other) => other !== job && other.cols && other.i === job.i && !other.gone).at(-1);
            try {
                await this.itemTurn(job, async () => {
                    if (newer()) {
                        return;
                    }
                    await this.colAsk(job, 'setColumnCount', cols);
                    if (this.item?.i === job.i) {
                        this.item = null;
                    }
                    waiting.forEach((other) => {
                        other.gone ||= other.i === job.i && other.list === 'items' && !other.cols;
                    });
                });
            } finally {
                // the browser marked the number pressed: refused, lost or taken back, the block's own is marked
                // again; while a newer one is on its way, that one
                await this.$nextTick();
                const now = String(newer()?.cols ?? wire(this)?.blocks?.[job.i]?.props?.cols ?? '2');
                globalThis.document?.querySelectorAll(`#pb-right [data-pb-cols="${job.i}"] input`).forEach((el) => {
                    el.checked = el.value === now;
                });
            }
        },

        // a size, a style or a level of a part: it waits its turn, so it is written to the same part after a move
        colPick(i, n, field, value) {
            return this.itemTurn({ i, list: 'items', n }, (job) => this.colAsk(job, 'pick', field, value));
        },

        async colAsk(job, method, ...args) {
            try {
                return method === 'pick'
                    ? await wire(this).$set(`blocks.${job.i}.props.items.${job.n}.${args[0]}`, args[1])
                    : await wire(this)[method](job.i, ...args);
            } catch {
                await new Promise((done) => setTimeout(done, 30));

                return null;
            } finally {
                waiting = waiting.filter((other) => other !== job);
            }
        },

        // a second press before the part is there adds no second one
        async colAdd(i, col, kind) {
            if (waiting.some((job) => job.add && job.i === i && job.list === 'items')) {
                return;
            }
            await this.itemTurn({ i, list: 'items', add: true }, async (job) => {
                const n = await this.colAsk(job, 'addColumnPart', kind, col);
                if (!Number.isInteger(n)) {
                    return;
                }
                this.colOpen = null;
                this.item = { i: job.i, list: 'items', n };
                await this.$nextTick();
                await frame();
                const card = globalThis.document?.querySelector(`#pb-right [data-pb-item="${job.i}.items.${n}"]`);
                // a divider has no field: the way back then
                give(job.at, card?.querySelector('input, textarea, .seg button, [aria-haspopup], .block-look__actions button') ?? card?.querySelector('[data-pb-colback]'));
            });
        },

        colMove(i, n, way) {
            return this.itemTurn({ i, list: 'items', n }, async (job) => {
                const from = job.n;
                const to = await this.colAsk(job, 'moveColumnPart', from, way);
                if (!Number.isInteger(to)) {
                    return;
                }
                // up and down change two places; a part sent beside goes to the end of the list
                this.itemShift(job, way === 'up' || way === 'down'
                    ? (k) => (k === from ? to : k === to ? from : k)
                    : (k) => (k === from ? to : k > from ? k - 1 : k));
                await this.$nextTick();
                await frame();
                const card = globalThis.document?.querySelector(`#pb-right [data-pb-item="${job.i}.items.${to}"]`);
                const same = card?.querySelector(`[data-pb-colmove="${way}"]`);
                give(job.at, same && !same.disabled ? same : card?.querySelector('[data-pb-colmove]:not([disabled])') ?? card?.querySelector('[data-pb-colback]'));
            });
        },

        // «Xoá phần tử»: back to the block, on the part that took its place in the column, or «Thêm phần tử»
        colDrop(i, n) {
            return this.itemTurn({ i, list: 'items', n }, async (job) => {
                const from = job.n;
                const parts = (col) => [...(globalThis.document?.querySelectorAll(`#pb-right [data-pb-col="${col}"] [data-pb-colpart]`) ?? [])];
                const col = globalThis.document?.querySelector(`#pb-right [data-pb-colpart="${job.i}.${from}"]`)?.closest('[data-pb-col]')?.dataset.pbCol;
                const place = parts(col).findIndex((el) => el.dataset.pbColpart === `${job.i}.${from}`);
                if (!await this.itemAsk('removeItem', job, from)) {
                    return;
                }
                this.itemShift(job, (k) => (k === from ? null : k > from ? k - 1 : k));
                await this.$nextTick();
                await frame();
                const left = parts(col);
                give(job.at, left[Math.min(Math.max(place, 0), left.length - 1)] ?? globalThis.document?.querySelector(`#pb-right [data-pb-coladd="${col}"]`));
            });
        },

        // a choice that only a phone shows: the page is shown at a phone's width, and the member is told
        showPhone(text) {
            if (this.device !== 'phone') {
                this.setDevice('phone');
                this.toast = { text, tone: 'success', seq: ++this.toastSeq };
            }
        },
    };
}
