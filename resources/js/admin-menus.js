// The Trình đơn screen (Alpine.data 'bsMenus'): the menu being edited is a draft kept here until
// "Lưu" sends it whole ($wire.saveDraft). The item tree is the shared tree (<x-bs-admin::tree
// local>, admin-tree.js): it drags, moves by keyboard and by the ⋮ menu, and hands each move to
// treeMove() here; undo / redo (one history, makeHistory) cover every change to the draft. The
// add panel, the inline editor, "Chuyển đến…" and the "Khách sẽ thấy" preview work on the same
// draft. Menus, areas and "Tự thêm trang mới" are saved at once by their own calls. Every key is
// the ulid the server gave (or "new:…" for a row not saved yet); labels and descriptions are shown
// as text only (x-text), never as HTML.
import { fill, kidsOf, makeHistory, treeGuides } from './admin-tree-dnd.js';
import { guardLeave } from './admin-leave.js';

const HIST_MAX = 50;
const ISSUES_SHOWN = 3;
const BADGES = ['new', 'hot', 'sale', 'soon'];

const clone = (v) => JSON.parse(JSON.stringify(v));
const fold = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd').replace(/Đ/g, 'D').toLowerCase();

function emptyOptions() {
    return { hidden: false, new_tab: false, icon: null, description: {}, cta: false, mega: null, badge: null, device: 'all' };
}

// Whether the website has dropped a badge ending at `until`, the same moment it does: a saved end is
// an instant (UTC ISO); a day just typed ('2026-12-31') is the last day it shows, counted on the
// website's clock (`zone`). An end that cannot be read is dropped too.
export function badgeExpired(until, zone, now = Date.now()) {
    if (!until) {
        return false;
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(until)) {
        return until < new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
    }
    const at = Date.parse(until);
    return Number.isNaN(at) || at < now;
}

// The last day a badge shows, for its date field: a saved end is an instant, so its day is read on the
// website's clock; a day just typed stays as it is, and an end that cannot be read leaves the field empty.
export function badgeDay(until, zone) {
    if (!until || /^\d{4}-\d{2}-\d{2}$/.test(until)) {
        return until || '';
    }
    const at = Date.parse(until);
    return Number.isNaN(at) ? '' : new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(at);
}

// The keys of the rows under a hidden row, at any level (`items` in display order, parents first).
export function underHidden(items) {
    const hidden = new Set();
    const under = new Set();
    items.forEach((it) => {
        if (it.parent && (hidden.has(it.parent) || under.has(it.parent))) {
            under.add(it.key);
        }
        if (it.options.hidden) {
            hidden.add(it.key);
        }
    });
    return under;
}

// How many levels the menu takes in a place (`items` in display order). One that opens large panels
// (`panels`) draws what is under a panel item inside the panel, so those rows do not count there.
export function deepestLevel(items, panels) {
    const rows = new Map();
    let deep = 0;
    items.forEach((it) => {
        const up = it.parent ? rows.get(it.parent) : null;
        const level = up ? up.level + 1 : 1;
        const covered = !!up && up.covers;
        rows.set(it.key, { level, covers: covered || (panels && !!it.options.mega) });
        if (!covered) {
            deep = Math.max(deep, level);
        }
    });
    return deep;
}

// How long an item's short description may run before the screen warns (the website shows about that
// much before it cuts the rest): the intro of a top-level item (depth 0) 200 letters, the small line
// under an item below it 90. Only a suggestion: the server's ceiling is MenuItemOptions::DESCRIPTION_MAX.
export function descMaxOf(depth) {
    return depth === 0 ? 200 : 90;
}

// What a typed address becomes: {ok, url, note} or {ok: false, msg}.
export function normUrl(raw, t) {
    const v = String(raw || '').trim().replace(/\s+/g, '');
    if (!v) {
        return { ok: false, msg: '' };
    }
    if (/^(javascript|data|vbscript):/i.test(v)) {
        return { ok: false, msg: t.urlBad };
    }
    if (/^\/(?!\/)/.test(v) || /^https?:\/\/[^/\s]+\.[^/\s]+/i.test(v)) {
        return { ok: true, url: v };
    }
    if (/^(mailto:|tel:)/i.test(v)) {
        return { ok: true, url: v };
    }
    if (/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(v)) {
        return { ok: true, url: 'mailto:' + v, note: t.urlMail };
    }
    const digits = v.replace(/[.\-()]/g, '');
    if (/^\+?\d{8,15}$/.test(digits)) {
        return { ok: true, url: 'tel:' + digits, note: t.urlTel };
    }
    if (/^[a-z0-9-]+(\.[a-z0-9-]+)+(\/.*)?$/i.test(v)) {
        return { ok: true, url: 'https://' + v, note: t.urlHttps };
    }
    return { ok: false, msg: t.urlBad };
}

// What "Lưu" sends (ApplyMenuDraft): items = the draft in display order, saved = key → the saved
// row's signature ([parent, link, labels, options] as JSON), version = the token the draft was
// built on. Every live row is named once in `tree`; a removed row and the rows under it are in
// `removes`; a label cleared in a language is sent as '' so the server clears it; a row not saved
// yet keeps its "new:…" key.
export function buildDraft(items, saved, version) {
    const here = new Set(items.map((it) => it.key));
    const creates = [];
    const updates = [];
    items.forEach((it) => {
        const labels = { ...it.labels };
        if (!(it.key in saved)) {
            creates.push({ key: it.key, link: it.link, labels, options: it.options });
            return;
        }
        const [, link, oldLabels, options] = JSON.parse(saved[it.key]);
        const up = { key: it.key };
        if (JSON.stringify(link) !== JSON.stringify(it.link)) {
            up.link = it.link;
        }
        if (JSON.stringify(oldLabels) !== JSON.stringify(it.labels)) {
            Object.keys(oldLabels).forEach((l) => {
                if (!(l in labels)) {
                    labels[l] = '';
                }
            });
            up.labels = labels;
        }
        if (JSON.stringify(options) !== JSON.stringify(it.options)) {
            up.options = it.options;
        }
        if (Object.keys(up).length > 1) {
            updates.push(up);
        }
    });
    return {
        version,
        tree: items.map((it) => ({ key: it.key, parent: it.parent || null })),
        creates,
        updates,
        removes: Object.keys(saved).filter((k) => !here.has(k)),
    };
}

// The icon picker's groups ({group, icons: [{name, label, words}]}) for what is typed: every group
// with icons when nothing is, else one group of the matches (an icon listed in two groups once),
// named by `hits` (":n biểu tượng khớp"), or none. A match is a label, a name or a search word that
// holds the typed words, accents and case ignored.
export function iconGroupsOf(groups, q, hits) {
    const qq = fold(String(q || '').trim());
    if (!qq) {
        return groups.filter((g) => g.icons.length);
    }
    const seen = new Set();
    const found = groups
        .flatMap((g) => g.icons)
        .filter((ic) => fold(ic.label).includes(qq) || ic.name.includes(qq) || fold(ic.words || '').includes(qq))
        .filter((ic) => !seen.has(ic.name) && seen.add(ic.name));
    return found.length ? [{ group: fill(hits, { n: found.length }), icons: found }] : [];
}

// The icon that suits an item's name, or '': the icon whose search words hold the longest run of
// the name's whole words in a row (accents and case ignored; "Đối tác" is "đối tác", never "đổi
// trả"), a lone word counting only from three letters. On a tie the run with more letters wins,
// then the first icon in picker order.
export function suggestIconOf(groups, label) {
    const words = (s) => fold(s).split(/[^a-z0-9]+/).filter(Boolean);
    const name = words(String(label || ''));
    if (!name.length) {
        return '';
    }
    let best = '';
    let top = [0, 0];
    groups.forEach((g) => g.icons.forEach((ic) => {
        const kw = words(ic.words || '');
        for (let i = 0; i < name.length; i++) {
            for (let j = 0; j < kw.length; j++) {
                let n = 0;
                let chars = 0;
                while (i + n < name.length && j + n < kw.length && name[i + n] === kw[j + n]) {
                    chars += name[i + n].length;
                    n++;
                }
                if ((n > 1 || chars > 2) && (n > top[0] || (n === top[0] && chars > top[1]))) {
                    top = [n, chars];
                    best = ic.name;
                }
            }
        }
    }));
    return best;
}

