// The writing areas (proseAreas in resources/js/admin-rich-editor.js) over a stand-in for Jodit that keeps
// what matters here: its area is the browser's own DOM, so a text comes back spelt the browser's way
// (`<br>` for `<br />`, `&nbsp;` for the character); and it tidies the text a moment after it was shown,
// clicked in or changed, as Jodit does. `node --test tests/js/admin-prose-areas.test.mjs`.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/' });
const doc = window.document;
for (const name of ['document', 'Event', 'MouseEvent', 'CustomEvent', 'Node', 'NodeFilter', 'HTMLElement', 'MutationObserver']) {
    globalThis[name] = name === 'document' ? doc : window[name];
}
globalThis.window = window;
// what says an area or its text changed size: the test tells it (`sized()`)
let sized = () => {};
globalThis.ResizeObserver = class {
    constructor(fn) {
        sized = fn;
    }

    observe() {}

    disconnect() {
        sized = () => {};
    }
};

globalThis.makeArea = (ta) => {
    const body = doc.createElement('div');
    body.tabIndex = 0;
    body.innerHTML = ta.value;
    ta.hidden = true;
    ta.after(body);
    const on = {};
    // what the engine does by itself, some time later: a line break in a blank block, an empty bold gone
    const tidy = () => setTimeout(() => {
        const was = body.innerHTML;
        for (const el of body.querySelectorAll('p, li')) {
            if (el.textContent.trim() === '' && !el.querySelector('br, img')) {
                el.append(doc.createElement('br'));
            }
        }
        body.querySelectorAll('em:empty, strong:empty').forEach((el) => el.remove());
        if (body.innerHTML !== was) {
            on.change?.();
        }
    });
    const changed = () => (on.change?.(), ta.dispatchEvent(new window.Event('change', { bubbles: true })), tidy());
    globalThis.areaChanged = body.areaChanged = changed;
    body.addEventListener('mousedown', tidy);
    body.addEventListener('keydown', tidy);
    tidy();
    const editor = {
        editor: body,
        get value() {
            return body.innerHTML;
        },
        set value(html) {
            body.innerHTML = html;
            changed();
        },
        s: {
            get sel() {
                return window.getSelection();
            },
            save() {},
            restore() {},
            focus: () => body.focus(),
            selectRange(range) {
                window.getSelection().removeAllRanges();
                window.getSelection().addRange(range);
            },
        },
        events: { on: (name, fn) => (on[name] = fn) },
        synchronizeValues: changed,
        execCommand(name, ui, value) {
            on.beforeCommand?.(name);
            if (name === 'createLink') {
                const a = doc.createElement('a');
                a.setAttribute('href', value);
                window.getSelection().getRangeAt(0).surroundContents(a);
            }
            changed();
        },
        destruct() {},
    };

    return editor;
};
const stub = `data:text/javascript,${encodeURIComponent('export const Jodit = { make: (ta) => globalThis.makeArea(ta), defaultOptions: {}, constants: {}, lang: {}, modules: {} }; export default {};')}`;
registerHooks({
    resolve: (name, context, next) => (/^jodit(\/|$)/.test(name) ? { url: stub, format: 'module', shortCircuit: true } : next(name, context)),
});
const { proseAreas } = await import('../../resources/js/admin-rich-editor.js');

const TEXT = '<p>Một<br />Hai\u00a0ba &amp; "bốn"</p><ul><li>a</li><li>b <em>c</em></li></ul><p><a href="/x?a=1&amp;b=2">liên kết</a> <strong>đậm</strong></p>';
// blank paragraphs of every kind, a bold with nothing in it
const LOOSE = '<p>Một</p><p>\u00a0</p><p></p><p>Hai <strong></strong>ba</p>';
const later = () => new Promise((ok) => setTimeout(ok, 5));
let log = [];

/** One card of the panel (simple) or of «Soạn thảo», started, with what its field says from then on. */
function area({ simple = true, text = TEXT } = {}) {
    doc.body.innerHTML = '<div id="root"><div><button type="button" data-pv-cmd="bold"></button><button type="button" data-pv-cmd="ul"></button><button type="button" data-pv-cmd="link"></button><div data-pv-area></div><input type="hidden" data-pv-sync></div></div>';
    const root = doc.getElementById('root');
    const card = root.firstElementChild;
    card.setAttribute(simple ? 'data-tx-card' : 'data-pv-card', '');
    card.toggleAttribute('data-pv-simple', simple);
    card.setAttribute('data-pv-send', '');
    card.dataset.pvNow = text;
    const field = card.querySelector('[data-pv-sync]');
    field.value = text;
    log = [];
    for (const type of ['input', 'change']) {
        field.addEventListener(type, () => log.push(type));
    }
    const engine = proseAreas(root);
    const body = card.querySelector('[data-pv-area] > div');
    const caret = (node, at = 0) => {
        body.focus();
        window.getSelection().collapse(node, at);
        doc.dispatchEvent(new window.Event('selectionchange'));
    };
    /** The event of a member's hand on the area, and what it writes. */
    const write = (type, into, words, init = {}) => {
        body.focus();
        body.dispatchEvent(new window.Event(type, { bubbles: true, cancelable: true, ...init }));
        into.append(words);
        areaChanged();
    };
    const key = (name, init = {}) => body.dispatchEvent(new window.KeyboardEvent('keydown', { key: name, bubbles: true, ...init }));
    const leave = () => body.blur();
    const pressed = () => [...card.querySelectorAll('[data-pv-cmd]')].filter((b) => b.getAttribute('aria-pressed') === 'true').map((b) => b.dataset.pvCmd);

    return { card, field, engine, body, caret, write, key, leave, pressed };
}

beforeEach(() => {
    log = [];
});

