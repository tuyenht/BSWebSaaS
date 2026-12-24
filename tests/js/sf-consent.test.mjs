// The consent banner's island (resources/js/sf-consent.js) on a page that also runs the Google tag's init
// script (GoogleTag::INIT, read from the PHP constant) and the bar's early script
// (StorefrontChrome::CONSENT_BAR_BOOT, read the same way): `node --test tests/js/sf-consent.test.mjs`. The
// markup mirrors theme::partials.consent-bar and consent; jsdom has no native <dialog>, so the island's own fallback opens
// and closes it (Esc and the focus ring of the real one are checked in a browser). The website's answer
// to a choice is the fetch stub's `status` ('hold' keeps the request waiting until the test answers it
// through `held`); a reload is counted, not done.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { adPixels } from '../../resources/js/sf-ad-pixels.js';
import { start } from '../../resources/js/sf-consent.js';

/** GoogleTag::INIT: the PHP string literals joined by `.` (as tests/js/sf-gtag-init.test.mjs reads it). */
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
        const end = php.indexOf(quote, i + 1);
        out += php.slice(i + 1, end);
        i = end + 1;
        while (/\s/.test(php[i])) i++;
        if (php[i] === ';') return out;
        i++;
    }
}

const INIT = initScript();

/** StorefrontChrome::CONSENT_BAR_BOOT: one single-quoted PHP literal holding the script byte for byte. */
function bootScript() {
    const php = readFileSync(new URL('../../app/Modules/Theme/Chrome/StorefrontChrome.php', import.meta.url), 'utf8');
    const m = /public const string CONSENT_BAR_BOOT = '([^']*)';/.exec(php);
    assert.ok(m, 'StorefrontChrome::CONSENT_BAR_BOOT not found');
    // no `\\` or `\'` in it, so the PHP literal is the script's bytes (the CSP hash covers exactly these)
    assert.doesNotMatch(m[1], /\\[\\']/);
    return m[1];
}

const BOOT = bootScript();
const ADS = 'AW-123456789';

/** The groups' names and the saved line's words, as lang/<locale>.json holds them (storefront.cookie.*). */
const WORDS = Object.fromEntries(['vi', 'en', 'ja', 'zh'].map((lang) => {
    const all = JSON.parse(readFileSync(new URL(`../../lang/${lang}.json`, import.meta.url), 'utf8'));
    return [lang, (part) => all[`storefront.cookie.${part}`]];
}));

const groupHtml = (group, name = group) => `<div class="sf-cookie-dlg__group"><p id="sf-cookie-g-${group}">${name}</p>
    <button type="button" class="sf-cookie-sw" role="switch" aria-checked="false" aria-labelledby="sf-cookie-g-${group}" data-sf-consent-group="${group}" data-on="Bật" data-off="Tắt"><span>Tắt</span><span class="sf-cookie-sw__track"></span></button></div>`;

const failedHtml = (say) => `<div class="sf-cookie__alert" role="alert"><p data-sf-consent-failed hidden><span data-plain="${say('failed')}" data-mixed="${say('failed_mixed')}">${say('failed')}</span></p></div>`;

const VERSION = 'default-aaaaaaaaaaaa';
const KEY_B = 'B'.repeat(24);
/** The island's memo for a visitor $key. */
const memoOf = (key = KEY_B) => ({ k: key });
/** The `__Host-bs_consent` value of a choice ($digits: analytics, ads, functional) answering $notices. */
const V = (digits, notices = [`vi:${VERSION}`]) => `v2.${digits}.${notices.join('~')}`;
/** The cookie a page at $url keeps the choice in: `__Host-bs_consent` over HTTPS, `bs_consent` over plain HTTP. */
const ownName = (url) => (url.startsWith('http:') ? 'bs_consent' : '__Host-bs_consent');
/** Lets the island's awaited answer and what follows it run. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * A page with the banner for $groups (and the Google tag for Ads), for a visitor with $cookie / $memo /
 * $gpc / $others (more cookies); $status is what the website answers a choice (a number, 'offline',
 * 'abort' or 'hold'); $platform marks a platform subdomain (`s`); $view, when given, is all the page can read of its cookies; $bar false is the page of a visitor with a session (no bar, the dialog only); $wait is how
 * long a grant waits for its answer; $look how long after writing it the newest press is read again (none unless a test asks); $jar another page's `jar`: this one is a second tab of that browser; $inert marks the admin's preview of the notice (`i`); $boot false leaves out the bar's early script (a browser that blocked
 * it), $observer is the page's ResizeObserver, $sizes gives elements a place and a height by class name, $strip is the height of the phone's bottom contact strip on the page (0: printed, not shown), and $run false never starts the island (what the early script alone did).
 * $google false leaves the Google tag out, $ga4 adds an Analytics id to it; $pixels is the page's ad pixels (`x`), whose own file is `fetched`
 * through $code (default: it arrives, as the built file hands itself over); $clears marks a page of a website
 * with pixels on its own domain (`t`), the pages that may not run them included.
 */
function page({ groups = ['analytics', 'ads'], lang = 'vi', version = VERSION, cookie, memo, gpc, status = 204, bar = true, others = [], url = 'https://a.test/', said, wait, cleanup, view, platform, inert, strip, observer, sizes, stacked, boot = true, run = true, google = true, ga4, look = 0, jar, pixels, clears = pixels !== undefined, code } = {}) {
    const say = WORDS[lang] ?? WORDS.vi;
    const cfg = JSON.stringify({ l: lang, v: version, p: '/_consent', g: groups, ...(cleanup ? { c: cleanup } : {}), ...(platform ? { s: 1 } : {}), ...(inert ? { i: 1 } : {}), ...(clears ? { t: 1 } : {}), ...(pixels ? { x: pixels, u: '/build/pixels.js' } : {}) }).replace(/"/g, '&quot;');
    const tag = JSON.stringify({ ...(ga4 ? { ga4 } : {}), ads: ADS, a: false, now: false }).replace(/"/g, '&quot;');
    const dom = new JSDOM(
        `<!doctype html><head>${google ? `<script data-sf-gtag="${tag}">${INIT}</script>` : '<script></script>'}</head><body>
<a class="sf-skip" href="#main">Bỏ qua</a>
${bar ? `<div class="sf-cookie" role="region" aria-label="Thông báo cookie" data-sf-consent-bar hidden>
  <div class="sf-cookie__text"><p class="sf-cookie__title">Website dùng cookie</p><p class="sf-cookie__body" style="line-height: 21px">Cookie <a href="/chinh-sach">Chính sách</a></p>
  ${failedHtml(say)}</div>
  <div class="sf-cookie__actions"${stacked ? ' style="flex-direction: column"' : ''}><button type="button" data-sf-consent-do="options">Tùy chọn</button>
  <button type="button" data-sf-consent-do="reject">Từ chối</button>
  <button type="button" data-sf-consent-do="accept">Đồng ý</button></div>
</div>
${boot ? `<script data-sf-consent-boot="${lang}:${version}"${platform ? ' data-s' : ''}>${BOOT}</script>` : ''}` : ''}
<header>h</header><main id="main" tabindex="-1">m</main>
<footer><button type="button" data-sf-consent-open>Cài đặt cookie</button></footer>
<div class="sf-cookie-room" hidden></div>
<dialog class="sf-cookie-dlg" id="sf-cookie-dlg" data-sf-consent="${cfg}">
  <div data-sf-consent-scroll><button type="button" data-sf-consent-do="close" aria-label="Đóng">×</button>
  ${failedHtml(say)}
  ${groups.includes('ads') ? '<p data-sf-consent-gpc hidden>GPC</p>' : ''}
  <p id="sf-cookie-g-necessary">${say('necessary')}</p>
  <button type="button" role="switch" aria-checked="true" disabled>Luôn bật</button>
  ${groups.map((group) => groupHtml(group, say(group))).join('')}
  </div>
  <template data-sf-consent-busy><svg class="sf-cookie__spin"></svg><span>${say('saving')}</span></template>
  <button type="button" data-sf-consent-do="reject">Từ chối</button>
  <button type="button" data-sf-consent-do="save">Lưu lựa chọn</button>
  <button type="button" data-sf-consent-do="accept">Đồng ý tất cả</button>
</dialog>
<div class="sf-cookie-toast" role="status"><span class="sf-cookie-toast__box" hidden><span data-all="${say('saved_all')}" data-choice="${say('saved_choice')}">${say('saved_none')}</span></span><span class="sf-cookie-toast__box" hidden><span>${say('blocked')}</span></span></div>
<div class="sf-cookie-toast" role="alert"><div data-sf-consent-lost hidden><span data-plain="${say('failed_closed')}" data-mixed="${say('failed_closed_mixed')}">${say('failed_closed')}</span><button type="button" aria-label="${say('failed_close')}">×</button></div></div>
${strip === undefined ? '' : '<div class="sf-fc-bar sf-fc-bar--ghost"></div><nav class="sf-fc-bar"></nav>'}
</body>`,
        {
            url,
            cookieJar: jar,
            runScripts: 'dangerously',
            beforeParse(win) {
                // jsdom lays nothing out: $sizes gives offsetTop and offsetHeight by class name, in place before the early script runs
                for (const name of sizes === undefined ? [] : ['offsetTop', 'offsetHeight']) {
                    Object.defineProperty(win.HTMLElement.prototype, name, { configurable: true, get() { const size = sizes[this.className]?.[name] ?? 0; return typeof size === 'function' ? size(this) : size; } });
                }
                if (gpc !== undefined) Object.defineProperty(win.navigator, 'globalPrivacyControl', { configurable: true, get: () => gpc });
                if (cookie !== undefined) win.document.cookie = `${ownName(url)}=${cookie}; Path=/${url.startsWith('http:') ? '' : '; Secure'}`;
                for (const other of others) win.document.cookie = other;
                if (memo !== undefined) win.localStorage.setItem('bs_consent', JSON.stringify(memo));
                if (said !== undefined) win.sessionStorage.setItem('bs_consent_said', said);
                if (view !== undefined) Object.defineProperty(win.document, 'cookie', { configurable: true, get: () => view, set: () => {} });
            },
        },
    );
    const win = dom.window;
    const posts = [];
    const answer = { status };
    // requests kept waiting ('hold'): answer one with held[i].resolve(status); the stub ignores its abort
    // signal, as a response already on its way would
    const held = [];
    win.fetch = (url, init) => {
        posts.push({ url, ...init, body: JSON.parse(init.body) });
        if (answer.status === 'hold') {
            return new Promise((resolve) => held.push({ resolve: (code) => resolve({ ok: code < 300, status: code }) }));
        }
        if (answer.status === 'offline' || answer.status === 'abort') {
            return Promise.reject(answer.status === 'abort' ? new win.DOMException('The user aborted a request.', 'AbortError') : new TypeError('Failed to fetch'));
        }
        return Promise.resolve({ ok: answer.status < 300, status: answer.status });
    };
    win.ResizeObserver = observer;
    if (strip !== undefined) {
        const nav = win.document.querySelector('nav.sf-fc-bar');
        nav.getBoundingClientRect = () => ({ height: strip.now });
    }
    const reloads = [];
    const fetched = [];
    const arrive = async (address) => {
        fetched.push(address);
        await (code ?? (() => {}))(win);
        win.sfAdPixels = adPixels;
    };
    const go = () => start(win, { code: arrive, look, reload: () => reloads.push(win.document.cookie), ...(wait === undefined ? {} : { wait }) });
    if (run) {
        go();
    }
    const d = win.document;
    const $ = (selector) => d.querySelector(selector);
    const click = async (selector) => {
        $(selector).dispatchEvent(new win.MouseEvent('click', { bubbles: true }));
        await settle();
    };
    const configs = () => Array.from(win.dataLayer, (args) => Array.from(args)).filter((c) => c[0] === 'config').map((c) => c[1]);
    const updates = () => JSON.parse(JSON.stringify(Array.from(win.dataLayer, (args) => Array.from(args)).filter((c) => c[0] === 'consent' && c[1] === 'update').map((c) => c[2])));
    const consentCookie = () => new RegExp(`(?:^|; )${ownName(url)}=([^;]*)`).exec(d.cookie)?.[1] ?? null;
    /** The saved line's words while it shows, or null. */
    const line = () => [...d.querySelectorAll('.sf-cookie-toast__box')].find((box) => !box.hidden)?.textContent ?? null;
    const memoNow = () => JSON.parse(win.localStorage.getItem('bs_consent'));

    return { win, d, go, jar: dom.cookieJar, $, click, posts, held, configs, updates, consentCookie, line, memoNow, answer, reloads, fetched, bar: $('.sf-cookie'), dialog: $('#sf-cookie-dlg') };
}

test('no choice yet: the bar shows right after the skip link, and the Ads tag stays held', () => {
    const p = page();

    assert.equal(p.bar.hidden, false);
    assert.equal(p.d.querySelector('.sf-skip').nextElementSibling, p.bar, 'the next stop for Tab');
    assert.equal(p.$('.sf-cookie-room').hidden, false);
    assert.match(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), /^\d+px$/);
    assert.deepEqual(p.configs(), [], 'Ads is configured only after a grant');
    assert.deepEqual(p.updates(), []);
    assert.equal(p.consentCookie(), null);
    assert.equal(p.posts.length, 0);
});

test('«Đồng ý»: recorded first, then the cookie, the Ads tag configured at once, the bar gone', async () => {
    const p = page();
    const clicked = p.click('.sf-cookie [data-sf-consent-do="accept"]');

    // nothing is granted before the website has answered
    assert.equal(p.posts.length, 1);
    assert.equal(p.consentCookie(), null);
    assert.deepEqual(p.configs(), []);
    assert.equal(p.bar.hidden, false);
    await clicked;

    // functional is not offered on this page (no tool needs it), so it is not granted
    assert.equal(p.consentCookie(), V('110'));
    assert.deepEqual(p.updates(), [{ ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted', analytics_storage: 'granted' }]);
    assert.deepEqual(p.configs(), [ADS]);
    assert.equal(p.bar.hidden, true);
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), '');
    assert.equal(p.line(), 'Đã lưu: cho phép mọi loại cookie.');
    assert.equal(p.consentCookie(), V('110'), 'with the notice it answered, for this language');
    assert.equal(p.reloads.length, 0);

    const [post] = p.posts;
    assert.equal(post.url, '/_consent');
    assert.equal(post.method, 'POST');
    assert.equal(post.credentials, 'omit');
    assert.equal(post.keepalive, true);
    assert.equal(post.headers['Content-Type'], 'text/plain');
    assert.match(post.body.visitor_key, /^[A-Za-z0-9_-]{22,64}$/);
    assert.deepEqual(p.memoNow(), { k: post.body.visitor_key }, 'storage keeps the key alone');
    assert.deepEqual({ ...post.body, visitor_key: 'k' }, { visitor_key: 'k', locale: 'vi', version: VERSION, source: 'banner', gpc: false, choices: { analytics: true, ads: true, functional: false } });
});

for (const [answer, status] of [['too many choices from this address (429)', 429], ['refused as sent from another site (403)', 403], ['no network', 'offline'], ['a server error (500)', 500]]) {
    test(`a grant the website did not record (${answer}) grants nothing, and the bar stays`, async () => {
        const p = page({ status });
        await p.click('.sf-cookie [data-sf-consent-do="accept"]');

        assert.equal(p.posts.length, 1);
        assert.equal(p.consentCookie(), null);
        assert.deepEqual(p.updates(), []);
        assert.deepEqual(p.configs(), []);
        assert.equal(p.bar.hidden, false);
        assert.equal(p.memoNow(), null);
        assert.equal(p.reloads.length, 0);

        // from the dialog too: it stays open with the visitor's switches
        await p.click('.sf-cookie [data-sf-consent-do="options"]');
        await p.click('[data-sf-consent-group="analytics"]');
        await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
        assert.equal(p.consentCookie(), null);
        assert.ok(p.dialog.hasAttribute('open'));
        assert.equal(p.$('[data-sf-consent-group="analytics"]').getAttribute('aria-checked'), 'true');

        // once the website records it, the same click counts
        p.answer.status = 204;
        await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
        assert.equal(p.consentCookie(), V('100'));
        assert.equal(p.bar.hidden, true);
    });
}

test('a grant under a notice the website no longer shows (422) writes nothing and reloads once to ask again', async () => {
    const p = page({ status: 422 });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');

    assert.equal(p.consentCookie(), null);
    assert.deepEqual(p.configs(), []);
    assert.equal(p.reloads.length, 1);
    assert.equal(p.memoNow(), null);

    // a kept copy that still carries the same notice is not reloaded again: the bar stays
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.reloads.length, 1);
    assert.equal(p.bar.hidden, false);
    assert.equal(p.consentCookie(), null);
});

test('the same grant clicked again while it waits for its answer is sent once', async () => {
    const p = page();
    const first = p.click('.sf-cookie [data-sf-consent-do="accept"]');
    p.$('.sf-cookie [data-sf-consent-do="accept"]').dispatchEvent(new p.win.MouseEvent('click', { bubbles: true }));
    await first;

    assert.equal(p.posts.length, 1);
    assert.equal(p.posts[0].signal.aborted, false);
    assert.equal(p.consentCookie(), V('110'));
});

test('a refusal while a grant waits takes effect at once; the grant is aborted, and its late 2xx is ignored', async () => {
    const p = page({ status: 'hold' });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.consentCookie(), null, 'the grant waits');

    p.answer.status = 'offline';
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(p.posts.length, 2, 'the refusal is sent too');
    assert.equal(p.posts[0].signal.aborted, true, 'the waiting grant is aborted');
    assert.equal(p.consentCookie(), V('000'));
    assert.equal(p.bar.hidden, true);

    // the website records the grant after all, and answers late
    p.held[0].resolve(204);
    await settle();
    assert.equal(p.consentCookie(), V('000'));
    assert.deepEqual(p.configs(), [], 'Ads never starts');
    assert.deepEqual(p.updates(), [{ ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' }]);
    assert.match(p.memoNow().k, /^[A-Za-z0-9_-]{22,64}$/);
});

test('a different grant while one waits replaces it: only the newest answer counts', async () => {
    const p = page({ status: 'hold' });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    await p.click('.sf-cookie [data-sf-consent-do="options"]');
    await p.click('[data-sf-consent-group="analytics"]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
    assert.equal(p.posts.length, 2);
    assert.equal(p.posts[0].signal.aborted, true);

    p.held[1].resolve(204);
    await settle();
    p.held[0].resolve(204);
    await settle();
    assert.equal(p.consentCookie(), V('100'), 'the analytics-only choice, not the earlier «accept all»');
    assert.deepEqual(p.configs(), []);
});

test('a grant with no answer in time grants nothing; its request is aborted and a later answer is ignored', async () => {
    const p = page({ status: 'hold', wait: 20 });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    await new Promise((resolve) => setTimeout(resolve, 60));

    assert.equal(p.posts[0].signal.aborted, true);
    assert.equal(p.consentCookie(), null);
    assert.deepEqual(p.configs(), []);
    assert.equal(p.bar.hidden, false);

    p.held[0].resolve(204);
    await settle();
    assert.equal(p.consentCookie(), null);
    assert.equal(p.memoNow(), null);

    // asking again sends again
    p.answer.status = 204;
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.consentCookie(), V('110'));
});

test('«Từ chối»: written at once, nothing granted, nothing configured, the saved line for 4 seconds', async () => {
    const p = page({ status: 'offline' });
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');

    assert.equal(p.consentCookie(), V('000'));
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), [{ ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' }]);
    assert.equal(p.bar.hidden, true);
    assert.equal(p.line(), 'Đã lưu: chỉ dùng cookie cần thiết.');
    assert.deepEqual(p.posts[0].body.choices, { analytics: false, ads: false, functional: false });
    assert.equal(p.posts[0].body.source, 'banner');
    assert.equal(p.reloads.length, 0, 'nothing was granted, nothing to unload');
});

test('Global Privacy Control: «Đồng ý» never grants Advertising, the tag stays held, and the line names only what was allowed', async () => {
    const p = page({ gpc: true });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');

    assert.equal(p.consentCookie(), V('100'));
    assert.deepEqual(p.configs(), []);
    assert.equal(p.posts[0].body.gpc, true);
    assert.deepEqual(p.posts[0].body.choices, { analytics: true, ads: false, functional: false });
    assert.equal(p.line(), 'Đã lưu lựa chọn: Cần thiết + Đo lường.');

    // where Advertising is all the page offers, nothing was allowed at all
    const adsOnly = page({ gpc: true, groups: ['ads'] });
    await adsOnly.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(adsOnly.line(), 'Đã lưu: chỉ dùng cookie cần thiết.');
});

test('a group the page does not offer is never granted', async () => {
    const p = page({ groups: ['analytics'] });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');

    assert.equal(p.consentCookie(), V('100'));
    assert.deepEqual(p.configs(), []);
});

test('a returning visitor who answered this notice: no bar, and their choice reaches the tag on load', () => {
    const granted = page({ cookie: V('010'), memo: memoOf() });
    assert.equal(granted.bar.hidden, true);
    assert.deepEqual(granted.configs(), [ADS]);
    assert.equal(granted.posts.length, 0);

    const refused = page({ cookie: V('000'), memo: memoOf() });
    assert.equal(refused.bar.hidden, true);
    assert.deepEqual(refused.configs(), []);
});

test('a new notice is asked again, per language: an older version of this language is no choice, and the cookie is left as it is', () => {
    const old = V('110', ['vi:default-000000000000', `en:${VERSION}`]);
    const stale = page({ cookie: old, memo: memoOf() });
    assert.equal(stale.bar.hidden, false);
    assert.deepEqual(stale.configs(), [], 'an answer to older words no longer counts');
    assert.deepEqual(stale.updates(), []);
    assert.equal(stale.consentCookie(), old, 'the website itself trusts it only for the notice it shows now');
});

test('a choice made only on another language’s page, or naming no notice, is no choice here; the cookie stays', () => {
    for (const cookie of [V('110', [`en:${VERSION}`]), 'v1.110', 'v2.110.', V('110', [`vi-x:${VERSION}`])]) {
        const p = page({ cookie, memo: memoOf() });
        assert.equal(p.bar.hidden, false, cookie);
        assert.deepEqual(p.configs(), [], 'a cookie alone grants nothing');
        assert.deepEqual(p.updates(), []);
        assert.equal(p.consentCookie(), cookie, 'not deleted: it may be another language’s answer');
    }
});

test('vi → en → vi: a visit to another language neither asks again on return nor drops the choice', async () => {
    const vi = page();
    await vi.click('.sf-cookie [data-sf-consent-do="accept"]');
    const chosen = vi.consentCookie();
    assert.equal(chosen, V('110'));

    // the English page has its own notice: not answered there, so the bar asks and nothing is granted
    const en = page({ lang: 'en', version: 'en-1', cookie: chosen, memo: vi.memoNow() });
    assert.equal(en.bar.hidden, false);
    assert.deepEqual(en.configs(), []);
    assert.deepEqual(en.updates(), []);
    assert.equal(en.consentCookie(), chosen, 'the Vietnamese answer is left alone');

    // back on a Vietnamese page: the choice still counts, with no question
    const back = page({ cookie: en.consentCookie(), memo: en.memoNow() });
    assert.equal(back.bar.hidden, true);
    assert.deepEqual(back.configs(), [ADS]);
    assert.deepEqual(back.updates(), [{ ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted', analytics_storage: 'granted' }]);
    assert.equal(back.posts.length, 0);
});

test('answering on another language’s page: the same or less keeps the other answers, more answers that notice alone', async () => {
    // the same choice in English: both languages answered
    const same = page({ lang: 'en', version: 'en-1', cookie: V('110'), memo: memoOf() });
    await same.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(same.consentCookie(), V('110', ['en:en-1', `vi:${VERSION}`]));
    assert.equal(same.posts[0].body.visitor_key, KEY_B);
    const viAgain = page({ cookie: same.consentCookie() });
    assert.equal(viAgain.bar.hidden, true);
    assert.deepEqual(viAgain.configs(), [ADS]);

    // a refusal in English takes the grant back on the Vietnamese pages too
    const refused = page({ lang: 'en', version: 'en-1', cookie: V('110'), status: 'offline' });
    await refused.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(refused.consentCookie(), V('000', ['en:en-1', `vi:${VERSION}`]));
    const viRefused = page({ cookie: refused.consentCookie() });
    assert.equal(viRefused.bar.hidden, true);
    assert.deepEqual(viRefused.configs(), []);

    // granting more in English than the Vietnamese answer did answers the English notice alone
    const more = page({ lang: 'en', version: 'en-1', cookie: V('100') });
    await more.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(more.consentCookie(), V('110', ['en:en-1']));
    assert.equal(page({ cookie: more.consentCookie() }).bar.hidden, false, 'asked again in Vietnamese');

    // answering again here replaces this language's older answer, and keeps the newest few
    const many = Array.from({ length: 9 }, (_, i) => `l${String.fromCharCode(97 + i)}:x`);
    const again = page({ cookie: V('110', ['vi:default-000000000000', ...many]) });
    await again.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(again.consentCookie(), V('000', [`vi:${VERSION}`, ...many.slice(0, 7)]));
});

const NO = { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' };

for (const [answer, status, wait] of [['429', 429], ['no network', 'offline'], ['no answer in time', 'hold', 5], ['aborted', 'abort']]) {
    test(`a grant on another language’s page that turns a group off (${answer}): the group goes from every language at once`, async () => {
        // all three granted on the Vietnamese pages; on an English page the visitor keeps Analytics alone
        const en = page({ lang: 'en', version: 'en-1', groups: ['analytics', 'ads', 'functional'], cookie: V('111'), memo: memoOf(), status, wait });
        await en.click('.sf-cookie [data-sf-consent-do="options"]');
        await en.click('[data-sf-consent-group="analytics"]');
        await en.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
        if (wait) await new Promise((resolve) => setTimeout(resolve, wait + 20));

        // the English grant was not recorded, yet Ads and Functional are gone from the Vietnamese answer
        assert.equal(en.consentCookie(), V('100'));
        assert.deepEqual(en.updates(), [NO], 'nothing granted on this page, Ads denied at once');
        assert.deepEqual(en.configs(), []);
        assert.equal(en.bar.hidden, false, 'the English notice is still to be answered');

        const vi = page({ groups: ['analytics', 'ads', 'functional'], cookie: en.consentCookie() });
        assert.equal(vi.bar.hidden, true);
        assert.deepEqual(vi.configs(), [], 'no Ads on the Vietnamese pages');
        assert.deepEqual(vi.updates(), [{ ...NO, analytics_storage: 'granted' }]);
    });
}

test('a grant on another language’s page that turns a group off, once recorded, answers both notices with what is left', async () => {
    const en = page({ lang: 'en', version: 'en-1', cookie: V('110'), memo: memoOf() });
    await en.click('.sf-cookie [data-sf-consent-do="options"]');
    await en.click('[data-sf-consent-group="analytics"]');
    await en.click('#sf-cookie-dlg [data-sf-consent-do="save"]');

    assert.equal(en.consentCookie(), V('100', ['en:en-1', `vi:${VERSION}`]));
    assert.equal(page({ cookie: en.consentCookie() }).bar.hidden, true);
});

test('everything off on another language’s page, while the website answers 429: the Vietnamese pages grant nothing either', async () => {
    const en = page({ lang: 'en', version: 'en-1', cookie: V('110'), memo: memoOf(), status: 429 });
    await en.click('.sf-cookie [data-sf-consent-do="options"]');
    await en.click('#sf-cookie-dlg [data-sf-consent-do="save"]');

    assert.equal(en.consentCookie(), V('000', ['en:en-1', `vi:${VERSION}`]));
    const vi = page({ cookie: en.consentCookie() });
    assert.equal(vi.bar.hidden, true);
    assert.deepEqual(vi.configs(), []);
    assert.deepEqual(vi.updates(), [NO]);
});

test('only this host’s `__Host-bs_consent` counts: a plain `bs_consent`, one another website planted on the shared parent domain included, grants nothing, and the refusal sticks', async () => {
    const url = 'https://b.baoson.net/';
    // what a sibling website (a.baoson.net) can write for every website under baoson.net
    const planted = [`bs_consent=${V('111')}; Path=/; Domain=baoson.net`, `__host-bs_consent=${V('111')}; Path=/; Secure; Domain=baoson.net`];
    const p = page({ url, others: [...planted, `__Host-bs_consent=${V('111')}; Path=/; Secure; Domain=baoson.net`, `bs_consent=${V('111')}; Path=/`], status: 'offline' });

    assert.equal(p.bar.hidden, false, 'asked: none of them is a choice');
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), []);
    assert.equal(p.consentCookie(), null, 'the browser refuses the prefixed name with a Domain');
    // this host's own plain copy goes on load; the parent domain's is left (it is not this website's to delete)
    assert.deepEqual(cookieNames(p), ['__host-bs_consent', 'bs_consent']);

    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(p.consentCookie(), V('000'));

    const next = page({ url, cookie: p.consentCookie(), others: planted });
    assert.equal(next.bar.hidden, true);
    assert.deepEqual(next.configs(), [], 'the refusal sticks');
    assert.deepEqual(next.updates(), [NO]);
});

// A customer's own domain before its HTTPS is on: the browser drops a `__Host-` cookie on a plain-HTTP
// page, so the choice is kept in a plain `bs_consent` for that host alone.
const KHACH = 'http://www.khach.vn/';

test('a page over plain HTTP: a refusal is kept for this host alone and sticks across pages', async () => {
    const p = page({ url: KHACH, status: 'offline' });
    assert.equal(p.bar.hidden, false);
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');

    assert.equal(p.consentCookie(), V('000'));
    const [mark, kept, ...more] = p.jar.getCookiesSync(KHACH);
    assert.deepEqual(more, [], 'no `__Host-` copy');
    assert.deepEqual([mark.key, mark.hostOnly, mark.maxAge], ['bs_consent_press', true, 60], 'the press, for a minute, for this host alone');
    assert.equal(kept.key, 'bs_consent');
    assert.equal(kept.hostOnly, true, 'no Domain: the parent domain and its other hosts never get it');
    assert.equal(kept.secure, false);
    assert.equal(kept.path, '/');
    assert.deepEqual(p.jar.getCookiesSync('http://shop.khach.vn/'), []);

    const next = page({ url: `${KHACH}gioi-thieu`, cookie: p.consentCookie() });
    assert.equal(next.bar.hidden, true, 'not asked again');
    assert.deepEqual(next.configs(), []);
    assert.deepEqual(next.updates(), [NO]);
    assert.equal(next.consentCookie(), V('000'), 'the plain cookie is this page’s own: kept');
});

test('a page over plain HTTP: a grant recorded by the website persists to the next page', async () => {
    const p = page({ url: KHACH });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.consentCookie(), V('110'));
    assert.deepEqual(p.configs(), [ADS]);

    const next = page({ url: `${KHACH}lien-he`, cookie: p.consentCookie() });
    assert.equal(next.bar.hidden, true);
    assert.deepEqual(next.configs(), [ADS]);
});

test('a page over plain HTTP: a second plain copy (one another host wrote on the parent domain) is no choice', () => {
    const p = page({ url: KHACH, cookie: V('000'), others: [`bs_consent=${V('111')}; Path=/; Domain=khach.vn`] });
    assert.equal(p.bar.hidden, false);
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), []);
});

test('a platform subdomain over plain HTTP never reads or keeps the plain name: a planted `bs_consent` grants nothing', async () => {
    const url = 'http://b.baoson.net/';
    // what a sibling website (a.baoson.net) can write for every website under baoson.net, alone
    const planted = `bs_consent=${V('111')}; Path=/; Domain=baoson.net`;
    // the same page without the flag would take it: the flag is what refuses it
    assert.deepEqual(page({ url, others: [planted] }).configs(), [ADS]);

    const p = page({ url, platform: true, others: [planted, `bs_consent=${V('111')}; Path=/`], status: 'offline' });
    assert.equal(p.bar.hidden, false, 'asked: the plain name is no choice here');
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), []);
    // this host's own plain copy goes on load; the parent domain's is left (it is not this website's)
    assert.deepEqual(p.jar.getCookiesSync(url).map((c) => [c.key, c.hostOnly]), [['bs_consent', false]]);

    // a refusal is never written under the plain name (the `__Host-` one cannot be kept over HTTP), but
    // it takes effect on this page
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.deepEqual(p.jar.getCookiesSync(url).map((c) => [c.key, c.hostOnly]), [['bs_consent', false]]);
    assert.equal(p.bar.hidden, true);
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), [NO]);
});

