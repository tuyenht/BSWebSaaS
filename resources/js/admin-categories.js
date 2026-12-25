// The Chuyên mục screen (design 10), Alpine.data 'bsCategories', loaded through the shared lazy
// loader (admin-lazy.js) because it would push app.js past its split line. The server draws the
// tree (<x-bs-admin::tree host>, each row carrying its category as data-node JSON) and makes every
// change (App\Modules\Admin\Livewire\Categories\Index); this part keeps what only the browser
// holds: the search and quick filters, the editor drawer, the move / delete / merge dialogs, the
// copy-link dialog and the message with its "Hoàn tác". A call resolves after the server's redraw,
// so the rows are read again from the page after each one. «Dịch» in the drawer fills the names of the
// languages that have none (admin-ai-fill.js); nothing is stored before «Lưu». Names, paths and descriptions are only
// ever shown as text.
import { aiFill } from './admin-ai-fill.js';
import { guardLeave } from './admin-leave.js';
import { fill, makeHistory } from './admin-tree-dnd.js';

// Lower case without Vietnamese marks, one character per character of an NFC text (so a position in
// the folded text is a position in the name).
const fold = (s) => String(s ?? '').normalize('NFC').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd');

function slugify(text, max) {
    return fold(text).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, max).replace(/-+$/g, '');
}

// A call refused because the website stopped being open: the page's box says so (admin-session.js), and this
// very answer is the one it spoke of. Any other failure is this screen's own to tell.
const websiteClosed = (err) => err?.status === 403 && typeof err.body === 'string' && err.body === window.bsClosedRefusal;

// The two bands around a category's list (CategoryBands), each 'default' | 'own' | 'none'.
const BANDS = ['before_list', 'after_list'];
const blank = () => ({ names: {}, slugs: {}, auto: {}, descriptions: {}, seoTitles: {}, seoDescriptions: {}, parent: '', listTemplate: '', detailTemplate: '', cover: null, coverChanged: false, bands: { before_list: 'default', after_list: 'default' } });

// What the delete dialog's figures depend on: the choice for the sub-categories, and the place picked
// ('' for none, taking the items out included).
const delChoice = (D) => D.children + '|' + (D.items === 'detach' ? '' : D.target);

