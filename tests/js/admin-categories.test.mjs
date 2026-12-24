// The Chuyên mục screen's browser part (resources/js/admin-categories.js) — its editor drawer, which
// keeps its state in Alpine, the leave guard and the dialogs' texts — in a DOM without a browser:
// `node --test tests/js/admin-categories.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>');
globalThis.window = dom.window;
globalThis.document = dom.window.document;
let factory = null;
window.Alpine = { data: (name, fn) => (factory = fn), $data: () => null };
const went = [];
window.Livewire = { navigate: (url) => went.push(url) };
await import('../../resources/js/admin-categories.js');

const texts = new Proxy({}, { get: (o, k) => (k === 'saveMove' ? 'Lưu và chuyển :n bài' : k === 'cxLine' ? ':n bài sẽ chuyển từ :from sang :section' : k === 'langProg' ? ':done/:total phiên bản đủ' : k === 'bandItems' ? ':n ô' : k === 'bandItem' ? ':n ô (one)' : String(k)) });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const node = (key, parent, name, more = {}) => ({
    key, parent, name, names: { vi: name }, slugs: { vi: key.toLowerCase() }, descriptions: {}, seoTitles: {}, seoDescriptions: {}, trail: [],
    listTemplate: null, detailTemplate: null, cover: null, items: 0, locked: false, editable: true, movable: true, ...more,
});

// The screen over rows [node, level]; `wire` answers its server calls.
function screen(rows, wire = {}, more = {}) {
    document.body.innerHTML = '';
    const root = document.createElement('div');
    rows.forEach(([n, lv]) => {
        const el = document.createElement('div');
        el.setAttribute('data-tree-row', '');
        el.dataset.k = n.key;
        el.dataset.lv = String(lv);
        el.dataset.node = JSON.stringify(n);
        root.append(el);
    });
    document.body.append(root);
    const calls = [];
    const c = factory({ section: 'posts', label: 'Tin tức', main: 'vi', locales: ['vi'], langNames: { vi: 'Tiếng Việt' }, bases: { vi: 'web.vn/' }, layouts: ['grid'], products: false, canManage: true, limits: { depth: 3, slug: 120, name: 120 }, texts, ...more });
    const $wire = new Proxy({}, {
        get: (o, k) => (k in o ? o[k] : async (...a) => {
            calls.push([k, ...a]);
            return wire[k] ? wire[k](...a) : { ok: true };
        }),
    });
    Object.assign(c, { $root: root, $el: root, $wire, $watch: () => {}, $nextTick: (fn) => Promise.resolve().then(fn) });
    c.init();
    return { c, calls };
}

const R = node('01R', null, 'Tin tức', { locked: true });
const A = node('01A', '01R', 'Tin công ty', { items: 4 });
const B = node('01B', '01R', 'Kiến thức');

test('a dirty drawer stops a link inside the admin and asks first; leaving then goes on', async () => {
    went.length = 0;
    const { c } = screen([[R, 1], [A, 2], [B, 2]]);
    c.openEdit('01A');
    c.fName = 'Tin công ty mới';
    const e = new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: new URL('https://web.vn/admin/pages') } });
    document.dispatchEvent(e);
    assert.equal(e.defaultPrevented, true);
    assert.equal(c.ask.title, 'unsavedTitle');
    c.askOk();
    assert.equal(c.pan, null);
    assert.deepEqual(went, ['https://web.vn/admin/pages']);
    c.destroy();
});

test('a dirty drawer makes closing the tab ask; a clean one, a history move or a gone screen do not', () => {
    const { c } = screen([[R, 1], [A, 2]]);
    c.openEdit('01A');
    const unload = () => {
        const e = new window.Event('beforeunload', { cancelable: true });
        window.dispatchEvent(e);
        return e.defaultPrevented;
    };
    assert.equal(unload(), false, 'nothing changed yet');
    c.fName = 'Tin công ty mới';
    assert.equal(unload(), true);
    const back = new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: 'https://web.vn/x', history: true } });
    document.dispatchEvent(back);
    assert.equal(back.defaultPrevented, false);
    c.destroy();
    assert.equal(unload(), false, 'the guard goes with the screen');
});

