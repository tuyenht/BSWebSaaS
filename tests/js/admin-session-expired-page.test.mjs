// "Phiên đã hết hạn" (419) with the session dialog's states (resources/js/admin-session.js, expiredExit),
// without a browser: the page as the server draws it (only «Đăng nhập lại»), what this device's kept
// text turns on, the step that asks, «Xoá và thoát» asking the server first (as the dialog: clears only
// once the server says signed out, «Đang xoá…» and aria-busy while it waits, repeat clicks ignored), the
// red line when the server could not say, and the wiped state. `node --test tests/js/admin-session-expired-page.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html lang="vi"><body></body></html>', { url: 'https://a.test/admin/session-expired', pretendToBeVisual: true });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.HTMLElement = dom.window.HTMLElement;
globalThis.Element = dom.window.Element;
globalThis.CustomEvent = dom.window.CustomEvent;
globalThis.localStorage = dom.window.localStorage;
globalThis.sessionStorage = dom.window.sessionStorage;
Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });

const { expiredExit, WIPED_KEY } = await import('../../resources/js/admin-session.js');
const { when } = await import('../../resources/js/admin-kept.js');

const store = window.localStorage;
const STATE = '/admin/session/state';
const LOGOUT = '/admin/logout';
const W = {
    line: 'Bạn chưa thao tác một lúc…',
    kept: 'Chữ chưa lưu vẫn được giữ trên máy này',
    wiped: 'Chữ chưa lưu trên máy này đã được xoá.',
    go: 'Xoá và thoát',
    busy: 'Đang xoá…',
};

// The page as errors/partials/view + expired-exit draw it (the parts expiredExit reads).
function page({ answers = {}, zone = 'Asia/Ho_Chi_Minh', format = 'auto' } = {}) {
    document.body.innerHTML = `
        <div class="te-v" data-te-page="expired" data-te-exit-state="${STATE}" data-te-exit-logout="${LOGOUT}"
             data-te-kept-zone="${zone}" data-te-kept-format="${format}"
             data-te-line-kept="${W.kept}" data-te-line-wiped="${W.wiped}">
            <p class="te-l" data-te-line>${W.line}</p>
            <div class="te-acts">
                <a id="login" href="/admin/login" data-te-login>Đăng nhập lại</a>
                <a id="open" href="/admin/session-expired?signin=1" data-te-open-login hidden>Mở màn đăng nhập</a>
                <button id="leave" type="button" data-te-exit-ask hidden>Xoá chữ và thoát</button>
            </div>
            <div id="ask" data-te-ask hidden>
                <p id="te-ask-q">?</p>
                <template data-te-ask-err><p class="te-werr" role="alert"><span>failed</span></p></template>
                <div class="te-acts">
                    <button id="back" type="button" data-te-ask-back>Quay lại</button>
                    <button id="go" type="button" data-te-ask-go><svg data-te-go-idle></svg><svg data-te-go-busy hidden></svg><span data-te-go-label data-te-idle="${W.go}" data-te-busy="${W.busy}">${W.go}</span></button>
                </div>
            </div>
            <div id="wiped" data-te-wiped hidden></div>
            <div id="restore" data-te-restore hidden><span id="rline" data-te-restore-line data-te-tpl="Có thay đổi chưa lưu từ __T__ — giữ trên máy này."></span></div>
        </div>`;
    const log = { fetch: [], tokens: [], exit: [] };
    const server = { [STATE]: () => reply({ signedIn: false, token: null }), [LOGOUT]: () => ({ ok: false, status: 0, type: 'opaqueredirect' }), ...answers };
    window.fetch = globalThis.fetch = async (url, init) => {
        log.fetch.push({ url, method: init?.method });
        log.tokens.push(init?.headers?.['X-CSRF-TOKEN'] ?? null);
        log.exit.push(init?.headers?.['X-Bs-Exit'] ?? null);
        return server[url](log, init);
    };
    const view = document.querySelector('[data-te-page]');
    expiredExit(view);
    const $ = (id) => (id === 'err' ? document.querySelector('[data-te-ask] > p[role="alert"]') : document.getElementById(id));

    return { log, $ };
}

function reply(body, status = 200) {
    return { ok: status >= 200 && status < 300, status, type: 'basic', json: async () => body };
}

function keep(at = '2026-12-18T03:04:00.000Z') {
    store.clear();
    window.sessionStorage.clear();
    store.setItem('bs-entry-kept:m1:e1:vi', JSON.stringify({ at: '2026-12-18T02:00:00.000Z', values: { title: 'a' } }));
    store.setItem('bs-entry-kept:m1:e2:vi', JSON.stringify({ at, values: { title: 'b' } }));
    store.setItem('bs-ui', '{"fontSize":"lg"}');
}