for (const simple of [true, false]) {
    for (const text of [TEXT, LOOSE]) {
        test(`what the engine tidies by itself is no writing (${simple ? 'a simple text' : 'a formatted text'}, ${text === LOOSE ? 'blank paragraphs' : 'none'})`, async () => {
            const a = area({ simple, text });
            await later();
            for (let i = 0; i < 2; i++) {
                a.body.focus();
                a.body.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true }));
                a.key('ArrowDown');
                a.key('c', { ctrlKey: true });
                a.key('Tab');
                await later();
                a.leave();
                a.engine.flush();
                // a redraw empties a field whose value is no attribute of the server's
                a.field.value = '';
            }
            a.engine.flush();
            a.engine.destroy();
            assert.deepEqual(log, []);
        });
    }

    test(`the first edit of a text the engine has tidied is sent, once (${simple ? 'a simple text' : 'a formatted text'})`, async () => {
        const a = area({ simple, text: LOOSE });
        await later();
        a.write('beforeinput', a.body.firstChild, ' thêm');
        a.leave();
        assert.deepEqual(log, ['input', 'change']);
        assert.match(a.field.value, /^<p>Một thêm<\/p><p>&nbsp;(<br>)?<\/p>/);
        // what the engine tidies of it afterwards is no second one
        await later();
        a.body.append(Object.assign(doc.createElement('p'), { innerHTML: '&nbsp;' }));
        a.write('beforeinput', a.body.firstChild, '!');
        a.leave();
        assert.deepEqual(log, ['input', 'change', 'input', 'change']);
        await later();
        a.engine.flush();
        assert.equal(log.length, 4);
        a.engine.destroy();
    });

    test(`an area nobody wrote in says nothing, shown, clicked in and out, or hidden (${simple ? 'a simple text' : 'a formatted text'})`, () => {
        const a = area({ simple });
        a.body.focus();
        a.body.dispatchEvent(new window.FocusEvent('focusout', { bubbles: true }));
        a.engine.flush();
        a.engine.destroy();
        assert.deepEqual(log, []);
        assert.equal(a.field.value, TEXT);
    });
}

test('a written text is sent once, and one written back to what it was is the stored text again', () => {
    const a = area();
    const was = a.body.innerHTML;
    a.body.querySelector('li').append(' thêm');
    a.engine.flush();
    assert.deepEqual(log, ['input', 'change']);
    assert.match(a.field.value, /<li>a thêm<\/li>/);
    a.body.innerHTML = was;
    a.engine.flush();
    assert.equal(a.field.value, TEXT);
    // the server's own spelling of what was sent is no change, and leaves the area as it is
    const li = a.body.querySelector('li');
    a.field.value = a.card.dataset.pvNow = was;
    a.engine.sync();
    a.engine.flush();
    assert.equal(log.length, 4);
    assert.equal(a.body.querySelector('li'), li);
    // another text is shown
    a.field.value = a.card.dataset.pvNow = '<p>Khác</p>';
    a.engine.sync();
    a.engine.flush();
    assert.equal(a.body.innerHTML, '<p>Khác</p>');
    assert.equal(log.length, 4);
});

test('the bar says what the caret stands in', () => {
    const a = area();
    assert.deepEqual([...a.card.querySelectorAll('[aria-pressed]')].length, 3);
    assert.deepEqual(a.pressed(), []);
    a.caret(a.body.querySelector('li').firstChild);
    assert.deepEqual(a.pressed(), ['ul']);
    a.caret(a.body.querySelector('strong').firstChild, 1);
    assert.deepEqual(a.pressed(), ['bold']);
    a.caret(a.body.querySelector('p').firstChild);
    assert.deepEqual(a.pressed(), []);
    a.engine.destroy();
});

test('an address taken out of a link leaves its words, one changed changes the link', () => {
    const a = area();
    const asked = [];
    const answer = (url) => (window.prompt = (words, now) => (asked.push(now), url));
    a.caret(a.body.querySelector('a').firstChild, 2);
    answer('https://x.vn/moi');
    a.card.querySelector('[data-pv-cmd="link"]').click();
    assert.equal(a.body.querySelector('a').getAttribute('href'), 'https://x.vn/moi');
    answer('');
    a.card.querySelector('[data-pv-cmd="link"]').click();
    assert.deepEqual(asked, ['/x?a=1&b=2', 'https://x.vn/moi']);
    assert.equal(a.body.querySelector('a'), null);
    assert.match(a.field.value, /<p>liên kết <strong>đậm<\/strong><\/p>/);
    a.engine.destroy();
});

test('an edit made before the engine has tidied the text is sent, by whatever hand', async () => {
    const hands = {
        typed: (a) => a.write('beforeinput', a.body.firstChild, ' x'),
        composed: (a) => a.write('compositionstart', a.body.firstChild, ' ố'),
        pasted: (a) => a.write('paste', a.body.firstChild, ' x'),
        dropped: (a) => a.write('drop', a.body.firstChild, ' x'),
        cut: (a) => (a.write('cut', a.body.firstChild, ''), a.body.firstChild.replaceChildren('Mộ'), areaChanged()),
        // the engine answers Enter itself: a blank paragraph more, and no word
        'a blank line': (a) => (a.body.focus(), a.key('Enter'), a.body.append(doc.createElement('p')), areaChanged()),
        'a space': (a) => a.write('beforeinput', a.body.firstChild, ' '),
        'a bar button': (a) => (a.caret(a.body.firstChild.firstChild), a.card.querySelector('[data-pv-cmd="bold"]').click(), a.body.firstChild.append('x')),
        // no event of the area's own: a table's handle, a browser's add-on
        'something else': (a) => (a.body.firstChild.append(' x'), areaChanged()),
        'something else, no word': (a) => (a.body.append(doc.createElement('p')), areaChanged()),
    };
    for (const [name, hand] of Object.entries(hands)) {
        const a = area({ text: LOOSE });
        a.body.focus();
        hand(a);
        await later();
        a.leave();
        a.engine.flush();
        assert.equal(log.filter((type) => type === 'change').length, 1, name);
        assert.notEqual(a.field.value, LOOSE, name);
        a.engine.destroy();
    }
});

