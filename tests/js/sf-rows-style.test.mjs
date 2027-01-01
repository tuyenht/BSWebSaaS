// What the style of a header made of rows promises about its menu: read from sf-rows.css and from the style of a page
// without scripts (header-noscript). `node --test tests/js/sf-rows-style.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const css = read('resources/css/sf-rows.css').replace(/\/\*[\s\S]*?\*\//g, '');

/** The rules of the stylesheet: the at-rules around each, its selector and its declarations. */
function rulesOf(source) {
    const open = [];
    const found = [];
    for (const [, text, mark] of source.matchAll(/([^{}]*)([{}])/g)) {
        if (mark === '{') {
            open.push(text.trim().replace(/\s+/g, ' '));
        } else {
            const selector = open.pop();
            if (!selector.startsWith('@')) {
                found.push({ at: [...open], selector, body: text.trim().replace(/\s+/g, ' ') });
            }
        }
    }
    return found;
}

const rules = rulesOf(css);
const find = (selector, has = '') => rules.find((rule) => rule.selector.includes(selector) && rule.body.includes(has));

test('the phone menu opened on a wide screen has its full height', () => {
    const { body } = find('.sf-rw__head .sf-nav--mob');
    for (const undone of ['height: auto', 'overflow: visible', 'visibility: visible']) {
        assert.ok(body.includes(undone), undone);
    }
});

test('the menu button asks nothing of the browser: a page without a script hides it itself', () => {
    assert.deepEqual(find('.sf-rw__head .sf-burger', 'display: inline-flex').at, []);
    assert.doesNotMatch(css, /scripting/);
    assert.match(read('themes/default/partials/header-noscript.blade.php'), /\.sf-header\.sf-rw__head \.sf-burger\{display:none\}/);
});

test('no ground is mixed from the ink of the words on it', () => {
    for (const { selector, body } of rules) {
        assert.doesNotMatch(body, /background(-color)?: color-mix\([^;]*(currentColor|--rw-ink)/, selector);
    }
});

test('the page being read has the measured colours of a button of its row, on its link and the button of its list', () => {
    const { selector, body } = find('.sf-nav__link[aria-current]:not(.sf-nav__link--cta) + .sf-nav__chev', '--rw-btn');
    assert.match(selector, /:is\(\[aria-current\], \.is-trail\)/);
    assert.match(body, /background: var\(--rw-btn\);/);
    assert.match(body, /color: var\(--rw-btn-ink\);/);
});

test('a large panel is placed in the row, not in the list of links, and the pointer can travel to it', () => {
    assert.match(find('.sf-rw__nav.sf-nav--desk > .sf-nav__list').body, /position: static/);
    assert.match(find('.sf-rw__main > .sf-rw__line', 'position').body, /position: relative/);
    assert.match(find(':is(.sf-nav__panel--mega, .sf-nav__panel--block)', 'inset').body, /transform: none/);
    assert.match(find('.sf-nav__item--parent:hover:has(', 'content').body, /inset-inline: 0;.*height: 0\.75rem;.*background: linear-gradient\(transparent, transparent\);/);
});

test('the lists at the two ends of a menu open toward the middle, in both writing directions', () => {
    assert.match(find(':where(.sf-nav__item:nth-child(-n + 2)) > .sf-nav__panel').body, /inset-inline: 0 auto/);
    assert.match(find(':where(.sf-nav__item.sf-rw__rest) > .sf-nav__panel').body, /inset-inline: auto 0/);
    for (const { selector, body } of rules.filter((rule) => rule.selector.includes('.sf-nav__panel'))) {
        assert.doesNotMatch(body, /(^|[\s;])(left|right):/, selector);
    }
});

test('without a script a menu in rows starts under the row over the picture and stays on a wide screen', () => {
    const style = read('themes/default/partials/header-noscript.blade.php');
    const [plain, rows] = style.split('@if (! empty($headerRows))');
    assert.doesNotMatch(plain, /sf-rw/, 'a website without rows loads nothing new');
    assert.match(rows, /\.sf-rw__head>\.sf-rw\.sf-rw\{height:auto\}/);
    assert.match(rows, /\.sf-rw__head \.sf-drawer\.sf-drawer\[hidden\]\{display:block\}/);
    assert.match(rows, /@media \(min-width:[^)]*'1280' : '1024'[^)]*\)\{\.sf-rw__head>\.sf-rw__main>\.sf-rw__line\{display:flex\}/);
    assert.match(rows, /em\)\{\.sf-rw__head>\.sf-rw\.sf-rw\{position:relative\}\}/, 'rows that need more lines scroll away');
});