const tick = () => new Promise((r) => setTimeout(r, 0));
const click = async (el) => {
    el.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await tick();
};

test('nothing kept on this device: only «Đăng nhập lại», the page as the server drew it, nothing asked', () => {
    store.clear();
    const { $, log } = page();
    assert.equal(document.querySelector('[data-te-line]').textContent, W.line);
    assert.equal($('login').hidden, false);
    for (const id of ['open', 'leave', 'ask', 'wiped', 'restore']) {
        assert.equal($(id).hidden, true, id);
    }
    assert.equal(log.fetch.length, 0);
});

test('kept text: the line says so, «Xoá chữ và thoát» beside «Đăng nhập lại», and the «Khôi phục» preview with the newest kept time; nothing asked', () => {
    keep();
    const { $, log } = page();
    assert.equal(document.querySelector('[data-te-line]').textContent, W.kept);
    assert.equal($('login').hidden, false);
    assert.equal($('leave').hidden, false);
    assert.equal($('ask').hidden, true);
    assert.equal($('restore').hidden, false);
    assert.equal($('rline').textContent, `Có thay đổi chưa lưu từ ${when('2026-12-18T03:04:00.000Z', { zone: 'Asia/Ho_Chi_Minh', format: 'auto' })} — giữ trên máy này.`);
    assert.equal(log.fetch.length, 0);
});

test('the «Khôi phục» preview tells the time as the editor will: the site\'s zone, 24-hour, and the day when it was not today, in the site\'s day format', () => {
    // an hour of today in UTC that reads as 21:30 in Ho Chi Minh and 09:30 in New York, whatever this machine's zone
    const today = new Date();
    const at = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), today.getUTCDate(), 14, 30)).toISOString();
    const only = (stamp) => {
        store.clear();
        store.setItem('bs-entry-kept:m1:e1:vi', JSON.stringify({ at: stamp, values: { title: 'a' } }));
    };
    const shown = (zone, format, stamp) => {
        only(stamp);
        page({ zone, format });

        return document.getElementById('rline').textContent.replace('Có thay đổi chưa lưu từ ', '').replace(' — giữ trên máy này.', '');
    };
    assert.equal(shown('UTC', 'auto', at), '14:30');
    assert.equal(shown('Asia/Ho_Chi_Minh', 'auto', '2025-03-07T14:30:00.000Z'), '07/03/2025 21:30');
    assert.equal(shown('America/New_York', 'mdy', '2025-03-07T14:30:00.000Z'), '03/07/2025 09:30');
    assert.equal(shown('Asia/Ho_Chi_Minh', 'iso', '2025-03-07T14:30:00.000Z'), '2025-03-07 21:30');
    // a zone the browser cannot read: no preview rather than a wrong time
    only('2025-03-07T14:30:00.000Z');
    page({ zone: 'Not/AZone' });
    assert.equal(document.getElementById('restore').hidden, true);
});

test('«Xoá chữ và thoát» asks in place of the buttons, focus on «Quay lại»; «Quay lại» goes back, focus on «Xoá chữ và thoát»', async () => {
    keep();
    const { $, log } = page();
    await click($('leave'));
    assert.equal($('login').closest('.te-acts').hidden, true);
    assert.equal($('ask').hidden, false);
    assert.equal($('err'), null);
    assert.equal(document.activeElement, $('back'));
    assert.equal($('restore').hidden, false);
    await click($('back'));
    assert.equal($('ask').hidden, true);
    assert.equal($('login').closest('.te-acts').hidden, false);
    assert.equal(document.activeElement, $('leave'));
    assert.equal(log.fetch.length, 0);
    assert.notEqual(store.getItem('bs-entry-kept:m1:e1:vi'), null);
});

