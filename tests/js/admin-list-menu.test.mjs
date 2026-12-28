// The row menus of the posts and pages list built in the browser (resources/js/admin-list-menu.js)
// without a browser: a word put into a part comes out exactly as Blade writes it there (HTML text or
// attribute, a JavaScript string, the JSON text of a JSON.parse('…')), the parts land where the panel
// marks them, a row's menu is built once from the list's kit, and the ⋮ and the status pill keep the
// state and handlers each row wrote out in full before.
// `node --test tests/js/admin-list-menu.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/content/posts' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.getComputedStyle = dom.window.getComputedStyle.bind(dom.window);

const lm = await import('../../resources/js/admin-list-menu.js');

// Blade's own output: `markup` is the template below drawn with ListMenuKit::slot(0) for the word,
// each `expected` the same template drawn with the word itself (Blade::render, Laravel 13):
// <a title="{{ $s }}" x-on:click="go({{ Js::from($s) }})" x-data="{ v: {{ Js::from([$s]) }} }">{{ $s }}</a>
const BLADE = {
    "markup": "<a title=\"\ue0000/\ue001\" x-on:click=\"go('\ue0000\\/\ue001')\" x-data=\"{ v: JSON.parse('[\\u0022\ue0000\\\\\\/\ue001\\u0022]') }\">\ue0000/\ue001</a>",
    "cases": [
        {
            "word": "B\u00e0i \"b\u00e1o\" c\u1ee7a O'Neil & Co <b>\u0111\u1eadm</b> \\ / \u1edf H\u00e0 N\u1ed9i \ud83d\ude00",
            "expected": "<a title=\"B\u00e0i &quot;b\u00e1o&quot; c\u1ee7a O&#039;Neil &amp; Co &lt;b&gt;\u0111\u1eadm&lt;/b&gt; \\ / \u1edf H\u00e0 N\u1ed9i \ud83d\ude00\" x-on:click=\"go('B\u00e0i \\u0022b\u00e1o\\u0022 c\u1ee7a O\\u0027Neil \\u0026 Co \\u003Cb\\u003E\u0111\u1eadm\\u003C\\/b\\u003E \\\\ \\/ \u1edf H\u00e0 N\u1ed9i \ud83d\ude00')\" x-data=\"{ v: JSON.parse('[\\u0022B\u00e0i \\\\u0022b\u00e1o\\\\u0022 c\u1ee7a O\\\\u0027Neil \\\\u0026 Co \\\\u003Cb\\\\u003E\u0111\u1eadm\\\\u003C\\\\\\/b\\\\u003E \\\\\\\\ \\\\\\/ \u1edf H\u00e0 N\u1ed9i \ud83d\ude00\\u0022]') }\">B\u00e0i &quot;b\u00e1o&quot; c\u1ee7a O&#039;Neil &amp; Co &lt;b&gt;\u0111\u1eadm&lt;/b&gt; \\ / \u1edf H\u00e0 N\u1ed9i \ud83d\ude00</a>"
        },
        {
            "word": "</script><!-- x -->",
            "expected": "<a title=\"&lt;/script&gt;&lt;!-- x --&gt;\" x-on:click=\"go('\\u003C\\/script\\u003E\\u003C!-- x --\\u003E')\" x-data=\"{ v: JSON.parse('[\\u0022\\\\u003C\\\\\\/script\\\\u003E\\\\u003C!-- x --\\\\u003E\\u0022]') }\">&lt;/script&gt;&lt;!-- x --&gt;</a>"
        },
        {
            "word": "a\nb\tc\r\u0001\u001f\u2028\u2029",
            "expected": "<a title=\"a\nb\tc\r\u0001\u001f\u2028\u2029\" x-on:click=\"go('a\\nb\\tc\\r\\u0001\\u001f\\u2028\\u2029')\" x-data=\"{ v: JSON.parse('[\\u0022a\\\\nb\\\\tc\\\\r\\\\u0001\\\\u001f\\\\u2028\\\\u2029\\u0022]') }\">a\nb\tc\r\u0001\u001f\u2028\u2029</a>"
        },
        {
            "word": ":name :Noun",
            "expected": "<a title=\":name :Noun\" x-on:click=\"go(':name :Noun')\" x-data=\"{ v: JSON.parse('[\\u0022:name :Noun\\u0022]') }\">:name :Noun</a>"
        },
        {
            "word": "Ti\u1ebfng Vi\u1ec7t c\u00f3 d\u1ea5u \u1ef7 \u1eef",
            "expected": "<a title=\"Ti\u1ebfng Vi\u1ec7t c\u00f3 d\u1ea5u \u1ef7 \u1eef\" x-on:click=\"go('Ti\u1ebfng Vi\u1ec7t c\u00f3 d\u1ea5u \u1ef7 \u1eef')\" x-data=\"{ v: JSON.parse('[\\u0022Ti\u1ebfng Vi\u1ec7t c\u00f3 d\u1ea5u \u1ef7 \u1eef\\u0022]') }\">Ti\u1ebfng Vi\u1ec7t c\u00f3 d\u1ea5u \u1ef7 \u1eef</a>"
        },
        {
            "word": "\ue0000/\ue001",
            "expected": "<a title=\"\ue0000/\ue001\" x-on:click=\"go('\ue0000\\/\ue001')\" x-data=\"{ v: JSON.parse('[\\u0022\ue0000\\\\\\/\ue001\\u0022]') }\">\ue0000/\ue001</a>"
        }
    ]
};

test('a word put into a part is written as Blade writes it in each place', () => {
    for (const { word, expected } of BLADE.cases) {
        assert.equal(lm.fill(BLADE.markup, [word]), expected, JSON.stringify(word));
    }
});