test('a template the theme no longer has stays visible as its own choice', () => {
    const { c } = screen([[R, 1], [node('01G', '01R', 'Cũ', { listTemplate: 'old-list', detailTemplate: 'grid' }), 2]]);
    c.openEdit('01G');
    assert.equal(c.goneTpl('listTemplate'), 'old-list');
    assert.equal(c.goneTpl('detailTemplate'), null);
    assert.equal(c.pan.d.listTemplate, 'old-list');
});

test('a parent in another section is asked about before Save, then moved with the consent', async () => {
    const targets = {
        ok: true, items: 4, groups: [
            { section: 'posts', label: 'Tin tức', current: true, locked: false, options: [{ key: '01R', name: '', level: 1, root: true, current: true, ok: false, confirm: false }] },
            { section: 'services', label: 'Dịch vụ', current: false, locked: false, options: [
                { key: '01S', name: '', level: 1, root: true, current: false, ok: true, confirm: true },
                { key: '01T', name: 'Sâu', level: 3, root: false, current: false, ok: false, reason: 'depth_exceeded', confirm: false },
            ] },
        ],
    };
    const { c, calls } = screen([[R, 1], [A, 2]], { moveTargets: () => targets, save: () => ({ ok: true }), move: () => ({ ok: true, undo: 'u1' }) });
    c.openEdit('01A');
    await wait(5);
    assert.deepEqual(c.parentGroups.map((g) => [g.label, g.options.map((o) => o.key)]), [['Tin tức', ['01R']], ['Dịch vụ', ['01S']]]);
    c.pan.d.parent = '01S';
    assert.deepEqual(c.panCxLines, ['4 bài sẽ chuyển từ Tin tức sang Dịch vụ']);
    assert.equal(c.saveText, 'Lưu và chuyển 4 bài');
    await c.save();
    assert.equal(calls.filter((x) => x[0] === 'save').length, 0, 'nothing is saved before the answer');
    assert.equal(c.ask.ok, 'Lưu và chuyển 4 bài');
    c.askOk();
    await wait(10);
    const move = calls.find((x) => x[0] === 'move');
    assert.deepEqual(move.slice(1, 3), ['posts', '01A']);
    assert.equal(move[3], '01S');
    assert.equal(move[5], true, 'the move carries the consent');
});

test('the search and "Chuyển đến…" wait on their own timers', async () => {
    const { c, calls } = screen([[R, 1], [A, 2], [B, 2]], { search: () => ({ ok: true, keys: ['01A'] }), moveTargets: () => ({ ok: true, items: 0, groups: [] }) });
    c.q = 'tin';
    c.search();
    await c.openMv('01B');
    c.mv.q = 'ki';
    c.mvQuery();
    await wait(320);
    assert.equal(calls.filter((x) => x[0] === 'search').length, 1, 'the search still ran');
    assert.equal(calls.filter((x) => x[0] === 'moveTargets').length, 2);
});

test('typed text is put into a sentence as typed', () => {
    const { c } = screen([[R, 1]]);
    assert.equal(c.fill('Không có chuyên mục nào khớp ":q"', { q: "$& và $'" }), 'Không có chuyên mục nào khớp "$& và $\'"');
});

test('an emptied slug is made again from the name when the field is left; a name the browser cannot read stays blank for the server', () => {
    const { c } = screen([[R, 1], [A, 2]]);
    c.openEdit('01A');
    c.fSlug = '';
    c.slugBlur();
    assert.equal(c.fSlug, 'tin-cong-ty');
    assert.equal(c.slugBad, false);
    c.fSlug = '';
    c.fName = '!!!';
    c.fSlug = '';
    c.slugBlur();
    assert.equal(c.fSlug, '');
    assert.equal(c.slugBad, false);
    c.destroy();
});

