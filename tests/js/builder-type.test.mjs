// Typing on the page itself in the page builder: which field words clicked on the page belong to
// (resources/js/admin-builder-type.js), what the page does while they are typed in
// (resources/js/sf-builder-type.js, through sf-builder-bridge.js), and how the editor writes them.
// `node --test tests/js/builder-type.test.mjs`.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { builder, trusted } from '../../resources/js/admin-builder.js';
import { sameFields } from '../../resources/js/builder-words.js';
import { emptyKey, fieldOf, inputOf, twinsOf, typeable, typeShape } from '../../resources/js/admin-builder-type.js';

const ORIGIN = 'https://site.test';
const NONCE = 'a'.repeat(32);
const TEXTS = ['heading', 'cta_label', 'items.*.title', 'items.*.text', 'paragraphs.*'];
// the mark the server puts after a field's words in the builder's frame (WordMarks)
const mark = (path) => '\u2063' + Array.from(Buffer.from(path).toString('hex'), (h) => String.fromCharCode(0xfe00 + Number.parseInt(h, 16))).join('') + '\u2063';
// while `lost`, the part of the page that types cannot be loaded (the network, a file replaced meanwhile)
let lost = false;
registerHooks({
    resolve(specifier, context, next) {
        if (lost && specifier === './sf-builder-type.js') {
            throw new Error('not loaded');
        }

        return next(specifier, context);
    },
});
const wait = (ms = 0) => new Promise((r) => setTimeout(r, ms));

test('the words of one plain-text field, and only those, name that field', () => {
    const props = { heading: '  Về chúng tôi\r\nHôm nay ', cta_label: 'Liên hệ', cta_url: '/lien-he', html: '<p>Đậm</p>', kind: 'Lạ', count: 12, items: [{ title: 'A', text: 'x' }, { title: 'B', text: 'y' }] };
    const of = (text, path, n = 1) => fieldOf(props, TEXTS, { text, path, of: n });
    assert.equal(of('Liên hệ', 'cta_label'), 'cta_label');
    assert.equal(of('Về chúng tôi\nHôm nay', 'heading'), 'heading', 'spaces around it and the kind of line end do not count');
    assert.equal(of('B', 'items.1.title'), 'items.1.title');
    assert.equal(of('Liên', 'cta_label'), null, 'a part of a field is not the field');
    assert.equal(of('liên hệ', 'cta_label'), null);
    assert.equal(of('/lien-he', 'cta_url'), null, 'a link address');
    assert.equal(of('Đậm', 'html'), null, 'formatted text');
    assert.equal(of('Lạ', 'kind'), null, 'a value that is not a text field');
    assert.equal(of('12', 'count'), null, 'a number');
    assert.equal(of('', ''), null);
    assert.equal(of('Liên hệ', 'cta_label', 2), null, 'the page says it twice');
    assert.equal(of('Liên hệ', 'cta_label', 0), null);
    assert.equal(fieldOf(props, undefined, { text: 'Liên hệ', path: 'cta_label', of: 1 }), null, 'a block type with no text field');
});

test('words the page says by itself are no field’s, even when a field that is not drawn holds the same', () => {
    // the server names the field of each text it drew from one (EntryEditorTypeOnPageTest has every such text)
    const plans = { plans: [{ name: 'Gói A', cta_label: 'Liên hệ' }, { name: 'Gói B', cta_label: '' }] };
    const texts = ['plans.*.name', 'plans.*.cta_label'];
    assert.equal(fieldOf(plans, texts, { text: 'Liên hệ', path: '', of: 1 }), null, 'a missing price');
    assert.equal(fieldOf(plans, texts, { text: 'Liên hệ', path: 'plans.1.cta_label', of: 1 }), null, 'a field that does not hold it');
    assert.equal(fieldOf(plans, texts, { text: 'Liên hệ', path: 'plans.0.cta_label', of: 1 }), 'plans.0.cta_label', 'the button itself');
});

test('the same words in two places of the block, on the page or in its values, are no field’s', () => {
    const list = { heading: 'Khác', items: [{ title: 'Xem', text: 'a' }, { title: 'b', text: 'c' }, { title: 'Xem', text: 'd' }] };
    assert.equal(fieldOf(list, TEXTS, { text: 'Xem', path: 'items.0.title', of: 2 }), null);
    assert.equal(fieldOf(list, TEXTS, { text: 'Xem', path: 'items.0.title', of: 1 }), null, 'one of them is not on the page');
    const other = { heading: 'default', variant: 'default' };
    assert.equal(fieldOf(other, TEXTS, { text: 'default', path: 'heading', of: 1 }), null, 'another setting holds the same word');
    assert.deepEqual(typeable({ ...list, cta_url: '/a', html: '<p>z</p>' }, TEXTS), ['Khác', 'a', 'b', 'c', 'd']);
    assert.deepEqual(typeable({ heading: 'Xem', cta_label: 'Xem', items: [] }, TEXTS), []);
});

test('equal words are told apart by the fields the page drew them from, only when it drew every one, in order', () => {
    const say = 'Xem thêm';
    const slides = { cta2_label: say, slides: [{ cta_label: say }, { cta_label: say, cta_icon: say }, { cta_label: say }, { cta_label: 'Khác' }] };
    const texts = ['slides.*.cta_label', 'cta2_label', 'kind'];
    const all = ['slides.0.cta_label', 'slides.1.cta_label', 'slides.2.cta_label', 'cta2_label'];
    const of = (path, paths = all, n = paths?.length ?? 4) => fieldOf(slides, texts, { text: say, path, of: n, paths });
    all.forEach((path) => assert.equal(of(path), path));
    assert.equal(of('slides.1.cta_label', ['cta2_label', ...all.slice(0, 3)]), 'slides.1.cta_label', 'a block’s own fields have no order');
    assert.equal(of('slides.1.cta_label', all.slice(0, 3)), null, 'one of them is not on the page');
    assert.equal(of('slides.1.cta_label', [...all, '']), null, 'the theme says it too');
    assert.equal(of('slides.1.cta_label', [...all, all[0]]), null, 'the page draws one twice');
    assert.equal(of('slides.1.cta_label', [all[0], all[0], all[2], all[3]]), null, 'as many, but one twice and one not at all');
    assert.equal(of('slides.1.cta_label', [all[1], all[0], all[2], all[3]]), null, 'the page draws the list in another order');
    assert.equal(of('slides.3.cta_label'), null, 'a field that holds other words');
    assert.equal(of(''), null);
    assert.equal(of('slides.1.cta_label', null, 4), null, 'the page does not say which');
    assert.equal(fieldOf({ ...slides, variant: say }, texts, { text: say, path: all[1], of: 5, paths: [...all, 'variant'] }), null, 'a value that is not words of the page');
    assert.deepEqual(twinsOf({ ...slides, kind: 'Khác' }, texts).map(([text, paths]) => [text, paths.toSorted()]), [[say, all.toSorted()], ['Khác', ['kind', 'slides.3.cta_label']]]);
    assert.deepEqual(twinsOf({ ...slides, variant: say }, texts), []);
});

test('a glyph of the same name as the words of its button is no second place of them', () => {
    const props = { cta_label: 'phone', cta_icon: 'phone', cta_icon_pos: 'before', slides: [{ cta_label: 'before', cta_icon_pos: 'before' }] };
    const texts = ['cta_label', 'slides.*.cta_label'];
    assert.equal(fieldOf(props, texts, { text: 'phone', path: 'cta_label', of: 1 }), 'cta_label');
    assert.equal(fieldOf(props, texts, { text: 'before', path: 'slides.0.cta_label', of: 1 }), 'slides.0.cta_label');
});

test('an emptied text says what goes there by its field', () => {
    assert.equal(emptyKey('heading'), 'ie_title');
    assert.equal(emptyKey('items.2.title'), 'ie_title');
    assert.equal(emptyKey('button2_label'), 'ie_cta2');
    assert.equal(emptyKey('paragraphs.0'), 'ie_para');
    assert.equal(emptyKey('constructor'), 'ie_any');
});

const ASK = { type: 'text', nonce: NONCE, i: 1, ask: 3, text: 'Xin chào', path: 'heading', of: 1, card: false, y: 40 };

test('a message about words is believed only in its own shape, from the page on screen', () => {
    const win = {};
    const ctx = { origin: ORIGIN, frames: { shown: { win, nonce: NONCE }, loading: null }, count: 3 };
    const ok = (data, more = {}) => trusted({ origin: ORIGIN, source: win, data, ...more }, ctx) !== null;
    assert.equal(ok(ASK), true);
    assert.equal(ok({ ...ASK, y: -200 }), true, 'a text whose top is above the view');
    assert.equal(ok({ ...ASK, text: '', path: '', of: 0, card: true }), true);
    assert.equal(ok({ ...ASK, path: '' }), true, 'words of no field');
    for (const bad of [{ i: 3 }, { i: '1' }, { ask: 0 }, { ask: 1.5 }, { text: null }, { text: 'x'.repeat(20001) }, { path: 4 }, { path: null }, { path: 'x'.repeat(301) }, { of: 0 }, { of: 6000 }, { card: 1 }, { y: '4' }, { text: '', path: '', of: 1 }, { text: '', path: 'heading', of: 0 }]) {
        assert.equal(ok({ ...ASK, ...bad }), false, JSON.stringify(bad).slice(0, 60));
    }
    const two = { ...ASK, of: 2, paths: ['heading', ''] };
    assert.equal(ok(two), true, 'words said twice, each with its field');
    for (const bad of [{ paths: 'ab' }, { paths: ['heading'] }, { paths: ['heading', 4] }, { paths: ['heading', 'x'.repeat(301)] }, { of: 51, paths: Array(51).fill('') }]) {
        assert.equal(ok({ ...two, ...bad }), false, JSON.stringify(bad).slice(0, 60));
    }
    const hint = trusted({ origin: ORIGIN, source: win, data: { ...ASK, hint: { text: 5 } } }, ctx);
    assert.equal(hint.hint, null, 'a hint that is not one is dropped');
    for (const type of ['typed', 'done']) {
        const good = { type, nonce: NONCE, ask: 3, text: 'a', back: false };
        assert.equal(ok(good), true);
        assert.equal(ok(good, { origin: 'https://evil.test' }), false);
        assert.equal(ok(good, { source: {} }), false);
        assert.equal(ok({ ...good, nonce: 'b'.repeat(32) }), false);
        assert.equal(ok({ ...good, text: ['a'] }), false);
        assert.equal(ok({ ...good, text: 'x'.repeat(20001) }), false);
    }
    assert.equal(ok({ type: 'done', nonce: NONCE, ask: 3, text: 'a' }), false);
    assert.equal(typeShape({ type: 'typed', ask: null, text: '' }, 3), false);
});

// The page in the frame: jsdom lays nothing out, so an element's box is what `data-r` says (x,y,w,h)
let runs = 0;
async function page(t, html) {
    const dom = new JSDOM(`<!doctype html><html><head><meta name="bs-pb" content="${NONCE}"></head><body>${html}</body></html>`, { url: `${ORIGIN}/preview`, pretendToBeVisual: true });
    const w = dom.window;
    const doc = w.document;
    const sent = [];
    const parent = { postMessage: (m) => sent.push(m) };
    Object.defineProperty(w, 'parent', { value: parent, configurable: true });
    w.scrollTo = () => {};
    w.Element.prototype.getBoundingClientRect = function () {
        const [x, y, width, height] = (this.closest('.pbx-pick') ? '0,0,1000,1000' : this.dataset?.r ?? '0,0,0,0').split(',').map(Number);

        return { left: x, top: y, width, height, right: x + width, bottom: y + height };
    };
    // what a browser's own editing does with these two commands, at the end of the box
    doc.execCommand = (cmd, _, text) => {
        const el = doc.activeElement;
        el.append(cmd === 'insertLineBreak' ? doc.createElement('br') : text);
        el.dispatchEvent(new w.Event('input', { bubbles: true }));

        return true;
    };
    const names = ['window', 'document', 'HTMLElement', 'Element', 'MutationObserver', 'requestAnimationFrame', 'AbortController'];
    const kept = names.map((n) => globalThis[n]);
    names.forEach((n) => {
        globalThis[n] = n === 'window' ? w : n === 'document' ? doc : w[n];
    });
    t.after(() => {
        names.forEach((n, k) => {
            globalThis[n] = kept[k];
        });
        w.close();
    });
    await import(`../../resources/js/sf-builder-bridge.js?type=${++runs}`);
    const tell = (data, { source = parent, origin = ORIGIN, nonce = NONCE } = {}) => {
        const e = new w.MessageEvent('message', { data: { ...data, nonce }, origin });
        Object.defineProperty(e, 'source', { value: source });
        w.dispatchEvent(e);
    };
    tell({ type: 'init', names: ['Banner', 'Lưới'], say: { pick: 'Chọn :name' } });
    tell({ type: 'select', i: 0 });
    await wait(5); // the part that types is loaded once a block is chosen
    const pick = (i = 0) => doc.querySelector(`.pbx-pick[data-i="${i}"]`);
    const click = (x, y, i = 0) => {
        sent.length = 0;
        pick(i).dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1, clientX: x, clientY: y }));

        return sent.at(-1);
    };
    // opens the text at (x, y) as the editor does for a field that holds exactly these words
    const open = (x, y, more = {}) => {
        const ask = click(x, y);
        sent.length = 0;
        tell({ type: 'edit', ask: ask.ask, value: ask.text, multi: false, max: null, name: 'Tiêu đề', ph: 'Bấm để nhập', ...more });

        return doc.querySelector('.pbx-type');
    };
    const type = (el, text) => {
        el.textContent = text;
        el.dispatchEvent(new w.Event('input', { bubbles: true }));
    };
    const key = (el, k, more = {}) => {
        const e = new w.KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true, ...more });
        el.dispatchEvent(e);

        return e;
    };

    return { w, doc, sent, tell, click, open, type, key, pick, last: (kind) => sent.filter((m) => m.type === kind).at(-1) };
}
const HTML = `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400"><h1 class="t" data-r="0,0,500,50">Xin chào${mark('heading')}</h1>
<p data-r="0,60,500,50">Dòng 1
Dòng 2</p><a href="/x" data-r="0,120,100,30">Gọi ngay<span class="sr-only"> (mở thẻ mới)</span></a><ul data-r="0,200,900,100"><li data-r="0,200,100,40">Xem</li><li data-r="200,200,100,40">Xem</li></ul>
<div data-r="0,320,400,40">Một <b data-r="50,320,40,40">hai</b></div></section><section data-pb-i="1" data-r="0,400,1000,100">Khác</section></main>`;

test('a click on words of the chosen block asks about them; elsewhere it stays the click it was', async (t) => {
    const p = await page(t, HTML);
    assert.equal(p.click(10, 410, 1).type, 'select', 'a block not chosen yet is chosen');
    const m = p.click(10, 10);
    assert.deepEqual({ ...m, hint: undefined }, { type: 'text', i: 0, ask: m.ask, text: 'Xin chào', path: 'heading', of: 1, card: false, y: 0, hint: undefined, nonce: NONCE });
    assert.equal(p.doc.documentElement.outerHTML.includes('\u2063'), false, 'the marks are out of the page');
    assert.equal(p.click(10, 130).text, 'Gọi ngay', 'the words only a screen reader hears are not part of a button’s');
    const two = p.click(210, 210);
    assert.deepEqual([two.text, two.path, two.of, two.card], ['Xem', '', 2, true]);
    assert.equal(p.click(10, 330).type, 'select', 'words around a mark are not one text');
    assert.equal(p.click(900, 390).type, 'select', 'a blank part');
    p.pick().dispatchEvent(new p.w.MouseEvent('click', { bubbles: true, detail: 0 }));
    assert.deepEqual([p.sent.at(-1).type, p.sent.at(-1).kb], ['select', true], 'the keyboard');
    assert.equal(p.doc.querySelector('[contenteditable]'), null, 'nothing opens before the editor says so');
});

