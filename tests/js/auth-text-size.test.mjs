// «Cỡ chữ» before sign-in (partials/text-size-script and partials/text-size, in the sign-in layout and on
// the MCP consent page): the head script and the control's markup are read from the Blade files and run in
// a DOM without a browser. Covers what storage may hold (only md, lg, xl or xxl as a string counts;
// anything else is md), the write that keeps the other bs-ui keys, the arrow keys, Esc and leaving the list.
// `node --test tests/js/auth-text-size.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const blade = ['text-size-script', 'text-size']
    .map((part) => readFileSync(new URL(`../../app/Modules/Admin/resources/views/partials/${part}.blade.php`, import.meta.url), 'utf8')).join('\n');
const script = blade.match(/<script>\s*(\(function \(\) \{\s*var ZOOM[\s\S]*?\}\)\(\);)\s*<\/script>/)?.[1];
assert.ok(script, 'the text-size head script is in the blade');

// The control as the Blade draws it: one radio per level, the first checked until the script marks
// the stored one.
const control = blade.match(/<div class="auth-fs">[\s\S]*?@endforeach\s*<\/div>\s*<\/div>/)?.[0];
assert.ok(control, 'the control is in the blade');
const option = control.match(/@foreach[^\n]*\n\s*([^\n]+)\n\s*@endforeach/)?.[1];
assert.ok(option, 'the radio line is in the blade');
const SIZES = ['md', 'lg', 'xl', 'xxl'];
const markup = control
    .replace(/@foreach[\s\S]*?@endforeach/, SIZES.map((size, i) => option
        .replaceAll('{{ $size }}', size)
        .replace(/\{\{ \$loop->first \? '(\w+)' : '([-\w]+)' \}\}/g, (_, yes, no) => (i === 0 ? yes : no))
        .replace(/\{\{ __\([^)]*\) \}\}/g, size)).join('\n'))
    .replace(/\{\{ __\([^)]*\) \}\}/g, 'Cỡ chữ');
assert.ok(!/\{\{|@/.test(markup), 'every Blade part of the control was filled in');

const ZOOM = { md: '1', lg: '1.15', xl: '1.3', xxl: '1.45' };

// A fresh page whose storage holds `stored` (a raw string) before the head script runs.
function page(stored) {
    const dom = new JSDOM(`<!doctype html><html><head></head><body><input id="email">${markup}<p id="out">x</p></body></html>`, { url: 'https://platform.test/login', runScripts: 'outside-only', pretendToBeVisual: true });
    const w = dom.window;
    if (stored !== undefined) {
        w.localStorage.setItem('bs-ui', stored);
    }
    w.eval(script);
    const $ = (sel) => w.document.querySelector(sel);
    const zoom = () => w.document.documentElement.style.getPropertyValue('--auth-zoom');
    const checked = () => Array.from(w.document.querySelectorAll('.auth-fs-opt')).filter((r) => r.getAttribute('aria-checked') === 'true').map((r) => r.dataset.size);
    const click = (el) => el.dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
    const key = (k) => {
        const e = new w.KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true });
        w.document.activeElement.dispatchEvent(e);

        return e;
    };
    const open = () => { click($('.auth-fs-btn')); };

    return { w, $, zoom, checked, click, key, open, prefs: () => JSON.parse(w.localStorage.getItem('bs-ui')) };
}

test('anything stored that is not md, lg, xl or xxl as a string reads as md', () => {
    const bad = [
        undefined,
        '{"fontSize":"__proto__"}',
        '{"fontSize":"constructor"}',
        '{"fontSize":"toString"}',
        '{"fontSize":5}',
        '{"fontSize":[]}',
        '{"fontSize":["lg"]}',
        '{"fontSize":{"lg":1}}',
        '{"fontSize":null}',
        '{"fontSize":"LG"}',
        '["lg"]',
        '5',
        '"lg"',
        'null',
        '{not json',
        '',
    ];
    for (const stored of bad) {
        const p = page(stored);
        assert.equal(p.zoom(), '1', String(stored));
        p.open();
        assert.deepEqual(p.checked(), ['md'], String(stored));
        assert.equal(p.w.document.activeElement.dataset.size, 'md', String(stored));
    }
});

test('a stored level zooms the card to its value and is the checked radio when the list opens', () => {
    for (const [level, value] of Object.entries(ZOOM)) {
        const p = page(JSON.stringify({ editorToolbar: 'full', fontSize: level }));
        assert.equal(p.zoom(), value, level);
        assert.equal(p.$('#auth-fs-pop').hidden, true);
        p.open();
        assert.equal(p.$('#auth-fs-pop').hidden, false);
        assert.equal(p.$('.auth-fs-btn').getAttribute('aria-expanded'), 'true');
        assert.deepEqual(p.checked(), [level]);
        assert.equal(p.w.document.activeElement.dataset.size, level);
        assert.deepEqual(Array.from(p.w.document.querySelectorAll('.auth-fs-opt')).map((r) => r.tabIndex), SIZES.map((s) => (s === level ? 0 : -1)));
    }
});