test('over HTTPS a plain `bs_consent` still grants nothing, planted on the parent domain or left by the HTTP pages', () => {
    const https = 'https://www.khach.vn/';
    const p = page({ url: https, others: [`bs_consent=${V('111')}; Path=/; Domain=khach.vn`, `bs_consent=${V('111')}; Path=/`] });
    assert.equal(p.bar.hidden, false);
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), []);
    // this host's own plain copy goes; the parent domain's stays (it is the parent's to delete)
    assert.deepEqual(p.jar.getCookiesSync(https).map((c) => [c.key, c.hostOnly]), [['bs_consent', false]]);
});

test('two cookies of the name (only a planted one can be the second) are no choice', () => {
    const p = page({ view: `__Host-bs_consent=${V('110')}; __Host-bs_consent=${V('000')}` });
    assert.equal(p.bar.hidden, false);
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), []);
});

test('the choice held on this page gives way to a newer cookie, even one that answers newer words', async () => {
    const p = page();
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.consentCookie(), V('110'));

    // another tab, on a Vietnamese page that already shows newer words, refused them
    p.d.cookie = `__Host-bs_consent=${V('000', ['vi:vi-2'])}; Path=/; Secure`;
    await p.click('[data-sf-consent-open]');
    assert.deepEqual([...p.dialog.querySelectorAll('[data-sf-consent-group]')].map((sw) => sw.getAttribute('aria-checked')), ['false', 'false']);
});