const BUTTONS = `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400">
<a href="/xuong" data-r="0,0,300,50">Xem nhà xưởng${mark('cta_label')}<span aria-hidden="true" data-r="260,10,20,30">→</span></a>
<a href="#pb-nolink" data-r="0,100,300,50">Tải hồ sơ${mark('cta2_label')}</a>
<div class="sf-prose" data-r="0,150,300,40"><a href="/a" data-r="0,150,50,20">trong bài</a></div>
<ul data-r="0,200,900,100"><li data-r="0,200,100,80"><a href="/b" data-r="0,200,100,40"><img data-r="0,200,100,40" alt=""></a><a href="/b" data-r="0,240,100,40">Một</a></li></ul>
<a href="/an" data-r="0,0,0,0">Ẩn</a></section><section data-pb-i="1" data-r="0,400,1000,100">Khác</section></main>`;

test('a press on a button’s arrow is one on its words, and both are typed in', async (t) => {
    const p = await page(t, BUTTONS);
    p.tell({ type: 'select', i: 1 });
    assert.deepEqual(p.click(270, 20).hint, { text: 'Xem nhà xưởng', img: '' }, 'the block not chosen yet: the field of the words is meant');
    p.tell({ type: 'select', i: 0 });
    for (const x of [10, 270]) {
        const m = p.click(x, 20);
        assert.deepEqual([m.type, m.text, m.path, m.of], ['text', 'Xem nhà xưởng', 'cta_label', 1]);
    }
    const el = p.open(270, 20);
    assert.equal(el.textContent, 'Xem nhà xưởng', 'the arrow stays out of the text box');
    p.type(el, 'Xem xưởng');
    p.key(el, 'Enter');
    assert.equal(p.doc.querySelector('a[href="/xuong"]').textContent, 'Xem xưởng→');
});

test('each link has a chain on its block, a button with no link says so', async (t) => {
    const p = await page(t, BUTTONS);
    Object.defineProperty(p.doc.documentElement, 'clientWidth', { value: 1000 });
    p.tell({ type: 'init', names: ['Banner', 'Lưới'], say: { pick: 'Chọn :name', noLink: 'Chưa gắn liên kết' } });
    await wait(40);
    const marks = () => Array.from(p.pick().querySelectorAll('.pbx-link'), (m) => [m.textContent, m.classList.contains('pbx-link--none'), m.getAttribute('aria-hidden'), m.style.left, m.style.top]);
    const want = [['', false, 'true', '300px', '0px'], ['Chưa gắn liên kết', true, 'true', '300px', '100px'], ['', false, 'true', '100px', '200px']];
    assert.deepEqual(marks(), want, 'none for written text, for what is not shown, nor a second one for a card’s other link to the same place');
    assert.equal(p.pick(1).querySelector('.pbx-link'), null);
    p.doc.querySelector('a[href="#pb-nolink"]').setAttribute('href', '/ho-so');
    p.w.dispatchEvent(new p.w.Event('resize'));
    await wait(40);
    assert.deepEqual(marks()[1].slice(0, 2), ['', false], 'given a link: a chain as the others');
    assert.equal(marks().length, 3);
});

test('a link that does not open says that, and what a sideways row or the page’s edge hides has no mark', async (t) => {
    const p = await page(t, `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400"><a href="#pb-badlink" data-r="0,0,300,50">Xem trang</a>
<ul data-r="100,200,800,100" style="overflow-x: auto"><li data-r="100,200,300,80"><a href="/a" data-r="100,200,300,80">A</a></li><li data-r="700,200,300,80"><a href="/b" data-r="700,200,300,80">B</a></li>
<li data-r="1000,200,300,80"><a href="/c" data-r="1000,200,300,80">C</a></li><li data-r="1300,200,300,80"><a href="/d" data-r="1300,200,300,80">D</a></li></ul>
<a href="/e" data-r="1200,300,100,30">E</a></section></main>`);
    Object.defineProperty(p.doc.documentElement, 'clientWidth', { value: 1000 });
    p.tell({ type: 'init', names: ['Banner'], say: { pick: 'Chọn :name', noLink: 'Chưa gắn liên kết', badLink: 'Liên kết chưa mở được' } });
    await wait(40);
    assert.deepEqual(Array.from(p.pick().querySelectorAll('.pbx-link'), (m) => [m.textContent, m.classList.contains('pbx-link--none'), m.style.left]),
        [['Liên kết chưa mở được', true, '300px'], ['', false, '400px'], ['', false, '900px']]);
});

test('the words on a button with no link begin inside the page, however narrow the button is', async (t) => {
    const p = await page(t, `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400"><a href="#pb-nolink" data-r="20,0,80,50">Xem</a>
<a href="#pb-nolink" data-r="600,0,300,50">Xem trang</a></section></main>`);
    Object.defineProperty(p.doc.documentElement, 'clientWidth', { value: 1000 });
    Object.defineProperty(p.doc.defaultView.HTMLElement.prototype, 'offsetWidth', { configurable: true, get() { return this.classList.contains('pbx-link--none') ? 150 : 0; } });
    p.tell({ type: 'init', names: ['Banner'], say: { pick: 'Chọn :name', noLink: 'Chưa gắn liên kết', badLink: 'Liên kết chưa mở được' } });
    await wait(40);
    // 150px wide, its right end 8px past the mark's place: the first one begins 4px from the edge, the second is where it was
    assert.deepEqual(Array.from(p.pick().querySelectorAll('.pbx-link'), (m) => m.style.left), ['146px', '900px']);
});

test('a press beside the words of the chosen block lets it go, one on its words, a picture or a button keeps it', async (t) => {
    const p = await page(t, `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400"><div data-r="0,0,600,200"><p data-r="0,0,500,50">Xin <b data-r="40,0,40,50">chào</b></p></div>
<img src="/m/may.jpg" data-r="700,0,200,200"><a href="/x" data-r="0,250,200,50"><span data-r="20,260,100,30">Gọi ngay</span></a>
<input data-r="0,320,200,40"><select data-r="550,320,100,40"><option>Hà Nội</option></select><video controls data-r="300,320,200,60"></video></section></main>`);
    const win = {};
    const b = builder({ preview: '/p', say: {}, lib: {} });
    b.$wire = { $id: 'ed', locale: 'vi', title: 'Trang', blocks: [{ type: 'cta' }] };
    b.$nextTick = (f) => f();
    b.$refs = {};
    b.count = 1;
    b.shown = 'a';
    b.frames.a = { win, nonce: NONCE, rev: b.rev, print: b.printNow() };
    // what the page really says for a press there, heard by the editor with the block chosen
    const after = (x, y) => {
        b.sel = 0;
        const said = { ...p.click(x, y), type: 'select', kb: false };
        b.message({ origin: ORIGIN, source: win, data: said });

        return b.sel;
    };
    assert.deepEqual([[950, 380], [300, 150], [10, 10], [750, 100], [180, 290], [10, 330], [310, 330], [560, 330]].map(([x, y]) => after(x, y)), [null, null, 0, 0, 0, 0, 0, 0]);
});

test('a card with nothing but its title is typed in: of boxes of one size the inner one holds the words', async (t) => {
    const p = await page(t, `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400"><ul data-r="0,0,1000,90">
<li data-r="0,0,300,90"><div data-r="0,20,300,40"><h3 data-r="0,20,300,40">Một${mark('items.0.title')}</h3></div></li>
<li data-r="400,0,300,90"><h3 data-r="400,0,300,90">Hai${mark('items.1.title')}</h3></li></ul>
<div data-r="0,200,300,40"><p data-r="0,200,300,40">Trước</p><p data-r="0,200,300,40">Sau</p></div></section></main>`);
    const one = p.click(10, 30);
    assert.deepEqual([one.type, one.text, one.path], ['text', 'Một', 'items.0.title']);
    const two = p.click(410, 30);
    assert.deepEqual([two.type, two.text, two.path], ['text', 'Hai', 'items.1.title']);
    const edge = p.click(10, 80);
    assert.deepEqual([edge.type, edge.text, edge.card], ['text', '', true], 'the card beside its title is still the card');
    assert.equal(p.click(10, 210).text, 'Trước', 'of two that lie over each other, neither in the other, the first');
    assert.equal(p.open(10, 30).tagName, 'H3');
});

test('of the slides that lie over each other a press reaches the one shown', async (t) => {
    const slide = (n, on, w, img) => `<div class="sf-slide${on ? ' is-active' : ''}" data-pb-slide="${n}" data-r="0,0,1000,400">${img ? `<img src="/m/photo${n}.jpg" data-r="0,0,1000,400">` : ''}<h2 data-r="0,100,${w},50">Trang ${n}${mark(`slides.${n}.title`)}</h2></div>`;
    const p = await page(t, `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400">${slide(0, false, 200, true)}${slide(1, true, 300, true)}${slide(2, false, 100, false)}</section></main>`);
    const words = p.click(10, 110);
    assert.deepEqual([words.text, words.path], ['Trang 1', 'slides.1.title'], 'not the shorter words of a hidden slide');
    assert.equal(p.click(900, 390).hint.img, 'photo1.jpg');
});

test('typing says the whole text each time; Enter ends and the page is as it was, with the new words', async (t) => {
    const p = await page(t, HTML);
    const before = p.doc.querySelector('main').outerHTML;
    const el = p.open(10, 10);
    assert.equal(el.tagName, 'H1');
    assert.deepEqual([el.getAttribute('role'), el.getAttribute('aria-label'), el.getAttribute('aria-multiline')], ['textbox', 'Tiêu đề', 'false']);
    assert.equal(p.doc.activeElement, el);
    assert.equal(p.doc.querySelector('main').inert, false);
    assert.equal(p.doc.querySelector('a').inert, true, 'everything else stays out of reach');
    assert.equal(p.doc.querySelector('[data-pb-i="1"]').inert, true);
    assert.equal(p.pick().classList.contains('pbx-pass'), true);
    p.type(el, 'Xin chào <b>bạn</b>');
    assert.deepEqual([p.last('typed').text, p.last('typed').ask], ['Xin chào <b>bạn</b>', p.last('typed').ask]);
    const e = p.key(el, 'Enter');
    assert.equal(e.defaultPrevented, true);
    assert.deepEqual([p.last('done').text, p.last('done').back], ['Xin chào <b>bạn</b>', false]);
    assert.equal(p.doc.querySelectorAll('b').length, 1, 'markup typed is words, never markup');
    assert.equal(p.doc.querySelector('main').outerHTML, before.replace('Xin chào', 'Xin chào &lt;b&gt;bạn&lt;/b&gt;'));
    assert.equal(p.doc.querySelector('main').inert, true);
    assert.equal(p.doc.querySelector('a').inert, false);
    assert.equal(p.doc.activeElement, p.pick(), 'the focus goes to the block’s own button');
    assert.equal(p.pick().classList.contains('pbx-pass'), false);
});

test('Escape puts the old words back, and the builder does not hear it', async (t) => {
    const p = await page(t, HTML);
    const before = p.doc.querySelector('main').outerHTML;
    const el = p.open(10, 130);
    assert.equal(el.tagName, 'SPAN', 'words beside something else get a box of their own');
    p.type(el, 'Khác hẳn');
    p.key(el, 'Escape');
    assert.deepEqual([p.last('done').text, p.last('done').back], ['Gọi ngay', true]);
    assert.equal(p.doc.querySelector('main').outerHTML, before);
    assert.equal(p.last('key'), undefined);
});

test('letters an input method puts together: its keys end nothing, its text is said whole', async (t) => {
    const p = await page(t, HTML);
    const el = p.open(10, 10);
    el.dispatchEvent(new p.w.CompositionEvent('compositionstart', { bubbles: true }));
    for (const s of ['Vie', 'Viê', 'Việ', 'Việt']) {
        p.type(el, s);
    }
    p.key(el, 'Enter', { isComposing: true });
    p.key(el, 'Escape', { isComposing: true });
    p.key(el, 'Enter', { keyCode: 229 });
    assert.equal(p.last('done'), undefined, 'the word’s own Enter');
    el.dispatchEvent(new p.w.CompositionEvent('compositionend', { data: 'Việt', bubbles: true }));
    assert.deepEqual(p.sent.filter((m) => m.type === 'typed').map((m) => m.text), ['Vie', 'Viê', 'Việ', 'Việt']);
    el.blur();
    assert.equal(p.last('done').text, 'Việt');
    assert.equal(p.sent.filter((m) => m.type === 'done').length, 1);
});

test('a field of several lines takes Enter as a line; one of one line takes none, from a paste neither', async (t) => {
    const p = await page(t, HTML);
    let el = p.open(10, 70, { multi: true });
    assert.equal(p.key(el, 'Enter').defaultPrevented, true);
    p.doc.execCommand('insertText', false, 'Ba');
    assert.equal(p.last('typed').text, 'Dòng 1\nDòng 2\nBa');
    p.tell({ type: 'stop', ask: p.last('typed').ask });
    assert.equal(p.last('done').text, 'Dòng 1\nDòng 2\nBa');
    el = p.open(10, 10, { max: 14 });
    const paste = new p.w.Event('paste', { bubbles: true, cancelable: true });
    paste.clipboardData = { getData: (kind) => (kind === 'text/plain' ? ' a\r\nb <i>c</i>' : '<b>no</b>') };
    el.dispatchEvent(paste);
    assert.equal(paste.defaultPrevented, true);
    assert.equal(p.last('typed').text, 'Xin chào a b <', 'plain words on one line, up to the field’s length');
    assert.equal(el.children.length, 0);
    const bold = new p.w.InputEvent('beforeinput', { inputType: 'formatBold', bubbles: true, cancelable: true });
    el.dispatchEvent(bold);
    assert.equal(bold.defaultPrevented, true);
    const more = new p.w.InputEvent('beforeinput', { inputType: 'insertText', data: 'x', bubbles: true, cancelable: true });
    el.dispatchEvent(more);
    assert.equal(more.defaultPrevented, true, 'the field is full');
    el.dispatchEvent(new p.w.InputEvent('beforeinput', { inputType: 'insertParagraph', bubbles: true, cancelable: true }));
    assert.equal(p.last('done').back, false, 'the Enter of an on-screen keyboard');
});

test('an answer that does not fit the words asked about opens nothing, and says so', async (t) => {
    const p = await page(t, HTML);
    const good = { multi: false, max: null, name: '', ph: '' };
    for (const bad of [{ value: 'Khác' }, { value: null }, { multi: 'no' }, { max: 0 }, { name: 4 }, { ask: 999 }]) {
        const m = p.click(10, 10);
        p.tell({ type: 'edit', ask: m.ask, value: 'Xin chào', ...good, ...bad });
        assert.equal(p.doc.querySelector('.pbx-type'), null, JSON.stringify(bad));
        assert.equal(p.last('done').back, true);
    }
    const m = p.click(10, 10);
    p.tell({ type: 'edit', ask: m.ask, value: 'Xin chào', ...good }, { origin: 'https://evil.test' });
    p.tell({ type: 'edit', ask: m.ask, value: 'Xin chào', ...good }, { source: {} });
    p.tell({ type: 'edit', ask: m.ask, value: 'Xin chào', ...good }, { nonce: 'b'.repeat(32) });
    assert.equal(p.doc.querySelector('.pbx-type'), null, 'anyone but the editor');
});