test('the drawer shows the source and the open version as pills; «+N» lists every version with its state, finds one by name or code and opens it', async () => {
    const langs = { locales: ['vi', 'en', 'ja', 'zh'], langNames: { vi: 'Tiếng Việt', en: 'Tiếng Anh', ja: 'Tiếng Nhật', zh: 'Tiếng Trung' }, bases: { vi: 'web.vn/', en: 'web.vn/en/', ja: 'web.vn/ja/', zh: 'web.vn/zh/' } };
    const both = node('01M', '01R', 'Tin công ty', { names: { vi: 'Tin công ty', en: 'Company news', ja: 'ニュース' }, slugs: { vi: 'tin-cong-ty', en: 'company-news' } });
    const { c } = screen([[R, 1], [both, 2]], {}, langs);
    c.openEdit('01M');
    assert.deepEqual(langs.locales.filter((l) => c.langShown(l)), ['vi'], 'the source alone while it is open');
    assert.equal(c.langMore, 3);
    assert.equal(c.langProg, '2/4 phiên bản đủ', 'the line is the text with its numbers');
    assert.deepEqual(langs.locales.map((l) => c.langState(l)), ['stFull', 'stFull', 'stMiss', 'stEmpty'], 'a name without its link still lacks a field');
    assert.equal(c.lineWarn, false, 'the source never warns');

    c.langToggle();
    assert.equal(c.langOpen, true);
    const group = document.createElement('div');
    const inside = document.createElement('button');
    group.append(inside);
    document.body.append(group);
    c.langLeave({ relatedTarget: inside, currentTarget: group });
    assert.equal(c.langOpen, true, 'focus moving within the group keeps the panel');
    c.langLeave({ relatedTarget: null, currentTarget: group });
    assert.equal(c.langOpen, true, 'focus leaving the window keeps it too');
    c.langLeave({ relatedTarget: document.body, currentTarget: group });
    assert.equal(c.langOpen, false, 'focus moving out of the group shuts the panel');
    c.langToggle();
    c.langQ = 'trung';
    assert.deepEqual(langs.locales.filter((l) => c.langHit(l)), ['zh'], 'by name, without its accents');
    c.langQ = 'JA';
    assert.deepEqual(langs.locales.filter((l) => c.langHit(l)), ['ja'], 'or by code');
    assert.equal(c.langAnyHit(), true, 'a match keeps the panel without the empty message');
    c.langQ = 'khong co';
    assert.equal(c.langAnyHit(), false, 'nothing matches: the panel shows the shared no-result message');
    c.langQ = 'JA';
    c.langGo('zh');
    assert.equal(c.langOpen, false);
    assert.equal(c.langQ, '', 'the search starts empty next time');
    assert.equal(c.cur, 'zh');
    assert.deepEqual(langs.locales.filter((l) => c.langShown(l)), ['vi', 'zh'], 'the version opened joins the source');
    assert.equal(c.langMore, 2);
    assert.equal(c.lineWarn, true, 'a version without its name warns');
    c.fName = 'Xin wen';
    c.slugBlur();
    assert.equal(c.langState('zh'), 'stFull');
    assert.equal(c.lineWarn, false);

    c.langToggle();
    c.panClose();
    c.pan = null;
    c.openEdit('01M');
    assert.equal(c.langOpen, false, 'a drawer opened again starts with the panel shut');
    c.destroy();
});

test('the rows are read from the document, so a read made from inside the drawer (whose own root holds no rows) still finds them', () => {
    const { c } = screen([[R, 1], [A, 2]]);
    c.$root = document.createElement('div');
    c.$el = c.$root;
    assert.deepEqual(c.all().map((n) => n.key), ['01R', '01A']);
    c.destroy();
});

// ---- «Khối trên / dưới danh sách» --------------------------------------------------------------
const bands = {
    before_list: { mode: 'own', own: { vi: [{ name: 'Vì sao chọn An Vinh?', kind: 'Tính năng', items: 4 }, { name: 'Kêu gọi', kind: 'Kêu gọi', items: 0 }, { name: 'Đối tác', kind: 'Đối tác', items: 1 }] } },
    after_list: { mode: 'default', own: {} },
};
const site = { before_list: {}, after_list: { vi: [{ name: 'Chưa thấy vị trí phù hợp?', kind: 'Kêu gọi' }] } };
const J = node('01J', '01R', 'Tuyển dụng', { bands });
const bandCfg = { bandSite: site, bandUrl: 'https://web.vn/admin/taxonomies/__key__/bands/__slot__' };