test('«Tùy chọn»: every switch off; turning one on and saving grants that group alone, from the banner', async () => {
    const p = page();
    await p.click('.sf-cookie [data-sf-consent-do="options"]');

    assert.ok(p.dialog.hasAttribute('open'));
    const switches = [...p.dialog.querySelectorAll('[data-sf-consent-group]')];
    assert.deepEqual(switches.map((sw) => sw.getAttribute('aria-checked')), ['false', 'false'], 'nothing pre-checked');

    await p.click('[data-sf-consent-group="ads"]');
    assert.equal(p.$('[data-sf-consent-group="ads"]').getAttribute('aria-checked'), 'true');
    assert.equal(p.$('[data-sf-consent-group="ads"]').textContent, 'Bật');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');

    assert.equal(p.consentCookie(), V('010'));
    assert.deepEqual(p.configs(), [ADS]);
    assert.equal(p.dialog.hasAttribute('open'), false);
    assert.equal(p.bar.hidden, true);
    assert.equal(p.posts[0].body.source, 'banner');
});

test('× closes the dialog with no change and gives focus back to what opened it', async () => {
    const p = page();
    const options = p.$('.sf-cookie [data-sf-consent-do="options"]');
    options.focus();
    await p.click('.sf-cookie [data-sf-consent-do="options"]');
    await p.click('[data-sf-consent-group="analytics"]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');

    assert.equal(p.dialog.hasAttribute('open'), false);
    assert.equal(p.consentCookie(), null);
    assert.equal(p.posts.length, 0);
    assert.equal(p.bar.hidden, false, 'the bar still asks');
    assert.equal(p.d.activeElement, options);
});

const GOOGLE_COOKIES = ['_ga=GA1.1.1.1; Path=/', '_ga_ABC123=GS1.1; Path=/', '_gid=GA1.1.2; Path=/', '_gcl_au=1.1.1; Path=/', 'other=1; Path=/'];
const cookieNames = (p) => p.d.cookie.split('; ').map((pair) => pair.split('=')[0]).filter((name) => name && !name.endsWith('bs_consent_press')).sort();

test('the footer link opens the dialog with the saved choice; refusing all of it is a withdrawal that deletes Google’s cookies and unloads the tag', async () => {
    const p = page({ cookie: V('110'), memo: memoOf(), others: GOOGLE_COOKIES, status: 'offline' });
    await p.click('[data-sf-consent-open]');

    assert.deepEqual([...p.dialog.querySelectorAll('[data-sf-consent-group]')].map((sw) => sw.getAttribute('aria-checked')), ['true', 'true']);
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');

    // written at once, whatever the website answers
    assert.equal(p.consentCookie(), V('000'));
    assert.equal(p.posts[0].body.source, 'withdraw');
    assert.equal(p.posts[0].body.visitor_key, KEY_B, 'the same visitor key');
    assert.deepEqual(p.updates().at(-1), { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' });
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', 'other']);
    assert.equal(p.reloads.length, 1, 'the page is loaded again, without the Google tag running');
    assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), '000', 'the saved line is said after the reload');
});

test('after that reload the page says the refusal was saved, once', () => {
    const p = page({ cookie: V('000'), memo: memoOf(), said: '000' });

    assert.equal(p.bar.hidden, true);
    assert.equal(p.$('.sf-cookie-toast__box').hidden, false);
    assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), null);
});

test('Google’s cookies go from this host only: a parent domain’s belong to the other websites under it', async () => {
    const p = page({
        url: 'https://shop.a.test/',
        cookie: V('100'),
        memo: memoOf(),
        others: ['_ga=GA1.1.1.1; Path=/; Domain=a.test', '_ga_X=1; Path=/; Domain=shop.a.test', '_gid=1; Path=/'],
    });
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', '_ga', '_ga_X', '_gid']);
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');

    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', '_ga'], 'the parent domain’s _ga stays');
    assert.equal(p.reloads.length, 1);

    // another website's cookies on the parent domain are no reason to reload a first refusal
    const fresh = page({ url: 'https://shop.a.test/', others: ['_ga=GA1.1.1.1; Path=/; Domain=a.test', '_gcl_au=1; Path=/; Domain=a.test'] });
    await fresh.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.deepEqual(cookieNames(fresh), ['__Host-bs_consent', '_ga', '_gcl_au']);
    assert.equal(fresh.reloads.length, 0);
    assert.equal(fresh.$('.sf-cookie-toast__box').hidden, false);
});

test('a customer’s own domain: a refusal also clears Google’s cookies left on its registrable domain', async () => {
    const others = ['_ga=GA1.1.1.1; Path=/; Domain=anvinh.vn', '_gcl_au=1; Path=/; Domain=anvinh.vn', '_gid=1; Path=/', 'other=1; Path=/; Domain=anvinh.vn'];
    const p = page({ url: 'https://www.anvinh.vn/', cleanup: ['anvinh.vn'], others, status: 'offline' });
    assert.deepEqual(cookieNames(p), ['_ga', '_gcl_au', '_gid', 'other']);
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');

    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', 'other'], 'only Google’s go, from the host and the website’s own domain');
    assert.equal(p.reloads.length, 1);

    // a name the page did not hand over, or one this host is not under, is never touched
    for (const cleanup of [undefined, ['other.vn'], ['nvinh.vn'], 'anvinh.vn']) {
        const q = page({ url: 'https://www.anvinh.vn/', cleanup, others: ['_ga=GA1.1.1.1; Path=/; Domain=anvinh.vn'] });
        await q.click('.sf-cookie [data-sf-consent-do="reject"]');
        assert.deepEqual(cookieNames(q), ['__Host-bs_consent', '_ga'], JSON.stringify(cleanup));
        assert.equal(q.reloads.length, 0);
    }
});

test('a platform subdomain: a refusal never touches the shared base domain', async () => {
    const others = ['_ga=GA1.1.1.1; Path=/; Domain=baoson.net', '_gcl_au=1; Path=/; Domain=baoson.net', '_gid=1; Path=/'];
    // the website names no clean-up domain for a platform subdomain (ConsentBanner)
    const p = page({ url: 'https://av1.baoson.net/', cookie: V('110'), memo: memoOf(), others });
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');

    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', '_ga', '_gcl_au'], 'the base domain’s cookies belong to every website under it');
});

test('every Google cookie of a group goes: _gat* with Analytics, _gac_* (including _gac_gb_*) with Ads', async () => {
    const others = ['_gat=1; Path=/', '_gat_UA123=1; Path=/', '_gac_UA-1-1=1.2; Path=/', '_gac_gb_ABC=1.2; Path=/', '_gacx=1; Path=/'];
    const p = page({ cookie: V('110'), memo: memoOf(), others });
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');

    // _gacx is not Google Ads' (no underscore after _gac)
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', '_gacx']);
});

for (const [answer, status] of [['recorded', 204], ['429', 429], ['no network', 'offline'], ['500', 500], ['no answer yet', 'hold']]) {
    test(`turning one granted group off takes effect at once (${answer}): the other is kept, the dropped group’s cookies go`, async () => {
        const p = page({ cookie: V('110'), memo: memoOf(), others: GOOGLE_COOKIES, status });
        await p.click('[data-sf-consent-open]');
        await p.click('[data-sf-consent-group="ads"]');
        await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');

        assert.equal(p.consentCookie(), V('100'));
        assert.deepEqual(p.updates().at(-1), { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'granted' });
        assert.equal(p.posts[0].body.source, 'settings');
        assert.deepEqual(p.posts[0].body.choices, { analytics: true, ads: false, functional: false });
        assert.deepEqual(cookieNames(p), ['__Host-bs_consent', '_ga', '_ga_ABC123', '_gid', 'other']);
        assert.equal(p.dialog.hasAttribute('open'), false);
        assert.equal(p.reloads.length, 1, 'the loaded Ads tag goes with the reload');
        assert.equal(p.line(), null, 'not said on the page that is going away');
        assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), '100', 'the page after the reload says what is on');
    });
}

test('a choice that grants one group and drops another: the drop takes effect at once, the grant only once recorded', async () => {
    const p = page({ cookie: V('100'), memo: memoOf(), others: GOOGLE_COOKIES, status: 'offline' });
    await p.click('[data-sf-consent-open]');
    await p.click('[data-sf-consent-group="analytics"]');
    await p.click('[data-sf-consent-group="ads"]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');

    // the website did not record it: Analytics is off all the same, Ads is not granted
    assert.equal(p.consentCookie(), V('000'));
    assert.deepEqual(p.updates().at(-1), { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' });
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', '_gcl_au', 'other']);
    assert.deepEqual(p.configs(), []);
    assert.ok(p.dialog.hasAttribute('open'), 'the dialog stays with the visitor’s switches');
    assert.equal(p.reloads.length, 0);

    // recorded: Ads is granted, and the page loads again without the Analytics tag
    p.answer.status = 204;
    await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
    assert.equal(p.consentCookie(), V('010'));
    assert.deepEqual(p.configs(), [ADS]);
    assert.equal(p.reloads.length, 1);
});

test('a refusal under a new notice still clears cookies left by a grant under the old one', async () => {
    const p = page({ cookie: V('110', ['vi:default-000000000000']), memo: memoOf(), others: GOOGLE_COOKIES });
    assert.equal(p.bar.hidden, false, 'the old answer does not count');
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');

    assert.equal(p.posts[0].body.source, 'banner', 'a first answer to this notice');
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', 'other']);
    assert.equal(p.consentCookie(), V('000'), 'the answer to the new notice replaces the old one');
    assert.equal(p.reloads.length, 1);
});

test('a visitor with a session: no bar, but the footer link opens the dialog and can withdraw', async () => {
    const p = page({ bar: false, cookie: V('110'), memo: memoOf(), others: GOOGLE_COOKIES });
    assert.equal(p.$('.sf-cookie'), null);
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), '');

    await p.click('[data-sf-consent-open]');
    assert.ok(p.dialog.hasAttribute('open'));
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');

    assert.equal(p.consentCookie(), V('000'));
    assert.equal(p.posts[0].body.source, 'withdraw');
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', 'other']);

    const fresh = page({ bar: false });
    assert.equal(fresh.posts.length, 0);
    assert.equal(fresh.consentCookie(), null);
});

test('under GPC the dialog locks Advertising off and says why', async () => {
    const p = page({ gpc: true, cookie: V('110'), memo: memoOf() });
    await p.click('[data-sf-consent-open]');

    const ads = p.$('[data-sf-consent-group="ads"]');
    assert.equal(ads.disabled, true);
    assert.equal(ads.getAttribute('aria-checked'), 'false');
    assert.equal(p.$('[data-sf-consent-gpc]').hidden, false);
    await p.click('[data-sf-consent-group="ads"]');
    assert.equal(ads.getAttribute('aria-checked'), 'false');
});

test('Tab and Shift+Tab go round the dialog', async () => {
    const p = page();
    await p.click('.sf-cookie [data-sf-consent-do="options"]');
    const items = [...p.dialog.querySelectorAll('button')].filter((b) => !b.disabled && !b.closest('[hidden]'));
    const first = items[0];
    const last = items[items.length - 1];

    last.focus();
    const forward = new p.win.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
    last.dispatchEvent(forward);
    assert.equal(forward.defaultPrevented, true);
    assert.equal(p.d.activeElement, first);

    const back = new p.win.KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true });
    first.dispatchEvent(back);
    assert.equal(p.d.activeElement, last);
});

const blockStorage = (win) => Object.defineProperty(win, 'localStorage', { configurable: true, get: () => { throw new Error('blocked'); } });

test('no storage: the choice is still written and recorded, with a fresh key, and counts on the next page', async () => {
    const p = page();
    blockStorage(p.win);
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');

    assert.equal(p.consentCookie(), V('110'));
    assert.match(p.posts[0].body.visitor_key, /^[A-Za-z0-9_-]{22,64}$/);

    // the next page: the cookie names the notice it answers, so no storage is needed to match it
    const next = page({ cookie: p.consentCookie() });
    assert.equal(next.bar.hidden, true);
    assert.deepEqual(next.configs(), [ADS]);
});