test('a press outside ends the typing, and its click asks about what it landed on', async (t) => {
    const p = await page(t, HTML);
    const el = p.open(10, 10);
    p.type(el, 'Mới');
    const at = { bubbles: true, cancelable: true, detail: 1, clientX: 10, clientY: 70 };
    p.doc.body.dispatchEvent(new p.w.MouseEvent('pointerdown', at));
    assert.equal(p.last('done').text, 'Mới');
    p.doc.body.dispatchEvent(new p.w.MouseEvent('click', at));
    assert.equal(p.last('text').text, 'Dòng 1\nDòng 2');
    const link = p.open(10, 130);
    const click = new p.w.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    link.dispatchEvent(click);
    assert.equal(click.defaultPrevented, true, 'a link never opens');
});

const BTN = `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,100,400,300"><a href="/x" data-r="100,200,100,40">Gọi ngay${mark('cta_label')}</a></section></main>`;
const BAR = { name: 'Định dạng chữ', link: 'Liên kết tới…', icon: 'Biểu tượng', done: 'Xong', tip: 'Xong (Enter)', under: true };
const barOf = (p) => p.doc.querySelector('.pbx .pbx-bar');
const downOn = (p, el) => {
    const e = new p.w.MouseEvent('pointerdown', { bubbles: true, cancelable: true });
    el.dispatchEvent(e);

    return e;
};

test('a button’s words have the bar, other words none', async (t) => {
    const p = await page(t, BTN);
    p.open(150, 220);
    assert.equal(barOf(p), null, 'no words for it: no bar');
    p.key(p.doc.querySelector('.pbx-type'), 'Escape');
    const el = p.open(150, 220, { bar: BAR });
    const bar = barOf(p);
    assert.deepEqual([bar.getAttribute('role'), bar.getAttribute('aria-label')], ['toolbar', 'Định dạng chữ']);
    const [link, icon, done] = bar.querySelectorAll('button');
    assert.deepEqual([link.textContent, icon.textContent, done.textContent, done.title, done.getAttribute('aria-label')], ['Liên kết tới…', 'Biểu tượng', '', 'Xong (Enter)', 'Xong']);
    assert.equal(downOn(p, link).defaultPrevented, true, 'the focus stays in the box');
    assert.equal(el.isConnected && !!p.doc.querySelector('.pbx-type'), true, 'a press on the bar is not a press outside');
    p.key(el, 'Escape');
    assert.equal(barOf(p), null);
    assert.equal(p.last('done').back, true);
    p.open(150, 220, { bar: { ...BAR, link: 5 } });
    assert.equal(barOf(p), null, 'words of another shape');
});

test('«Xong» ends as Enter does; «Liên kết tới…» keeps the words and says so once', async (t) => {
    const p = await page(t, BTN);
    let el = p.open(150, 220, { bar: BAR });
    p.type(el, 'Gọi liền');
    barOf(p).querySelector('.pbx-bar__done').click();
    assert.deepEqual(p.last('done'), { type: 'done', ask: p.last('done').ask, text: 'Gọi liền', back: false, nonce: NONCE });
    assert.equal(p.doc.activeElement, p.pick(), 'the focus goes where Enter puts it');
    assert.equal(barOf(p), null);
    el = p.open(150, 220, { bar: BAR });
    p.type(el, 'Gọi nhé');
    const [link] = barOf(p).querySelectorAll('button');
    link.click();
    link.click();
    assert.equal(p.sent.filter((m) => m.type === 'done').length, 1);
    assert.deepEqual([p.last('done').text, p.last('done').link, p.last('done').back], ['Gọi nhé', true, false]);
    assert.equal(barOf(p), null);
    assert.notEqual(p.doc.activeElement, p.pick());
});

test('the bar goes with every way the typing ends, and stays through a page built again', async (t) => {
    const p = await page(t, BTN);
    let asked = 0;
    const said = (data) => {
        asked = data.ask;
    };
    for (const how of ['Enter', 'Tab', 'blur', 'outside', 'stop']) {
        said(p.click(150, 220));
        const el = p.open(150, 220, { bar: BAR });
        if (how === 'blur') {
            el.blur();
        } else if (how === 'outside') {
            downOn(p, p.doc.body);
        } else if (how === 'stop') {
            p.tell({ type: 'init', names: ['Banner', 'Lưới'], say: { pick: 'Chọn :name' } });
            assert.notEqual(barOf(p), null, 'the buttons built again keep it');
            p.tell({ type: 'stop', ask: asked + 1 });
        } else if (how === 'Tab') {
            for (let n = 0; n < 4; n++) {
                assert.notEqual(barOf(p), null, `Tab ${n}`);
                p.key(p.doc.activeElement, how);
            }
        } else {
            p.key(el, how);
        }
        assert.equal(barOf(p), null, how);
    }
});

test('Tab goes from the words to each button of the bar and back; past either end it ends the typing', async (t) => {
    const p = await page(t, BTN);
    let el = p.open(150, 220, { bar: BAR });
    const heard = [];
    p.w.addEventListener('keydown', (e) => heard.push(e.key));
    p.type(el, 'Gọi liền');
    const [link, icon, done] = barOf(p).querySelectorAll('button');
    assert.equal(p.key(el, 'Tab').defaultPrevented, true);
    assert.equal(p.doc.activeElement, link);
    p.key(link, 'Tab');
    assert.equal(p.doc.activeElement, icon);
    p.key(icon, 'Tab');
    assert.equal(p.doc.activeElement, done);
    p.key(done, 'Tab', { shiftKey: true });
    p.key(icon, 'Tab', { shiftKey: true });
    p.key(link, 'Tab', { shiftKey: true });
    assert.equal(p.doc.activeElement, el, 'back in the words');
    assert.equal(p.last('done'), undefined, 'none of it ended the typing');
    assert.equal(p.key(link, 'Enter').defaultPrevented, false, 'Enter presses the button as the browser does');
    p.key(el, 'Tab', { shiftKey: true });
    assert.deepEqual([p.last('done').text, p.last('done').back, barOf(p)], ['Gọi liền', false, null]);
    assert.equal(p.doc.activeElement, p.pick());
    el = p.open(150, 220, { bar: BAR });
    p.type(el, 'Bỏ');
    p.key(el, 'Tab');
    p.key(p.doc.activeElement, 'Escape');
    assert.deepEqual([p.last('done').back, barOf(p), p.doc.activeElement], [true, null, p.pick()], 'Escape on the bar puts the old words back');
    assert.deepEqual(heard, [], 'the builder hears none of these keys');
    el = p.open(150, 220);
    p.key(el, 'Tab');
    assert.notEqual(p.last('done'), undefined, 'no bar: Tab ends');
});

test('the focus put on a button of the bar keeps the typing and the button works; the focus leaving both ends it', async (t) => {
    const p = await page(t, BTN);
    let el = p.open(150, 220, { bar: BAR });
    p.type(el, 'Gọi liền');
    let [link] = barOf(p).querySelectorAll('button');
    link.focus();
    assert.equal(p.last('done'), undefined);
    p.tell({ type: 'init', names: ['Banner', 'Lưới'], say: { pick: 'Chọn :name' } });
    assert.equal(p.doc.activeElement, link, 'the buttons built again leave the focus on it');
    link.click();
    assert.deepEqual([p.last('done').text, p.last('done').link, p.last('done').x], ['Gọi liền', true, undefined]);
    el = p.open(150, 220, { bar: BAR });
    p.type(el, 'Gọi nhé');
    [link] = barOf(p).querySelectorAll('button');
    link.focus();
    link.blur();
    assert.deepEqual([p.last('done').text, p.last('done').link, barOf(p)], ['Gọi nhé', undefined, null]);
});

test('«Biểu tượng» keeps the words and says so once', async (t) => {
    const p = await page(t, BTN);
    const el = p.open(150, 220, { bar: BAR });
    p.type(el, 'Gọi nhé');
    const icon = barOf(p).querySelectorAll('button')[1];
    icon.click();
    icon.click();
    assert.equal(p.sent.filter((m) => m.type === 'done').length, 1);
    assert.deepEqual([p.last('done').text, p.last('done').icon, p.last('done').link, p.last('done').back, barOf(p)], ['Gọi nhé', true, undefined, false, null]);
});

// a press of a mouse or a finger: what of it was heard past the first listeners, `ms` after the one before
const presses = (w) => {
    let at = 1000;

    return (el, detail, ms, more = {}) => {
        at += ms;
        const heard = [];
        for (const kind of ['pointerdown', 'mousedown', 'click']) {
            const e = new w.MouseEvent(kind, { bubbles: true, cancelable: true, detail: kind === 'pointerdown' ? 0 : detail, clientX: 200, clientY: 300, ...more });
            Object.defineProperty(e, 'timeStamp', { value: at });
            const hear = (x) => heard.push(x.type);
            w.document.addEventListener(kind, hear, true);
            el.dispatchEvent(e);
            w.document.removeEventListener(kind, hear, true);
            if (heard.at(-1) !== kind) {
                assert.equal(e.defaultPrevented, true, `${kind}: nothing done, no focus taken`);
            }
        }

        return heard.join();
    };
};
const ALL = 'pointerdown,mousedown,click';

test('what goes on from a press on the bar does nothing on the page: the second, the third, by mouse or finger; a press of its own is heard', async (t) => {
    const p = await page(t, BTN);
    const press = presses(p.w);
    const onBar = () => {
        p.open(150, 220, { bar: BAR });
        const button = barOf(p).querySelector('.pbx-bar__done');
        press(button, 1, 5000);
        assert.deepEqual([p.last('done').x, p.last('done').y], [200, 300], 'the place is said');
    };
    onBar();
    assert.equal(press(p.pick(), 2, 200), '', 'the second');
    assert.equal(press(p.pick(), 3, 400), '', 'the third');
    assert.equal(press(p.pick(), 1, 400, { clientX: 210 }), '', 'a finger’s, which some browsers count as one each');
    assert.equal(press(p.pick(), 1, 600), ALL, 'one of its own, at the same place');
    assert.equal(press(p.pick(), 2, 100), ALL, 'and nothing is kept back after it');
    onBar();
    assert.equal(press(p.pick(), 1, 100, { clientX: 400 }), ALL, 'one elsewhere, however soon');
    onBar();
    assert.match(press(p.pick(), 0, 100), /click$/, 'one by a key or a screen reader');
    press(p.pick(), 1, 600);
    onBar();
    p.sent.length = 0;
    assert.equal(press(p.pick(), 2, 600), 'pointerdown', 'the browser counts it as the second, however late');
    onBar();
    p.sent.length = 0;
    press(p.pick(), 2, 200);
    assert.equal(p.sent.filter((m) => m.type === 'pressed').length, 1, 'the editor is told of a press stopped here');
    press(p.pick(), 1, 600);
});

const mouse = (w, el, kind, at) => {
    const e = new w.MouseEvent(kind, { bubbles: true, cancelable: true, detail: kind === 'pointerdown' ? 0 : 1, clientX: 200, clientY: 300 });
    Object.defineProperty(e, 'timeStamp', { value: at });
    el.dispatchEvent(e);

    return e.defaultPrevented;
};

test('a second press held long is stopped whole, and so is a click that comes with no pointer before it', async (t) => {
    const p = await page(t, BTN);
    const onBar = () => {
        p.open(150, 220, { bar: BAR });
        const e = new p.w.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1, clientX: 200, clientY: 300 });
        Object.defineProperty(e, 'timeStamp', { value: 1000 });
        barOf(p).querySelector('.pbx-bar__done').dispatchEvent(e);
    };
    // a press of its own, far later: ends the guard
    const own = () => ['pointerdown', 'click'].forEach((kind) => mouse(p.w, p.pick(), kind, 9000));
    onBar();
    assert.equal(mouse(p.w, p.pick(), 'pointerdown', 1100), true);
    assert.equal(mouse(p.w, p.pick(), 'mousedown', 1101), true);
    assert.equal(mouse(p.w, p.pick(), 'click', 1900), true, 'let go late');
    own();
    onBar();
    assert.equal(mouse(p.w, p.pick(), 'click', 1100), true);
});

test('the distance that is one place grows with the bar on a small page', async (t) => {
    const p = await page(t, BTN);
    p.open(150, 220, { bar: BAR });
    p.doc.querySelector('.pbx').style.setProperty('--pbx-i', '2');
    const press = presses(p.w);
    press(barOf(p).querySelector('.pbx-bar__done'), 1, 5000);
    assert.equal(press(p.pick(), 1, 100, { clientX: 245 }), '');
});

test('the bar follows its words when the buttons are built again', async (t) => {
    const p = await page(t, BTN);
    const el = p.open(150, 220, { bar: BAR });
    const before = barOf(p).style.top;
    el.dataset.r = '100,500,100,40';
    el.closest('a').dataset.r = '100,500,100,40';
    p.tell({ type: 'init', names: ['Banner', 'Lưới'], say: { pick: 'Chọn :name' } });
    assert.notEqual(barOf(p).style.top, before);
});

test('the bar stands under a block’s own button and over one of a list, on the other side where only that one has room', async (t) => {
    const p = await page(t, BTN);
    Object.defineProperty(p.doc.documentElement, 'clientWidth', { value: 1000 });
    const top = (under, at, more = {}) => {
        const a = p.doc.querySelector('main a');
        a.dataset.r = at;
        Object.assign(p.w, { innerHeight: 768, scrollY: 0, ...more });
        p.open(150, Number(at.split(',')[1]) + 10, { bar: { ...BAR, under } });
        const bar = barOf(p);
        bar.dataset.r = '0,0,120,50';
        p.type(a, 'Gọi');
        const y = bar.style.top;
        p.key(a, 'Escape');

        return y;
    };
    assert.equal(top(true, '100,200,100,40'), '246px');
    assert.equal(top(false, '100,200,100,40'), '144px');
    assert.equal(top(true, '100,700,100,40'), '644px', 'no room in view under it');
    assert.equal(top(false, '100,20,100,40'), '66px', 'the page starts there');
});

test('a press on the bar takes neither the focus nor the letters being put together', async (t) => {
    const p = await page(t, BTN);
    for (const which of ['.pbx-bar__done', 'button']) {
        const el = p.open(150, 220, { bar: BAR });
        el.dispatchEvent(new p.w.CompositionEvent('compositionstart', { bubbles: true }));
        el.textContent = 'Gọi ngà';
        el.dispatchEvent(new p.w.InputEvent('input', { bubbles: true, isComposing: true }));
        const button = barOf(p).querySelector(which);
        for (const kind of ['pointerdown', 'mousedown']) {
            const e = new p.w.MouseEvent(kind, { bubbles: true, cancelable: true, detail: 1 });
            button.dispatchEvent(e);
            assert.equal(e.defaultPrevented, true, kind);
        }
        assert.equal(p.doc.activeElement, el);
        button.click();
        assert.deepEqual(p.sent.filter((m) => m.type === 'done').map((m) => [m.text, m.back]), [['Gọi ngà', false]]);
        assert.equal(p.doc.querySelector('main a').textContent, 'Gọi ngà');
    }
});

