// The side menu's mark (resources/js/admin-nav.js): which group is unfolded and which entry is marked when
// the open page's place changes while the page stays. `node --test tests/js/admin-nav.test.mjs`.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const MARK = 'bg-sidebar-active text-sidebar-fg-active shadow-[inset_3px_0_0_var(--color-primary)] forced-colors:underline';
const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/content/create?section=posts', pretendToBeVisual: true });
globalThis.window = window;
globalThis.document = window.document;
globalThis.sessionStorage = window.sessionStorage;
globalThis.requestAnimationFrame = () => 0;

let make;
window.Alpine = { data: (name, factory) => (make = factory) };
await import('../../resources/js/admin-nav.js');
document.dispatchEvent(new window.Event('alpine:init'));

let menu;
// A menu with three groups, opened on `entry` of `group` ('' = a page in no group).
function open(group, entry) {
    const link = (key) => `<a data-nav-entry="${key}" ${key === `${group}.${entry}` ? `class="${MARK}" aria-current="page"` : 'data-nav-warm'}>x</a>`;
    document.body.innerHTML = `<nav data-active-group="${group}"><a data-top>Tổng quan</a>`
        + ['posts', 'dich-vu', 'catalog'].map((g) => ['list', 'create', 'taxonomy'].map((c) => link(`${g}.${c}`)).join('')).join('') + '</nav>';
    menu = make(group, MARK);
    menu.$el = document.querySelector('nav');
}
const marked = () => Array.from(document.querySelectorAll('[aria-current]')).map((a) => [a.dataset.navEntry, a.getAttribute('aria-current')]);
const entry = (key) => document.querySelector(`[data-nav-entry="${key}"]`);
// the classes Alpine puts on a group's row
const look = (key) => Object.entries(menu.groupLook(key)).filter(([, on]) => on).flatMap(([names]) => names.split(' '));

beforeEach(() => open('posts', 'create'));

test('a new post saved for the first time moves the mark from «Thêm mới» to «Danh sách»', () => {
    menu.place({ section: 'posts', child: 'list' });

    assert.deepEqual(marked(), [['posts.list', 'true']]); // the list is not the page itself
    assert.equal(entry('posts.list').className, MARK);
    assert.equal(entry('posts.create').className, '');
    assert.equal(entry('posts.list').hasAttribute('data-nav-warm'), false);
    assert.equal(entry('posts.create').hasAttribute('data-nav-warm'), true); // a link to another page again
    assert.equal(menu.openGroup, 'posts');
});

test('an entry in another section opens that group and folds the one before', () => {
    menu.place({ section: 'dich-vu', child: 'list' });

    assert.deepEqual(marked(), [['dich-vu.list', 'true']]);
    assert.equal(menu.openGroup, 'dich-vu');
    assert.equal(menu.current, 'dich-vu');
    assert.equal(menu.$el.dataset.activeGroup, 'dich-vu'); // read again after Back
});

test('a group opened by hand stays open when a save leaves the page in its section', () => {
    menu.openGroup = 'catalog';
    menu.place({ section: 'posts', child: 'list' });
    assert.equal(menu.openGroup, 'catalog');
    assert.deepEqual(marked(), [['posts.list', 'true']]);

    menu.place({ section: 'posts', child: 'list' }); // saved again: nothing moves
    assert.equal(menu.openGroup, 'catalog');
    assert.deepEqual(marked(), [['posts.list', 'true']]);
});

test('a place in no section, and a section the menu does not show, leave nothing marked and nothing open', () => {
    for (const section of ['', 'an"][x']) {
        open('posts', 'create');
        menu.place({ section, child: 'list' });
        assert.deepEqual(marked(), []);
        assert.equal(menu.current, '');
        assert.equal(menu.openGroup, '');
    }

    menu.place({ section: 'dich-vu', child: 'list' }); // and back into one it shows
    assert.deepEqual(marked(), [['dich-vu.list', 'true']]);
});

test('the group of the open page is bold and bright, with the bar and fill only while it is folded', () => {
    assert.deepEqual(look('posts'), ['is-trail', 'font-semibold', 'text-sidebar-fg-active']);
    assert.deepEqual(look('catalog'), ['font-medium']);

    menu.openGroup = 'catalog';
    assert.deepEqual(look('posts'), ['is-trail', 'font-semibold', ...MARK.split(' '), 'text-sidebar-fg-active']);
    assert.deepEqual(look('catalog'), ['font-medium', 'text-sidebar-fg-active']);
});