test('no storage and no cookie kept: a grant recorded on this page counts on it, so turning it off is at once', async () => {
    const p = page();
    blockStorage(p.win);
    // a browser that keeps no cookie for the website: writes are dropped
    Object.defineProperty(p.d, 'cookie', { configurable: true, get: () => '', set: () => {} });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.deepEqual(p.configs(), [ADS], 'granted once recorded');
    assert.equal(p.bar.hidden, true);

    // the dialog shows what took effect here
    p.answer.status = 'offline';
    await p.click('[data-sf-consent-open]');
    assert.deepEqual([...p.dialog.querySelectorAll('[data-sf-consent-group]')].map((sw) => sw.getAttribute('aria-checked')), ['true', 'true']);

    // Advertising off, with no network: no proof needed, the Google tag is told at once
    await p.click('[data-sf-consent-group="ads"]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
    assert.equal(p.posts.length, 2);
    assert.deepEqual(p.updates().at(-1), { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'granted' });
    assert.equal(p.dialog.hasAttribute('open'), false);
    assert.equal(p.reloads.length, 1, 'the loaded Ads tag goes with the reload');
});

// The bar's early script (StorefrontChrome::CONSENT_BAR_BOOT) copies only the island's show-or-hide
// decision; one table of cookie cases runs against both, alone and together.
const BOOT_CASES = [
    { name: 'no cookie', shown: true },
    { name: 'answered this notice', cookie: V('110'), shown: false },
    { name: 'answered this notice among other languages’', cookie: V('000', ['en:en-1', `vi:${VERSION}`]), shown: false },
    { name: 'answered another language only', cookie: V('110', [`en:${VERSION}`]), shown: true },
    { name: 'answered an older version of this notice', cookie: V('110', ['vi:default-bbbbbbbbbbbb']), shown: true },
    { name: 'a notice that only starts like this one', cookie: V('110', [`vi:${VERSION}x`]), shown: true },
    { name: 'expired (the browser no longer sends it)', others: [`__Host-bs_consent=${V('110')}; Path=/; Secure; Expires=Thu, 01 Jan 1970 00:00:00 GMT`], shown: true },
    { name: 'malformed: two digits', cookie: `v2.11.vi:${VERSION}`, shown: true },
    { name: 'malformed: a digit other than 0 or 1', cookie: `v2.120.vi:${VERSION}`, shown: true },
    { name: 'malformed: an older format', cookie: `v1.110.vi:${VERSION}`, shown: true },
    { name: 'malformed: no notice named', cookie: 'v2.110.', shown: true },
    { name: 'malformed: anything else', cookie: 'yes', shown: true },
    { name: 'two cookies of the name', view: `__Host-bs_consent=${V('110')}; __Host-bs_consent=${V('110')}`, shown: true },
    { name: 'plain HTTP: the plain name answered', url: 'http://www.khach.vn/', cookie: V('110'), shown: false },
    { name: 'plain HTTP: only the `__Host-` name answered', url: 'http://www.khach.vn/', view: `__Host-bs_consent=${V('110')}`, shown: true },
    { name: 'HTTPS: only the plain name answered', others: [`bs_consent=${V('110')}; Path=/`], shown: true },
    { name: 'platform subdomain over plain HTTP: only the plain name answered', url: 'http://b.baoson.net/', platform: true, others: [`bs_consent=${V('110')}; Path=/`], shown: true },
    { name: 'platform subdomain over plain HTTP: the `__Host-` name answered', url: 'http://b.baoson.net/', platform: true, view: `__Host-bs_consent=${V('110')}`, shown: false },
];

// the bar is as tall as the height it was given, so reading it before that height is set gives another number
const SIZES = { 'sf-cookie__title': { offsetTop: 14 }, 'sf-cookie__body': { offsetTop: 42 }, 'sf-cookie__actions': { offsetHeight: 90 }, 'sf-cookie': { offsetHeight: (bar) => parseFloat(bar.style.getPropertyValue('--sf-cookie-min') || '128') + 43 } };
for (const { name, shown, ...rest } of BOOT_CASES) {
    const setup = { ...rest, sizes: SIZES };
    test(`the early script and the island agree on the bar: ${name}`, () => {
        const early = page({ ...setup, run: false });
        const island = page({ ...setup, boot: false });
        const both = page(setup);

        assert.equal(early.bar.hidden, !shown, 'the early script alone');
        assert.equal(island.bar.hidden, !shown, 'the island alone');
        assert.equal(both.bar.hidden, !shown, 'both');
        // the early script measures the bar it shows (the floating buttons move above it in the same frame)
        assert.equal(early.d.documentElement.style.getPropertyValue('--sf-consent-h'), shown ? '203px' : '');
        assert.equal(early.bar.style.getPropertyValue('--sf-cookie-min'), shown ? '160px' : '', '28 for the title, 2 × 21, 90 for the buttons');
        assert.equal(early.bar.style.getPropertyValue('--sf-cookie-min'), island.bar.style.getPropertyValue('--sf-cookie-min'), 'the same sum');
        assert.equal(early.bar.hasAttribute('data-sf-consent-wait'), shown, 'it keeps taps only on a bar it shows');
        assert.equal(both.bar.hasAttribute('data-sf-consent-wait'), false, 'the island takes over');
    });
}

test('a tap on «Từ chối» before the island attached is kept and carried out once it does', async () => {
    const p = page({ run: false });
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(p.bar.getAttribute('data-sf-consent-wait'), 'reject');
    assert.equal(p.consentCookie(), null);

    p.go();
    await settle();
    assert.equal(p.consentCookie(), V('000'));
    assert.equal(p.posts.length, 1);
    assert.equal(p.posts[0].body.source, 'banner');
    assert.equal(p.bar.hidden, true);
    assert.equal(p.bar.hasAttribute('data-sf-consent-wait'), false);
});

test('an early «Đồng ý» counts only once the website records it, like a tap after the island attached', async () => {
    const p = page({ run: false });
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    // a later tap replaces the one kept: the newest decides
    assert.equal(p.bar.getAttribute('data-sf-consent-wait'), 'accept');

    p.go();
    await settle();
    assert.equal(p.posts.length, 1);
    assert.deepEqual(p.posts[0].body.choices, { analytics: true, ads: true, functional: false });
    assert.equal(p.consentCookie(), V('110'));
    assert.deepEqual(p.configs(), [ADS]);
});

test('an early «Tùy chọn» opens the dialog once the island attached; the link in the bar is never kept', async () => {
    const p = page({ run: false });
    await p.click('.sf-cookie a');
    assert.equal(p.bar.getAttribute('data-sf-consent-wait'), '');
    await p.click('.sf-cookie [data-sf-consent-do="options"]');

    p.go();
    assert.equal(p.dialog.hasAttribute('open'), true);
    assert.equal(p.posts.length, 0);
});

test('the island is the judge: a bar the early script showed goes when a choice for this notice is found, and an early grant on it is dropped', async () => {
    const p = page({ run: false });
    assert.equal(p.bar.hidden, false);
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    // a choice the early script did not see (made in another tab meanwhile)
    p.d.cookie = `__Host-bs_consent=${V('000')}; Path=/; Secure`;

    p.go();
    await settle();
    assert.equal(p.bar.hidden, true);
    assert.equal(p.$('.sf-cookie-room').hidden, true);
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), '');
    assert.equal(p.posts.length, 0, 'nothing granted from a bar the visitor should not have seen');
    assert.deepEqual(p.updates(), [NO]);
    assert.equal(p.consentCookie(), V('000'));
});

test('an early «Từ chối» is carried out even when a choice found meanwhile hides the bar: a refusal grants nothing', async () => {
    const p = page({ run: false });
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    // another tab granted everything meanwhile
    p.d.cookie = `__Host-bs_consent=${V('110')}; Path=/; Secure`;

    p.go();
    await settle();
    assert.equal(p.posts.length, 1, 'the refusal is sent');
    assert.deepEqual(p.posts[0].body.choices, { analytics: false, ads: false, functional: false });
    assert.equal(p.posts[0].body.source, 'withdraw');
    assert.equal(p.consentCookie(), V('000'));
    // the other tab's grant is never passed on first: the only update is the refusal
    assert.deepEqual(p.updates(), [NO]);
    assert.equal(p.bar.hidden, true);
    assert.equal(p.bar.hasAttribute('data-sf-consent-wait'), false);
});

test('an early «Từ chối» that reloads the page keeps «Đã lưu» for the page after the reload', async () => {
    const p = page({ run: false, memo: memoOf() });
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    // another tab granted everything meanwhile, so this page runs Google's tag for groups now refused
    p.d.cookie = `__Host-bs_consent=${V('110')}; Path=/; Secure`;

    p.go();
    await settle();
    assert.equal(p.reloads.length, 1, 'the page is loaded again, without the Google tag running');
    assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), '000', 'the saved line waits for the page after the reload');
    assert.equal(p.$('.sf-cookie-toast__box').hidden, true, 'not said on the page that is going away');
});

/** Resolves once the page's load event has fired (module scripts have run by then in a browser). */
const loaded = (p) => new Promise((resolve) => (p.d.readyState === 'complete' ? resolve() : p.win.addEventListener('load', () => resolve())));

test('the island never ran (blocked, no network, an old browser): the early script hides its bar again once the page loaded', async () => {
    const p = page({ run: false });
    assert.equal(p.bar.hidden, false, 'shown before the first paint');
    assert.equal(p.d.documentElement.hasAttribute('data-sf-consent-ready'), false);

    await loaded(p);
    assert.equal(p.bar.hidden, true, 'no bar whose buttons do nothing');
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), '');
    assert.equal(p.posts.length, 0);
    assert.deepEqual(p.updates(), []);
});

test('the island ran: the early script leaves the bar as the island set it once the page loaded', async () => {
    const shown = page();
    const answered = page({ cookie: V('110') });
    assert.equal(shown.d.documentElement.hasAttribute('data-sf-consent-ready'), true);

    await Promise.all([loaded(shown), loaded(answered)]);
    assert.equal(shown.bar.hidden, false);
    assert.match(shown.d.documentElement.style.getPropertyValue('--sf-consent-h'), /^\d+px$/);
    assert.equal(answered.bar.hidden, true);
});

test('the island is the judge: a bar the early script kept hidden shows when no choice for this notice is found', () => {
    const p = page({ run: false, cookie: V('110') });
    assert.equal(p.bar.hidden, true);
    p.d.cookie = '__Host-bs_consent=; Max-Age=0; Path=/; Secure';

    p.go();
    assert.equal(p.bar.hidden, false);
    assert.equal(p.$('.sf-cookie-room').hidden, false);
    assert.match(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), /^\d+px$/);
    assert.deepEqual(p.configs(), []);
});

test('once the island attached, a tap is carried out once and kept for nobody', async () => {
    const p = page({ status: 'hold' });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.posts.length, 1);
    assert.equal(p.bar.hasAttribute('data-sf-consent-wait'), false);
});

test('the notice’s preview (`i`): the bar shows even over a choice for this notice, and its buttons send, keep and tell nothing', async () => {
    const memo = memoOf();
    const p = page({ inert: true, cookie: V('110'), memo, others: ['_ga=GA1.1.1; Path=/'] });

    assert.equal(p.bar.hidden, false, 'a saved choice is not read');
    assert.deepEqual(p.updates(), [], 'no saved grant passed to the tag');

    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.bar.hidden, true, 'the bar answers the tap');
    assert.equal(p.line(), 'Đã lưu: cho phép mọi loại cookie.');
    assert.equal(p.posts.length, 0, 'nothing sent');
    assert.equal(p.consentCookie(), V('110'), 'the cookie left as it was');
    assert.deepEqual(p.memoNow(), memo, 'storage left as it was');
    assert.deepEqual(p.updates(), []);
    assert.deepEqual(p.configs(), [], 'the Ads tag never starts');
    assert.equal(p.reloads.length, 0);

    // the dialog's switches start off, and saving or refusing from it sends nothing either
    await p.click('[data-sf-consent-open]');
    assert.equal(p.$('[data-sf-consent-group="analytics"]').getAttribute('aria-checked'), 'false');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.equal(p.dialog.hasAttribute('open'), false);
    assert.equal(p.line(), 'Đã lưu: chỉ dùng cookie cần thiết.', 'the line reads as for a visitor');
    assert.equal(p.posts.length, 0);
    assert.equal(p.consentCookie(), V('110'));
    assert.match(p.d.cookie, /(?:^|; )_ga=/, 'no Google cookie deleted');
    assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), null);
    assert.equal(p.reloads.length, 0);
});

test('the notice’s preview (`i`) deletes no cookie when it starts and takes no tap kept for a real page', async () => {
    const p = page({ inert: true, run: false, url: 'https://a.test/', others: ['bs_consent=v2.110.vi:x; Path=/'], said: '1' });
    p.$('.sf-cookie [data-sf-consent-do="reject"]').dispatchEvent(new p.win.MouseEvent('click', { bubbles: true }));
    p.go();
    await settle();

    assert.match(p.d.cookie, /(?:^|; )bs_consent=v2\.110\.vi:x/, 'the plain name is left alone');
    assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), '1', '«Đã lưu» of a real page is not taken');
    assert.equal(p.posts.length, 0, 'the early tap is carried out inert');
    assert.equal(p.bar.hidden, true);
    assert.equal(p.consentCookie(), null);
});

for (const [lang, said] of Object.entries({
    vi: { none: 'Đã lưu: chỉ dùng cookie cần thiết.', all: 'Đã lưu: cho phép mọi loại cookie.', analytics: 'Đã lưu lựa chọn: Cần thiết + Đo lường.', both: 'Đã lưu lựa chọn: Cần thiết + Đo lường + Quảng cáo.' },
    en: { none: 'Saved: essential cookies only.', all: 'Saved: all cookies allowed.', analytics: 'Choice saved: Essential + Analytics.', both: 'Choice saved: Essential + Analytics + Advertising.' },
    ja: { none: '保存しました：必須の Cookie のみを使用します。', all: '保存しました：すべての Cookie を許可します。', analytics: '選択を保存しました：必須 + 計測。', both: '選択を保存しました：必須 + 計測 + 広告。' },
    zh: { none: '已保存：仅使用必要的 Cookie。', all: '已保存：允许所有 Cookie。', analytics: '已保存选择：必要 + 统计。', both: '已保存选择：必要 + 统计 + 广告。' },
})) {
    test(`what was saved is said after each choice, in a status line (${lang})`, async () => {
        const after = async (...clicks) => {
            const p = page({ lang });
            for (const selector of clicks) await p.click(selector);
            assert.equal(p.$('.sf-cookie-toast').getAttribute('role'), 'status');
            return p.line();
        };
        const open = '.sf-cookie [data-sf-consent-do="options"]';
        const [analytics, ads] = ['analytics', 'ads'].map((group) => `[data-sf-consent-group="${group}"]`);
        const save = '#sf-cookie-dlg [data-sf-consent-do="save"]';

        assert.equal(await after('.sf-cookie [data-sf-consent-do="reject"]'), said.none);
        assert.equal(await after('.sf-cookie [data-sf-consent-do="accept"]'), said.all);
        assert.equal(await after(open, '#sf-cookie-dlg [data-sf-consent-do="reject"]'), said.none);
        assert.equal(await after(open, '#sf-cookie-dlg [data-sf-consent-do="accept"]'), said.all);
        assert.equal(await after(open, analytics, save), said.analytics);
        assert.equal(await after(open, analytics, ads, save), said.both);
        assert.equal(await after(open, save), said.none, 'nothing switched on');
        assert.equal(await after(open, analytics, '#sf-cookie-dlg [data-sf-consent-do="close"]'), null, 'closing saves nothing');
    });
}