test('the mouse rings only words the editor said can be typed in', async (t) => {
    const p = await page(t, HTML);
    const over = async (x, y) => {
        const e = new p.w.MouseEvent('pointermove', { bubbles: true, clientX: x, clientY: y });
        Object.defineProperty(e, 'pointerType', { value: 'mouse' });
        p.pick().dispatchEvent(e);
        await wait(40);

        return p.doc.querySelector('.pbx-ring:not([hidden])') !== null;
    };
    p.tell({ type: 'texts', i: 0, list: ['Xin chào', 'Gọi ngay', 'Xem'] });
    assert.equal(await over(10, 10), true);
    assert.equal(p.pick().classList.contains('pbx-text'), true);
    assert.equal(await over(10, 70), false);
    assert.equal(p.pick().classList.contains('pbx-text'), false);
    assert.equal(await over(10, 130), false, 'words of no field');
    assert.equal(await over(10, 210), false, 'words said twice');
});

const SLIDES = (third = `<a href="/c" data-r="0,200,100,40">Xem thêm${mark('slides.2.cta_label')}</a>`) => `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400">
<a href="/a" data-r="0,0,100,40">Xem thêm${mark('slides.0.cta_label')}</a><a href="/b" data-r="0,100,100,40">Xem thêm${mark('slides.1.cta_label')}<span class="sf-bicon">\u00a0<svg></svg></span></a>${third}</section></main>`;
const TWINS = [['Xem thêm', ['slides.0.cta_label', 'slides.1.cta_label', 'slides.2.cta_label']]];

test('equal words of three slides: the page names the field of each in its order, rings them and types in the one pressed', async (t) => {
    const p = await page(t, SLIDES());
    const ask = p.click(10, 110);
    assert.deepEqual([ask.text, ask.path, ask.of, ask.paths], ['Xem thêm', 'slides.1.cta_label', 3, TWINS[0][1]]);
    const el = p.open(10, 110, { bar: BAR });
    p.type(el, 'Đặt lịch');
    barOf(p).querySelectorAll('button')[1].click();
    assert.deepEqual([p.last('done').text, p.last('done').icon], ['Đặt lịch', true]);
    assert.deepEqual(Array.from(p.doc.querySelectorAll('a'), (a) => a.textContent.trim()), ['Xem thêm', 'Đặt lịch', 'Xem thêm']);
    const next = p.click(10, 210);
    assert.deepEqual([next.path, next.of, next.paths], ['slides.2.cta_label', 2, ['slides.0.cta_label', 'slides.2.cta_label']]);
});

test('the mouse rings equal words only when the page draws every field that holds them', async (t) => {
    for (const [html, rung] of [[SLIDES(), true], [SLIDES(''), false], [SLIDES('<a data-r="0,200,100,40">Xem thêm</a>'), false]]) {
        const p = await page(t, html);
        p.tell({ type: 'texts', i: 0, list: [], twins: TWINS });
        const e = new p.w.MouseEvent('pointermove', { bubbles: true, clientX: 10, clientY: 110 });
        Object.defineProperty(e, 'pointerType', { value: 'mouse' });
        p.pick().dispatchEvent(e);
        await wait(40);
        assert.equal(p.doc.querySelector('.pbx-ring:not([hidden])') !== null, rung);
    }
});

test('the marks are taken out of attributes and texts, and name nothing where two fields share one text', async (t) => {
    const p = await page(t, `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400" aria-label="Hai${mark('heading')}"><p data-r="0,0,100,40">Một${mark('a')} – hai${mark('b')}</p>
<p data-r="0,60,100,40">Ba${mark('items.12.title')}</p></section></main>`);
    assert.equal(p.doc.querySelector('section').getAttribute('aria-label'), 'Hai');
    assert.deepEqual([p.click(10, 10).text, p.click(10, 10).path], ['Một – hai', '']);
    assert.equal(p.click(10, 70).path, 'items.12.title');
});

test('a mark inside an address made from a field’s words is taken out, whatever else the address says stays', async (t) => {
    const link = (words, low = false) => {
        const s = encodeURIComponent(words);

        return `https://maps.test/?q=${low ? s.toLowerCase() : s}&z=%E2%81%A3`;
    };
    const p = await page(t, `<main data-r="0,0,1000,1000"><section data-pb-i="0" data-r="0,0,1000,400"><a href="${link('Số 1' + mark('address'))}">a</a><a href="${link('b' + mark('address'), true)}">b</a></section></main>`);
    assert.deepEqual(Array.from(p.doc.querySelectorAll('section a'), (a) => a.getAttribute('href')), [link('Số 1'), link('b')]);
});

test('the part that types cannot be loaded: the editor hears it once, a click still names what was under it and keeps the block chosen', async (t) => {
    lost = true;
    t.after(() => {
        lost = false;
    });
    const p = await page(t, HTML);
    assert.deepEqual(p.sent.filter((m) => m.type === 'notype'), [{ type: 'notype', nonce: NONCE }]);
    const m = p.click(10, 10);
    assert.equal(typeShape(m, 2), true);
    assert.deepEqual([m.type, m.i, m.text, m.path, m.hint], ['text', 0, '', '', { text: 'Xin chào', img: '' }]);
    assert.equal(p.click(900, 390).type, 'select', 'a blank part lets the block go, as before');
    const other = p.click(10, 410, 1);
    assert.deepEqual([other.type, other.i, other.kb, other.hint], ['select', 1, false, { text: 'Khác', img: '' }], 'another block is chosen');
    p.tell({ type: 'select', i: 1 });
    p.tell({ type: 'select', i: 0 });
    await wait(5);
    await wait(5);
    assert.equal(p.last('notype'), undefined, 'not again');
    assert.equal(p.click(10, 70).hint.text, 'Dòng 1 Dòng 2');
});

test('a click made while the part that types is still loading is answered once it is here, the last one', async (t) => {
    const p = await page(t, HTML);
    // a page of its own whose first choice and clicks come in one go
    p.doc.querySelectorAll('.pbx, [class^="pbx"]').forEach((el) => el.remove());
    await import(`../../resources/js/sf-builder-bridge.js?type=${++runs}`);
    p.tell({ type: 'init', names: ['Banner', 'Lưới'], say: { pick: 'Chọn :name' } });
    p.sent.length = 0;
    p.tell({ type: 'select', i: 0 });
    const at = (y) => ({ bubbles: true, cancelable: true, detail: 1, clientX: 10, clientY: y });
    p.sent.length = 0;
    p.pick().dispatchEvent(new p.w.MouseEvent('click', at(10)));
    p.pick().dispatchEvent(new p.w.MouseEvent('click', at(130)));
    assert.deepEqual(p.sent.filter((m) => m.type === 'text'), [], 'nothing is guessed meanwhile');
    await wait(10);
    assert.deepEqual(p.sent.filter((m) => m.type === 'text' || m.type === 'select').map((m) => m.text), ['Gọi ngay']);
});

test('a newer click keeps its own answer when the older one’s comes first', async (t) => {
    const p = await page(t, HTML);
    const one = p.click(10, 10);
    const two = p.click(10, 130);
    const good = { type: 'edit', multi: false, max: null, name: '', ph: '' };
    p.tell({ ...good, ask: one.ask, value: 'Xin chào' });
    assert.equal(p.doc.querySelector('.pbx-type'), null);
    assert.deepEqual([p.last('done').ask, p.last('done').back], [one.ask, true]);
    p.tell({ ...good, ask: two.ask, value: 'Gọi ngay' });
    assert.equal(p.doc.querySelector('.pbx-type').textContent, 'Gọi ngay');
});

test('letters put together past the field’s length go from where they were typed, never from the end', async (t) => {
    const p = await page(t, HTML);
    const el = p.open(10, 10, { max: 10 });
    const compose = (text, caret) => {
        el.dispatchEvent(new p.w.CompositionEvent('compositionstart', { bubbles: true }));
        el.textContent = text;
        p.doc.getSelection().collapse(el.firstChild, caret);
        el.dispatchEvent(new p.w.InputEvent('input', { bubbles: true, isComposing: true }));
        const said = p.last('typed')?.text;
        el.dispatchEvent(new p.w.CompositionEvent('compositionend', { bubbles: true }));

        return said;
    };
    assert.equal(compose('Xin người chào', 9), undefined, 'nothing cut is said while the word is unfinished');
    assert.equal(p.last('typed').text, 'Xin n chào');
    assert.equal(el.textContent, 'Xin n chào');
    compose('Xin n\u{1f600} chào', 7);
    assert.equal(el.textContent.length <= 10 && !/[\ud800-\udfff]/.test(el.textContent), true, 'never half a letter');
    p.key(el, 'Enter');
    assert.equal(p.last('done').text, 'Xin n chào');
});

// The editor: a right panel as the form draws it, and the frame's answers given by hand
function editor(t, { bound = {} } = {}) {
    const dom = new JSDOM(`<div id="ov"><div id="pb-right">
        <label>Tiêu đề<input type="text" wire:model="blocks.0.props.heading" maxlength="120"></label>
        <label>Mô tả<textarea wire:model="blocks.0.props.text"></textarea></label>
        <label>Liên kết<input type="url" wire:model="blocks.0.props.cta_url"></label>
        <label>Tiêu đề<input type="text" wire:model="blocks.0.props.items.0.title"></label><label>Tiêu đề<input type="text" wire:model="blocks.0.props.items.1.title"></label>
        <label>Khóa<input type="text" wire:model="blocks.0.props.locked" disabled></label></div></div>`, { url: `${ORIGIN}/admin`, pretendToBeVisual: true });
    const w = dom.window;
    w.matchMedia = () => ({ matches: false });
    const names = ['window', 'document', 'Element', 'Node', 'Event', 'CustomEvent', 'requestAnimationFrame'];
    const kept = Object.fromEntries(names.map((n) => [n, globalThis[n]]));
    names.forEach((n) => {
        globalThis[n] = n === 'window' ? w : n === 'document' ? w.document : w[n];
    });
    t.after(() => {
        names.forEach((n) => {
            globalThis[n] = kept[n];
        });
        w.close();
    });
    const marked = [];
    const told = [];
    const win = { postMessage: (m) => told.push(m) };
    const b = builder({ preview: '/p', say: { ie_kept: 'KEPT', ie_lost: 'LOST', ie_off: 'OFF' }, lib: {}, texts: { cta: ['heading', 'text', 'items.*.title', 'locked'] }, figures: { cta: { 'items.*.value': 'num', phone: 'phone', email: 'email', price: 'price' } } });
    const field = (path) => w.document.querySelector(`[wire\\:model="blocks.0.props.${path}"]`);
    const props = { heading: 'Cũ', text: 'Một\nHai', cta_url: '/a', items: [{ title: 'Xem' }, { title: 'Xem' }], locked: 'Khoá' };
    const server = { v: 0 };
    b.$wire = {
        $id: 'ed', locale: 'vi', title: 'T', prose: false, layoutVersion: 0, layoutEpoch: 1, blocks: [{ type: 'cta', props }, { type: 'cta', props: {} }],
        $set_: [],
        set: (path, value, live) => {
            assert.equal(live, false);
            b.$wire.$set_.push([path, value]);
            const keys = path.replace('blocks.0.props.', '').split('.');
            const last = keys.pop();
            keys.reduce((o, k) => o[k], props)[last] = value;
        },
        // the panel's inputs hold the values until they are sent, as Livewire keeps them
        $commit: async () => {
            const cb = {};
            b.committing({ component: { id: 'ed' }, succeed: (f) => (cb.s = f), respond: (f) => (cb.r = f) });
            await wait(1);
            const now = JSON.stringify(props);
            if (now !== server.last) {
                server.last = now;
                b.$wire.layoutVersion = ++server.v;
            }
            cb.s();
            cb.r();
        },
    };
    server.last = JSON.stringify(props);
    for (const path of ['heading', 'text', 'cta_url', 'locked', 'items.0.title', 'items.1.title']) {
        const el = field(path);
        const keys = path.split('.');
        const last = keys.pop();
        const at = keys.reduce((o, k) => o[k], props);
        el.value = at[last];
        el.addEventListener('input', () => {
            at[last] = el.value;
        });
    }
    w.document.getElementById('ov').addEventListener('input', (e) => b.typed(e));
    w.document.getElementById('ov').addEventListener('change', () => b.flush());
    b.$refs = { live: { dataset: { pbBound: JSON.stringify(bound) } }, frame_a: w.document.createElement('iframe') };
    b.$nextTick = (f) => f();
    b.liveCount = () => 2;
    b.readNames = () => {};
    b.names = ['Kêu gọi', 'Kêu gọi'];
    b.ids = ['aaaaaa', 'bbbbbb'];
    b.count = 2;
    b.open = true;
    b.view = 'frame';
    b.shown = 'a';
    b.sel = 0;
    b.forms = { redrawn() {} };
    b.frames.a = { win, nonce: NONCE, rev: 0, print: null };
    const drawn = [];
    b.pace = { ask: () => drawn.push(b.typing !== null), stop() {} };
    b.track();
    let ask = 0;
    const from = (data) => b.message({ origin: ORIGIN, source: win, data: { ...data, nonce: NONCE } });
    const click = async (text, more = {}) => {
        from({ ...ASK, i: 0, ask: ++ask, text, path: { 'Một\nHai': 'text', Xem: 'items.0.title', Khoá: 'locked', '/a': 'cta_url' }[text] ?? 'heading', ...more });
        await wait(5);

        return told.filter((m) => m.type === 'edit' && m.ask === ask).at(-1) ?? null;
    };

    return { b, w, told, from, click, field, props, drawn, marked, ask: () => ask };
}

test('what is typed on the page goes into the field’s own input, one step when it ends', async (t) => {
    const e = editor(t);
    const edit = await e.click('Cũ');
    assert.deepEqual([edit.value, edit.multi, edit.max, edit.name], ['Cũ', false, 120, 'Tiêu đề']);
    assert.equal(e.b.barShown(), false, 'the block’s toolbar is out of the way');
    e.from({ type: 'typed', ask: edit.ask, text: 'M' });
    e.from({ type: 'typed', ask: edit.ask, text: 'Mới' });
    assert.equal(e.field('heading').value, 'Mới');
    assert.equal(e.props.heading, 'Mới');
    assert.equal(e.b.dirty, true);
    await e.b.$wire.$commit();
    await wait(30);
    assert.equal(e.b.hist.past.length, 0, 'an update landing meanwhile records nothing yet');
    e.from({ type: 'done', ask: edit.ask, text: 'Mới nhất ', back: false });
    await wait(40);
    assert.equal(e.props.heading, 'Mới nhất');
    assert.equal(e.b.hist.past.length, 1, 'one step for the whole of it');
    assert.equal(JSON.parse(e.b.hist.past[0].json)[0].props.heading, 'Cũ');
    assert.equal(e.b.typing, null);
    assert.deepEqual([e.props.text, e.props.items[0].title], ['Một\nHai', 'Xem']);
});

test('nothing typed, or Escape: the field keeps its exact value and there is no step', async (t) => {
    const e = editor(t);
    e.field('heading').value = ' Cũ ';
    e.props.heading = ' Cũ ';
    let edit = await e.click('Cũ');
    e.from({ type: 'done', ask: edit.ask, text: 'Cũ', back: false });
    await wait(5);
    assert.equal(e.props.heading, ' Cũ ');
    edit = await e.click('Cũ');
    e.from({ type: 'typed', ask: edit.ask, text: 'Bỏ' });
    e.from({ type: 'done', ask: edit.ask, text: 'Cũ', back: true });
    await wait(40);
    assert.equal(e.props.heading, ' Cũ ');
    assert.equal(e.b.hist.past.length, 0);
    assert.equal(e.b.dirty, false);
});

