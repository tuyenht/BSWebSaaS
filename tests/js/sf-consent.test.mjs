// The consent banner's island (resources/js/sf-consent.js) on a page that also runs the Google tag's init
// script (GoogleTag::INIT, read from the PHP constant): `node --test tests/js/sf-consent.test.mjs`. The
// markup mirrors theme::partials.consent; jsdom has no native <dialog>, so the island's own fallback opens
// and closes it (Esc and the focus ring of the real one are checked in a browser).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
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
const ADS = 'AW-123456789';

const groupHtml = (group) => `<div class="sf-cookie-dlg__group"><p id="sf-cookie-g-${group}">${group}</p>
    <button type="button" class="sf-cookie-sw" role="switch" aria-checked="false" aria-labelledby="sf-cookie-g-${group}" data-sf-consent-group="${group}" data-on="Bật" data-off="Tắt"><span>Tắt</span><span class="sf-cookie-sw__track"></span></button></div>`;

/** A page with the banner for $groups (and the Google tag for Ads), for a visitor with $cookie / $memo / $gpc. */
function page({ groups = ['analytics', 'ads'], version = 'default-aaaaaaaaaaaa', cookie, memo, gpc } = {}) {
    const cfg = JSON.stringify({ l: 'vi', v: version, p: '/_consent', g: groups }).replace(/"/g, '&quot;');
    const tag = JSON.stringify({ ads: ADS, a: false, now: false }).replace(/"/g, '&quot;');
    const dom = new JSDOM(
        `<!doctype html><head><script data-sf-gtag="${tag}">${INIT}</script></head><body>
<a class="sf-skip" href="#main">Bỏ qua</a><header>h</header><main id="main">m</main>
<footer><button type="button" data-sf-consent-open>Cài đặt cookie</button></footer>
<div class="sf-cookie" role="region" aria-label="Thông báo cookie" data-sf-consent="${cfg}" hidden>
  <p>Website dùng cookie</p>
  <button type="button" data-sf-consent-do="reject">Từ chối</button>
  <button type="button" data-sf-consent-do="options">Tùy chọn</button>
  <button type="button" data-sf-consent-do="accept">Đồng ý tất cả</button>
</div>
<div class="sf-cookie-room" hidden></div>
<dialog class="sf-cookie-dlg" id="sf-cookie-dlg">
  <button type="button" data-sf-consent-do="close" aria-label="Đóng">×</button>
  ${groups.includes('ads') ? '<p data-sf-consent-gpc hidden>GPC</p>' : ''}
  <button type="button" role="switch" aria-checked="true" disabled>Luôn bật</button>
  ${groups.map(groupHtml).join('')}
  <button type="button" data-sf-consent-do="reject">Từ chối tất cả</button>
  <button type="button" data-sf-consent-do="save">Lưu lựa chọn</button>
  <button type="button" data-sf-consent-do="accept">Đồng ý tất cả</button>
</dialog>
<div class="sf-cookie-toast" role="status"><span class="sf-cookie-toast__box" hidden>Đã lưu</span></div>
</body>`,
        {
            url: 'https://a.test/',
            runScripts: 'dangerously',
            beforeParse(win) {
                if (gpc !== undefined) Object.defineProperty(win.navigator, 'globalPrivacyControl', { configurable: true, get: () => gpc });
                if (cookie !== undefined) win.document.cookie = `bs_consent=${cookie}; Path=/`;
                if (memo !== undefined) win.localStorage.setItem('bs_consent', JSON.stringify(memo));
            },
        },
    );
    const win = dom.window;
    const posts = [];
    win.fetch = (url, init) => {
        posts.push({ url, ...init, body: JSON.parse(init.body) });
        return Promise.resolve({});
    };
    start(win);
    const d = win.document;
    const $ = (selector) => d.querySelector(selector);
    const click = (selector) => $(selector).dispatchEvent(new win.MouseEvent('click', { bubbles: true }));
    const configs = () => Array.from(win.dataLayer, (args) => Array.from(args)).filter((c) => c[0] === 'config').map((c) => c[1]);
    const updates = () => JSON.parse(JSON.stringify(Array.from(win.dataLayer, (args) => Array.from(args)).filter((c) => c[0] === 'consent' && c[1] === 'update').map((c) => c[2])));
    const consentCookie = () => /(?:^|; )bs_consent=([^;]*)/.exec(d.cookie)?.[1] ?? null;

    return { win, d, $, click, posts, configs, updates, consentCookie, bar: $('.sf-cookie'), dialog: $('#sf-cookie-dlg') };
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

test('«Đồng ý tất cả»: the cookie, the record, the Ads tag configured at once, the bar gone', () => {
    const p = page();
    p.click('.sf-cookie [data-sf-consent-do="accept"]');

    // functional is not offered on this page (no tool needs it), so it is not granted
    assert.equal(p.consentCookie(), 'v1.110');
    assert.deepEqual(p.updates(), [{ ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'granted', analytics_storage: 'granted' }]);
    assert.deepEqual(p.configs(), [ADS]);
    assert.equal(p.bar.hidden, true);
    assert.equal(p.d.documentElement.style.getPropertyValue('--sf-consent-h'), '');
    assert.equal(p.$('.sf-cookie-toast__box').hidden, true, 'the line is said only after a refusal');

    assert.equal(p.posts.length, 1);
    const [post] = p.posts;
    assert.equal(post.url, '/_consent');
    assert.equal(post.method, 'POST');
    assert.equal(post.credentials, 'omit');
    assert.equal(post.keepalive, true);
    assert.equal(post.headers['Content-Type'], 'text/plain');
    assert.match(post.body.visitor_key, /^[A-Za-z0-9_-]{22,64}$/);
    assert.deepEqual({ ...post.body, visitor_key: 'k' }, { visitor_key: 'k', locale: 'vi', version: 'default-aaaaaaaaaaaa', source: 'banner', gpc: false, choices: { analytics: true, ads: true, functional: false } });
});

test('«Từ chối»: nothing granted, nothing configured, the saved line for 4 seconds', () => {
    const p = page();
    p.click('.sf-cookie [data-sf-consent-do="reject"]');

    assert.equal(p.consentCookie(), 'v1.000');
    assert.deepEqual(p.configs(), []);
    assert.deepEqual(p.updates(), [{ ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' }]);
    assert.equal(p.bar.hidden, true);
    assert.equal(p.$('.sf-cookie-toast__box').hidden, false);
    assert.deepEqual(p.posts[0].body.choices, { analytics: false, ads: false, functional: false });
    assert.equal(p.posts[0].body.source, 'banner');
});

test('Global Privacy Control: «Đồng ý tất cả» never grants Advertising, and the tag stays held', () => {
    const p = page({ gpc: true });
    p.click('.sf-cookie [data-sf-consent-do="accept"]');

    assert.equal(p.consentCookie(), 'v1.100');
    assert.deepEqual(p.configs(), []);
    assert.equal(p.posts[0].body.gpc, true);
    assert.deepEqual(p.posts[0].body.choices, { analytics: true, ads: false, functional: false });
});

test('a group the page does not offer is never granted', () => {
    const p = page({ groups: ['analytics'] });
    p.click('.sf-cookie [data-sf-consent-do="accept"]');

    assert.equal(p.consentCookie(), 'v1.100');
    assert.deepEqual(p.configs(), []);
});

test('a returning visitor: no bar, and their choice reaches the tag on load', () => {
    const memo = { k: 'A'.repeat(24), l: 'vi', v: 'default-aaaaaaaaaaaa' };
    const granted = page({ cookie: 'v1.010', memo });
    assert.equal(granted.bar.hidden, true);
    assert.deepEqual(granted.configs(), [ADS]);
    assert.equal(granted.posts.length, 0);

    const refused = page({ cookie: 'v1.000', memo });
    assert.equal(refused.bar.hidden, true);
    assert.deepEqual(refused.configs(), []);
});

test('a choice made under an older notice of this language is asked again; another language’s is kept', () => {
    const stale = page({ cookie: 'v1.110', memo: { k: 'A'.repeat(24), l: 'vi', v: 'default-000000000000' } });
    assert.equal(stale.bar.hidden, false);
    assert.equal(stale.consentCookie(), null);
    assert.deepEqual(stale.configs(), []);

    const otherLanguage = page({ cookie: 'v1.110', memo: { k: 'A'.repeat(24), l: 'en', v: 'default-000000000000' } });
    assert.equal(otherLanguage.bar.hidden, true);
    assert.deepEqual(otherLanguage.configs(), [ADS]);
});

test('«Tùy chọn»: every switch off; turning one on and saving grants that group alone, from the banner', () => {
    const p = page();
    p.click('.sf-cookie [data-sf-consent-do="options"]');

    assert.ok(p.dialog.hasAttribute('open'));
    const switches = [...p.dialog.querySelectorAll('[data-sf-consent-group]')];
    assert.deepEqual(switches.map((sw) => sw.getAttribute('aria-checked')), ['false', 'false'], 'nothing pre-checked');

    p.click('[data-sf-consent-group="ads"]');
    assert.equal(p.$('[data-sf-consent-group="ads"]').getAttribute('aria-checked'), 'true');
    assert.equal(p.$('[data-sf-consent-group="ads"]').textContent, 'Bật');
    p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');

    assert.equal(p.consentCookie(), 'v1.010');
    assert.deepEqual(p.configs(), [ADS]);
    assert.equal(p.dialog.hasAttribute('open'), false);
    assert.equal(p.bar.hidden, true);
    assert.equal(p.posts[0].body.source, 'banner');
});

test('× closes the dialog with no change and gives focus back to what opened it', () => {
    const p = page();
    const options = p.$('.sf-cookie [data-sf-consent-do="options"]');
    options.focus();
    p.click('.sf-cookie [data-sf-consent-do="options"]');
    p.click('[data-sf-consent-group="analytics"]');
    p.click('#sf-cookie-dlg [data-sf-consent-do="close"]');

    assert.equal(p.dialog.hasAttribute('open'), false);
    assert.equal(p.consentCookie(), null);
    assert.equal(p.posts.length, 0);
    assert.equal(p.bar.hidden, false, 'the bar still asks');
    assert.equal(p.d.activeElement, options);
});

test('the footer link opens the dialog with the saved choice; refusing all of it is a withdrawal', () => {
    const p = page({ cookie: 'v1.110', memo: { k: 'B'.repeat(24), l: 'vi', v: 'default-aaaaaaaaaaaa' } });
    p.click('[data-sf-consent-open]');

    assert.deepEqual([...p.dialog.querySelectorAll('[data-sf-consent-group]')].map((sw) => sw.getAttribute('aria-checked')), ['true', 'true']);
    p.click('#sf-cookie-dlg [data-sf-consent-do="reject"]');

    assert.equal(p.consentCookie(), 'v1.000');
    assert.equal(p.posts[0].body.source, 'withdraw');
    assert.equal(p.posts[0].body.visitor_key, 'B'.repeat(24), 'the same visitor key');
    assert.equal(p.$('.sf-cookie-toast__box').hidden, false);
});

test('a change from the footer link that still grants something is a settings change', () => {
    const p = page({ cookie: 'v1.110', memo: { k: 'B'.repeat(24), l: 'vi', v: 'default-aaaaaaaaaaaa' } });
    p.click('[data-sf-consent-open]');
    p.click('[data-sf-consent-group="ads"]');
    p.click('#sf-cookie-dlg [data-sf-consent-do="save"]');

    assert.equal(p.consentCookie(), 'v1.100');
    assert.equal(p.posts[0].body.source, 'settings');
});

test('under GPC the dialog locks Advertising off and says why', () => {
    const p = page({ gpc: true, cookie: 'v1.110', memo: { k: 'B'.repeat(24), l: 'vi', v: 'default-aaaaaaaaaaaa' } });
    p.click('[data-sf-consent-open]');

    const ads = p.$('[data-sf-consent-group="ads"]');
    assert.equal(ads.disabled, true);
    assert.equal(ads.getAttribute('aria-checked'), 'false');
    assert.equal(p.$('[data-sf-consent-gpc]').hidden, false);
    p.click('[data-sf-consent-group="ads"]');
    assert.equal(ads.getAttribute('aria-checked'), 'false');
});

test('Tab and Shift+Tab go round the dialog', () => {
    const p = page();
    p.click('.sf-cookie [data-sf-consent-do="options"]');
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

test('no storage: the choice is still written and recorded, with a fresh key', () => {
    const p = page();
    Object.defineProperty(p.win, 'localStorage', { configurable: true, get: () => { throw new Error('blocked'); } });
    p.click('.sf-cookie [data-sf-consent-do="reject"]');

    assert.equal(p.consentCookie(), 'v1.000');
    assert.match(p.posts[0].body.visitor_key, /^[A-Za-z0-9_-]{22,64}$/);
});
