// The Google tag's init script (GoogleTag::INIT, printed inline by theme::partials.tracking), run as
// a page runs it: `node --test tests/js/sf-gtag-init.test.mjs`. The script is read from the PHP
// constant itself, so the bytes tested are the bytes printed (and hashed into the page's policy).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

/** GoogleTag::INIT: the PHP string literals joined by `.`, none with an escape or a variable. */
function initScript() {
    const php = readFileSync(new URL('../../app/Modules/Storefront/Tracking/GoogleTag.php', import.meta.url), 'utf8');
    const head = 'public const string INIT = ';
    let i = php.indexOf(head);
    assert.notEqual(i, -1, 'GoogleTag::INIT not found');
    i += head.length;
    let out = '';
    for (;;) {
        while (/\s/.test(php[i])) i++;
        const quote = php[i];
        assert.ok(quote === '"' || quote === "'", `unexpected ${php.slice(i, i + 20)}`);
        const end = php.indexOf(quote, i + 1);
        const part = php.slice(i + 1, end);
        assert.ok(!part.includes('\\') && !(quote === '"' && part.includes('$')), 'INIT must stay a plain literal');
        out += part;
        i = end + 1;
        while (/\s/.test(php[i])) i++;
        if (php[i] === ';') return out;
        assert.equal(php[i], '.', `unexpected ${php.slice(i, i + 20)}`);
        i++;
    }
}

const INIT = initScript();

/** A page with the tag printed for $config, in a browser that sends $signals. */
function page(config, { gpc, dnt, windowDnt, url = 'https://shop.a.test/' } = {}) {
    const attr = JSON.stringify(config).replace(/"/g, '&quot;');
    const dom = new JSDOM(`<!doctype html><head><script data-sf-gtag="${attr}">${INIT}</script></head><body></body>`, {
        url,
        runScripts: 'dangerously',
        beforeParse(win) {
            if (gpc !== undefined) Object.defineProperty(win.navigator, 'globalPrivacyControl', { configurable: true, get: () => gpc });
            if (dnt !== undefined) Object.defineProperty(win.navigator, 'doNotTrack', { configurable: true, get: () => dnt });
            if (windowDnt !== undefined) win.doNotTrack = windowDnt;
        },
    });
    const win = dom.window;
    // plain copies: the page's objects belong to its own realm
    const calls = () => JSON.parse(JSON.stringify(Array.from(win.dataLayer, (args) => Array.from(args))));

    return {
        win,
        calls,
        configs: () => calls().filter((c) => c[0] === 'config').map((c) => c[1]),
        loaded: () => Array.from(win.document.querySelectorAll('script[src]'), (s) => s.src),
    };
}

const GTAG = 'https://www.googletagmanager.com/gtag/js?id=';

test('a visitor with no signal: consent denied first, Analytics configured and loaded once, Ads only after a grant', () => {
    const p = page({ ga4: 'G-AAAA1111', ads: 'AW-123456789', a: false, now: true });

    assert.deepEqual(p.calls()[0], ['consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied', wait_for_update: 500 }]);
    assert.deepEqual(p.configs(), ['G-AAAA1111']);
    assert.deepEqual(p.loaded(), [`${GTAG}G-AAAA1111`]);

    p.win.gtag('consent', 'update', { ad_storage: 'granted' });
    assert.deepEqual(p.configs(), ['G-AAAA1111', 'AW-123456789']);
    assert.deepEqual(p.loaded(), [`${GTAG}G-AAAA1111`], 'gtag.js loads once');
});

test('Analytics and Ads keep their cookies on the website’s own host, never on a parent domain others share', () => {
    const p = page({ ga4: 'G-AAAA1111', ads: 'AW-123456789', a: false, now: true }, { url: 'https://av1.baoson.test/tin-tuc' });
    p.win.gtag('consent', 'update', { ad_storage: 'granted' });

    assert.deepEqual(
        p.calls().filter((c) => c[0] === 'config'),
        [
            ['config', 'G-AAAA1111', { cookie_domain: 'av1.baoson.test' }],
            ['config', 'AW-123456789', { cookie_domain: 'av1.baoson.test' }],
        ],
    );
});

test('the idle strategy loads gtag.js only after the page has loaded', async () => {
    const p = page({ ga4: 'G-AAAA1111', a: false, now: false });
    assert.deepEqual(p.loaded(), []);
    assert.deepEqual(p.configs(), ['G-AAAA1111']);

    p.win.dispatchEvent(new p.win.Event('load'));
    await new Promise((resolve) => setTimeout(resolve, 20));
    assert.deepEqual(p.loaded(), [`${GTAG}G-AAAA1111`]);
});

test('Ads alone loads nothing and sends no id before a grant', () => {
    const p = page({ ads: 'AW-123456789', a: false, now: false });
    assert.deepEqual(p.loaded(), []);
    assert.deepEqual(p.configs(), []);
});

