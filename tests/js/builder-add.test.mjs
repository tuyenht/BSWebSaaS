// Adding on the page itself in the page builder: which buttons a block gets and what a press writes
// (resources/js/admin-builder-add.js), and where the page puts them (resources/js/sf-builder-add.js).
// `node --test tests/js/builder-add.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { builder, trusted } from '../../resources/js/admin-builder.js';
import { addParts, addShape, addsOf, writesOf } from '../../resources/js/admin-builder-add.js';
import { adding } from '../../resources/js/sf-builder-add.js';

const wait = (ms = 0) => new Promise((r) => setTimeout(r, ms));
const say = (k, w = {}) => (w.n ? `${k}:${w.n}` : k);
const opt = { say, max: 3, pics: true };
const TEXTS = {
    hero: ['heading', 'cta_label', 'cta2_label'],
    hero_slider: ['slides.*.heading', 'slides.*.cta_label', 'slides.*.cta2_label'],
    pricing: ['plans.*.name', 'plans.*.features'],
};
const of = (type, props, more = {}) => addsOf(type, props, TEXTS[type] ?? [], { ...opt, ...more }).map((a) => [a.kind, a.path, a.text]);

test('a banner offers its picture, and the second button while that has no words', () => {
    assert.deepEqual(of('hero', { image_url: null, cta2_label: ' ' }), [['bg', 'image_url', 'add_bg'], ['btn', 'cta2_label', 'add_btn2']]);
    assert.deepEqual(of('hero', { image_url: 7, cta_label: '', cta2_label: 'Gọi' }), [['bg', 'image_url', 'add_bg_on']], 'an empty first button is not offered there');
    assert.deepEqual(of('page_header', {}), [['bg', 'image_url', 'add_bg']]);
});

test('each slide offers its own buttons and picture, by its number', () => {
    assert.deepEqual(of('hero_slider', { slides: [{ cta_label: 'A', cta2_label: 'B' }, { cta_label: '' }] }), [
        ['bg', 'slides.0.image_url', 'add_slide:1'], ['bg', 'slides.1.image_url', 'add_slide:2'],
        ['btn', 'slides.1.cta_label', 'add_btn'], ['btn', 'slides.1.cta2_label', 'add_btn2'],
    ]);
});

test('a plan offers one more line until it is full; an empty picture’s place offers the library', () => {
    assert.deepEqual(of('pricing', { plans: [{ features: 'a\n\nb' }, { features: 'a\nb\nc' }, {}] }), [['line', 'plans.0.features', 'add_line'], ['line', 'plans.2.features', 'add_line']]);
    assert.deepEqual(of('about', { image_url: null }), [['pic', 'image_url', 'add_pic']]);
    assert.deepEqual(of('about', { image_url: 5 }), []);
    assert.deepEqual(of('team', { members: [{ photo: 3 }, {}] }), [['pic', 'members.0.photo', 'add_photo_on'], ['pic', 'members.1.photo', 'add_photo']], 'a photo that is there is changed');
    assert.deepEqual(of('testimonial', { items: [{}] }), [['pic', 'items.0.avatar', 'add_avatar']]);
    assert.deepEqual(of('testimonial', { items: [{ avatar: 4 }] }), [['pic', 'items.0.avatar', 'add_avatar_on']]);
    assert.deepEqual(of('features', { items: [{ icon: 'check', title: 'A' }] }, { pics: false }), [['pic', 'items.0.icon', 'add_icon']], 'an icon needs no library');
    assert.deepEqual(of('quick_links', { items: [{ label: 'A' }] }), [['pic', 'items.0.icon', 'add_icon']]);
    assert.deepEqual(of('team', { members: [{}] }, { pics: false }), [], 'a member who may not open the library');
    assert.deepEqual(of('cta', { button2_label: '' }), [], 'a block the board draws no such button for');
});

test('a column with no part offers its place, each part counted in the column it is drawn in', () => {
    const at = (cols, ...items) => of('columns', { cols, items: items.map((col) => ({ kind: 'text', col })) }).map(([kind, path, text]) => `${kind} ${path} ${text}`);
    assert.deepEqual(at('3', '1', '3'), ['col cols.2.add add_col:2']);
    assert.deepEqual(at('2', '1', '4'), [], 'a part past the last column stands in that one');
    assert.deepEqual(at('4', undefined), ['col cols.2.add add_col:2', 'col cols.3.add add_col:3', 'col cols.4.add add_col:4'], 'no column is the first');
    assert.deepEqual(at(3, '1'), ['col cols.2.add add_col:2'], 'a number that is no text is not read, as on the page');
    assert.deepEqual(at('2', 2), ['col cols.2.add add_col:2'], 'nor is a part\'s own column when it is no text');
    assert.deepEqual(at(undefined), ['col cols.1.add add_col:1', 'col cols.2.add add_col:2'], 'no number is two columns');
    assert.ok(addShape({ i: 0, path: 'cols.2.add' }, 1));
});