test('a choice made with the focus in the bar moves it to the page’s content, scrolling nothing; a focus elsewhere stays', async () => {
    const button = (what) => `.sf-cookie [data-sf-consent-do="${what}"]`;
    const save = '#sf-cookie-dlg [data-sf-consent-do="save"]';
    // [what has the focus, what is clicked, where the focus is then, how often the content was focused]
    for (const [from, clicks, to, moved] of [
        [button('reject'), [button('reject')], 'main', 1],
        [button('accept'), [button('accept')], 'main', 1],
        [button('options'), [button('options'), save], 'main', 1],
        [button('options'), [button('options'), '#sf-cookie-dlg [data-sf-consent-do="close"]'], button('options'), 0],
        ['footer button', [button('reject')], 'footer button', 0],
        ['footer button', ['footer button', save], 'footer button', 0],
    ]) {
        const p = page();
        const main = p.$('main');
        const focus = main.focus;
        const calls = [];
        main.focus = (options) => {
            calls.push(options);
            focus.call(main);
        };
        p.$(from).focus();
        for (const selector of clicks) {
            // a real modal dialog holds the focus while it is open
            if (selector.startsWith('#sf-cookie-dlg')) p.$(selector).focus();
            await p.click(selector);
        }
        assert.equal(p.d.activeElement, p.$(to), `${from} → ${clicks}`);
        assert.deepEqual(calls, Array(moved).fill({ preventScroll: true }));
    }
});

test('a bar the early script showed goes with the focus in it: the focus moves to the page’s content', () => {
    const p = page({ run: false });
    p.$('.sf-cookie [data-sf-consent-do="reject"]').focus();
    p.d.cookie = `__Host-bs_consent=${V('110')}; Path=/; Secure`;
    p.go();
    assert.equal(p.bar.hidden, true);
    assert.equal(p.d.activeElement, p.$('main'));
});

const BLOCKED = 'Đã áp dụng cho trang này. Trình duyệt đang chặn cookie nên lần sau website sẽ hỏi lại.';

test('a browser that keeps no cookie: the choice takes effect on the page, and it is said that it will be asked again', async () => {
    const p = page({ view: '' });
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(p.bar.hidden, true);
    assert.deepEqual(p.updates(), [NO]);
    assert.equal(p.posts.length, 1);
    assert.equal(p.line(), BLOCKED);

    const q = page({ view: '' });
    await q.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(q.bar.hidden, true, 'a recorded grant counts on this page');
    assert.deepEqual(q.configs(), [ADS]);
    assert.equal(q.line(), BLOCKED);
    // taking it back reloads the page, and leaves no line for the page after it
    await q.click('[data-sf-consent-open]');
    await q.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual(q.updates().at(-1), NO);
    assert.equal(q.reloads.length, 1);
    assert.equal(q.win.sessionStorage.getItem('bs_consent_said'), null);
});

test('a cookie that keeps an older choice instead of the new one: nothing is said to be saved', async () => {
    const p = page({ view: `__Host-bs_consent=${V('110')}` });
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual(p.updates().at(-1), NO);
    assert.equal(p.reloads.length, 1);
    assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), null);
});

test('after a reload whose page finds no choice for its notice, nothing is said to be saved', () => {
    for (const cookie of [undefined, V('000', ['vi:older'])]) {
        const p = page({ cookie, said: '000' });
        assert.equal(p.line(), null);
        assert.equal(p.bar.hidden, false, 'the bar asks');
        assert.equal(p.win.sessionStorage.getItem('bs_consent_said'), null, 'taken all the same');
    }
});

/** A ResizeObserver whose `fire(el)` runs the callbacks watching $el. */
function observerStub() {
    const all = [];
    const Observer = class {
        constructor(run) {
            this.run = run;
            this.seen = [];
            all.push(this);
        }

        observe(el) {
            this.seen.push(el);
        }

        disconnect() {
            this.seen = [];
        }
    };
    return { Observer, fire: (el) => all.filter((o) => o.seen.includes(el)).map((o) => o.run()).length };
}

test('the strip’s height follows its ResizeObserver: set when it shows, changed with it, taken back when it goes', () => {
    const strip = { now: 62.4 };
    const { Observer, fire } = observerStub();
    const p = page({ strip, observer: Observer });
    const nav = p.$('nav.sf-fc-bar');
    const height = () => p.d.documentElement.style.getPropertyValue('--sf-dock-h');
    for (const [now, expected] of [[62.4, '62.4px'], [76.8, '76.8px'], [0, '']]) {
        strip.now = now;
        assert.equal(fire(nav), 1);
        assert.equal(height(), expected);
    }
    strip.now = 50;
    p.win.dispatchEvent(new p.win.Event('resize'));
    assert.equal(height(), '', 'the observer alone is listened to');
});

test('the bar passes on the height its title, two lines and buttons need, again when one of them changes, until it goes', async () => {
    const { Observer, fire } = observerStub();
    const p = page({ observer: Observer, run: false });
    const size = (selector, name, value) => Object.defineProperty(p.$(selector), name, { configurable: true, get: () => value });
    size('.sf-cookie__title', 'offsetTop', 14);
    size('.sf-cookie__body', 'offsetTop', 42);
    size('.sf-cookie__actions', 'offsetHeight', 44);
    size('.sf-cookie', 'offsetHeight', 199);
    p.go();
    const need = () => p.bar.style.getPropertyValue('--sf-cookie-min');
    assert.equal(need(), '114px', '28 for the title, 2 × 21, 44');
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), '199px');

    size('.sf-cookie__actions', 'offsetHeight', 96);
    assert.equal(fire(p.$('.sf-cookie__actions')), 1);
    assert.equal(need(), '166px');
    size('.sf-cookie__body', 'offsetTop', 68);
    assert.equal(fire(p.$('.sf-cookie__title')), 1);
    assert.equal(need(), '192px');
    size('.sf-cookie', 'offsetHeight', 250);
    assert.equal(fire(p.bar), 1);
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), '250px');

    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(fire(p.bar), 0, 'no longer watched');
});

test('the saved line goes after 4 seconds, and a later one starts its own 4', async () => {
    const p = page();
    const timers = [];
    p.win.setTimeout = (run, ms) => timers.push({ run, ms });
    p.win.clearTimeout = (id) => {
        if (timers[id - 1]) timers[id - 1].gone = true;
    };
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(timers.at(-1).ms, 4000);
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual(timers.map(({ ms, gone }) => [ms, gone === true]), [[4000, true], [4000, false]]);
    timers.at(-1).run();
    assert.equal(p.line(), null);
});

test('a grant the website did not record says nothing', async () => {
    const p = page({ status: 429 });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.equal(p.line(), null);
    assert.equal(p.bar.hidden, false);
});

test('after a reload the page says what the page before it saved', () => {
    for (const [cookie, said, words] of [
        ['000', '000', 'Đã lưu: chỉ dùng cookie cần thiết.'],
        ['110', 'all', 'Đã lưu: cho phép mọi loại cookie.'],
        ['010', '010', 'Đã lưu lựa chọn: Cần thiết + Quảng cáo.'],
        // the cookie holds another choice by now, or the note is none this script writes
        ['000', 'all', null],
        ['100', 'all', null],
        ['110', '000', null],
        ['000', '1', null],
    ]) {
        assert.equal(page({ cookie: V(cookie), memo: memoOf(), said }).line(), words, `${cookie} after ${said}`);
    }
});

test('a switch saves nothing when turned: only the three buttons save, and closing changes nothing', async () => {
    const p = page({ cookie: V('100'), memo: memoOf() });
    await p.click('[data-sf-consent-open]');
    await p.click('[data-sf-consent-group="analytics"]');
    await p.click('[data-sf-consent-group="ads"]');
    assert.equal(p.$('[data-sf-consent-group="ads"]').getAttribute('aria-checked'), 'true');
    assert.equal(p.consentCookie(), V('100'));
    assert.equal(p.posts.length, 0);

    await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');
    assert.equal(p.consentCookie(), V('100'));
    assert.equal(p.posts.length, 0);
    assert.equal(p.line(), null);
    await p.click('[data-sf-consent-open]');
    assert.equal(p.$('[data-sf-consent-group="analytics"]').getAttribute('aria-checked'), 'true', 'the saved choice again');
    assert.equal(p.$('[data-sf-consent-group="ads"]').getAttribute('aria-checked'), 'false');
});

test('the bottom contact strip’s height is passed on where it shows, and taken back where it does not', () => {
    const strip = { now: 61.4 };
    const p = page({ strip });
    const height = () => p.d.documentElement.style.getPropertyValue('--sf-dock-h');
    assert.equal(height(), '61.4px');
    strip.now = 0;
    p.win.dispatchEvent(new p.win.Event('resize'));
    assert.equal(height(), '', 'a computer shows no strip');
    assert.equal(page().d.documentElement.style.getPropertyValue('--sf-dock-h'), '', 'a page without one');
});

const META = '123456789012345';
const TIKTOK = 'CABCDEFGHIJ1234567890';
/** Both pixels, waiting for an idle moment ($now: loaded with the page) after a choice saved before. */
const both = (now = false) => ({ meta: [META, now], tiktok: [TIKTOK, now] });
/** The addresses of the platforms' scripts the page asked for (Google's tag aside). */
const vendors = (p) => [...p.d.querySelectorAll('script[src]')].map((script) => script.src).filter((src) => !src.includes('googletagmanager'));
const FBEVENTS = 'https://connect.facebook.net/en_US/fbevents.js';
const TTEVENTS = `https://analytics.tiktok.com/i18n/pixel/events.js?sdkid=${TIKTOK}&lib=ttq`;
/** What the page told a platform, in order (its script, which would empty the queue, never loads here). */
const told = (queue) => JSON.parse(JSON.stringify(Array.from(queue, (call) => Array.from(call))));
const later = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

test('ad pixels: nothing of them before the visitor allows ads, nor after a refusal or a choice without ads', async () => {
    const p = page({ pixels: both(true) });
    await later(20);
    assert.deepEqual([p.fetched, vendors(p), p.win.fbq, p.win.ttq], [[], [], undefined, undefined]);
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    await later(20);
    assert.deepEqual([p.fetched, vendors(p)], [[], []]);

    const analytics = page({ pixels: both(true), cookie: V('100') });
    await later(20);
    assert.deepEqual([analytics.fetched, vendors(analytics)], [[], []]);
});

test('ad pixels: a grant recorded by the website runs each once, at once, with one page view and nothing automatic', async () => {
    const p = page({ pixels: both(), status: 'hold' });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    assert.deepEqual([p.fetched, vendors(p)], [[], []], 'not before the website has recorded it');
    p.held[0].resolve(204);
    await settle();

    assert.deepEqual(p.fetched, ['/build/pixels.js']);
    assert.deepEqual(vendors(p), [FBEVENTS, TTEVENTS]);
    assert.deepEqual(told(p.win.fbq.queue), [['set', 'autoConfig', false, META], ['init', META], ['track', 'PageView']]);
    assert.equal(p.win.fbq.disablePushState, true);
    assert.deepEqual(told(p.win.ttq), [['page']]);
    assert.deepEqual(p.win.ttq._o[TIKTOK], { autoConfig: false, historyObserver: false });
    assert.equal(p.win.TiktokAnalyticsObject, 'ttq');
    assert.equal(p.d.querySelector('noscript'), null);
    assert.equal(p.reloads.length, 0);

    // the same choice saved again, and the idle moment of the page, add nothing
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="accept"]');
    await later(20);
    assert.deepEqual([vendors(p).length, p.fetched.length], [2, 1]);
    assert.deepEqual(told(p.win.ttq), [['page']]);
});

test('ad pixels: after a choice saved before, each runs by its own strategy: with the page, or once it is loaded and idle', async () => {
    const p = page({ pixels: { meta: [META, true], tiktok: [TIKTOK, false] }, cookie: V('010') });
    const idle = [];
    p.win.requestIdleCallback = (run, options) => idle.push([run, options]);
    await settle();
    assert.deepEqual(vendors(p), [FBEVENTS]);
    await later(20);
    assert.deepEqual(idle.map(([, options]) => options), [{ timeout: 5000 }], 'the page has loaded');
    assert.deepEqual(vendors(p), [FBEVENTS], 'and is not idle yet');
    idle[0][0]();
    await settle();
    assert.deepEqual(vendors(p), [FBEVENTS, TTEVENTS]);

    // the island attached after the page had loaded
    const late = page({ pixels: both(), cookie: V('010'), run: false });
    await later(20);
    assert.equal(late.d.readyState, 'complete');
    late.go();
    await later(20);
    assert.deepEqual(vendors(late), [FBEVENTS, TTEVENTS]);
});

test('ad pixels: a browser that asks not to be tracked never runs them, one that starts asking before their moment included', async () => {
    for (const cookie of [undefined, V('110')]) {
        const p = page({ pixels: both(true), gpc: true, cookie });
        await p.click('#sf-cookie-dlg [data-sf-consent-do="accept"]');
        await later(20);
        assert.deepEqual([p.fetched, vendors(p)], [[], []]);
    }
    const dnt = page({ pixels: both(true), cookie: V('110'), run: false });
    dnt.win.doNotTrack = '1';
    dnt.go();
    await later(20);
    assert.deepEqual([dnt.fetched, vendors(dnt)], [[], []]);

    // the signal comes while their file is on its way
    const turned = page({ pixels: both(true), cookie: V('110'), code: (win) => { win.doNotTrack = '1'; } });
    await later(20);
    assert.deepEqual([turned.fetched.length, vendors(turned)], [1, []]);
});

test('ad pixels: turning ads off tells them, deletes their cookies on every parent domain, and reloads once; the next page deletes once more', async () => {
    const theirs = ['_fbp=1; Path=/; Domain=anvinh.com.vn', '_fbc=1; Path=/; Domain=anvinh.com.vn', '_ttp=1; Path=/; Domain=shop.anvinh.com.vn', 'ttclid=1; Path=/', '_tt_enable_cookie=1; Path=/; Domain=anvinh.com.vn', 'ttcsid=1; Path=/; Domain=anvinh.com.vn', `ttcsid_${TIKTOK}=1; Path=/; Domain=anvinh.com.vn`];
    const others = [...theirs, '_ga=1; Path=/; Domain=anvinh.com.vn', '_ttpx=1; Path=/'];
    const url = 'https://www.shop.anvinh.com.vn/';
    const p = page({ url, pixels: both(true), cookie: V('010'), google: false, others });
    await settle();
    assert.equal(vendors(p).length, 2);
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');

    assert.deepEqual(told(p.win.fbq.queue).at(-1), ['consent', 'revoke']);
    assert.deepEqual(told(p.win.ttq), [['page'], ['revokeConsent']], 'never disableCookie, which writes on the shared parent');
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent', '_ga', '_ttpx'], 'Google’s keep their own rule');
    assert.equal(p.consentCookie(), V('000'));
    assert.equal(p.reloads.length, 1);
    assert.equal(p.line(), null, 'said by the page after the reload');

    // the page after it: what a pixel wrote on its way out goes, once, with no reload
    const after = page({ url, pixels: both(true), cookie: V('000'), google: false, others: theirs, said: '000', run: false });
    after.win.sessionStorage.setItem('bs_consent_stopped', p.win.sessionStorage.getItem('bs_consent_stopped'));
    after.go();
    await later(20);
    assert.deepEqual(cookieNames(after), ['__Host-bs_consent']);
    assert.equal(after.line(), WORDS.vi('saved_none'));
    assert.deepEqual([after.reloads.length, after.fetched, vendors(after)], [0, [], []]);

    // a website under the same parent writes them again: neither the next page nor a new refusal reloads or touches them
    after.d.cookie = '_fbp=2; Path=/; Domain=anvinh.com.vn';
    after.go();
    await after.click('[data-sf-consent-open]');
    await after.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual(cookieNames(after), ['__Host-bs_consent', '_fbp']);
    assert.equal(after.reloads.length, 0);
});