test('nothing of an area of the panel says the text is ready before the area is left', async () => {
    const a = area({ text: LOOSE });
    let heard = 0;
    a.card.parentElement.addEventListener('change', () => heard++);
    a.write('beforeinput', a.body.firstChild, ' x');
    a.write('beforeinput', a.body.firstChild, 'y');
    await later();
    assert.equal(heard, 0);
    a.leave();
    assert.equal(heard, 1);
    assert.match(a.field.value, /^<p>Một xy</);
    a.engine.destroy();
});

test('a text the server changed is shown in an area only clicked in, and never sent back', async () => {
    const a = area({ text: LOOSE });
    await later();
    a.body.focus();
    a.field.value = a.card.dataset.pvNow = '<p>Trước đó</p><p>\u00a0</p>';
    a.engine.sync();
    await later();
    assert.match(a.body.textContent, /^Trước đó/);
    a.leave();
    a.engine.flush();
    assert.deepEqual(log, []);
    // one being written in keeps its own words
    a.write('beforeinput', a.body.firstChild, ' và nay');
    a.field.value = a.card.dataset.pvNow = '<p>Khác</p>';
    a.engine.sync();
    assert.match(a.body.textContent, /và nay/);
    a.leave();
    assert.match(a.field.value, /và nay/);
    a.engine.destroy();
});

test('the answer to an earlier request never takes the place of newer words', async () => {
    const a = area({ text: LOOSE });
    await later();
    a.write('beforeinput', a.body.firstChild, ' hai');
    const first = a.field.value;
    a.write('beforeinput', a.body.firstChild, ' ba');
    a.card.dataset.pvNow = first;
    a.engine.sync();
    a.leave();
    assert.match(a.body.textContent, /^Một hai ba/);
    assert.match(a.field.value, /^<p>Một hai ba</);
    // the answer to the last one is the text itself
    a.card.dataset.pvNow = a.field.value;
    a.engine.sync();
    a.engine.flush();
    assert.match(a.body.textContent, /^Một hai ba/);
    assert.equal(log.filter((type) => type === 'change').length, 1);
    a.engine.destroy();
});

test('an area shows its words until the engine starts, then once', () => {
    const a = area();
    a.engine.destroy();
    const host = a.card.querySelector('[data-pv-area]');
    host.innerHTML = '<div>Một Hai</div>';
    const engine = proseAreas(a.card.parentElement);
    assert.equal(host.querySelectorAll('div').length, 1);
    assert.equal(host.querySelector('div').textContent, a.body.textContent);
    engine.destroy();
});

// The row that takes a link's address and the line under the text, as text-foot.blade.php prints them.
const FOOT = '<div data-pv-link hidden><input data-pv-url><button type="button" data-pv-link-ok></button><button type="button" data-pv-link-no></button><p id="bad" data-pv-link-bad hidden></p></div>'
    + '<div id="line" data-pv-line><span data-pv-say="enter"></span><span data-pv-say="more" hidden></span><span data-pv-say="chosen" hidden></span></div>';

/** A card with a link row, the address typed in it, and what the page around it hears. */
function linked(text = '<p>Một hai</p><p>ba <a href="https://x.vn/cu">bốn</a></p>') {
    const first = area({ text });
    first.engine.destroy();
    const { card, field } = first;
    card.insertAdjacentHTML('beforeend', FOOT);
    const root = card.parentElement;
    root.dataset.pvWords = JSON.stringify({ pick: 'Hãy chọn chữ' });
    window.prompt = () => assert.fail('the browser\'s own box');
    const heard = [];
    for (const type of ['input', 'change', 'keydown']) {
        root.addEventListener(type, (e) => e.target !== field && heard.push(e.key ?? type));
    }
    const toasts = [];
    const onToast = (e) => toasts.push(e.detail.text);
    doc.addEventListener('bs-toast', onToast);
    const engine = proseAreas(root);
    const body = card.querySelector('[data-pv-area] > div');
    const $ = (name) => card.querySelector(`[data-pv-${name}]`);
    const [row, url] = [$('link'), $('url')];
    const choose = (node, from, to) => {
        body.focus();
        window.getSelection().setBaseAndExtent(node, from, node, to);
        doc.dispatchEvent(new window.Event('selectionchange'));
    };
    const press = (name, init = {}, on = doc.activeElement) => {
        const e = new window.KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true, ...init });
        on.dispatchEvent(e);

        return e;
    };
    const type = (address) => {
        url.value = address;
        url.dispatchEvent(new window.Event('input', { bubbles: true }));
    };
    const says = () => [...card.querySelectorAll('[data-pv-say]')].filter((l) => !l.hidden).map((l) => l.dataset.pvSay).join();
    const end = () => (engine.destroy(), doc.removeEventListener('bs-toast', onToast));
    log = [];

    return { card, field, engine, body, row, url, choose, press, type, says, heard, toasts, end, $ };
}

test('a link is put on the chosen words from the row under the text, by its button or by Enter', () => {
    for (const by of ['button', 'Enter']) {
        const a = linked();
        a.choose(a.body.querySelector('p').firstChild, 0, 3);
        const e = a.press('k', { ctrlKey: true });
        assert.equal(e.defaultPrevented, true);
        assert.equal(a.row.hidden, false);
        assert.equal(doc.activeElement, a.url);
        assert.equal(a.url.value, 'https://');
        assert.equal(a.$('cmd="link"').getAttribute('aria-pressed'), 'true');
        a.type('/lien-he');
        a.engine.flush();
        assert.deepEqual(log, [], 'nothing is written before the address is taken');
        by === 'Enter' ? a.press('Enter') : a.$('link-ok').click();
        assert.equal(a.row.hidden, true);
        assert.equal(doc.activeElement, a.body);
        assert.match(a.field.value, /^<p><a href="\/lien-he">Một<\/a> hai<\/p>/);
        assert.deepEqual(a.heard, [], 'the page around hears none of it');
        a.body.blur();
        assert.deepEqual(log, ['input', 'change']);
        a.end();
    }
});

