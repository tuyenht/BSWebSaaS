// Adding on the page itself (board 27, .pb3-addbtn and .pb3-bgchip), the editor's half: which buttons the
// chosen block gets on its page («Thêm nút», «Thêm nút phụ», «Thêm hạng mục», an item's picture or icon,
// «Đổi ảnh nền», an empty column, a column's picture not chosen yet) and what a press does. The page only names a block and a field: a press counts when that
// field is one of the buttons offered for the block as it is now, so no address the page makes up is written.
// A press writes the block's own fields as their inputs in the right panel do, sent once: one step of
// «Hoàn tác»; a picture is chosen with the panel's own button, in the same library; an empty column opens
// its kinds in the panel, a column's empty picture its own fields there.

const blank = (v) => String(v ?? '').trim() === '';
const lines = (v) => String(v ?? '').split(/\r\n?|\n/).map((s) => s.trim()).filter((s) => s !== '');
const list = (v) => (Array.isArray(v) ? v : []);
const ICONS = { features: 'features', quick_links: 'links' }; // a block's icons, in the icon dialog (BlockIcons)
const LINKED = ['page', 'url', 'anchor', 'phone', 'email', 'media']; // what a typed link (ButtonLink) can name

/** A message of the page about a press: a block of the page and a field's name (trusted() checked who sent it). */
export const addShape = (d, blocks) => Number.isInteger(d.i) && d.i >= 0 && d.i < blocks && typeof d.path === 'string' && /^[a-z0-9_]+(\.\d{1,3}\.[a-z0-9_]+)?$/.test(d.path) && d.path.length <= 100;

/**
 * The buttons of one block, by its type and values: { path, kind, text, name }. `kind`: `btn` (a button with
 * no words), `line` (after the last line of a list), `pic` (the place of an item's picture, empty or not, or of its icon), `bg` (a banner's
 * picture), `col` (a column with no part, as ColumnsParts::view counts them),
 * `part` (a picture's part of a column: the page has a button only where it drew no picture). `name`, where several say the same: those words, then whose it is (a plan, a person). `texts`
 * names the type's plain-text fields, `max` the most lines a plan shows.
 */