test('«Xoá và thoát» over a session the server says is over: «Đang xoá…» while it asks, one question, the kept records go, the wiped state with «Mở màn đăng nhập»', async () => {
    keep();
    dom.reconfigure({ url: 'https://a.test/admin/session-expired?to=%2Fadmin%2Fposts' });
    let release;
    const { $, log } = page({ answers: { [STATE]: () => new Promise((r) => (release = () => r(reply({ signedIn: false, token: null })))) } });
    await click($('leave'));
    await click($('go'));
    assert.equal($('go').getAttribute('aria-busy'), 'true');
    assert.equal($('go').querySelector('[data-te-go-label]').textContent, W.busy);
    assert.equal($('go').querySelector('[data-te-go-busy]').hasAttribute('hidden'), false);
    assert.equal($('go').querySelector('[data-te-go-idle]').hasAttribute('hidden'), true);
    await click($('go')); // a repeat click while it asks
    assert.equal(log.fetch.length, 1);
    release();
    await tick();
    assert.deepEqual(log.fetch, [{ url: STATE, method: undefined }]);
    // it says it is the exit, so the server forgets the page to come back to as it answers "signed out"
    assert.deepEqual(log.exit, ['1']);
    assert.deepEqual(Object.keys(store), ['bs-ui']);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), '1');
    assert.equal(document.querySelector('[data-te-line]').textContent, W.wiped);
    assert.equal($('ask').hidden, true);
    assert.equal($('login').hidden, true);
    assert.equal($('leave').hidden, true);
    assert.equal($('open').hidden, false);
    assert.equal(document.activeElement, $('open'));
    assert.equal($('wiped').hidden, false);
    assert.equal($('restore').hidden, true);
    assert.equal($('go').hasAttribute('aria-busy'), false);
    // the address no longer names the page to come back to: a reload or Back keeps nothing again
    assert.equal(window.location.href, 'https://a.test/admin/session-expired');
});

test('«Xoá và thoát» over a session still signed in: the normal sign-out with the token the answer carries, then the same exit once the server says signed out', async () => {
    keep();
    const live = (log) => (log.fetch.some((f) => f.url === LOGOUT) ? reply({ signedIn: false, token: null }) : reply({ signedIn: true, token: 'fresh-token' }));
    const { $, log } = page({ answers: { [STATE]: live } });
    await click($('leave'));
    await click($('go'));
    await tick();
    assert.deepEqual(log.fetch.map((f) => f.url), [STATE, LOGOUT, STATE]);
    assert.equal(log.tokens[1], 'fresh-token');
    assert.deepEqual([log.exit[0], log.exit[2]], ['1', '1']);
    assert.equal(store.getItem('bs-entry-kept:m1:e2:vi'), null);
    assert.equal($('open').hidden, false);
});

test('the server could not say: nothing cleared, the step stays with the red line inserted (role="alert") above the buttons; trying again removes it while it asks and inserts it anew; «Quay lại» removes it', async () => {
    keep();
    let seen = null;
    const failures = [() => { throw new TypeError('Failed to fetch'); }, () => reply(null, 500), () => reply({ signedIn: true, token: 'x' })];
    let n = 0;
    const { $, log } = page({ answers: { [STATE]: () => ((seen = $('err') === null), failures[n++]()), [LOGOUT]: () => { throw new TypeError('Failed to fetch'); } } });
    await click($('leave'));
    await click($('go'));
    await tick();
    assert.equal($('ask').hidden, false);
    const first = $('err');
    assert.notEqual(first, null);
    assert.equal(first.textContent, 'failed');
    assert.equal(first.nextElementSibling, $('back').closest('.te-acts')); // above the two buttons
    assert.equal(document.querySelectorAll('[role="alert"]').length, 1);
    assert.equal($('go').hasAttribute('aria-busy'), false);
    assert.equal($('go').querySelector('[data-te-go-label]').textContent, W.go);
    assert.equal(document.querySelector('[data-te-line]').textContent, W.kept);
    await click($('go'));
    await tick();
    assert.equal(seen, true); // gone while the second try asked
    assert.notEqual($('err'), null);
    assert.notEqual($('err'), first); // a new line, so a screen reader hears it again
    assert.equal(document.querySelectorAll('[role="alert"]').length, 1);
    await click($('go')); // signed in, and the sign-out does not go through
    await tick();
    assert.notEqual($('err'), null);
    assert.deepEqual(log.fetch.map((f) => f.url), [STATE, STATE, STATE, LOGOUT]);
    assert.notEqual(store.getItem('bs-entry-kept:m1:e1:vi'), null);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), null);
    assert.equal($('open').hidden, true);
    await click($('back'));
    assert.equal($('err'), null);
    assert.equal($('ask').hidden, true);
});

test('«Quay lại» while «Xoá và thoát» waits: the answer that comes later clears nothing and changes nothing', async () => {
    keep();
    let release;
    const { $, log } = page({ answers: { [STATE]: () => new Promise((r) => (release = () => r(reply({ signedIn: false, token: null })))) } });
    await click($('leave'));
    await click($('go'));
    await click($('back'));
    release();
    await tick();
    assert.equal(log.fetch.length, 1);
    assert.notEqual(store.getItem('bs-entry-kept:m1:e1:vi'), null);
    assert.equal(window.sessionStorage.getItem(WIPED_KEY), null);
    assert.equal($('ask').hidden, true);
    assert.equal($('open').hidden, true);
    assert.equal($('leave').hidden, false);
});