test('ad pixels: ads allowed for another notice or language and turned off here: their cookies go; a visitor who never allowed ads leaves a sibling website’s alone', async () => {
    const others = ['_fbp=1; Path=/; Domain=a.test'];
    const old = page({ url: 'https://www.a.test/', pixels: both(true), cookie: V('010', ['en:default-bbbbbbbbbbbb']), google: false, others });
    await old.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.deepEqual(cookieNames(old), ['__Host-bs_consent']);
    assert.deepEqual([old.reloads.length, old.line()], [0, WORDS.vi('saved_none')], 'no pixel runs on this page');

    const never = page({ url: 'https://www.a.test/', pixels: both(true), google: false, others });
    await never.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.deepEqual([cookieNames(never), never.reloads.length], [['__Host-bs_consent', '_fbp'], 0]);

    // a website without a pixel, or on a platform subdomain, leaves them: they are another's
    const without = page({ url: 'https://www.a.test/', cookie: V('010'), google: false, others });
    await without.click('[data-sf-consent-open]');
    await without.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual([cookieNames(without), without.reloads.length], [['__Host-bs_consent', '_fbp'], 0]);
});

test('ad pixels: a page of the website that may not run them (a session, a page that does not exist) deletes their cookies all the same when ads are turned off there', async () => {
    const others = ['_fbp=1; Path=/; Domain=a.test', '_fbc=1; Path=/; Domain=a.test', '_ttp=1; Path=/; Domain=a.test'];
    for (const bar of [false, true]) {
        const p = page({ url: 'https://www.a.test/', bar, clears: true, cookie: V('110'), google: false, others });
        await p.click('[data-sf-consent-open]');
        await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
        assert.deepEqual([cookieNames(p), p.consentCookie()], [['__Host-bs_consent'], V('000')]);
        assert.deepEqual([p.fetched, p.reloads.length, p.line()], [[], 0, WORDS.vi('saved_none')], 'no pixel ran here: nothing to reload');
    }

    // the page after a reload that stopped a pixel may be one of these too
    const after = page({ bar: false, clears: true, cookie: V('000'), google: false, others: ['_fbp=1; Path=/'], run: false });
    after.win.sessionStorage.setItem('bs_consent_stopped', '1');
    after.go();
    assert.deepEqual(cookieNames(after), ['__Host-bs_consent']);
});

test('ad pixels: what the platforms keep in this browser’s storage goes with their cookies; the rest stays', async () => {
    const mine = { localStorage: ['multiFbc', 'fbcEbpOrigin'], sessionStorage: ['tt_sessionId', 'tt_appInfo', 'tt_adInfo', 'tt_pixel_session_index', 'tt_hold_events', 'tt_auto_zip_code', 'ttoclid'] };
    const fill = (p) => {
        for (const [area, keys] of Object.entries(mine)) [...keys, 'theirs'].forEach((key) => p.win[area].setItem(key, '1'));
    };
    const left = (p) => Object.keys(mine).map((area) => Object.keys(p.win[area]).filter((key) => !key.startsWith('bs_')));
    const p = page({ pixels: both(true), cookie: V('010'), google: false });
    fill(p);
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual(left(p), [['theirs'], ['theirs']]);

    // a website with no pixel touches nothing of theirs
    const without = page({ cookie: V('010'), google: false });
    fill(without);
    await without.click('[data-sf-consent-open]');
    await without.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.equal(left(without).flat().length, 11);

    // storage the browser refuses stops nothing: the cookies still go
    const closed = page({ pixels: both(true), cookie: V('010'), google: false, others: ['_fbp=1; Path=/'] });
    await settle();
    for (const area of Object.keys(mine)) Object.defineProperty(closed.win, area, { configurable: true, get() { throw new closed.win.DOMException('denied', 'SecurityError'); } });
    await closed.click('[data-sf-consent-open]');
    await closed.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual([cookieNames(closed), closed.reloads.length], [['__Host-bs_consent'], 1]);
});

test('ad pixels: ads turned off on another page or in another tab while they wait: they never run here', async () => {
    const off = (p) => { p.d.cookie = `__Host-bs_consent=${V('000')}; Path=/; Secure`; };
    // the page comes back by Back, still waiting for its idle moment
    const p = page({ pixels: both(), cookie: V('010'), google: false });
    const idle = [];
    p.win.requestIdleCallback = (run) => idle.push(run);
    await later(20);
    off(p);
    p.win.dispatchEvent(Object.assign(new p.win.Event('pageshow'), { persisted: true }));
    idle[0]();
    await settle();
    assert.deepEqual([p.fetched, vendors(p), p.reloads.length], [[], [], 0]);

    // the other tab's choice comes while their file is on its way
    let come;
    const slow = page({ pixels: both(true), cookie: V('010'), google: false, code: () => new Promise((resolve) => { come = resolve; }) });
    await settle();
    off(slow);
    come();
    await later(20);
    assert.deepEqual([slow.fetched.length, vendors(slow), slow.win.fbq, slow.win.ttq], [1, [], undefined, undefined]);
});

test('ad pixels: ads turned off before their moment: they never run, and there is nothing to reload', async () => {
    const p = page({ pixels: both(), cookie: V('010'), google: false });
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    await later(20);
    assert.deepEqual([p.fetched, vendors(p), p.reloads.length], [[], [], 0]);

    let come;
    const slow = page({ pixels: both(true), cookie: V('010'), google: false, code: () => new Promise((resolve) => { come = resolve; }) });
    await slow.click('[data-sf-consent-open]');
    await slow.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    come();
    await later(20);
    assert.deepEqual([slow.fetched.length, vendors(slow), slow.reloads.length], [1, [], 0], 'their file was on its way');
});

test('ad pixels: ads turned off while another group is granted: stopped at once, reloaded with the answer, never run again before that', async () => {
    const p = page({ pixels: both(true), cookie: V('010'), google: false, status: 'hold', others: ['_fbp=1; Path=/; Domain=a.test'] });
    await settle();
    await p.click('[data-sf-consent-open]');
    await p.click('[data-sf-consent-group="ads"]');
    await p.click('[data-sf-consent-group="analytics"]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
    assert.deepEqual(told(p.win.ttq).at(-1), ['revokeConsent']);
    assert.deepEqual(cookieNames(p), ['__Host-bs_consent']);
    assert.equal(p.consentCookie(), V('000'));
    p.held[0].resolve(204);
    await settle();
    assert.equal(p.consentCookie(), V('100'));
    assert.deepEqual([p.reloads.length, vendors(p).length], [1, 2]);

    // a grant of ads that reloads the page (Analytics off, its tag unloaded) leaves the pixels to the page after it
    const swap = page({ pixels: both(true), cookie: V('100') });
    await swap.click('[data-sf-consent-open]');
    await swap.click('[data-sf-consent-group="ads"]');
    await swap.click('[data-sf-consent-group="analytics"]');
    await swap.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
    assert.equal(swap.consentCookie(), V('010'));
    assert.deepEqual([swap.reloads.length, swap.fetched], [1, []]);
});

test('ad pixels: their file or a platform’s script that never arrives leaves the page and the choice as they are', async () => {
    let offline = true;
    const p = page({ pixels: both(true), google: false, code: () => { if (offline) throw new TypeError('Failed to fetch dynamically imported module'); } });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    await later(20);
    assert.deepEqual([p.consentCookie(), p.bar.hidden, p.line()], [V('110'), true, WORDS.vi('saved_all')]);
    assert.deepEqual(vendors(p), []);
    // the next choice tries again
    offline = false;
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="accept"]');
    assert.equal(vendors(p).length, 2);

    // a platform's code that fails when told to stop changes nothing for the visitor
    p.win.ttq.revokeConsent = () => { throw new Error('theirs'); };
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.deepEqual([p.consentCookie(), p.reloads.length], [V('000'), 1]);
});

test('ad pixels: a page that already runs a platform’s own pasted tag is left to it', async () => {
    const p = page({ pixels: both(true), cookie: V('010'), google: false, run: false });
    const calls = [];
    p.win.fbq = (...args) => calls.push(args);
    p.go();
    await settle();
    assert.deepEqual([vendors(p), calls], [[TTEVENTS], []]);
});

test('ad pixels: the notice’s preview never runs them', async () => {
    const p = page({ pixels: both(true), inert: true, cookie: V('110'), others: ['_fbp=1; Path=/'] });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    await later(20);
    assert.deepEqual([p.fetched, vendors(p), cookieNames(p)], [[], [], ['__Host-bs_consent', '_fbp']]);
});

test('ad pixels: a page brought back by Back after ads were turned off elsewhere stops them and reloads; one with ads still on goes on', async () => {
    const p = page({ pixels: both(true), cookie: V('010'), google: false, others: ['_fbp=1; Path=/'] });
    await settle();
    const back = (persisted) => p.win.dispatchEvent(Object.assign(new p.win.Event('pageshow'), { persisted }));
    back(true);
    assert.equal(p.reloads.length, 0);
    p.d.cookie = `__Host-bs_consent=${V('000')}; Path=/; Secure`;
    back(false);
    assert.equal(p.reloads.length, 0);
    back(true);
    assert.deepEqual([p.reloads.length, cookieNames(p)], [1, ['__Host-bs_consent']]);
    assert.deepEqual(told(p.win.fbq.queue).at(-1), ['consent', 'revoke']);
});

test('ad pixels: a page brought back by Back once the browser asks not to be tracked stops them and reloads, though ads are still allowed', async () => {
    const p = page({ pixels: both(true), cookie: V('010'), google: false, others: ['_fbp=1; Path=/'] });
    await settle();
    p.win.doNotTrack = '1';
    p.win.dispatchEvent(Object.assign(new p.win.Event('pageshow'), { persisted: true }));
    assert.deepEqual([p.reloads.length, cookieNames(p), told(p.win.ttq).at(-1)], [1, ['__Host-bs_consent'], ['revokeConsent']]);
});

/** The visitor leaves the tab of $p and comes back to it ('hidden' | 'visible'), or to its window ('focus'). */
const goes = (p, how) => {
    if (how !== 'focus') {
        Object.defineProperty(p.d, 'visibilityState', { configurable: true, value: how });
        p.d.dispatchEvent(new p.win.Event('visibilitychange'));
        return;
    }
    p.win.dispatchEvent(new p.win.Event('focus'));
};

for (const how of ['visible', 'focus']) {
    test(`ad pixels: a tab the visitor comes back to (${how}), after ads were turned off in another one, stops them without a reload`, async () => {
        const p = page({ pixels: both(true), cookie: V('010'), google: false, others: ['_fbp=1; Path=/'] });
        await settle();
        const calls = told(p.win.ttq).length;
        goes(p, 'hidden');
        goes(p, 'visible');
        assert.equal(told(p.win.ttq).length, calls, 'ads are still allowed');

        p.d.cookie = `__Host-bs_consent=${V('000')}; Path=/; Secure`; // what the other tab saved
        p.win.sessionStorage.setItem('tt_pixel_is_enrich_ipv6_triggered_by_enrich_am', 'true');
        if (how === 'visible') {
            goes(p, 'hidden');
            assert.equal(told(p.win.ttq).length, calls, 'nothing while the tab is away');
        }
        goes(p, how);
        assert.deepEqual([cookieNames(p), told(p.win.ttq).at(-1), told(p.win.fbq.queue).at(-1)], [['__Host-bs_consent'], ['revokeConsent'], ['consent', 'revoke']]);
        assert.equal(p.win.sessionStorage.getItem('tt_pixel_is_enrich_ipv6_triggered_by_enrich_am'), null);
        assert.equal(p.reloads.length, 0, 'a form half filled in keeps what was typed');
        assert.equal(p.win.sessionStorage.getItem('bs_consent_stopped'), '1', 'the next page of this tab deletes once more');
        goes(p, how);
        assert.equal(told(p.win.ttq).length, calls + 1, 'told once');
    });
}

test('ad pixels: after such a stop a pixel still waiting never runs here, though ads are allowed again elsewhere', async () => {
    const p = page({ pixels: { meta: [META, true], tiktok: [TIKTOK, false] }, cookie: V('010'), google: false });
    const idle = [];
    p.win.requestIdleCallback = (run) => idle.push(run);
    await settle();
    await new Promise((resolve) => setTimeout(resolve, 20)); // the page's load event
    p.d.cookie = `__Host-bs_consent=${V('000')}; Path=/; Secure`;
    goes(p, 'visible');
    p.d.cookie = `__Host-bs_consent=${V('010')}; Path=/; Secure`;
    assert.equal(idle.length, 1);
    idle[0]();
    await settle();
    assert.deepEqual(vendors(p), [FBEVENTS]);

    // allowed here by a click: the page that stopped one is reloaded first
    await p.click('#sf-cookie-dlg [data-sf-consent-do="accept"]');
    assert.match(p.consentCookie(), /^v2\.110\./);
    assert.deepEqual([p.reloads.length, vendors(p)], [1, [FBEVENTS]]);
});

test('ad pixels: a page whose notice the newest choice does not answer stops them and leaves the cookies while that choice allows ads', async () => {
    const byBack = (p) => p.win.dispatchEvent(Object.assign(new p.win.Event('pageshow'), { persisted: true }));
    for (const [comes, reloads] of [[(p) => goes(p, 'visible'), 0], [byBack, 1]]) {
        const p = page({ pixels: both(true), cookie: V('010'), google: false, others: ['_fbp=1; Path=/'] });
        await settle();
        // allowed again on the page in another language, in another tab
        p.d.cookie = `__Host-bs_consent=${V('110', ['en:default-bbbbbbbbbbbb'])}; Path=/; Secure`;
        comes(p);
        assert.deepEqual([cookieNames(p), told(p.win.ttq).at(-1), p.reloads.length], [['__Host-bs_consent', '_fbp'], ['revokeConsent'], reloads]);
    }

    // nor does the next page of a tab that was stopped, once ads are on again
    const next = page({ pixels: both(true), cookie: V('010'), google: false, others: ['_fbp=1; Path=/'], run: false });
    next.win.sessionStorage.setItem('bs_consent_stopped', '1');
    next.go();
    assert.deepEqual([cookieNames(next), next.win.sessionStorage.getItem('bs_consent_stopped')], [['__Host-bs_consent', '_fbp'], null]);
});