test('a picture’s part of a column offers its place, named by its column, to a member who may open the library', () => {
    const props = { cols: '2', items: [{ kind: 'text', col: '1' }, { kind: 'image', col: '4', image: null }, { kind: 'image', col: '1', image: 7 }] };
    const offered = addsOf('columns', props, [], opt);
    assert.deepEqual(offered.map((a) => [a.kind, a.path, a.text, a.name]), [
        ['part', 'items.1.image', 'add_photo', 'add_photo: add_part:2'], ['part', 'items.2.image', 'add_photo', 'add_photo: add_part:1'],
    ], 'a part past the last column is named by that one');
    const twice = addsOf('columns', { cols: '2', items: ['1', '2', '1'].map((col) => ({ kind: 'image', col })) }, [], opt);
    assert.deepEqual(twice.map((a) => a.name), ['add_photo: add_part:1 1', 'add_photo: add_part:2', 'add_photo: add_part:1 2'], 'two in one column have a number each');
    assert.ok(offered.every((a) => addShape({ i: 0, path: a.path }, 1)));
    assert.deepEqual(of('columns', props, { pics: false }), []);
});

test('a press writes the board’s words, a link where there is none, one line after the last', () => {
    const w = (kind, path, props) => writesOf({ kind, path }, props, { say, max: 3 });
    assert.deepEqual(w('btn', 'cta2_label', {}), [['cta2_label', 'new_btn2'], ['cta2_url', '/lien-he']]);
    assert.deepEqual(w('btn', 'cta2_label', { cta2_url: '/a' }), [['cta2_label', 'new_btn2']], 'the link already there is kept');
    assert.deepEqual(w('btn', 'slides.1.cta_label', { slides: [{}, {}] }), [['slides.1.cta_label', 'new_btn'], ['slides.1.cta_url', '/lien-he']]);
    assert.deepEqual(w('line', 'plans.0.features', { plans: [{ features: 'a\r\n b \n' }] }), [['plans.0.features', 'a\nb\nnew_line']]);
    assert.deepEqual(w('line', 'plans.0.features', { plans: [{ features: 'a\nb\nc' }] }), []);
});

test('a button added where one with an icon stood starts without that icon and its place', () => {
    const w = (path, props) => writesOf({ kind: 'btn', path }, props, { say, max: 3 });
    assert.deepEqual(w('cta2_label', { cta2_label: '', cta2_url: '/a', cta2_icon: 'phone', cta2_icon_pos: 'before', cta_icon: 'check' }), [['cta2_label', 'new_btn2'], ['cta2_icon', null], ['cta2_icon_pos', null]]);
    assert.deepEqual(w('slides.1.cta_label', { slides: [{ cta_icon: 'phone' }, { cta_icon_pos: 'before' }] }), [['slides.1.cta_label', 'new_btn'], ['slides.1.cta_url', '/lien-he'], ['slides.1.cta_icon_pos', null]]);
});

test('a link chosen in the panel counts before the plain address: kept when it names something, else replaced with it', () => {
    // each of the three labels, as ButtonLink::of reads the two and EditsButtonActions::putButton keeps one of them
    for (const [at, word, wrap] of [['cta2', 'new_btn2', (p) => p], ['slides.0.cta', 'new_btn', (p) => ({ slides: [p] })], ['slides.0.cta2', 'new_btn2', (p) => ({ slides: [p] })]]) {
        const own = at.split('.').pop();
        const w = (link, url = null) => writesOf({ kind: 'btn', path: `${at}_label` }, wrap({ [`${own}_url`]: url, [`${own}_url_do`]: link }), { say, max: 3 });
        const label = [`${at}_label`, word];
        for (const link of [{ k: 'tel', phone: '0901 234 567' }, { k: 'page', page: '01J' }, { k: 'url', url: 'https://a.vn', blank: false }, { k: 'anchor', anchor: 'gia' }, { k: 'mail', email: 'a@b.vn' }, { k: 'file', media: '01J' }]) {
            assert.deepEqual(w(link), [label], `${at} ${link.k}: no second address beside the link`);
        }
        for (const link of [{ k: 'tel' }, { k: 'tel', phone: ' ' }, { k: 'page', page: '' }, { k: 'url', url: '', blank: true }, { k: 'mail', subject: 'Hỏi giá' }, []]) {
            assert.deepEqual(w(link), [label, [`${at}_url`, '/lien-he'], [`${at}_url_do`, null]], `${at} ${JSON.stringify(link)}: names nothing yet`);
        }
        assert.deepEqual(w({ k: 'tel' }, '/cu'), [label, [`${at}_url`, '/lien-he'], [`${at}_url_do`, null]], 'an address no page shows');
        assert.deepEqual(w(null, '/a'), [label]);
    }
});

test('where several say the same, each one’s name says whose it is, after the words on it', () => {
    const named = (type, props) => addsOf(type, props, TEXTS[type] ?? [], opt).map((a) => a.name);
    assert.deepEqual(named('pricing', { plans: [{ name: ' Gói A ' }, { name: '' }] }), ['add_line: Gói A', undefined]);
    assert.deepEqual(named('team', { members: [{ name: 'Lan' }, { name: 'Minh' }] }), ['add_photo: Lan', 'add_photo: Minh']);
    assert.deepEqual(named('testimonial', { items: [{ name: 'Anh Hải' }] }), ['add_avatar: Anh Hải']);
    assert.deepEqual(named('about', {}), [undefined], 'the only one of its block');
});

