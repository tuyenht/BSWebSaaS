// The arrow keys in a group of drawn choices. `node --test tests/js/admin-choice-keys.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

let load = 0;

// the module puts its own listener on the page it is loaded in, as app.js does
async function page() {
    const { window } = new JSDOM(`<input id="text">
        <div role="radiogroup" id="g"><button role="radio" id="a"><b id="a-in" tabindex="0">a</b></button>
        <button role="radio" id="off" aria-disabled="true">off</button><button role="radio" id="gone" disabled>gone</button>
        <button role="radio" id="b" tabindex="-1">b</button><button id="help">?</button><button role="radio" id="c">c</button>
        <div role="radiogroup" id="in"><button role="radio" id="in-1">1</button><button role="radio" id="in-2">2</button></div></div>
        <div role="radiogroup"><button role="radio" id="other">other</button></div>`);
    const { document } = window;
    globalThis.document = document;
    await import(`../../resources/js/admin-choice-keys.js?page=${load++}`);
    delete globalThis.document;
    const at = (id) => document.getElementById(id);
    return {
        at,
        press(id, key, more = {}) {
            at(id).focus();
            const event = new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...more });
            at(id).dispatchEvent(event);
            return [document.activeElement.id, event.defaultPrevented];
        },
    };
}

test('the arrows go from choice to choice, past those that cannot be chosen, and round the ends', async () => {
    const { press } = await page();
    assert.deepEqual(press('a', 'ArrowDown'), ['b', true]);
    assert.deepEqual(press('b', 'ArrowRight'), ['c', true]);
    assert.deepEqual(press('c', 'ArrowRight'), ['a', true]);
    assert.deepEqual(press('a', 'ArrowUp'), ['c', true]);
    assert.deepEqual(press('b', 'ArrowLeft'), ['a', true]);
    assert.deepEqual(press('off', 'ArrowRight'), ['b', true], 'one that is off can still hand the focus on');
    assert.deepEqual(press('in-2', 'ArrowRight'), ['in-1', true], 'a group inside a group goes round on its own');
    assert.deepEqual(press('other', 'ArrowRight'), ['other', true], 'another group is not entered');
});

test('any other key, a key with Ctrl, Alt, Shift or ⌘ held and a button beside the choices are left alone', async () => {
    const { press } = await page();
    assert.deepEqual(press('a', 'Tab'), ['a', false]);
    assert.deepEqual(press('a', ' '), ['a', false]);
    for (const held of ['ctrlKey', 'altKey', 'metaKey', 'shiftKey']) {
        assert.deepEqual(press('a', 'ArrowRight', { [held]: true }), ['a', false], held);
    }
    assert.deepEqual(press('a-in', 'ArrowRight'), ['a-in', false], 'a control drawn inside a choice');
    assert.deepEqual(press('help', 'ArrowRight'), ['help', false]);
    assert.deepEqual(press('text', 'ArrowRight'), ['text', false]);
});

test('a group with a handler of its own keeps it', async () => {
    const { at, press } = await page();
    at('g').addEventListener('keydown', (e) => { e.preventDefault(); at('b').focus(); });
    assert.deepEqual(press('a', 'ArrowUp'), ['b', true]);
});

test('every admin page loads it', () => {
    assert.match(readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8'), /import '\.\/admin-choice-keys\.js';/);
});