test('ad pixels: once the browser asks not to be tracked, the next page deletes what an allowed pixel kept; a visitor who never allowed ads here deletes nothing', () => {
    for (const [cookie, left] of [[V('010'), ['__Host-bs_consent']], [V('100'), ['__Host-bs_consent', '_fbp']], [undefined, ['_fbp']]]) {
        const p = page({ pixels: both(true), cookie, gpc: true, google: false, others: ['_fbp=1; Path=/'] });
        assert.deepEqual([cookieNames(p), p.reloads.length, vendors(p)], [left, 0, []]);
    }
});

test('the pixels’ file hands itself over through the window: the build drops the exports of an entry', () => {
    const source = readFileSync(new URL('../../resources/js/sf-ad-pixels.js', import.meta.url), 'utf8');
    assert.match(source, /window\.sfAdPixels = adPixels;/);
});

const GA4 = 'G-AAAA1111';
const TAP = { channel: 'zalo', placement: 'bar', device: 'phone', page_path: '/gioi-thieu', link_type: 'web' };
/** A tap on a contact button, as resources/js/storefront.js announces it. */
const tap = (p, detail = TAP) => p.d.dispatchEvent(new p.win.CustomEvent('bs:contact-click', { detail }));
/** What the taps on $p told Google, Meta and TikTok's saved pixel. */
const heard = (p) => [
    told(p.win.dataLayer ?? []).filter((call) => call[0] === 'event'),
    told(p.win.fbq?.queue ?? []).filter((call) => call.includes('Contact')),
    [...told(p.win.ttq ?? []), ...told(p.win.ttq?._i[TIKTOK] ?? [])].filter((call) => call.includes('Contact')),
];
const TO_GA4 = [['event', 'contact_click', { ...TAP, send_to: GA4, transport_type: 'beacon' }]];
const TO_META = [['trackSingle', META, 'Contact', { channel: 'zalo' }]];
const TO_TIKTOK = [['track', 'Contact', { channel: 'zalo' }]];
const saves = (p, value) => { p.d.cookie = `__Host-bs_consent=${value}; Path=/; Secure`; };

test('a tap on a contact button: each tool hears it once, only for the group the newest choice allows', async () => {
    for (const [digits, expected] of [['110', [TO_GA4, TO_META, TO_TIKTOK]], ['100', [TO_GA4, [], []]], ['010', [[], TO_META, TO_TIKTOK]], ['000', [[], [], []]]]) {
        const p = page({ ga4: GA4, pixels: both(true), cookie: V(digits) });
        await settle();
        tap(p);
        assert.deepEqual(heard(p), expected, digits);
        // TikTok's event waits in the saved pixel's own queue, never in the one every pixel of the page reads
        assert.deepEqual(told(p.win.ttq ?? []).filter((call) => call.includes('Contact')), []);
    }
});

test('a tap: heard at once after a grant on this page, by nobody while no choice is made or the website has not recorded it', async () => {
    const p = page({ ga4: GA4, pixels: both(true), status: 'hold' });
    tap(p);
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    tap(p);
    assert.deepEqual(heard(p), [[], [], []]);
    p.held[0].resolve(204);
    await settle();
    tap(p);
    assert.deepEqual(heard(p), [TO_GA4, TO_META, TO_TIKTOK]);

    const other = page({ ga4: GA4, pixels: both(true), cookie: V('110', ['en:default-bbbbbbbbbbbb']) });
    await settle();
    tap(other);
    assert.deepEqual(heard(other), [[], [], []], 'a choice made for another notice');
});

test('a tap: a pixel whose moment has not come hears nothing, then or later', async () => {
    const p = page({ ga4: GA4, pixels: { meta: [META, true], tiktok: [TIKTOK, false] }, cookie: V('110') });
    const idle = [];
    p.win.requestIdleCallback = (run) => idle.push(run);
    await later(20);
    tap(p);
    idle.forEach((run) => run());
    await settle();
    assert.equal(vendors(p).length, 2);
    assert.deepEqual(heard(p), [TO_GA4, TO_META, []]);
});

test('a tap: nobody hears it once the choice was withdrawn, on this page or in another tab', async () => {
    const here = page({ ga4: GA4, pixels: both(true), cookie: V('110') });
    await settle();
    await here.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    tap(here); // before the reload has taken the page away
    assert.deepEqual(heard(here), [[], [], []]);

    const there = page({ ga4: GA4, pixels: both(true), cookie: V('110') });
    await settle();
    saves(there, V('100'));
    tap(there);
    saves(there, V('000'));
    tap(there);
    assert.deepEqual(heard(there), [TO_GA4, [], []]);
});

test('a tap: a pixel stopped on this page stays silent, though ads are allowed again in another tab', async () => {
    const p = page({ ga4: GA4, pixels: both(true), cookie: V('010') });
    await settle();
    saves(p, V('000'));
    goes(p, 'visible');
    saves(p, V('010'));
    tap(p);
    assert.deepEqual(heard(p), [[], [], []]);
});

test('a tap: a browser that asks not to be tracked, from the start or by the moment of the tap, tells nobody', async () => {
    const asked = page({ ga4: GA4, pixels: both(true), cookie: V('110'), gpc: true });
    await settle();
    tap(asked);
    assert.deepEqual(heard(asked), [[], [], []]);

    const turned = page({ ga4: GA4, pixels: both(true), cookie: V('110') });
    await settle();
    turned.win.doNotTrack = '1';
    tap(turned);
    assert.deepEqual(heard(turned), [[], [], []]);

    // asked when the page opened, so its Google tag never started; no longer asked when the tap came
    const stopped = page({ ga4: GA4, cookie: V('110'), run: false });
    stopped.win.doNotTrack = '1';
    stopped.go();
    stopped.win.doNotTrack = null;
    tap(stopped);
    assert.deepEqual(heard(stopped)[0], []);
});

test('a tap: only the tools the page runs itself hear it, never a pasted tag, nor Google Ads', async () => {
    const calls = [];
    // Analytics and Meta pasted by the website; the page itself prints neither
    const pasted = page({ pixels: both(true), cookie: V('110'), google: false, run: false });
    pasted.win.gtag = (...args) => calls.push(args);
    pasted.win.fbq = (...args) => calls.push(args);
    pasted.go();
    await settle();
    tap(pasted);
    assert.deepEqual(calls.filter((call) => call[0] !== 'consent'), []);
    assert.deepEqual(heard(pasted)[2], TO_TIKTOK);

    const adsOnly = page({ cookie: V('110') });
    tap(adsOnly);
    assert.deepEqual(heard(adsOnly), [[], [], []]);

    // a visitor with a session: the dialog, and no tag of the website's
    const member = page({ bar: false, google: false, clears: true, cookie: V('110'), run: false });
    member.win.gtag = (...args) => calls.push(args);
    member.go();
    tap(member);
    assert.deepEqual(calls.filter((call) => call[0] === 'event'), []);
});

test('a tap: the notice’s preview tells nobody', async () => {
    const p = page({ ga4: GA4, pixels: both(true), inert: true, cookie: V('110') });
    await p.click('.sf-cookie [data-sf-consent-do="accept"]');
    await later(20);
    tap(p);
    assert.deepEqual(heard(p), [[], [], []]);
});

test('a tap: a platform’s code that fails stops neither the others nor the page', async () => {
    const p = page({ ga4: GA4, pixels: both(true), cookie: V('110') });
    await settle();
    const errors = [];
    p.win.addEventListener('error', (event) => { errors.push(event.message); event.preventDefault(); });
    const fails = () => { throw new Error('theirs'); };
    p.win.gtag = fails;
    p.win.fbq = fails;
    // TikTok's own script has arrived and put its object in the queue's place
    const sent = [];
    p.win.ttq = { instance: (id) => ({ track: (...args) => sent.push([id, ...args]) }) };
    tap(p);
    assert.deepEqual([errors, sent], [[], [[TIKTOK, 'Contact', { channel: 'zalo' }]]]);
});

const FAILED = 'Chưa lưu được lựa chọn, chưa có gì thay đổi. Kiểm tra kết nối mạng rồi bấm lại.';
const ACCEPT = '.sf-cookie [data-sf-consent-do="accept"]';
/** The failure line of the bar (0) or the dialog (1), or null while it is hidden. */
const failure = (p, i = 0) => {
    const line = p.d.querySelectorAll('[data-sf-consent-failed]')[i];
    return line.hidden ? null : line.textContent;
};

test('while the website records a grant, the pressed button says «Đang lưu…» and the others still answer', async () => {
    const p = page({ status: 'hold' });
    p.$(ACCEPT).focus();
    await p.click(ACCEPT);
    assert.equal(p.$(ACCEPT).getAttribute('aria-busy'), 'true');
    assert.equal(p.$(ACCEPT).textContent, 'Đang lưu…');
    assert.ok(p.$(`${ACCEPT} .sf-cookie__spin`));
    assert.equal(p.$(ACCEPT).disabled, false);
    assert.equal(p.d.activeElement, p.$(ACCEPT), 'the focus stays');
    // the same grant pressed again is not sent twice, and the button stays busy
    await p.click(ACCEPT);
    assert.equal(p.posts.length, 1);
    assert.equal(p.$(ACCEPT).textContent, 'Đang lưu…');

    p.held[0].resolve(204);
    await settle();
    assert.equal(p.$(ACCEPT).hasAttribute('aria-busy'), false);
    assert.equal(p.$(ACCEPT).textContent, 'Đồng ý');
    assert.equal(p.bar.hidden, true);
});

test('a refusal pressed while a grant waits wins at once, and the busy button gets its words back', async () => {
    const p = page({ status: 'hold' });
    await p.click(ACCEPT);
    await p.click('.sf-cookie [data-sf-consent-do="reject"]');
    assert.equal(p.consentCookie(), V('000'));
    assert.equal(p.bar.hidden, true);
    assert.equal(p.$(ACCEPT).hasAttribute('aria-busy'), false);
    assert.equal(p.$(ACCEPT).textContent, 'Đồng ý');
    assert.equal(failure(p), null, 'the stopped grant is not reported as a failure');
});

test('«Lưu lựa chọn» with a group turned on, and «Đồng ý tất cả», wait with the same words; with none on there is no wait', async () => {
    for (const action of ['save', 'accept']) {
        const p = page({ status: 'hold' });
        await p.click('[data-sf-consent-open]');
        await p.click('[data-sf-consent-group="analytics"]');
        await p.click(`#sf-cookie-dlg [data-sf-consent-do="${action}"]`);
        assert.equal(p.$(`#sf-cookie-dlg [data-sf-consent-do="${action}"]`).textContent, 'Đang lưu…');
    }
    const p = page({ status: 'hold' });
    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');
    assert.equal(p.$('[aria-busy]'), null);
});

test('a grant that is not recorded: a line in the bar and the dialog says so, and pressing again sends again', async () => {
    for (const status of ['offline', 429, 500, 403]) {
        const p = page({ status });
        await p.click(ACCEPT);
        assert.equal(failure(p, 0), FAILED, `${status}`);
        assert.equal(failure(p, 1), FAILED);
        assert.equal(p.d.querySelector('[data-sf-consent-failed]').parentElement.getAttribute('role'), 'alert');
        assert.equal(p.bar.hidden, false);
        assert.equal(p.$(ACCEPT).textContent, 'Đồng ý');
        assert.equal(p.consentCookie(), null);
        assert.equal(p.line(), null);

        p.answer.status = 'hold';
        await p.click(ACCEPT);
        assert.equal(failure(p), null, 'gone while it tries again');
        assert.equal(p.posts.length, 2);
        p.held[0].resolve(204);
        await settle();
        assert.equal(p.consentCookie(), V('110'));
        assert.equal(failure(p), null);
    }
});

test('no answer in time shows the line; a notice the website no longer shows reloads without it', async () => {
    const p = page({ status: 'hold', wait: 5 });
    await p.click(ACCEPT);
    await later(20);
    assert.equal(failure(p), FAILED);
    assert.equal(p.$(ACCEPT).textContent, 'Đồng ý');

    const q = page({ status: 422 });
    await q.click(ACCEPT);
    assert.equal(q.reloads.length, 1);
    assert.equal(failure(q), null);
});

test('the bar makes room for the failure line in the height it needs on a phone', async () => {
    const p = page({ status: 500, sizes: { ...SIZES, 'sf-cookie__alert': { offsetHeight: (box) => (box.firstElementChild.hidden ? 0 : 60) } } });
    const need = () => parseFloat(p.bar.style.getPropertyValue('--sf-cookie-min'));
    const before = need();
    await p.click(ACCEPT);
    assert.equal(need(), before + 72);
});

test('the bar stands on top of a raised call button, not on the strip’s own edge', () => {
    const strip = { now: 56 };
    const p = page({ strip, run: false });
    const nav = p.d.querySelector('nav.sf-fc-bar');
    const disc = p.d.createElement('span');
    disc.className = 'sf-fc-bar__dot--up';
    nav.append(disc);
    nav.getBoundingClientRect = () => ({ height: 56, top: 700 });
    disc.getBoundingClientRect = () => ({ height: 56, top: 672 });
    p.go();
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-dock-h'), '84px');
});

test('where large text stacks the bar’s buttons, the early script and the island mark the bar the same way', () => {
    for (const setup of [{ run: false }, { boot: false }]) {
        const stacked = page({ ...setup, stacked: true, sizes: SIZES });
        assert.equal(stacked.bar.hasAttribute('data-sf-stacked'), true, JSON.stringify(setup));
        assert.equal(stacked.bar.style.getPropertyValue('--sf-cookie-min'), '160px');
        assert.equal(page({ ...setup, sizes: SIZES }).bar.hasAttribute('data-sf-stacked'), false);
    }
});

test('the gap before the failure line is the bar’s own, which grows with the text', async () => {
    const p = page({ status: 500, sizes: { ...SIZES, 'sf-cookie__alert': { offsetHeight: (box) => (box.firstElementChild.hidden ? 0 : 60) } } });
    p.bar.style.rowGap = '24px';
    const need = () => parseFloat(p.bar.style.getPropertyValue('--sf-cookie-min'));
    const before = need();
    await p.click(ACCEPT);
    assert.equal(need(), before + 84);
});

const SAVE = '#sf-cookie-dlg [data-sf-consent-do="save"]';
const MIXED = 'Chưa lưu được. Nhóm bạn vừa tắt đã tắt; nhóm vừa bật thì chưa. Bấm lưu lại để thử lần nữa.';
const CLOSED = 'Chưa lưu được lựa chọn cookie, chưa có gì thay đổi. Mở «Cài đặt cookie» cuối trang để thử lại.';
const CLOSED_MIXED = 'Chưa lưu được lựa chọn cookie. Nhóm bạn vừa tắt đã tắt; nhóm vừa bật thì chưa. Mở «Cài đặt cookie» cuối trang để thử lại.';
/** Opens the dialog of a page with statistics saved, turns $switches and saves. */
const change = async (p, ...switches) => {
    await p.click('[data-sf-consent-open]');
    for (const group of switches) await p.click(`[data-sf-consent-group="${group}"]`);
    await p.click(SAVE);
};
/** The notice that stays, or null. */
const lost = (p) => {
    const box = p.$('[data-sf-consent-lost]');
    return box.hidden ? null : box.querySelector('span').textContent;
};

test('a save that turned a group off and one on, and could not be sent, says which of the two holds', async () => {
    const p = page({ cookie: V('100'), status: 500 });
    await change(p, 'analytics', 'ads');
    assert.equal(failure(p, 1), MIXED);
    assert.equal(p.consentCookie(), V('000'));
    assert.equal(lost(p), null, 'the dialog shows the line');

    // pressed again, it turns nothing off any more
    await p.click(SAVE);
    assert.equal(failure(p, 1), FAILED);
});