test('Escape and «Huỷ» close the row, give the caret and the chosen words back, and change nothing', () => {
    for (const by of ['Escape', 'button', 'Escape in the text']) {
        const a = linked();
        a.choose(a.body.querySelector('p').firstChild, 4, 7);
        a.$('cmd="link"').click();
        a.type('https://y.vn');
        if (by === 'button') {
            a.$('link-no').click();
        } else {
            if (by !== 'Escape') {
                // back in the text by hand: the caret stays where it was put
                a.choose(a.body.querySelector('p').firstChild, 1, 1);
            }
            assert.equal(a.press('Escape').defaultPrevented, true);
        }
        assert.equal(a.row.hidden, true, by);
        assert.equal(doc.activeElement, a.body, by);
        const at = window.getSelection().getRangeAt(0);
        assert.deepEqual([at.startOffset, at.endOffset], by === 'Escape in the text' ? [1, 1] : [4, 7], by);
        assert.deepEqual(a.heard, [], by);
        // with the row closed the key is the builder's again
        a.press('Escape');
        assert.deepEqual(a.heard, ['Escape'], by);
        a.body.blur();
        a.engine.flush();
        assert.deepEqual(log, [], by);
        a.end();
    }
});

test('an address that cannot be used stays in the row with the reason, until it is changed', () => {
    const a = linked();
    a.choose(a.body.querySelector('p').firstChild, 0, 3);
    for (const bad of ['javascript:alert(1)', '//x.vn', 'x', 'https://', '']) {
        a.press('k', { ctrlKey: true });
        a.type(bad);
        a.press('Enter');
        assert.equal(a.row.hidden, false, bad);
        assert.equal(a.url.value, bad);
        assert.equal(a.$('link-bad').hidden, false, bad);
        assert.equal(a.url.getAttribute('aria-invalid'), 'true');
        assert.equal(a.url.getAttribute('aria-describedby'), 'bad');
        a.type('https://y.vn');
        assert.equal(a.$('link-bad').hidden, true);
        assert.equal(a.url.hasAttribute('aria-describedby'), false);
    }
    // Enter that ends a composed letter is no answer
    a.press('Enter', { isComposing: true });
    assert.equal(a.row.hidden, false);
    assert.equal(a.body.querySelectorAll('a').length, 1);
    a.end();
});

test('with no words chosen and the caret in no link the row stays shut and says what to do', () => {
    const a = linked();
    a.choose(a.body.querySelector('p').firstChild, 2, 2);
    a.$('cmd="link"').click();
    a.press('k', { metaKey: true });
    assert.equal(a.row.hidden, true);
    assert.deepEqual(a.toasts, ['Hãy chọn chữ', 'Hãy chọn chữ']);
    assert.deepEqual(log, []);
    a.end();
});

test('the caret in a link: its address is there to change, an emptied one takes the link away', () => {
    const a = linked();
    const old = a.body.querySelector('a');
    a.choose(old.firstChild, 2, 2);
    a.press('k', { ctrlKey: true });
    assert.equal(a.url.value, 'https://x.vn/cu');
    a.press('Enter');
    assert.equal(a.row.hidden, true, 'the same address again is no change');
    a.press('k', { ctrlKey: true });
    a.type('https://x.vn/moi');
    a.press('Enter');
    assert.equal(old.getAttribute('href'), 'https://x.vn/moi');
    a.press('k', { ctrlKey: true });
    a.type('');
    a.press('Enter');
    assert.equal(a.row.hidden, true);
    assert.equal(a.body.querySelector('a'), null);
    assert.match(a.field.value, /<p>ba bốn<\/p>$/);
    a.end();
});

test('going from the text to its link row is not leaving it; leaving from the row is', () => {
    const a = linked();
    a.body.focus();
    a.body.dispatchEvent(new window.Event('beforeinput', { bubbles: true }));
    a.body.querySelector('p').append(' x');
    areaChanged();
    a.choose(a.body.querySelector('p').firstChild, 0, 3);
    a.press('k', { ctrlKey: true });
    assert.deepEqual(log, ['input']);
    // a server text of before is held back all the while
    a.card.dataset.pvNow = '<p>Khác</p>';
    a.engine.sync();
    assert.match(a.body.textContent, /^Một hai x/);
    a.url.blur();
    assert.deepEqual(log, ['input', 'change']);
    assert.match(a.field.value, /^<p>Một hai x/);
    a.end();
});

test('a server text that takes the chosen words away closes the row', () => {
    const a = linked();
    a.choose(a.body.querySelector('p').firstChild, 0, 3);
    a.press('k', { ctrlKey: true });
    a.field.value = a.card.dataset.pvNow = '<p>Khác</p>';
    a.engine.sync();
    assert.equal(a.row.hidden, true);
    assert.equal(a.body.innerHTML, '<p>Khác</p>');
    a.body.blur();
    a.engine.flush();
    assert.deepEqual(log, []);
    a.end();
});

test('the line under the text says one thing: words chosen, else more below, else what Enter does', () => {
    const a = linked();
    const host = a.$('area');
    const box = { scrollHeight: 100, clientHeight: 100, scrollTop: 0 };
    for (const name of Object.keys(box)) {
        Object.defineProperty(host, name, { configurable: true, get: () => box[name] });
    }
    sized();
    assert.equal(a.says(), 'enter');
    assert.equal(a.body.getAttribute('aria-describedby'), 'line');
    assert.equal(a.$('line').closest('[aria-live], [role=status]'), null);
    box.scrollHeight = 300;
    sized();
    assert.equal(a.says(), 'more');
    assert.equal(host.hasAttribute('data-pv-more'), true);
    a.choose(a.body.querySelector('p').firstChild, 0, 3);
    assert.equal(a.says(), 'chosen');
    a.body.blur();
    assert.equal(a.says(), 'more');
    // the end of the text is reached
    box.scrollTop = 200;
    host.dispatchEvent(new window.Event('scroll'));
    assert.equal(a.says(), 'enter');
    assert.equal(host.hasAttribute('data-pv-more'), false);
    a.end();
});

