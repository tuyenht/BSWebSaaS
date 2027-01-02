// The header that waits for a scroll (StorefrontChrome::LATE_HEADER_BOOT, read from the PHP constant as the page
// prints it, before the header): `node --test tests/js/sf-late.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const php = readFileSync(new URL('../../app/Modules/Theme/Chrome/StorefrontChrome.php', import.meta.url), 'utf8');
const BOOT = /public const string LATE_HEADER_BOOT = '([^']*)';/.exec(php)?.[1];

const css = readFileSync(new URL('../../resources/css/sf-frame.css', import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const view = readFileSync(new URL('../../themes/default/partials/header.blade.php', import.meta.url), 'utf8');

// The header is this tall, and adds as much to the page where it stands in its own place (without --on).
const HEADER = 80;

/** A window of 1000 on a page whose content can scroll by `room` (below 0: shorter than the window by that much), fully loaded unless `ready` is false. */
async function page({ scrollY = 0, room = 5000, ready = true } = {}) {
    const state = { room, sized: () => {} };
    const { window } = new JSDOM(`<!doctype html><body><div class="sf-late"><script>${BOOT}</script><header>Đầu trang</header></div>`, {
        runScripts: 'dangerously',
        beforeParse(win) {
            win.innerHeight = 1000;
            win.scrollY = scrollY;
            win.ResizeObserver = class {
                constructor(callback) {
                    state.sized = () => callback([]);
                }

                observe() {}
            };
            const box = () => win.document.querySelector('.sf-late');
            Object.defineProperty(win.HTMLElement.prototype, 'offsetHeight', { get: () => HEADER });
            // the browser's own measure of a full window: the address bar of a phone that hides does not change it
            Object.defineProperty(win.Element.prototype, 'clientHeight', { get: () => state.window ?? win.innerHeight });
            Object.defineProperty(win.Element.prototype, 'scrollHeight', {
                get: () => Math.max(win.innerHeight, 1000 + state.room + (box()?.classList.contains('sf-late--on') ? 0 : HEADER)),
            });
            if (!ready) {
                Object.defineProperty(win.document, 'readyState', { get: () => 'loading' });
            }
        },
    });
    if (window.document.readyState === 'loading' && ready) {
        await new Promise((done) => window.addEventListener('load', done));
    }
    const list = window.document.querySelector('.sf-late').classList;
    const has = (name) => list.contains(`sf-late--${name}`);

    return {
        window,
        has,
        // in its own place, or slid in
        shown: () => !has('on') || has('in'),
        to(y) {
            window.scrollY = y;
            window.dispatchEvent(new window.Event('scroll'));
        },
        // the full window stays this tall, whatever shows of it
        keep(height) {
            state.window = height;
        },
        // the page gets longer or shorter: a picture, the text size, a list that opens
        size(to) {
            state.room = to;
            state.sized();
        },
    };
}

test('the literal is the script byte for byte, as its CSP hash covers it', () => {
    assert.ok(BOOT);
    assert.doesNotMatch(BOOT, /\\/);
});

test('the header is away from the start and comes past 60% of the window, then goes near the top', async () => {
    const p = await page();
    assert.ok(!p.shown() && !p.has('go'));
    p.to(600);
    assert.ok(!p.shown() && p.has('go'));
    p.to(601);
    assert.ok(p.shown());
    p.to(20);
    assert.ok(!p.shown());
});

test('a page shorter than that has its header past half of what it can scroll, and at its end whatever its length', async () => {
    for (const room of [2, 10, 200, 354, 1100, 3000]) {
        const p = await page({ room });
        assert.ok(!p.shown(), `away on the first screen, ${room}`);
        p.to(room);
        assert.ok(p.shown(), `there at the end, ${room}`);
        p.to(0);
        assert.ok(!p.shown(), `away again at the top, ${room}`);
    }
});

test('a page that cannot scroll has the website’s own header in its place, which does not hide it again', async () => {
    for (const room of [0, -40, -500]) {
        const p = await page({ room });
        assert.ok(!p.has('on'), `${room}`);
        p.size(room);
        p.size(room);
        assert.ok(!p.has('on'), `still there, ${room}`);
    }
});

test('a page that grows or shrinks later counts anew', async () => {
    const p = await page({ room: -100 });
    assert.ok(!p.has('on'));
    p.size(900);
    assert.ok(!p.shown());
    p.to(460);
    assert.ok(p.shown());
    p.to(0);
    p.size(-100);
    assert.ok(p.shown());
});

test('a page still loading never shows the header by mistake', async () => {
    const p = await page({ room: -900, ready: false });
    p.size(-900);
    assert.ok(p.has('on') && !p.has('in'));
});

test('a window made smaller counts anew', async () => {
    const p = await page({ scrollY: 500 });
    assert.ok(!p.shown());
    p.window.innerHeight = 700;
    p.window.dispatchEvent(new p.window.Event('resize'));
    assert.ok(p.shown());
});

test('the address bar of a phone that hides does not take the header in and out', async () => {
    const p = await page({ room: 30 });
    p.to(0);
    const before = p.has('on');
    p.keep(1000);
    p.window.innerHeight = 1056;
    p.window.dispatchEvent(new p.window.Event('resize'));
    assert.equal(p.has('on'), before);
    assert.ok(before);
});

test('at the end of a short page the header is there, also once the address bar of a phone is gone', async () => {
    for (const bar of [56, 100]) {
        for (const room of [2, bar - 10, bar, bar + 2, bar + 10, bar * 2, bar * 3]) {
            const p = await page({ room });
            p.to(0);
            assert.ok(!p.shown(), `away at the top, ${bar} ${room}`);
            p.keep(1000);
            p.window.innerHeight = 1000 + bar;
            p.window.dispatchEvent(new p.window.Event('resize'));
            p.to(Math.max(0, room - bar));
            assert.ok(p.has('on') && p.shown(), `there at the end, ${bar} ${room}`);
        }
    }
});

test('a page opened far down has its header at once, without a slide', async () => {
    const p = await page({ scrollY: 2000 });
    p.size(5000);
    assert.ok(p.has('in') && !p.has('go'));
});

test('a section a link leads to lands below the header: the page knows its height', async () => {
    const p = await page();
    assert.equal(p.window.document.documentElement.style.getPropertyValue('--sf-late'), `${HEADER}px`);
    assert.match(css, /html:has\(\.sf-late--on\) \{\s*scroll-padding-top: calc\(var\(--sf-late, /);
    // and below the bar of links under it, which stands at the header's height
    assert.match(css, /html:has\(\.sf-late--on\) \.sf-ptoc \{\s*--sf-ptoc-top: var\(--sf-late, /);
    assert.match(css, /html:has\(\.sf-late--on\):has\(\.sf-ptoc\) \{\s*scroll-padding-top: calc\(var\(--sf-late, 4rem\) \+ 4rem\)/);
});

test('it stands above the page on paper, shows for the keyboard and not for a click, and the plain header over a picture takes no room', () => {
    assert.match(css, /@media print \{\s*\.sf-late--on \{\s*position: static;\s*translate: none !important;/);
    assert.match(css, /\.sf-late--on \{\s*position: fixed;[^}]*translate: 0 calc\(-100% - 4px\);/);
    assert.match(css, /\.sf-late--on:is\(\.sf-late--in, :has\(:focus-visible\), :has\(> header > :is\(\.sf-drawer, \.sf-spanel\):not\(\[hidden\]\)\)\) \{\s*translate: none;/);
    assert.match(css, /\.sf-late--on:not\(\.sf-late--in, :has\(:focus-visible\)\) ~ \.sf-ptoc \{\s*top: 0;/);
    assert.doesNotMatch(css, /\.sf-late[^{]*:focus-within/);
    assert.match(css, /\.sf-over:has\(> \.site-header\) \{[^}]*height: 0;/);
});

test('without the script, or without :has(), the header is the website’s own', () => {
    // the server prints the bare box, and nothing is styled by that box alone
    assert.match(view, /<div class="sf-late">/);
    assert.doesNotMatch(view, /sf-late--/);
    assert.doesNotMatch(css, /\.sf-late(?!--)/);
    const [before, inside, ...more] = css.split('@supports selector(:has(a)) {');
    assert.equal(more.length, 0);
    assert.doesNotMatch(before, /sf-late/);
    // the block is the last thing in the file: its brackets close at the end
    let open = 1;
    const end = [...inside].findIndex((sign) => (open += sign === '{' ? 1 : sign === '}' ? -1 : 0) === 0);
    assert.match(inside, /\.sf-late--on \{\s*position: fixed/);
    assert.equal(inside.slice(end + 1).trim(), '');
});