test('a press names a block of the page and a field, nothing else', () => {
    const ok = (d) => addShape({ i: 0, path: 'cta2_label', ...d }, 2);
    assert.equal(ok({}), true);
    assert.equal(ok({ path: 'slides.4.image_url' }), true);
    for (const bad of [{ i: 2 }, { i: '0' }, { path: '' }, { path: 7 }, { path: 'a.b' }, { path: "x')" }, { path: '__proto__.0.constructor.x' }, { path: '<b>' }]) {
        assert.equal(ok(bad), false, JSON.stringify(bad));
    }
    const win = {};
    const frames = { shown: { win, nonce: 'n' }, loading: null };
    const event = (data) => ({ origin: 'o', source: win, data: { type: 'add', nonce: 'n', i: 0, path: 'cta2_label', ...data } });
    assert.ok(trusted(event({}), { origin: 'o', frames, count: 1 }));
    assert.equal(trusted(event({ path: '../x' }), { origin: 'o', frames, count: 1 }), null);
    assert.equal(trusted(event({ nonce: 'm' }), { origin: 'o', frames, count: 1 }), null);
});

// The editor, its values and its calls
function editor(t, block, { adds = { on: true, pics: true, max: 12 } } = {}) {
    const dom = new JSDOM('<div id="pb-right"></div>', { url: 'https://site.test/admin' });
    const names = ['window', 'document', 'Element', 'Event', 'requestAnimationFrame'];
    const kept = names.map((n) => globalThis[n]);
    names.forEach((n) => {
        globalThis[n] = n === 'window' ? dom.window : n === 'requestAnimationFrame' ? (f) => setTimeout(f) : dom.window[n];
    });
    t.after(() => {
        names.forEach((n, k) => {
            globalThis[n] = kept[k];
        });
        dom.window.close();
    });
    const b = builder({ preview: '/p', say: { new_btn2: 'Nút phụ', new_line: 'Hạng mục mới', call_lost: 'LOST', call_error: 'ERROR' }, lib: {}, texts: TEXTS, adds });
    const told = [];
    const sets = [];
    let commits = 0;
    b.$refs = { frame_a: { focus() {} } };
    b.$nextTick = (f) => f?.();
    b.$wire = {
        $id: 'ed', prose: false, layoutVersion: 0, layoutEpoch: 1, blocks: [block],
        set(path, value, live) {
            sets.push([path, value, live]);
            const keys = path.split('.').slice(1);
            const last = keys.pop();
            keys.reduce((o, k) => o[k], b.$wire.blocks)[last] = value;
        },
        $commit: async () => {
            commits++;
            await wait(1);
            b.$wire.layoutVersion++;
            b.rev++;
        },
    };
    Object.assign(b, { names: ['Khối'], ids: ['abc123'], count: 1, sel: 0, open: true, view: 'frame', shown: 'a', hiddenAt: [], sharedAt: [] });
    b.frames = { a: { win: { postMessage: (m) => told.push(m) }, nonce: 'n', rev: 0 }, b: null };
    b.rev = 0;
    b.pace = { ask() {}, stop() {} };
    b.track();

    return { b, told, sets, commits: () => commits, doc: dom.window.document };
}

test('a press writes the field once, whatever the number of presses, as one step, and typing starts there', async (t) => {
    const e = editor(t, { type: 'hero', props: { heading: 'H', cta2_label: '' } });
    const press = () => e.b.addPress({ i: 0, path: 'cta2_label' });
    await Promise.all([press(), press()]);
    await press(); // the page on screen is from before
    assert.deepEqual(e.sets, [['blocks.0.props.cta2_label', 'Nút phụ', false], ['blocks.0.props.cta2_url', '/lien-he', false]]);
    assert.equal(e.commits(), 1);
    assert.equal(e.b.hist.past.length, 1);
    e.b.addStart();
    assert.equal(e.told.some((m) => m.type === 'start'), false, 'not to the page from before');
    e.b.frames.a.nonce = 'new';
    e.b.addStart();
    assert.deepEqual(e.told.at(-1), { i: 0, path: 'cta2_label', type: 'start', nonce: 'new' });
    assert.equal(e.b.addAsked({ i: 0, path: 'heading', own: true }), false, 'another field is not the one it asked for');
    assert.equal(e.b.addAsked({ i: 0, path: 'cta2_label', own: true }), false, 'said once');
});

test('two quick presses add one line', async (t) => {
    const e = editor(t, { type: 'pricing', props: { plans: [{ name: 'A', features: 'x' }] } });
    await Promise.all([1, 2].map(() => e.b.addPress({ i: 0, path: 'plans.0.features' })));
    assert.equal(e.b.$wire.blocks[0].props.plans[0].features, 'x\nHạng mục mới');
});

test('a field that is not offered is never written', async (t) => {
    const e = editor(t, { type: 'hero', props: { heading: '', cta2_label: 'Có rồi' } });
    for (const path of ['heading', 'cta2_label', 'cta2_url', 'plans.0.features']) {
        await e.b.addPress({ i: 0, path });
    }
    assert.deepEqual(e.sets, []);
});

test('nothing is offered on a hidden block, a shared one, or to a member who may not save', (t) => {
    const block = { type: 'hero', props: {} };
    const e = editor(t, block);
    assert.equal(e.b.addsNow().length, 2);
    e.b.hiddenAt = [0];
    assert.deepEqual(e.b.addsNow(), []);
    Object.assign(e.b, { hiddenAt: [], sharedAt: [0] });
    assert.deepEqual(e.b.addsNow(), []);
    assert.deepEqual(editor(t, block, { adds: { on: false, pics: true, max: 12 } }).b.addsNow(), []);
});