// ── Which words are the newest: an area on a real form ──
// A stand-in for the Livewire form around the areas, keeping what matters here: what a field says goes into
// the form's state at once; one request at a time, the next one made up when the answer is in; an answer
// writes over the state only where the server's text is not the one it was sent; then the cards are drawn
// again (keyed by place and block id) and the areas follow, and only then do the hidden fields show the state.
const inside = (data, path) => path.split('.').reduce((v, key) => v?.[key], data);
const put = (data, path, value) => {
    const keys = path.split('.');
    keys.slice(0, -1).reduce((v, key) => v[key], data)[keys.at(-1)] = value;
};
const copy = (data) => JSON.parse(JSON.stringify(data));
const patch = (was, now, state) => {
    for (const key of Object.keys(now)) {
        if (JSON.stringify(was?.[key]) !== JSON.stringify(now[key])) {
            if ([was?.[key], now[key], state[key]].every((v) => v && typeof v === 'object')) {
                patch(was[key], now[key], state[key]);
            } else {
                state[key] = now[key];
            }
        }
    }
    Object.keys(was || {}).filter((key) => !(key in now)).reverse().forEach((key) => (Array.isArray(state) ? state.splice(Number(key), 1) : delete state[key]));
};

/**
 * @param {{texts?: string[], key?: string, send?: boolean, large?: boolean, prose?: string}} [how] the blocks'
 *   texts, what a block is known by (`id` on a page; `form_id` in a shared block and a category band, whose
 *   saved blocks have none), whether an area that is left is sent (the page builder's panel), whether «Soạn
 *   thảo» holds a second card for each text, and the text of a page that is one written text
 */
function form({ texts = ['<p>goc</p>'], key: known = 'id', send = true, large = false, prose } = {}) {
    doc.body.innerHTML = `<div id="form" wire:id="f"><div id="panel"></div>${large ? '<div id="large"></div>' : ''}</div>`;
    const el = doc.getElementById('form');
    const state = {
        locale: 'vi',
        blocks: prose === undefined ? texts.map((html, i) => ({ [known]: `b${i}`, type: 'about', props: { html } })) : [],
        ...(known === 'id' ? { prose: prose !== undefined, bodyHtml: prose ?? '', proseId: '' } : {}),
    };
    const component = { id: 'f', el, canonical: copy(state) };
    const hooks = [];
    window.Livewire = { interceptMessage: (fn) => hooks.push(fn) };
    component.$wire = el.$wire = {
        $get: (path) => inside(state, path),
        $set: (path, value) => put(state, path, value),
    };
    const running = {};
    let flying = null;
    let waiting = false;
    const pathOf = (card) => card.querySelector('[data-pv-sync]').getAttribute('wire:model');
    const commit = () => {
        if (flying) {
            waiting = true;

            return;
        }
        flying = { sent: copy(state), success: null };
        hooks.forEach((fn) => fn({ message: { component }, onSuccess: (cb) => (flying.success = cb) }));
    };
    const draw = (data) => {
        // a card for each text; a page that is one written text has the one
        const cards = data.prose
            ? [{ i: 0, key: 'body', path: 'bodyHtml', html: data.bodyHtml }]
            : data.blocks.map((block, i) => ({ i, key: `${i}-${block[known]}`, path: `blocks.${i}.props.html`, html: block.props.html })).filter(({ html }) => html !== undefined);
        for (const view of el.querySelectorAll('#panel, #large')) {
            cards.forEach(({ i, key, path, html }, n) => {
                let card = view.children[n];
                if (card?.dataset.key !== key) {
                    const fresh = doc.createElement('div');
                    fresh.innerHTML = `<div data-pv-area></div><input type="hidden" data-pv-sync wire:model="${path}">`;
                    fresh.dataset.key = key;
                    fresh.setAttribute(view.id === 'large' ? 'data-pv-card' : 'data-tx-card', '');
                    fresh.dataset.pvI = i;
                    if (send && view.id === 'panel') {
                        fresh.dataset.pvSend = '';
                    }
                    const field = fresh.querySelector('[data-pv-sync]');
                    field.addEventListener('input', () => put(state, pathOf(fresh), field.value));
                    card ? card.replaceWith(fresh) : view.append(fresh);
                    card = fresh;
                }
                card.dataset.pvNow = html;
            });
            [...view.children].slice(cards.length).forEach((card) => card.remove());
        }
    };
    const fields = () => el.querySelectorAll('[data-pv-sync]').forEach((field) => (field.value = inside(state, field.getAttribute('wire:model')) ?? ''));
    send && el.addEventListener('change', commit);
    draw(state);
    fields();

    const f = {
        state,
        el,
        commit,
        flying: () => flying !== null,
        /** The request on its way comes back; $change is what the server does to what it was sent. */
        answer(change = () => {}) {
            const { sent, success } = flying;
            const server = copy(sent);
            change(server);
            const on = {};
            success?.({ onSync: (fn) => (on.sync = fn), onMorphed: (fn) => (on.morphed = fn) });
            patch(sent, server, state);
            component.canonical = copy(server);
            on.sync?.();
            draw(server);
            Object.values(running).forEach((engine) => engine.sync());
            fields();
            on.morphed?.();
            flying = null;
            if (waiting) {
                waiting = false;
                commit();
            }
        },
        lost() {
            flying = null;
        },
        show(view = 'panel') {
            running[view] = proseAreas(doc.getElementById(view));
        },
        focus: (view = 'panel', i) => running[view].focus(i),
        hide(view = 'panel') {
            running[view].flush();
            running[view].destroy();
            delete running[view];
        },
        body: (i = 0, view = 'panel') => doc.getElementById(view).querySelector(`[data-pv-i="${i}"] [data-pv-area] > div`),
        /** The member writes $words at the end of the text, the area left unless $stay. */
        write(words, { i = 0, view = 'panel', stay = false } = {}) {
            const body = f.body(i, view);
            body.focus();
            body.dispatchEvent(new window.Event('beforeinput', { bubbles: true, cancelable: true }));
            (body.querySelector('p') || body.appendChild(doc.createElement('p'))).append(words);
            body.areaChanged();
            stay || body.blur();
        },
        text: (i = 0) => state.blocks[i].props.html,
        end() {
            Object.keys(running).forEach((view) => (running[view].destroy(), delete running[view]));
            delete window.Livewire;
        },
    };

    return f;
}

