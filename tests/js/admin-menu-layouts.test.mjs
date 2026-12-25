// The side menu's three shapes (resources/js/admin-menu-layouts.js): which entries stay in the horizontal row,
// how they move to «Khác» and back, the drop-downs by keyboard, and the chosen entry's list beside the rail.
// `node --test tests/js/admin-menu-layouts.test.mjs`.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin' });
globalThis.window = window;
globalThis.document = window.document;
globalThis.getComputedStyle = window.getComputedStyle.bind(window);
globalThis.ResizeObserver = class { observe() {} disconnect() {} };
const { bsAdminMenu, fitCount } = await import('../../resources/js/admin-menu-layouts.js');

let menu;
let layout;
let room;
let listeners;
const WIDTH = 100;

beforeEach(() => {
    layout = 'horizontal';
    room = 1000;
    listeners = 0;
    window.matchMedia = () => ({ matches: true, addEventListener: () => listeners++, removeEventListener: () => listeners-- });
    const leaf = (key, home) => `<li data-nav-top="${key}" data-nav-home="${home}"><a href="/${key}">x</a></li>`;
    const group = (key, home) => `<li data-nav-top="${key}" data-nav-home="${home}"><div><button type="button">x</button><ul><li><a href="/${key}/new">x</a></li><li><a href="/${key}/list">x</a></li></ul></div></li>`;
    document.body.innerHTML = `<button id="fold"></button><aside><nav>
        <ul data-nav-list="top">${leaf('home', 'top')}</ul>
        <ul data-nav-list="content">${group('pages', 'content')}${group('posts', 'content')}</ul>
        <ul data-nav-list="system">${leaf('users', 'system')}${leaf('settings', 'system')}</ul>
        <div data-nav-more data-nav-top="+more" hidden><button type="button">more</button><ul></ul></div>
    </nav></aside>`;
    window.Element.prototype.getBoundingClientRect = () => ({ width: WIDTH, right: 0 });
    Object.defineProperty(window.HTMLElement.prototype, 'clientWidth', { configurable: true, get: () => room });
    menu = bsAdminMenu('pages', { pages: 'Pages', posts: 'Posts' });
    menu.$root = document.querySelector('aside');
    menu.$store = { adminTheme: { state: { get layout() { return layout; } } } };
    menu.$watch = () => {};
    menu.$nextTick = (fn) => Promise.resolve().then(() => fn?.());
    menu.column = false;
    menu.closed = 0;
    menu.close = () => { menu.closed++; menu.column = false; };
    menu.init();
});
const row = () => Array.from(document.querySelectorAll('nav > ul > li')).map((li) => li.dataset.navTop);
const more = () => Array.from(document.querySelectorAll('[data-nav-more] > ul > li')).map((li) => li.dataset.navTop);
const top = (key) => document.querySelector(`[data-nav-top="${key}"]`).querySelector('a, button');
const at = () => document.activeElement.getAttribute('href') ?? document.activeElement.closest('[data-nav-top]')?.dataset.navTop;
async function key(name) {
    let stopped = false;
    menu.keys({ key: name, target: document.activeElement, preventDefault: () => (stopped = true) });
    await new Promise((done) => setTimeout(done));
    return stopped;
}

test('the row keeps every entry that fits, else as many as leave room for the last button, and never none', () => {
    assert.equal(fitCount([100, 100, 100], 80, 306, 3), 3);
    assert.equal(fitCount([100, 100, 100], 80, 305, 3), 2);
    assert.equal(fitCount([100, 100, 100], 80, 285, 3), 1);
    assert.equal(fitCount([100, 100, 100], 80, 50, 3), 1);
    assert.equal(fitCount([], 80, 50, 3), 0);
});

test('what does not fit moves to the last button and comes back in its order', () => {
    assert.deepEqual([row(), more()], [['home', 'pages', 'posts', 'users', 'settings'], []]);
    assert.equal(document.querySelector('[data-nav-more]').hidden, true);

    room = 300;
    menu.fit();
    assert.deepEqual([row(), more()], [['home', 'pages'], ['posts', 'users', 'settings']]);
    assert.equal(document.querySelector('[data-nav-more]').hidden, false);
    assert.equal(menu.flat('posts'), true);
    assert.equal(menu.flat('pages'), false);

    layout = 'vertical';
    menu.fit();
    assert.deepEqual([row(), more()], [['home', 'pages', 'posts', 'users', 'settings'], []]);
    assert.equal(document.querySelector('[data-nav-list="content"]').children.length, 2);
    assert.equal(document.querySelector('[data-nav-more]').hidden, true);
});

