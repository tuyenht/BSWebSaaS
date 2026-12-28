// Where the focus goes after «Lên»/«Xuống» in the form editor (livewire/forms/editor.blade.php's root element):
// the REAL attributes are read from the Blade view and run here. `node --test tests/js/admin-form-editor-focus.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/forms/editor.blade.php', import.meta.url), 'utf8');
const root = view.slice(view.indexOf('<div class="flex flex-col gap-4" x-data='), view.indexOf('x-on:bm-first-error.window'));
const attr = (name) => root.split(`${name}="`)[1].split('"')[0];
const run = (code, scope) => new Function('scope', `with (scope) { return ${code} }`)(scope);

function editor() {
    const { document } = new JSDOM('<body><input id="search"><main><div id="rows"><button id="bm-up-email"><svg id="sign"></svg></button><input id="bm-l-email"><input id="bm-r-email" type="checkbox"></div><input id="bm-name"></main></body>').window;
    const data = run(`(${attr('x-data')})`, {});
    const on = (name, event) => run(attr(name), new Proxy(data, {
        has: (t, k) => k !== Symbol.unscopables,
        get: (t, k) => k in t ? (typeof t[k] === 'function' ? t[k].bind(t) : t[k]) : { $event: event, document, requestAnimationFrame: (f) => f() }[k],
    }));
    const main = document.querySelector('main');
    main.addEventListener('focusin', (e) => on('x-on:focusin', e));
    main.addEventListener('click', (e) => on('x-on:click', e));
    const el = (id) => document.getElementById(id);

    return {
        el,
        focused: () => document.activeElement.id,
        press: (id) => el(id).dispatchEvent(new document.defaultView.MouseEvent('click', { bubbles: true })),
        // the page puts the moved rows in again: what had the focus there loses it
        moved: () => { const rows = el('rows'); rows.remove(); main.prepend(rows); },
        asked: (detail) => on('x-on:bm-focus.window', { detail }),
    };
}

test('after a move the focus is back on the button that was pressed', () => {
    const e = editor();
    e.el('bm-up-email').focus();
    e.moved();
    assert.equal(e.focused(), '');
    e.asked({ id: 'bm-up-email', back: true });
    assert.equal(e.focused(), 'bm-up-email');
});

test('a browser that gives a pressed button no focus: the press counts', () => {
    const e = editor();
    e.el('bm-name').focus();
    e.press('sign');
    e.el('bm-name').blur();
    e.moved();
    e.asked({ id: 'bm-up-email', back: true });
    assert.equal(e.focused(), 'bm-up-email');
});

test('a member who went on to another field stays there, also in the row that moved', () => {
    for (const id of ['bm-name', 'bm-l-email']) {
        const e = editor();
        e.el('bm-up-email').focus();
        e.el(id).focus();
        e.moved();
        e.asked({ id: 'bm-up-email', back: true });
        assert.equal(e.focused(), id);
    }
});

test('a field outside the editor keeps the focus', () => {
    const e = editor();
    e.el('bm-up-email').focus();
    e.el('search').focus();
    e.moved();
    e.asked({ id: 'bm-up-email', back: true });
    assert.equal(e.focused(), 'search');
});

test('a box ticked since, in a browser that gives it no focus: the focus goes to the box, not back to the button', () => {
    const e = editor();
    e.press('bm-up-email');
    e.press('bm-r-email');
    e.moved();
    e.asked({ id: 'bm-up-email', back: true });
    assert.equal(e.focused(), 'bm-r-email');
});

test('any other call for the focus always moves it', () => {
    const e = editor();
    e.el('bm-name').focus();
    e.asked({ id: 'bm-l-email' });
    assert.equal(e.focused(), 'bm-l-email');
});
