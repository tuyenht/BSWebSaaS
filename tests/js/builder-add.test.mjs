// Adding on the page itself in the page builder: which buttons a block gets and what a press writes
// (resources/js/admin-builder-add.js), and where the page puts them (resources/js/sf-builder-add.js).
// `node --test tests/js/builder-add.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { builder, trusted } from '../../resources/js/admin-builder.js';
import { addShape, addsOf, writesOf } from '../../resources/js/admin-builder-add.js';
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
    assert.deepEqual(of('team', { members: [{ photo: 3 }, {}] }), [['pic', 'members.1.photo', 'add_photo']]);
    assert.deepEqual(of('testimonial', { items: [{}] }), [['pic', 'items.0.avatar', 'add_avatar']]);
    assert.deepEqual(of('team', { members: [{}] }, { pics: false }), [], 'a member who may not open the library');
    assert.deepEqual(of('cta', { button2_label: '' }), [], 'a block the board draws no such button for');
});

test('a press writes the board’s words, a link where there is none, one line after the last', () => {
    const w = (kind, path, props) => writesOf({ kind, path }, props, { say, max: 3 });
    assert.deepEqual(w('btn', 'cta2_label', {}), [['cta2_label', 'new_btn2'], ['cta2_url', '/lien-he']]);
    assert.deepEqual(w('btn', 'cta2_label', { cta2_url: '/a' }), [['cta2_label', 'new_btn2']], 'the link already there is kept');
    assert.deepEqual(w('btn', 'slides.1.cta_label', { slides: [{}, {}] }), [['slides.1.cta_label', 'new_btn'], ['slides.1.cta_url', '/lien-he']]);
    assert.deepEqual(w('line', 'plans.0.features', { plans: [{ features: 'a\r\n b \n' }] }), [['plans.0.features', 'a\nb\nnew_line']]);
    assert.deepEqual(w('line', 'plans.0.features', { plans: [{ features: 'a\nb\nc' }] }), []);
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
    b.$nextTick = (f) => f();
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
    assert.deepEqual(e.told.at(-1), { i: 0, path: 'cta2_label', type: 'start', nonce: 'n' });
    assert.equal(e.b.addAsked({ i: 0, path: 'heading' }), false, 'another field is not the one it asked for');
    assert.equal(e.b.addAsked({ i: 0, path: 'cta2_label' }), false, 'said once');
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
    assert.deepEqual([e.b.dirty, e.b.start, e.b.adding], [true, null, false]);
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

    return { doc, layer, sent, add, set: (...list) => add.set({ i: 0, list: list.map(([kind, path, text = path]) => ({ kind, path, text })) }), own: () => Array.from(layer.querySelectorAll('.pbx-add')) };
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
    p.set(['line', 'plans.0.features'], ['line', 'plans.2.features'], ['pic', 'members.1.photo', 'Bấm để thêm ảnh']);
    assert.deepEqual(p.own().map((b) => b.dataset.path), ['plans.2.features', 'members.1.photo'], 'a plan the page leaves out gets none');
    assert.equal(p.doc.querySelector('.sf-plan__features').nextElementSibling.className, 'pbx-room');
    assert.equal(p.own()[1].getAttribute('aria-label'), 'Bấm để thêm ảnh');
});
