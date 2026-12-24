// The «Chat» button's script (resources/js/sf-chat.js) in a DOM without a browser, with the providers
// played by the test: nothing is asked for before a press; who reads the sentence first; one script
// however often the button is pressed; the wait that runs out, a script the browser refuses, a frame the
// page's policy refuses, «Thử lại»; the window closed again; keyboard and focus.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { agreed, start } from '../../resources/js/sf-chat.js';

const TAWK = { t: 'tawk', s: 'https://embed.tawk.to/64f1a2b3c4d5e6f7a8b9c0d1/1habcde' };
const ZALO = { t: 'zalo_oa', s: 'https://sp.zalo.me/plugins/sdk.js', o: '1234567890' };
const YES = 'v2.111.vi:n1';
const banner = `<dialog data-sf-consent='${JSON.stringify({ l: 'vi', v: 'n1', p: '/_consent', g: ['analytics', 'ads'] })}'></dialog>`;
const later = (ms = 0) => new Promise((done) => setTimeout(done, ms));

function page(config, { cookie = '', dialog = banner, url = 'https://mau.test/', wait = 40, storage = null, visits = {} } = {}) {
    const dom = new JSDOM(`<!doctype html><html><head></head><body>${dialog}<div class="sf-fc sf-fc--chat"><nav class="sf-fc__float">
        <div class="sf-chat" data-sf-chat='${JSON.stringify(config)}' hidden>
            <div class="sf-chat__panel" id="sf-chat-ask" role="dialog" hidden><button type="button" id="agree" data-sf-chat-do="agree">Mở khung chat</button><a id="call" href="tel:0912345678">Gọi điện thay</a></div>
            <div class="sf-chat__panel" id="sf-chat-failed" role="alert" hidden><button type="button" id="retry" data-sf-chat-do="retry">Thử lại</button></div>
            <button type="button" class="sf-chat__btn" aria-label="Mở khung chat" aria-expanded="false" data-busy="Đang mở…" data-busy-aria="Đang mở khung chat"><span class="sf-chat__t">Chat</span></button>
        </div></nav></div></body></html>`, { url, pretendToBeVisual: true });
    const w = dom.window;
    const d = w.document;
    if (cookie) d.cookie = cookie;
    for (const [k, v] of Object.entries(visits)) w.sessionStorage.setItem(k, v);
    if (storage) Object.defineProperty(w, 'sessionStorage', { get: storage });
    const seen = [];
    w.ResizeObserver = class {
        constructor(run) {
            this.run = run;
            seen.push(this);
        }
        observe() {}
        disconnect() {
            this.off = true;
        }
    };
    start(w, wait ? { wait } : {});
    const q = (s) => d.querySelector(s);
    const button = q('.sf-chat__btn');
    return {
        w, d, button, seen, group: q('.sf-fc'), ask: q('#sf-chat-ask'), failed: q('#sf-chat-failed'),
        scripts: () => [...d.querySelectorAll('script')], press: () => button.click(),
        fire: (el, type) => el.dispatchEvent(new w.Event(type)),
        // Tawk.to's script has run and drawn its window
        tawk() {
            const calls = [];
            Object.assign(w.Tawk_API, { maximize: () => calls.push('maximize'), hideWidget: () => calls.push('hide'), showWidget: () => calls.push('show') });
            w.Tawk_API.onLoad();
            return calls;
        },
    };
}
const own = (value, name = '__Host-bs_consent') => `${name}=${value}; Path=/; Secure`;

test('nothing of the provider is asked for before the press, and the button only shows with its script', () => {
    const p = page(TAWK, { cookie: own(YES) });
    assert.equal(p.d.querySelector('.sf-chat').hidden, false);
    assert.equal(p.d.querySelectorAll('script, iframe, link, img').length, 0);
    assert.equal(p.w.Tawk_API, undefined);
});