test('a picture’s press is the panel’s own button for that field', async (t) => {
    const e = editor(t, { type: 'hero_slider', props: { slides: [{}, {}] } });
    const hit = [];
    for (const n of [0, 1]) {
        const btn = e.doc.createElement('button');
        btn.setAttribute('wire:click', `openBlockImagePicker('0.props.slides.${n}.image_url')`);
        btn.addEventListener('click', () => hit.push(n));
        e.doc.getElementById('pb-right').append(btn);
    }
    await e.b.addPress({ i: 0, path: 'slides.1.image_url' });
    assert.deepEqual(hit, [1]);
    assert.deepEqual(e.sets, []);
});

test('a change that did not arrive is said and kept to be sent again', async (t) => {
    const e = editor(t, { type: 'hero', props: {} });
    e.b.$wire.$commit = () => Promise.reject(new Error('offline'));
    await e.b.addPress({ i: 0, path: 'cta2_label' });
    assert.equal(e.b.toast.tone, 'error');
    assert.deepEqual([e.b.dirty, e.b.added, e.b.adding], [true, null, false]);
});

// The editor's own way from a press to typing: the update's hook, the page asked for, its «ready» and what it
// asks; the server and the two frames are stood in for
function live(t, props = { heading: 'H', cta2_label: '' }) {
    const dom = new JSDOM(`<div id="pb-right"><input id="other"><input id="c2" type="text" wire:model.blur="blocks.0.props.cta2_label"></div>
        <iframe id="fa"></iframe><iframe id="fb"></iframe><form><input name="locale"><input name="title"><input name="blocks"><input name="nonce"></form>`, { url: 'https://site.test/admin', pretendToBeVisual: true });
    const names = ['window', 'document', 'Element', 'Event', 'requestAnimationFrame'];
    const kept = names.map((n) => globalThis[n]);
    const doc = dom.window.document;
    const swap = { window: dom.window, document: doc, Element: dom.window.Element, Event: dom.window.Event, requestAnimationFrame: (f) => setTimeout(f, 1) };
    Object.assign(globalThis, swap);
    const el = (id) => doc.getElementById(id);
    const form = doc.querySelector('form');
    form.submit = () => {};
    const b = builder({ preview: '/p', say: { new_btn2: 'Nút phụ', call_lost: 'LOST', call_error: 'ERROR' }, lib: {}, texts: TEXTS, adds: { on: true, pics: true, max: 12 } });
    t.after(() => {
        clearTimeout(b._timer);
        clearTimeout(b._slow);
        names.forEach((n, k) => {
            globalThis[n] = kept[k];
        });
        dom.window.close();
    });
    b.$refs = { frame_a: el('fa'), frame_b: el('fb'), form };
    b.$nextTick = (f) => Promise.resolve().then(() => f?.());
    // typing in the panel asks for a page later (DEBOUNCE), everything else at once
    b.pace = { ask: (ms, go) => ms === 0 && setTimeout(go), stop() {} };
    Object.assign(b, { readNames() {}, liveCount: () => 1, fitFrame() {}, itemReset() {}, focusBack() {}, forms: { redrawn() {} } });
    // `gate`: the answers wait for it
    const net = { gate: null, fail: false };
    const send = async (change = () => {}) => {
        const [good, end] = [[], []];
        b.committing({ component: { id: 'ed' }, succeed: (f) => good.push(f), respond: (f) => end.push(f) });
        await wait(1);
        await net.gate;
        if (net.fail) {
            end.forEach((f) => f());
            throw new Error('offline');
        }
        change();
        b.$wire.layoutVersion++;
        good.forEach((f) => f());
        end.forEach((f) => f());

        return b.$wire.layoutVersion;
    };
    b.$wire = {
        $id: 'ed', prose: false, locale: 'vi', title: 'T', layoutVersion: 0, layoutEpoch: 1, blocks: [{ type: 'hero', props }],
        set(path, value) {
            const keys = path.split('.').slice(1);
            const last = keys.pop();
            keys.reduce((o, k) => o[k], b.$wire.blocks)[last] = value;
            if (last === 'cta2_label') {
                el('c2').value = value;
            }
        },
        $commit: () => send(),
        restoreLayout: (json) => send(() => {
            b.$wire.blocks = JSON.parse(json);
        }),
    };
    Object.assign(b, { names: ['Khối'], ids: ['abc123'], count: 1, sel: 0, open: true, view: 'frame', shown: 'a', rev: 0 });
    b.frames = { a: { win: dom.window, nonce: 'n', rev: 0, print: b.printNow() }, b: { win: null, nonce: null, rev: -1, print: null } };
    b.lastPrint = b.printNow();
    b.track();
    const told = [];
    const tell = b.tell;
    b.tell = function (type, d) {
        told.push(type);

        return tell.call(this, type, d);
    };
    const from = (slot, d) => b.message({ origin: 'https://site.test', source: b.frames[slot].win, data: { nonce: b.frames[slot].nonce, ...d } });

    return {
        b, told, net, el,
        press: () => from('a', { type: 'add', i: 0, path: 'cta2_label' }),
        say: (d) => from(b.shown, d),
        // the page on its way is drawn
        ready: async () => {
            await until(() => b.loading !== null, 'a page is on its way');
            const slot = b.loading;
            b.frames[slot].win ??= dom.window;
            from(slot, { type: 'ready', n: 1, height: 500 });
            await wait(3);
        },
        focus: () => doc.activeElement.id,
        started: () => told.filter((x) => x === 'start').length,
    };
}
const until = async (ok, what) => {
    for (let k = 0; k < 400 && !ok(); k++) {
        await wait(5);
    }
    assert.ok(ok(), what);
};
/** The write of a press has ended and the page that shows it is asked for. */
const landed = (e) => until(() => !e.b.adding && e.b.loading !== null, 'the page with the words is on its way');
const ASKED = { type: 'text', i: 0, ask: 1, text: 'Nút phụ', path: 'cta2_label', of: 1, card: false, y: 10 };