const shout = (server) => server.blocks.forEach((b) => (b.props.html = b.props.html.replace(/w\d/g, (w) => w.toUpperCase())));
const wordsIn = (html) => (html.toLowerCase().match(/w\d/g) || []).join(' ');

for (const [name, how, servers] of [
    ['the page builder', { send: true, key: 'id' }, [undefined, shout]],
    ['a shared block or a category band', { send: false, key: 'form_id' }, [undefined, shout]],
]) {
    test(`no word is lost in any order of writing, hiding, showing and answers (${name})`, () => {
        // every order of four steps: write and leave, write and stay, hide, show, an answer, a request lost, a save
        const steps = ['write', 'stay', 'hide', 'show', 'answer', 'lost', 'save'];
        let ran = 0;
        const failed = [];
        const run = (order, server) => {
            const f = form(how);
            const typed = [];
            let shown = true;
            f.show();
            const check = (where) => {
                const want = typed.join(' ');
                assert.equal(wordsIn(f.text()), want, `${where}: the form`);
                if (shown) {
                    assert.equal(wordsIn(f.body().innerHTML), want, `${where}: the area`);
                }
            };
            try {
                order.forEach((step, at) => {
                    if (step === 'write' || step === 'stay') {
                        typed.push(`w${typed.length + 1}`);
                        f.write(` ${typed.at(-1)}`, { stay: step === 'stay' });
                    } else if (step === 'hide') {
                        f.hide();
                        shown = false;
                    } else if (step === 'show') {
                        f.show();
                        shown = true;
                    } else if (step === 'save') {
                        f.commit();
                    } else {
                        if (!f.flying()) {
                            throw new Error('no such order');
                        }
                        step === 'answer' ? f.answer(server) : f.lost();
                    }
                    check(order.slice(0, at + 1).join(' '));
                });
                doc.activeElement.blur?.();
                f.commit();
                for (let n = 0; f.flying(); n++) {
                    assert.ok(n < 6, 'the requests come to an end');
                    f.answer(server);
                }
                check(`${order.join(' ')}, then all answered`);
                ran++;
            } catch (e) {
                if (e.message !== 'no such order') {
                    ran++;
                    failed.push(e.message.split('\n')[0]);
                }
            } finally {
                f.end();
            }
        };
        const walk = (order, shown) => {
            if (order.length === 4) {
                servers.forEach((server) => run(order, server));

                return;
            }
            for (const step of steps) {
                // a hidden area is only shown, saved or answered; one that shows is not shown again
                if (!(['write', 'stay', 'hide'].includes(step) && !shown) && !(step === 'show' && shown)) {
                    walk([...order, step], step === 'show' || (step !== 'hide' && shown));
                }
            }
        };
        walk(['write'], true);
        assert.ok(ran > 100, `${ran} orders`);
        assert.deepEqual(failed.slice(0, 5), [], `${failed.length} of ${ran}`);
    });
}


const plain = (html) => html.replace(/<[^>]+>/g, '');

test('a text changed on the server shows in an area nobody has written in since, there or away', () => {
    for (const how of [{ send: true, key: 'id' }, { send: false, key: 'form_id' }]) {
        const f = form(how);
        // a request that carries all there is, the server answering with $html
        const ask = (html) => {
            while (f.flying()) {
                f.answer();
            }
            f.commit();
            f.answer((server) => (server.blocks[0].props.html = html));
        };
        f.show();
        f.write(' w1');
        // «Hoàn tác», a version put back, a translation: the area on screen
        ask('<p>truoc</p>');
        assert.equal(f.body().textContent, 'truoc');
        // … and one whose block is not chosen now
        f.hide();
        ask('<p>ban cu</p>');
        f.show();
        assert.equal(f.body().textContent, 'ban cu');
        // back to the very text the area was last drawn with, which changes nothing in what is drawn
        f.write(' w2');
        ask('<p>ban cu</p>');
        assert.equal(f.body().textContent, 'ban cu');
        assert.equal(f.text(), '<p>ban cu</p>');
        f.end();
    }
});

test('a text taken out whole stays out when the area is hidden and shown before the answer', () => {
    const f = form();
    f.show();
    f.body().focus();
    f.body().dispatchEvent(new window.Event('beforeinput', { bubbles: true }));
    f.body().replaceChildren();
    f.body().areaChanged();
    f.body().blur();
    f.hide();
    f.show();
    assert.equal(f.body().textContent, '');
    f.answer();
    assert.equal(f.body().textContent, '');
    assert.equal(f.text(), '');
    f.end();
});

test('the large editor and the panel each start from what was last written in the other, a lost request between them', () => {
    const f = form({ large: true });
    f.show();
    f.write(' w1');
    f.lost();
    f.hide();
    f.show('large');
    assert.equal(wordsIn(f.body(0, 'large').innerHTML), 'w1');
    f.write(' w2', { view: 'large' });
    f.hide('large');
    f.show();
    assert.equal(wordsIn(f.body().innerHTML), 'w1 w2');
    f.commit();
    f.answer(shout);
    assert.equal(f.body().textContent, 'goc W1 W2', 'the answer that has every word is the text');
    f.end();
});

test('from the panel to the large editor and back the caret stays where it was, in that text only', () => {
    window.Element.prototype.scrollIntoView ??= () => {};
    const f = form({ large: true, texts: ['<p>Một hai</p><ul><li>ba <strong>bốn</strong> năm</li></ul><p>sáu</p>', '<p>khác</p>'] });
    const at = (node, offset) => {
        window.getSelection().collapse(node, offset);
        doc.dispatchEvent(new window.Event('selectionchange'));
    };
    const caret = () => {
        const r = window.getSelection().getRangeAt(0);

        return [r.startContainer.textContent, r.startOffset, r.collapsed];
    };
    f.show();
    f.body().focus();
    at(f.body().querySelector('strong').firstChild, 2);
    f.body().blur();
    f.show('large');
    f.focus('large', 0);
    assert.ok(f.body(0, 'large').contains(window.getSelection().anchorNode));
    assert.deepEqual(caret(), ['bốn', 2, true]);
    // moved on in the large one, and back
    at(f.body(0, 'large').lastChild.firstChild, 3);
    f.body(0, 'large').blur();
    f.focus();
    assert.ok(f.body().contains(window.getSelection().anchorNode));
    assert.deepEqual(caret(), ['sáu', 3, true]);
    // another text is not given this one's place
    f.body().blur();
    window.getSelection().removeAllRanges();
    f.focus('large', 1);
    assert.equal(window.getSelection().anchorNode, f.body(1, 'large'));
    // nor is the same field once the line says something else
    f.body(0, 'large').lastChild.textContent = 'bảy tám';
    f.focus('large', 0);
    assert.equal(window.getSelection().anchorNode, f.body(0, 'large'));
    f.end();
});