test('a word that looks like a slot is put in once, not read again', () => {
    const word = '1/';
    assert.equal(lm.fill('<i>0/ 1/</i>', [word, 'b']), `<i>${word} b</i>`);
});

test('an empty or missing word leaves nothing', () => {
    assert.equal(lm.fill('<i>[0/][1/]</i>', [null]), '<i>[][]</i>');
});

test('the parts land where the panel marks them, in the row\'s order', () => {
    const panel = '<div role="menu"><div class="list-mh">0/</div><!--lm--><button class="list-mx">Đóng</button></div>';
    assert.equal(
        lm.assemble(panel, ['<a>1 0/</a>', '<a>2</a>'], ['A & B']),
        '<div role="menu"><div class="list-mh">A &amp; B</div><a>1 A &amp; B</a><a>2</a><button class="list-mx">Đóng</button></div>',
    );
});

test('a row\'s menu is built once from its own list\'s kit', () => {
    document.body.innerHTML = `
        <div wire:id="other"><template data-lm-kit="entries"><template data-lmp="p"><b>wrong kit</b></template></template></div>
        <div wire:id="list">
            <div class="row"><template id="t" data-lm='["entries","p",["a","b"],{"0":"Bài <1>"}]'></template></div>
            <template data-lm-kit="entries"><template data-lmp="p"><div role="menu"><!--lm--></div></template><template data-lmp="a"><a title="0/">x</a></template><template data-lmp="b"><hr></template></template>
        </div>`;
    const tpl = document.getElementById('t');
    assert.equal(lm.build(tpl), true);
    const built = tpl.content.firstElementChild;
    assert.equal(built.outerHTML, '<div role="menu"><a title="Bài &lt;1&gt;">x</a><hr></div>');
    assert.equal(built.querySelector('a').getAttribute('title'), 'Bài <1>');
    tpl.setAttribute('data-lm', '["entries","p",[],{}]');
    assert.equal(lm.build(tpl), true);
    assert.equal(tpl.content.firstElementChild, built, 'built once');
    assert.equal(window.bsListMenu.build, lm.build);
});

/** An Alpine.data object with the magics its methods use. */
function alpine(data, refs) {
    const ticks = [];
    Object.assign(data, { $refs: refs, $nextTick: (fn) => ticks.push(fn) });
    return { data, flush: () => ticks.splice(0).forEach((fn) => fn()) };
}

function button(bottom) {
    const el = document.createElement('button');
    el.getBoundingClientRect = () => ({ bottom });
    return el;
}

test('the ⋮ opens up with little room below, as a sheet locks the page and gives it back on close', () => {
    document.body.innerHTML = '<button id="more"></button><div id="menu" style="--list-sheet: 1"></div>';
    const moved = [];
    window.bsMenu = { move: (menu, where) => moved.push([menu.id, where]) };
    const de = document.documentElement.style;
    de.overflow = 'auto';
    const { data: m, flush } = alpine(lm.listMore(), { more: document.getElementById('more'), menu: document.getElementById('menu') });
    assert.deepEqual([m.open, m.up, m.sheet, m.was], [false, false, false, '']);

    m.toggle(button(window.innerHeight - 299));
    assert.equal(m.open, true);
    assert.equal(m.up, true);
    flush();
    assert.equal(m.sheet, true);
    assert.equal(de.overflow, 'hidden');
    assert.deepEqual(moved, [['menu', 'first']]);

    m.close(true);
    assert.equal(m.open, false);
    assert.equal(m.sheet, false);
    assert.equal(de.overflow, 'auto');
    assert.equal(document.activeElement.id, 'more');

    m.toggle(button(window.innerHeight - 300));
    assert.equal(m.up, false);
    flush();
    m.close(false);
    assert.deepEqual([m.open, m.sheet, de.overflow], [false, false, 'auto']);
});

test('the ⋮ as a menu does not lock the page; a turn of the screen ends the sheet', () => {
    document.body.innerHTML = '<button id="more"></button><div id="menu"></div>';
    window.bsMenu = { move: () => {} };
    const de = document.documentElement.style;
    de.overflow = '';
    const { data: m, flush } = alpine(lm.listMore(), { more: document.getElementById('more'), menu: document.getElementById('menu') });
    m.toggle(button(0));
    flush();
    assert.deepEqual([m.open, m.sheet, de.overflow], [true, false, '']);

    m.lock(true);
    m.resized();
    assert.deepEqual([m.sheet, de.overflow], [false, '']);
    m.lock(true);
    m.destroy();
    assert.equal(m.sheet, false);
});

test('the status pill opens up with little room below and Esc closes it only when open', () => {
    document.body.innerHTML = '<button id="pill"></button><div id="menu"><a href="#">1</a></div>';
    const focused = [];
    const { data: p, flush } = alpine(lm.listPill(), { pill: document.getElementById('pill'), menu: document.getElementById('menu') });
    p.$focus = { within: (el) => ({ first: () => focused.push(el.id) }) };
    p.toggle(button(window.innerHeight - 279));
    assert.deepEqual([p.open, p.up], [true, true]);
    flush();
    assert.deepEqual(focused, ['menu']);

    let stopped = 0;
    const event = { stopPropagation: () => stopped++ };
    p.esc(event);
    assert.deepEqual([p.open, stopped, document.activeElement.id], [false, 1, 'pill']);
    p.esc(event);
    assert.equal(stopped, 1, 'a closed pill lets Esc through');

    p.toggle(button(window.innerHeight - 280));
    assert.equal(p.up, false);
});
