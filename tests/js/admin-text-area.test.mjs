// The writing area of a text block's form (resources/js/admin-text-area.js) and what a simple text keeps
// (simplify in admin-rich-editor-text.js). The engine itself needs a browser, so a stand-in is loaded.
// `node --test tests/js/admin-text-area.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>');
const { window } = dom;
const doc = window.document;
let eyes = [];
globalThis.window = window;
globalThis.document = doc;
globalThis.MutationObserver = window.MutationObserver;
globalThis.CustomEvent = window.CustomEvent;
globalThis.IntersectionObserver = class {
    constructor(fn) {
        this.fn = fn;
        eyes.push(this);
    }

    observe() {}

    disconnect() {
        this.off = true;
    }
};
const { textArea } = await import('../../resources/js/admin-text-area.js');
const { sameText, simpleHtml } = await import('../../resources/js/admin-rich-editor-text.js');
const { typeParts } = await import('../../resources/js/admin-builder-type.js');
globalThis.requestAnimationFrame = (fn) => fn();
const settle = () => new Promise((ok) => setImmediate(ok));

function scene({ shown = true } = {}) {
    doc.body.innerHTML = '<div id="root"><div data-tx-card data-pv-now="<p>a</p>"></div></div>';
    const root = doc.getElementById('root');
    const s = { shown, log: [], loads: 0 };
    Object.defineProperty(root, 'offsetParent', { get: () => (s.shown ? doc.body : null) });
    const engine = { proseAreas: () => (s.log.push('start'), Object.fromEntries(['sync', 'flush', 'destroy', 'focus'].map((k) => [k, (v) => s.log.push(v === undefined ? k : `${k} ${v}`)]))) };
    const part = Object.assign(textArea(async () => (s.loads++, engine)), { $el: root });
    part.init();
    const see = async (on) => {
        s.shown = on;
        eyes.at(-1).fn();
        await settle();
    };

    return Object.assign(s, { root, part, see });
}

beforeEach(() => {
    eyes = [];
});

test('the engine starts when the area shows and is let go when its block is hidden, its text kept first', async () => {
    const s = scene({ shown: false });
    await s.see(false);
    assert.equal(s.loads, 0, 'a block that is not chosen loads nothing');
    await s.see(true);
    await s.see(true);
    assert.deepEqual(s.log, ['start'], 'one engine however often it is seen');
    await s.see(false);
    assert.deepEqual(s.log, ['start', 'flush', 'destroy']);
    await s.see(true);
    assert.equal(s.log.at(-1), 'start', 'shown again, it starts again');
});

test('a text the server changed is shown; the caret goes in when asked, starting the engine if need be', async () => {
    const s = scene();
    doc.body.innerHTML = '<div data-pb-insp="2"><div data-pb-groups="2"><div data-pb-grp="text"></div></div></div>';
    doc.querySelector('[data-pb-grp]').append(s.root);
    const opened = [];
    doc.querySelector('[data-pb-groups]').addEventListener('pb-grp', (e) => opened.push(e.detail));
    doc.querySelector('[data-pb-insp]').addEventListener('pb-at', (e) => opened.push(e.detail.tab));
    s.root.dispatchEvent(new window.CustomEvent('bs-text-focus'));
    await settle();
    await settle();
    assert.deepEqual(s.log, ['start', 'focus']);
    assert.deepEqual(opened, ['text', 'content']);
    s.root.querySelector('[data-tx-card]').setAttribute('data-pv-now', '<p>b</p>');
    await settle();
    assert.equal(s.log.at(-1), 'sync');
});

test('a form taken off the page releases the engine, one still loading never starts', async () => {
    const s = scene();
    await s.see(true);
    s.part.destroy();
    assert.equal(s.log.at(-1), 'destroy');
    assert.equal(eyes.at(-1).off, true);

    const late = scene();
    const wait = late.see(true);
    late.part.destroy();
    await wait;
    assert.deepEqual(late.log, []);
});

test('a simple text keeps paragraphs, lists, links, quotes and small headings; the rest becomes its words', () => {
    const keep = '<p><strong>a</strong> <em>b</em> <u>c</u> <a href="https://x.vn">d</a><br>e</p><ul><li>1</li></ul><blockquote><p>q</p></blockquote><h3>T</h3><h4>S</h4>';
    assert.equal(simpleHtml(keep), keep);
    assert.equal(simpleHtml('<h1>A</h1><h2 style="color:red">B</h2><p class="x" style="color:red">c <span style="color:red">d</span> <b>e</b> <i>f</i></p>'), '<p>A</p><p>B</p><p>c d <strong>e</strong> <em>f</em></p>');
    assert.equal(simpleHtml('<p>a</p><img src="x"><figure><img src="y"></figure><iframe></iframe><hr>').replace(/<p><\/p>/g, ''), '<p>a</p>');
    const table = simpleHtml('<table><tbody><tr><td>A</td><td>B</td></tr><tr><td><p>C</p></td></tr></tbody></table>');
    assert.match(table, /^<p>A B <\/p><p>C<\/p>\s*$/);
    assert.equal(simpleHtml('<p>a<span data-jodit-selection_marker="start" id="m"></span>b</p>'), '<p>a<span data-jodit-selection_marker="start" id="m"></span>b</p>', 'the caret stays');
});

