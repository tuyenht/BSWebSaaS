// The picker's grid and list as one listbox (resources/js/admin-pick-list.js):
// `node --test tests/js/admin-pick-list.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { moveTo, pickList } from '../../resources/js/admin-pick-list.js';

const tick = () => new Promise((r) => setTimeout(r, 0));

function listbox({ cols = 3, n = 7, selected = null } = {}) {
    const dom = new JSDOM('<!doctype html><body><input id="search"><div id="wrap"><div id="box" role="listbox"></div><div id="layer"></div></div><button id="other">x</button></body>');
    const { document } = dom.window;
    const box = document.getElementById('box');
    const clicks = [];
    const add = (i) => {
        const o = document.createElement('div');
        o.setAttribute('role', 'option');
        o.setAttribute('data-mpid', 'm' + i);
        o.setAttribute('tabindex', '-1');
        o.setAttribute('aria-selected', String(i === selected));
        const info = document.createElement('button');
        info.setAttribute('data-mp-of', 'm' + i);
        document.getElementById('layer').append(info);
        // jsdom lays nothing out: rows of `cols`
        Object.defineProperty(o, 'offsetTop', { get: () => Math.floor([...box.children].indexOf(o) / cols) * 100 });
        o.addEventListener('click', (e) => e.target === o && clicks.push(o.getAttribute('data-mpid')));
        box.append(o);

        return o;
    };
    for (let i = 0; i < n; i++) add(i);
    const wrap = document.getElementById('wrap');
    const list = pickList(wrap);
    for (const type of ['focusin', 'focusout', 'keydown']) wrap.addEventListener(type, (e) => list[type](e));
    list.start();
    const stops = () => [...box.children].filter((o) => o.tabIndex === 0).map((o) => o.getAttribute('data-mpid'));
    const at = () => document.activeElement.getAttribute('data-mpid');
    const press = (key, extra = {}) => {
        const e = new dom.window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...extra });
        document.activeElement.dispatchEvent(e);

        return e;
    };

    return { dom, document, box, list, add, clicks, stops, at, press };
}

test('arrows step by one and by a row, Home and End jump, and nothing leaves the ends', () => {
    assert.equal(moveTo('ArrowRight', 2, 7, 3), 3);
    assert.equal(moveTo('ArrowDown', 2, 7, 3), 5);
    assert.equal(moveTo('ArrowDown', 5, 7, 3), 6);
    assert.equal(moveTo('ArrowUp', 1, 7, 3), 0);
    assert.equal(moveTo('Home', 4, 7, 3), 0);
    assert.equal(moveTo('End', 4, 7, 3), 6);
    assert.equal(moveTo('a', 4, 7, 3), null);
});

test('the whole list is one Tab stop, on the chosen option, and that option\'s button follows it', () => {
    const l = listbox({ selected: 4 });
    assert.deepEqual(l.stops(), ['m4']);
    assert.deepEqual([...l.document.querySelectorAll('#layer button')].map((b) => b.tabIndex), [-1, -1, -1, -1, 0, -1, -1]);
});

test('the keys move the focus and the Tab stop goes with it', () => {
    const l = listbox();
    l.box.children[0].focus();
    assert.ok(l.press('ArrowDown').defaultPrevented);
    assert.equal(l.at(), 'm3');
    assert.deepEqual(l.stops(), ['m3']);
    l.press('End');
    assert.equal(l.at(), 'm6');
});

test('Space and Enter click the option once; a held key and an unavailable option do nothing', () => {
    const l = listbox();
    l.box.children[1].focus();
    assert.ok(l.press(' ').defaultPrevented);
    l.press('Enter');
    l.press(' ', { repeat: true });
    l.box.children[1].setAttribute('aria-disabled', 'true');
    l.press(' ');
    assert.deepEqual(l.clicks, ['m1', 'm1']);
});

test('a key on an option\'s button, or outside the list, is left alone', () => {
    const l = listbox();
    l.document.querySelector('#layer button').focus();
    assert.equal(l.press(' ').defaultPrevented, false);
    l.document.getElementById('search').focus();
    assert.equal(l.press('ArrowRight').defaultPrevented, false);
    assert.deepEqual(l.clicks, []);
});

test('a redraw keeps the Tab stop and gives the focus back when the focused option was replaced', async () => {
    const l = listbox();
    l.box.children[0].focus();
    l.press('ArrowRight');
    // the server's redraw puts its own tabindex back
    l.box.children[1].setAttribute('tabindex', '-1');
    await tick();
    assert.deepEqual(l.stops(), ['m1']);

    // another page: every node is new
    l.box.children[1].focus();
    l.box.replaceChildren();
    l.document.body.focus();
    l.add(10);
    l.add(11);
    await tick();
    assert.equal(l.at(), 'm10');
});

test('a redraw does not pull the focus back once it has left the list', async () => {
    const l = listbox();
    l.box.children[0].focus();
    l.document.getElementById('other').focus();
    l.add(9);
    await tick();
    assert.equal(l.document.activeElement.id, 'other');
});
