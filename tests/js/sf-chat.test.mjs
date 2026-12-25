// The «Chat» button's script (resources/js/sf-chat.js) in a DOM without a browser, with the providers
// played by the test: nothing is asked for before a press; who reads the sentence first; one script
// however often the button is pressed; what counts as open, and what does not (a frame that only loaded, a
// stranger's message); the wait that runs out, a script the browser refuses, a frame the page's policy
// refuses, «Thử lại»; the window closed again; where the group stands beside it; keyboard and focus.
import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { JSDOM } from 'jsdom';
import { start } from '../../resources/js/sf-chat.js';

const TAWK = { t: 'tawk', s: 'https://embed.tawk.to/64f1a2b3c4d5e6f7a8b9c0d1/1habcde' };
const ZALO = { t: 'zalo_oa', s: 'https://sp.zalo.me/plugins/sdk.js', o: '1234567890' };
const YES = 'v2.111.vi:n1';
const NO = 'v2.000.vi:n1';
const FRAME = 'https://page.widget.zalo.me';
/** The visitor agreed at the sentence earlier in this visit. */
const said = (tool) => ({ visits: { 'sf-chat-ok': `${tool.t} ` } });
const pages = [];
afterEach(() => pages.splice(0).forEach((w) => w.close())); // an open chat keeps a timer
const later = (ms = 0) => new Promise((done) => setTimeout(done, ms));

function page(config, { cookie = '', url = 'https://mau.test/', wait = 40, storage = null, visits = {}, low = null, resize = null } = {}) {
    const dom = new JSDOM(`<!doctype html><html><head></head><body><div class="sf-fc sf-chat__group"><nav class="sf-fc__float sf-fc__float--right">
        <div class="sf-chat" data-sf-chat='${JSON.stringify(config)}' hidden>
            <div class="sf-chat__panel" id="sf-chat-ask" role="dialog" tabindex="-1" hidden><button type="button" id="agree" data-sf-chat-do="agree">Mở khung chat</button><a id="call" href="tel:0912345678">Gọi điện thay</a><button type="button" class="sf-chat__x" data-sf-chat-do="close" aria-label="Đóng"></button></div>
            <div class="sf-chat__panel" id="sf-chat-failed" role="alert" tabindex="-1" hidden><button type="button" id="retry" data-sf-chat-do="retry">Thử lại</button><button type="button" class="sf-chat__x" data-sf-chat-do="close" aria-label="Đóng"></button></div>
            <button type="button" class="sf-chat__btn" aria-label="Mở khung chat" aria-expanded="false" data-busy="Đang mở…" data-busy-aria="Đang mở khung chat"><span class="sf-chat__t">Chat</span></button>
        </div><a id="zalo" href="https://zalo.me/1">Zalo</a></nav><div class="sf-fc-bar"><span class="sf-fc-bar__dot--up"></span></div></div></body></html>`, { url, pretendToBeVisual: true });
    const w = dom.window;
    const d = w.document;
    pages.push(w);
    if (cookie) d.cookie = cookie;
    for (const [k, v] of Object.entries(visits)) w.sessionStorage.setItem(k, v);
    if (storage) Object.defineProperty(w, 'sessionStorage', { get: storage });
    if (low) w.matchMedia = () => low;
    if (resize) w.ResizeObserver = resize;
    start(w, wait ? { wait } : {});
    const q = (s) => d.querySelector(s);
    const button = q('.sf-chat__btn');
    return {
        w, d, button, group: q('.sf-fc'), ask: q('#sf-chat-ask'), failed: q('#sf-chat-failed'),
        scripts: () => [...d.querySelectorAll('script')], press: () => button.click(),
        fire: (el, type) => el.dispatchEvent(new w.Event(type)),
        // Tawk.to's script has run and drawn its window; `answers` false: it never says that it opened
        tawk({ answers = true } = {}) {
            const calls = [];
            const maximize = () => {
                calls.push('maximize');
                if (answers) w.Tawk_API.onChatMaximized();
            };
            Object.assign(w.Tawk_API, { maximize, hideWidget: () => calls.push('hide'), showWidget: () => calls.push('show') });
            w.Tawk_API.onLoad();
            return calls;
        },
    };
}
const own = (value, name = '__Host-bs_consent') => `${name}=${value}; Path=/; Secure`;

