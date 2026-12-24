// The sign-up pages' script (resources/js/signup.js): the address suggested from the website's name on
// step 3, and the asking for the state of the run on step 4a, which stops (and draws the page again)
// once the run ends. `node --test tests/js/signup.test.mjs`. The script has no exports: it runs as the
// page runs it, with the clock, the fetch and the reload handed in by the test.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const SOURCE = readFileSync(new URL('../../resources/js/signup.js', import.meta.url), 'utf8');

/** Lets a fetch's answer and what follows it run. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * The page $body with signup.js running in it. $answer(url) is the website's answer to each fetch: an
 * object (JSON, 200), a number (that status, no body) or 'offline' (the request fails).
 */
function page(body, answer = () => ({})) {
    const dom = new JSDOM(`<!doctype html><body>${body}</body>`, { url: 'https://signup.test/dang-ky', runScripts: 'outside-only' });
    const timers = [];
    const asked = [];
    let reloads = 0;
    const win = {
        setTimeout: (fn, ms) => {
            const t = { fn, ms, live: true };
            timers.push(t);

            return t;
        },
        clearTimeout: (t) => {
            if (t) {
                t.live = false;
            }
        },
        addEventListener: (...args) => dom.window.addEventListener(...args),
        location: { reload: () => reloads++ },
    };
    const fetch = (url) => {
        asked.push(url);
        const a = answer(url);
        if (a === 'offline') {
            return Promise.reject(new TypeError('offline'));
        }
        const status = typeof a === 'number' ? a : 200;

        return Promise.resolve({ status, ok: status >= 200 && status < 300, json: () => Promise.resolve(a) });
    };
    new dom.window.Function('window', 'fetch', SOURCE)(win, fetch);

    return {
        dom,
        doc: dom.window.document,
        asked,
        reloads: () => reloads,
        /** The timers still waiting. */
        live: () => timers.filter((t) => t.live),
        /** Runs the next waiting timer, and says how long it was set for. */
        async next() {
            const t = timers.find((x) => x.live);
            assert.ok(t, 'no timer waiting');
            t.live = false;
            t.fn();
            await settle();
            await settle();

            return t.ms;
        },
    };
}

const STEP3 = `<label for="su-name">Tên</label><input id="su-name" data-su-site-name value="">
    <div data-su-address><input id="su-slug" data-su-slug maxlength="40" data-check="/dang-ky/kiem-dia-chi" value=""></div>
    <div data-su-slug-msg></div>
    <template data-su-slug-ok><p class="ok"><span></span></p></template>
    <template data-su-slug-bad><p class="bad"><span></span></p></template>`;

function type(p, id, value) {
    const input = p.doc.getElementById(id);
    input.value = value;
    input.dispatchEvent(new p.dom.window.Event('input', { bubbles: true }));
}

test('step 3 suggests the address from the name: no Vietnamese marks, đ as d, words joined by dashes', async () => {
    const p = page(STEP3, () => ({ ok: true, message: 'Dùng được' }));
    const slug = p.doc.getElementById('su-slug');

    for (const [name, want] of [
        ['Cơ khí Tân Phát', 'co-khi-tan-phat'],
        ['ĐỒNG THÁP — Đà Nẵng!', 'dong-thap-da-nang'],
        ['  Nhà hàng  Phở Hòa & Bún bò  ', 'nha-hang-pho-hoa-bun-bo'],
        ['Công ty TNHH Thương mại Dịch vụ Xuất nhập khẩu Kỹ thuật Số Việt', 'cong-ty-tnhh-thuong-mai-dich-vu-xuat-nha'],
    ]) {
        type(p, 'su-name', name);
        assert.equal(slug.value, want, name);
    }
    // cut at the field's length, never ending on a dash
    assert.ok(slug.value.length <= 40 && !slug.value.endsWith('-'));

    // checked once the typing stops, with what the field holds
    assert.equal(await p.next(), 500);
    assert.deepEqual(p.asked, [`/dang-ky/kiem-dia-chi?slug=${slug.value}`]);
    assert.equal(p.doc.querySelector('[data-su-slug-msg]').textContent.trim(), 'Dùng được');

    // once the person edits the address, the name no longer changes it
    type(p, 'su-slug', 'tan-phat');
    type(p, 'su-name', 'Khác hẳn');
    assert.equal(slug.value, 'tan-phat');
});

const STEP4 = '<div data-su-poll="/dang-ky/tien-do"><p data-su-offline data-text="Mất kết nối, đang thử lại"></p></div>';

test('step 4a asks again, more slowly up to every 5 seconds, while the run is queued or running', async () => {
    const states = ['queued', 'running', 'running', 'running'];
    const p = page(STEP4, () => ({ state: states.shift() ?? 'running', stale: false }));

    const waits = [];
    for (let i = 0; i < 5; i++) {
        waits.push(await p.next());
    }
    assert.deepEqual(waits, [2000, 3000, 4000, 5000, 5000]);
    assert.equal(p.asked.length, 5);
    assert.equal(p.reloads(), 0);
    assert.equal(p.live().length, 1);
});