test('a heading is not left empty; another text may be', async (t) => {
    const e = editor(t);
    let edit = await e.click('Cũ');
    e.from({ type: 'typed', ask: edit.ask, text: '' });
    e.from({ type: 'done', ask: edit.ask, text: '', back: false });
    await wait(5);
    assert.equal(e.props.heading, 'Cũ');
    assert.equal(e.b.toast.text, 'KEPT');
    edit = await e.click('Một\nHai');
    assert.equal(edit.multi, true);
    e.from({ type: 'done', ask: edit.ask, text: ' ', back: false });
    await wait(30);
    assert.equal(e.props.text, '');
});

test('the same words twice in a list, words of no field, a locked field, a link, words of another block: none', async (t) => {
    const e = editor(t);
    assert.equal(await e.click('Xem', { of: 2 }), null);
    assert.equal(await e.click('Xem'), null);
    assert.equal(await e.click('Cũ', { path: '' }), null);
    assert.equal(await e.click('Khoá'), null);
    assert.equal(await e.click('/a'), null);
    assert.equal(await e.click('Cũ', { i: 1 }), null, 'only the chosen block');
    assert.equal(e.b.typing, null);
    e.from({ type: 'typed', ask: 1, text: 'muộn' });
    e.from({ type: 'done', ask: 99, text: 'muộn', back: false });
    assert.equal(JSON.stringify(e.props).includes('muộn'), false, 'a late or unknown answer writes nowhere');
});

test('while it is typed the page is not drawn again; the next page waits for the end', async (t) => {
    const e = editor(t);
    const edit = await e.click('Cũ');
    e.b.lastPrint = null;
    e.b.post();
    assert.equal(e.b.typing.late, true);
    assert.equal(e.b.loading, null, 'nothing loads');
    const win = { postMessage() {} };
    e.b.loading = 'b';
    e.b.frames.b = { win, nonce: 'b'.repeat(32), rev: 0, print: null };
    e.b.$refs.frame_b = e.w.document.createElement('iframe');
    e.b.hello = () => {};
    e.b.message({ origin: ORIGIN, source: win, data: { type: 'ready', nonce: 'b'.repeat(32), n: 2, height: 900 } });
    assert.equal(e.b.shown, 'a');
    e.from({ type: 'done', ask: edit.ask, text: 'Cũ', back: false });
    assert.equal(e.b.shown, 'b', 'then it takes its place');
});

test('a button pressed meanwhile waits for the last letters; a page that does not answer loses none said', async (t) => {
    const e = editor(t);
    const edit = await e.click('Cũ');
    e.from({ type: 'typed', ask: edit.ask, text: 'Gần xong' });
    let over = false;
    const gone = e.b.flush().then(() => {
        over = true;
    });
    assert.equal(e.told.at(-1).type, 'stop');
    await wait(5);
    assert.equal(over, false);
    e.from({ type: 'done', ask: edit.ask, text: 'Gần xong rồi', back: false });
    await gone;
    assert.equal(e.props.heading, 'Gần xong rồi');
    assert.equal(e.b.hist.past.length, 1);
    await wait(40);
    const again = await e.click('Gần xong rồi');
    e.from({ type: 'typed', ask: again.ask, text: 'Không trả lời' });
    await e.b.flush();
    assert.equal(e.props.heading, 'Không trả lời');
    assert.equal(e.b.typing, null);
});

test('the block moved or its field changed meanwhile: what is typed is written nowhere else', async (t) => {
    const e = editor(t);
    let edit = await e.click('Cũ');
    e.b.ids = ['bbbbbb', 'aaaaaa'];
    e.from({ type: 'typed', ask: edit.ask, text: 'Nhầm chỗ' });
    e.from({ type: 'done', ask: edit.ask, text: 'Nhầm chỗ', back: false });
    assert.equal(e.props.heading, 'Cũ');
    assert.equal(e.b.toast.text, 'LOST', 'and the member is told');
    assert.equal(e.b.toast.tone, 'error', 'until they close it');
    e.b.toast = null;
    e.b.ids = ['aaaaaa', 'bbbbbb'];
    edit = await e.click('Cũ');
    e.field('heading').value = 'Từ nơi khác';
    e.from({ type: 'typed', ask: edit.ask, text: 'Đè lên' });
    assert.equal(e.field('heading').value, 'Từ nơi khác');
    e.from({ type: 'done', ask: edit.ask, text: 'Cũ', back: true });
    assert.equal(e.b.toast, null, 'Escape loses nothing');
    e.field('heading').value = 'Cũ';
    edit = await e.click('Cũ');
    e.field('heading').value = 'Từ nơi khác';
    e.from({ type: 'typed', ask: edit.ask, text: 'Đè lên' });
    e.b.typeEnd(null);
    assert.equal(e.b.toast.text, 'LOST', 'also when the page says nothing more');
    assert.equal(e.field('heading').value, 'Từ nơi khác');
});

test('a page that cannot be typed on is said once, and again only after one that could', async (t) => {
    const e = editor(t);
    const off = (more = {}) => {
        e.b.toast = null;
        e.b.message({ origin: ORIGIN, source: e.b.frames.a.win, data: { type: 'notype', nonce: NONCE }, ...more });

        return e.b.toast?.text ?? null;
    };
    assert.equal(off({ origin: 'https://evil.test' }), null);
    assert.equal(off({ source: {} }), null);
    assert.equal(off({ data: { type: 'notype', nonce: 'b'.repeat(32) } }), null);
    e.b.toast = { text: 'REMOVED', undo: true, seq: 1 };
    e.from({ type: 'notype' });
    assert.equal(e.b.toast.text, 'REMOVED', '«Hoàn tác» is not taken away');
    e.b.toast = { text: 'FAILED', tone: 'error', seq: 2 };
    e.from({ type: 'notype' });
    assert.equal(e.b.toast.text, 'FAILED', 'nor is what failed');
    assert.equal(off(), 'OFF');
    assert.equal(e.b.toast.sticky, true, 'until they close it');
    assert.equal(off(), null, 'the next drawing says nothing new');
    // a click on words there keeps the block chosen, and their field is marked in the panel
    e.w.Element.prototype.getClientRects = () => [{}];
    e.w.Element.prototype.scrollIntoView = () => {};
    assert.equal(await e.click('', { path: '', of: 0, hint: { text: 'Cũ', img: '' } }), null);
    await wait(60);
    assert.equal(e.b.sel, 0);
    assert.equal(e.w.document.querySelector('#pb-right .pb-hit')?.contains(e.field('heading')), true);
    assert.equal(off(), null);
    assert.notEqual(await e.click('Cũ'), null);
    e.from({ type: 'done', ask: e.ask(), text: 'Cũ', back: true });
    assert.equal(off(), 'OFF');
});

test('a click made while the words before it are being sent is the one answered', async (t) => {
    const e = editor(t);
    e.field('text').value = 'Một\nBa';
    e.props.text = 'Một\nBa';
    e.b.dirty = true;
    const first = e.click('Cũ');
    const second = e.click('Một\nBa', { path: 'text' });
    await first;
    const edit = await second;
    await wait(20);
    assert.deepEqual(e.told.filter((m) => m.type === 'edit').map((m) => m.value), ['Một\nBa'], 'the double click’s last');
    assert.equal(edit.multi, true);
    assert.equal(e.b.typing.path, 'text');
    assert.equal(e.b.asking, false);
});

test('a click made as the one before it was being answered opens once the page has refused that answer', async (t) => {
    const e = editor(t);
    const one = await e.click('Cũ');
    assert.equal(await e.click('Một\nHai'), null);
    assert.equal(e.b.typing.path, 'heading');
    e.from({ type: 'done', ask: one.ask, text: '', back: true });
    await wait(20);
    assert.equal(e.b.typing.path, 'text');
    assert.equal(e.props.heading, 'Cũ');
    assert.equal(e.told.filter((m) => m.type === 'edit').at(-1).ask, e.ask());
});

test('words typed, saved by themselves, then taken back: no empty step', async (t) => {
    const e = editor(t);
    const edit = await e.click('Cũ');
    e.from({ type: 'typed', ask: edit.ask, text: 'Bỏ' });
    await e.b.$wire.$commit();
    await wait(30);
    e.from({ type: 'done', ask: edit.ask, text: 'Cũ', back: true });
    await wait(40);
    assert.equal(e.props.heading, 'Cũ');
    assert.equal(e.b.hist.past.length, 0);
    e.b.frames.a.rev = e.b.rev; // the page drawn again meanwhile
    const again = await e.click('Cũ');
    e.from({ type: 'done', ask: again.ask, text: 'Mới', back: false });
    await wait(40);
    assert.equal(e.b.hist.past.length, 1, 'the next change is a step, and goes back to the words before');
    assert.equal(JSON.parse(e.b.hist.past[0].json)[0].props.heading, 'Cũ');
});

test('«Đổi nguồn lấy bài» goes to the field the block’s source is set in', async (t) => {
    const e = editor(t, { bound: { 0: { src: 'S', edit: 'E', note: 'N', url: null, field: 'source' } } });
    const pick = e.w.document.createElement('select');
    pick.setAttribute('wire:model.live', 'blocks.0.props.source');
    e.w.document.getElementById('pb-right').append(pick);
    e.w.HTMLElement.prototype.scrollIntoView = () => {};
    await e.click('Cũ', { card: true });
    assert.equal(e.b.pop.field, 'source');
    e.b.popSource();
    await wait(40);
    assert.equal(e.w.document.activeElement, pick);
});

test('right after typing the page still takes clicks; after any other update it waits for the next drawing', async (t) => {
    const e = editor(t);
    let edit = await e.click('Cũ');
    e.from({ type: 'done', ask: edit.ask, text: 'Mới', back: false });
    edit = await e.click('Một\nHai');
    await wait(30);
    edit ??= e.told.filter((m) => m.type === 'edit').at(-1);
    assert.equal(edit.value, 'Một\nHai');
    assert.equal(e.b.hist.past.length, 1, 'the first text is a step before the second is typed');
    e.from({ type: 'done', ask: edit.ask, text: 'Ba', back: false });
    await wait(30);
    assert.equal(e.b.hist.past.length, 2);
    await e.b.$wire.$commit();
    assert.equal(await e.click('Mới'), null);
});

test('a press made while the draft is being saved is acted on once it is saved', async (t) => {
    const e = editor(t);
    e.b.frames.a.print = e.b.printNow(); // the page shows the blocks as they are
    const edits = () => e.told.filter((m) => m.type === 'edit').map((m) => m.value);
    let saving = e.b.$wire.$commit();
    e.click('Cũ');
    assert.deepEqual(edits(), [], 'not while the save is on its way');
    await saving;
    await wait(40);
    assert.deepEqual(edits(), ['Cũ']);
    e.from({ type: 'done', ask: e.told.at(-1).ask, text: 'Cũ', back: true });

    // Escape, or another part of the editor used meanwhile: the press is given up
    for (const elsewhere of [() => e.from({ type: 'key', key: 'Escape' }), () => e.w.document.querySelector('textarea').focus()]) {
        e.b.sel = 0;
        saving = e.b.$wire.$commit();
        e.click('Cũ');
        elsewhere();
        await saving;
        await wait(40);
        assert.deepEqual(edits(), ['Cũ']);
        e.w.document.activeElement.blur();
    }
});

test('words pressed on a page that waits for its next version are pressed again on that one, once, while the block stays chosen', async (t) => {
    for (const [meanwhile, again] of [
        [() => {}, [{ i: 0, path: 'heading', text: 'Cũ' }]],
        [(e) => e.w.document.querySelector('textarea').focus(), []],
        [(e) => e.from({ type: 'key', key: 'Tab' }), []],
        [(e) => (e.b.sel = 1), []],
    ]) {
        const e = editor(t);
        const id = (k) => 'abcdef'.replace('f', k);
        e.b.$wire.blocks.forEach((b, k) => (b.id = id(k)));
        e.b.$refs.frame_a.dataset.old = '1';
        e.w.document.body.append(e.b.$refs.frame_a);
        e.b.$refs.frame_a.focus();
        Object.assign(e.b.frames.a, { rev: -1, print: null, ids: [id(0), id(1)] });
        assert.equal(await e.click('Cũ'), null, 'the page shows the blocks as they were: nothing opens on it');
        meanwhile(e);
        const told = nextPage(e);
        assert.deepEqual(told.filter((m) => m.type === 'again').map(({ i, path, text }) => ({ i, path, text })), again);
        assert.equal(e.b.later, null);
    }
});

test('words of another block than the one chosen, pressed on a page that waits, choose their block', async (t) => {
    const e = editor(t);
    e.b.$wire.blocks.forEach((b, k) => (b.id = 'block-' + k));
    Object.assign(e.b.frames.a, { rev: -1, print: null, ids: ['block-1', 'block-0'] });
    await e.click('Cũ');
    assert.deepEqual([e.b.sel, e.b.later], [1, null], 'the page shows it first, it is the second one now');
});

test('the page makes a press again on the words of the field it was made on, or on the same words where no field is known', async (t) => {
    const p = await page(t, HTML);
    const again = async (m) => {
        p.sent.length = 0;
        p.tell({ type: 'again', i: 0, ...m });
        await wait(5);

        return p.last('text');
    };
    assert.deepEqual([(await again({ path: 'heading', text: 'Chữ cũ' }))?.text, p.last('text').path], ['Xin chào', 'heading'], 'by its field, whatever it says by now');
    assert.equal((await again({ path: '', text: 'Gọi ngay' }))?.text, 'Gọi ngay');
    assert.equal(await again({ path: '', text: 'Không có' }), undefined);
    assert.equal(await again({ i: 1, path: '', text: 'Khác' }), undefined, 'only in the chosen block');
    p.sent.length = 0;
    p.tell({ type: 'again', i: 0, path: 'heading', text: 'Xin chào' });
    p.w.dispatchEvent(new p.w.Event('pointerdown'));
    await wait(5);
    assert.equal(p.last('text'), undefined, 'nor once the member has pressed something else on this page');
    assert.equal(await again({ path: 5, text: 'Gọi ngay' }), undefined);
});

test('words pressed by the pointer just after the page changed open nothing; the ones pressed on the page before do', async (t) => {
    const p = await page(t, HTML.replace('>Khác<', '><p class="about__text" data-r="0,410,500,50">Lời</p><').replace('data-pb-i="1"', 'data-pb-i="1" class="about"'));
    let soon = true;
    p.w.parent.pbJustShown = () => soon;
    const press = (x, y, i) => {
        p.w.dispatchEvent(new p.w.Event('pointerdown'));

        return p.click(x, y, i);
    };
    assert.equal(press(10, 10), undefined, 'words of the chosen block');
    // the press carried over is made by the page itself, after one of the pointer that did nothing
    p.tell({ type: 'again', i: 0, path: 'heading', text: 'Xin chào' });
    await wait(5);
    assert.equal(p.last('text')?.text, 'Xin chào');
    const other = press(10, 420, 1);
    assert.deepEqual([other.type, other.i, other.area], ['select', 1, undefined], 'its block is chosen, its text not opened for writing');
    soon = false;
    assert.equal(press(10, 420, 1).area, true);
    assert.equal(press(10, 10).text, 'Xin chào');
});