test('a place beside a break stays on its side, and the marks the engine keeps in the text do not count', () => {
    window.Element.prototype.scrollIntoView ??= () => {};
    const f = form({ large: true, texts: ['<p>sáu<br>bảy<br><br>tám</p>'] });
    f.show();
    f.show('large');
    const [here, there] = ['panel', 'large'].map((view) => f.body(0, view).querySelector('p'));
    here.firstChild.data = 'sá\uFEFFu';
    const leave = (node, offset) => {
        f.body().focus();
        window.getSelection().collapse(node, offset);
        doc.dispatchEvent(new window.Event('selectionchange'));
        f.body().blur();
        f.focus('large', 0);
        const r = window.getSelection().getRangeAt(0);
        f.body(0, 'large').blur();
        f.focus();
        f.body().blur();

        return [r.startContainer, r.startOffset];
    };
    assert.deepEqual(leave(here.firstChild, 4), [there.firstChild, 3]);
    assert.deepEqual(leave(here.childNodes[2], 0), [there.childNodes[2], 0]);
    assert.deepEqual(leave(here, 4), [there, 4]);
    assert.deepEqual(leave(here.lastChild, 3), [there.lastChild, 3]);
    // everything chosen is no place in a line: the one before it is not gone back to
    f.body().focus();
    window.getSelection().selectAllChildren(f.body());
    doc.dispatchEvent(new window.Event('selectionchange'));
    f.body().blur();
    f.focus('large', 0);
    assert.equal(window.getSelection().anchorNode, f.body(0, 'large'));
    f.end();
});

test('words an earlier answer wrote over are put back and sent, though the area is not on screen', () => {
    const f = form();
    f.show();
    f.write(' w1');
    f.write(' w2');
    f.hide();
    f.answer(shout);
    assert.equal(plain(f.text()), 'goc w1 w2');
    assert.ok(f.flying(), 'they are on their way');
    f.answer();
    f.show();
    assert.equal(f.body().textContent, 'goc w1 w2');
    assert.equal(f.flying(), false);
    f.end();
});

test('words written while a request moves the blocks stay with their block, and never land in another', () => {
    for (const key of ['id', 'form_id']) {
        for (const stay of [true, false]) {
            const f = form({ texts: ['<p>mot</p>', '<p>hai</p>'], key, send: false });
            f.show();
            f.commit();
            f.write(' w1', { stay });
            f.answer((server) => server.blocks.reverse());
            doc.activeElement.blur?.();
            f.commit();
            f.answer();
            assert.deepEqual([0, 1].map((i) => plain(f.text(i))), ['hai', 'mot w1'], `${key}, stay ${stay}`);
            assert.deepEqual([0, 1].map((i) => f.body(i).textContent), ['hai', 'mot w1'], `${key}, stay ${stay}`);
            f.end();
        }
        // a block taken away takes its words with it
        const f = form({ texts: ['<p>mot</p>', '<p>hai</p>'], key, send: false });
        f.show();
        f.commit();
        f.write(' w1');
        f.answer((server) => server.blocks.shift());
        assert.equal(f.state.blocks.length, 1);
        assert.equal(plain(f.text()), 'hai');
        assert.equal(f.body().textContent, 'hai');
        f.end();
    }
});

// Every change of the list while words are typed: the request is on its way, the words come after it.
// `now` is where the block written in (at 1, between two others) stands afterwards, null when it is gone.
const made = (n, html, key) => ({ [key]: `new${n}`, type: 'about', props: { html } });
const CHANGES = {
    'a block added above': [(b, key, same) => b.splice(0, 0, made(1, same, key)), 2],
    'a block added below': [(b, key, same) => b.splice(2, 0, made(1, same, key)), 1],
    'a block pasted at the end': [(b, key, same) => b.push(made(1, same, key)), 1],
    'the block copied': [(b, key) => b.splice(2, 0, made(1, b[1].props.html, key)), 1],
    'the block above copied': [(b, key) => b.splice(1, 0, made(1, b[0].props.html, key)), 2],
    'the block moved down': [(b) => b.push(...b.splice(1, 1)), 2],
    'the block moved up': [(b) => b.unshift(...b.splice(1, 1)), 0],
    'the list turned round, twice the same change': [(b) => b.reverse(), 1],
    'the block above dragged to the end': [(b) => b.push(b.shift()), 0],
    'the block above deleted': [(b) => b.shift(), 0],
    'the block below deleted': [(b) => b.pop(), 1],
    'both others deleted': [(b) => (b.pop(), b.shift()), 0],
    'the block itself deleted': [(b) => b.splice(1, 1), null],
    'a deleted block put back above, with an earlier text (undo, redo)': [(b, key, same) => (b.unshift(made(1, same, key)), (b[2].props.html = '<p>truoc</p>')), 2],
    'a shared block put in above': [(b, key) => b.unshift({ [key]: 'ref', type: 'reusable_ref', props: { block: 'x' } }), 2],
    'a shared block above let go into two': [(b, key, same) => b.splice(0, 1, made(1, same, key), made(2, same, key)), 2],
    'a group of a template put in above': [(b, key, same) => b.unshift(made(1, same, key), made(2, same, key)), 3],
    'a whole template in place of the blocks': [(b, key, same) => b.splice(0, 3, made(1, same, key), made(2, same, key), made(3, same, key)), null],
};
for (const key of ['id', 'form_id']) {
    for (const [what, [change, now]] of Object.entries(CHANGES)) {
        test(`words typed before the answer stay in their block: ${what} (${key === 'id' ? 'the page builder' : 'a shared block or a category band'})`, () => {
            for (const texts of [['', '', ''], ['<p>x</p>', '<p>x</p>', '<p>x</p>'], ['<p>mot</p>', '<p>hai</p>', '<p>ba</p>']]) {
                for (const stay of [true, false]) {
                    for (const respell of [false, true]) {
                        const where = `${JSON.stringify(texts)}, ${stay ? 'still written in' : 'left'}${respell ? ', spelt by the server' : ''}`;
                        const f = form({ texts, key, send: false });
                        const same = texts[0];
                        let want;
                        f.show();
                        f.commit();
                        f.write('w1', { i: 1, stay });
                        f.answer((server) => {
                            change(server.blocks, key, same);
                            respell && server.blocks.forEach((b) => b.props.html && (b.props.html = b.props.html.replace('<p>', '<p >')));
                            want = server.blocks.map((b, i) => (b.props.html === undefined ? undefined : i === now ? `${plain(texts[1])}w1` : plain(b.props.html)));
                        });
                        const read = (get) => want.map((text, i) => (text === undefined ? undefined : get(i)));
                        const check = (when) => {
                            assert.deepEqual(f.state.blocks.map((b) => (b.props.html === undefined ? undefined : plain(b.props.html))), want, `${where}, ${when}: the form`);
                            assert.deepEqual(read((i) => f.body(i).textContent), want, `${where}, ${when}: the areas`);
                        };
                        check('answered');
                        doc.activeElement.blur?.();
                        f.commit();
                        f.answer();
                        check('sent and answered');
                        f.end();
                    }
                }
            }
        });
    }
}