test('each band says what it shows now and where it comes from, and warns before its own blocks are dropped', () => {
    const { c } = screen([[R, 1], [J, 2]], {}, bandCfg);
    c.openEdit('01J');
    const top = c.bandView('before_list');
    assert.deepEqual([top.kind, top.nowTitle, top.list, top.canEdit, top.editHint, top.dropWarn], ['own', 'bandOwnT', ['Vì sao chọn An Vinh? · Tính năng · 4 ô', 'Kêu gọi · Kêu gọi', 'Đối tác · Đối tác · 1 ô (one)'], true, 'bandHintOwnHas', false]);
    const bot = c.bandView('after_list');
    assert.deepEqual([bot.kind, bot.nowSub, bot.list, bot.editHint, bot.defSub], ['default', 'bandDefS', ['Chưa thấy vị trí phù hợp? · Kêu gọi'], 'bandHintDef', 'bandOptDefHas']);

    c.pan.d.bands.before_list = 'none';
    const hidden = c.bandView('before_list');
    assert.deepEqual([hidden.kind, hidden.canEdit, hidden.list, hidden.dropWarn, hidden.short], ['none', false, [], true, 'bandShortNone']);
    c.pan.d.bands.before_list = 'default';
    assert.deepEqual([c.bandView('before_list').kind, c.bandView('before_list').nowTitle, c.bandView('before_list').defSub], ['empty', 'bandEmptyDef', 'bandOptDefNone']);
    c.pan.d.bands.after_list = 'own';
    assert.deepEqual([c.bandView('after_list').kind, c.bandView('after_list').nowTitle, c.bandView('after_list').editHint], ['empty', 'bandEmptyOwn', 'bandHintOwnEmpty']);
});

test('Save sends only the bands whose choice moved, with the mode it read; a new category starts on the website\'s default', async () => {
    const { c, calls } = screen([[R, 1], [J, 2]], {}, bandCfg);
    c.openEdit('01J');
    c.pan.d.bands.after_list = 'none';
    await c.save();
    assert.deepEqual(calls.filter((x) => x[0] === 'save').at(-1)[4].bands, { after_list: { mode: 'none', read: 'default' } });
    c.openEdit('01J');
    await c.save();
    assert.deepEqual(calls.filter((x) => x[0] === 'save').at(-1)[4].bands, {});
    c.openAdd('01R');
    assert.deepEqual(c.pan.d.bands, { before_list: 'default', after_list: 'default' });
    c.pan.d.names.vi = 'Dự án mới';
    c.pan.d.bands.before_list = 'none';
    await c.save();
    assert.deepEqual(calls.filter((x) => x[0] === 'save').at(-1)[4].bands, { before_list: { mode: 'none', read: 'default' } });
});

test('«Sửa trong Trình dựng trang» opens the band in the drawer\'s language; a new category is saved first, unsaved changes are asked about', async () => {
    went.length = 0;
    const { c, calls } = screen([[R, 1], [J, 2]], { save: () => ({ ok: true, key: '01N' }) }, bandCfg);
    c.openEdit('01J');
    c.editBand('after_list');
    assert.deepEqual(went, ['https://web.vn/admin/taxonomies/01J/bands/after_list?locale=vi']);
    assert.equal(c.toast.text, 'bandOpening');

    c.openEdit('01J');
    c.fName = 'Tuyển dụng mới';
    c.editBand('before_list');
    assert.equal(c.ask.title, 'unsavedTitle');
    c.askOk();
    assert.equal(c.pan, null);
    assert.equal(went.at(-1), 'https://web.vn/admin/taxonomies/01J/bands/before_list?locale=vi');
    assert.equal(calls.filter((x) => x[0] === 'save').length, 0, 'leaving without saving saves nothing');

    c.openAdd('01R');
    c.fName = 'Dự án';
    c.editBand('after_list');
    await wait(0);
    assert.equal(calls.filter((x) => x[0] === 'save').length, 1);
    assert.equal(went.at(-1), 'https://web.vn/admin/taxonomies/01N/bands/after_list?locale=vi');
    c.destroy();
});

