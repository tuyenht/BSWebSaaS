// What the classic header and the header made of rows share: rules read from storefront.css, and what storefront.js does
// when a smaller text takes the menu button away. `node --test tests/js/sf-chrome-faults.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const css = read('resources/css/storefront.css').replace(/\/\*[\s\S]*?\*\//g, '');
const script = read('resources/js/storefront.js');

const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selector, body]) => ({ selector: selector.trim().replace(/\s+/g, ' '), body: body.trim().replace(/\s+/g, ' ') }));
const named = (selector) => rules.filter((rule) => rule.selector === selector).map((rule) => rule.body).join(' ');

test('a visitor who asked for less motion sees the desktop panel without a fade', () => {
    const [, list] = css.match(/@media \(prefers-reduced-motion: reduce\) \{\s*(\.sf-nav__link,[^{]*)\{\s*transition: none;/);
    // the rule that gives the panel its fade, named as it is, so the two weigh the same and the later one wins
    assert.ok(list.split(',').map((s) => s.trim()).includes('.sf-nav--desk .sf-nav__panel'));
});

test('the desktop menu names its sides by the direction of the text', () => {
    const menu = rules.filter((rule) => /\.sf-nav--desk|\.sf-nav__chev|\.sf-nav__nested/.test(rule.selector) && !/\.sf-nav__panel|\.sf-nav--mob/.test(rule.selector));
    assert.ok(menu.length > 4);
    for (const { selector, body } of menu) {
        assert.doesNotMatch(body, /(margin|padding)-(left|right):|(^|; )(padding|margin|inset): [^\s;]+ [^\s;]+ [^\s;]+ [^\s;]+;/, selector);
    }
});

test('the words of the menu\'s dark lists take the lighter colour a website is given for them', () => {
    assert.match(named('.sf-nav__sublink'), /color: var\(--sf-menu-on-dark, var\(--color-on-dark, /);
});

test('words of the menu that lead nowhere take no hover, no press and no hand', () => {
    const fills = rules.filter((rule) => /\.(site-nav__link|sf-nav__sublink).*:(hover|active)/.test(rule.selector) && !/\[aria-current="page"\]:/.test(rule.selector)); // the page one is on is a link
    assert.ok(fills.length >= 5);
    for (const { selector } of fills) {
        assert.match(selector, /:where\(a, button\)/, selector);
    }
    const row = rules.find((rule) => rule.selector === '.sf-nav--mob :is(.sf-nav__link:not(.sf-nav__link--cta), .sf-nav__sublink)' && rule.body.includes('min-height: 48px'));
    assert.doesNotMatch(row.body, /cursor/);
});

test('a long address in a header row leaves the number opposite its room', () => {
    const rows = read('resources/css/sf-rows.css').replace(/\/\*[\s\S]*?\*\//g, '');
    assert.match(rows, /@media \(min-width: 1024px\) \{\s*\.sf-rw__line \{\s*flex-wrap: nowrap;\s*\}\s*\.sf-rw__side \{\s*min-width: min-content;/);
});

test('the plain header wraps instead of scrolling the page sideways', () => {
    assert.match(named('.site-header'), /flex-wrap: wrap;/);
    assert.match(named('.site-header__brand'), /max-width: 100%;/);
    assert.doesNotMatch(named('.site-header__brand'), /flex-shrink: 0/);
    assert.match(named('.site-header__logo'), /max-width: 100%;/);
    assert.match(named('.site-nav'), /flex: 1 1 4rem;/);
});

// A header with the phone menu open. `gone` stands for the row's width query: the menu button has no box any more.
function phoneMenu(gone) {
    const dom = new JSDOM(
        `<!doctype html><html class="sf-js"><body>
        <header><button type="button" data-menu-toggle aria-controls="menu" aria-expanded="false" data-label-open="Mở" data-label-close="Đóng">Menu</button>
            <a id="hidden-link" href="/an">ẩn</a><div style="visibility: hidden"><a href="/trong-danh-sach">trong danh sách đóng</a></div><a id="first-link" href="/">Trang chủ</a>
            <div id="menu" hidden><input type="radio" name="sf-fs" value="m" data-fs-radio></div></header></body></html>`,
        { url: 'https://mau.test/', runScripts: 'outside-only' },
    );
    const { window } = dom;
    const $ = (selector) => window.document.querySelector(selector);
    window.matchMedia = () => ({ matches: false, addEventListener() {} });
    Object.defineProperty(window.HTMLElement.prototype, 'offsetParent', {
        get() {
            return (gone.now && this.matches('[data-menu-toggle]')) || this.id === 'hidden-link' ? null : window.document.body;
        },
    });
    window.eval(script);

    return { window, $ };
}

test('a smaller text that takes the menu button away closes the menu and puts the focus on the header\'s first visible link', () => {
    for (const taken of [true, false]) {
        const gone = { now: false };
        const { window, $ } = phoneMenu(gone);
        $('[data-menu-toggle]').click();
        const radio = $('[data-fs-radio]');
        radio.focus();
        gone.now = taken;
        radio.checked = true;
        radio.dispatchEvent(new window.Event('change', { bubbles: true }));

        assert.equal($('#menu').hidden, taken);
        assert.ok(window.document.activeElement === (taken ? $('#first-link') : radio), `button gone: ${taken}`);
    }
});