test('a press held back just after the page changed does not take the place of the one carried over, and is soon forgotten', async (t) => {
    const p = await page(t, HTML);
    p.w.parent.pbJustShown = () => true;
    p.tell({ type: 'again', i: 0, path: 'heading', text: 'Xin chào' });
    p.w.dispatchEvent(new p.w.Event('pointerdown'));
    p.click(10, 10);
    await wait(5);
    assert.equal(p.last('text')?.text, 'Xin chào');
    // a click some browser sends with no press before it
    await wait(1010);
    assert.equal(p.click(10, 10)?.text, 'Xin chào');
});

test('words a failed send left behind are no longer held as unsent once another send took them', async (t) => {
    const e = editor(t);
    const commit = e.b.$wire.$commit;
    e.b.$wire.$commit = async () => {
        throw new Error('offline');
    };
    e.b.dirty = true;
    await e.b.flush();
    assert.ok(e.b.unsentFor, 'lost on its way');
    e.b.$wire.$commit = commit;
    await e.b.$wire.$commit(); // the draft saves itself, not through flush()
    assert.equal(e.b.unsentFor, null);
});

test('a card the website fills says where it comes from; the block’s own heading is still typed in', async (t) => {
    const from = { src: 'SRC', edit: 'EDIT', note: 'NOTE', url: '/admin/content?section=posts' };
    const e = editor(t, { bound: { 0: from } });
    assert.equal(await e.click('Cũ', { card: true }), null);
    assert.deepEqual([e.b.pop.src, e.b.pop.url, e.b.typing], ['SRC', from.url, null]);
    e.b.escape();
    assert.equal(e.b.pop, null);
    assert.equal(e.b.sel, 0, 'Escape closes it and keeps the block chosen');
    assert.notEqual(await e.click('Cũ'), null);
});

test('the box a press on a card opens takes the focus from the page’s frame', async (t) => {
    const e = editor(t, { bound: { 0: { src: 'S', edit: 'E', note: 'N', url: null } } });
    const taken = [];
    // the first call is lost
    Object.defineProperty(e.w.document, 'activeElement', { value: { contentDocument: { hasFocus: () => taken.length !== 1 } }, configurable: true });
    e.w.document.hasFocus = () => true;
    e.b.$refs.pop = e.w.document.createElement('div');
    e.b.$refs.pop.innerHTML = '<button data-pb-pop-x></button>';
    e.b.$refs.pop.firstChild.focus = (options) => taken.push(options);
    await e.click('Cũ', { card: true });
    assert.deepEqual(taken, [{ preventScroll: true }, { preventScroll: true }]);
});

test('only an input the member may type in counts as the field', () => {
    const doc = new JSDOM('<div><input type="text" wire:model="blocks.1.props.a" readonly><input type="text" wire:model="blocks.11.props.b"><textarea wire:model.blur="blocks.1.props.c"></textarea></div>').window.document;
    assert.equal(inputOf(doc, 1, 'a'), null);
    assert.equal(inputOf(doc, 1, 'b'), null);
    assert.equal(inputOf(doc, 1, 'c').tagName, 'TEXTAREA');
    assert.equal(inputOf(null, 1, 'c'), null);
});

// a slider's second slide and a second button, their link controls as the right panel draws them
function buttons(t) {
    const e = editor(t);
    const doc = e.w.document;
    e.w.Element.prototype.scrollIntoView = () => {};
    e.w.Element.prototype.getClientRects = function () {
        return this.closest('[hidden]') ? [] : [1];
    };
    const panel = doc.getElementById('pb-right');
    const paths = ['slides.1.cta_label', 'cta2_label'];
    e.props.slides = [{}, { cta_label: 'Xem máy' }];
    e.props.cta2_label = 'Dịch vụ';
    const add = (path, value, at) => {
        panel.insertAdjacentHTML('beforeend', `<label>Chữ<input type="text" wire:model="blocks.0.props.${path}"></label>
            <div data-pb-btn="0.props.${path.replace(/_label$/, '_url')}"><button type="button" class="btn-act__cur">Trang</button></div>`);
        const el = e.field(path);
        el.value = value;
        el.addEventListener('input', () => at(el.value));
    };
    add(paths[0], 'Xem máy', (v) => (e.props.slides[1].cta_label = v));
    add(paths[1], 'Dịch vụ', (v) => (e.props.cta2_label = v));
    e.b.typeCfg.cta.push('slides.*.cta_label', 'cta2_label');
    e.b.track();
    const shown = [];
    e.b.openDrawer = (side) => shown.push(side);
    // «Liên kết tới…» pressed on the second button's words, `ms` for them to be sent
    const go = async (ms, { text = 'Dịch vụ', narrow = false, ...more } = {}) => {
        const edit = await e.click('Dịch vụ', { path: 'cta2_label' });
        e.w.matchMedia = () => ({ matches: narrow });
        const commit = e.b.$wire.$commit;
        e.b.$wire.$commit = async () => {
            await wait(ms);
            await commit();
        };
        e.from({ type: 'done', ask: edit.ask, text, back: false, link: true, ...more });
    };
    const current = (path) => doc.querySelector(`[data-pb-btn="0.props.${path}"] button`);

    return { ...e, current, shown, go };
}

test('only a button’s words are sent the bar’s words: over one of a list, under the block’s own', async (t) => {
    const e = buttons(t);
    assert.equal((await e.click('Cũ')).bar, undefined, 'a heading');
    e.from({ type: 'done', ask: e.ask(), text: 'Cũ', back: false });
    const slide = await e.click('Xem máy', { path: 'slides.1.cta_label' });
    assert.deepEqual([slide.bar.link, slide.bar.done, slide.bar.under], ['', '', false], 'the words are the editor’s own');
    e.from({ type: 'done', ask: slide.ask, text: 'Xem máy', back: false });
    const second = await e.click('Dịch vụ', { path: 'cta2_label' });
    assert.equal(second.bar.under, true);
});

test('«Liên kết tới…»: what was typed is sent first, one step, then the focus on that button’s control', async (t) => {
    const e = buttons(t);
    const edit = await e.click('Xem máy', { path: 'slides.1.cta_label' });
    e.from({ type: 'typed', ask: edit.ask, text: 'Xem xưởng' });
    e.from({ type: 'done', ask: edit.ask, text: 'Xem xưởng', back: false, link: true });
    await wait(60);
    assert.equal(e.props.slides[1].cta_label, 'Xem xưởng');
    assert.equal(e.b.hist.past.length, 1);
    assert.equal(e.w.document.activeElement, e.current('slides.1.cta_url'));
    assert.deepEqual(e.shown, [], 'a wide screen has no drawer to open');
    e.w.document.activeElement.blur(); // typing on the page takes the focus out of the panel
    const other = await e.click('Dịch vụ', { path: 'cta2_label' });
    e.w.matchMedia = () => ({ matches: true });
    e.from({ type: 'done', ask: other.ask, text: 'Dịch vụ', back: false, link: true });
    await wait(60);
    assert.equal(e.w.document.activeElement, e.current('cta2_url'));
    assert.deepEqual(e.shown, ['right']);
    assert.equal(e.b.hist.past.length, 1, 'nothing changed: no step');
});

test('«Liên kết tới…» on a button with no link yet offers at once what it can do; on one that has a link it changes nothing', async (t) => {
    for (const unset of [true, false]) {
        const e = buttons(t);
        const control = e.current('cta2_url');
        control.className = 'btn-act__go';
        control.toggleAttribute('data-pb-unset', unset);
        let asked = 0;
        control.addEventListener('click', () => asked++);
        await e.go(0);
        await wait(60);
        assert.equal(e.w.document.activeElement, control);
        assert.equal(asked, unset ? 1 : 0);
    }
});

test('«Liên kết tới…» goes nowhere for another block, words that are no button’s, or a request of another shape', async (t) => {
    const e = buttons(t);
    let edit = await e.click('Cũ');
    e.from({ type: 'done', ask: edit.ask, text: 'Cũ', back: false, link: true });
    await wait(60);
    assert.equal(e.w.document.activeElement, e.w.document.body);
    edit = await e.click('Dịch vụ', { path: 'cta2_label' });
    e.b.sel = 1;
    e.from({ type: 'done', ask: edit.ask, text: 'Dịch vụ', back: false, link: true });
    await wait(60);
    assert.equal(e.w.document.activeElement, e.w.document.body);
    assert.equal(typeShape({ type: 'done', ask: 1, text: '', back: false, link: 'x' }, 2), false);
    assert.equal(typeShape({ type: 'done', ask: 1, text: '', back: false, link: true }, 2), true);
    assert.equal(typeShape({ type: 'done', ask: 1, text: '', back: false, x: 4, y: -2 }, 2), true, 'where the bar was pressed');
    assert.equal(typeShape({ type: 'done', ask: 1, text: '', back: false, x: 4 }, 2), false);
    assert.equal(typeShape({ type: 'done', ask: 1, text: '', back: false, x: 4, y: '2' }, 2), false);
});

test('«Liên kết tới…» gives way to what the member went to while the words were sent', async (t) => {
    for (const [what, act, narrow] of [
        ['a field', (e) => e.field('heading').focus(), false],
        ['a field, on a phone', (e) => e.field('heading').focus(), true],
        ['the builder closed', (e) => (e.b.open = false), true],
        ['another drawer', (e) => (e.b.drawer = 'left'), true],
    ]) {
        await t.test(what, async (t) => {
            const e = buttons(t);
            await e.go(40, { narrow, text: 'Dịch vụ mới' });
            await wait(15);
            act(e);
            const at = e.w.document.activeElement;
            await wait(120);
            assert.equal(e.w.document.activeElement, at);
            assert.deepEqual(e.shown, [], 'no drawer opens');
        });
    }
});

test('«Liên kết tới…» asks again after each wait: a field taken while the group opens keeps the focus', async (t) => {
    const e = buttons(t);
    const groups = e.w.document.createElement('div');
    groups.dataset.pbGroups = '0';
    e.w.document.getElementById('pb-right').append(groups);
    // the last step before the focus: the control's group is told to open
    groups.addEventListener('pb-grp', () => e.w.setTimeout(() => e.field('heading').focus(), 0));
    await e.go(0);
    await wait(100);
    assert.equal(e.w.document.activeElement, e.field('heading'));
});

test('the drawer «Liên kết tới…» opened gives its close button the focus: the control has it in the end', async (t) => {
    const e = buttons(t);
    e.w.document.getElementById('pb-right').insertAdjacentHTML('afterbegin', '<button id="shut"></button>');
    e.b.$refs.rightClose = e.w.document.getElementById('shut');
    delete e.b.openDrawer;
    e.b.openDrawer = (side) => {
        e.b.drawer = side;
        e.b.$refs.rightClose.focus();
    };
    await e.go(0, { narrow: true });
    await wait(80);
    assert.equal(e.w.document.activeElement, e.current('cta2_url'));
});

test('a second button left with no words and no address has no control: its words’ own field has the focus', async (t) => {
    const e = buttons(t);
    e.b.track();
    const field = e.field('cta2_label');
    field.addEventListener('input', () => (e.current('cta2_url').parentElement.hidden = field.value === ''));
    await e.go(0, { text: '', narrow: true });
    await wait(100);
    assert.equal(e.props.cta2_label, '');
    assert.equal(e.w.document.activeElement, field);
    assert.deepEqual(e.shown, ['right'], 'in its drawer on a phone');
});

test('a page drawn while «Liên kết tới…» is on its way takes the screen, not the focus', async (t) => {
    const e = buttons(t);
    const frames = ['a', 'b'].map((k) => {
        const f = e.w.document.createElement('iframe');
        e.w.document.body.append(f);
        e.b.$refs[`frame_${k}`] = f;

        return f;
    });
    const next = [];
    const win = { postMessage: (m) => next.push(m) };
    const ready = () => e.b.message({ origin: ORIGIN, source: win, data: { type: 'ready', n: 2, height: 10, nonce: 'c'.repeat(32) } });
    const edit = await e.click('Dịch vụ', { path: 'cta2_label' });
    frames[0].focus();
    e.b.frames.b = { win, nonce: 'c'.repeat(32), rev: 0, print: null };
    e.b.loading = 'b';
    // Alpine runs what waits for the next drawing a little later
    e.b.$nextTick = (f) => (f ? setTimeout(f, 25) : undefined);
    ready();
    assert.equal(e.b.shown, 'a', 'held while the words are typed');
    e.from({ type: 'done', ask: edit.ask, text: 'Dịch vụ', back: false, link: true });
    assert.equal(e.b.shown, 'b');
    await wait(150);
    assert.equal(e.w.document.activeElement, e.current('cta2_url'));
    assert.equal(next.filter((m) => m.type === 'focus').length, 0, 'the page is not told to take it');

    // one drawn at the last step before the focus, whose own turn comes after it
    const groups = e.w.document.createElement('div');
    groups.dataset.pbGroups = '0';
    e.w.document.getElementById('pb-right').append(groups);
    groups.addEventListener('pb-grp', () => {
        e.b.frames.b = { win, nonce: 'c'.repeat(32), rev: 0, print: null };
        e.b.loading = 'b';
        e.b.$nextTick = (f) => setTimeout(f, 120);
        ready();
        e.b.$nextTick = (f) => f();
    });
    e.b.$nextTick = (f) => f();
    e.b.shown = 'a';
    frames[0].focus();
    await e.go(0);
    await wait(250);
    assert.equal(e.b.shown, 'b');
    assert.equal(e.w.document.activeElement, e.current('cta2_url'));
});

test('what goes on from a press on the page’s bar does nothing in the panel come over it, and waits out a page just drawn', async (t) => {
    const e = buttons(t);
    e.b.$refs.frame_a.getBoundingClientRect = () => ({ left: 100, top: 200 });
    e.b.scale = 0.5;
    const press = presses(e.w);
    const { body } = e.w.document;
    const now = () => new e.w.Event('x').timeStamp;
    await e.go(0, { x: 200, y: 200 });
    assert.equal(press(body, 1, now() - 1000 + 200), '', 'a second tap');
    assert.equal(press(body, 2, 300), '', 'a third');
    assert.equal(press(body, 1, 700), ALL, 'one of its own');
    assert.equal(press(body, 2, 100), ALL);
    const win = { postMessage() {} };
    e.b.$refs.frame_b = e.w.document.createElement('iframe');
    e.b.frames.b = { win, nonce: 'c'.repeat(32), rev: 0, print: null };
    e.b.loading = 'b';
    e.b.message({ origin: ORIGIN, source: win, data: { type: 'ready', n: 2, height: 10, nonce: 'c'.repeat(32) } });
    assert.equal(e.b.shown, 'a', 'the page that knows of the press is still on screen');
    await wait(550);
    assert.equal(e.b.shown, 'b');
    e.b.shown = 'a';
    await e.go(0, { x: 200, y: 200 });
    assert.equal(press(body, 1, 1000, { clientX: 260 }), ALL, 'one elsewhere, however soon');
});

test('«Biểu tượng»: what was typed is sent first, then the dialog is asked for that button with what it holds', async (t) => {
    const e = buttons(t);
    const asked = [];
    e.w.addEventListener('bs-icon-pick', (x) => asked.push({ ...x.detail, step: e.b.hist.past.length }));
    e.props.cta2_icon = 'phone';
    e.props.cta2_icon_pos = 'before';
    await e.go(0, { text: 'Dịch vụ mới', link: undefined, icon: true });
    await wait(60);
    assert.deepEqual(asked, [{ set: 'buttons', button: '0.props.cta2_url', i: 0, current: 'phone', pos: 'before', step: 1 }]);
    const slide = await e.click('Xem máy', { path: 'slides.1.cta_label' });
    e.from({ type: 'done', ask: slide.ask, text: 'Xem máy', back: false, icon: true });
    await wait(60);
    assert.deepEqual([asked[1].button, asked[1].current, asked[1].pos], ['0.props.slides.1.cta_url', '', 'after']);
    assert.equal(typeShape({ type: 'done', ask: 1, text: '', back: false, icon: 'x' }, 2), false);
    assert.equal(typeShape({ type: 'done', ask: 1, text: '', back: false, icon: true, link: true }, 2), false);
});