test('back from the builder, the category\'s drawer opens again at the bands with the message', () => {
    const { c } = screen([[R, 1], [J, 2]], {}, { ...bandCfg, open: '01J', flash: 'Đã lưu' });
    assert.equal(c.pan.key, '01J');
    assert.equal(c.pan.more, true);
    assert.deepEqual([c.toast.text, c.toast.tone], ['Đã lưu', 'success']);
    const none = screen([[R, 1]], {}, { ...bandCfg, open: '01X', flash: 'Đã lưu' }).c;
    assert.equal(none.pan, null, 'a category gone meanwhile opens nothing');
});

// ---- «Dịch»: the names of the empty languages (admin-ai-fill.js) ----------------------------------
const names3 = { vi: 'Tiếng Việt', en: 'English', ja: '日本語' };
const aiW = {
    toMany: 'to :count', toOne: 'to :lang', busy: 'busy', off: 'off', failed: 'failed', quota: ':left left', quotaOut: 'none left', quotaTip: ':left for :count',
    need: 'need source', full: 'all filled', short: 'needs :words of :left', tip: ':words for :count, :rest after', done: 'did :count for :words', locked: 'locked', close: 'close',
};
const toasts = [];
document.addEventListener('bs-toast', (e) => toasts.push(e.detail));
const keptToast = { text: 'kept theirs', icon: 'error', stay: true, close: 'close' };
const gives = (code) => ({ ok: true, message: '', lines: [], words: 3, left: 900, texts: { name: code === 'ja' ? '会社ニュース' : 'Company news' } });

/** The screen in three languages with «Dịch» on; `answer(code)` is what the AI call gives back. */
function aiScreen(answer = gives, wire = {}, ai = {}, row = {}, more = {}) {
    toasts.length = 0;
    const asked = [];
    window.Livewire.find = () => ({ aiFill: (item, code, after) => { asked.push([item, code, after]); return Promise.resolve().then(() => answer(code)); } });
    const made = screen([[R, 1], [node('01A', '01R', 'Tin công ty', row), 2], [B, 2]], wire, {
        locales: ['vi', 'en', 'ja'], langNames: names3, bases: { vi: 'web.vn/', en: 'web.vn/en/', ja: 'web.vn/ja/' }, aiLines: true,
        ai: { main: 'name', on: true, locked: false, left: 1000, per: 3, limitWhy: 'outside', w: aiW, ...ai }, ...more,
    });
    return { ...made, asked };
}
const held = () => {
    let go;
    const gate = new Promise((r) => { go = r; });
    return { gate, go };
};

test('a run fills the names of the empty languages in the drawer only, with their links as for a typed name', async () => {
    const { c, calls, asked } = aiScreen();
    c.openEdit('01A');
    assert.equal(c.lineText, 'lineSrcAi');
    assert.equal(c.aiLabel(), 'to 2');
    assert.equal(c.aiTip(), '6 for 2, 994 after');
    assert.equal(c.aiQuotaTip(), '1.000 for 333');
    await c.aiRun();
    const item = { section: 'posts', key: '01A', parent: null, names: { vi: 'Tin công ty', en: '', ja: '' }, read: { vi: 'Tin công ty', en: '', ja: '' } };
    assert.deepEqual(asked, [[item, 'en', ['ja']], [{ ...item, names: { ...item.names, en: 'Company news' } }, 'ja', []]]);
    assert.deepEqual(c.pan.d.names, { vi: 'Tin công ty', en: 'Company news', ja: '会社ニュース' });
    assert.equal(c.pan.d.slugs.en, 'company-news');
    assert.equal(c.pan.d.slugs.ja, '');
    assert.deepEqual(calls.filter(([k]) => k === 'save'), []);
    assert.deepEqual(toasts, [{ text: 'did 2 for 6' }]);
    assert.equal(c.panDirty, true);
    assert.equal(c.langProg, '2/3 phiên bản đủ', 'a name whose link is still to come does not count');
    c.pickLang('ja');
    assert.deepEqual([c.langSt('ja'), c.langDot('ja'), c.langState('ja'), c.lineTone, c.lineText], ['ai', 'ai', 'stAi', 'ai', 'lineAi']);
    c.fSlug = 'kaisha-news';
    assert.deepEqual([c.langSt('ja'), c.langProg], ['ai', '3/3 phiên bản đủ']);
    c.destroy();
});