window.Alpine.data('bsCategories', (cfg) => {
    const t = cfg.texts;
    const history = makeHistory({ max: 20 }); // the server's undo tokens, newest last
    let cache = null; // the rows' categories, read again after each redraw
    let actRun = null; // what the message's extra button does
    let searchTimer = null; // the server's search, a moment after the typing stops
    let mvTimer = null; // "Chuyển đến…"'s search, the same way
    let offLeave = null;
    let askRun = null;
    let askAlt = null;
    // Tells a translation going on that a question is open ('ask': it starts no further language) or answered ('stay').
    const tell = (state) => window.dispatchEvent(new window.CustomEvent('bs-unsaved-question', { detail: state }));
    const ai = aiFill(cfg.ai || null);

    return {
        ...ai,
        aiFrom: {}, // the source name each of the AI's names was made from, by language
        q: '',
        chip: 'all',
        fOpen: false,
        roleOpen: false,
        hits: null,
        ver: 0,
        toast: null,
        seq: 0,
        pan: null,
        mv: null,
        del: null,
        ask: null,
        copyUrl: null,
        langOpen: false, // the drawer's «+N» panel of every language version
        langQ: '',

        init() {
            this.aiStart();
            this.$watch('q', () => this.search());
            this.$watch('chip', () => this.applyFilter());
            // unsaved work in the drawer: closing the tab asks the browser's question, a link inside
            // the admin asks the screen's own (leave without saving, or save)
            offLeave = guardLeave({ dirty: () => this.panDirty, ask: (go) => this.askUnsaved(go) });
            // back from «Trình dựng trang» on one of a category's bands: its drawer opens again at the bands
            if (cfg.open) {
                this.reopen(cfg.open);
            }
        },
        reopen(key) {
            try {
                const u = new URL(window.location.href);
                u.searchParams.delete('open');
                window.history.replaceState(window.history.state, '', u);
            } catch {
                // an address the browser will not rewrite stays as it is
            }
            if (!this.node(key)) {
                return;
            }
            this.openEdit(key);
            this.pan.more = true;
            if (cfg.flash) {
                this.say(cfg.flash, 'success');
            }
            this.$nextTick(() => document.getElementById('cm-bands')?.scrollIntoView({ block: 'start' }));
        },
        destroy() {
            clearTimeout(searchTimer);
            clearTimeout(mvTimer);
            if (offLeave) {
                offLeave();
            }
            this.aiEnd();
        },

        // A sentence with its :names filled in, for the markup (one pass: a name or a search that
        // holds "$&" or ":name" stays as typed).
        fill(text, values) {
            return fill(text, values);
        },
        // The template a category keeps that the theme no longer has (shown as its own choice in
        // the drawer, so it can be seen and cleared), or null. The reserved follow-the-parent value is
        // not a missing layout: the drawer keeps it as its own option with the tree column's label.
        goneTpl(field) {
            const v = this.pan && this.pan.node ? this.pan.node[field] : null;
            const list = field === 'detailTemplate' ? cfg.detailLayouts || cfg.layouts : cfg.layouts;
            return v && v !== '@parent' && !(list || []).includes(v) ? v : null;
        },

        // ---- the rows as the server drew them ---------------------------------------------------
        all() {
            if (!cache) {
                cache = Array.from(document.querySelectorAll('[data-tree-row][data-node]')).map((el) => {
                    try {
                        return Object.assign(JSON.parse(el.dataset.node), { lv: Number(el.dataset.lv) });
                    } catch {
                        return null;
                    }
                }).filter(Boolean);
            }
            return cache;
        },
        node(k) {
            return this.all().find((n) => n.key === k) || null;
        },
        root() {
            return this.all().find((n) => n.locked) || null;
        },
        kidsOf(k) {
            return this.all().filter((n) => (n.parent || null) === (k || null) && !n.locked);
        },
        branch(k) {
            const out = [k];
            for (let i = 0; i < out.length; i++) {
                this.all().forEach((n) => {
                    if (n.parent === out[i]) {
                        out.push(n.key);
                    }
                });
            }
            return out;
        },
        height(k) {
            const n = this.node(k);
            return n ? Math.max(...this.branch(k).map((b) => this.node(b).lv)) - n.lv + 1 : 1;
        },
        treeEl() {
            return document.querySelector('.tree-w');
        },
        tree() {
            // null until the tree's own part has started (before that $data is this screen's)
            const el = this.treeEl();
            const d = el && el._x_dataStack ? window.Alpine.$data(el) : null;
            return d && typeof d.anyFolded === 'function' ? d : null;
        },
        refreshed() {
            cache = null;
            this.ver++;
            this.$nextTick(() => {
                const tr = this.tree();
                if (tr) {
                    tr.reindex();
                }
                this.applyFilter();
            });
        },
        missing(n) {
            return cfg.locales.filter((c) => c !== cfg.main && !(n.names[c] && n.slugs[c]));
        },
        get counts() {
            void this.ver;
            const ns = this.all().filter((n) => !n.locked);
            return { total: ns.length, empty: ns.filter((n) => !n.items).length, tr: ns.filter((n) => this.missing(n).length).length };
        },
        get nested() {
            void this.ver;
            return this.all().some((n) => !n.locked && this.kidsOf(n.key).length);
        },
        get folded() {
            void this.ver;
            const tr = this.tree();
            return !!tr && tr.anyFolded();
        },
        foldAll() {
            const tr = this.tree();
            if (tr) {
                tr.foldAll(!tr.anyFolded());
            }
        },

        // ---- search and quick filters -----------------------------------------------------------
        get filtering() {
            return this.q.trim() !== '' || this.chip !== 'all';
        },
        get shown() {
            const tr = this.tree();
            return tr && tr.only ? Object.keys(tr.only).length : this.counts.total;
        },
        chipOk(n) {
            return this.chip === 'empty' ? !n.items && !n.locked : this.chip === 'tr' ? !n.locked && this.missing(n).length > 0 : true;
        },
        localHits(q) {
            const needle = fold(q.trim());
            return this.all().filter((n) => fold([...Object.values(n.names), ...Object.values(n.slugs), ...n.trail].join('\n')).includes(needle)).map((n) => n.key);
        },
        search() {
            clearTimeout(searchTimer);
            const q = this.q.trim();
            this.hits = q ? this.localHits(q) : null;
            this.applyFilter();
            if (!q) {
                return;
            }
            // the server also matches the names of the parents in every language
            searchTimer = setTimeout(async () => {
                try {
                    const r = await this.$wire.search(cfg.section, q);
                    if (r.ok && q === this.q.trim()) {
                        this.hits = r.keys;
                        this.applyFilter();
                    }
                } catch {
                    // offline: the browser's own match stays
                }
            }, 250);
        },
        applyFilter() {
            const tr = this.tree();
            if (!tr) {
                return;
            }
            if (!this.filtering) {
                tr.only = null;
                return;
            }
            const only = {};
            this.all().forEach((n) => {
                if ((this.hits === null || this.hits.includes(n.key)) && this.chipOk(n)) {
                    only[n.key] = true;
                }
            });
            tr.only = only;
        },
        clearFilter() {
            this.q = '';
            this.chip = 'all';
            this.fOpen = false;
            this.$nextTick(() => document.querySelector('[data-cm-q]')?.focus());
        },
        toggleChips() {
            if (this.fOpen || this.chip !== 'all') {
                this.fOpen = false;
                this.chip = 'all';
            } else {
                this.fOpen = true;
            }
        },
        // The name in three parts around the first match, for the highlight.
        part(el, i) {
            void this.ver;
            const name = String(el.closest('[data-tree-row]')?.dataset.name ?? '').normalize('NFC');
            const q = fold(this.q.trim());
            const at = q ? fold(name).indexOf(q) : -1;
            if (at < 0) {
                return i === 0 ? name : '';
            }
            return [name.slice(0, at), name.slice(at, at + q.length), name.slice(at + q.length)][i];
        },

        // ---- the message line -------------------------------------------------------------------
        say(text, tone = 'success', o = {}) {
            this.seq++;
            actRun = o.run || null;
            this.toast = { text, tone, undo: !!o.undo, act: o.act || '', seq: this.seq };
        },
        toastClose(seq) {
            if (seq === undefined || (this.toast && this.toast.seq === seq)) {
                this.toast = null;
            }
        },
        toastUndo() {
            this.toast = null;
            this.undo();
        },
        toastAct() {
            const run = actRun;
            this.toast = null;
            if (run) {
                run();
            }
        },
        lost(err, retry) {
            if (websiteClosed(err)) {
                return;
            }
            this.say(t.netFail, 'error', { act: t.retry, run: retry });
        },
        // support staff signed in for a member only look: a change says why and does nothing
        // (the server refuses it as well)
        supportOnly() {
            if (cfg.support) {
                this.say(cfg.supportWhy, 'error');
                return true;
            }
            return false;
        },
        // the plan does not give this section: its categories are not added, edited or re-ordered
        sectionClosed() {
            if (cfg.closedWhy) {
                this.say(cfg.closedWhy, 'error');
                return true;
            }
            return false;
        },
        refused(r) {
            if (r.reason === 'taxonomy_invalid' || r.reason === 'move_stale') {
                this.say(r.message, 'error', { act: t.reload, run: () => this.reload() });
                return;
            }
            this.say(r.message, 'error');
        },
        async reload() {
            try {
                await this.$wire.$refresh();
                this.refreshed();
                this.say(t.reloaded, 'info');
            } catch (err) {
                this.lost(err, () => this.reload());
            }
        },

        // ---- moves: the tree hands each one here (host mode) ------------------------------------
        async treeMove(k, parent, pos) {
            if (this.supportOnly() || this.sectionClosed()) {
                return false;
            }
            if (this.filtering) {
                this.say(t.filtered, 'info');
                return false;
            }
            return this.doMove(k, parent, pos, false);
        },
        async doMove(k, parent, pos, confirm) {
            const n = this.node(k);
            if (!n || this.supportOnly()) {
                return false;
            }
            const from = n.parent || null;
            let r;
            try {
                r = await this.$wire.move(cfg.section, k, parent, pos, confirm);
            } catch (err) {
                this.lost(err, () => this.doMove(k, parent, pos, confirm));
                return false;
            }
            if (!r.ok) {
                this.refused(r);
                return r.message;
            }
            if (r.undo) {
                history.record(r.undo, 'do');
            }
            this.refreshed();
            const to = parent ? this.node(parent) : null;
            let text = fill(t.moved, { name: n.name });
            if ((parent || null) !== from) {
                text = to ? fill(to.locked ? t.movedUnder : t.movedInto, { name: n.name, parent: to.name }) : fill(t.movedOut, { name: n.name });
            }
            this.say(text, 'success', { undo: !!r.undo });
            this.$nextTick(() => document.querySelector(`[data-tree-row][data-k="${k}"] [data-tree-name]`)?.focus());
            return null;
        },
        async undo() {
            const tok = history.takeUndo();
            if (!tok) {
                return;
            }
            let r;
            try {
                r = await this.$wire.undoMove(cfg.section, tok);
            } catch (err) {
                history.giveBack(tok, 'undo');
                this.lost(err, () => this.undo());
                return;
            }
            if (!r.ok) {
                this.refused(r);
                return;
            }
            this.refreshed();
            this.say(t.undone, 'info');
        },
        redo() {
            // the board has no redo for a server move: Ctrl+Shift+Z does nothing here
        },

        // ---- "Chuyển đến…" ----------------------------------------------------------------------
        async openMv(k) {
            const n = this.node(k);
            if (!n || this.supportOnly()) {
                return;
            }
            this.mv = { k, name: n.name, q: '', groups: null, items: 0, to: undefined, err: '' };
            await this.mvLoad();
            this.$nextTick(() => document.getElementById('cm-mv-q')?.focus());
        },
        async mvLoad() {
            const m = this.mv;
            try {
                const r = await this.$wire.moveTargets(cfg.section, m.k, m.q.trim());
                if (this.mv !== m) {
                    return;
                }
                if (!r.ok) {
                    m.err = r.message;
                    m.groups = [];
                    return;
                }
                m.groups = r.groups;
                m.items = r.items;
            } catch {
                m.err = t.netFail;
                m.groups = m.groups || [];
            }
        },
        mvQuery() {
            clearTimeout(mvTimer);
            mvTimer = setTimeout(() => this.mvLoad(), 250);
        },
        mvPick(o, g) {
            if (o.ok) {
                this.mv.to = Object.assign({}, o, { groupLabel: g.label });
            }
        },
        mvSub(o) {
            if (o.current) {
                return t.mvHere;
            }
            if (!o.ok) {
                if (o.reason === 'section_locked') {
                    return o.message;   // a whole sentence of its own
                }
                return o.reason === 'depth_exceeded' ? fill(t.mvLockDepth, { n: cfg.limits.depth }) : fill(t.mvLock, { why: o.message });
            }
            return fill(t.mvLevel, { n: o.newLevel });
        },
        mvLabel(o, g) {
            return o.key === null ? t.mvTop : o.root ? fill(t.mvUnder, { section: g.label }) : '  '.repeat(Math.max(0, o.level - 1)) + (o.level > 1 ? '└ ' : '') + o.name;
        },
        get mvBtn() {
            const m = this.mv;
            if (!m || !m.to) {
                return t.mvPick;
            }
            const o = m.to;
            if (o.confirm && m.items) {
                return fill(t.cxOk, { n: m.items, section: m.to.groupLabel });
            }
            return o.key === null ? t.mvGoTop : o.root ? fill(t.mvGoUnder, { section: m.to.groupLabel }) : fill(t.mvGo, { name: o.name });
        },
        mvClose() {
            this.mv = null;
        },
        mvGo() {
            const m = this.mv;
            if (!m || !m.to) {
                return;
            }
            const o = m.to;
            const pos = o.key === null ? this.kidsOf(null).length : this.kidsOf(o.key).filter((c) => c.key !== m.k).length;
            const label = this.mvBtn;   // the question's button says what the dialog's own button said
            this.mv = null;
            if (o.confirm) {
                this.askOpen({
                    title: fill(t.cxTitle, { name: m.name, section: o.groupLabel }),
                    lead: fill(t.cxText, { section: o.groupLabel }),
                    lines: [fill(m.items ? t.cxLine : t.cxTrashLine, { n: m.items, from: cfg.label, section: o.groupLabel })],
                    ok: label,
                }, () => this.doMove(m.k, o.key, pos, true));
                return;
            }
            this.doMove(m.k, o.key, pos, false);
        },

        // ---- the question dialog (section change, unsaved changes) ------------------------------
        askOpen(q, run, alt = null) {
            askRun = run;
            askAlt = alt;
            this.ask = Object.assign({ danger: false, lines: [], lead: '', alt: '' }, q);
            if (this.aiBusy) {
                tell('ask');
            }
        },
        askOk() {
            const run = askRun;
            this.ask = null;
            if (run) {
                run();
            }
        },
        askAltGo() {
            const run = askAlt;
            this.ask = null;
            if (run) {
                run();
            }
        },
        askClose() {
            this.ask = null;
            tell('stay');
        },

        // ---- delete and merge -------------------------------------------------------------------
        async openDel(k, merge = false) {
            const n = this.node(k);
            if (!n || this.supportOnly()) {
                return;
            }
            this.del = { k, name: n.name, merge, children: 'lift', items: 'reassign', target: n.parent && !this.node(n.parent)?.locked ? n.parent : '', p: null, err: '', busy: false, parentName: n.parent ? this.node(n.parent)?.name || '' : '' };
            if (merge) {
                this.del.target = '';
            }
            await this.delLoad();
        },
        async delLoad() {
            const D = this.del;
            const at = delChoice(D);
            const turn = D.turn = (D.turn || 0) + 1;
            const old = () => this.del !== D || D.turn !== turn;   // closed, or a later choice has been asked about
            const pick = D.items + '|' + at;
            if (D.pick !== pick) {
                D.changed = false;
            }
            D.pick = pick;
            D.checking = !!D.p;
            try {
                const r = await this.$wire.deletePreview(cfg.section, D.k, D.children, D.target || null, D.merge, D.items === 'detach' ? 'detach' : 'reassign');
                if (D.turn === turn) {
                    D.checking = false;
                }
                if (old()) {
                    return;
                }
                if (!r.ok) {
                    D.err = r.message;
                    return;
                }
                D.err = '';
                const had = !!D.p;
                const lost = had ? this.delLostLine : '';
                D.p = r;
                D.at = at;
                if (D.target && !r.targets.some((g) => g.options.some((o) => o.key === D.target && o.ok))) {
                    D.target = '';
                }
                // taking out is locked, or there is nothing to take out: the other choice stands
                if (D.items === 'detach' && (r.governed || r.kindRequired || r.limitedMembers || !(r.items || r.held))) {
                    D.items = 'reassign';
                }
                if (had && this.delLostLine && this.delLostLine !== lost) {
                    D.changed = true;   // what was read is no longer so: the button says it first
                }
                D.pick = D.items + '|' + delChoice(D);   // moved by the answer, not picked
                if (delChoice(D) !== at) {
                    await this.delLoad();   // what is said must be about the choice that stands now
                }
            } catch {
                if (D.turn === turn) {
                    D.checking = false;
                }
                if (!old()) {
                    D.err = t.netFail;
                }
            }
        },
        delPick(field, value) {
            this.del[field] = value;
            this.delLoad();
        },
        get delNoun() {
            return cfg.products ? t.nounProducts : t.nounPosts;
        },
        get delQ() {
            const D = this.del;
            if (!D) {
                return null;
            }
            return { title: fill(D.merge ? t.mergeTitle : t.delTitle, { name: D.name }), ok: this.delBtn, danger: true };
        },
        get delMove() {
            return this.del.merge || this.del.items !== 'detach';
        },
        // items the count leaves out (in the Trash, or filed here second) still need a place to go
        get delHeld() {
            const p = this.del?.p;
            return !p?.held ? '' : p.inTrash ? t.inTrash : t.heldItems;
        },
        // Whether the dialog asks for a place: something is filed there, or members' limits must go somewhere.
        get delAsksPlace() {
            const p = this.del?.p;
            return !!p && (p.items > 0 || p.held || this.del.merge || p.limitedMembers > 0);
        },
        get delLegend() {
            const p = this.del.p;
            return this.del.merge ? t.mergeInto : p.items ? p.items + ' ' + this.delNoun + ' ' + t.attached : this.delHeld || t.scopeLegend;
        },
        // Why the places of other sections are locked; a document type says it on "Bỏ gắn" in its own words.
        get delGovNote() {
            const p = this.del?.p;
            return !!p && p.governed && !p.kindRequired;
        },
        // The members (and open invitations) limited to what goes: where their limit moves, or what must come first.
        get delScopeLine() {
            const p = this.del?.p;
            const n = p?.limitedMembers;
            if (!n) {
                return '';
            }
            return !p.mayMoveLimits ? fill(t.scopeAsk, { n }) : this.del.target ? fill(p.limitsWiden ? t.scopeWider : t.scopeFollow, { n, name: this.delTargetName }) : fill(t.scopePick, { n });
        },
        get delTargetName() {
            const D = this.del;
            let name = '';
            (D.p?.targets || []).forEach((g) => g.options.forEach((o) => {
                if (o.key === D.target) {
                    name = o.root ? g.label : o.name;
                }
            }));
            return name;
        },
        // Where the posts that change section go: their new section, or none when they are only taken out.
        // Said only of the choice the server answered for.
        get delSecLine() {
            const D = this.del;
            const p = D?.p;
            const to = D && this.delMove ? D.target : '';
            if (!p?.sectionChange || delChoice(D) !== D.at || (this.delMove && !to)) {
                return '';
            }
            if (!to) {
                return fill(p.leavingItems ? t.cxLeaveLine : t.cxLeaveTrashNote, { n: p.leavingItems, from: cfg.label });
            }
            const group = p.targets.find((g) => g.options.some((o) => o.key === to));
            return fill(p.leavingItems ? t.cxLine : t.cxTrashLine, { n: p.leavingItems, from: cfg.label, section: group?.label || '' });
        },
        get delLead() {
            const D = this.del;
            const p = D.p;
            if (!p) {
                return '';
            }
            if (D.merge) {
                return fill(t.mergeLead, { noun: this.delNoun, name: D.name });
            }
            const parts = [];
            if (p.children) {
                parts.push(fill(t.nKids, { n: p.children }));
            }
            if (p.items) {
                parts.push(p.items + ' ' + this.delNoun);
            } else if (p.held) {
                parts.push(this.delHeld);
            }
            return parts.length ? fill(t.delLead, { what: parts.join(t.and) }) : fill(t.delLeadNone, { none: (cfg.products ? t.noProducts : t.noPosts).toLowerCase() });
        },
        // Whether the menu links follow the items: a place is picked, or one must be before anything is deleted.
        get delFollows() {
            return this.delMove && (!!this.del.target || this.delAsksPlace);
        },
        // The items visitors stop seeing when nothing takes the links, and how to keep them when there is a way.
        get delLostLine() {
            const p = this.del?.p;
            if (!p?.menuLost || this.delFollows) {
                return '';
            }
            const one = p.menuLost === 1;
            const text = p.menuLostBelow ? (one ? t.fxMenuLostBelowOne : t.fxMenuLostBelow) : (one ? t.fxMenuLostOne : t.fxMenuLost);
            const way = p.targets.some((g) => g.options.some((o) => o.ok)) ? ' ' + (this.delMove ? t.fxMenuMerge : t.fxMenuPick) : '';
            return fill(text, { n: p.menuLost, m: p.menuLostBelow }) + way;
        },
        get delMenuLine() {
            const D = this.del;
            const n = D?.p?.menuLinks;
            if (!D?.p || !this.delFollows) {
                return this.delLostLine;
            }
            return n ? fill(n === 1 ? t.fxMenuOne : t.fxMenu, { n, name: D.target ? this.delTargetName : '…' }) : '';
        },
        get delMenuChecking() {
            return !!this.del?.checking && !!this.delMenuLine;
        },
        get delFx() {
            const D = this.del;
            const p = D.p;
            if (!p) {
                return [];
            }
            const n = this.node(D.k);
            const slug = n ? n.slugs[cfg.main] || '' : '';
            const target = this.delMove && D.target ? this.node(D.target) : null;
            const parent = n && n.parent ? this.node(n.parent) : null;
            const to = target ? '/' + (target.slugs[cfg.main] || '') : parent ? '/' + (parent.slugs[cfg.main] || '') : t.home;
            const fx = [];
            fx.push(fill(p.categories > 1 ? t.fxPagesKids : t.fxPage, { slug, n: p.categories - 1, to }));
            if (p.items) {
                fx.push(this.delMove ? fill(t.fxItemsMove, { n: p.items, noun: this.delNoun, name: this.delTargetName || '…' }) : fill(t.fxItemsDetach, { n: p.items, noun: this.delNoun }));
            }
            fx.push(fill(t.fxRedirects, { n: p.categories }));
            if (this.delMenuLine) {
                fx.push(this.delMenuLine);
            }
            if (!D.merge && D.children === 'lift' && p.children) {
                fx.push(fill(t.fxKidsUp, { n: p.children, parent: parent && !parent.locked ? '"' + parent.name + '"' : parent ? '"' + parent.name + '"' : t.outer }));
            }
            return fx;
        },
        get delBtn() {
            const D = this.del;
            const p = D?.p;
            if (!p) {
                return D && D.merge ? fill(t.mergeOk, { name: '…' }) : t.delOk;
            }
            if (D.merge) {
                return p.items ? fill(t.mergeOkItems, { n: p.items, noun: this.delNoun }) : fill(t.mergeOk, { name: this.delTargetName || '…' });
            }
            if (p.items) {
                const head = D.children === 'delete' && p.categories > 1 ? fill(t.delOkMany, { n: p.categories }) + t.andItems : t.delAnd;
                return head + fill(this.delMove ? t.delMoveItems : t.delDetachItems, { n: p.items, noun: this.delNoun });
            }
            return D.children === 'delete' && p.categories > 1 ? fill(t.delOkMany, { n: p.categories }) : t.delOk;
        },
        delClose() {
            this.del = null;
        },
        async delGo(confirm = false) {
            const D = this.del;
            if (!D || D.busy || Date.now() < (D.reading || 0)) {
                return;
            }
            const choice = delChoice(D);
            if (choice !== D.at || D.checking) {
                // The answer for this choice is on its way, or was lost: ask again, and go on only when
                // the button still says what the person pressed.
                const pressed = D.p ? this.delBtn : null;
                D.at = null;   // answered again only by what comes now
                D.busy = true;
                await this.delLoad();
                D.busy = false;
                if (this.del !== D || delChoice(D) !== choice || D.at !== choice || this.delBtn !== pressed || D.changed) {
                    return;
                }
                confirm = false;
            }
            if (D.changed) {
                // the figures changed under the person's eyes: this press only takes them back to the lines
                D.changed = false;
                D.reading = Date.now() + 600;   // the second press of a double click is no answer to them
                this.$nextTick(() => document.getElementById('cm-del-fx')?.focus());
                return;
            }
            const p = D.p;
            if (p.limitedMembers && !p.mayMoveLimits) {
                D.err = this.delScopeLine;
                return;
            }
            if (this.delMove && this.delAsksPlace && !D.target) {
                D.err = t.pickTarget;
                this.$nextTick(() => document.getElementById('cm-dt')?.focus());
                return;
            }
            const line = this.delSecLine;
            if (line && !confirm) {
                const D2 = D;
                const out = !p.leavingItems && !(this.delMove && D.target);   // the title already says the first half
                this.del = null;
                this.askOpen({
                    title: fill(p.leavingItems ? t.cxLeaveTitle : t.cxLeaveTrashTitle, { n: p.leavingItems }),
                    lines: [out ? fill(t.cxLeaveTrashLine, { from: cfg.label }) : line],
                    ok: this.delBtnFor(D2),
                    danger: true,
                }, () => {
                    this.del = D2;
                    this.delGo(true);
                });
                return;
            }
            D.busy = true;
            const target = this.delMove && D.target ? D.target : null;
            // With a place chosen the server is told so even when nothing is filed here: the menu links and
            // the members' limits go there, as the dialog says. Without one (null) the server refuses if
            // something has been filed here since.
            const items = !this.delMove ? 'detach' : target ? 'reassign' : null;
            const name = D.name;
            const into = this.delTargetName;
            let r;
            try {
                r = D.merge
                    ? await this.$wire.merge(cfg.section, D.k, target, confirm, p.limitedMembers)
                    : await this.$wire.delete(cfg.section, D.k, p.children ? (D.children === 'delete' ? 'delete' : 'lift') : null, items, target, confirm, p.limitedMembers);
            } catch (err) {
                D.busy = false;
                this.lost(err, () => {
                    this.del = D;   // its own dialog, whatever is open by then
                    this.delGo();   // the place may have been changed since: what the person agreed to is asked again
                });
                return;
            }
            if (!r.ok) {
                if (this.del === D) {
                    await this.delLoad();   // something is not as the dialog shows: draw it again under the reason
                }
                if (this.del !== D) {
                    this.say(r.message, 'error');   // closed meanwhile
                }
                D.err = r.message;
                D.busy = false;
                return;
            }
            D.busy = false;
            if (this.del?.k === D.k) {
                this.del = null;
            }
            this.refreshed();
            let text = D.merge ? fill(t.merged, { name, into }) : fill(r.categories > 1 ? t.deletedKids : t.deleted, { name, n: r.categories - 1 });
            if (r.items) {
                text += ' ' + (target ? fill(D.merge ? t.movedItems : t.movedItemsTo, { n: r.items, noun: this.delNoun, into }) : fill(t.detachedItems, { n: r.items, noun: this.delNoun }));
            }
            this.say(text, 'success');
        },
        delBtnFor(D) {
            const keep = this.del;
            this.del = D;
            const label = this.delBtn;
            this.del = keep;
            return label;
        },

        // ---- the editor drawer ------------------------------------------------------------------
        openAdd(parent, child = false) {
            if (this.supportOnly() || this.sectionClosed() || !cfg.canManage) {
                return;
            }
            const p = parent ? this.node(parent) : null;
            if (p && p.lv >= cfg.limits.depth) {
                this.say(fill(t.tooDeepAdd, { n: cfg.limits.depth }), 'error');
                return;
            }
            const d = blank();
            d.parent = parent || this.root()?.key || '';
            this.panOpen({ mode: 'add', key: null, child: child && !!p && !p.locked, d });
        },
        openEdit(k, lang = null) {
            const n = this.node(k);
            if (!n || this.sectionClosed()) {
                return;
            }
            const d = blank();
            ['names', 'slugs', 'descriptions', 'seoTitles', 'seoDescriptions'].forEach((f) => {
                d[f] = Object.assign({}, n[f]);
            });
            d.parent = n.parent || '';
            d.listTemplate = n.listTemplate || '';
            d.detailTemplate = n.detailTemplate || '';
            d.cover = n.cover;
            BANDS.forEach((b) => {
                d.bands[b] = (n.bands && n.bands[b] && n.bands[b].mode) || 'default';
            });
            this.panOpen({ mode: 'edit', key: k, child: false, d, node: n, lang });
        },
        panOpen(o) {
            cfg.locales.forEach((c) => {
                o.d.auto[c] = o.mode === 'add' || !o.d.slugs[c];
                // The Google fields read back as text, so an absent one starts as '' and an untouched
                // editor never counts as changed.
                o.d.seoTitles[c] = String(o.d.seoTitles[c] ?? '');
                o.d.seoDescriptions[c] = String(o.d.seoDescriptions[c] ?? '');
            });
            this.pan = Object.assign({ lang: cfg.main, more: false, touched: false, saving: false, err: null }, o, { lang: o.lang || cfg.main });
            this.langOpen = false;
            this.langQ = '';
            this.pushSeo();
            this.pullSeo();
            this.pan.base = JSON.stringify(this.pan.d);
            this.$nextTick(() => document.getElementById('cm-name')?.focus());
            this.parentsLoad();
        },
        get panTitle() {
            const P = this.pan;
            if (!P) {
                return '';
            }
            if (P.mode === 'edit') {
                return t.editTitle;
            }
            const p = P.child ? this.node(P.d.parent) : null;
            return p ? fill(t.addChildTitle, { name: p.name }) : t.addTitle;
        },
        get cur() {
            return this.pan ? this.pan.lang : cfg.main;
        },
        langSt(c) {
            const d = this.pan.d;
            if (!(d.names[c] || '').trim()) {
                return c === cfg.main ? 'miss' : 'empty';
            }
            // before the link: a name in Japanese or Chinese gets its link from the server, on saving
            if (this.aiFresh(c)) {
                return this.aiFrom[c] === (d.names[cfg.main] || '').trim() ? 'ai' : 'stale';
            }
            return d.slugs[c] ? 'full' : 'miss';
        },
        // The language's dot (.lb-dot); nothing for one that has its name and link.
        langDot(c) {
            if (!this.pan) {
                return 'partial';
            }
            const st = this.langSt(c);
            return this.aiWait.includes(c) ? 'busy' : st === 'full' ? null : st === 'miss' ? 'partial' : st;
        },
        // The drawer's language pills: the source and the version open; the others are counted on
        // «+N», whose panel lists every version with its state, a search from six languages, and
        // the way to the site's languages.
        langShown(c) {
            return c === cfg.main || c === this.cur;
        },
        get langMore() {
            return cfg.locales.filter((c) => !this.langShown(c)).length;
        },
        get langProg() {
            // an AI name whose link is still to come (made on saving) does not count yet
            const has = (c) => ['full', 'ai'].includes(this.langSt(c)) && !!this.pan.d.slugs[c];
            return fill(t.langProg, { done: this.pan ? cfg.locales.filter(has).length : 0, total: cfg.locales.length });
        },
        langState(c) {
            if (!this.pan) {
                return '';
            }
            return { full: t.stFull, empty: t.stEmpty, miss: t.stMiss, ai: t.stAi, stale: t.stStale }[this.langSt(c)];
        },
        langHit(c) {
            const q = fold(this.langQ.trim());
            return q === '' || fold(cfg.langNames[c] || c).includes(q) || c.includes(q);
        },
        langAnyHit() {
            return cfg.locales.some((c) => this.langHit(c));
        },
        langToggle() {
            if (this.langOpen) {
                this.langClose(false);
                return;
            }
            this.langOpen = true;
            this.$nextTick(() => (document.querySelector('[data-cm-lang-q]') || document.querySelector('[data-cm-lang-row][aria-current="true"]'))?.focus());
        },
        langClose(back) {
            if (!this.langOpen) {
                return;
            }
            this.langOpen = false;
            this.langQ = '';
            if (back) {
                this.$nextTick(() => document.querySelector('[data-cm-lang-more]')?.focus());
            }
        },
        // focus moving out of the group (past the last row or the settings link) shuts the panel
        langLeave(e) {
            const to = e.relatedTarget;
            if (this.langOpen && to && !e.currentTarget.contains(to)) {
                this.langClose(false);
            }
        },
        langGo(c) {
            this.langClose(false);
            this.pickLang(c);
        },
        // the line under the pills: the source's ('src', also for a version that has everything), the AI's
        // ('ai'), or a warning ('warn') while the open version lacks its name or link or its source changed
        get lineTone() {
            const st = this.pan && this.cur !== cfg.main ? this.langSt(this.cur) : 'full';
            return { full: 'src', ai: 'ai' }[st] || 'warn';
        },
        get lineWarn() {
            return this.lineTone === 'warn';
        },
        get lineText() {
            const c = this.cur;
            if (c === cfg.main) {
                return cfg.aiLines ? fill(t.lineSrcAi, { n: cfg.locales.length - 1 }) : t.lineSrc;
            }
            const text = { full: t.lineFull, ai: t.lineAi, stale: t.lineStale, empty: cfg.aiLines ? t.lineEmptyAi : t.lineEmpty }[this.langSt(c)] || t.lineEmpty;
            return fill(text, { lang: cfg.langNames[c] || c, source: cfg.langNames[cfg.main] || cfg.main });
        },
        pickLang(c) {
            this.pullSeo();
            this.pan.lang = c;
            this.pushSeo();
            this.$nextTick(() => document.getElementById('cm-name')?.focus());
        },
        // The Google fields are the shared <x-bs-admin::seo-fields>, bound to the component's
        // properties for the language in view: copied in when the language changes, read back before.
        pushSeo() {
            const d = this.pan.d;
            const c = this.pan.lang;
            this.$wire.seoName = d.names[c] || '';
            this.$wire.seoSlug = d.slugs[c] || '';
            this.$wire.seoTitle = d.seoTitles[c] || '';
            this.$wire.seoDescription = d.seoDescriptions[c] || '';
            this.$wire.address = { base: cfg.bases[c] || '', home: null, homeSlug: 'home' };
        },
        pullSeo() {
            if (!this.pan) {
                return;
            }
            const d = this.pan.d;
            const c = this.pan.lang;
            d.seoTitles[c] = String(this.$wire.seoTitle ?? '');
            d.seoDescriptions[c] = String(this.$wire.seoDescription ?? '');
        },
        get fName() {
            return this.pan.d.names[this.cur] || '';
        },
        set fName(v) {
            this.setName(this.cur, v);
        },
        // A language's name, typed or the AI's: its link follows while nobody wrote one.
        setName(c, v) {
            const d = this.pan.d;
            d.names[c] = v;
            if (d.auto[c]) {
                d.slugs[c] = slugify(v, cfg.limits.slug);
            }
            if (c === this.cur) {
                this.$wire.seoSlug = d.slugs[c] || '';
                this.$wire.seoName = v;
            }
        },

        // ---- «Dịch» (admin-ai-fill.js): what it reads and writes here --------------------------------
        get lang() {
            return this.cur;
        },
        get source() {
            return cfg.main;
        },
        get names() {
            return cfg.langNames;
        },
        get filled() {
            const names = this.pan ? this.pan.d.names : {};
            return Object.fromEntries(cfg.locales.map((c) => [c, !!(names[c] || '').trim()]));
        },
        aiTexts(c) {
            return { name: this.pan ? this.pan.d.names[c] || '' : '' };
        },
        aiWrite(c, key, text) {
            this.aiFrom = { ...this.aiFrom, [c]: (this.pan.d.names[cfg.main] || '').trim() };
            this.setName(c, text);
        },
        aiItem() {
            const P = this.pan;
            const texts = (map) => Object.fromEntries(cfg.locales.map((c) => [c, String((map && map[c]) || '')]));
            return { section: cfg.section, key: P.key, parent: P.mode === 'add' ? P.d.parent || null : null, names: texts(P.d.names), read: texts(P.node && P.node.names) };
        },
        // a category outside the member's limits can be read here, not changed
        aiWhy() {
            return this.pan && this.pan.node && this.pan.node.editable === false && cfg.ai.on ? cfg.ai.limitWhy : ai.aiWhy.call(this);
        },
        // The names nobody touched since the AI gave them, each with the name the drawer read there.
        aiRead() {
            const P = this.pan;
            return P.mode === 'edit' ? Object.fromEntries(cfg.locales.filter((c) => this.aiFresh(c)).map((c) => [c, String(P.node.names[c] || '')])) : {};
        },
        get fSlug() {
            return this.pan.d.slugs[this.cur] || '';
        },
        set fSlug(v) {
            this.pan.d.slugs[this.cur] = v;
            this.pan.d.auto[this.cur] = false;
            this.$wire.seoSlug = v;
        },
        // The slug field as it is left: an emptied one is made again from this language's name, as a new
        // category gets its own; a name with nothing usable stays blank and says why (slugBad).
        slugBlur() {
            const c = this.cur;
            if (this.fSlug.trim() !== '' || !this.fName.trim()) {
                return;
            }
            const made = slugify(this.fName, cfg.limits.slug);
            if (made !== '') {
                this.pan.d.slugs[c] = made;
                this.pan.d.auto[c] = true;
                this.$wire.seoSlug = made;
            }
        },
        get nameBad() {
            return this.pan.touched && this.cur === cfg.main && !this.fName.trim();
        },
        get slugBad() {
            const s = this.fSlug;
            return s !== '' && !/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(s);
        },
        get slugChanged() {
            const P = this.pan;
            return P.mode === 'edit' && !!P.node.slugs[this.cur] && this.fSlug !== P.node.slugs[this.cur];
        },
        get slugOk() {
            return !this.slugBad && this.fSlug !== '' && (this.pan.mode === 'add' || this.slugChanged);
        },
        get slugHint() {
            const base = cfg.bases[this.cur] || '';
            return (this.fSlug ? fill(t.slugPage, { url: base + this.fSlug }) + ' ' : '') + (this.pan.mode === 'add' ? t.slugAuto : t.slugKeep);
        },
        get slugRegen() {
            const c = this.cur;
            return !this.pan.d.auto[c] && !!this.fName.trim() && slugify(this.fName, cfg.limits.slug) !== this.fSlug;
        },
        regen() {
            const c = this.cur;
            this.pan.d.auto[c] = true;
            this.fSlug = slugify(this.fName, cfg.limits.slug);
            this.pan.d.auto[c] = true;
        },
        get slugWarn() {
            return fill(t.slugWarn, { old: this.pan.node.slugs[this.cur] });
        },
        get isRootNode() {
            return !!(this.pan && this.pan.node && this.pan.node.locked);
        },
        // The parent choices of a saved category: every place it may go, grouped by section, as the
        // server reads them ("Chuyển đến…"'s list). Until they come (or offline) the places in
        // this section stay; a new category always starts in this section.
        async parentsLoad() {
            const P = this.pan;
            if (!P || P.mode !== 'edit' || this.isRootNode) {
                return;
            }
            try {
                const r = await this.$wire.moveTargets(cfg.section, P.key, '');
                if (this.pan === P && r.ok) {
                    P.tgtItems = r.items;
                    P.tgt = r.groups;
                }
            } catch {
                // offline: the places in this section stay
            }
        },
        get parentGroups() {
            const P = this.pan;
            if (P.tgt) {
                return P.tgt.map((g) => ({
                    label: g.label,
                    options: g.options.filter((o) => o.reason !== 'depth_exceeded').map((o) => {
                        const off = !o.ok && !o.current;
                        const label = o.key === null ? t.outerOpt : o.root ? fill(t.mvUnder, { section: g.label }) : '  '.repeat(Math.max(0, o.level - 1)) + (o.level > 1 ? '└ ' : '') + o.name;
                        return { key: o.key === null ? '' : o.key, label: label + (off ? ' — ' + t.lockedOpt : ''), off, confirm: !!o.confirm, section: g.label };
                    }),
                })).filter((g) => g.options.length);
            }
            return [{ label: cfg.label, options: this.parents }];
        },
        // The parent picked moves the category's posts to another section: what Save will do.
        get panCx() {
            const P = this.pan;
            if (!P || !P.tgt || (P.d.parent || '') === (P.node.parent || '')) {
                return null;
            }
            for (const g of P.tgt) {
                const o = g.options.find((x) => (x.key === null ? '' : x.key) === (P.d.parent || ''));
                if (o) {
                    return o.confirm ? { n: P.tgtItems, section: g.label } : null;
                }
            }
            return null;
        },
        get panCxLines() {
            const c = this.panCx;
            return c ? [fill(c.n ? t.cxLine : t.cxTrashLine, { n: c.n, from: cfg.label, section: c.section })] : [];
        },
        get saveText() {
            const c = this.panCx;
            return c && c.n ? fill(t.saveMove, { n: c.n }) : t.save;
        },
        // Where the category may go in this section: every place with room for its branch.
        get parents() {
            void this.ver;
            const P = this.pan;
            const out = cfg.products ? [{ key: '', label: t.outerOpt, off: false }] : [];
            const skip = P.key ? this.branch(P.key) : [];
            const h = P.key ? this.height(P.key) : 1;
            this.all().forEach((n) => {
                if (skip.includes(n.key)) {
                    return;
                }
                out.push({ key: n.key, label: n.locked ? fill(t.mvUnder, { section: cfg.label }) : '  '.repeat(n.lv - 1) + (n.lv > 1 ? '└ ' : '') + n.name, off: n.lv + h > cfg.limits.depth });
            });
            return out.filter((o) => !o.off || o.key === P.d.parent);
        },
        get panDirty() {
            if (!this.pan) {
                return false;
            }
            this.pullSeo();
            if (this.aiBusy) {
                return true; // names are on their way into the drawer
            }
            return JSON.stringify(Object.assign({}, this.pan.d, { auto: this.pan.d.auto })) !== this.pan.base;
        },
        panClose() {
            if (!this.pan) {
                return;
            }
            if (this.panDirty) {
                this.askUnsaved(() => {});
                return;
            }
            this.panShut();
        },
        // The drawer closes, and a translation going on for it ends.
        panShut() {
            this.aiDrop();
            this.aiFrom = {};
            this.pan = null;
        },
        // The unsaved-changes question: leave the drawer without saving (then go()), or save.
        askUnsaved(go) {
            this.askOpen({ title: t.unsavedTitle, lead: t.unsavedText, ok: t.unsavedDrop, alt: t.unsavedSave, danger: true }, () => {
                this.panShut();
                go();
            }, () => this.save());
        },
        // ---- «Khối trên / dưới danh sách» ------------------------------------------------------------
        // What one band shows in the drawer's language: the mode picked, the blocks it has now (the
        // category's own when it keeps them, else the site's default), the words of each part.
        bandView(slot) {
            const P = this.pan;
            const top = slot === 'before_list';
            const mode = P.d.bands[slot];
            const node = (P.node && P.node.bands && P.node.bands[slot]) || { mode: 'default', own: {} };
            const ownList = node.mode === 'own' ? node.own[this.cur] || node.own[cfg.main] || [] : [];
            const siteList = ((cfg.bandSite || {})[slot] || {})[this.cur] || [];
            const blocks = mode === 'own' ? ownList : mode === 'default' ? siteList : [];
            const name = (P.d.names[cfg.main] || '').trim();
            const page = name ? fill(t.bandPage, { name }) : t.bandPageAny;
            let kind;
            let nowTitle;
            let nowSub;
            if (mode === 'none') {
                kind = 'none';
                nowTitle = t.bandNoneT;
                nowSub = fill(t.bandNoneS, { page });
            } else if (!blocks.length) {
                kind = 'empty';
                nowTitle = mode === 'own' ? t.bandEmptyOwn : t.bandEmptyDef;
                nowSub = t.bandEmptyS;
            } else {
                kind = mode;
                nowTitle = fill(mode === 'own' ? t.bandOwnT : t.bandDefT, { n: blocks.length });
                nowSub = mode === 'own' ? fill(t.bandOwnS, { page }) : t.bandDefS;
            }
            const editHint = mode === 'own' ? (ownList.length ? t.bandHintOwnHas : t.bandHintOwnEmpty) : mode === 'default' ? t.bandHintDef : '';
            const drop = mode !== 'own' && ownList.length > 0;
            const count = blocks.length;
            const short = mode === 'none' ? t.bandShortNone
                : mode === 'own' ? (count ? fill(t.bandShortOwnN, { n: count }) : t.bandShortOwnEmpty)
                    : (count ? fill(t.bandShortDefN, { n: count }) : t.bandShortDefEmpty);
            return {
                top, kind, nowTitle, nowSub, list: blocks.map((b) => b.name + ' · ' + b.kind + (b.items > 0 ? ' · ' + fill(b.items === 1 ? t.bandItem : t.bandItems, { n: b.items }) : '')), canEdit: mode !== 'none', editHint, short,
                defSub: siteList.length ? fill(t.bandOptDefHas, { list: siteList.map((b) => b.name).join(', ') }) : t.bandOptDefNone,
                dropWarn: drop, dropText: drop ? fill(t.bandDrop, { n: ownList.length }) : '',
            };
        },
        get bandMapLabel() {
            const name = this.pan ? (this.pan.d.names[cfg.main] || '').trim() : '';
            return fill(t.bandMapAria, { page: name ? fill(t.bandPage, { name }) : t.bandPageAny });
        },
        // «Sửa trong Trình dựng trang»: the band's blocks in the builder, in the drawer's language. A new
        // category is saved first (the builder needs its key); unsaved changes are asked about first.
        editBand(slot) {
            const P = this.pan;
            if (!P || this.supportOnly() || !cfg.canManage) {
                return;
            }
            if (this.aiBusy) {
                this.say(cfg.ai.w.busy, 'info');
                return;
            }
            const go = (key, notice = null) => {
                const name = (P.d.names[cfg.main] || '').trim();
                this.say(fill(t.bandOpening, { label: name + ' · ' + (slot === 'before_list' ? t.bandTop : t.bandBot) }), 'info');
                const url = cfg.bandUrl.replace('__key__', encodeURIComponent(key)).replace('__slot__', slot) + '?locale=' + encodeURIComponent(P.lang || cfg.main);
                if (notice) {
                    window.bsLeaveTo(url, notice); // said in the builder: a toast here goes with this screen
                    return;
                }
                window.Livewire.navigate(url);
            };
            if (P.mode === 'add') {
                this.save(false, go);
                return;
            }
            if (this.panDirty) {
                this.askOpen({ title: t.unsavedTitle, lead: t.unsavedText, ok: t.unsavedDrop, alt: t.unsavedSave, danger: true }, () => {
                    this.panShut();
                    go(P.key);
                }, () => this.save(false, go));
                return;
            }
            go(P.key);
        },
        pickCover() {
            // the picker is its own island: opening it redraws the picker only, not the tree
            this.$wire.$island('mediaPicker').openImagePicker('single');
        },
        coverPicked(detail) {
            if (this.pan && detail && detail.key) {
                this.pan.d.cover = { key: detail.key, url: detail.url };
                this.pan.d.coverChanged = true;
            }
        },
        dropCover() {
            this.pan.d.cover = null;
            this.pan.d.coverChanged = true;
            // the button that held focus is hidden now: focus moves on to the empty box's «Chọn ảnh»
            this.$nextTick(() => document.getElementById('cm-cover-pick')?.focus());
        },
        // `then`: called with the category's key (and the notice of a name kept, or null) once it is saved (and
        // moved), instead of closing the drawer with a message — «Sửa trong Trình dựng trang» goes on to the builder.
        // Only the bands whose choice moved, each with the mode the drawer read when it opened: the
        // server refuses the change once the band was changed elsewhere meanwhile, so blocks nobody
        // here saw are never dropped.
        bandChanges() {
            const P = this.pan;
            const out = {};
            BANDS.forEach((b) => {
                const read = (P.node && P.node.bands && P.node.bands[b] && P.node.bands[b].mode) || 'default';
                if (P.d.bands[b] !== read) {
                    out[b] = { mode: P.d.bands[b], read };
                }
            });
            return out;
        },
        async save(again = false, then = null) {
            const P = this.pan;
            if (!P || P.saving || this.supportOnly()) {
                return;
            }
            if (this.aiBusy) {
                // saved from the unsaved-changes question while «Dịch» works: the language on its way is
                // paid for, so it is waited for and saved too; no further one is asked
                tell('ask');
                P.saving = true;
                await this.aiLanded();
                P.saving = false;
                if (this.pan !== P) {
                    return;
                }
            }
            this.pullSeo();
            P.touched = true;
            const d = P.d;
            if (!(d.names[cfg.main] || '').trim()) {
                P.lang = cfg.main;
                this.pushSeo();
                this.$nextTick(() => document.getElementById('cm-name')?.focus());
                tell('stay');
                return;
            }
            const cx = P.mode === 'edit' ? this.panCx : null;
            if (cx && !P.confirmed) {
                // the posts change section: say so and ask first, as "Chuyển đến…" does
                this.askOpen({ title: fill(t.cxSaveTitle, { section: cx.section }), lead: t.onSave, lines: this.panCxLines, ok: this.saveText }, () => {
                    P.confirmed = true;
                    this.save(again, then);
                });
                return;
            }
            const langs = cfg.locales.filter((c) => (d.names[c] || '').trim());
            const pick = (map) => Object.fromEntries(langs.map((c) => [c, String(map[c] || '').trim()]));
            const data = {
                names: pick(d.names), slugs: Object.fromEntries(langs.filter((c) => d.slugs[c] || P.mode === 'edit').map((c) => [c, d.slugs[c] || ''])),
                descriptions: pick(d.descriptions), seoTitles: pick(d.seoTitles), seoDescriptions: pick(d.seoDescriptions),
                listTemplate: d.listTemplate || null, detailTemplate: d.detailTemplate || null,
                cover: d.coverChanged ? (d.cover ? d.cover.key : '') : null,
                bands: this.bandChanges(),
                aiRead: this.aiRead(),
            };
            P.saving = true;
            P.err = null;
            let r;
            try {
                r = await this.$wire.save(cfg.section, P.key, P.mode === 'add' ? d.parent || null : null, data);
            } catch (err) {
                P.saving = false;
                P.err = websiteClosed(err) ? null : 'network';
                P.again = again;
                tell('stay');
                return;
            }
            P.saving = false;
            if (!r.ok) {
                P.err = r.reason === 'taxonomy_invalid' ? 'gone' : 'refused';
                P.errText = r.message;
                tell('stay');
                return;
            }
            // a name somebody else gave meanwhile was kept instead of the AI's: a toast of its own, until it is
            // closed, whatever the save's message is
            const notice = r.kept ? { text: r.kept, icon: 'error', stay: true, close: cfg.ai.w.close } : null;
            if (notice && !then) {
                document.dispatchEvent(new window.CustomEvent('bs-toast', { detail: notice }));
            }
            const name = data.names[cfg.main];
            this.refreshed();
            if (P.mode === 'edit' && (d.parent || null) !== (P.node.parent || null) && !this.isRootNode) {
                const pos = this.kidsOf(d.parent || null).filter((c) => c.key !== P.key).length;
                this.panShut();
                await this.$nextTick();
                const moved = await this.doMove(P.key, d.parent || null, pos, !!P.confirmed);
                if (then) {
                    then(P.key, notice);
                } else if (moved === null) {
                    this.say(fill(t.saved, { name }), 'success', { undo: true });
                }
                return;
            }
            if (then) {
                this.panShut();
                then(r.key, notice);
                return;
            }
            this.say(fill(P.mode === 'add' ? t.added : t.saved, { name }), 'success');
            if (again) {
                const keep = d.parent;
                this.panShut();
                this.$nextTick(() => {
                    this.openAdd(keep, P.child);
                });
                return;
            }
            this.panShut();
        },
        panRetry() {
            const P = this.pan;
            if (P.err === 'gone') {
                this.panShut();
                this.reload();
                return;
            }
            this.save(!!P.again);
        },

        // ---- a row's other actions --------------------------------------------------------------
        url(n) {
            return 'https://' + (cfg.bases[cfg.main] || '') + (n.slugs[cfg.main] || '');
        },
        visit(k) {
            const n = this.node(k);
            if (n) {
                window.open(this.url(n), '_blank', 'noopener');
            }
        },
        copyLink(k) {
            const n = this.node(k);
            if (!n) {
                return;
            }
            const url = this.url(n);
            const fail = () => {
                this.copyUrl = url;
                this.$nextTick(() => document.getElementById('cm-copy')?.select());
            };
            try {
                navigator.clipboard.writeText(url).then(() => this.say(fill(t.copied, { url }), 'success'), fail);
            } catch {
                fail();
            }
        },
        firstMissing(k) {
            const n = this.node(k);
            return n ? this.missing(n)[0] || null : null;
        },
        async addExample(name) {
            if (this.supportOnly() || this.sectionClosed()) {
                return;
            }
            let r;
            try {
                r = await this.$wire.save(cfg.section, null, null, { names: { [cfg.main]: name }, slugs: {}, descriptions: {}, seoTitles: {}, seoDescriptions: {} });
            } catch (err) {
                this.lost(err, () => this.addExample(name));
                return;
            }
            if (!r.ok) {
                this.refused(r);
                return;
            }
            this.refreshed();
            this.say(fill(t.example, { name }), 'success');
        },
    };
});