test('«Biểu tượng» opens nothing over what the member went to while the words were sent', async (t) => {
    const e = buttons(t);
    let asked = 0;
    e.w.addEventListener('bs-icon-pick', () => asked++);
    await e.go(40, { text: 'Dịch vụ mới', link: undefined, icon: true });
    await wait(15);
    e.field('heading').focus();
    await wait(120);
    assert.equal(asked, 0);
});

test('the icon dialog closed: the focus goes to the block’s button on the page, unless the member put it elsewhere', async (t) => {
    const e = buttons(t);
    const focused = () => e.told.filter((m) => m.type === 'focus');
    e.b.iconShut(0);
    await wait(40);
    assert.deepEqual([focused().length, focused()[0]?.i, focused()[0]?.ins], [1, 0, false]);
    e.field('heading').focus();
    e.b.iconShut(0);
    await wait(40);
    assert.equal(focused().length, 1);
});

test('a page drawn after another block was chosen takes the focus again, «Liên kết tới…» still on its way', async (t) => {
    const e = buttons(t);
    const next = [];
    const win = { postMessage: (m) => next.push(m) };
    const frames = ['a', 'b'].map((k) => {
        const f = e.w.document.createElement('iframe');
        e.w.document.body.append(f);
        e.b.$refs[`frame_${k}`] = f;

        return f;
    });
    await e.go(200);
    await wait(15);
    e.b.sel = 1;
    frames[0].focus();
    e.b.frames.b = { win, nonce: 'c'.repeat(32), rev: 0, print: null };
    e.b.loading = 'b';
    e.b.message({ origin: ORIGIN, source: win, data: { type: 'ready', n: 2, height: 10, nonce: 'c'.repeat(32) } });
    await wait(600);
    assert.deepEqual(next.filter((m) => m.type === 'focus').map((m) => m.i), [1]);
});

test('a newer question about words ends «Liên kết tới…», whether or not those words can be typed', async (t) => {
    const e = buttons(t);
    await e.go(40, { text: 'Dịch vụ mới' });
    await wait(15);
    await e.click('Khoá');
    await wait(120);
    assert.equal(e.w.document.activeElement, e.w.document.body);
});

test('the editor counts its quiet time from the last press the page stopped', async (t) => {
    const e = buttons(t);
    e.b.$refs.frame_a.getBoundingClientRect = () => ({ left: 100, top: 200 });
    e.b.scale = 0.5;
    const press = presses(e.w);
    const { body } = e.w.document;
    const now = () => new e.w.Event('x').timeStamp;
    e.b.barPressed({ x: 200, y: 200 });
    await wait(350);
    e.from({ type: 'pressed' });
    await wait(300);
    assert.ok(e.b.barUntil > Date.now(), 'a page just drawn still waits');
    assert.equal(press(body, 1, now() - 1000), '', 'long after the first, soon after the page’s');
    assert.equal(press(body, 2, 900), 'pointerdown', 'the browser counts it as the second, however late');
});

test('one guard of the bar at a time, and none left, nor the page held back, once the builder is gone', async (t) => {
    const e = buttons(t);
    e.b.$refs.frame_a.getBoundingClientRect = () => ({ left: 100, top: 200 });
    e.b.scale = 0.5;
    const press = presses(e.w);
    const { body } = e.w.document;
    const now = () => new e.w.Event('x').timeStamp;
    e.b.barPressed({ x: 200, y: 200 });
    e.b.barPressed({ x: 600, y: 600 });
    assert.equal(press(body, 1, now() - 1000), ALL, 'the earlier guard is gone');
    e.b.barPressed({ x: 200, y: 200 });
    const win = { postMessage() {} };
    e.b.$refs.frame_b = e.w.document.createElement('iframe');
    e.b.frames.b = { win, nonce: 'c'.repeat(32), rev: 0, print: null };
    e.b.loading = 'b';
    const ready = () => e.b.message({ origin: ORIGIN, source: win, data: { type: 'ready', n: 2, height: 10, nonce: 'c'.repeat(32) } });
    ready();
    ready(); // said twice, it waits once
    e.b.destroy();
    assert.equal(presses(e.w)(body, 1, now() - 1000), ALL, 'no guard left behind');
    await wait(600);
    assert.equal(e.b.shown, 'a');
});

// three slides whose buttons all say «Xem thêm», as the page and the right panel draw them
function slides(t) {
    const e = buttons(t);
    const say = 'Xem thêm';
    const panel = e.w.document.getElementById('pb-right');
    e.props.slides = [0, 1, 2].map((n) => ({ heading: `Trang ${n}`, cta_label: say, cta_icon: ['', 'phone', 'check'][n] }));
    panel.querySelector('[data-pb-btn="0.props.slides.1.cta_url"]').remove();
    e.field('slides.1.cta_label').closest('label').remove();
    [0, 1, 2].forEach((n) => {
        panel.insertAdjacentHTML('beforeend', `<label>Chữ<input type="text" wire:model="blocks.0.props.slides.${n}.cta_label"></label>
            <div data-pb-btn="0.props.slides.${n}.cta_url"><button type="button" class="btn-act__cur">Trang</button></div>`);
        const el = e.field(`slides.${n}.cta_label`);
        el.value = say;
        el.addEventListener('input', () => {
            e.props.slides[n].cta_label = el.value;
        });
    });
    e.b.track();
    const paths = [0, 1, 2].map((n) => `slides.${n}.cta_label`);
    const press = (n, more = {}) => e.click(say, { path: paths[n], of: 3, paths, ...more });
    const labels = () => e.props.slides.map((s) => s.cta_label);

    return { ...e, press, paths, labels };
}

test('slide 2 of three with equal words: what is typed goes into that slide alone, its link and its icon are its own', async (t) => {
    const e = slides(t);
    const picked = [];
    e.w.addEventListener('bs-icon-pick', (x) => picked.push(x.detail));
    let edit = await e.press(1);
    assert.equal(edit.bar.under, false);
    e.from({ type: 'done', ask: edit.ask, text: 'Xem thêm', back: false, icon: true });
    await wait(60);
    assert.deepEqual(picked.map((d) => [d.button, d.current]), [['0.props.slides.1.cta_url', 'phone']]);
    edit = await e.press(1);
    e.from({ type: 'done', ask: edit.ask, text: 'Xem thêm', back: false, link: true });
    await wait(60);
    assert.equal(e.w.document.activeElement, e.current('slides.1.cta_url'));
    edit = await e.press(1);
    e.from({ type: 'typed', ask: edit.ask, text: 'Đặt lịch' });
    e.from({ type: 'done', ask: edit.ask, text: 'Đặt lịch', back: false });
    await wait(20);
    assert.deepEqual(e.labels(), ['Xem thêm', 'Đặt lịch', 'Xem thêm']);
    // straight on to another of them, on the same page
    edit = await e.press(2, { of: 2, paths: [e.paths[0], e.paths[2]] });
    e.from({ type: 'done', ask: edit.ask, text: 'Gọi ngay', back: false });
    await wait(20);
    assert.deepEqual(e.labels(), ['Xem thêm', 'Đặt lịch', 'Gọi ngay']);
});

test('equal words open nothing when the page draws not all of them, shows the block as it was, or its slides change places', async (t) => {
    const e = slides(t);
    const [one, two, three] = e.paths;
    assert.equal(await e.press(1, { of: 2, paths: [one, two] }), null, 'a slide’s button that is not drawn');
    assert.equal(await e.press(1, { of: 1, paths: undefined }), null);
    assert.equal(await e.press(1, { of: 4, paths: [one, two, three, ''] }), null, 'words of the theme');
    e.b.rev++;
    e.b.asking = true; // a click right after another is heard on a page not drawn again yet
    assert.equal(await e.press(1), null, 'a page of an earlier version');
    e.b.asking = false;
    e.b.rev--;
    const commit = e.b.$wire.$commit;
    e.b.dirty = true;
    e.b.$wire.$commit = async () => {
        e.props.slides.reverse();
        await commit();
    };
    assert.equal(await e.press(0), null, 'moved while what was typed before was sent');
    assert.deepEqual([e.b.typing, e.labels()], [null, ['Xem thêm', 'Xem thêm', 'Xem thêm']]);
});

// slide 2 and slide 3 trade places, in the block and in the right panel
function trade(e) {
    const { slides: all } = e.props;
    [all[1], all[2]] = [all[2], all[1]];
    [1, 2].forEach((n) => {
        e.field(e.paths[n]).value = all[n].cta_label ?? '';
    });
}

// slide 2 is removed: slide 3 has its place
function leave(e) {
    e.props.slides.splice(1, 1);
    e.field(e.paths[1]).value = e.props.slides[1].cta_label;
}

test('slide 2 removed while its words are typed or sent: the slide that has its place now is left alone', async (t) => {
    const open = async () => {
        const e = slides(t);
        const first = e.field(e.paths[0]);
        first.value = 'Khác';
        first.dispatchEvent(new e.w.Event('input'));
        const picked = [];
        e.w.addEventListener('bs-icon-pick', () => picked.push(1));

        return { e, picked, edit: await e.press(1, { of: 2, paths: e.paths.slice(1) }) };
    };
    const a = await open();
    leave(a.e);
    a.e.from({ type: 'done', ask: a.edit.ask, text: 'Đặt lịch', back: false });
    await wait(20);
    assert.deepEqual(a.e.labels(), ['Khác', 'Xem thêm']);
    assert.equal(a.e.b.toast.text, a.e.b.say('ie_lost'));
    const b = await open();
    const commit = b.e.b.$wire.$commit;
    b.e.b.$wire.$commit = async () => {
        leave(b.e);
        await commit();
    };
    b.e.b.dirty = b.e.b.typing.dirty = true;
    b.e.from({ type: 'done', ask: b.edit.ask, text: 'Xem thêm', back: false, icon: true });
    await wait(60);
    assert.deepEqual(b.picked, []);
});

test('words nothing else says are written whatever else of the block changes meanwhile', async (t) => {
    const e = slides(t);
    const own = e.field(e.paths[1]);
    own.value = 'Xem máy';
    own.dispatchEvent(new e.w.Event('input'));
    const edit = await e.click('Xem máy', { path: e.paths[1] });
    e.props.slides[0].image = 'may-phay.webp';
    e.from({ type: 'done', ask: edit.ask, text: 'Đặt lịch', back: false });
    await wait(20);
    assert.deepEqual(e.labels(), ['Xem thêm', 'Đặt lịch', 'Xem thêm']);
});

test('slides with equal words that trade places while one is typed in: nothing is written, and that is said', async (t) => {
    const e = slides(t);
    const edit = await e.press(1);
    trade(e);
    e.from({ type: 'typed', ask: edit.ask, text: 'Đặt lịch' });
    e.from({ type: 'done', ask: edit.ask, text: 'Đặt lịch', back: false });
    await wait(20);
    assert.deepEqual(e.labels(), ['Xem thêm', 'Xem thêm', 'Xem thêm']);
    assert.equal(e.b.toast.text, e.b.say('ie_lost'));
});

test('words that become the ones of another slide while typed: a trade of places then writes nothing more', async (t) => {
    const e = slides(t);
    const own = e.field(e.paths[1]);
    own.value = 'Xem máy';
    own.dispatchEvent(new e.w.Event('input'));
    const edit = await e.click('Xem máy', { path: e.paths[1] });
    e.from({ type: 'typed', ask: edit.ask, text: 'Xem thêm' });
    assert.deepEqual(e.labels(), ['Xem thêm', 'Xem thêm', 'Xem thêm']);
    trade(e);
    e.from({ type: 'done', ask: edit.ask, text: 'Xem thêm nữa', back: false });
    await wait(20);
    assert.deepEqual(e.labels(), ['Xem thêm', 'Xem thêm', 'Xem thêm']);
    assert.equal(e.b.toast.text, e.b.say('ie_lost'));
});

test('a button that takes another place while its words are sent opens neither its icon nor its link', async (t) => {
    // what opened: the icon's dialog, and whether the focus went to the link of slide 2
    const go = async (words, trades, more, { typed = words, third = 'Xem thêm' } = {}) => {
        const e = slides(t);
        if (third === null) {
            delete e.props.slides[2].cta_label;
        } else {
            e.props.slides[2].cta_label = third;
        }
        e.field(e.paths[2]).value = third ?? '';
        const opened = [];
        e.w.addEventListener('bs-icon-pick', () => opened.push('icon'));
        const own = e.field(e.paths[1]);
        own.value = words;
        own.dispatchEvent(new e.w.Event('input'));
        const edit = words === 'Xem thêm' ? await e.press(1) : await e.click(words, { path: e.paths[1] });
        const commit = e.b.$wire.$commit;
        e.b.$wire.$commit = async () => {
            if (trades) {
                (trades === true ? trade : trades)(e);
            }
            await commit();
        };
        e.b.dirty = e.b.typing.dirty = true; // something else waits to be sent as well
        e.from({ type: 'done', ask: edit.ask, text: typed, back: false, ...more });
        await wait(60);

        return [...opened, ...(e.w.document.activeElement === e.current('slides.1.cta_url') ? ['link'] : [])];
    };
    for (const words of ['Xem thêm', 'Xem máy']) {
        assert.deepEqual(await go(words, false, { icon: true }), ['icon'], words);
        assert.deepEqual(await go(words, false, { link: true }), ['link'], words);
        assert.deepEqual(await go(words, true, { icon: true }), [], words);
        assert.deepEqual(await go(words, true, { link: true }), [], words);
    }
    // the words become the ones of another slide, or none, as they are typed
    for (const typed of ['Xem thêm', '']) {
        assert.deepEqual(await go('Xem máy', false, { icon: true }, { typed }), ['icon'], typed);
        assert.deepEqual(await go('Xem máy', true, { icon: true }, { typed }), [], typed);
        assert.deepEqual(await go('Xem máy', true, { link: true }, { typed }), [], typed);
    }
    // a slide that was not there before takes the place, with words of its own or the same ones
    for (const said of ['Mới', 'Xem máy']) {
        const comes = (e) => {
            e.props.slides.splice(1, 0, { cta_label: said });
            e.field(e.paths[1]).value = said;
        };
        assert.deepEqual(await go('Xem máy', comes, { icon: true }), [], said);
    }
    // three slides that all say something else, and a slide whose button never had words
    assert.deepEqual(await go('Xem máy', true, { icon: true }, { third: 'Gọi ngay' }), []);
    assert.deepEqual(await go('Xem máy', false, { icon: true }, { typed: '', third: null }), ['icon']);
    assert.deepEqual(await go('Xem máy', true, { icon: true }, { typed: '', third: null }), []);
});

test('the editor tells the page the words several fields say, with those fields', async (t) => {
    const e = slides(t);
    e.b.typeTell();
    const told = e.told.filter((m) => m.type === 'texts').at(-1);
    assert.deepEqual(told.twins.find(([text]) => text === 'Xem thêm')?.[1], e.paths);
    assert.equal(told.list.includes('Xem thêm'), false);
});