test('a picture asked for on the page opens though the next page took its place meanwhile, not once the member went elsewhere', async (t) => {
    for (const [meanwhile, want] of [[() => {}, ['image_url']], [(e) => e.ready(), ['image_url']], [(e) => e.el('other').focus(), []]]) {
        const e = live(t, { heading: 'H', image_url: '' });
        await wait(20); // (nothing asked for as it opens is still on its way)
        const opened = [];
        e.b.addPic = (i, path) => opened.push(path);
        e.el('fa').focus();
        Object.assign(e.b.frames.b, { win: document.defaultView, nonce: 'm', rev: 0, print: e.b.printNow(), ids: ['abc123'], at: null });
        e.b.loading = 'b';
        const flush = e.b.flush;
        e.b.flush = async function () {
            await flush.call(this);
            await meanwhile(e);
        };
        await e.b.addPress({ i: 0, path: 'image_url' });
        assert.deepEqual(opened, want);
    }
});

test('from a press to typing: the page drawn with the words is told once, and they open', async (t) => {
    const e = live(t);
    e.press();
    await landed(e);
    await e.ready();
    assert.deepEqual([e.started(), e.focus()], [1, 'fb']);
    e.say({ ...ASKED, own: true });
    await until(() => e.b.typing?.path === 'cta2_label', 'the words are open');
    assert.equal(e.told.at(-1), 'edit');
});

test('a page drawn before the editor has the words: typing starts once it has them', async (t) => {
    const e = live(t);
    let answer;
    e.net.gate = new Promise((go) => {
        answer = go;
    });
    e.press();
    await until(() => e.b.$wire.blocks[0].props.cta2_label !== '', 'the write is on its way');
    e.b.load();
    await e.ready();
    assert.equal(e.started(), 0, 'what the page asks now would not be acted on');
    answer();
    await until(() => e.started() === 1, 'typing starts');
    e.say({ ...ASKED, own: true });
    await until(() => e.b.typing?.path === 'cta2_label', 'the words are open');
});

test('a page that never asks about the words is told of them once: later pages leave the focus alone', async (t) => {
    const e = live(t);
    e.press();
    await landed(e);
    await e.ready();
    for (const v of ['a', 'ab']) {
        e.el('other').focus();
        e.b.$wire.blocks[0].props.heading = v;
        e.b.load();
        await e.ready();
        assert.equal(e.focus(), 'other');
    }
    assert.equal(e.started(), 1);
});

test('typing does not start for a member who has gone on: undone, a panel’s field, a page that failed', async (t) => {
    const goes = {
        undo: async (e) => {
            assert.equal(await e.b.step(-1), true);
            await until(() => e.b.pending === 0 && !JSON.stringify(e.b.lastPrint).includes('Nút phụ'), 'the page without the button is on its way');
        },
        'the focus in the panel': (e) => e.el('other').focus(),
        'a field left again': (e) => e.b.focusIn({ target: e.el('other') }),
        'typing in the panel': (e) => e.b.typed({ target: e.el('other') }),
        'a page that failed': async (e) => {
            e.b.failed(500, 0);
            e.b.retry();
        },
    };
    for (const [what, go] of Object.entries(goes)) {
        await t.test(what, async (s) => {
            const e = live(s);
            e.press();
            await landed(e);
            await go(e);
            const focus = e.focus();
            await e.ready();
            assert.equal(e.started(), 0);
            assert.equal(e.focus(), focus);
            assert.equal(e.b.added, null);
        });
    }
});

test('the page’s question about the words added is refused once the member is in the panel', async (t) => {
    const e = live(t);
    e.press();
    await landed(e);
    await e.ready();
    e.el('other').focus();
    e.b.focusIn({ target: e.el('other') });
    e.say({ ...ASKED, own: true });
    await wait(10);
    assert.deepEqual([e.b.typing, e.focus()], [null, 'other']);
    e.say(ASKED);
    await until(() => e.b.typing?.path === 'cta2_label', 'a click on them opens them');
});

test('the builder opens again after a page was shown: no part of it takes the place of another', async (t) => {
    const e = live(t);
    const open = e.b.start;
    e.b.load();
    e.b.$wire.blocks[0].props.heading = 'Khác';
    await e.ready();
    assert.equal(typeof open, 'function');
    assert.equal(e.b.start, open);
    const parts = addParts({ on: true, pics: true, max: 1 });
    const whole = builder({ say: {}, adds: { on: true, pics: true, max: 1 } });
    for (const k of Object.keys(parts)) {
        assert.equal(String(whole[k]), String(parts[k]), k);
    }
});