test('a visitor who agreed to cookies gets the chat at once; pressing again while it opens loads nothing twice', () => {
    const p = page(TAWK, { cookie: own(YES) });
    p.button.focus();
    p.press();
    p.press();
    p.press();
    assert.deepEqual(p.scripts().map((s) => s.src), [TAWK.s]);
    assert.equal(p.button.getAttribute('aria-busy'), 'true');
    assert.equal(p.button.getAttribute('aria-label'), 'Đang mở khung chat');
    assert.equal(p.button.textContent, 'Đang mở…');
    assert.equal(p.ask.hidden, true);

    assert.deepEqual(p.tawk(), ['show', 'maximize']);
    assert.equal(p.button.hidden, true);
    assert.equal(p.button.hasAttribute('aria-busy'), false);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), true);
});

test('closing Tawk.to’s window puts its own button away and brings ours back, and the next press opens it without a second script', async () => {
    const p = page(TAWK, { cookie: own(YES) });
    p.press();
    const calls = p.tawk();
    p.w.Tawk_API.onChatMinimized();
    assert.equal(calls.at(-1), 'hide');
    assert.equal(p.button.hidden, false);
    assert.equal(p.button.textContent, 'Chat');
    assert.equal(p.d.activeElement, p.button);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), false);
    p.press();
    assert.deepEqual(calls.slice(-2), ['show', 'maximize']);
    assert.equal(p.scripts().length, 1);
    assert.equal(p.button.hidden, true);
    await later(60);
    assert.equal(p.failed.hidden, true, 'the wait stopped when it opened');
});

for (const [who, options] of Object.entries({
    'has not answered': {},
    'refused': { cookie: own('v2.000.vi:n1') },
    'allowed measuring and ads only': { cookie: own('v2.110.vi:n1') },
    'answered an older notice': { cookie: own('v2.111.vi:n0') },
    'answered in another language only': { cookie: own('v2.111.en:n1') },
    'reads a page that asks nothing': { dialog: '', cookie: own(YES) },
    'carries only a plain cookie on an https page': { cookie: own(YES, 'bs_consent') },
    'agreed to the other provider in this visit': { visits: { 'sf-chat-ok': 'zalo_oa' } },
})) {
    test(`a visitor who ${who} reads the sentence first`, () => {
        const p = page(TAWK, options);
        const before = p.d.cookie;
        p.press();
        assert.equal(p.ask.hidden, false);
        assert.equal(p.button.getAttribute('aria-expanded'), 'true');
        assert.equal(p.d.activeElement.id, 'agree');
        assert.equal(p.scripts().length, 0);
        p.d.getElementById('agree').click();
        assert.equal(p.ask.hidden, true);
        assert.equal(p.scripts().length, 1);
        assert.equal(p.d.activeElement, p.button, 'focus does not fall off the page');
        assert.equal(p.w.sessionStorage.getItem('sf-chat-ok'), 'tawk');
        assert.equal(p.d.cookie, before, 'the cookie choice stays as it was');
    });
}

test('the yes given at the sentence holds for the rest of the visit, or for the page when the browser keeps nothing', () => {
    const next = page(TAWK, { visits: { 'sf-chat-ok': 'tawk' } });
    next.press();
    assert.equal(next.ask.hidden, true);
    assert.equal(next.scripts().length, 1);

    const p = page(TAWK, { storage: () => { throw new Error('blocked'); } });
    p.press();
    p.d.getElementById('agree').click();
    p.tawk();
    p.w.Tawk_API.onChatMinimized();
    p.press();
    assert.equal(p.ask.hidden, true);
});

test('Esc, or the button again, closes the sentence without loading anything, focus back on the button', () => {
    const p = page(TAWK);
    p.press();
    p.d.activeElement.dispatchEvent(new p.w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.equal(p.ask.hidden, true);
    assert.equal(p.button.getAttribute('aria-expanded'), 'false');
    assert.equal(p.d.activeElement, p.button);
    p.press();
    assert.equal(p.ask.hidden, false);
    p.press();
    assert.equal(p.ask.hidden, true);
    assert.equal(p.scripts().length, 0);
    assert.equal(p.w.sessionStorage.length, 0);
});

test('not open in time: the panel says so; «Thử lại» waits for the same script, and a late one opens nothing by itself', async () => {
    const p = page(TAWK, { cookie: own(YES) });
    p.press();
    assert.equal(p.failed.hidden, true);
    await later(60);
    assert.equal(p.failed.hidden, false);
    assert.equal(p.button.hasAttribute('aria-busy'), false);
    assert.equal(p.button.textContent, 'Chat');

    assert.deepEqual(p.tawk(), ['hide']);
    assert.equal(p.button.hidden, false);
    p.d.getElementById('retry').click();
    assert.equal(p.failed.hidden, true);
    assert.equal(p.scripts().length, 1);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), true);
});