test('nothing of the provider is asked for before the press, and the button only shows with its script', () => {
    const p = page(TAWK, { cookie: own(YES), ...said(TAWK) });
    assert.equal(p.d.querySelector('.sf-chat').hidden, false);
    assert.equal(p.d.querySelectorAll('script, iframe, link, img').length, 0);
    assert.equal(p.w.Tawk_API, undefined);
});

test('a visitor who agreed at the sentence in this visit gets the chat at once; pressing again while it opens loads nothing twice', () => {
    const p = page(TAWK, said(TAWK));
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
    const p = page(TAWK, said(TAWK));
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
    'has not answered the cookie notice': {},
    'agreed to cookies': { cookie: own(YES) },
    'refused cookies': { cookie: own(NO) },
    'allowed measuring and ads only': { cookie: own('v2.110.vi:n1') },
    'agreed to the other provider in this visit': { visits: { 'sf-chat-ok': 'zalo_oa ' } },
    'refused cookies after agreeing at the sentence': { cookie: own(NO), visits: { 'sf-chat-ok': 'tawk ' } },
    'agreed at the sentence, then changed a yes to cookies into a refusal': { cookie: own(NO), visits: { 'sf-chat-ok': `tawk __Host-bs_consent=${YES}` } },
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
        assert.match(p.w.sessionStorage.getItem('sf-chat-ok'), /^tawk /);
        assert.equal(p.d.cookie, before, 'the cookie choice stays as it was');
    });
}

test('the yes given at the sentence holds for the rest of the visit, or for the page when the browser keeps nothing', () => {
    for (const visits of [{ 'sf-chat-ok': 'tawk ' }, { 'sf-chat-ok': `tawk __Host-bs_consent=${NO}` }]) {
        // the second one agreed at the sentence after refusing cookies
        const next = page(TAWK, { visits, cookie: visits['sf-chat-ok'] === 'tawk ' ? '' : own(NO) });
        next.press();
        assert.equal(next.ask.hidden, true);
        assert.equal(next.scripts().length, 1);
    }

    const p = page(TAWK, { storage: () => { throw new Error('blocked'); } });
    p.press();
    p.d.getElementById('agree').click();
    p.tawk();
    p.w.Tawk_API.onChatMinimized();
    p.press();
    assert.equal(p.ask.hidden, true);
});

test('a yes to cookies given after the sentence keeps the yes; a refusal chosen later on the same page ends it, however often', () => {
    const p = page(TAWK);
    const close = () => p.w.Tawk_API.onChatMinimized();
    // the cookie notice's own button: its script writes the choice when it is pressed
    const answer = (value) => {
        const b = p.d.body.appendChild(p.d.createElement('button'));
        b.addEventListener('click', () => (p.d.cookie = own(value)));
        b.click();
    };
    p.press();
    p.d.getElementById('agree').click();
    p.tawk();
    close();
    answer(YES);
    p.press();
    assert.equal(p.ask.hidden, true);
    assert.equal(p.button.hidden, true);
    close();
    for (let round = 0; round < 2; round++) {
        answer(NO);
        p.press();
        assert.equal(p.ask.hidden, false, 'the sentence comes again');
        p.d.getElementById('agree').click();
        assert.equal(p.button.hidden, true);
        close();
        answer(YES);
    }
    assert.equal(p.scripts().length, 1);
});

test('a yes that ended at a refusal stays ended, whatever the visitor allows afterwards, on this page and the next', () => {
    const p = page(TAWK, { cookie: own(YES), visits: { 'sf-chat-ok': `tawk __Host-bs_consent=${YES}` } });
    const answer = (value) => {
        const b = p.d.body.appendChild(p.d.createElement('button'));
        b.addEventListener('click', () => (p.d.cookie = own(value)));
        b.click();
    };
    answer(NO);
    answer('v2.100.vi:n1');
    assert.equal(p.w.sessionStorage.getItem('sf-chat-ok'), null);
    p.press();
    assert.equal(p.ask.hidden, false);
    assert.equal(p.scripts().length, 0);
});