// The icon the phone menu would draw by itself for a row with none chosen, or '' (the same rule as
// MenuIconGuess::for, and the same answers: tests/js/admin-menus.test.mjs and MenuIconGuessTest hold
// the same cases). `kinds` is the icon of each special link kind (MenuIconGuess::KIND), tried first;
// then the words of the name against every language's keyword list of each icon (`ic.kw`, one text
// per language, so a run never spans two languages). Nobody checks this icon before it reaches the
// website, so it is strict: a run counts only when it is two or more words, or when the whole name is
// one word of four or more letters. A keyword of two or more Japanese/Chinese characters counts when
// the name contains it anywhere, scoring as one word of that many letters. The longest run wins, then
// more letters, then the first icon in picker order.
export function autoIconOf(groups, kinds, link, label) {
    if (link && link.type === 'special' && kinds && kinds[link.key]) {
        return kinds[link.key];
    }
    const words = (s) => fold(s).split(/[^a-z0-9]+/).filter(Boolean);
    const name = words(String(label || ''));
    const composed = String(label || '').normalize('NFC').toLowerCase();
    const unspaced = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}]/u;
    let best = '';
    let top = [0, 0];
    const beats = (n, chars) => n > top[0] || (n === top[0] && chars > top[1]);
    const seen = new Set();
    groups.forEach((g) => g.icons.forEach((ic) => {
        if (seen.has(ic.name)) {
            return;
        }
        seen.add(ic.name);
        (ic.kw || []).forEach((text) => {
            const kw = words(text);
            for (let i = 0; i < name.length; i++) {
                for (let j = 0; j < kw.length; j++) {
                    let n = 0;
                    let chars = 0;
                    while (i + n < name.length && j + n < kw.length && name[i + n] === kw[j + n]) {
                        chars += name[i + n].length;
                        n++;
                    }
                    if ((n > 1 || (name.length === 1 && chars >= 4)) && beats(n, chars)) {
                        top = [n, chars];
                        best = ic.name;
                    }
                }
            }
            String(text).split(/\s+/).filter(Boolean).forEach((tok) => {
                const w = tok.normalize('NFC').toLowerCase();
                const chars = [...w].length;
                if (chars >= 2 && unspaced.test(w) && composed.includes(w) && beats(1, chars)) {
                    top = [1, chars];
                    best = ic.name;
                }
            });
        });
    }));
    return best;
}

// The rows that point at something no longer there (the source was deleted for good), in order.
// A source in the trash or not published yet is not one: it can come back.
export function goneKeysOf(items) {
    return items.filter((it) => it.source && it.source.state === 'gone').map((it) => it.key);
}

// Every row "Gỡ N mục không còn" takes: the gone rows and every row under one of them (those leave
// with their parent, as remove() does), each once, in order.
export function goneSpanOf(items) {
    const gone = new Set(goneKeysOf(items));
    const parentOf = Object.fromEntries(items.map((it) => [it.key, it.parent]));
    const under = (k) => {
        for (let p = parentOf[k]; p; p = parentOf[p]) {
            if (gone.has(p)) {
                return true;
            }
        }
        return false;
    };
    return items.filter((it) => gone.has(it.key) || under(it.key)).map((it) => it.key);
}

// Whether an area shows no menu at all in the main language (the screen marks it "Chưa dùng trình đơn
// nào"): it has no menu of its own, follows an area that has none, and is not the phone menu, which
// shows the main menu while it has none of its own (PageChrome mobileMenu).
export function areaEmptyOf(areas, area, main) {
    const shown = (a, hops) => {
        const s = (a && a.shows && a.shows[main]) || {};
        if (s.menu) {
            return true;
        }
        if (s.follows && hops > 0) {
            return shown(areas.find((x) => x.key === s.follows), hops - 1);
        }
        return false;
    };
    // the website follows one hop only (MenuResolver), so the screen does too
    if (shown(area, 1)) {
        return false;
    }
    return !(area.key === 'handheld' && shown(areas.find((x) => x.key === 'primary'), 1));
}

// The rows the shared tree draws from the draft: each with its level, its place among its siblings
// and its guide lines (the fields of a TreeRows entry). While a filter is on, the matches stand flat,
// in order, and cannot be moved.
export function treeRowsOf(items, flat = false) {
    const dep = {};
    const size = {};
    const pos = {};
    items.forEach((it) => {
        const p = it.parent || '';
        dep[it.key] = it.parent && dep[it.parent] !== undefined ? dep[it.parent] + 1 : 0;
        size[p] = (size[p] || 0) + 1;
        pos[it.key] = size[p];
    });
    const kids = {};
    items.forEach((it) => {
        if (it.parent) {
            kids[it.parent] = (kids[it.parent] || 0) + 1;
        }
    });
    if (flat) {
        return items.map((it, i) => ({ it, k: it.key, parent: null, lv: 1, kids: 0, pos: i + 1, size: items.length, guides: [] }));
    }
    const guides = treeGuides(items.map((it) => dep[it.key] + 1));
    return items.map((it, i) => ({
        it,
        k: it.key,
        parent: it.parent || null,
        lv: dep[it.key] + 1,
        kids: kids[it.key] || 0,
        pos: pos[it.key],
        size: size[it.parent || ''],
        guides: guides[i],
    }));
}