test('the wait is ten seconds', () => {
    const p = page(TAWK, { cookie: own(YES), wait: 0 });
    let asked = 0;
    p.w.setTimeout = (run, ms) => (asked = ms);
    p.press();
    assert.equal(asked, 10000);
});

test('a script the browser refuses is told at once, and «Thử lại» asks for it again', () => {
    const p = page(TAWK, { cookie: own(YES) });
    p.press();
    p.fire(p.scripts()[0], 'error');
    assert.equal(p.failed.hidden, false);
    assert.equal(p.scripts().length, 0);
    p.d.getElementById('retry').click();
    assert.equal(p.scripts().length, 1);
    assert.equal(p.button.getAttribute('aria-busy'), 'true');
});

/** Zalo's script turns the box into its frame. */
const zaloFrame = (p) => {
    const frame = p.d.createElement('iframe');
    Object.defineProperty(frame, 'offsetHeight', { get: () => p.high, configurable: true });
    p.d.querySelector('.zalo-chat-widget').append(frame);
    p.fire(frame, 'load');
    return frame;
};

test('Zalo OA: its box names the account, its frame opens the chat, closing it brings the group back, and it opens again', () => {
    const p = page(ZALO, { cookie: own(YES) });
    p.press();
    const box = p.d.querySelector('.zalo-chat-widget');
    assert.deepEqual([box.dataset.oaid, box.dataset.autopopup], ['1234567890', '1']);
    assert.deepEqual(p.scripts().map((s) => s.src), [ZALO.s]);
    let reloads = 0;
    p.w.ZaloSocialSDK = { reload: () => reloads++ };
    p.fire(p.scripts()[0], 'load');
    p.high = 60;
    zaloFrame(p);
    assert.equal(p.button.hidden, true);
    const watch = p.seen.at(-1);
    watch.run();
    assert.equal(p.button.hidden, true, 'its own small button first, then the window');
    p.high = 460;
    watch.run();
    p.high = 60;
    watch.run();
    assert.equal(p.button.hidden, false);
    assert.equal(p.d.querySelector('.zalo-chat-widget'), null, 'never two buttons');
    p.press();
    assert.equal(reloads, 1);
    assert.equal(p.scripts().length, 1);
    assert.equal(p.d.querySelectorAll('.zalo-chat-widget').length, 1);
});

test('a frame the page’s policy refuses is told at once; a report-only policy and another host change nothing', () => {
    const p = page(ZALO, { cookie: own(YES) });
    const refuse = (blockedURI, disposition = 'enforce') => p.d.dispatchEvent(Object.assign(new p.w.Event('securitypolicyviolation'), { blockedURI, disposition, effectiveDirective: 'frame-src' }));
    p.press();
    zaloFrame(p);
    refuse('https://page.widget.zalo.me/x', 'report');
    refuse('https://other.test');
    refuse('https://notzalo.me');
    assert.equal(p.failed.hidden, true);
    refuse('https://page.widget.zalo.me');
    assert.equal(p.failed.hidden, false);
    assert.equal(p.button.hidden, false);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), false);
    assert.equal(p.d.querySelector('.zalo-chat-widget'), null);
});

test('the plain cookie counts over http on an own domain, never on a platform subdomain, and never beside a second one', () => {
    const http = (cfg, cookie = `bs_consent=${YES}`) => ({
        location: { protocol: 'http:' },
        document: { cookie, querySelector: () => ({ getAttribute: () => JSON.stringify({ l: 'vi', v: 'n1', ...cfg }) }) },
    });
    assert.equal(agreed(http({})), true);
    assert.equal(agreed(http({ s: 1 })), false);
    assert.equal(agreed(http({}, `bs_consent=${YES}; bs_consent=${YES}`)), false);
});