test('another language put in place of the blocks takes no words typed in the one before', () => {
    for (const key of ['id', 'form_id']) {
        const f = form({ texts: ['', ''], key, send: false });
        f.show();
        f.commit();
        f.write('w1', { i: 1 });
        f.answer((server) => (server.locale = 'en'));
        assert.deepEqual([f.text(0), f.text(1)], ['', '']);
        assert.deepEqual([f.body(0).textContent, f.body(1).textContent], ['', '']);
        f.end();
    }
});

test('a page of one written text that becomes blocks keeps the words typed meanwhile, in the block of that text', () => {
    // what is added above or below it, with the same text or none, and its own block spelt the same or not
    for (const doc0 of ['<p>doc</p>', '']) {
        for (const at of [0, 1]) {
            for (const stay of [true, false]) {
                const f = form({ prose: doc0, send: false });
                f.show();
                f.commit();
                f.write(' w1', { stay });
                f.answer((server) => {
                    server.blocks = [{ id: 'text', type: 'richtext_html', props: { html: doc0 } }];
                    server.blocks.splice(at, 0, { id: 'new', type: 'richtext_html', props: { html: doc0 } });
                    Object.assign(server, { prose: false, bodyHtml: '', proseId: 'text' });
                });
                const want = at === 0 ? [plain(doc0), `${plain(doc0)} w1`] : [`${plain(doc0)} w1`, plain(doc0)];
                assert.deepEqual([0, 1].map((i) => plain(f.text(i))), want);
                assert.deepEqual([0, 1].map((i) => f.body(i).textContent), want);
                assert.equal(f.state.bodyHtml, '', 'nothing is left where no area shows it');
                f.end();
            }
        }
    }
    // a text that no block took leaves nothing behind either
    const f = form({ prose: '', send: false });
    f.show();
    f.commit();
    f.write('w1');
    f.answer((server) => Object.assign(server, { prose: false, bodyHtml: '', proseId: '', blocks: [{ id: 'new', type: 'about', props: { html: '' } }] }));
    assert.deepEqual([f.state.bodyHtml, f.text(0)], ['', '']);
    f.end();
});

test('blocks that become one written text keep the words typed meanwhile in the text that stays, and only those', () => {
    for (const texts of [['<p>doc</p>', '<p>doc</p>'], ['', ''], ['<p>mot</p>', '<p>hai</p>']]) {
        for (const written of [0, 1]) {
            for (const stay of [true, false]) {
                const f = form({ texts, send: false });
                // the form's own frame of the written body, which starts with this answer
                f.el.insertAdjacentHTML('beforeend', '<textarea data-rich-editor data-rich-target="bodyHtml"></textarea>');
                const frame = f.el.querySelector('textarea');
                f.show();
                f.commit();
                f.write('w1', { i: written, stay });
                f.answer((server) => Object.assign(server, { blocks: [], prose: true, bodyHtml: texts[1], proseId: 'b1' }));
                const want = plain(texts[1]) + (written === 1 ? 'w1' : '');
                assert.equal(plain(f.state.bodyHtml), want);
                assert.equal(f.body().textContent, want);
                assert.equal(f.state.blocks.length, 0);
                assert.equal(plain(frame.value), written === 1 ? want : '', 'only words the answer did not have are told');
                f.end();
            }
        }
    }
});

test('another language in the same form keeps its own text', () => {
    const f = form({ send: false });
    f.show();
    f.commit();
    f.write(' w1');
    f.answer((server) => {
        server.locale = 'en';
        server.blocks[0].props.html = '<p>English</p>';
    });
    assert.equal(f.text(), '<p>English</p>');
    assert.equal(f.body().textContent, 'English');
    f.end();
});

test('Escape pressed to take back a letter being composed closes no row of the area', () => {
    for (const init of [{ isComposing: true }, { keyCode: 229 }]) {
        const a = linked();
        a.choose(a.body.querySelector('p').firstChild, 0, 3);
        a.press('k', { ctrlKey: true });
        assert.equal(a.press('Escape', init).defaultPrevented, false);
        assert.equal(a.row.hidden, false);
        a.body.focus();
        a.press('Escape', init);
        assert.equal(a.row.hidden, false);
        a.end();
    }
});