test('an AI name goes stale when the source name changes, and is the person\'s own once they touch it', async () => {
    const { c } = aiScreen();
    c.openEdit('01A');
    await c.aiRun();
    c.fName = 'Tin nội bộ';
    c.pickLang('en');
    assert.deepEqual([c.langSt('en'), c.langDot('en'), c.lineTone, c.lineText], ['stale', 'stale', 'warn', 'lineStale']);
    assert.equal(c.langProg, '1/3 phiên bản đủ');
    c.fName = 'Internal news';
    assert.deepEqual([c.langSt('en'), c.langDot('en'), c.lineTone], ['full', null, 'src']);
    assert.deepEqual(c.aiRead(), { ja: '' });
    c.destroy();
});

test('a name already there is never sent as empty, and the button says why it is off', async () => {
    const { c, asked } = aiScreen(gives, {}, {}, { names: { vi: 'Tin công ty', en: 'News', ja: 'ニュース' }, slugs: { vi: 'a', en: 'news', ja: 'n' } });
    c.openEdit('01A');
    assert.equal(c.aiWhy(), 'all filled');
    c.fName = ' ';
    assert.equal(c.aiWhy(), 'need source');
    await c.aiRun();
    assert.deepEqual([asked.length, toasts[0].text], [0, 'need source']);
    c.destroy();
    const poor = aiScreen(gives, {}, { left: 5 });
    poor.c.openEdit('01A');
    assert.equal(poor.c.aiWhy(), 'needs 6 of 5');
    poor.c.destroy();
    const limited = aiScreen(gives, {}, {}, { editable: false });
    limited.c.openEdit('01A');
    assert.equal(limited.c.aiWhy(), 'outside');
    limited.c.destroy();
    const off = aiScreen(gives, {}, { on: false });
    off.c.openAdd('01R');
    assert.equal(off.c.aiWhy(), 'off');
    off.c.destroy();
});

test('a new category sends its place and no key', async () => {
    const { c, asked } = aiScreen();
    c.openAdd('01R');
    c.fName = 'Tuyển dụng';
    c.pickLang('en');
    assert.equal(c.lineText, 'lineEmptyAi');
    await c.aiRun();
    assert.deepEqual(asked, [[{ section: 'posts', key: null, parent: '01R', names: { vi: 'Tuyển dụng', en: '', ja: '' }, read: { vi: '', en: '', ja: '' } }, 'en', []]]);
    assert.equal(c.fName, 'Company news');
    assert.equal(c.$wire.seoName, 'Company news');
    assert.deepEqual(c.aiRead(), {});
    c.destroy();
});

test('while it runs the drawer asks before it closes; leaving drops what is still on its way', async () => {
    const { gate, go } = held();
    const { c, asked } = aiScreen((code) => gate.then(() => gives(code)));
    c.openEdit('01A');
    const run = c.aiRun();
    assert.deepEqual([c.aiHeld('vi'), c.langDot('en'), c.langDot('ja')], [true, 'busy', 'busy']);
    c.panClose();
    assert.equal(c.ask.title, 'unsavedTitle');
    c.askOk();
    assert.deepEqual([c.pan, c.aiBusy], [null, false]);
    c.openEdit('01A');
    go();
    await run;
    await wait(5);
    assert.equal(asked.length, 1);
    assert.deepEqual([c.pan.d.names.en, c.langSt('en'), toasts.length], [undefined, 'empty', 0]);
    assert.equal(c.aiLeft, 900);
    c.destroy();
});