test('two texts are the same when only the editor tidied one, and never when a word, a mark or a line differs', () => {
    const was = '<p>Một</p><p>\u00a0</p><p></p><p>a <em></em><b>b</b></p><table><tbody><tr><td width="9"></td></tr></tbody></table>';
    assert.ok(sameText(was, '<p>Một</p><p>&nbsp;<br></p><p><br></p><p>a <strong>b</strong></p><table><tbody><tr><td width="9"><br></td></tr></tbody></table>'));
    for (const [a, b] of [
        ['<p>a</p>', '<p>a </p>'], ['<p>a</p>', '<p>a</p><p></p>'], ['<p>a b</p>', '<p>a<br>b</p>'], ['<p>a</p>', '<h3>a</h3>'], ['<p>a</p>', '<p><strong>a</strong></p>'],
        ['<p>ab</p><p>c</p>', '<p>a</p><p>bc</p>'], ['<a href="/a">x</a>', '<a href="/b">x</a>'], ['<img width="5">', '<img width="6">'], ['<table><tbody><tr><td></td></tr></tbody></table>', '<table><tbody><tr><td></td><td></td></tr></tbody></table>'],
    ]) {
        assert.ok(!sameText(a, b), `${a} ${b}`);
    }
});

test('a click on the page\'s formatted text puts the caret into its area in the panel, in the drawer on a phone', async () => {
    doc.body.innerHTML = '<div id="pb-right"><div data-pb-insp="1"><div data-pb-text></div></div><div data-pb-insp="2"></div></div>';
    for (const phone of [false, true]) {
        window.matchMedia = () => ({ matches: phone });
        const log = [];
        const b = Object.assign(typeParts({ mark: { hint: () => log.push('mark'), item: () => {} } }), {
            sel: 1, writing: false, busy: false, names: ['a', 'b', 'c'], ids: [], drawer: null, shown: 'a', frames: { a: {} }, $refs: { frame_a: 'frame' },
            addAsked: () => false, openDrawer: (side, from) => log.push(`${side} ${from}`),
        });
        doc.querySelector('[data-pb-text]').addEventListener('bs-text-focus', () => log.push('caret'), { once: true });
        await b.typeAsk({ type: 'text', i: 1, ask: 1, text: 'a', path: '', of: 1, card: false, area: true });
        assert.deepEqual(log, phone ? ['right frame', 'caret'] : ['caret']);
        assert.equal(b.typing, null, 'nothing is typed on the page');
        b.textFocus(2);
        assert.equal(log.length, phone ? 2 : 1, 'a block without a text area is left alone');
    }
});

test('two areas under one shared scope each start their own text', async () => {
    // the part as Alpine runs it: a name the part does not declare is read and written on the outermost scope
    const outer = {};
    const alpine = (part, $el) => new Proxy(part, {
        get: (t, k) => (k === '$el' ? $el : k in t ? t[k] : outer[k]),
        set: (t, k, v) => ((k in t ? t : outer)[k] = v, true),
    });
    doc.body.innerHTML = ['a', 'b'].map((t) => `<div class="root"><div data-tx-card data-pv-now="${t}"></div></div>`).join('');
    const roots = [...doc.querySelectorAll('.root')];
    const shown = [false, false];
    const started = [];
    roots.forEach((root, i) => Object.defineProperty(root, 'offsetParent', { get: () => (shown[i] ? doc.body : null) }));
    const engine = { proseAreas: (root) => (started.push(root.querySelector('[data-tx-card]').dataset.pvNow), { flush() {}, destroy() {}, sync() {}, focus() {} }) };
    roots.forEach((root) => alpine(textArea(async () => engine), root).init());
    for (const i of [0, 1]) {
        shown.fill(false);
        shown[i] = true;
        eyes.forEach((eye) => eye.fn());
        await settle();
    }
    assert.deepEqual(started, ['a', 'b']);
});

test('an area that cannot start says so, and is tried again the next time it shows', async (t) => {
    t.mock.method(console, 'error', () => {});
    const s = scene();
    s.part.destroy();
    let lost = true;
    const part = Object.assign(textArea(async () => {
        if (lost) {
            throw new Error('lost');
        }

        return { proseAreas: () => ({ flush() {}, destroy() {} }) };
    }), { $el: s.root });
    part.init();
    await s.see(true);
    assert.ok(s.root.hasAttribute('data-bs-lazy-failed'));
    lost = false;
    await s.see(true);
    assert.ok(!s.root.hasAttribute('data-bs-lazy-failed'));
});

test('the caret does not go into an area whose engine came after the member went elsewhere', async () => {
    const s = scene();
    s.root.dispatchEvent(new window.CustomEvent('bs-text-focus'));
    const other = doc.body.appendChild(doc.createElement('input'));
    await null;
    other.focus();
    await settle();
    await settle();
    assert.deepEqual(s.log, ['start']);
});

test('the caret goes into the area when the preview changed its page while the engine came: no move of the member', async () => {
    for (const [from, to, log] of [['a', 'b', ['start', 'focus']], ['b', 'a', ['start', 'focus']], [null, 'a', ['start', 'focus']], ['a', 'x', ['start']], ['x', 'a', ['start']]]) {
        const s = scene();
        doc.body.insertAdjacentHTML('beforeend', '<iframe id="a" class="pb-fr"></iframe><iframe id="b" class="pb-fr"></iframe><input id="x">');
        doc.getElementById(from)?.focus();
        s.root.dispatchEvent(new window.CustomEvent('bs-text-focus'));
        await null;
        doc.getElementById(to).focus();
        await settle();
        await settle();
        assert.deepEqual(s.log, log, `${from} > ${to}`);
    }
    const frame = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/entries/partials/builder/frame.blade.php', import.meta.url), 'utf8');
    assert.equal(frame.match(/<iframe [^\n]* class="pb-fr"/g).length, 2, 'the preview’s two frames');
});
