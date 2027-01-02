// The header that waits for a scroll (StorefrontChrome::LATE_HEADER_BOOT, read from the PHP constant as the page
// prints it, before the header): `node --test tests/js/sf-late.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const php = readFileSync(new URL('../../app/Modules/Theme/Chrome/StorefrontChrome.php', import.meta.url), 'utf8');
const BOOT = /public const string LATE_HEADER_BOOT = '([^']*)';/.exec(php)?.[1];

function page(scrollY = 0, script = true) {
    const { window } = new JSDOM(`<!doctype html><body><div class="sf-late"><script>${BOOT}</script><header>Đầu trang</header></div>`, {
        runScripts: script ? 'dangerously' : undefined,
        beforeParse(win) {
            win.innerHeight = 1000;
            win.scrollY = scrollY;
        },
    });
    const box = window.document.querySelector('.sf-late');
    const to = (y) => {
        window.scrollY = y;
        window.dispatchEvent(new window.Event('scroll'));
    };

    return { window, to, has: (name) => box.classList.contains(`sf-late--${name}`) };
}

test('the literal is the script byte for byte, as its CSP hash covers it', () => {
    assert.ok(BOOT);
    assert.doesNotMatch(BOOT, /\\/);
});

test('the header is away from the start and comes past 60% of the window, then goes near the top', () => {
    const p = page();
    assert.ok(p.has('on') && !p.has('in') && !p.has('go'));
    p.to(600);
    assert.ok(!p.has('in') && p.has('go'));
    p.to(601);
    assert.ok(p.has('in'));
    p.to(20);
    assert.ok(p.has('on') && !p.has('in'));
});

test('a window made smaller counts anew', () => {
    const p = page(500);
    assert.ok(!p.has('in'));
    p.window.innerHeight = 700;
    p.window.dispatchEvent(new p.window.Event('resize'));
    assert.ok(p.has('in'));
});

test('a page opened far down has its header at once, without a slide', () => {
    const p = page(2000);
    assert.ok(p.has('in') && !p.has('go'));
});

test('without a script the header is the website’s own', () => {
    assert.ok(!page(0, false).has('on'));
});