test('a page shown again by the Back button takes the yes as the other pages left it', () => {
    const back = (p) => p.w.dispatchEvent(Object.assign(new p.w.Event('pageshow'), { persisted: true }));
    const p = page(TAWK, { cookie: own(YES), visits: { 'sf-chat-ok': `tawk __Host-bs_consent=${YES}` } });
    // on the next page the visitor refused, then allowed counting only
    p.w.sessionStorage.removeItem('sf-chat-ok');
    p.d.cookie = own('v2.100.vi:n1');
    back(p);
    p.press();
    assert.equal(p.ask.hidden, false);
    assert.equal(p.scripts().length, 0);

    // a browser that keeps nothing: the page's own yes stays
    const q = page(TAWK, { storage: () => { throw new Error('blocked'); } });
    q.press();
    q.d.getElementById('agree').click();
    q.tawk();
    q.w.Tawk_API.onChatMinimized();
    back(q);
    q.press();
    assert.equal(q.ask.hidden, true);
});

test('«Thử lại» after a refusal chosen while the failure was shown reads the sentence first', () => {
    const p = page(TAWK, said(TAWK));
    p.press();
    p.fire(p.scripts()[0], 'error');
    p.d.cookie = own(NO);
    p.d.getElementById('retry').click();
    assert.equal(p.ask.hidden, false);
    assert.equal(p.failed.hidden, true);
    assert.equal(p.scripts().length, 0);
    assert.equal(p.d.activeElement, p.d.getElementById('agree'));
});

test('a sentence that has to scroll takes the focus itself, so it is read from its start; Esc still closes it', () => {
    const p = page(TAWK);
    p.ask.tabIndex = -1;
    Object.defineProperty(p.ask, 'scrollHeight', { value: 240 });
    Object.defineProperty(p.ask, 'clientHeight', { value: 100 });
    p.press();
    assert.equal(p.d.activeElement, p.ask);
    p.ask.dispatchEvent(new p.w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.equal(p.ask.hidden, true);
    assert.equal(p.d.activeElement, p.button);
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
    const p = page(TAWK, said(TAWK));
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

test('Tawk.to drawn but never saying that it opened is a failure after the wait: its window is put away, and stays away when it answers late', async () => {
    const p = page(TAWK, said(TAWK));
    p.press();
    const calls = p.tawk({ answers: false });
    assert.equal(p.button.getAttribute('aria-busy'), 'true');
    assert.equal(p.button.hidden, false);
    await later(60);
    assert.equal(p.failed.hidden, false);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), false);
    assert.equal(calls.at(-1), 'hide');
    p.w.Tawk_API.onChatMaximized();
    assert.equal(calls.at(-1), 'hide');
    assert.equal(p.button.hidden, false);
    // open already, it says nothing new: asked, it says so
    p.w.Tawk_API.isChatMaximized = () => true;
    p.d.getElementById('retry').click();
    assert.equal(p.button.hidden, true);
    assert.equal(p.failed.hidden, true);
});

test('Tawk.to whose window opened a moment later without a word is asked once more when the wait ends, and stays open', async () => {
    const p = page(TAWK, said(TAWK));
    p.press();
    const calls = p.tawk({ answers: false });
    p.w.Tawk_API.isChatMaximized = () => true;
    await later(60);
    assert.equal(p.failed.hidden, true);
    assert.equal(p.button.hidden, true);
    assert.equal(calls.includes('hide'), false);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), true);
});

test('the look at the window’s place, taken again and again while it is open, ends when it closes', () => {
    const p = page(TAWK, said(TAWK));
    const running = new Set();
    p.w.setInterval = () => {
        running.add(running.size + 1);
        return running.size;
    };
    p.w.clearInterval = (id) => running.delete(id);
    p.press();
    p.tawk();
    assert.equal(running.size, 1);
    p.w.Tawk_API.onChatMinimized();
    assert.equal(running.size, 0);
});