test('the icon dialog closed is heard while the builder is there, for the block still chosen, and takes the focus from a dialog fading away', async (t) => {
    const e = buttons(t);
    const count = () => e.told.filter((m) => m.type === 'focus').length;
    const shut = async (i) => {
        e.b.iconShut(i);
        await wait(40);

        return count();
    };
    e.b.open = false;
    assert.equal(await shut(0), 0, 'the builder is closed');
    e.b.open = true;
    assert.equal(await shut(1), 0, 'another block is chosen');
    e.b.shown = null;
    assert.equal(await shut(0), 0, 'no page is shown');
    e.b.shown = 'a';
    e.w.document.body.insertAdjacentHTML('beforeend', '<div data-icon-picker><button type="button">A</button></div>');
    e.w.document.querySelector('[data-icon-picker] button').focus();
    assert.equal(await shut(0), 1, 'the dialog’s own button is nobody’s');
});

test('the builder hears the icon dialog close from the time it is there until it is gone', async (t) => {
    const e = buttons(t);
    const heard = [];
    e.b.$watch = () => {};
    e.b.iconShut = (i) => heard.push(i);
    const say = (i) => e.w.dispatchEvent(new e.w.CustomEvent('bs-icon-shut', { detail: { i } }));
    e.b.init();
    say(1);
    e.b.destroy();
    say(2);
    assert.deepEqual(heard, [1]);
});

test('a page drawn after another block took the place of the one chosen has the focus, «Liên kết tới…» still on its way', async (t) => {
    const e = buttons(t);
    const next = [];
    const win = { postMessage: (m) => next.push(m) };
    const frames = ['a', 'b'].map((k) => {
        const f = e.w.document.createElement('iframe');
        e.w.document.body.append(f);
        e.b.$refs[`frame_${k}`] = f;

        return f;
    });
    await e.go(200);
    await wait(15);
    e.b.ids = ['cccccc', 'bbbbbb'];
    frames[0].focus();
    e.b.frames.b = { win, nonce: 'c'.repeat(32), rev: 0, print: null };
    e.b.loading = 'b';
    e.b.message({ origin: ORIGIN, source: win, data: { type: 'ready', n: 2, height: 10, nonce: 'c'.repeat(32) } });
    await wait(600);
    assert.deepEqual(next.filter((m) => m.type === 'focus').map((m) => m.i), [0]);
});

test('the icon dialog writes a choice once and closes, a place once and stays, and says it closed for a button only', () => {
    // the dialog's own script, as its view holds it; what the server prints into it (the glyphs' words) stands in
    const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/entries/partials/builder/icon-picker.blade.php', import.meta.url), 'utf8');
    const lists = ["{ buttons: ['điện thoại gọi', 'mũi tên'], features: ['xe'] }", "{ buttons: { phone: 'Điện thoại' }, features: {} }"];
    const data = /<div x-data="(\{[\s\S]*?\n {4}\})" x-init="([^"]+)"/.exec(view);
    const script = data[1].replace(/\{\{[\s\S]*?\}\}/g, () => lists.shift());
    const calls = [];
    const shut = [];
    const box = new Function(`return (${script})`)();
    box.$wire = { setButtonIcon: (...a) => calls.push(['button', ...a]), setBlockIcon: (...a) => calls.push(['block', ...a]) };
    let watch = null;
    // Alpine reads the dialog's own fields by their names there
    new Function('box', '$watch', 'window', 'CustomEvent', `with (box) { ${data[2]} }`)(box, (name, f) => (watch = f), { dispatchEvent: (e) => shut.push([e.type, e.detail.i, e.detail.done]) }, CustomEvent);
    const at = { set: 'buttons', button: '0.props.slides.1.cta_url', i: 0, current: 'phone', pos: 'after' };
    box.pick = { ...at };
    assert.equal(box.now(), 'Điện thoại');
    box.place('after');
    assert.deepEqual(calls, [], 'the place in use');
    box.place('before');
    box.place('before');
    assert.deepEqual([calls.splice(0), box.pick.pos], [[['button', at.button, 'pos', 'before']], 'before'], 'once, the dialog still open');
    box.q = 'dien thoai';
    assert.equal(box.none(), false, 'accents do not count');
    box.q = 'zzz';
    assert.equal(box.none(), true);
    box.choose('check');
    box.choose('check');
    assert.deepEqual([calls.splice(0), box.pick], [[['button', at.button, 'icon', 'check']], null], 'a double press writes once');
    box.pick = { set: 'features', i: 2, prop: 'items', j: 1, current: '' };
    box.place('before');
    box.choose('truck');
    assert.deepEqual(calls, [['block', 2, 'items', 1, 'truck']], 'a list’s icon has no place');
    // $watch hands over a copy of the pick made before the choice: that one was made is said by the dialog itself
    watch(null, at);
    watch(null, { set: 'features', i: 2 });
    watch(at, null);
    box.done = false;
    watch(null, { set: 'features', i: 2, page: true });
    assert.deepEqual(shut, [['bs-icon-shut', 0, true], ['bs-icon-shut', 2, false]]);
    assert.match(view, /x-on:bs-icon-pick\.window="q = ''; done = false; pick = \$event\.detail;/, 'each opening starts with none chosen');
});

test('the page draws the same fields only when it draws as many, each list in its order', () => {
    const items = ['items.0.title', 'items.1.title'];
    assert.equal(sameFields(['heading', ...items], [...items, 'heading']), true, 'fields of no list have no order');
    assert.equal(sameFields(items, items.toReversed()), false);
    assert.equal(sameFields(items, items.slice(0, 1)), false, 'one is not drawn');
    assert.equal(sameFields(items, [...items, 'heading']), false, 'one more than the block holds');
});

test('a figure and its unit are one text box, read out while it is typed in, and the page is put back', async (t) => {
    const p = await page(t, '<section data-pb-i="0" data-r="0,0,1000,400"><ul><li><span class="v" aria-hidden="true" data-pb-f="items.0.value" data-r="0,0,200,50"><span data-r="0,0,100,50">25</span><span data-r="100,0,50,50">+</span></span><span class="sr-only">25+</span></li></ul></section><section data-pb-i="1" data-r="0,400,1000,100">Khác</section>');
    const el = p.open(120, 10);
    assert.equal(el, p.doc.querySelector('.v'));
    assert.deepEqual([el.textContent, el.getAttribute('role'), el.getAttribute('aria-hidden')], ['25+', 'textbox', 'false']);
    p.type(el, '2.000 m²');
    assert.equal(p.last('typed').text, '2.000 m²');
    p.key(el, 'Enter');
    assert.equal(p.last('done').text, '2.000 m²');
    assert.deepEqual([el.textContent, el.children.length, el.getAttribute('aria-hidden'), el.hasAttribute('contenteditable')], ['2.000 m²', 2, 'true', false]);
    const ask = p.click(10, 10);
    assert.deepEqual([ask.type, ask.path, ask.of], ['text', 'items.0.value', 1]);
});

const figure = async (e, path, text) => {
    e.b.typeProps(0).props.items[0].value = 25;
    e.b.typeProps(0).props.items[0].suffix = '+';
    Object.assign(e.b.typeProps(0).props, { phone: 'tel:0901234567', email: 'a@b.vn', price: 500000 });
    const label = e.w?.document ?? document;
    if (!label.querySelector('[data-fig]')) {
        for (const p of ['items.0.value', 'phone', 'email', 'price']) {
            const input = label.createElement('input');
            input.setAttribute('wire:model', `blocks.0.props.${p}`);
            input.dataset.fig = '';
            label.getElementById('pb-right').append(input);
        }
    }
    e.b.typing = null;
    await e.b.typeAsk({ i: 0, ask: 900, text, path, of: 1, card: false, y: 0 });

    return e.b.typing;
};

test('a figure typed on the page is written once, as a whole number and its unit', async (t) => {
    const e = editor(t);
    assert.equal((await figure(e, 'items.0.value', '25+')).kind, 'num');
    let commits = 0;
    const commit = e.b.$wire.$commit;
    e.b.$wire.$commit = () => {
        commits++;

        return commit();
    };
    e.b.typeSay({ type: 'typed', ask: 900, text: '2.0' });
    assert.deepEqual([e.b.$wire.$set_, e.b.dirty], [[], true], 'nothing is written while it is typed');
    e.b.typeSay({ type: 'done', ask: 900, text: '2.000 m²', back: false });
    await wait(5);
    assert.deepEqual(e.b.$wire.$set_, [['blocks.0.props.items.0.value', 2000], ['blocks.0.props.items.0.suffix', 'm²']]);
    assert.equal(commits, 1);
});

test('a save ends the typing of a figure and carries what was typed', async (t) => {
    const e = editor(t);
    await figure(e, 'items.0.value', '25+');
    e.b.typeSay({ type: 'typed', ask: 900, text: '30+' });
    await e.b.flush(); // the page does not answer
    assert.deepEqual(e.b.$wire.$set_[0], ['blocks.0.props.items.0.value', 30]);
    assert.deepEqual([e.b.typing, e.b.dirty], [null, false]);
});

test('what is no figure is not kept, and said; Escape says nothing', async (t) => {
    const e = editor(t);
    await figure(e, 'items.0.value', '25+');
    e.b.typeSay({ type: 'done', ask: 900, text: 'nhiều', back: false });
    assert.deepEqual([e.b.$wire.$set_, e.b.unkept.size, e.b.dirty], [[], 1, false]);
    assert.ok(e.drawn.length > 0, 'the page shows the old one again');
    e.b.unkept.clear();
    await figure(e, 'phone', '0901234567');
    e.b.typeSay({ type: 'done', ask: 900, text: '0901234567', back: true });
    assert.deepEqual([e.b.$wire.$set_, e.b.unkept.size], [[], 0]);
});

test('a figure of another block as it is now, of a year, or not offered opens nothing', async (t) => {
    const e = editor(t);
    assert.equal(await figure(e, 'items.0.value', '26+'), null, 'the page shows another number');
    assert.equal(await figure(e, 'items.0.suffix', '25+'), null);
    e.b.typeProps(0).props.items[0].kind = 'years';
    assert.equal(await figure(e, 'items.0.value', '25+'), null);
    delete e.b.typeProps(0).props.items[0].kind;
    await figure(e, 'items.0.value', '25+');
    e.b.typeProps(0).props.items[0].value = 40; // «Hoàn tác» meanwhile
    e.b.typeSay({ type: 'done', ask: 900, text: '30+', back: false });
    assert.deepEqual([e.b.$wire.$set_, e.b.toast.text], [[], 'LOST']);
});

test('another part of the block changed while a figure is typed: the figure is kept', async (t) => {
    const e = editor(t);
    await figure(e, 'items.0.value', '25+');
    e.b.typeProps(0).props.heading = 'Mới';
    e.b.typeSay({ type: 'done', ask: 900, text: '30+', back: false });
    await wait(5);
    assert.deepEqual(e.b.$wire.$set_, [['blocks.0.props.items.0.value', 30]]);
    await figure(e, 'items.0.value', '25+');
    e.b.typeProps(0).props.items.pop(); // an item taken away: it may be this one
    e.b.typeSay({ type: 'done', ask: 900, text: '31+', back: false });
    assert.equal(e.b.toast.text, 'LOST');
});

test('a price and an address go the same way, and the page is asked for once they have landed', async (t) => {
    const e = editor(t);
    let loads = 0;
    const load = e.b.load;
    e.b.load = function () {
        loads++;

        return load.call(this);
    };
    e.b.say = (key) => key;
    assert.equal((await figure(e, 'price', '500.000 ₫')).kind, 'price');
    assert.deepEqual([e.told.at(-1).type, e.told.at(-1).tip], ['edit', 'fig_price'], 'how to write a price');
    e.b.typeSay({ type: 'done', ask: 900, text: '4.200.000', back: false });
    assert.equal(loads, 0, 'not before the figure is sent: the next click would meet another page');
    await wait(60);
    assert.ok(loads > 0);
    await figure(e, 'email', 'a@b.vn');
    e.b.typeSay({ type: 'done', ask: 900, text: 'c@d.vn', back: false });
    await wait(5);
    assert.deepEqual(e.b.$wire.$set_, [['blocks.0.props.price', 4200000], ['blocks.0.props.email', 'c@d.vn']]);
});

test('an icon chosen from the page: the page drawn next has the focus on it, a dialog only closed does not ask for that', async (t) => {
    const e = editor(t);
    e.b.iconShut(0, 'items.0.icon', false);
    await wait(40);
    assert.deepEqual([e.told.filter((m) => m.type === 'focus').at(-1), e.b.refocus], [{ ...e.told.filter((m) => m.type === 'focus').at(-1), i: 0, ins: false, path: 'items.0.icon' }, null]);
    e.b.iconShut(0, 'items.0.icon', true);
    assert.deepEqual(e.b.refocus, { i: 0, ins: false, path: 'items.0.icon' });
});

// the next page, ready while words are typed on the one on screen
const nextPage = (e) => {
    const nonce = 'c'.repeat(32);
    const told = [];
    const win = { postMessage: (m) => told.push(m) };
    e.b.frames.b = { win, nonce, rev: e.b.rev, print: null };
    e.b.loading = 'b';
    e.b.$refs.frame_b ??= e.w.document.createElement('iframe');
    e.b.message({ origin: ORIGIN, source: win, data: { type: 'ready', n: 2, height: 10, nonce } });

    return told;
};

test('three fields typed in one after another: the page of the first does not come in between and drop the click on the third', async (t) => {
    for (const [text, path, typed] of [['500.000 ₫', 'price', '600.000'], ['Cũ', 'heading', 'Mới']]) {
        const e = editor(t);
        await figure(e, 'items.0.value', '25+');
        e.b.typeSay({ type: 'done', ask: 900, text: '25+', back: true });
        await e.click(text, { path, ask: 901 });
        nextPage(e);
        assert.ok(e.b.typing?.held, path);
        e.from({ type: 'done', ask: 901, text: typed, back: false });
        e.from({ ...ASK, i: 0, ask: 902, text: '0901234567', path: 'phone' });
        await wait(60);
        assert.deepEqual([e.b.shown, e.b.loading, e.b.typing?.ask], ['a', null, 902], path);
    }
});

test('nothing written: the page that waited takes its place', async (t) => {
    const e = editor(t);
    await figure(e, 'price', '500.000 ₫');
    e.b.hello = () => {};
    nextPage(e);
    e.b.typeSay({ type: 'done', ask: 900, text: '500.000 ₫', back: false });
    assert.equal(e.b.shown, 'b');
});

test('the focus kept for an icon is not given to a block that was left meanwhile', async (t) => {
    const e = editor(t);
    e.w.document.body.append(e.b.$refs.frame_a);
    e.b.iconShut(0, 'items.0.icon', true);
    await wait(40);
    e.b.sel = 1;
    e.b.$refs.frame_a.focus();
    const told = nextPage(e);
    await wait(40);
    assert.deepEqual([told.filter((m) => m.type === 'focus' && m.i === 0), e.b.refocus], [[], null]);
});

test('words pressed while a change typed in the panel is still sent do not open once the member is in a field', async (t) => {
    for (const away of [false, true]) {
        const e = editor(t);
        const flush = e.b.flush;
        e.b.flush = async function () {
            await flush.call(this);
            if (away) {
                e.w.document.querySelector('textarea').focus();
            }
        };
        assert.equal((await e.click('Cũ')) === null, away);
    }
});
