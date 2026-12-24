// Adding on the page itself (board 27, .pb3-addbtn and .pb3-bgchip), the editor's half: which buttons the
// chosen block gets on its page («Thêm nút», «Thêm nút phụ», «Thêm hạng mục», an empty picture's place,
// «Đổi ảnh nền») and what a press does. The page only names a block and a field: a press counts when that
// field is one of the buttons offered for the block as it is now, so no address the page makes up is written.
// A press writes the block's own fields as their inputs in the right panel do, sent once: one step of
// «Hoàn tác»; a picture is chosen with the panel's own button, in the same library.

const blank = (v) => String(v ?? '').trim() === '';
const lines = (v) => String(v ?? '').split(/\r\n?|\n/).map((s) => s.trim()).filter((s) => s !== '');
const list = (v) => (Array.isArray(v) ? v : []);

/** A message of the page about a press: a block of the page and a field's name (trusted() checked who sent it). */
export const addShape = (d, blocks) => Number.isInteger(d.i) && d.i >= 0 && d.i < blocks && typeof d.path === 'string' && /^[a-z0-9_]+(\.\d{1,3}\.[a-z0-9_]+)?$/.test(d.path) && d.path.length <= 100;

/**
 * The buttons of one block, by its type and values: { path, kind, text }. `kind`: `btn` (a button with no
 * words), `line` (after the last line of a list), `pic` (an empty picture's place), `bg` (a banner's
 * picture). `texts` names the type's plain-text fields, `max` the most lines a plan shows.
 */
export function addsOf(type, props, texts, { say, max, pics }) {
    const out = [];
    const btn = (path, field, v, text) => {
        if (texts.includes(field) && blank(v)) {
            out.push({ path, kind: 'btn', text });
        }
    };
    const pic = (kind, path, text) => {
        if (pics) {
            out.push({ path, kind, text });
        }
    };
    const band = () => pic('bg', 'image_url', say(blank(props.image_url) ? 'add_bg' : 'add_bg_on'));
    if (type === 'hero') {
        band();
        btn('cta2_label', 'cta2_label', props.cta2_label, say('add_btn2'));
    } else if (type === 'page_header') {
        band();
    } else if (type === 'hero_slider') {
        list(props.slides).forEach((s, n) => {
            pic('bg', `slides.${n}.image_url`, say('add_slide', { n: n + 1 }));
            btn(`slides.${n}.cta_label`, 'slides.*.cta_label', s?.cta_label, say('add_btn'));
            btn(`slides.${n}.cta2_label`, 'slides.*.cta2_label', s?.cta2_label, say('add_btn2'));
        });
    } else if (type === 'about' && blank(props.image_url)) {
        pic('pic', 'image_url', say('add_pic'));
    } else if (type === 'team') {
        list(props.members).forEach((m, n) => blank(m?.photo) && pic('pic', `members.${n}.photo`, say('add_photo')));
    } else if (type === 'testimonial') {
        list(props.items).forEach((q, n) => blank(q?.avatar) && pic('pic', `items.${n}.avatar`, say('add_avatar')));
    } else if (type === 'pricing' && texts.includes('plans.*.features')) {
        list(props.plans).forEach((p, n) => lines(p?.features).length < max && out.push({ path: `plans.${n}.features`, kind: 'line', text: say('add_line') }));
    }

    return out;
}

/** What a press on a button or a line writes: [[path, value], …]. */
export function writesOf(add, props, { say, max }) {
    const at = (path) => path.split('.').reduce((o, k) => o?.[k], props);
    if (add.kind === 'line') {
        const had = lines(at(add.path));

        return had.length < max ? [[add.path, [...had, say('new_line')].join('\n')]] : [];
    }
    const url = add.path.replace(/_label$/, '_url');

    return [[add.path, say(add.path.endsWith('cta2_label') ? 'new_btn2' : 'new_btn')], ...(blank(at(url)) ? [[url, '/lien-he']] : [])];
}

export function addParts({ on, pics, max }) {
    return {
        // a press is on its way
        adding: false,
        // the words just added, to be typed in once the page shows them: { i, id, path }, or null
        start: null,

        addsNow(i = this.sel) {
            const b = on && i !== null && this.view === 'frame' && !this.writing && typeof this.names[i] === 'string' && !this.isHidden(i) && !this.sharedAt.includes(i) ? this.typeProps(i) : null;

            return b ? addsOf(b.type, b.props, b.texts, { say: (k, w) => this.say(k, w), max, pics }) : [];
        },

        async addPress(d) {
            const offered = () => (this.sel === d.i && !this.busy && this.typeCurrent(this.frames[this.shown], this.rev) ? this.addsNow().find((a) => a.path === d.path) : undefined);
            if (this.adding || !offered()) {
                return;
            }
            const id = this.ids[d.i] ?? null;
            this.adding = true;
            this.pop = null;
            this.start = null;
            try {
                // what was typed before goes first, a step of its own (the page then still shows this block here)
                await this.flush();
                const add = this.sel === d.i && !this.busy && (this.ids[d.i] ?? null) === id ? this.addsNow().find((a) => a.path === d.path) : undefined;
                if (!add) {
                    return;
                }
                if (add.kind === 'pic' || add.kind === 'bg') {
                    this.addPic(d.i, d.path);

                    return;
                }
                const writes = writesOf(add, this.typeProps(d.i).props, { say: (k) => this.say(k), max });
                for (const [path, value] of writes) {
                    this.$wire.set(`blocks.${d.i}.props.${path}`, value, false);
                }
                this.start = { i: d.i, id, path: d.path };
                this.dirty = true;
                await this.flush();
                if (this.dirty) {
                    // it did not reach the editor: kept, and sent with the next change, as a field's words are
                    this.start = null;
                    this.lost(this.unsentFor);
                }
            } catch (err) {
                this.start = null;
                this.lost(err);
            } finally {
                this.adding = false;
            }
        },

        // the picture library, by the panel's own button for this field
        addPic(i, path) {
            const call = `openBlockImagePicker('${i}.props.${path}')`;
            Array.from(this.typePanel()?.querySelectorAll('button') ?? []).find((b) => (b.getAttribute('wire:click') ?? '').replaceAll('\\u0027', "'") === call)?.click();
        },

        // a new page is shown: typing starts at the words just added, if the block is still the chosen one
        addStart() {
            const s = this.start;
            if (!s) {
                return;
            }
            if (this.sel !== s.i || (this.ids[s.i] ?? null) !== s.id) {
                this.start = null;

                return;
            }
            this.$nextTick(() => {
                this.$refs['frame_' + this.shown]?.focus();
                this.tell('start', { i: s.i, path: s.path });
            });
        },

        // whether the page's question about words is the one it was told to ask (addStart): said once
        addAsked(d) {
            const s = this.start;
            this.start = null;

            return !!s && s.i === d.i && s.path === d.path && (this.ids[d.i] ?? null) === s.id;
        },
    };
}