test('a pick zooms at once and writes bs-ui.fontSize, keeping the other keys', () => {
    const p = page(JSON.stringify({ editorToolbar: 'full', fontSize: 'lg' }));
    p.open();
    p.click(p.$('.auth-fs-opt[data-size="xxl"]'));
    assert.equal(p.zoom(), '1.45');
    assert.deepEqual(p.prefs(), { editorToolbar: 'full', fontSize: 'xxl' });
    // The list closes and the focus goes back to the button.
    assert.equal(p.$('#auth-fs-pop').hidden, true);
    assert.equal(p.$('.auth-fs-btn').getAttribute('aria-expanded'), 'false');
    assert.equal(p.w.document.activeElement, p.$('.auth-fs-btn'));

    // Storage that held something else than an object is replaced by one holding the level.
    const q = page('["x"]');
    q.open();
    q.click(q.$('.auth-fs-opt[data-size="xl"]'));
    assert.deepEqual(q.prefs(), { fontSize: 'xl' });
});

test('the arrow keys move and pick through the four levels, wrapping both ways', () => {
    const p = page(JSON.stringify({ editorToolbar: 'full' }));
    p.open();
    const seen = [];
    for (const k of ['ArrowDown', 'ArrowRight', 'ArrowDown', 'ArrowDown']) {
        assert.equal(p.key(k).defaultPrevented, true, k);
        seen.push(p.w.document.activeElement.dataset.size);
    }
    assert.deepEqual(seen, ['lg', 'xl', 'xxl', 'md']);
    assert.equal(p.key('ArrowUp').defaultPrevented, true);
    assert.equal(p.w.document.activeElement.dataset.size, 'xxl');
    assert.deepEqual(p.checked(), ['xxl']);
    assert.equal(p.zoom(), '1.45');
    assert.deepEqual(p.prefs(), { editorToolbar: 'full', fontSize: 'xxl' });
    p.key('ArrowLeft');
    assert.equal(p.w.document.activeElement.dataset.size, 'xl');
    assert.equal(p.zoom(), '1.3');
    // Other keys are left to the browser.
    assert.equal(p.key('a').defaultPrevented, false);
});

test('Esc closes the list and gives the focus back to the button', () => {
    const p = page();
    p.open();
    p.key('ArrowDown');
    p.key('Escape');
    assert.equal(p.$('#auth-fs-pop').hidden, true);
    assert.equal(p.$('.auth-fs-btn').getAttribute('aria-expanded'), 'false');
    assert.equal(p.w.document.activeElement, p.$('.auth-fs-btn'));
    // The level moved to before Esc stays.
    assert.equal(p.zoom(), '1.15');
});

test('a second press on the button, a click outside or Tab out of the list closes it', () => {
    const p = page();
    p.open();
    p.click(p.$('.auth-fs-btn'));
    assert.equal(p.$('#auth-fs-pop').hidden, true);

    p.open();
    p.click(p.$('#auth-fs-pop p'));
    assert.equal(p.$('#auth-fs-pop').hidden, false, 'a click on the list\'s own hint keeps it open');
    p.click(p.$('#out'));
    assert.equal(p.$('#auth-fs-pop').hidden, true);
    assert.equal(p.$('.auth-fs-btn').getAttribute('aria-expanded'), 'false');

    // Tab from the checked radio to the next control outside: the focus leaves the list.
    p.open();
    const radio = p.w.document.activeElement;
    radio.dispatchEvent(new p.w.FocusEvent('focusout', { bubbles: true, relatedTarget: p.$('#email') }));
    assert.equal(p.$('#auth-fs-pop').hidden, true);
    assert.equal(p.$('.auth-fs-btn').getAttribute('aria-expanded'), 'false');

    // Moving within the control (radio → button) keeps it open.
    p.open();
    p.w.document.activeElement.dispatchEvent(new p.w.FocusEvent('focusout', { bubbles: true, relatedTarget: p.$('.auth-fs-btn') }));
    assert.equal(p.$('#auth-fs-pop').hidden, false);

    // A real focus move out of the list (jsdom fires focusout with relatedTarget) closes it too.
    p.$('#email').focus();
    assert.equal(p.$('#auth-fs-pop').hidden, true);
});

test('only a pick leaves the one-time mark the admin reads; loading the page never does', () => {
    const p = page(JSON.stringify({ fontSize: 'xl' }));
    assert.equal(p.w.localStorage.getItem('bs-text-size-picked'), null);
    p.open();
    p.click(p.$('.auth-fs-opt[data-size="lg"]'));
    assert.equal(p.w.localStorage.getItem('bs-text-size-picked'), 'lg');
    p.open();
    p.key('ArrowDown');
    assert.equal(p.w.localStorage.getItem('bs-text-size-picked'), 'xl');
});

test('storage that refuses writes never breaks a pick', () => {
    const p = page();
    p.w.Storage.prototype.setItem = () => { throw new Error('blocked'); };
    p.open();
    p.click(p.$('.auth-fs-opt[data-size="xxl"]'));
    assert.equal(p.zoom(), '1.45');
});
