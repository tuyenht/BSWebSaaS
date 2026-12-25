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
globalThis.ResizeObserver = class { observe() { listeners++; } disconnect() { listeners--; } };
Object.defineProperty(document, 'fonts', { value: { addEventListener: () => listeners++, removeEventListener: () => listeners-- } });
window.Alpine = { data: (name, factory) => name === 'bsAdminNav' && (makeNav = factory) };
let makeNav;
const { bsAdminMenu, fitCount } = await import('../../resources/js/admin-menu-layouts.js');
await import('../../resources/js/admin-nav.js');
document.dispatchEvent(new window.Event('alpine:init'));

let menu;
let layout;
let room;
let listeners;
let watched;
let media;
// the store's size choice (app.js): ☰ and the look panel turn the same switch
let theme;
const WIDTH = 100;

beforeEach(() => {
    layout = 'horizontal';
    room = 1000;
    listeners = 0;
    watched = {};
    media = {};
    window.matchMedia = (query) => (media[query] = { matches: true, addEventListener: (type, fn) => { listeners++; media[query].change = fn; }, removeEventListener: () => listeners-- });
    theme = { folded: false, toggled: 0, toggleSidebar() { this.toggled++; this.folded = !this.folded; }, state: { get layout() { return layout; } } };
    const leaf = (key, home) => `<li data-nav-top="${key}" data-nav-home="${home}"><a href="/${key}">x</a></li>`;
    const group = (key, home) => `<li data-nav-top="${key}" data-nav-home="${home}"><div><button type="button">x</button><ul><li><a href="/${key}/new">x</a></li><li><a href="/${key}/list">x</a></li></ul></div></li>`;
    document.body.innerHTML = `<button id="fold"></button><aside><nav>
        <ul data-nav-list="top">${leaf('home', 'top')}</ul>
        <ul data-nav-list="content">${group('pages', 'content')}${group('posts', 'content')}</ul>
        <ul data-nav-list="system">${leaf('users', 'system')}${leaf('settings', 'system')}</ul>
        <div data-nav-more data-nav-top="+more" hidden><button type="button">more<span class="nav-badge" data-nav-more-badge hidden></span></button><ul></ul></div>
    </nav></aside>`;
    window.Element.prototype.getBoundingClientRect = () => ({ width: WIDTH, right: 0 });
    Object.defineProperty(window.HTMLElement.prototype, 'clientWidth', { configurable: true, get: () => room });
    menu = bsAdminMenu('pages', { pages: 'Pages', posts: 'Posts' });
    menu.$root = document.querySelector('aside');
    menu.$store = { adminTheme: theme };
    menu.$watch = (name, fn) => { watched[name] = fn; };
    menu.$nextTick = (fn) => Promise.resolve().then(() => fn?.());
    menu.column = false;
    menu.closed = 0;
    menu.close = () => { menu.closed++; menu.column = false; watched.column?.(false); };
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

test('two columns: an entry with a list shows it beside the icons, the menu button turns the size choice', () => {
    layout = 'twocolumn';
    assert.deepEqual([menu.group, menu.columnShown], ['pages', true], 'the open page\'s entry is chosen on load');
    menu.choose('posts', null);
    assert.deepEqual([menu.group, menu.columnShown, menu.column], ['posts', true, false]);
    menu.toggleColumn(null);
    assert.deepEqual([menu.columnShown, theme.folded, theme.toggled], [false, true, 1], 'through the store, so it is kept as in the vertical layout');
    menu.toggleColumn(null);
    assert.deepEqual([menu.group, menu.columnShown, theme.folded, theme.toggled], ['posts', true, false, 2]);
});

test('two columns with the compact size, or on a settings page: only the icons, a press opens the list over the page', () => {
    layout = 'twocolumn';
    theme.folded = true;
    assert.equal(menu.columnShown, false);
    const icon = top('pages');
    menu.choose('pages', icon);
    assert.deepEqual([menu.column, menu.columnShown, menu.from, theme.toggled], [true, true, icon, 0], 'the size choice stays');
    menu.choose('pages', icon);
    assert.deepEqual([menu.column, menu.closed], [false, 1]);
    menu.choose('pages', icon);
    theme.folded = false; // the size chosen in the look panel
    watched.beside();
    assert.deepEqual([menu.column, menu.columnShown], [false, true], 'beside the page again, nothing laid over it');
});

test('a menu with no list at all: the menu button opens nothing', () => {
    layout = 'twocolumn';
    menu.group = menu.home = '';
    menu.names = {};
    for (const wide of [true, false]) {
        menu.wide = wide;
        menu.toggleColumn(null);
        assert.deepEqual([menu.group, menu.column, menu.columnShown, theme.toggled], ['', false, false, 0]);
    }
});

test('the button of the open page\'s group says so only while its list is out of sight, and never in the vertical layout', () => {
    layout = 'vertical';
    assert.equal(menu.hiddenHere('pages'), false);
    layout = 'twocolumn';
    assert.equal(menu.hiddenHere('pages'), false, 'its list stands beside the icons');
    menu.choose('posts', null);
    assert.deepEqual([menu.hiddenHere('pages'), menu.hiddenHere('posts')], [true, false], 'another list shows');
    menu.choose('pages', null);
    theme.folded = true;
    assert.equal(menu.hiddenHere('pages'), true, 'icons only');
    layout = 'horizontal';
    assert.equal(menu.hiddenHere('pages'), true, 'a closed drop-down');
    menu.toggleDrop('pages');
    assert.equal(menu.hiddenHere('pages'), false);
    room = 100;
    menu.fit();
    assert.deepEqual([menu.flat('pages'), menu.hiddenHere('pages')], [true, false], 'a plain heading inside the last button');
});

test('the bubble stands beside its icon inside the sidebar, wherever the sidebar is', () => {
    layout = 'twocolumn';
    const li = document.querySelector('[data-nav-top="posts"]');
    const icon = top('posts');
    icon.setAttribute('aria-label', 'Posts');
    // boxed page: the sidebar starts at 310; a menu that scrolls away: it starts 60 above the window
    document.querySelector('aside').getBoundingClientRect = () => ({ left: 310, top: -60 });
    icon.getBoundingClientRect = () => ({ top: 140, height: 46, right: 371 });
    menu.name({ target: icon, pointerType: 'mouse' });
    assert.deepEqual([menu.tip, menu.tipTop, menu.tipLeft], ['Posts', 223, 69]);
    menu.name({ target: icon, pointerType: 'touch' });
    assert.equal(menu.tip, '');
    menu.name({ target: icon });
    menu.name({ target: li.querySelector('ul a') });
    assert.equal(menu.tip, '', 'a row of the list needs none');
    layout = 'vertical';
    menu.name({ target: icon, pointerType: 'mouse' });
    assert.equal(menu.tip, '');
});

test('Escape outside the menu puts away what the mouse opened; a press on the row\'s empty part closes a kept list', () => {
    menu.hover({ pointerType: 'mouse' }, 'pages');
    menu.tip = 'Pages';
    menu.escaped();
    assert.deepEqual([menu.drop, menu.tip], ['', '']);
    menu.toggleDrop('pages');
    top('pages').focus();
    menu.escaped();
    assert.equal(menu.drop, 'pages', 'with focus inside, keys() closes it and keeps the focus');
    menu.pressed({ target: top('pages') });
    assert.equal(menu.drop, 'pages');
    menu.pressed({ target: document.querySelector('nav') });
    assert.equal(menu.drop, '');
});

test('the last button carries the work waiting on the entries inside it', () => {
    const badge = document.querySelector('[data-nav-more-badge]');
    top('users').insertAdjacentHTML('beforeend', '<span class="nav-badge">3</span>');
    top('settings').insertAdjacentHTML('beforeend', '<span class="nav-badge">2</span>');
    menu.fit();
    assert.equal(badge.hidden, true, 'every entry is in the row and shows its own');
    room = 300;
    menu.fit();
    assert.deepEqual([badge.hidden, badge.textContent], [false, '5']);
    room = 1000;
    menu.fit();
    assert.deepEqual([badge.hidden, badge.textContent], [true, '']);
});

test('a change of layout starts from the open page\'s own group, whatever was opened or folded before', () => {
    const nav = makeNav('pages', 'mark');
    nav.$el = document.querySelector('nav');
    nav.$watch = (name, fn) => { assert.equal(name, 'shape'); nav.changed = fn; };
    nav.init();
    // one scope inside the other, as Alpine merges them
    const both = new Proxy(nav, { get: (own, key) => (key in own ? own[key] : menu[key]), set: (own, key, value) => { (key in own ? own : menu)[key] = value; return true; } });
    layout = 'vertical';
    both.press('pages');
    assert.deepEqual([nav.openGroup, both.expanded('pages'), both.expanded('posts')], ['', false, false], 'folded by hand');
    layout = 'twocolumn';
    nav.changed();
    watched.shape();
    assert.deepEqual([nav.openGroup, menu.group, menu.columnShown], ['pages', 'pages', true], 'the second column is there at once');
    both.press('posts');
    assert.deepEqual([both.expanded('posts'), both.expanded('pages')], [true, false]);
    layout = 'horizontal';
    nav.changed();
    watched.shape();
    assert.deepEqual([nav.groupLook('posts')['text-sidebar-fg-active'], nav.openGroup], [false, 'pages'], 'no colour left on the other group');
    assert.equal(both.expanded('pages'), false, 'a drop-down starts closed');
    both.press('posts');
    assert.deepEqual([both.expanded('posts'), menu.drop], [true, 'posts']);
});

test('crossing 1024px closes the drawer and tells the shell which side it is on', () => {
    menu.open = true;
    media['(min-width: 64rem)'].matches = false;
    media['(min-width: 64rem)'].change();
    assert.deepEqual([menu.mobile, menu.open, menu.shape], [true, false, 'vertical']);
    media['(min-width: 64rem)'].matches = true;
    media['(min-width: 64rem)'].change();
    assert.deepEqual([menu.mobile, menu.shape], [false, 'horizontal']);
});

test('two columns at full size on a page whose entry has no list: a list stands beside the page, and the menu button keeps no size', () => {
    layout = 'twocolumn';
    menu.group = menu.home = '';
    assert.equal(menu.columnShown, false, 'no list chosen, no room taken');
    menu.toggleColumn(null);
    assert.deepEqual([menu.group, menu.columnShown, menu.column], ['pages', true, false], 'the first list, beside the page');
    menu.toggleColumn(null);
    assert.deepEqual([menu.group, menu.columnShown], ['', false]);
    menu.choose('posts', top('posts'));
    assert.deepEqual([menu.columnShown, menu.column], [true, false], 'an entry pressed opens its list the same way');
    menu.toggleColumn(null);
    menu.toggleColumn(null);
    assert.deepEqual([menu.group, menu.columnShown], ['posts', true], 'the list chosen last comes back');
    menu.toggleColumn(null);
    assert.deepEqual([menu.columnShown, theme.folded, theme.toggled], [false, false, 0], 'the size choice is as it was');
});

test('two columns, only the icons, on a page whose entry has no list: every list opens over the page, and the menu button keeps no size', () => {
    layout = 'twocolumn';
    const fold = document.getElementById('fold');
    for (const [folded, wide] of [[true, true], [false, false]]) {
        theme.folded = folded;
        menu.wide = wide;
        menu.group = menu.home = menu.last = '';
        assert.deepEqual([menu.beside, menu.columnShown], [false, false]);
        menu.toggleColumn(fold);
        assert.deepEqual([menu.group, menu.column, menu.columnShown, menu.from], ['pages', true, true, fold], 'the first list, over the page');
        menu.toggleColumn(fold);
        assert.deepEqual([menu.column, menu.columnShown], [false, false]);
        assert.equal(menu.group, '', 'closed, it is not chosen any more: more room does not bring it back');
        menu.choose('posts', top('posts'));
        assert.deepEqual([menu.group, menu.column, menu.columnShown], ['posts', true, true], 'an entry pressed opens its list the same way');
        menu.toggleColumn(fold);
        menu.toggleColumn(fold);
        assert.deepEqual([menu.group, menu.columnShown], ['posts', true], 'the list chosen last comes back');
        menu.toggleColumn(fold);
        assert.deepEqual([menu.columnShown, theme.folded, theme.toggled], [false, folded, 0], 'the size choice is as it was');
        menu.toggleColumn(fold);
        Object.assign(menu, { wide: true, column: false });
        theme.folded = false;
        watched.column(false);
        assert.deepEqual([menu.group, menu.columnShown], ['posts', true], 'open when the room came: it stands beside the page');
    }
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
    assert.equal(listeners, 4, 'two widths, the menu\'s own size, the fonts');
    menu.destroy();
    assert.equal(listeners, 0);
});