test('the last button says when the open page is inside it', () => {
    document.querySelector('[href="/posts/list"]').setAttribute('aria-current', 'page');
    menu.fit();
    assert.equal(menu.moreHere, false);
    room = 300;
    menu.fit();
    assert.equal(menu.moreHere, true);
});

test('focus stays with the entry, or on the last button when the entry went inside it', () => {
    top('settings').focus();
    room = 300;
    menu.fit();
    assert.equal(at(), '+more');
    top('home').focus();
    menu.fit();
    assert.equal(at(), '/home');
});

test('arrows walk the row and the drop-down, Escape closes it on its button', async () => {
    top('home').focus();
    await key('ArrowRight');
    assert.equal(at(), 'pages');
    await key('ArrowDown');
    assert.deepEqual([menu.drop, at()], ['pages', '/pages/new']);
    await key('ArrowDown');
    assert.equal(at(), '/pages/list');
    await key('Escape');
    assert.deepEqual([menu.drop, at()], ['', 'pages']);
    await key('End');
    assert.equal(at(), '/settings');
    await key('ArrowRight');
    assert.equal(at(), '/home');
    assert.equal(await key('ArrowDown'), false, 'a plain link has no drop-down');
    layout = 'vertical';
    assert.equal(await key('ArrowRight'), false, 'the other layouts leave the arrows alone');
});

test('a mouse opens a drop-down, a press keeps it, the next press closes it; touch does not hover', () => {
    menu.hover({ pointerType: 'touch' }, 'pages');
    assert.equal(menu.drop, '');
    menu.hover({ pointerType: 'mouse' }, 'pages');
    assert.equal(menu.drop, 'pages');
    menu.toggleDrop('pages');
    assert.equal(menu.drop, 'pages');
    menu.toggleDrop('pages');
    assert.equal(menu.drop, '');
});

test('two columns: an entry with a list shows it beside the icons, the menu button closes and opens it', () => {
    layout = 'twocolumn';
    assert.deepEqual([menu.group, menu.columnShown], ['pages', true], 'the open page\'s entry is chosen on load');
    menu.choose('posts', null);
    assert.deepEqual([menu.group, menu.columnShown, menu.column], ['posts', true, false]);
    assert.deepEqual([menu.hiddenHere('pages'), menu.hiddenHere('posts')], [true, false], 'the page\'s own icon says so while another list shows');
    menu.toggleColumn(null);
    assert.equal(menu.columnShown, false);
    menu.toggleColumn(null);
    assert.deepEqual([menu.group, menu.columnShown], ['posts', true]);
});

test('two columns on a page whose entry has no list: no second column until an entry with one is pressed', () => {
    layout = 'twocolumn';
    menu.group = menu.home = '';
    assert.equal(menu.columnShown, false);
    menu.choose('posts', null);
    assert.equal(menu.columnShown, true);
    menu.group = '';
    menu.toggleColumn(null);
    assert.deepEqual([menu.group, menu.columnShown], ['pages', true], 'the menu button shows the first list');
});

test('two columns from 1024 to 1279px: only the icons, a press opens the list over the page, the next closes it', () => {
    layout = 'twocolumn';
    menu.wide = false;
    assert.equal(menu.columnShown, false);
    const icon = top('pages');
    menu.choose('pages', icon);
    assert.deepEqual([menu.column, menu.columnShown, menu.from], [true, true, icon]);
    menu.choose('posts', icon);
    assert.deepEqual([menu.group, menu.column], ['posts', true]);
    menu.choose('posts', icon);
    assert.deepEqual([menu.column, menu.closed], [false, 1]);
});

test('the page\'s own entry follows the mark when the place changes', () => {
    document.querySelector('[href="/posts/list"]').setAttribute('aria-current', 'true');
    menu.placed();
    assert.equal(menu.home, 'posts');
});

test('the menu is found from its own rows too, whose component root is the nav', () => {
    menu.$root = document.querySelector('nav');
    menu.toggleDrop('pages');
    assert.equal(menu.drop, 'pages');
});

test('nothing stays listening once the menu is gone', () => {
    assert.equal(listeners, 2);
    menu.destroy();
    assert.equal(listeners, 0);
});