// Loaded by the shared lazy loader after Alpine has started, so the part registers at once (tests import the pure helpers
// above without a browser).
if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsMenus', (cfg) => {
        const t = cfg.texts;
        // Outside Alpine's reactive state: the history, timers.
        let history = makeHistory({ max: HIST_MAX });
        let searchTimer = null;
        let seq = 0;
        let toastSeq = 0;
        let offLeave = null; // takes the leave guard off when the screen goes

        return {
            screen: 'loading', // loading · error · data
            support: !!cfg.support, // support staff signed in for a member: the screen only looks
            saveBusy: false,
            saveErr: false,
            d: null, // the load() answer without the open menu
            menu: null, // the open menu: {key, name, autoAdd, version, limits, trash}
            items: [], // the draft, in display order: {key, parent, link, labels, options, source}
            saved: '{}', // key → JSON of each saved row, to tell what changed
            savedOrder: '',
            histN: 0,
            futN: 0,
            loc: cfg.main,
            sel: null,
            renaming: null,
            renameVal: '',
            treeOn: 0, // bumped when the tree starts: what reads the tree's folding reads it again
            q: '',
            filter: 'all',
            trashOpen: false,
            issues: [],
            issuesAll: false,
            fold2: { check: true, areas: true, auto: true }, // the side cards start folded; the tree stays open
            advOn: false,
            devOn: false,
            device: 'pc',
            pvOpen: null,
            tab: 'page',
            search: '',
            results: [],
            listed: false, // the open tab's list has answered: only then can it be called empty
            searching: false,
            picked: {},
            addTo: 'end',
            newLabel: '',
            newUrl: '',
            iconOpen: false,
            iconQ: '',
            mv: null,
            ask: null,
            toast: null,
            live: '',

            init() {
                this.take(cfg.initial);
                offLeave = guardLeave({ dirty: () => this.dirty().n > 0 });
            },
            destroy() {
                if (offLeave) {
                    offLeave();
                }
            },

            // ---- loading ------------------------------------------------------------------------
            take(res) {
                if (!res || !res.ok) {
                    this.screen = 'error';
                    return;
                }
                const { menu, ...rest } = res;
                this.d = rest;
                if (!rest.locales.some((l) => l.code === this.loc)) {
                    this.loc = cfg.main;
                }
                this.open(menu);
                this.screen = 'data';
                this.check();
            },
            open(menu) {
                this.sel = null;
                this.trashOpen = false;
                history = makeHistory({ max: HIST_MAX });
                this.histN = 0;
                this.futN = 0;
                if (!menu) {
                    this.menu = null;
                    this.items = [];
                    this.saved = '{}';
                    this.savedOrder = '';
                    return;
                }
                const { items, ...head } = menu;
                this.menu = head;
                this.items = items.map((it) => ({ ...it, labels: { ...it.labels }, options: { ...emptyOptions(), ...it.options } }));
                this.markSaved();
            },
            markSaved() {
                const map = {};
                this.items.forEach((it) => { map[it.key] = this.sig(it); });
                this.saved = JSON.stringify(map);
                this.savedOrder = this.order();
            },
            // null opens the menu the screen opens on first (the server picks it, as on the first draw).
            async reload(key = this.menu?.key ?? null) {
                this.screen = this.d ? this.screen : 'loading';
                try {
                    const res = await this.$wire.load(key);
                    if (!res.ok && key) {
                        this.take(await this.$wire.load(null));
                        return;
                    }
                    this.take(res);
                } catch {
                    this.screen = 'error';
                }
            },
            async check() {
                try {
                    const res = await this.$wire.selfCheck(this.menu ? this.menu.key : null);
                    this.issues = res.ok ? res.issues : [];
                } catch {
                    this.issues = [];
                }
            },

            // ---- reading the draft --------------------------------------------------------------
            item(k) {
                return this.items.find((it) => it.key === k) || null;
            },
            locName(code) {
                const l = this.d ? this.d.locales.find((x) => x.code === code) : null;
                return l ? l.name : String(code).toUpperCase();
            },
            /** The short name every list and editor gives a language («Anh»). */
            locShort(code) {
                return cfg.shorts[code] || String(code).toUpperCase();
            },
            get multi() {
                return !!this.d && this.d.locales.length > 1;
            },
            get onMain() {
                return this.loc === cfg.main;
            },
            special(key) {
                return (this.d ? this.d.specials : []).find((s) => s.key === key) || null;
            },
            fallbackName(it) {
                if (!it) {
                    return '';
                }
                if (it.link.type === 'special') {
                    const s = this.special(it.link.key);
                    return s ? s.label : it.link.key;
                }
                if (it.link.type === 'url') {
                    return it.link.url || '';
                }
                return it.source && it.source.title ? it.source.title : '';
            },
            label(it, loc = this.loc) {
                return it && it.labels[loc] ? it.labels[loc] : '';
            },
            name(it) {
                return this.label(it) || this.label(it, cfg.main) || this.fallbackName(it) || t.noName;
            },
            kind(it) {
                if (it.link.type === 'url') {
                    return 'url';
                }
                if (it.link.type === 'special') {
                    return 'special';
                }
                return it.source ? it.source.kind : it.link.type;
            },
            kindName(it) {
                return t.kinds[this.kind(it)] || '';
            },
            depthMap() {
                const dep = {};
                this.items.forEach((it) => { dep[it.key] = it.parent && dep[it.parent] !== undefined ? dep[it.parent] + 1 : 0; });
                return dep;
            },
            childrenOf(k) {
                return this.items.filter((it) => (it.parent || null) === k);
            },
            hasKids(k) {
                return this.items.some((it) => it.parent === k);
            },
            block(k) {
                // k and everything under it: a contiguous run in display order
                const i = this.items.findIndex((it) => it.key === k);
                if (i < 0) {
                    return [];
                }
                const dep = this.depthMap();
                let j = i + 1;
                while (j < this.items.length && dep[this.items[j].key] > dep[k]) {
                    j++;
                }
                return this.items.slice(i, j);
            },
            spanOf(k) {
                const dep = this.depthMap();
                return this.block(k).reduce((h, it) => Math.max(h, dep[it.key] - dep[k] + 1), 1);
            },
            get maxDepth() {
                return this.menu && this.menu.limits ? this.menu.limits.depth : 3;
            },
            treeRows() {
                const dep = this.depthMap();
                return this.items.map((it) => ({ k: it.key, parent: it.parent || null, lv: dep[it.key] + 1 }));
            },
            srcState(it) {
                return it.source && it.source.state !== 'live' ? it.source.state : null;
            },
            untranslated(it) {
                return !this.onMain && !this.label(it);
            },
            overDeep(it, dep) {
                return dep[it.key] + 1 > this.maxDepth;
            },
            needsLook(it, dep) {
                return !!this.srcState(it) || (it.source && it.source.untranslated && it.source.untranslated.length > 0) || this.overDeep(it, dep);
            },
            get filtering() {
                return this.q.trim() !== '' || this.filter !== 'all';
            },
            filters() {
                const dep = this.depthMap();
                const list = [
                    { k: 'all', l: t.fAll, n: this.items.length, title: t.fAllTip },
                    { k: 'issue', l: t.fIssue, n: this.items.filter((it) => this.needsLook(it, dep)).length, title: t.fIssueTip },
                    { k: 'hidden', l: t.fHidden, n: this.items.filter((it) => it.options.hidden).length, title: t.fHiddenTip },
                ];
                if (!this.onMain) {
                    list.push({ k: 'untr', l: fill(t.fUntr, { code: this.locShort(this.loc) }), n: this.items.filter((it) => this.untranslated(it)).length, title: fill(t.fUntrTip, { lang: this.locName(this.loc) }) });
                }
                return list;
            },
            rows() {
                const dep = this.depthMap();
                const under = underHidden(this.items);
                if (!this.filtering) {
                    return treeRowsOf(this.items).map((r) => this.rowOf(r, dep, under));
                }
                const q = fold(this.q.trim());
                const hits = this.items.filter((it) => {
                    if (q && !fold(this.name(it)).includes(q)) {
                        return false;
                    }
                    if (this.filter === 'issue') {
                        return this.needsLook(it, dep);
                    }
                    if (this.filter === 'hidden') {
                        return it.options.hidden;
                    }
                    if (this.filter === 'untr') {
                        return this.untranslated(it);
                    }
                    return true;
                });
                return treeRowsOf(hits, true).map((r) => this.rowOf(r, dep, under));
            },
            rowOf(r, dep, under) {
                const it = r.it;
                const state = this.srcState(it);
                return {
                    ...r,
                    name: this.name(it),
                    state,
                    stateLabel: state ? t.state[state] : '',
                    untr: it.source && it.source.untranslated && it.source.untranslated.length > 0,
                    deep: this.overDeep(it, dep),
                    underHidden: !it.options.hidden && under.has(it.key),
                    unsaved: this.isChanged(it),
                    src: this.kindName(it).charAt(0).toUpperCase() + this.kindName(it).slice(1),
                };
            },
            srcText(it) {
                if (it.link.type === 'url') {
                    return it.link.url;
                }
                if (it.link.type === 'special') {
                    return t.kinds.special;
                }
                return it.source && it.source.slug ? '/' + it.source.slug : this.kindName(it);
            },
            isChanged(it) {
                const saved = JSON.parse(this.saved);
                return !(it.key in saved) || this.body(saved[it.key]) !== this.body(it);
            },
            // what a row says (link, labels, options), without where it sits
            body(v) {
                return typeof v === 'string' ? JSON.stringify(JSON.parse(v).slice(1)) : JSON.stringify([v.link, v.labels, v.options]);
            },
            sig(it) {
                return JSON.stringify([it.parent || null, it.link, it.labels, it.options]);
            },
            order() {
                return this.items.map((it) => it.key + '<' + (it.parent || '')).join(',');
            },
            dirty() {
                const saved = JSON.parse(this.saved);
                let changed = 0;
                let added = 0;
                const here = {};
                this.items.forEach((it) => {
                    here[it.key] = true;
                    if (!(it.key in saved)) {
                        added++;
                    } else if (this.body(saved[it.key]) !== this.body(it)) {
                        changed++;
                    }
                });
                const removed = Object.keys(saved).filter((k) => !here[k]).length;
                const moved = this.order() !== this.savedOrder && !added && !removed;
                const parts = [];
                if (changed) {
                    parts.push(fill(t.dEdited, { n: changed }));
                }
                if (added) {
                    parts.push(fill(t.dAdded, { n: added }));
                }
                if (removed) {
                    parts.push(fill(t.dRemoved, { n: removed }));
                }
                if (moved) {
                    parts.push(t.dOrder);
                }
                return { n: changed + added + removed + (moved ? 1 : 0), text: parts.join(' · ') };
            },
            get saveLabel() {
                const n = this.dirty().n;
                return n ? fill(t.saveN, { n }) : t.save;
            },

            // ---- history ------------------------------------------------------------------------
            snap() {
                return JSON.stringify(this.items);
            },
            change(fn, keepSel = true) {
                if (this.saveBusy || this.locked()) {
                    return; // the editing area is inert while "Lưu" runs; nothing slips in
                }
                const before = this.snap();
                fn();
                if (this.snap() !== before) {
                    history.record(before, 'do');
                    this.histN = history.undoSize;
                    this.futN = 0;
                    this.dropUndoOffers();
                }
                if (!keepSel && this.sel && !this.item(this.sel)) {
                    this.sel = null;
                }
            },
            undo() {
                const prev = this.saveBusy ? null : history.takeUndo();
                if (!prev) {
                    return;
                }
                const k = this.focusedRow();
                history.record(this.snap(), 'undo');
                this.items = JSON.parse(prev);
                this.after(t.undone, k);
            },
            redo() {
                const next = this.saveBusy ? null : history.takeRedo();
                if (!next) {
                    return;
                }
                const k = this.focusedRow();
                history.record(this.snap(), 'redo');
                this.items = JSON.parse(next);
                this.after(t.redone, k);
            },
            after(text, k = null) {
                this.histN = history.undoSize;
                this.futN = history.redoSize;
                if (this.sel && !this.item(this.sel)) {
                    this.sel = null;
                }
                this.live = text;
                this.toastClose();
                this.dropUndoOffers();
                if (k && this.item(k)) {
                    this.focusItem(k, true);
                }
            },
            // The row holding the keyboard focus, if any.
            focusedRow() {
                const row = document.activeElement && document.activeElement.closest('#mn-tree [data-tree-row]');
                return row ? row.dataset.k : null;
            },
            reset() {
                this.ask = {
                    title: t.resetTitle,
                    body: fill(t.resetBody, { what: this.dirty().text }),
                    ok: t.resetOk,
                    run: () => this.reload(), // the saved menu again, with a fresh history
                };
            },

            // ---- editing rows -------------------------------------------------------------------
            set(k, fn) {
                this.change(() => {
                    const it = this.item(k);
                    if (it) {
                        fn(it);
                    }
                });
            },
            setLabel(k, v) {
                this.set(k, (it) => { it.labels = { ...it.labels, [this.loc]: v }; });
            },
            setOpt(k, name, v) {
                this.set(k, (it) => { it.options = { ...it.options, [name]: v }; });
            },
            setDesc(k, v) {
                this.set(k, (it) => { it.options = { ...it.options, description: { ...it.options.description, [this.loc]: v } }; });
            },
            // The source's own short text in this language, offered while the item has none.
            descSrc(it) {
                return it.source && it.source.summary && !this.desc(it) ? it.source.summary[this.loc] || '' : '';
            },
            descFromSource(k) {
                const it = this.item(k);
                const text = it ? this.descSrc(it) : '';
                if (text) {
                    this.setDesc(k, text);
                    this.notify(fill(t.descTaken, { name: it.source.title || this.name(it) }), true);
                }
            },
            setUrl(k, v) {
                this.set(k, (it) => { it.link = { type: 'url', url: v.trim() }; });
            },
            // The source's own edit screen (pages, posts, products), or null when it has none.
            srcEdit(it) {
                const tpl = it.link.ref && it.source && it.source.state !== 'gone' ? (cfg.edit || {})[it.link.type] : null;
                return tpl ? tpl.replace('__REF__', encodeURIComponent(it.link.ref)) : null;
            },
            editUrl(k, raw) {
                const r = normUrl(raw, t);
                if (r.ok) {
                    this.setUrl(k, r.url);
                } else {
                    this.fail(r.msg);
                }
            },
            setBadge(k, kind) {
                this.set(k, (it) => {
                    it.options = { ...it.options, badge: BADGES.includes(kind) ? { kind, until: it.options.badge ? it.options.badge.until : null } : null };
                });
            },
            setBadgeUntil(k, v) {
                this.set(k, (it) => {
                    if (it.options.badge) {
                        it.options = { ...it.options, badge: { ...it.options.badge, until: v || null } };
                    }
                });
            },
            setMega(k, on) {
                this.setOpt(k, 'mega', on ? { type: 'columns', columns: 3 } : null);
            },
            setCols(k, n) {
                this.setOpt(k, 'mega', { type: 'columns', columns: parseInt(n, 10) || 3 });
            },
            // How the large panel is built: columns of the children ('cols') or a shared block ('block').
            megaKind(it) {
                return it && it.options.mega && it.options.mega.type === 'block' ? 'block' : 'cols';
            },
            setMegaKind(k, kind) {
                this.setOpt(k, 'mega', kind === 'block' ? { type: 'block', block: null } : { type: 'columns', columns: 3 });
            },
            setMegaBlock(k, key) {
                this.setOpt(k, 'mega', { type: 'block', block: key || null });
            },
            // The shared blocks a large panel may show (the "menu" region, plus any one already chosen).
            panelBlocks() {
                return (this.menu && this.menu.blocks) || [];
            },
            blockOf(key) {
                return key ? this.panelBlocks().find((b) => b.key === key) || null : null;
            },
            blockLabel(b) {
                return b.name + (b.draft ? t.blockDraft : '');
            },
            // «Dựng khối mới» / «Mở Khối dùng chung»: the shared blocks screen at the large panel region;
            // unsaved rows ask first (save, or go without saving).
            openBlocks() {
                const url = cfg.blocks;
                if (!url) {
                    return;
                }
                const go = () => {
                    if (window.Livewire && window.Livewire.navigate) {
                        window.Livewire.navigate(url);
                    } else {
                        window.location.href = url;
                    }
                };
                if (!this.dirty().n) {
                    go();
                    return;
                }
                this.ask = {
                    title: t.blocksTitle,
                    body: t.blocksBody,
                    ok: t.leaveSave,
                    alt: t.leaveDrop,
                    run: async () => { await this.save(); if (!this.dirty().n) { go(); } },
                    altRun: go,
                };
            },
            pick(k) {
                if (this.locked()) {
                    return;
                }
                this.sel = this.sel === k ? null : k;
                this.iconOpen = false;
                if (this.sel) {
                    this.$nextTick(() => {
                        const el = document.getElementById('mn-ed-label');
                        if (el) {
                            el.focus();
                        }
                    });
                }
            },
            closeEditor() {
                const k = this.sel;
                this.sel = null;
                this.focusItem(k);
            },
            labelErr(it) {
                return this.onMain && !this.label(it) && !this.fallbackName(it);
            },
            descMax(it) {
                return descMaxOf(this.depthMap()[it.key]);
            },
            // The intro of a top-level item, or the small line under one below it (placeholder and hint follow).
            descTop(it) {
                return this.depthMap()[it.key] === 0;
            },
            canMega(it) {
                const dep = this.depthMap();
                return dep[it.key] === 0 && !!(this.menu && this.menu.limits && this.menu.limits.mega);
            },
            remove(k) {
                const it = this.item(k);
                if (!it || this.locked()) {
                    return;
                }
                const name = this.name(it);
                const n = this.block(k).length - 1;
                const run = () => {
                    this.change(() => {
                        const gone = new Set(this.block(k).map((x) => x.key));
                        this.items = this.items.filter((x) => !gone.has(x.key));
                    }, false);
                    if (this.sel === k) {
                        this.sel = null;
                    }
                    this.notify(fill(n ? t.removedKids : t.removed, { name, n }), true);
                };
                if (n) {
                    this.ask = { title: fill(t.removeKidsTitle, { n }), body: fill(t.removeKidsBody, { name, n }), ok: t.removeKidsOk, danger: true, run };
                } else {
                    run();
                }
            },
            // Links that followed a page to its new address by themselves ("Đã tự sửa N liên kết").
            get fixedN() {
                return this.items.filter((it) => it.source && it.source.moved).length;
            },
            // "Gỡ N mục không còn": every row whose source is gone, at once, after a confirm that names
            // them; like remove(), they leave the draft and go to the trash on "Lưu".
            get goneKeys() {
                return goneKeysOf(this.items);
            },
            removeGone() {
                const keys = this.goneKeys;
                if (keys.length < 2 || this.locked()) {
                    return;
                }
                const n = keys.length;
                const names = keys.map((k) => this.name(this.item(k)));
                const list = names.slice(0, 3).join(', ') + (names.length > 3 ? ', …' : '');
                const gone = new Set(goneSpanOf(this.items));
                const kids = gone.size - n; // the rows under a gone row leave with it, as remove() does
                const run = () => {
                    this.change(() => {
                        this.items = this.items.filter((x) => !gone.has(x.key));
                    }, false);
                    if (this.sel && !this.item(this.sel)) {
                        this.sel = null;
                    }
                    this.notify(fill(t.goneRemoved, { n }), true);
                };
                this.ask = { title: fill(t.goneTitle, { n }), body: fill(t.goneBody, { n, list }) + (kids ? ' ' + fill(t.goneKids, { k: kids }) : ''), ok: fill(t.goneOk, { n }), danger: true, run };
            },
            toggleHide(k) {
                const it = this.item(k);
                if (!it || this.locked()) {
                    return;
                }
                this.setOpt(k, 'hidden', !it.options.hidden);
                this.notify(fill(it.options.hidden ? t.hiddenNow : t.shownNow, { name: this.name(it) }), true);
            },
            revert(k) {
                const saved = JSON.parse(this.saved);
                if (!(k in saved)) {
                    return;
                }
                const [, link, labels, options] = JSON.parse(saved[k]);
                this.set(k, (it) => { it.link = link; it.labels = labels; it.options = options; });
            },
            async copy(k) {
                const it = this.item(k);
                if (this.locked()) {
                    return;
                }
                if (this.dirty().n) {
                    // copying works on the saved menu: a draft with changes is refused (draft_stale)
                    this.fail(t.copyNeedsSave);
                    return;
                }
                const res = await this.server(() => this.$wire.copyItem(this.menu.key, k, this.menu.version));
                if (res) {
                    await this.reload();
                    this.notify(fill(t.copied, { name: this.name(it) }));
                    this.focusItem(res.item);
                }
            },

            // ---- moves --------------------------------------------------------------------------
            canPlace(k, lv) {
                const h = this.spanOf(k);
                if (lv + h - 1 > this.maxDepth) {
                    return { ok: false, label: fill(t.tooDeep, { max: this.maxDepth }), why: fill(t.tooDeep, { max: this.maxDepth }) };
                }
                return null;
            },
            place(k, parent, pos) {
                // Move k with what is under it: under parent (null = top level), at pos among its other children.
                const blockRows = this.block(k);
                const rest = this.items.filter((x) => !blockRows.includes(x));
                const sib = rest.filter((x) => (x.parent || null) === parent);
                let at;
                if (pos < sib.length) {
                    at = rest.indexOf(sib[pos]);
                } else if (sib.length) {
                    const last = sib[sib.length - 1];
                    const tmp = this.items;
                    this.items = rest;
                    const lb = this.block(last.key);
                    this.items = tmp;
                    at = rest.indexOf(lb[lb.length - 1]) + 1;
                } else {
                    at = parent ? rest.findIndex((x) => x.key === parent) + 1 : rest.length;
                }
                blockRows[0].parent = parent;
                rest.splice(at, 0, ...blockRows);
                this.items = rest;
            },
            // The shared tree's move (drag, Alt + arrows, the ⋮ menu): null when done, else the reason.
            treeMove(k, parent, pos) {
                if (this.support) {
                    return t.supWhy;
                }
                if (this.filtering) {
                    return t.noMoveFiltered;
                }
                if (!this.item(k)) {
                    return t.no.gone;
                }
                const why = this.canPlace(k, parent ? this.depthMap()[parent] + 2 : 1);
                if (why) {
                    return why.why;
                }
                this.change(() => this.place(k, parent, pos));
                return null;
            },
            keys(e) {
                if (e.defaultPrevented) {
                    return; // the tree took it (its own Ctrl+Z, Esc during a drag)
                }
                const tag = (e.target.tagName || '').toLowerCase();
                const typing = tag === 'input' || tag === 'textarea' || tag === 'select' || e.target.isContentEditable;
                if ((e.ctrlKey || e.metaKey) && !typing && e.key.toLowerCase() === 'z') {
                    e.preventDefault();
                    if (e.shiftKey) {
                        this.redo();
                    } else {
                        this.undo();
                    }
                } else if ((e.ctrlKey || e.metaKey) && !typing && e.key.toLowerCase() === 'y') {
                    e.preventDefault();
                    this.redo();
                } else if (e.key === 'Escape') {
                    this.escape();
                }
            },
            escape() {
                if (this.ask || this.mv) {
                    return; // the dialog closes itself
                }
                if (this.iconOpen) {
                    this.iconOpen = false;
                } else if (this.renaming) {
                    this.renaming = null;
                } else if (this.sel) {
                    this.closeEditor();
                }
            },
            focusItem(k, keepButton = false) {
                if (!k) {
                    return;
                }
                this.$nextTick(() => {
                    const row = document.querySelector('#mn-tree [data-tree-row][data-k="' + k + '"]');
                    if (!row) {
                        return;
                    }
                    row.scrollIntoView({ block: 'nearest' });
                    if (keepButton && row.contains(document.activeElement)) {
                        return;
                    }
                    const b = row.querySelector('[data-tree-name]');
                    if (b) {
                        b.focus();
                    }
                });
            },
            // The shared tree's own state (its folding), or null before it is drawn.
            tree() {
                // null until the tree's own x-data has started (before that $data is this screen's)
                const el = document.getElementById('mn-tree');
                const tr = el ? window.Alpine.$data(el) : null;
                return tr && typeof tr.openTo === 'function' ? tr : null;
            },
            openItem(k) {
                const tr = this.tree();
                if (tr && k) {
                    tr.expand(k);
                }
            },
            get anyShut() {
                void this.treeOn;
                const tr = this.tree();
                return tr ? tr.anyFolded() : false;
            },
            foldRows() {
                const tr = this.tree();
                if (tr) {
                    tr.foldAll(!tr.anyFolded());
                }
            },

            // "Chuyển đến…"
            mvOpen(k) {
                if (this.locked()) {
                    return;
                }
                this.mv = { k, q: '', pick: null };
                this.$nextTick(() => {
                    const el = document.getElementById('mn-mv-q');
                    if (el) {
                        el.focus();
                    }
                });
            },
            mvOptions() {
                if (!this.mv) {
                    return [];
                }
                const k = this.mv.k;
                const dep = this.depthMap();
                const inside = new Set(this.block(k).map((x) => x.key));
                const h = this.spanOf(k);
                const q = fold(this.mv.q.trim());
                const out = [{ key: '@top', name: t.mvTop, sub: this.item(k).parent ? t.mvTopSub : t.mvHere, lv: 0, dis: !this.item(k).parent }];
                this.items.forEach((it) => {
                    if (inside.has(it.key)) {
                        return;
                    }
                    const lv = dep[it.key] + 2;
                    const tooDeep = lv + h - 1 > this.maxDepth;
                    const here = this.item(k).parent === it.key;
                    out.push({
                        key: it.key,
                        name: this.name(it),
                        sub: here ? t.mvHere : (tooDeep ? fill(t.tooDeep, { max: this.maxDepth }) : fill(t.mvSub, { n: this.childrenOf(it.key).length })),
                        lv: dep[it.key] + 1,
                        dis: tooDeep || here,
                    });
                });
                return q ? out.filter((o) => fold(o.name).includes(q)) : out;
            },
            get mvBtn() {
                if (!this.mv || !this.mv.pick) {
                    return t.mvPick;
                }
                return this.mv.pick === '@top' ? t.mvGoTop : fill(t.mvGo, { name: this.name(this.item(this.mv.pick)) });
            },
            mvGo() {
                const { k, pick } = this.mv;
                if (!pick) {
                    return;
                }
                const parent = pick === '@top' ? null : pick;
                this.change(() => this.place(k, parent, kidsOf(this.treeRows(), parent, k).length));
                this.openItem(parent);
                this.mv = null;
                this.notify(fill(t.movedTo, { name: this.name(this.item(k)) }));
                this.focusItem(k);
            },
            mvClose() {
                this.mv = null; // the dialog puts the focus back on the ⋮ it was opened from
            },

            // ---- adding -------------------------------------------------------------------------
            setTab(k) {
                this.tab = k;
                this.search = '';
                this.picked = {};
                this.results = [];
                this.listed = k === 'special'; // that list is already here
                if (k !== 'url' && k !== 'special') {
                    this.find();
                }
            },
            findSoon() {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => this.find(), 250);
            },
            async find() {
                if (this.tab === 'url' || this.tab === 'special') {
                    return;
                }
                const ask = ++seq;
                this.searching = true;
                try {
                    const res = await this.$wire.search(this.search, this.tab, this.menu ? this.menu.key : null);
                    if (ask === seq) {
                        this.results = res.ok ? res.results : [];
                        this.listed = !!res.ok;
                        if (!res.ok) {
                            this.fail(res.message);
                        }
                    }
                } catch {
                    if (ask === seq) {
                        this.results = [];
                        this.listed = false;
                        this.fail(t.netErr);
                    }
                } finally {
                    if (ask === seq) {
                        this.searching = false;
                    }
                }
            },
            inDraft(link) {
                return this.items.some((it) => it.link.type === link.type && (link.ref ? it.link.ref === link.ref : it.link.key === link.key));
            },
            srcRows() {
                if (this.tab === 'special') {
                    const q = fold(this.search.trim());
                    return (this.d ? this.d.specials : [])
                        .filter((s) => !q || fold(s.label).includes(q))
                        .map((s) => ({ key: 'special:' + s.key, link: { type: 'special', key: s.key }, title: s.label, meta: s.available ? s.help : t.specialMissing, used: this.inDraft({ type: 'special', key: s.key }), draft: false }));
                }
                return this.results.map((r) => ({ key: r.key, link: r.link, title: r.title, kind: r.kind, meta: t.kinds[r.kind] || '', used: this.inDraft(r.link), draft: !r.published, summary: r.summary || null }));
            },
            togglePick(r) {
                if (r.used) {
                    return;
                }
                const p = { ...this.picked };
                if (p[r.key]) {
                    delete p[r.key];
                } else {
                    p[r.key] = r;
                }
                this.picked = p;
            },
            get pickedN() {
                return Object.keys(this.picked).length;
            },
            get addParent() {
                return this.addTo === 'sel' && this.sel ? this.sel : null;
            },
            addRows(list) {
                const parent = this.addParent;
                if (parent && (this.depthMap()[parent] || 0) + 2 > this.maxDepth) {
                    this.fail(fill(t.tooDeep, { max: this.maxDepth }));
                    return null;
                }
                const made = list.map((r) => ({ key: 'new:' + Date.now().toString(36) + Math.random().toString(36).slice(2, 7), parent, link: r.link, labels: r.labels || {}, options: emptyOptions(), source: r.source || null }));
                this.change(() => {
                    made.forEach((it) => {
                        this.items.push({ ...it, parent: null });
                        this.place(it.key, parent, Number.MAX_SAFE_INTEGER);
                    });
                });
                this.openItem(parent);
                return made;
            },
            addPicked() {
                const list = Object.values(this.picked).map((r) => ({
                    key: r.key,
                    link: r.link,
                    labels: {},
                    // The search names the kind and carries the short text in the main language.
                    source: r.link.type === 'special' ? null : { kind: r.kind || (this.tab === 'category' ? 'category' : (this.tab === 'product' ? 'product' : 'page')), ref: r.link.ref, title: r.title, slug: null, state: r.draft ? 'unpublished' : 'live', untranslated: [], summary: r.summary ? { [cfg.main]: r.summary } : {}, moved: false },
                }));
                if (!list.length || !this.menu) {
                    return;
                }
                const made = this.addRows(list);
                if (made) {
                    this.picked = {};
                    this.notify(fill(t.added, { n: made.length }));
                    this.focusItem(made[made.length - 1].key);
                }
            },
            get url() {
                return normUrl(this.newUrl, t);
            },
            addUrl() {
                const u = this.url;
                if (!u.ok || !this.newLabel.trim() || !this.menu) {
                    return;
                }
                const made = this.addRows([{ key: 'url', link: { type: 'url', url: u.url }, labels: { [this.loc]: this.newLabel.trim() } }]);
                if (made) {
                    this.newLabel = '';
                    this.newUrl = '';
                    this.notify(fill(t.added, { n: 1 }));
                    this.focusItem(made[0].key);
                }
            },

            // ---- saving -------------------------------------------------------------------------
            draft() {
                return buildDraft(this.items, JSON.parse(this.saved), this.menu.version);
            },
            // the items left without a name the menu can show: the head's «N lỗi · Xem lỗi đầu tiên»
            invalidCount() {
                return this.items.filter((it) => this.labelErr(it)).length;
            },
            firstInvalid() {
                const bad = this.items.find((it) => this.labelErr(it));
                if (bad) {
                    this.sel = bad.key;
                    this.focusItem(bad.key);
                }
            },
            async save() {
                if (!this.menu || this.saveBusy || !this.dirty().n || this.locked()) {
                    return;
                }
                const bad = this.items.find((it) => this.labelErr(it));
                if (bad) {
                    this.sel = bad.key;
                    this.fail(t.needName);
                    this.focusItem(bad.key);
                    return;
                }
                this.saveBusy = true;
                this.saveErr = false;
                try {
                    const res = await this.$wire.saveDraft(this.menu.key, this.draft());
                    if (!res.ok) {
                        this.refused(res);
                        return;
                    }
                    await this.reload();
                    this.notify(t.saved);
                } catch {
                    this.saveErr = true;
                } finally {
                    this.saveBusy = false;
                }
            },
            // A call that changes the site at once: the answer, or null after a refusal (said in the toast).
            async server(fn) {
                try {
                    const res = await fn();
                    if (!res.ok) {
                        this.refused(res);
                        return null;
                    }
                    return res;
                } catch {
                    this.fail(t.netErr);
                    return null;
                }
            },
            // A refusal stays on screen; a menu changed elsewhere since it was read asks to load it again.
            refused(res) {
                this.fail(res.message);
                if (res.reason === 'draft_stale') {
                    this.ask = { title: t.staleTitle, body: t.staleBody, ok: t.staleOk, run: () => this.reload() };
                }
            },
            // Leaving the open menu with unsaved rows asks first.
            guard(run) {
                const n = this.dirty().n;
                if (!n) {
                    run();
                    return;
                }
                this.ask = {
                    title: t.leaveTitle,
                    body: fill(t.leaveBody, { what: this.dirty().text }),
                    ok: t.leaveSave,
                    alt: t.leaveDrop,
                    run: async () => { await this.save(); if (!this.dirty().n) { run(); } },
                    altRun: run,
                };
            },

            // ---- menus --------------------------------------------------------------------------
            menuRows() {
                return (this.d ? this.d.menus : []).map((m) => {
                    const use = this.useOf(m);
                    return { ...m, on: this.menu && this.menu.key === m.key, use, delWhy: this.delWhy(m, use) };
                });
            },
            // Why this menu cannot be deleted, or '': the website keeps at least one menu, and a menu
            // shown somewhere is moved off that place first.
            delWhy(m, use) {
                if (this.d.menus.length < 2) {
                    return t.delLast;
                }
                return use.length ? fill(t.delUsed, { name: m.name, where: use.join(', ') }) : '';
            },
            useOf(m) {
                const out = [];
                (this.d ? this.d.areas : []).forEach((a) => {
                    Object.keys(a.shows).forEach((loc) => {
                        if (a.shows[loc] && a.shows[loc].menu === m.key) {
                            out.push(loc === cfg.main || !this.multi ? a.label.toLowerCase() : a.label.toLowerCase() + ' (' + this.locName(loc) + ')');
                        }
                    });
                });
                return [...out, ...(m.blocks || [])]; // the home sliders that list it beside their photos
            },
            menuCount(m) {
                return m.on ? this.items.length : null;
            },
            selectMenu(key) {
                if (this.menu && this.menu.key === key) {
                    return;
                }
                this.guard(() => this.reload(key));
            },
            startRename(m) {
                if (this.locked()) {
                    return;
                }
                this.renaming = m.key;
                this.renameVal = m.name;
                this.$nextTick(() => {
                    const el = document.getElementById('mn-rename');
                    if (el) {
                        el.focus();
                        el.select();
                    }
                });
            },
            async doneRename() {
                const k = this.renaming;
                const name = this.renameVal.trim();
                this.renaming = null;
                const m = this.d.menus.find((x) => x.key === k);
                if (!m || !name || name === m.name) {
                    return;
                }
                const open = this.menu && this.menu.key === k;
                // the open menu's token goes along: a menu changed elsewhere since is refused, so the
                // newer token is only taken when it follows the one the draft was built on
                const res = await this.server(() => this.$wire.renameMenu(k, name, open ? this.menu.version : null));
                if (res) {
                    m.name = name;
                    if (open) {
                        this.menu.name = name;
                        this.menu.version = res.version;
                    }
                    this.notify(t.renamed);
                }
            },
            // Both open the new menu: the open draft is asked about first, before anything is made.
            newMenu() {
                if (this.locked()) {
                    return;
                }
                this.guard(async () => {
                    const res = await this.server(() => this.$wire.createMenu(t.newMenuName));
                    if (res) {
                        await this.reload(res.menu);
                        this.startRename(this.d.menus.find((x) => x.key === res.menu) || { key: res.menu, name: t.newMenuName });
                    }
                });
            },
            dupMenu(m) {
                if (this.locked()) {
                    return;
                }
                this.guard(async () => {
                    const res = await this.server(() => this.$wire.copyMenu(m.key));
                    if (res) {
                        await this.reload(res.menu);
                        this.notify(fill(t.menuCopied, { name: m.name }));
                    }
                });
            },
            // `post`: the server found it in a post, which the list does not know of, and asks before deleting.
            delMenu(m, post = false) {
                if (this.locked() || this.d.menus.length < 2) {
                    return;
                }
                const used = post || m.use.length > 0;
                this.ask = {
                    title: fill(t.delTitle, { name: m.name }),
                    body: post ? t.delBodyPost : (used ? fill(t.delBodyUsed, { where: m.use.join(' · ') }) : t.delBody),
                    ok: t.delOk,
                    danger: true,
                    run: async () => {
                        let asks = false;
                        const res = await this.server(async () => {
                            const got = await this.$wire.deleteMenu(m.key, used);
                            asks = !got.ok && got.reason === 'menu_in_post';
                            return asks ? { ok: true } : got;
                        });
                        if (!res) {
                            return;
                        }
                        if (asks) {
                            this.delMenu(m, true);
                            return;
                        }
                        if (this.menu?.key === m.key) {
                            await this.reload(null); // its draft went with it; open the first menu
                        } else if (this.dirty().n) {
                            this.dropMenu(m.key); // keep the open draft and its undo: take the row out here
                        } else {
                            await this.reload(this.menu?.key ?? null);
                        }
                        this.notify(fill(t.menuDeleted, { name: m.name }));
                    },
                };
            },
            // A deleted menu leaves the list and every area that showed it, without reloading the draft.
            dropMenu(key) {
                this.d.menus = this.d.menus.filter((x) => x.key !== key);
                this.d.areas.forEach((a) => {
                    Object.keys(a.shows).forEach((loc) => {
                        if (a.shows[loc] && a.shows[loc].menu === key) {
                            a.shows[loc] = {};
                        }
                    });
                });
            },
            async setAutoAdd() {
                if (!this.menu || this.locked()) {
                    return;
                }
                const on = !this.menu.autoAdd;
                const res = await this.server(() => this.$wire.setAutoAdd(this.menu.key, on, this.menu.version));
                if (res) {
                    this.menu.autoAdd = on;
                    this.menu.version = res.version;
                    const m = this.d.menus.find((x) => x.key === this.menu.key);
                    if (m) {
                        m.autoAdd = on;
                    }
                }
            },

            // ---- areas --------------------------------------------------------------------------
            areaRows() {
                const all = this.d ? this.d.areas : [];
                const list = all.filter((a) => !a.advanced || this.advOn);
                return list.map((a, i) => ({
                    ...a,
                    head: i === 0 || list[i - 1].group !== a.group,
                    tip: fill(t.areaTip, { help: a.help, n: a.depth }),
                    codeTip: fill(t.codeTip, { code: a.key }),
                    empty: areaEmptyOf(all, a, cfg.main),
                }));
            },
            get advCount() {
                return this.d ? this.d.areas.filter((a) => a.advanced).length : 0;
            },
            areaValue(a, loc) {
                const s = a.shows[loc] || {};
                return s.menu ? s.menu : (s.follows ? '@same' : '');
            },
            areaOptions(a, loc) {
                const out = [{ v: '', l: loc === cfg.main ? (a.key === 'handheld' ? t.areaMainMenu : t.areaNone) : fill(t.areaMain, { lang: this.locName(cfg.main) }) }];
                if (a.canSame) {
                    const f = (this.d.areas.find((x) => x.key === a.canSame) || {}).label || '';
                    out.push({ v: '@same', l: fill(t.areaSame, { area: f }) });
                }
                this.d.menus.forEach((m) => out.push({ v: m.key, l: m.name }));
                return out;
            },
            get areasSet() {
                const as = this.d ? this.d.areas : [];
                return fill(t.areasSet, { on: as.filter((a) => this.areaValue(a, cfg.main)).length, all: as.length });
            },
            // `el` is the place's list: after a cancelled question or a refusal it reads what the website
            // shows again. Until then it keeps the choice, so the arrow keys go on from there.
            async setArea(a, loc, v, el = null) {
                const was = this.areaValue(a, loc);
                const back = () => {
                    if (el) {
                        el.value = this.areaValue(a, loc);
                    }
                };
                if (this.locked()) {
                    back();
                    return;
                }
                // A menu deeper than the place shows is asked about first.
                if (v && v !== '@same' && v !== was) {
                    const fit = await this.server(() => this.$wire.areaFit(a.key, v));
                    if (!fit) {
                        back();
                        return;
                    }
                    // the open menu may be deeper in the draft than as saved
                    const deep = this.menu?.key === v ? Math.max(fit.deep, deepestLevel(this.items, a.mega)) : fit.deep;
                    if (deep > a.depth) {
                        const name = (this.d.menus.find((m) => m.key === v) || {}).name;
                        this.askClose(); // a question still open for another place counts as cancelled
                        this.ask = {
                            title: fill(t.deepAskTitle, { name, place: a.label.toLowerCase() }),
                            body: fill(t.deepAskBody, { area: a.label, cap: a.depth, deep, next: a.depth + 1 }),
                            ok: t.deepAskOk,
                            run: () => this.placeArea(a, loc, v, back),
                            back,
                        };
                        return;
                    }
                }
                await this.placeArea(a, loc, v, back);
            },
            async placeArea(a, loc, v, back) {
                const res = await this.server(() => (v === '@same'
                    ? this.$wire.follow(a.key, loc)
                    : (v ? this.$wire.assign(a.key, loc, v) : this.$wire.clearArea(a.key, loc))));
                if (res) {
                    a.shows[loc] = v === '@same' ? { follows: a.canSame } : (v ? { menu: v } : {});
                    this.notify(t.areaSaved);
                    this.check();
                    if (this.menu) {
                        // the area's depth limit may have changed for the open menu
                        const keep = this.dirty().n;
                        if (!keep) {
                            this.reload();
                        }
                    }
                }
                back(); // the list reads the new choice, or the old one after a refusal
            },
            copyCode(text) {
                try {
                    navigator.clipboard.writeText(text);
                    this.notify(fill(t.codeCopied, { code: text }));
                } catch {
                    this.notify(text);
                }
            },

            // ---- languages ----------------------------------------------------------------------
            langStat(code) {
                const done = this.items.filter((it) => this.label(it, code) || (code === cfg.main && this.fallbackName(it))).length;
                return { done, total: this.items.length };
            },
            pickLoc(code) {
                this.loc = code;
                this.sel = null;
                if (this.filter === 'untr' && code === cfg.main) {
                    this.filter = 'all';
                }
            },

            // ---- self-check ---------------------------------------------------------------------
            get checkTitle() {
                const bad = this.issues.filter((q) => q.level !== 'tip').length;
                const tip = this.issues.length - bad;
                if (!this.issues.length) {
                    return t.checkOk;
                }
                if (!bad) {
                    return fill(t.checkTips, { n: tip });
                }
                return fill(t.checkBad, { n: bad }) + (tip ? fill(t.checkAndTips, { n: tip }) : '');
            },
            shownIssues() {
                return this.issuesAll ? this.issues : this.issues.slice(0, ISSUES_SHOWN);
            },
            goIssue(q) {
                this.filter = 'all';
                this.q = '';
                this.$nextTick(() => {
                    const tr = this.tree();
                    if (tr) {
                        tr.openTo(q.item);
                    }
                    this.focusItem(q.item);
                });
            },

            // ---- preview ------------------------------------------------------------------------
            pvTop() {
                return this.items.filter((it) => !it.parent && !it.options.hidden && it.options.device !== 'phone' && !this.srcState(it));
            },
            pvKids(k, phone = false) {
                return this.childrenOf(k).filter((it) => !it.options.hidden && it.options.device !== (phone ? 'desktop' : 'phone') && !this.srcState(it));
            },
            pvMobile() {
                const out = [];
                const walk = (parent, d) => this.pvKids(parent, true).forEach((it) => {
                    out.push({ k: it.key, name: this.name(it), d, kids: this.hasKids(it.key) });
                    if (d < 1) {
                        walk(it.key, d + 1);
                    }
                });
                walk(null, 0);
                return out;
            },
            pvCols(it) {
                const n = it.options.mega && it.options.mega.type !== 'block' ? it.options.mega.columns : 3;
                const kids = this.pvKids(it.key);
                const cols = Array.from({ length: n }, () => []);
                kids.forEach((k, i) => cols[i % n].push(k));
                return cols;
            },
            pvCrowded() {
                return this.pvTop().reduce((n, it) => n + this.name(it).length, 0) > 68;
            },
            badgeText(it) {
                return it.options.badge ? t.badges[it.options.badge.kind] : '';
            },
            badgeExpired(it) {
                return !!it.options.badge && badgeExpired(it.options.badge.until, cfg.zone);
            },
            badgeDay(it) {
                return it.options.badge ? badgeDay(it.options.badge.until, cfg.zone) : '';
            },
            badgeLive(it) {
                return !!it.options.badge && !this.badgeExpired(it);
            },
            desc(it) {
                return it.options.description ? it.options.description[this.loc] || '' : '';
            },

            // ---- icons --------------------------------------------------------------------------
            iconGroups() {
                return iconGroupsOf(cfg.icons, this.iconQ, t.iconHits);
            },
            get iconTotal() {
                return new Set(cfg.icons.flatMap((g) => g.icons.map((ic) => ic.name))).size;
            },
            // The icon guessed from the item's name (nothing for one that has an icon already).
            // The icon chosen for the item, or '' (none, or "Không biểu tượng": 'none' is a setting, not an icon).
            ico(it) {
                return it.options.icon && it.options.icon !== 'none' ? it.options.icon : '';
            },
            // The icon the phone menu draws by itself for the item (what "Tự động" stands for), or ''.
            autoIcon(it) {
                if (it.parent || it.options.cta) {
                    return '';   // the phone menu draws no automatic icon for a sub-row or a call-to-action
                }
                return autoIconOf(cfg.icons, cfg.kinds, it.link, this.label(it) || this.label(it, cfg.main) || this.fallbackName(it));
            },
            // The main icon button: which icon, which words, which hint.
            iconBtn(it) {
                const off = it.options.icon === 'none';
                const own = this.ico(it);
                const auto = !it.parent && !it.options.cta;   // only a top-level, non-button row gets an automatic icon
                return {
                    off,
                    own,
                    auto: own || off ? '' : this.autoIcon(it),
                    label: off ? t.iconOff : (own ? t.iconChange : (auto ? t.iconAuto : t.iconPick)),
                    title: off ? t.iconOffTip : (own || !auto ? t.iconChangeTip : t.iconAutoTip),
                };
            },
            iconTip(it) {
                return it.options.icon ? '' : suggestIconOf(cfg.icons, this.label(it) || this.label(it, cfg.main) || this.fallbackName(it));
            },
            applyIconTip(k) {
                const name = this.iconTip(this.item(k));
                if (name) {
                    this.setIcon(k, name);
                    this.notify(t.iconTipDone, true);
                }
            },
            setIcon(k, name) {
                this.setOpt(k, 'icon', name);
                this.iconOpen = false;
            },

            // ---- trash --------------------------------------------------------------------------
            trashMeta(r) {
                const days = Math.max(0, 30 - Math.floor((Date.now() - Date.parse(r.removedAt)) / 86400000));
                return (r.count > 1 ? fill(t.trashKids, { n: r.count - 1 }) + ' · ' : '') + fill(t.trashDays, { n: days });
            },
            async restore(r) {
                if (this.locked()) {
                    return;
                }
                if (this.dirty().n) {
                    this.fail(t.restoreNeedsSave);
                    return;
                }
                const res = await this.server(() => this.$wire.restore(this.menu.key, r.key));
                if (res) {
                    await this.reload();
                    this.notify(fill(t.restored, { name: r.label }));
                }
            },

            // ---- dialogs and messages -----------------------------------------------------------
            askOk() {
                const run = this.ask && this.ask.run;
                this.askClose();
                if (run) {
                    run();
                }
            },
            askAlt() {
                const run = this.ask && this.ask.altRun;
                this.askClose();
                if (run) {
                    run();
                }
            },
            askClose() {
                const back = this.ask && this.ask.back;
                this.ask = null; // the dialog hands the focus back to where it was opened from
                if (back) {
                    back();
                }
            },
            // A message at the bottom (the shared toast): a done change, with "Hoàn tác" when `undo`;
            // it hides by itself. fail() is a refusal or an error: it stays until closed.
            notify(text, undo = false) {
                this.toast = { text, tone: 'success', undo: !!undo, seq: ++toastSeq };
            },
            // A support session only looks: a change says why instead of happening (the server refuses it too).
            locked() {
                if (!this.support) {
                    return false;
                }
                this.toast = { text: t.supWhy, tone: 'info', undo: false, seq: ++toastSeq };
                return true;
            },
            fail(text) {
                if (text) {
                    this.toast = { text, tone: 'error', undo: false, seq: ++toastSeq };
                }
            },
            toastClose(n) {
                if (this.toast && (n === undefined || this.toast.seq === n)) {
                    this.toast = null;
                }
            },
            // A "Hoàn tác" offer (the toast's, the tree's result line) undoes the newest change; once
            // another change or an undo has happened it would undo something else, so it goes.
            dropUndoOffers() {
                if (this.toast && this.toast.undo) {
                    this.toast = null;
                }
                const tr = this.tree();
                if (tr) {
                    tr.msgUndo = false;
                }
            },
            toastUndo() {
                this.toastClose();
                this.undo();
            },
        };
    });
}