for (const [name, signals] of [
    ['Global Privacy Control', { gpc: true }],
    ['Do Not Track on navigator', { dnt: '1' }],
    ['Do Not Track on window', { windowDnt: '1' }],
]) {
    test(`${name}: gtag.js never loads, nothing is configured, and no grant gets through`, async () => {
        const p = page({ ga4: 'G-AAAA1111', ads: 'AW-123456789', a: true, now: true }, signals);

        assert.equal(p.calls()[0][2].analytics_storage, 'denied', 'even where the website chose not to ask');
        p.win.dispatchEvent(new p.win.Event('load'));
        await new Promise((resolve) => setTimeout(resolve, 20));

        p.win.gtag('consent', 'update', { ad_storage: 'granted', analytics_storage: 'granted' });
        p.win.gtag('consent', 'update', { analytics_storage: 'granted' });
        p.win.gtag('consent', 'update', { ad_storage: 'denied' });

        assert.deepEqual(p.loaded(), []);
        assert.deepEqual(p.configs(), []);
        const updates = p.calls().filter((c) => c[0] === 'consent' && c[1] === 'update');
        assert.deepEqual(updates, [['consent', 'update', { ad_storage: 'denied' }]], 'only an update that grants nothing is kept');
    });
}

test('signals that do not ask for privacy change nothing', () => {
    const p = page({ ga4: 'G-AAAA1111', a: true, now: true }, { gpc: false, dnt: '0', windowDnt: 'unspecified' });
    assert.equal(p.calls()[0][2].analytics_storage, 'granted');
    assert.deepEqual(p.loaded(), [`${GTAG}G-AAAA1111`]);
});

test('a privacy signal switched on after the page loaded still stops the next grant', () => {
    let gpc = false;
    const attr = JSON.stringify({ ads: 'AW-123456789', a: false, now: false }).replace(/"/g, '&quot;');
    const dom = new JSDOM(`<!doctype html><head><script data-sf-gtag="${attr}">${INIT}</script></head><body></body>`, {
        runScripts: 'dangerously',
        beforeParse(win) {
            Object.defineProperty(win.navigator, 'globalPrivacyControl', { configurable: true, get: () => gpc });
        },
    });
    const win = dom.window;
    const configs = () => Array.from(win.dataLayer, (args) => Array.from(args)).filter((c) => c[0] === 'config');

    gpc = true;
    win.gtag('consent', 'update', { ad_storage: 'granted' });
    assert.deepEqual(configs(), []);
    assert.deepEqual(Array.from(win.document.querySelectorAll('script[src]')), []);

    // and it stays on for the rest of the page, even if the signal flips back
    gpc = false;
    win.gtag('consent', 'update', { ad_storage: 'granted' });
    assert.deepEqual(configs(), []);
});

const TAP = { channel: 'zalo', placement: 'bar', device: 'phone', page_path: '/gioi-thieu', link_type: 'web' };
const tap = (p) => p.win.document.dispatchEvent(new p.win.CustomEvent('bs:contact-click', { detail: TAP }));
const events = (p) => p.calls().filter((c) => c[0] === 'event');

test('a tap on a contact button, where the website does not ask: one contact_click to the Analytics id alone', () => {
    const p = page({ ga4: 'G-AAAA1111', ads: 'AW-123456789', a: true, now: true });
    tap(p);
    assert.deepEqual(events(p), [['event', 'contact_click', { ...TAP, send_to: 'G-AAAA1111', transport_type: 'beacon' }]]);
});

test('a tap is left to the consent banner where the website asks, and tells nobody without Analytics', () => {
    for (const config of [{ ga4: 'G-AAAA1111', a: false, now: true }, { ads: 'AW-123456789', a: true, now: true }]) {
        const p = page(config);
        tap(p);
        assert.deepEqual(events(p), []);
    }
});

test('a browser that asks not to be tracked, from the start or by the moment of the tap: the tap tells nobody', () => {
    const asked = page({ ga4: 'G-AAAA1111', a: true, now: true }, { gpc: true });
    tap(asked);
    assert.deepEqual(events(asked), []);

    const later = page({ ga4: 'G-AAAA1111', a: true, now: true });
    later.win.doNotTrack = '1';
    tap(later);
    assert.deepEqual(events(later), []);
});

test('a tap whose sending fails raises no error in the page', () => {
    const p = page({ ga4: 'G-AAAA1111', a: true, now: true });
    const errors = [];
    p.win.addEventListener('error', (event) => { errors.push(event.message); event.preventDefault(); });
    p.win.dataLayer.push = () => { throw new Error('gtag.js failed'); };
    tap(p);
    assert.deepEqual(errors, []);
});