test('Tawk.to opening by itself on a new message, after the visitor closed it, shows its window and moves the group', () => {
    const p = page(TAWK, said(TAWK));
    p.press();
    const calls = p.tawk();
    p.w.Tawk_API.onChatMinimized();
    p.w.Tawk_API.onChatMaximized();
    assert.equal(calls.at(-1), 'show');
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), true);
});

test('the wait is ten seconds', () => {
    const p = page(TAWK, { ...said(TAWK), wait: 0 });
    let asked = 0;
    p.w.setTimeout = (run, ms) => (asked = ms);
    p.press();
    assert.equal(asked, 10000);
});

test('a script the browser refuses is told at once, and «Thử lại» asks for it again', () => {
    const p = page(TAWK, said(TAWK));
    p.press();
    p.fire(p.scripts()[0], 'error');
    assert.equal(p.failed.hidden, false);
    assert.equal(p.scripts().length, 0);
    p.d.getElementById('retry').click();
    assert.equal(p.scripts().length, 1);
    assert.equal(p.button.getAttribute('aria-busy'), 'true');
});

/** Zalo's script turns the box into its frame; the frame has loaded, whatever it loaded. */
const zaloFrame = (p) => {
    const frame = p.d.createElement('iframe');
    p.d.querySelector('.zalo-chat-widget').append(frame);
    p.fire(frame, 'load');
    return frame;
};
/** What the page inside the frame tells the page that holds it. */
const tell = (p, frame, cmd, { origin = FRAME, source = frame.contentWindow } = {}) =>
    p.w.dispatchEvent(new p.w.MessageEvent('message', { data: { cmd, width: 350, height: 470 }, origin, source }));
const OPEN = 'zchat_widget_open_chat_box';
const SHUT = 'zchat_widget_close_chat_box';

test('Zalo OA: its box names the account and a width, its frame says that it opened, closing it brings the group back, and it opens again', () => {
    const p = page(ZALO, said(ZALO));
    Object.defineProperty(p.d.documentElement, 'clientWidth', { value: 1366 });
    p.press();
    const box = p.d.querySelector('.zalo-chat-widget');
    assert.equal(box.classList.contains('sf-chat__zalo'), true, 'sf-chat.css keeps its frame within the screen');
    assert.deepEqual([box.dataset.oaid, box.dataset.autopopup, box.dataset.width, box.dataset.height], ['1234567890', '1', '350', '470']);
    assert.deepEqual(p.scripts().map((s) => s.src), [ZALO.s]);
    const did = [];
    p.w.ZaloSocialSDK = { reload: () => did.push('reload'), openChatWidget: () => did.push('open') };
    p.fire(p.scripts()[0], 'load');
    const frame = zaloFrame(p);
    assert.equal(p.button.getAttribute('aria-busy'), 'true', 'a loaded frame is not an open chat');
    assert.deepEqual([box.style.opacity, box.style.pointerEvents], ['0', 'none'], 'its small button is not in the way of the group');
    tell(p, frame, SHUT);
    tell(p, frame, SHUT);
    assert.deepEqual(did, ['open'], 'a frame that starts closed is asked once to open');
    assert.equal(p.button.hidden, false);
    tell(p, frame, OPEN);
    assert.deepEqual([box.style.opacity, box.style.pointerEvents], ['', '']);
    assert.equal(p.button.hidden, true);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), true);
    tell(p, frame, SHUT);
    assert.equal(p.button.hidden, false);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), false);
    assert.equal(p.d.querySelector('.zalo-chat-widget'), null, 'never two buttons');
    p.press();
    assert.deepEqual(did, ['open', 'reload']);
    assert.equal(p.scripts().length, 1);
    assert.equal(p.d.querySelectorAll('.zalo-chat-widget').length, 1);
    tell(p, zaloFrame(p), OPEN);
    assert.equal(p.button.hidden, true);
});