test('closing the builder drops the words waited for', async (t) => {
    const e = live(t);
    e.b.forms.sync = () => {};
    e.press();
    await landed(e);
    assert.equal(e.b.added?.path, 'cta2_label');
    e.b.close(false);
    assert.equal(e.b.added, null);
});

test('after a write that was refused or lost, the page is drawn again and takes clicks', async (t) => {
    const e = live(t);
    e.net.fail = true;
    e.press();
    await landed(e);
    assert.equal(e.b.toast.tone, 'error');
    await e.ready();
    assert.equal(e.started(), 0);
    assert.equal(e.b.typeCurrent(e.b.frames[e.b.shown], e.b.rev), true);
    e.b.sel = null;
    e.say({ type: 'select', i: 0, kb: true });
    assert.equal(e.b.sel, 0, 'a block is chosen on the page');
});

test('words typed in the panel while the write is on its way are not taken for a write that failed', async (t) => {
    const e = live(t);
    let answer;
    e.net.gate = new Promise((go) => {
        answer = go;
    });
    e.press();
    await until(() => e.b.$wire.blocks[0].props.cta2_label !== '', 'the write is on its way');
    e.b.typed({ target: e.el('other') });
    answer();
    await until(() => !e.b.adding && e.b.$wire.layoutVersion === 1, 'the write has landed');
    assert.deepEqual([e.b.$wire.layoutVersion, e.b.toast, e.b.dirty], [1, null, true]);
});

// The page: where each button stands
function page(t, html, names = new Map()) {
    const dom = new JSDOM(`<!doctype html><body>${html}<div class="pbx"><button class="pbx-pick" data-i="0"></button></div></body>`, { pretendToBeVisual: true });
    const kept = [globalThis.window, globalThis.document];
    [globalThis.window, globalThis.document] = [dom.window, dom.window.document];
    t.after(() => {
        [globalThis.window, globalThis.document] = kept;
        dom.window.close();
    });
    const doc = dom.window.document;
    const sent = [];
    const layer = doc.querySelector('.pbx');
    const add = adding({ layer, send: (m) => sent.push(m), field: (n) => names.get(n.data) ?? '', inv: () => 1 });

    return { doc, layer, sent, add, set: (...list) => add.set({ i: 0, list: list.map(([kind, path, text = path, name]) => ({ kind, path, text, name })) }), own: () => Array.from(layer.querySelectorAll('.pbx-add')) };
}

