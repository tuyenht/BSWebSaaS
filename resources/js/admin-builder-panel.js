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

const frame = () => new Promise((done) => requestAnimationFrame(() => done()));

export function panelParts() {
    return {
        inspTab: 'content',
        item: null, // the list item opened: { i, list, n }, i = its block
        itemBusy: false,

        reachable,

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
            if (this.item && this.item.i !== i) {
                this.item = null;
            }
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

        async itemMove(i, list, n, by) {
            const open = this.itemAt(i, list) === n;
            if (await this.itemAsk(by < 0 ? 'moveItemUp' : 'moveItemDown', i, list, n)) {
                if (open) {
                    this.item = { i, list, n: n + by };
                }
                await this.itemFocus(i, list, n + by, by < 0 ? ['up', 'down'] : ['down', 'up']);
            }
        },

        async itemDrop(i, list, n) {
            if (await this.itemAsk('removeItem', i, list, n)) {
                this.item = null;
                await this.itemFocus(i, list, n, ['open']);
            }
        },

        async itemAdd(i, list) {
            const before = this.itemCards(i, list).length;
            if (await this.itemAsk('addItem', i, list)) {
                await this.$nextTick();
                await frame();
                const n = this.itemCards(i, list).length - 1;
                if (n < before) {
                    return;
                }
                this.item = { i, list, n };
                await this.$nextTick();
                await frame();
                const card = this.itemCards(i, list)[n];
                const first = [...(card?.querySelectorAll('input, textarea, select, button') ?? [])].find((el) => !el.disabled && !el.closest('.pb-it') && el.getClientRects().length > 0);
                first?.focus();
            }
        },

        // one change of a list at a time; a refused one is told by the editor as any other
        async itemAsk(method, ...args) {
            if (this.itemBusy) {
                return false;
            }
            this.itemBusy = true;
            try {
                await this.$wire[method](...args);

                return true;
            } catch {
                return false;
            } finally {
                this.itemBusy = false;
            }
        },

        itemCards(i, list) {
            return [...(globalThis.document?.querySelectorAll(`#pb-right [data-pb-item^="${i}.${list}."]`) ?? [])];
        },

        // the first of these buttons that can be pressed on item n (the last item when there is none so
        // far), or «Thêm mục» when the list is empty
        async itemFocus(i, list, n, which) {
            await this.$nextTick();
            await frame();
            const cards = this.itemCards(i, list);
            const card = cards[Math.min(Math.max(n, 0), cards.length - 1)];
            const to = which.map((b) => card?.querySelector(`[data-pb-itb="${b}"]`)).find((b) => b && !b.disabled)
                ?? globalThis.document?.querySelector(`#pb-right [data-pb-item-add="${i}.${list}"]`);
            to?.focus();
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