test('a phone asks Zalo for a window that fits beside the distance Zalo keeps from the edge', () => {
    const p = page(ZALO, said(ZALO));
    Object.defineProperty(p.d.documentElement, 'clientWidth', { value: 390 });
    p.w.innerHeight = 320;
    p.press();
    const { width, height } = p.d.querySelector('.zalo-chat-widget').dataset;
    assert.deepEqual([width, height], ['330', '260']);
});

test('a frame that loads without saying that it opened (an error page) is a failure after the wait, and a stranger’s word changes nothing', async () => {
    const p = page(ZALO, said(ZALO));
    p.press();
    const frame = zaloFrame(p);
    const other = p.d.body.appendChild(p.d.createElement('iframe'));
    tell(p, frame, OPEN, { origin: 'https://evil.test' });
    tell(p, frame, OPEN, { origin: 'https://sp.zalo.me' });
    tell(p, frame, OPEN, { origin: `${FRAME}.evil.test` });
    tell(p, frame, OPEN, { source: other.contentWindow });
    tell(p, frame, OPEN, { source: p.w });
    tell(p, frame, 'zchat_widget_toggle_sticker');
    p.w.dispatchEvent(new p.w.MessageEvent('message', { data: null, origin: FRAME, source: frame.contentWindow }));
    assert.equal(p.button.getAttribute('aria-busy'), 'true');
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), false);
    await later(60);
    assert.equal(p.failed.hidden, false);
    assert.equal(p.button.hidden, false);
    assert.equal(p.button.hasAttribute('aria-busy'), false);
    assert.equal(p.group.hasAttribute('data-sf-chat-open'), false);
    assert.equal(p.d.querySelector('.zalo-chat-widget'), null);
});