test('the buttons follow the block’s own in the tab order, say their field, and leave no trace when gone', (t) => {
    const html = '<section data-pb-i="0"><section class="hero"><div class="hero__content"><h2>A</h2></div></section></section>';
    const p = page(t, html);
    const before = p.doc.querySelector('[data-pb-i]').outerHTML;
    p.set(['bg', 'image_url', 'Thêm ảnh nền'], ['btn', 'cta2_label', '<b>Thêm</b>']);
    assert.deepEqual(Array.from(p.layer.children, (b) => b.className), ['pbx-pick', 'pbx-add pbx-add--bg', 'pbx-add pbx-add--btn']);
    assert.equal(p.own()[1].textContent, '<b>Thêm</b>', 'words, never markup');
    assert.equal(p.doc.querySelector('.hero__content').lastElementChild.className, 'pbx-room pbx-room--btn');
    p.own()[1].click();
    assert.deepEqual(p.sent, [{ type: 'add', i: 0, path: 'cta2_label' }]);
    p.own()[1].focus();
    p.own()[1].dispatchEvent(new p.doc.defaultView.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.equal(p.doc.activeElement.className, 'pbx-pick');
    p.set();
    assert.equal(p.doc.querySelector('[data-pb-i]').outerHTML, before);
});

test('the banner’s button stands 12px and 40px in from its corner, 6px and 6px on a phone-wide page, and always has its words', (t) => {
    const p = page(t, '<section data-pb-i="0"><section class="hero"></section></section>');
    const view = p.doc.defaultView;
    const box = (width, height) => ({ left: 0, top: 0, right: width, bottom: height, width, height });
    view.Element.prototype.getBoundingClientRect = function () {
        return this.classList.contains('hero') ? box(view.innerWidth, 400) : this.classList.contains('pbx-add') ? box(44, 44) : box(0, 0);
    };
    for (const [wide, at] of [[1280, ['12px', '40px']], [641, ['12px', '40px']], [640, ['6px', '6px']], [390, ['6px', '6px']]]) {
        view.innerWidth = wide;
        p.set(['bg', 'image_url', 'Đổi ảnh nền']);
        p.add.place();
        const [b] = p.own();
        assert.deepEqual([b.style.left, b.style.top], at, `${wide}px`);
        assert.deepEqual([b.textContent, b.querySelector('span').textContent, b.title], ['Đổi ảnh nền', 'Đổi ảnh nền', 'Đổi ảnh nền']);
    }
});

test('only the slide shown has buttons', (t) => {
    const slide = (n, on) => `<div class="sf-slide${on ? ' is-active' : ''}" data-pb-slide="${n}"><div class="sf-slide__content"></div></div>`;
    const p = page(t, `<div data-pb-i="0"><section class="sf-slider" data-sf-slider>${slide(0, false)}${slide(1, true)}</section></div>`);
    p.set(['bg', 'slides.0.image_url'], ['bg', 'slides.1.image_url'], ['btn', 'slides.1.cta_label']);
    assert.deepEqual(p.own().map((b) => b.dataset.path), ['slides.1.image_url', 'slides.1.cta_label']);
    p.doc.querySelectorAll('.sf-slide').forEach((s) => s.classList.toggle('is-active'));
    p.add.paint();
    assert.deepEqual(p.own().map((b) => b.dataset.path), ['slides.0.image_url']);
});

test('a plan’s and a person’s place is found by the field its name was drawn from, not by its order', (t) => {
    const names = new Map([['Gói B', 'plans.2.name'], ['Lan', 'members.1.name']]);
    const p = page(t, '<div data-pb-i="0"><ul><li class="sf-plan"><h3>Gói B</h3><ul class="sf-plan__features"><li>x</li></ul><a class="sf-plan__cta">Chọn</a></li><li><span class="sf-member__photo--initial">L</span><h3>Lan</h3></li></ul></div>', names);
    p.set(['line', 'plans.0.features'], ['line', 'plans.2.features', 'Thêm hạng mục', 'Thêm hạng mục: Gói B'], ['pic', 'members.1.photo', 'Bấm để thêm ảnh', 'Bấm để thêm ảnh: Lan']);
    assert.deepEqual(p.own().map((b) => b.dataset.path), ['plans.2.features', 'members.1.photo'], 'a plan the page leaves out gets none');
    assert.equal(p.doc.querySelector('.sf-plan__features').nextElementSibling.className, 'pbx-room');
    assert.deepEqual(p.own().map((b) => [b.textContent, b.title, b.getAttribute('aria-label')]), [
        ['Thêm hạng mục', '', 'Thêm hạng mục: Gói B'], ['', 'Bấm để thêm ảnh', 'Bấm để thêm ảnh: Lan'],
    ]);
    p.set(['pic', 'members.1.photo', 'Bấm để thêm ảnh']);
    assert.equal(p.own()[0].getAttribute('aria-label'), 'Bấm để thêm ảnh');
});

test('an icon and a photo that are there have a button over them; an item drawn with no icon has none', (t) => {
    const names = new Map([['Nhanh', 'items.0.title'], ['Rẻ', 'items.1.title'], ['Gọi', 'items.2.label'], ['Lan', 'members.0.name']]);
    const p = page(t, '<div data-pb-i="0"><ul><li><span class="sf-fcard__icon"><svg></svg></span><h3>Nhanh</h3></li><li><h3>Rẻ</h3></li><li><a><span class="sf-qlinks__icon"></span>Gọi</a></li><li><img class="sf-member__photo"><h3>Lan</h3></li></ul></div>', names);
    p.set(['pic', 'items.0.icon', 'Đổi'], ['pic', 'items.1.icon', 'Đổi'], ['pic', 'items.2.icon', 'Đổi'], ['pic', 'members.0.photo', 'Đổi ảnh']);
    assert.deepEqual(p.own().map((b) => [b.dataset.path, b.tagName, b.textContent]), [['items.0.icon', 'BUTTON', ''], ['items.2.icon', 'BUTTON', ''], ['members.0.photo', 'BUTTON', '']]);
});

test('an empty column pressed on the page opens its kinds in the panel and writes nothing', async (t) => {
    const e = editor(t, { type: 'columns', props: { cols: '2', items: [{ kind: 'text', col: '1' }] } });
    e.doc.getElementById('pb-right').innerHTML = '<section data-pb-col="0.2"><button data-pb-coladd="0.2"></button></section>';
    let narrow = false;
    globalThis.window.matchMedia = () => ({ matches: narrow });
    let scrolled = 0;
    globalThis.window.Element.prototype.scrollIntoView = function () { scrolled += this.dataset.pbCol === '0.2' ? 1 : 0; };
    const h1fo = {};
    Object.assign(e.b.$refs, { h1fo });
    Object.assign(e.b, { inspTab: 'look', sub: { i: 0, prop: 'items' }, item: { i: 0, list: 'items', n: 0 }, drawer: null });
    await e.b.addPress({ i: 0, path: 'cols.1.add' });
    assert.equal(e.b.colOpen, null, 'a column with a part has no such place');
    await e.b.addPress({ i: 0, path: 'cols.2.add' });
    await until(() => e.doc.activeElement.dataset.pbColadd === '0.2', 'the focus is on the column’s button');
    assert.deepEqual([e.b.colOpen, e.b.item, e.b.inspTab, e.b.sub, e.b.drawer, e.sets, e.b.adding, scrolled], [{ i: 0, col: 2 }, null, 'content', null, null, [], false, 1]);
    narrow = true;
    await e.b.addPress({ i: 0, path: 'cols.2.add' });
    assert.deepEqual([e.b.drawer, e.b._drawerFrom === h1fo], ['right', true], 'closed, the focus has a place that stays');
    // open already: it keeps the place the focus came from
    const from = {};
    e.b._drawerFrom = from;
    await e.b.addPress({ i: 0, path: 'cols.2.add' });
    assert.equal(e.b._drawerFrom, from);
});

test('an empty column’s button is as wide as the column, which gets the button’s height; a column that was not marked empty is not marked after', (t) => {
    const p = page(t, '<section data-pb-i="0"><section class="sf-cols"><div class="sf-cols__grid"><div class="sf-cols__col"></div></div></section></section>');
    const box = (width, height) => ({ left: 0, top: 0, right: width, bottom: height, width, height });
    p.doc.defaultView.Element.prototype.getBoundingClientRect = function () {
        return this.classList.contains('pbx-add--col') ? box(200, 130) : this.classList.contains('pbx-room--col') ? box(240, 0) : box(0, 0);
    };
    p.set(['col', 'cols.1.add', 'Cột 1 trống']);
    assert.deepEqual([p.own()[0].style.width, p.doc.querySelector('.pbx-room--col').style.height], ['240px', '130px']);
    p.set();
    assert.equal(p.doc.querySelector('.sf-cols__col').className, 'sf-cols__col');
});

test('an empty column’s button stands in it, also where the page hides such a column, and leaves it as it was', (t) => {
    const p = page(t, '<section data-pb-i="0"><section class="sf-cols"><div class="sf-cols__grid"><div class="sf-cols__col"><p>A</p></div><div class="sf-cols__col sf-cols__col--empty"></div></div></section></section>');
    const before = p.doc.querySelector('[data-pb-i]').outerHTML;
    p.set(['col', 'cols.2.add', 'Cột 2 trống'], ['col', 'cols.4.add', 'Cột 4 trống']);
    const cell = p.doc.querySelectorAll('.sf-cols__col')[1];
    assert.deepEqual([cell.className, cell.firstElementChild.className, p.own().map((b) => b.textContent)], ['sf-cols__col', 'pbx-room pbx-room--col', ['Cột 2 trống']]);
    p.own()[0].click();
    assert.deepEqual(p.sent, [{ type: 'add', i: 0, path: 'cols.2.add' }]);
    p.set();
    assert.equal(p.doc.querySelector('[data-pb-i]').outerHTML, before);
});

test('a column’s empty picture has its button over the place the page keeps; a picture drawn has none', (t) => {
    const p = page(t, '<section data-pb-i="0"><section class="sf-cols"><div class="sf-cols__grid"><div class="sf-cols__col"><div data-pb-nopic="1"></div><img></div></div></section></section>');
    p.doc.defaultView.Element.prototype.getBoundingClientRect = function () {
        return this.hasAttribute('data-pb-nopic') ? { left: 20, top: 30, width: 240, height: 180, right: 260, bottom: 210 } : { left: 0, top: 0, width: 0, height: 0, right: 0, bottom: 0 };
    };
    const before = p.doc.querySelector('[data-pb-i]').outerHTML;
    p.set(['part', 'items.1.image', 'Bấm để thêm ảnh', 'Bấm để thêm ảnh: Cột 1 · Ảnh'], ['part', 'items.2.image', 'Bấm để thêm ảnh']);
    const [b, ...more] = p.own();
    assert.deepEqual([b.textContent, b.getAttribute('aria-label'), b.querySelectorAll('svg').length, more.length], ['Bấm để thêm ảnh', 'Bấm để thêm ảnh: Cột 1 · Ảnh', 1, 0]);
    assert.deepEqual([b.style.left, b.style.top, b.style.width, b.style.height], ['20px', '30px', '240px', '180px']);
    b.click();
    assert.deepEqual(p.sent, [{ type: 'add', i: 0, path: 'items.1.image' }]);
    p.set();
    assert.equal(p.doc.querySelector('[data-pb-i]').outerHTML, before);
});

test('a column’s empty picture pressed on the page opens that part in the panel, the focus on its picture’s button, and writes nothing', async (t) => {
    const e = editor(t, { type: 'columns', props: { cols: '2', items: [{ kind: 'text', col: '1' }, { kind: 'image', col: '2', image: null }] } });
    e.doc.getElementById('pb-right').innerHTML = '<div data-pb-item="0.items.1"><button data-pb-colback></button><div data-picker-home><button id="choose"></button></div></div>';
    let narrow = false;
    globalThis.window.matchMedia = () => ({ matches: narrow });
    Object.assign(e.b.$refs, { h1fo: {} });
    Object.assign(e.b, { inspTab: 'look', sub: { i: 0, prop: 'items' }, colOpen: { i: 0, col: 1 }, item: null, drawer: null });
    await e.b.addPress({ i: 0, path: 'items.0.image' });
    assert.equal(e.b.item, null, 'words have no picture');
    await e.b.addPress({ i: 0, path: 'items.1.image' });
    await until(() => e.doc.activeElement.id === 'choose', 'the focus is on «Chọn ảnh»');
    assert.deepEqual([e.b.item, e.b.inspTab, e.b.sub, e.b.colOpen, e.b.drawer, e.sets, e.b.adding], [{ i: 0, list: 'items', n: 1 }, 'content', null, null, null, [], false]);
    narrow = true;
    await e.b.addPress({ i: 0, path: 'items.1.image' });
    assert.equal(e.b.drawer, 'right');
});

test('a picture asked for on the page is not opened over a field the member went to while the words before it were sent', async (t) => {
    const l = live(t);
    const opened = [];
    l.b.addPic = (i, path) => opened.push(path);
    const flush = l.b.flush;
    for (const away of [false, true]) {
        l.b.flush = async function () {
            await flush.call(this);
            if (away) {
                document.getElementById('other').focus();
            }
        };
        await l.b.addPress({ i: 0, path: 'image_url' });
        assert.equal(opened.length, 1);
    }
});