test('staying goes on with the next language', async () => {
    const { gate, go } = held();
    const { c, asked } = aiScreen((code) => gate.then(() => gives(code)));
    c.openEdit('01A');
    const run = c.aiRun();
    c.panClose();
    go();
    await wait(5);
    assert.equal(asked.length, 1, 'no further language while the question is open');
    c.askClose();
    await run;
    assert.equal(asked.length, 2);
    c.destroy();
});

test('saving from the question waits for the language on its way, saves it and asks no further one', async () => {
    const { gate, go } = held();
    const { c, calls, asked } = aiScreen((code) => gate.then(() => gives(code)), { save: () => ({ ok: true, key: '01A', kept: 'kept theirs' }) });
    c.openEdit('01A');
    c.aiRun();
    c.panClose();
    c.askAltGo();
    assert.equal(c.pan.saving, true);
    assert.deepEqual(calls.filter(([k]) => k === 'save'), []);
    go();
    await wait(10);
    const [name, , key, , data] = calls.find(([k]) => k === 'save');
    assert.deepEqual([name, key, data.names, data.aiRead], ['save', '01A', { vi: 'Tin công ty', en: 'Company news' }, { en: '' }]);
    assert.deepEqual([asked.length, c.pan, c.aiBusy], [1, null, false]);
    assert.deepEqual([c.toast.text, toasts], ['saved', [keptToast]]);
    c.destroy();
});

test('a name kept for somebody else is said in a toast of its own until it is closed, also when the move after the save is refused', async () => {
    const save = () => ({ ok: true, key: '01A', kept: 'kept theirs' });
    const { c } = aiScreen(gives, { save, move: () => ({ ok: false, reason: 'depth_exceeded', message: 'too deep' }) });
    c.openEdit('01A');
    c.pan.d.parent = '01B';
    await c.save();
    assert.deepEqual([c.toast.text, c.toast.tone, toasts], ['too deep', 'error', [keptToast]]);
    c.destroy();
    const moved = aiScreen(gives, { save, move: () => ({ ok: true, undo: 'u1' }) }).c;
    moved.openEdit('01A');
    moved.pan.d.parent = '01B';
    await moved.save();
    assert.deepEqual([moved.toast.text, moved.toast.undo, toasts], ['saved', true, [keptToast]]);
    moved.destroy();
    const plain = aiScreen(gives, { save: () => ({ ok: true, key: '01A' }) }).c;
    plain.openEdit('01A');
    await plain.save();
    assert.deepEqual([plain.toast.text, toasts], ['saved', []]);
    plain.destroy();
});

test('saving on the way to the page builder leaves that toast for the builder', async () => {
    went.length = 0;
    const left = [];
    window.bsLeaveTo = (...a) => left.push(a);
    const answer = { ok: true, key: '01A', kept: 'kept theirs' };
    const { c } = aiScreen(gives, { save: () => answer, move: () => ({ ok: true }) }, {}, {}, bandCfg);
    const go = async (parent) => {
        c.openEdit('01A');
        c.fName = 'Tin nội bộ';
        c.pan.d.parent = parent;
        c.editBand('after_list');
        c.askAltGo();
        await wait(5);
    };
    const url = 'https://web.vn/admin/taxonomies/01A/bands/after_list?locale=vi';
    await go('01R');
    await go('01B');
    assert.deepEqual([left, went, toasts], [[[url, keptToast], [url, keptToast]], [], []]);
    delete answer.kept;
    await go('01R');
    assert.deepEqual([left.length, went], [2, [url]]);
    delete window.bsLeaveTo;
    c.destroy();
});

test('a refused save lets the run go on', async () => {
    const { gate, go } = held();
    const { c, asked } = aiScreen((code) => gate.then(() => gives(code)), { save: () => ({ ok: false, reason: 'name_invalid', message: 'no' }) });
    c.openEdit('01A');
    const run = c.aiRun();
    c.panClose();
    c.askAltGo();
    go();
    await run;
    assert.deepEqual([asked.length, c.pan.errText, c.pan.d.names.ja], [2, 'no', '会社ニュース']);
    c.destroy();
});