test('a grant stopped by a newer one still counts as what turned a group off', async () => {
    const p = page({ cookie: V('100'), status: 'hold' });
    await change(p, 'analytics', 'ads');
    p.answer.status = 500;
    await p.click('#sf-cookie-dlg [data-sf-consent-do="accept"]');
    assert.equal(failure(p, 1), MIXED);
});

test('a save that fails after the dialog was closed, with no bar, leaves a notice until it is dismissed', async () => {
    for (const setup of [{ bar: false }, { cookie: V('100') }]) {
        const p = page({ ...setup, status: 'hold', wait: 60000 });
        await change(p, 'ads');
        await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');
        p.held[0].resolve(500);
        await settle();
        assert.equal(lost(p), CLOSED, JSON.stringify(setup));
        assert.equal(p.$('[data-sf-consent-lost]').parentElement.getAttribute('role'), 'alert');

        // opening the dialog is not dismissing it
        await p.click('[data-sf-consent-open]');
        await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');
        assert.equal(lost(p), CLOSED);

        p.$('[data-sf-consent-lost] button').focus();
        await p.click('[data-sf-consent-lost] button');
        assert.equal(lost(p), null);
        assert.equal(p.d.activeElement, p.$('main'), 'the focus stays on the page');
    }
});

test('the notice says what holds when that save also turned a group off, and a new choice takes it away', async () => {
    const p = page({ cookie: V('100'), status: 'hold' });
    await change(p, 'analytics', 'ads');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');
    p.held[0].resolve(500);
    await settle();
    assert.equal(lost(p), CLOSED_MIXED);

    await p.click('[data-sf-consent-open]');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');
    assert.equal(lost(p), null);
});

test('no notice while the bar or the dialog shows the line', async () => {
    const p = page({ status: 'hold' });
    await change(p, 'ads');
    await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');
    p.held[0].resolve(500);
    await settle();
    assert.equal(failure(p, 0), FAILED);
    assert.equal(lost(p), null);
});

test('the same grant pressed from the other place shows the wait there, and is not sent twice', async () => {
    const p = page({ status: 'hold' });
    await p.click(ACCEPT);
    await p.click('.sf-cookie [data-sf-consent-do="options"]');
    const inDialog = '#sf-cookie-dlg [data-sf-consent-do="accept"]';
    await p.click(inDialog);
    assert.equal(p.posts.length, 1);
    assert.equal(p.$(inDialog).textContent, 'Đang lưu…');
    assert.equal(p.$(ACCEPT).textContent, 'Đồng ý');
    p.held[0].resolve(204);
    await settle();
    assert.equal(p.$(inDialog).textContent, 'Đồng ý tất cả');
    assert.equal(p.consentCookie(), V('110'));
});

test('a refusal saved in another tab while a grant waits is not written over by that grant', async () => {
    const p = page({ status: 'hold' });
    await p.click(ACCEPT);
    p.d.cookie = `__Host-bs_consent=${V('000')}; Path=/; Secure`;
    p.held[0].resolve(204);
    await settle();
    assert.equal(p.consentCookie(), V('000'));
    assert.deepEqual(p.configs(), [], 'nothing is granted on this page');
    assert.equal(p.bar.hidden, true, 'the choice made there answers this notice');
    assert.equal(p.line(), 'Đã lưu: chỉ dùng cookie cần thiết.', 'and the page says which one holds');
    assert.equal(failure(p), null);
});

const REJECT = '.sf-cookie [data-sf-consent-do="reject"]';
const REJECT_ALL = '#sf-cookie-dlg [data-sf-consent-do="reject"]';
const ONLY_NECESSARY = 'Đã lưu: chỉ dùng cookie cần thiết.';
/** Runs $run once, right before $p writes a choice that allows ads: the moment no check can cover. */
const beforeGrant = (p, run) => {
    const cookie = Object.getOwnPropertyDescriptor(p.win.Document.prototype, 'cookie');
    let once = run;
    Object.defineProperty(p.d, 'cookie', {
        configurable: true,
        get: () => cookie.get.call(p.d),
        set: (value) => {
            if (/^__Host-bs_consent=v2\.[01]1/.test(value)) {
                once?.();
                once = null;
            }
            cookie.set.call(p.d, value);
        },
    });
    return cookie;
};

test('two tabs: a refusal pressed in one while the other’s grant waits stands, also when the cookie reads the same before and after it', async () => {
    for (const [saved, switches] of [['100', ['analytics', 'ads']], ['000', ['ads']]]) {
        for (const blocked of [false, true]) {
            const a = page({ cookie: V(saved), status: 'hold', run: false });
            const b = page({ jar: a.jar, run: false });
            for (const tab of [a, b]) {
                if (blocked) Object.defineProperty(tab.win, 'localStorage', { configurable: true, get() { throw new tab.win.DOMException('denied', 'SecurityError'); } });
                tab.go();
            }
            const name = `${saved}, localStorage ${blocked ? 'blocked' : 'kept'}`;
            await change(a, ...switches);
            assert.equal(a.consentCookie(), V('000'), name);
            await b.click(REJECT_ALL);
            assert.equal(a.consentCookie(), V('000'), name);

            a.held[0].resolve(204);
            await settle();
            assert.equal(a.consentCookie(), V('000'), name);
            assert.deepEqual(a.configs(), [], `${name}: ads never start`);
            assert.equal(a.line(), ONLY_NECESSARY, name);
            assert.equal(a.dialog.hasAttribute('open'), false);
            assert.equal(a.$('[aria-busy]'), null);
        }
    }
});

test('two tabs: of two grants that wait at once, the one pressed last is kept, whichever is answered first', async () => {
    for (const order of [['a', 'b'], ['b', 'a']]) {
        const a = page({ status: 'hold' });
        const b = page({ status: 'hold', jar: a.jar });
        await a.click(ACCEPT);
        await change(b, 'analytics');
        for (const tab of order) {
            ({ a, b })[tab].held[0].resolve(204);
            await settle();
        }
        assert.equal(a.consentCookie(), V('100'), order.join());
        assert.deepEqual(a.configs(), []);
        assert.equal(b.line(), 'Đã lưu lựa chọn: Cần thiết + Đo lường.');
    }
});

test('two tabs: a refusal that falls between a grant’s last look and its write is put back', async () => {
    for (const saved of [undefined, V('100'), V('000')]) {
        const a = page({ cookie: saved, status: 'hold' });
        const b = page({ jar: a.jar });
        await change(a, 'ads');
        beforeGrant(a, () => b.$(REJECT_ALL).click());
        a.held[0].resolve(204);
        await settle();
        assert.equal(b.posts.length, 1, 'pressed in the gap');
        assert.equal(a.consentCookie(), V('000'));
        assert.deepEqual(a.configs(), []);
        assert.equal(a.line(), ONLY_NECESSARY);
    }
});

test('two tabs: a grant is looked at again before anything starts, as a tab may see the other’s refusal late', async () => {
    const a = page({ status: 'hold', look: 40 });
    const b = page({ jar: a.jar });
    await a.click(ACCEPT);
    const own = /__Host-bs_consent_press=[^;]*/.exec(a.d.cookie)[0];
    let late = false;
    const cookie = beforeGrant(a, () => {
        b.$(REJECT).click();
        late = true;
        setTimeout(() => { late = false; }, 15);
    });
    const set = Object.getOwnPropertyDescriptor(a.d, 'cookie').set;
    Object.defineProperty(a.d, 'cookie', { configurable: true, set, get: () => { const all = cookie.get.call(a.d); return late ? all.replace(/__Host-bs_consent_press=[^;]*/, own) : all; } });
    a.held[0].resolve(204);
    await settle();
    assert.equal(a.consentCookie(), V('110'), 'written before the refusal was seen');
    assert.deepEqual([a.configs(), a.line(), a.$(ACCEPT).textContent], [[], null, 'Đang lưu…'], 'nothing starts and nothing is said yet');
    await later(80);
    assert.equal(a.consentCookie(), V('000'));
    assert.deepEqual(a.configs(), []);
    assert.equal(a.line(), ONLY_NECESSARY);
});

test('a grant no newer press followed takes effect after that look; a refusal pressed here meanwhile wins', async () => {
    const p = page({ look: 20 });
    await p.click(ACCEPT);
    assert.equal(p.bar.hidden, false);
    await later(60);
    assert.equal(p.consentCookie(), V('110'));
    assert.deepEqual(p.configs(), [ADS]);
    assert.equal(p.bar.hidden, true);

    const q = page({ look: 20 });
    await q.click(ACCEPT);
    await q.click(REJECT);
    await later(60);
    assert.equal(q.consentCookie(), V('000'));
    assert.deepEqual(q.configs(), []);
    assert.equal(q.reloads.length, 1, 'said by the next page, as after any grant withdrawn');
    assert.equal(q.win.sessionStorage.getItem('bs_consent_said'), '000');
});

test('a grant that landed counts as what its press left: a page frozen in the middle of its own look does not take it back', async () => {
    const a = page({ look: 150 });
    const b = page({ jar: a.jar });
    await a.click(ACCEPT);
    await b.click(REJECT);
    assert.equal(a.consentCookie(), V('000'));
    await b.click('#sf-cookie-dlg [data-sf-consent-do="accept"]');
    assert.equal(a.consentCookie(), V('110'));
    await later(250);
    assert.equal(a.consentCookie(), V('110'));
    assert.equal(b.posts.length, 2);
});

test('a first visitor who leaves during that look keeps the key the website recorded the grant under', async () => {
    const p = page({ look: 60 });
    await p.click(ACCEPT);
    assert.deepEqual([p.consentCookie(), p.line()], [V('110'), null], 'still looking');
    assert.equal(p.memoNow().k, p.posts[0].body.visitor_key);
    await later(120);
});

test('«Đồng ý» pressed again after a refusal in another tab is the newest press: it is sent again and kept', async () => {
    const a = page({ status: 'hold' });
    const b = page({ jar: a.jar });
    await a.click(ACCEPT);
    await b.click(REJECT);
    await a.click(ACCEPT);
    assert.equal(a.posts.length, 2);
    a.held[0].resolve(204);
    await settle();
    assert.equal(a.consentCookie(), V('000'), 'the first one is no longer waited for');
    a.held[1].resolve(204);
    await settle();
    assert.equal(a.consentCookie(), V('110'));
    assert.equal(a.line(), 'Đã lưu: cho phép mọi loại cookie.');
});

test('a grant dropped for a choice that does not answer this notice says it was not saved, where the visitor is', async () => {
    const english = `v2.100.en:${VERSION}`;
    for (const closed of [false, true]) {
        const p = page({ cookie: V('000'), status: 'hold' });
        await change(p, 'ads');
        if (closed) await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');
        p.d.cookie = `__Host-bs_consent=${english}; Path=/; Secure`;
        p.held[0].resolve(204);
        await settle();
        assert.equal(p.consentCookie(), english);
        assert.equal(p.dialog.hasAttribute('open'), !closed);
        assert.equal(failure(p, 1), FAILED);
        assert.equal(lost(p), closed ? CLOSED : null);
        assert.equal(p.line(), null);
        assert.deepEqual(p.configs(), []);
        assert.equal(p.$('[data-sf-consent-group="ads"]').getAttribute('aria-checked'), 'true', 'the switches stay as set');
    }
});

test('a dropped grant leaves the key another tab stored, under which the choice that stands is recorded', async () => {
    for (const [stored, kept] of [[memoOf(), KEY_B], [null, null], [{ k: 'x' }, null]]) {
        const p = page({ status: 'hold' });
        await p.click(ACCEPT);
        p.d.cookie = `__Host-bs_consent=${V('000')}; Path=/; Secure`;
        p.win.localStorage.setItem('bs_consent', JSON.stringify(stored));
        p.held[0].resolve(204);
        await settle();
        assert.equal(p.memoNow().k, kept ?? p.posts[0].body.visitor_key);
    }
});

test('a failed «Đồng ý» on the bar never says a group was turned off that the visitor has no switch for', async () => {
    const older = 'v2.010.vi:default-bbbbbbbbbbbb';
    for (const setup of [{ groups: ['analytics'] }, { gpc: true }]) {
        const p = page({ ...setup, cookie: older, status: 500 });
        await p.click(ACCEPT);
        assert.equal(failure(p, 0), FAILED, JSON.stringify(setup));
    }
});

test('while the notice shows, the end of the page keeps room for it, and a focus under it scrolls out', async () => {
    const { Observer, fire } = observerStub();
    for (const [bottom, strip, room] of [['68px', 56, '100px'], ['24px', undefined, '112px']]) {
        const sizes = { 'sf-fc-bar': { offsetHeight: 56 }, notice: { offsetHeight: 80 } };
        const p = page({ bar: strip === undefined, cookie: V('100'), status: 'hold', sizes, observer: Observer, ...(strip ? { strip: { now: strip } } : {}) });
        const box = p.$('[data-sf-consent-lost]');
        const root = p.d.documentElement.style;
        box.className = 'notice';
        box.parentElement.style.bottom = bottom;
        const scrolls = [];
        p.$('[data-sf-consent-open]').scrollIntoView = (how) => scrolls.push([how, root.scrollPaddingBottom]);
        await change(p, 'ads');
        await p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');
        assert.equal(p.$('.sf-cookie-room').hidden, true);
        p.held[0].resolve(500);
        await settle();
        // the contact strip has its own room at the end of the page
        assert.equal(lost(p), CLOSED);
        assert.equal(p.$('.sf-cookie-room').hidden, false);
        assert.equal(root.getPropertyValue('--sf-consent-h'), room);
        assert.equal(root.scrollPaddingBottom, `${88 + parseFloat(bottom)}px`);
        assert.deepEqual(scrolls, [[{ block: 'nearest' }, root.scrollPaddingBottom]], 'the link the focus came back to is not left under it');

        sizes.notice.offsetHeight = 100;
        assert.equal(fire(box), 1);
        assert.equal(root.getPropertyValue('--sf-consent-h'), `${parseFloat(room) + 20}px`);

        if (strip) {
            await p.click('[data-sf-consent-lost] button');
        } else {
            await p.click(REJECT_ALL);
        }
        assert.equal(lost(p), null);
        assert.equal(p.$('.sf-cookie-room').hidden, true);
        assert.deepEqual([root.getPropertyValue('--sf-consent-h'), root.scrollPaddingBottom], ['', '']);
        assert.equal(fire(box), 0, 'no longer watched');
    }
});

test('the bar’s failure line stands with its words, which scroll to it', async () => {
    const p = page({ status: 500, sizes: { 'sf-cookie__text': { offsetTop: 14 }, 'sf-cookie__alert': { offsetTop: 214, offsetHeight: 60 } } });
    const text = p.$('.sf-cookie__text');
    assert.ok(text.contains(p.$('.sf-cookie [data-sf-consent-failed]')));
    await p.click(ACCEPT);
    assert.deepEqual([text.scrollTop, p.bar.scrollTop], [200, 0]);
    p.answer.status = 'hold';
    await p.click(ACCEPT);
    assert.equal(text.scrollTop, 0);

    // a wide bar with large text: its words are no box of their own, the bar scrolls
    Object.defineProperty(text, 'scrollTop', { get: () => 0, set: () => {} });
    p.held[0].resolve(500);
    await settle();
    assert.equal(p.bar.scrollTop, 200);
});