test('a frame the page’s policy refuses is told at once; a report-only policy and another host change nothing', () => {
    const p = page(ZALO, said(ZALO));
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

test('the group stands clear of the window’s measured left edge, follows it, leaves when no room is left, and comes back to its place', async () => {
    const p = page(TAWK, said(TAWK));
    const rect = (left, width, height = 460) => () => ({ left, width, height, right: left + width });
    const fixed = (width, left) => {
        const f = p.d.createElement('iframe');
        f.getBoundingClientRect = rect(left, width);
        const holder = p.d.body.appendChild(p.d.createElement('div'));
        holder.style.position = 'fixed';
        holder.append(f);
        return f;
    };
    Object.defineProperty(p.d.documentElement, 'clientWidth', { value: 1366 });
    p.d.querySelector('.sf-fc__float').getBoundingClientRect = rect(1296, 50, 100);
    fixed(300, 0); // the website's own, there before the press
    p.press();
    const chat = fixed(440, 874);
    fixed(60, 10); // too small for a window
    p.d.body.appendChild(p.d.createElement('iframe')).getBoundingClientRect = rect(20, 600); // a video in the page
    p.tawk();
    const clear = () => p.group.style.getPropertyValue('--sf-chat-clear');
    await later(60);
    assert.equal(clear(), '508px'); // 1366 - 874 + 16
    chat.getBoundingClientRect = rect(964, 350);
    await later(450);
    assert.equal(clear(), '418px');
    assert.equal(p.group.hasAttribute('data-sf-chat-full'), false);
    chat.getBoundingClientRect = rect(70, 1200);
    await later(450);
    assert.equal(p.group.hasAttribute('data-sf-chat-full'), true);
    p.w.Tawk_API.onChatMinimized();
    assert.equal(clear(), '');
    assert.equal(p.group.hasAttribute('data-sf-chat-full'), false);
});

/** The media query of a very low screen, played by the test: `turn` rotates the phone. */
function screen(matches) {
    const heard = new Set();
    return {
        matches, heard,
        addEventListener: (_, run) => heard.add(run),
        removeEventListener: (_, run) => heard.delete(run),
        turn(now) {
            this.matches = now;
            [...heard].forEach((run) => run());
        },
    };
}
const close = (panel) => panel.querySelector('.sf-chat__x');

test('«Đóng» closes either panel as Esc does: no yes recorded, nothing loaded, focus back on the button', async () => {
    const p = page(TAWK);
    p.press();
    close(p.ask).click();
    assert.equal(p.ask.hidden, true);
    assert.equal(p.button.getAttribute('aria-expanded'), 'false');
    assert.equal(p.d.activeElement, p.button);
    assert.equal(p.scripts().length, 0);
    assert.equal(p.w.sessionStorage.length, 0);
    p.press();
    assert.equal(p.ask.hidden, false, 'the sentence comes again');

    const q = page(TAWK, said(TAWK));
    q.press();
    await later(60);
    close(q.failed).click(); // a pressed button that was given no focus
    assert.equal(q.failed.hidden, true);
    assert.equal(q.d.activeElement, q.button);
    assert.equal(q.scripts().length, 1);
});

test('on a very low screen, a failure that finds the focus on the button it puts away takes it into the panel first', async () => {
    for (const held of ['.sf-chat__btn', '#zalo']) {
        const p = page(TAWK, { ...said(TAWK), low: screen(true) });
        p.press();
        p.d.querySelector(held).focus();
        await later(60);
        assert.equal(p.d.activeElement, p.failed);
    }
    // a higher screen keeps the button, and the focus on it
    const p = page(TAWK, { ...said(TAWK), low: screen(false) });
    p.button.focus();
    p.press();
    await later(60);
    assert.equal(p.failed.hidden, false);
    assert.equal(p.d.activeElement, p.button);
});

test('the open list of contacts closes for a panel, and the focus it gives back goes to the panel where its button is put away', async () => {
    const dialled = (low) => {
        const p = page(TAWK, { ...said(TAWK), low });
        const dial = p.d.createElement('div');
        dial.id = 'sf-fc-dial';
        dial.closed = 0;
        dial.hidePopover = () => {
            dial.closed++;
            p.d.querySelector('#zalo').focus(); // the browser gives the focus back to the button that opened it
        };
        p.group.append(dial);
        return { ...p, dial };
    };
    // top: where the panel starts; under 8px it takes the room of the round buttons (jsdom draws nothing)
    for (const [low, top, focus] of [[true, 200, 'sf-chat-failed'], [false, 0, 'sf-chat-failed'], [false, 200, 'zalo']]) {
        const p = dialled(screen(low));
        p.failed.getBoundingClientRect = () => ({ top });
        p.press();
        assert.equal(p.dial.closed, 0);
        await later(60);
        assert.equal(p.failed.hidden, false);
        assert.equal(p.dial.closed, 1);
        assert.equal(p.d.activeElement.id, focus);
    }

    // opened after the panel came, then the phone is turned
    const low = screen(false);
    const q = dialled(low);
    q.press();
    await later(60);
    q.dial.closed = 0;
    low.turn(true);
    assert.equal(q.dial.closed, 1);
    assert.equal(q.d.activeElement, q.failed);
});

test('turning the phone with a panel open keeps the focus off a put-away button, and listens only while open', () => {
    const low = screen(false);
    const p = page(TAWK, { low });
    assert.equal(low.heard.size, 0);
    p.press();
    assert.equal(low.heard.size, 1);
    p.button.focus();
    low.turn(true);
    assert.equal(p.d.activeElement, p.ask);
    close(p.ask).focus();
    low.turn(false);
    assert.equal(p.d.activeElement, p.button);
    close(p.ask).click();
    assert.equal(low.heard.size, 0);
});

test('the contact strip’s height, with its raised call, is measured while a panel is open and not after', () => {
    const watched = [];
    const resize = class {
        constructor(run) { this.run = run; }
        observe(el) { watched.push({ el, run: this.run }); }
        disconnect() { watched.length = 0; }
    };
    const p = page(TAWK, { resize });
    const strip = p.d.querySelector('.sf-fc-bar');
    let height = 57;
    strip.getBoundingClientRect = () => ({ height, top: 263 });
    strip.firstElementChild.getBoundingClientRect = () => ({ height: 56, top: 247 });
    const dock = () => p.group.style.getPropertyValue('--sf-chat-dock');
    p.press();
    assert.equal(dock(), '73px');
    height = 0; // turned to a width without the strip
    watched[0].run();
    assert.equal(dock(), '');
    close(p.ask).click();
    assert.equal(watched.length, 0);
});