export function addsOf(type, props, texts, { say, max, pics }) {
    const out = [];
    const whose = (text, who) => (blank(who) ? {} : { name: `${text}: ${String(who).trim().slice(0, 80)}` });
    const btn = (path, field, v, text) => {
        if (texts.includes(field) && blank(v)) {
            out.push({ path, kind: 'btn', text });
        }
    };
    const pic = (kind, path, text, who) => {
        if (pics) {
            out.push({ path, kind, text, ...whose(text, who) });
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
        list(props.members).forEach((m, n) => pic('pic', `members.${n}.photo`, say(blank(m?.photo) ? 'add_photo' : 'add_photo_on'), m?.name));
    } else if (type === 'testimonial') {
        list(props.items).forEach((q, n) => pic('pic', `items.${n}.avatar`, say(blank(q?.avatar) ? 'add_avatar' : 'add_avatar_on'), q?.name));
    } else if (ICONS[type]) {
        // the page has a button only where it draws an icon
        list(props.items).forEach((c, n) => out.push({ path: `items.${n}.icon`, kind: 'pic', text: say('add_icon'), name: say('add_icon_name'), ...whose(say('add_icon_name'), c?.title ?? c?.label) }));
    } else if (type === 'columns') {
        const cols = ['3', '4'].includes(props.cols) ? Number(props.cols) : 2;
        const held = list(props.items).map((x) => Math.min(['2', '3', '4'].includes(x?.col) ? Number(x.col) : 1, cols));
        for (let n = 1; n <= cols; n++) {
            held.includes(n) || out.push({ path: `cols.${n}.add`, kind: 'col', text: say('add_col', { n }) });
        }
        // two pictures of one column are told apart by their number in it
        const pictures = (n) => list(props.items).map((x, k) => k).filter((k) => props.items[k]?.kind === 'image' && held[k] === held[n]);
        list(props.items).forEach((x, n) => {
            if (pics && x?.kind === 'image') {
                const same = pictures(n);
                const who = say('add_part', { n: held[n] }) + (same.length > 1 ? ` ${same.indexOf(n) + 1}` : '');
                out.push({ path: `items.${n}.image`, kind: 'part', text: say('add_photo'), ...whose(say('add_photo'), who) });
            }
        });
    } else if (type === 'pricing' && texts.includes('plans.*.features')) {
        list(props.plans).forEach((p, n) => lines(p?.features).length < max && out.push({ path: `plans.${n}.features`, kind: 'line', text: say('add_line'), ...whose(say('add_line'), p?.name) }));
    }

    return out;
}

/**
 * What a press on a button or a line writes: [[path, value], …]. A button with no link gets one, or it would
 * not be drawn. A link chosen in the panel (`<url>_do`) counts before the plain address, as ButtonLink::of
 * reads them; one that names nothing yet goes, so the two never disagree (EditsButtonActions::putButton).
 * An icon and its place left from the words that stood there before go: a new button has none.
 */
export function writesOf(add, props, { say, max }) {
    const at = (path) => path.split('.').reduce((o, k) => o?.[k], props);
    if (add.kind === 'line') {
        const had = lines(at(add.path));

        return had.length < max ? [[add.path, [...had, say('new_line')].join('\n')]] : [];
    }
    const url = add.path.replace(/_label$/, '_url');

    const typed = at(`${url}_do`) ?? null;
    const words = [add.path, say(add.path.endsWith('cta2_label') ? 'new_btn2' : 'new_btn')];
    const bare = ['_icon', '_icon_pos'].map((k) => add.path.replace(/_label$/, k)).filter((path) => (at(path) ?? null) !== null).map((path) => [path, null]);
    if (typed === null ? !blank(at(url)) : LINKED.some((k) => !blank(typed[k]))) {
        return [words, ...bare];
    }

    return [words, [url, '/lien-he'], ...(typed === null ? [] : [[`${url}_do`, null]]), ...bare];
}

export function addParts({ on, pics, max }) {
    return {
        // a press is on its way
        adding: false,
        // the words just added, to be typed in once the page shows them: { i, id, path, old }, or null. Only
        // the first page drawn with them is told (`old`: the pages from before), and only while the member
        // has done nothing else since (startOff)
        added: null,
        // the same words, once the page was told to open them and until it asked about them
        asked: null,

        startOff() {
            this.added = null;
            this.asked = null;
        },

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
            const at = globalThis.document?.activeElement;
            this.adding = true;
            this.pop = null;
            this.startOff();
            try {
                // what was typed before goes first, a step of its own (the page then still shows this block here)
                await this.flush();
                const add = this.sel === d.i && !this.busy && (this.ids[d.i] ?? null) === id ? this.addsNow().find((a) => a.path === d.path) : undefined;
                // (what only opens something does not take the focus from where the member went meanwhile)
                if (!add || (['pic', 'bg', 'col', 'part'].includes(add.kind) && this.leftFor(at))) {
                    return;
                }
                if (add.kind === 'pic' || add.kind === 'bg') {
                    d.path.endsWith('.icon') ? this.addIcon(d.i, d.path) : this.addPic(d.i, d.path);

                    return;
                }
                if (add.kind === 'col') {
                    this.colKinds(d.i, Number(d.path.split('.')[1]));

                    return;
                }
                if (add.kind === 'part') {
                    this.colPicture(d.i, Number(d.path.split('.')[1]));

                    return;
                }
                const writes = writesOf(add, this.typeProps(d.i).props, { say: (k) => this.say(k), max });
                for (const [path, value] of writes) {
                    this.$wire.set(`blocks.${d.i}.props.${path}`, value, false);
                }
                this.added = { i: d.i, id, path: d.path, old: [this.shown, this.loading].map((k) => this.frames[k]?.nonce) };
                this.dirty = true;
                await this.flush();
                if (this.unsentFor) {
                    this.addLost(this.unsentFor);
                }
            } catch (err) {
                this.addLost(err);
            } finally {
                this.adding = false;
            }
            // the page may have shown the words before the editor had them
            requestAnimationFrame(() => this.addStart());
        },

        // the words did not reach the editor: kept, and sent with the next change, as a field's words are. The
        // page is drawn with them, as after typing in the panel: the one shown says something else by now,
        // so nothing clicked on it would be acted on
        addLost(err) {
            this.startOff();
            this.lost(err);
            this.load();
        },

        // the icon dialog, as the item's own button in the panel opens it
        addIcon(i, path) {
            const { type, props } = this.typeProps(i);
            const [prop, n] = path.split('.');
            const set = ICONS[type];
            const current = props[prop]?.[n]?.icon || (set === 'links' ? 'link' : '');
            window.dispatchEvent(new window.CustomEvent('bs-icon-pick', { detail: { i, prop, j: Number(n), set, current, page: true, path } }));
        },

        // the picture library, by the panel's own button for this field
        addPic(i, path) {
            const call = `openBlockImagePicker('${i}.props.${path}')`;
            Array.from(this.typePanel()?.querySelectorAll('button') ?? []).find((b) => (b.getAttribute('wire:click') ?? '').replaceAll('\\u0027', "'") === call)?.click();
        },

        // a new page is shown: typing starts at the words just added, if the block is still the chosen one and
        // the focus is not at work elsewhere. Said to one page, once
        addStart() {
            const s = this.added;
            if (!s || this.adding || s.old.includes(this.frames[this.shown]?.nonce)) {
                return;
            }
            this.added = null;
            if (this.sel !== s.i || (this.ids[s.i] ?? null) !== s.id || !this.focusFree()) {
                return;
            }
            this.asked = s;
            this.$nextTick(() => {
                this.$refs['frame_' + this.shown]?.focus();
                this.tell('start', { i: s.i, path: s.path });
            });
        },

        // whether the page's question about words is the one it was told to ask (addStart): said once
        addAsked(d) {
            const s = this.asked;
            this.startOff();

            return !!s && d.own === true && s.i === d.i && s.path === d.path && (this.ids[d.i] ?? null) === s.id;
        },
    };
}