for (const [name, answer] of [
    ['ready', { state: 'ready', stale: false }],
    ['failed', { state: 'failed', stale: false }],
    ['lost on the way', { state: 'running', stale: true }],
    ['no longer found', 404],
]) {
    test(`step 4a stops asking and draws the page again once the run is ${name}`, async () => {
        let first = true;
        const p = page(STEP4, () => {
            const a = first ? { state: 'queued', stale: false } : answer;
            first = false;

            return a;
        });
        await p.next();
        assert.equal(p.reloads(), 0);

        await p.next();
        assert.equal(p.reloads(), 1);
        assert.equal(p.live().length, 0, 'nothing asks again');
        assert.equal(p.asked.length, 2);
    });
}

test('step 4a says a lost connection under the bar, keeps asking (waiting longer), and clears it once back', async () => {
    const answers = ['offline', 'offline', { state: 'running', stale: false }];
    const p = page(STEP4, () => answers.shift() ?? { state: 'running', stale: false });
    const line = p.doc.querySelector('[data-su-offline]');

    await p.next();
    assert.equal(line.textContent, 'Mất kết nối, đang thử lại');
    assert.equal(await p.next(), 4000);
    assert.equal(await p.next(), 8000);
    assert.equal(line.textContent, '');
    assert.equal(p.reloads(), 0);
    assert.equal(p.live().length, 1);
});

const TURNSTILE = readFileSync(new URL('../../resources/js/sf-turnstile.js', import.meta.url), 'utf8');

/**
 * A sign-up form that sends once and carries the bot check, with both of the page's scripts running.
 * answer() is Cloudflare's: its script loaded, then a token. $sent counts what really left the page.
 */
function botForm() {
    const p = page(`<form method="post" action="/dang-ky" novalidate data-su-once>
        <input id="email" name="email"><div class="cf-turnstile" data-sitekey="k"></div><button id="go">Gửi</button></form>`);
    const w = p.dom.window;
    // the script's «after this event» waits run, its long one (no answer at all) never does here
    const soon = (fn, ms = 0) => (ms === 0 ? setTimeout(fn, 0) : 0);
    new w.Function('setTimeout', TURNSTILE)(soon);
    const sent = [];
    // on window, after every listener of the page, as the browser's own send comes last
    w.addEventListener('submit', (e) => {
        if (!e.defaultPrevented) {
            sent.push(p.doc.querySelector('[name="cf-turnstile-response"]')?.value ?? '');
        }
        e.preventDefault(); // jsdom cannot send a form
    });

    return {
        ...p,
        sent,
        press: () => p.doc.getElementById('go').click(),
        /** then() runs the moment the token is there, before the script goes on with a held press. */
        async answer(then = () => {}) {
            w.turnstile = {
                render: (box, { callback }) => {
                    box.innerHTML = '<input type="hidden" name="cf-turnstile-response" value="token">';
                    callback('token');
                    then();
                },
            };
            p.doc.querySelector('script[src^="https://challenges.cloudflare.com/"]').onload();
            for (let i = 0; i < 5; i++) {
                await settle();
            }
        },
    };
}

test('a form pressed before the bot check has answered goes out by itself once it answers, and only once', async () => {
    const p = botForm();
    p.press();
    p.press();
    await settle();
    assert.deepEqual(p.sent, [], 'held until the check answers');

    await p.answer();
    assert.deepEqual(p.sent, ['token']);

    // on its way now: another press sends nothing more
    p.press();
    assert.deepEqual(p.sent, ['token']);
});

test('the 8 seconds a form stays sent are counted from the send that left, not from the press the bot check held', async () => {
    const p = botForm();
    p.press();
    await p.answer();
    assert.equal(p.sent.length, 1);

    assert.equal(p.live().length, 1, 'the wait of the held press is over');
    assert.equal(await p.next(), 8000);
    p.press();
    assert.equal(p.sent.length, 2);
});

test('a press that goes out just after the token arrived is not followed by the one held for the check', async () => {
    const p = botForm();
    p.press();
    assert.equal(await p.next(), 8000); // the wait for the check outlived the «sent» mark
    await p.answer(p.press);
    assert.deepEqual(p.sent, ['token']);
    assert.equal(p.doc.getElementById('go').hasAttribute('aria-busy'), false);
});

test('a press stopped as already sent, just after the token arrived, leaves the held one to go out', async () => {
    const p = botForm();
    p.press();
    await p.answer(p.press);
    assert.deepEqual(p.sent, ['token']);
});

test('a browser without requestSubmit sends the held press once too', async () => {
    const p = botForm();
    const form = p.doc.querySelector('form');
    form.requestSubmit = undefined;
    form.submit = () => p.sent.push('submit()');
    p.press();
    await p.answer();
    p.press();
    assert.deepEqual(p.sent, ['submit()']);
});
