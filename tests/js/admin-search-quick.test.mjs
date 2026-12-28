// The top bar's «Kết quả nhanh» (resources/js/admin-search-quick.js) and the bar part around it
// (resources/js/admin-top-search.js): one request per settled input, a stale answer never replacing a newer
// one, the rows the board draws, ↑ ↓ Enter, the error line, Esc and Ctrl/⌘K.
// `node --test tests/js/admin-search-quick.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { attach, quickRows, retryAfter, step, WAIT, WAIT_FALLBACK, WAIT_MAX } from '../../resources/js/admin-search-quick.js';

const TEXT = { status: { published: 'Đã đăng', draft: 'Bản nháp' } };

const ANSWER = {
    q: 'an vinh',
    groups: [
        { key: 'screens', label: 'Màn hình', hits: [{ title: 'Sản phẩm', url: '/admin/catalog', meta: 'Màn hình', status: null, locales: [] }] },
        { key: 'type:pages', label: 'Trang', hits: [{ title: 'Trang chủ', url: '/admin/content/01JA/edit', meta: 'Trang · trang-chu · VI', status: 'published', locales: ['vi'] }] },
        { key: 'products', label: 'Sản phẩm', hits: [{ title: 'Máy lọc nước An Vinh Pro', url: '/admin/catalog/01JB/edit', meta: 'Sản phẩm · Mã AV-1 · VI', status: 'published', locales: ['vi'] }] },
        { key: 'members', label: 'Thành viên', hits: [{ title: 'Thu Hà', url: '/admin/users?q=Thu%20H%C3%A0', meta: 'Thành viên · ha@anvinh.vn', status: null, locales: [] }] },
        { key: 'settings', label: 'Cài đặt', hits: [{ title: 'Tên miền', url: '/admin/settings/domains', meta: 'Cài đặt · Địa chỉ website', status: null, locales: [] }] },
    ],
};

/** A clock the test moves by hand, and a server whose answers the test sends when it wants. */
function harness({ allUrl = '/admin/search', abort = true } = {}) {
    let now = 0;
    const timers = [];
    const calls = [];
    const went = [];
    const view = { q: '', rows: [], status: 'idle', active: -1, drop: false, open: false, quickUrl: '/admin/search/quick', allUrl, text: TEXT, lang: 'vi' };
    const env = {
        setTimeout: (fn, ms) => {
            const t = { at: now + ms, fn, live: true };
            timers.push(t);

            return t;
        },
        clearTimeout: (t) => {
            if (t) {
                t.live = false;
            }
        },
        fetch: (url, init) => new Promise((resolve, reject) => {
            const call = { url, init, aborted: false, resolve, reject };
            init.signal?.addEventListener('abort', () => {
                call.aborted = true;
                const e = new Error('aborted');
                e.name = 'AbortError';
                reject(e);
            });
            calls.push(call);
        }),
        navigate: (url) => went.push(url),
        ...(abort ? {} : { AbortController: null }),
    };
    const ctl = attach(view, env);
    const advance = (ms) => {
        now += ms;
        timers.filter((t) => t.live && t.at <= now).forEach((t) => {
            t.live = false;
            t.fn();
        });
    };
    const json = (body, status = 200, type = 'application/json', retry = null) => ({ ok: status < 400, status, headers: { get: (name) => (String(name).toLowerCase() === 'retry-after' ? retry : type) }, json: async () => body });
    const type = (q) => {
        view.q = q;
        ctl.input();
    };
    const flush = () => new Promise((r) => setTimeout(r, 0));

    return { view, ctl, calls, went, advance, json, type, flush };
}

const key = (k, extra = {}) => ({ key: k, prevented: false, preventDefault() { this.prevented = true; }, ...extra });

test('rows follow the board: screens first, content as «Trang · đã đăng», a product as «Sản phẩm», the rest the server\'s line', () => {
    const rows = quickRows(ANSWER, TEXT, 'vi');
    assert.deepEqual(rows.map((r) => [r.icon, r.tone, r.title, r.kind]), [
        ['screen', 'primary', 'Sản phẩm', 'Màn hình'],
        ['page', 'primary', 'Trang chủ', 'Trang · đã đăng'],
        ['product', 'success', 'Máy lọc nước An Vinh Pro', 'Sản phẩm'],
        ['member', 'info', 'Thu Hà', 'Thành viên · ha@anvinh.vn'],
        ['settings', 'info', 'Tên miền', 'Cài đặt · Địa chỉ website'],
    ]);
    assert.equal(rows[1].url, '/admin/content/01JA/edit');
    // a status the page has no word for shows the section alone; a row without an address is dropped
    const odd = quickRows({ groups: [{ key: 'type:news', label: 'Tin tức', hits: [{ title: 'A', url: '/a', status: 'weird' }, { title: 'B', url: '' }] }] }, TEXT, 'vi');
    assert.deepEqual(odd.map((r) => r.kind), ['Tin tức']);
    // where visitors have something else than the status says, the server's words are shown, a language's name with its capital
    const own = quickRows({ groups: [{ key: 'type:news', label: 'Tin tức', hits: [
        { title: 'A', url: '/a', status: 'draft', statusText: 'Chưa đăng' },
        { title: 'B', url: '/b', status: 'published', statusText: 'Đã đăng: Anh' },
        { title: 'C', url: '/c', status: 'published', statusText: null },
    ] }] }, TEXT, 'vi');
    assert.deepEqual(own.map((r) => r.kind), ['Tin tức · chưa đăng', 'Tin tức · đã đăng: Anh', 'Tin tức · đã đăng']);
    assert.deepEqual(quickRows(null), []);
});

test('a post row reads as board 01: the post tile and «Bài viết · Tin tức · đã đăng»', () => {
    const text = { ...TEXT, post: 'Bài viết' };
    const rows = quickRows({ groups: [
        { key: 'type:tin-tuc', label: 'Tin tức', type: 'post', hits: [{ title: '5 lưu ý khi chọn xưởng gia công CNC', url: '/p', status: 'published' }] },
        { key: 'type:pages', label: 'Trang', type: 'page', hits: [{ title: 'Trang chủ', url: '/t', status: 'published' }] },
        // a post section already named «Bài viết» is not said twice
        { key: 'type:bai-viet', label: 'Bài viết', type: 'post', hits: [{ title: 'B', url: '/b', status: 'draft' }] },
    ] }, text, 'vi');
    assert.deepEqual(rows.map((r) => [r.icon, r.tone, r.kind]), [
        ['post', 'primary', 'Bài viết · Tin tức · đã đăng'],
        ['page', 'primary', 'Trang · đã đăng'],
        ['post', 'primary', 'Bài viết · bản nháp'],
    ]);
});

test('a console staff row has its own tile and shows the role and address', () => {
    const answer = { groups: [{ key: 'staff', label: 'Nhân sự vận hành', type: null, hits: [{ title: 'Đặng Văn Nam', url: '/staff?q=Nam', meta: 'Nhân viên hỗ trợ · nam@example.test', status: null }] }] };
    const [row] = quickRows(answer);

    assert.deepEqual([row.icon, row.tone, row.kind], ['staff', 'info', 'Nhân viên hỗ trợ · nam@example.test']);
});

test('a console row: a customer with its own tile, a website with its address and its status', () => {
    const text = { sites: { active: 'Đang chạy', suspended: 'Tạm ngưng' } };
    const rows = quickRows({ groups: [
        { key: 'customers', label: 'Khách hàng', type: null, hits: [{ title: 'Cơ khí An Vinh', url: '/tenants/01JA', meta: 'Khách hàng · Nguyễn Văn An', status: 'active' }] },
        { key: 'sites', label: 'Website', type: null, hits: [
            { title: 'An Vinh', url: '/sites/01JB', meta: 'Website · anvinh.vn', status: 'active' },
            { title: 'Green Farm', url: '/sites/01JC', meta: 'Website', status: 'suspended' },
            { title: 'Lạ', url: '/sites/01JD', meta: 'Website', status: 'weird' },
        ] },
    ] }, text, 'vi');
    assert.deepEqual(rows.map((r) => [r.icon, r.tone, r.title, r.kind]), [
        ['customer', 'primary', 'Cơ khí An Vinh', 'Khách hàng · Nguyễn Văn An'],
        ['site', 'success', 'An Vinh', 'Website · anvinh.vn · đang chạy'],
        ['site', 'success', 'Green Farm', 'Website · tạm ngưng'],
        ['site', 'success', 'Lạ', 'Website'],
    ]);
});

test('↑ ↓ go round the rows; with no row nothing is chosen', () => {
    assert.equal(step(-1, 3, 1), 0);
    assert.equal(step(-1, 3, -1), 2);
    assert.equal(step(2, 3, 1), 0);
    assert.equal(step(0, 3, -1), 2);
    assert.equal(step(-1, 0, 1), -1);
});

test('typing sends one request once the words settle for 250 ms', async () => {
    const h = harness();
    h.type('an');
    h.advance(100);
    h.type('an v');
    h.advance(100);
    h.type('an vinh');
    assert.equal(h.view.status, 'loading');
    assert.equal(h.view.drop, true, 'the list opens at once (its heading and foot) while the words settle');
    h.advance(WAIT - 1);
    assert.equal(h.calls.length, 0);
    h.advance(1);
    assert.equal(h.calls.length, 1);
    assert.equal(h.calls[0].url, '/admin/search/quick?q=an%20vinh');
    assert.equal(h.calls[0].init.headers.Accept, 'application/json');
    h.calls[0].resolve(h.json(ANSWER));
    await h.flush();
    assert.equal(h.view.status, 'done');
    assert.equal(h.view.rows.length, 5);
    // the same words again (a focus, a space typed and rubbed out) ask nothing new
    h.type('an vinh ');
    h.advance(WAIT);
    assert.equal(h.calls.length, 1);
});

test('a newer request drops the older one, and an older answer never replaces a newer one', async () => {
    const h = harness();
    h.type('khuon');
    h.advance(WAIT);
    h.type('khuon mau');
    h.advance(WAIT);
    assert.equal(h.calls.length, 2);
    assert.equal(h.calls[0].aborted, true, 'the stale request is aborted');
    h.calls[1].resolve(h.json({ groups: [{ key: 'type:pages', label: 'Trang', hits: [{ title: 'Khuôn mẫu', url: '/new', status: 'draft' }] }] }));
    await h.flush();
    // even a server that answers the aborted request late cannot put it back
    h.calls[0].resolve(h.json({ groups: [{ key: 'type:pages', label: 'Trang', hits: [{ title: 'Khuôn', url: '/old' }] }] }));
    await h.flush();
    assert.deepEqual(h.view.rows.map((r) => [r.url, r.kind]), [['/new', 'Trang · bản nháp']]);
    assert.equal(h.view.status, 'done');
});

test('where a request cannot be aborted, the counter still keeps the older answer out', async () => {
    const h = harness({ abort: false });
    h.type('khuon');
    h.advance(WAIT);
    h.type('khuon mau');
    h.advance(WAIT);
    h.calls[1].resolve(h.json({ groups: [{ key: 'type:pages', label: 'Trang', hits: [{ title: 'Khuôn mẫu', url: '/new' }] }] }));
    await h.flush();
    h.calls[0].resolve(h.json({ groups: [{ key: 'type:pages', label: 'Trang', hits: [{ title: 'Khuôn', url: '/old' }] }] }));
    await h.flush();
    assert.deepEqual(h.view.rows.map((r) => r.url), ['/new']);
});

test('fewer than two characters ask nothing and show the board\'s hints instead of rows', async () => {
    const h = harness();
    h.view.q = '';
    h.ctl.input(true);   // the field takes the focus with nothing typed
    assert.equal(h.view.status, 'hint');
    assert.equal(h.view.drop, true);
    h.type('ab');
    h.advance(WAIT);
    h.type('a');
    h.advance(WAIT);
    assert.equal(h.calls.length, 1);
    assert.equal(h.calls[0].aborted, true);
    assert.equal(h.view.status, 'hint');
    assert.equal(h.view.drop, true);
    assert.deepEqual(h.view.rows, []);
    h.type('   ');
    h.advance(WAIT);
    assert.equal(h.calls.length, 1);
});

test('no match shows the empty state (status done, no row)', async () => {
    const h = harness();
    h.type('zzz');
    h.advance(WAIT);
    h.calls[0].resolve(h.json({ q: 'zzz', groups: [] }));
    await h.flush();
    assert.equal(h.view.status, 'done');
    assert.deepEqual(h.view.rows, []);
    assert.equal(h.view.drop, true);
});

test('a lost or refused answer is not silent: the error state, the words kept; the next focus asks again', async () => {
    const h = harness();
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[0].reject(new TypeError('Failed to fetch'));
    await h.flush();
    assert.equal(h.view.status, 'error');
    assert.equal(h.view.q, 'gia cong');
    h.ctl.input(true);
    h.advance(WAIT);
    assert.equal(h.calls.length, 2);
    // a server fault, and a sign-in page answered in place of JSON (an ended session), count as lost too
    h.calls[1].resolve(h.json({}, 500));
    await h.flush();
    assert.equal(h.view.status, 'error');
    h.ctl.input(true);
    h.advance(WAIT);
    h.calls[2].resolve(h.json('<html>', 200, 'text/html; charset=UTF-8'));
    await h.flush();
    assert.equal(h.view.status, 'error');
});

test('↓ ↑ choose a row in the field, Enter opens it; with none chosen Enter opens the results page with the words', async () => {
    const h = harness();
    h.type('an vinh');
    h.advance(WAIT);
    h.calls[0].resolve(h.json(ANSWER));
    await h.flush();
    const down = key('ArrowDown');
    assert.equal(h.ctl.key(down), true);
    assert.equal(down.prevented, true, 'the caret does not jump to the end');
    assert.equal(h.view.active, 0);
    h.ctl.key(key('ArrowDown'));
    h.ctl.key(key('ArrowUp'));
    h.ctl.key(key('ArrowUp'));
    assert.equal(h.view.active, 4, '↑ from the first row goes round to the last');
    const enter = key('Enter');
    assert.equal(h.ctl.key(enter), true);
    assert.equal(enter.prevented, true);
    assert.deepEqual(h.went, ['/admin/settings/domains']);
    assert.equal(h.view.drop, false);

    h.view.active = -1;
    h.ctl.key(key('Enter'));
    assert.deepEqual(h.went.at(-1), '/admin/search?q=an%20vinh');
    // a composing keyboard's Enter ends the word, it opens nothing
    assert.equal(h.ctl.key(key('Enter', { isComposing: true })), false);
    assert.equal(h.went.length, 2);
});

test('with nothing typed Enter opens the results page at its start', () => {
    const h = harness();
    assert.equal(h.ctl.allUrl(), '/admin/search');
    h.type('   ');
    const enter = key('Enter');
    assert.equal(h.ctl.key(enter), true);
    assert.equal(enter.prevented, true);
    assert.deepEqual(h.went, ['/admin/search']);
});

test('without a results page Enter with no row chosen goes nowhere', async () => {
    const h = harness({ allUrl: '' });
    h.type('an vinh');
    h.advance(WAIT);
    const enter = key('Enter');
    assert.equal(h.ctl.key(enter), false);
    assert.equal(enter.prevented, false);
    assert.deepEqual(h.went, []);
    assert.equal(h.ctl.allUrl(), null);
});

test('↑ ↓ do nothing while the field holds fewer than two characters', () => {
    const h = harness();
    h.type('a');
    const down = key('ArrowDown');
    assert.equal(h.ctl.key(down), false);
    assert.equal(down.prevented, false);
    assert.equal(h.view.active, -1);
});

test('the answer awaited shows «Đang tìm…» (status loading) until it comes in', async () => {
    const h = harness();
    h.type('gia cong');
    assert.equal(h.view.status, 'loading');
    h.advance(WAIT);
    assert.equal(h.view.status, 'loading');
    h.calls[0].resolve(h.json(ANSWER));
    await h.flush();
    assert.equal(h.view.status, 'done');
});

test('«Thử lại» asks again for the same words at once, and a lost answer again shows the error', async () => {
    const h = harness();
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[0].reject(new TypeError('Failed to fetch'));
    await h.flush();
    assert.equal(h.view.status, 'error');
    h.ctl.retry();
    assert.equal(h.calls.length, 2, 'no pause before the new request');
    assert.equal(h.calls[1].url, '/admin/search/quick?q=gia%20cong');
    assert.equal(h.view.status, 'loading');
    assert.equal(h.view.drop, true);
    // a refocus right after (the cursor going back to the field) neither resends nor drops it
    h.ctl.input(true);
    h.advance(WAIT);
    assert.equal(h.calls.length, 2);
    assert.equal(h.calls[1].aborted, false);
    h.calls[1].resolve(h.json(ANSWER));
    await h.flush();
    assert.equal(h.view.status, 'done');
    assert.equal(h.view.rows.length, 5);
});

test('leaving the page stops the timer and the request on its way', async () => {
    const h = harness();
    h.type('an vinh');
    h.ctl.destroy();
    h.advance(WAIT);
    assert.equal(h.calls.length, 0);
    h.type('an vinh pro');
    h.advance(WAIT);
    h.ctl.destroy();
    assert.equal(h.calls[0].aborted, true);
});

// ---- the bar part (admin-top-search.js) ------------------------------------------------------------
async function bar() {
    const dom = new JSDOM(`<!doctype html><html lang="vi"><body>
        <button id="admin-search-trigger">Tìm</button>
        <div id="root" data-quick="/admin/search/quick" data-all="" data-quick-text='{"status":{}}'>
            <input id="input" type="search" placeholder="Tìm…"><input id="full" type="search">
        </div></body></html>`, { url: 'https://a.test/admin', pretendToBeVisual: true });
    const w = dom.window;
    let factory = null;
    const wide = { matches: false, changed: null, addEventListener(name, fn) { this.changed = fn; }, removeEventListener() {} };
    w.matchMedia = () => wide;
    const observed = new Map();
    w.ResizeObserver = class {
        constructor(fn) { this.fn = fn; }
        observe(el) { observed.set(el, this.fn); }
        disconnect() {}
    };
    for (const name of ['window', 'document', 'navigator', 'ResizeObserver', 'getComputedStyle']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    w.Alpine = { data: (name, fn) => { factory = fn; } };
    await import(`../../resources/js/admin-top-search.js?run=${Math.random()}`);
    w.document.dispatchEvent(new w.Event('alpine:init'));
    const d = w.document;
    const part = factory();
    Object.assign(part, { $refs: { input: d.getElementById('input'), full: d.getElementById('full') }, $root: d.getElementById('root'), $nextTick: (fn) => fn() });
    part.init();

    return { w, d, part, wide, seenBy: (el) => observed.get(el)() };
}

test('Esc: the phone search closes and the magnifier gets the focus back; from 640px the list closes and the words stay', async () => {
    const { d, part, w } = await bar();
    part.show();
    assert.equal(part.open, true);
    assert.equal(d.activeElement.id, 'full');
    const esc = new w.KeyboardEvent('keydown', { key: 'Escape', cancelable: true });
    part.esc(esc);
    assert.equal(part.open, false);
    assert.equal(esc.defaultPrevented, true);
    assert.equal(d.activeElement.id, 'admin-search-trigger');

    part.q = 'an vinh';
    part.drop = true;
    part.active = 2;
    const esc2 = new w.KeyboardEvent('keydown', { key: 'Escape', cancelable: true });
    part.esc(esc2);
    assert.equal(part.drop, false);
    assert.equal(part.active, -1);
    assert.equal(part.q, 'an vinh');
    assert.equal(esc2.defaultPrevented, true, 'the browser does not empty the field on the same press');
    part.destroy();
});

test('Ctrl/⌘K puts the cursor in the field, or opens the phone search when the field is not shown', async () => {
    const { d, part, w } = await bar();
    const input = d.getElementById('input');
    Object.defineProperty(input, 'offsetParent', { configurable: true, get: () => d.body });
    const ctrlK = new w.KeyboardEvent('keydown', { key: 'k', ctrlKey: true, cancelable: true });
    w.dispatchEvent(ctrlK);
    assert.equal(ctrlK.defaultPrevented, true);
    assert.equal(d.activeElement.id, 'input');

    Object.defineProperty(input, 'offsetParent', { configurable: true, get: () => null });
    d.body.focus();
    w.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'K', metaKey: true, cancelable: true }));
    assert.equal(part.open, true);
    assert.equal(d.activeElement.id, 'full');

    // a plain k, or Ctrl+Alt+K, is typing
    part.open = false;
    const plain = new w.KeyboardEvent('keydown', { key: 'k', cancelable: true });
    w.dispatchEvent(plain);
    assert.equal(plain.defaultPrevented, false);
    // after the page leaves, the key is the browser's again
    part.destroy();
    const after = new w.KeyboardEvent('keydown', { key: 'k', ctrlKey: true, cancelable: true });
    w.dispatchEvent(after);
    assert.equal(after.defaultPrevented, false);
});

test('Ctrl/⌘K leaves the page builder alone while it covers the frame', async () => {
    const { d, part, w } = await bar();
    const builder = d.createElement('div');
    builder.setAttribute('data-bs-builder', '');
    d.body.append(builder);
    const ctrlK = new w.KeyboardEvent('keydown', { key: 'k', ctrlKey: true, cancelable: true });
    w.dispatchEvent(ctrlK);
    assert.equal(ctrlK.defaultPrevented, false);
    assert.equal(part.open, false);
    part.destroy();
});

test('the page builder says so in its own markup while it covers the frame, and no longer once it is closed', async () => {
    const { d, part, w } = await bar();
    const input = d.getElementById('input');
    Object.defineProperty(input, 'offsetParent', { configurable: true, get: () => d.body });
    // the builder's layer as the server prints it; what its binding says of the part's own state
    const shell = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/entries/partials/builder/shell.blade.php', import.meta.url), 'utf8');
    const layer = shell.match(/<div class="pb-ov"[^]*?x-on:keydown\.document/)[0];
    const said = layer.match(/x-bind:data-bs-builder="([^"]+)"/)[1];
    assert.doesNotMatch(layer.replace(/x-bind:data-bs-builder/g, ''), /data-bs-builder/, 'never there on its own');
    const ov = d.createElement('div');
    d.body.append(ov);
    const { builder } = await import('../../resources/js/admin-builder.js');
    const b = builder({ preview: '/p', say: {}, lib: {} });
    Object.assign(b, { $refs: { ov }, $root: ov, $wire: {}, $nextTick: () => {}, forms: { sync() {} }, pace: { stop() {} }, liveCount: () => 0, readNames() {}, pvOff() {}, disarm() {}, startOff() {} });
    const draw = () => {
        const value = new Function('open', `return ${said}`)(b.open);
        value === null ? ov.removeAttribute('data-bs-builder') : ov.setAttribute('data-bs-builder', value);
    };
    const taken = () => {
        input.blur();
        draw();
        const e = new w.KeyboardEvent('keydown', { key: 'k', ctrlKey: true, cancelable: true });
        w.dispatchEvent(e);
        assert.equal(d.activeElement === input, e.defaultPrevented);

        return e.defaultPrevented;
    };
    assert.equal(taken(), true, 'the builder in the page, closed');
    for (let i = 0; i < 2; i++) {
        await b.start(null, false);
        assert.equal(b.open, true);
        assert.equal(taken(), false, 'open');
        b.close(false);
        assert.equal(taken(), true, 'closed again');
    }
    part.destroy();
});

test('a download that ends after the cursor left the field opens nothing; the cursor coming back asks', async () => {
    const { d, part } = await bar();
    const seen = [];
    let arrive;
    part.quick = () => new Promise((resolve) => { arrive = () => resolve({ input: (again) => seen.push(again) }); });
    const settled = () => new Promise((resolve) => setTimeout(resolve, 0));

    for (const step of ['focused', 'typed']) {
        part.$refs.input.focus();
        part[step]();
        part.$refs.input.blur();
        arrive();
        await settled();
        assert.deepEqual(seen, [], `${step}: nothing opens behind the member's back`);
    }

    part.$refs.input.focus();
    part.focused();
    arrive();
    await settled();
    assert.deepEqual(seen, [true]);

    part.show();
    assert.equal(d.activeElement.id, 'full');
    part.typed();
    arrive();
    await settled();
    assert.deepEqual(seen, [true, false], 'the phone search asks from its own field');
    part.destroy();
});

test('words left in the phone search are asked when it is opened again', async () => {
    const { part } = await bar();
    const seen = [];
    let arrive;
    part.quick = () => new Promise((resolve) => { arrive = () => resolve({ input: (again) => seen.push(again) }); });
    part.show();
    part.q = 'an vinh';
    part.typed();
    part.hide();
    arrive();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(seen, []);
    part.show();
    arrive();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(seen, [true]);
    part.destroy();
});

test('the phone search asks while it is open, wherever its cursor is, and Tab keeps its list', async () => {
    const { part } = await bar();
    const seen = [];
    let arrive;
    part.quick = () => new Promise((resolve) => { arrive = () => resolve({ input: (again) => seen.push(again) }); });
    part.show();
    part.q = 'an vinh';
    part.typed();
    part.$refs.full.blur();
    arrive();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(seen, [false]);
    part.drop = true;
    part.key({ key: 'Tab' });
    assert.equal(part.drop, true);
    part.destroy();
});

test('a lost download shows its line in the box the member is at, and opens nothing once they have left', async () => {
    for (const [at, drop] of [[(p) => p.$refs.input.focus(), true], [(p) => p.$refs.input.blur(), false], [(p) => p.show(), true]]) {
        const { part } = await bar();
        part.load = () => Promise.reject(new Error('lost'));
        part.q = 'an vinh';
        at(part);
        await part.quick();
        assert.equal(part.status, 'error');
        assert.equal(part.drop, drop);
        part.destroy();
    }
});

test('widening past the phone width closes the phone search and leaves the bar\'s list shut; a list open in the bar stays', async () => {
    const { part, wide } = await bar();
    part.show();
    part.drop = true;
    wide.matches = true;
    wide.changed();
    assert.deepEqual([part.open, part.drop], [false, false]);
    part.drop = true;
    wide.changed();
    assert.equal(part.drop, true);
    part.destroy();
});

test('once the part is there, words put in a field without the cursor are asked too', async () => {
    const { part } = await bar();
    const seen = [];
    part.ctl = { input: (again) => seen.push(again), destroy() {} };
    part.quick = () => Promise.resolve(part.ctl);
    part.typed();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(seen, [false]);
    part.destroy();
});

test('a 429 that comes after the list was closed does not open it', async () => {
    const h = harness();
    h.type('an vinh');
    h.advance(WAIT);
    h.view.drop = false;
    h.calls[0].resolve(h.json({}, 429));
    await h.flush();
    assert.equal(h.view.status, 'limit');
    assert.equal(h.view.drop, false);
});

test('the placeholder is the longest form that fits the field shown, the phone search\'s included', async () => {
    const { w, d, part, seenBy } = await bar();
    w.HTMLCanvasElement.prototype.getContext = () => ({ measureText: (text) => ({ width: text.length * 10 }) });
    part.full = ['Ví dụ: tên khách hàng, tên miền', 'Tìm kiếm…', 'Tìm…'];
    const width = (id, value) => Object.defineProperty(d.getElementById(id), 'clientWidth', { value, configurable: true });
    width('full', 120);
    part.show();
    assert.equal(d.getElementById('full').placeholder, 'Tìm kiếm…');
    width('full', 60); // the phone is turned
    seenBy(d.getElementById('full'));
    assert.equal(d.getElementById('full').placeholder, 'Tìm…');
    part.hide();
    width('input', 400);
    part.fit();
    assert.equal(d.getElementById('input').placeholder, 'Ví dụ: tên khách hàng, tên miền');
    part.destroy();
});

test('Tab out of the field closes the list', async () => {
    const { part } = await bar();
    part.drop = true;
    part.key({ key: 'Tab' });
    assert.equal(part.drop, false);
    part.destroy();
});

test('on the lost-connection line Tab goes on to «Thử lại», which gives the cursor back to the field and asks again', async () => {
    const { d, part } = await bar();
    let retried = 0;
    part.ctl = { retry: () => { retried++; }, destroy() {} };
    part.status = 'error';
    part.drop = true;
    part.key({ key: 'Tab', shiftKey: false });
    assert.equal(part.drop, true, 'the list stays open for «Thử lại»');
    part.retry();
    assert.equal(d.activeElement, d.getElementById('input'));
    assert.equal(retried, 1);
    // Tab on past «Thử lại» leaves the box: the list closes; Shift+Tab back to the field keeps it
    part.retryTab({ shiftKey: true });
    assert.equal(part.drop, true);
    part.retryTab({ shiftKey: false });
    assert.equal(part.drop, true, 'still open while the focus moves on');
    await new Promise((r) => setTimeout(r, 5));
    assert.equal(part.drop, false);
    part.destroy();
});

test('blurring and refocusing within the pause still sends the request and never leaves the list on loading', async () => {
    const h = harness();
    h.type('an vinh');
    h.advance(100);
    h.ctl.input(true); // the field took the focus again before the 250 ms were up
    assert.equal(h.view.status, 'loading');
    h.advance(WAIT);
    assert.equal(h.calls.length, 1, 'one request is sent');
    h.calls[0].resolve(h.json(ANSWER));
    await h.flush();
    assert.equal(h.view.status, 'done');

    // the same on an empty answer and on a refused one
    const e = harness();
    e.type('zzz');
    e.advance(50);
    e.ctl.input(true);
    e.advance(WAIT);
    assert.equal(e.calls.length, 1);
    e.calls[0].resolve(e.json({ groups: [] }));
    await e.flush();
    assert.equal(e.view.status, 'done');
    assert.deepEqual(e.view.rows, []);

    const f = harness();
    f.type('zzz');
    f.advance(50);
    f.ctl.input(true);
    f.advance(WAIT);
    f.calls[0].resolve(f.json({}, 500));
    await f.flush();
    assert.equal(f.view.status, 'error');
});

test('an answer for the old words that arrives after new words were typed is ignored', async () => {
    const h = harness();
    h.type('ab');
    h.advance(WAIT);
    assert.equal(h.calls.length, 1);
    h.type('abc');
    assert.equal(h.view.status, 'loading', 'the list waits for the new answer');
    assert.equal(h.calls[0].aborted, true, 'the request still in flight is dropped');
    h.calls[0].resolve(h.json({ groups: [{ key: 'type:pages', label: 'Trang', hits: [{ title: 'Ab', url: '/ab' }] }] }));
    await h.flush();
    assert.deepEqual(h.view.rows, []);
    assert.equal(h.view.status, 'loading');
    h.advance(WAIT);
    h.calls[1].resolve(h.json({ groups: [{ key: 'type:pages', label: 'Trang', hits: [{ title: 'Abc', url: '/abc' }] }] }));
    await h.flush();
    assert.deepEqual(h.view.rows.map((r) => r.url), ['/abc']);
});

test('Enter while the new answer is awaited does not open the row that was highlighted before', async () => {
    const h = harness();
    h.type('an vinh');
    h.advance(WAIT);
    h.calls[0].resolve(h.json(ANSWER));
    await h.flush();
    h.ctl.key(key('ArrowDown'));
    assert.equal(h.view.active, 0);
    h.type('an vinh pro');
    assert.equal(h.view.active, -1);
    h.ctl.key(key('Enter'));
    assert.deepEqual(h.went, ['/admin/search?q=an%20vinh%20pro'], 'the results page, not the old row');
});

test('a refocus keeps the running pause and never resends or drops a request already on its way', async () => {
    const h = harness();
    h.type('an vinh');
    h.advance(100);
    h.ctl.input(true); // refocus during the pause: the same timer keeps running
    h.advance(WAIT - 100);
    assert.equal(h.calls.length, 1, 'the request leaves when the first pause ends, not a full pause after the refocus');

    h.ctl.input(true); // refocus while the request is on its way
    h.advance(WAIT);
    assert.equal(h.calls.length, 1, 'no second request for the same words');
    assert.equal(h.calls[0].aborted, false, 'the request on its way is kept');
    h.calls[0].resolve(h.json(ANSWER));
    await h.flush();
    assert.equal(h.view.status, 'done');
});

test('every answer is handed to the session dialog as it came (admin-session.js decides what counts)', async () => {
    const handed = [];
    globalThis.bsSessionTouch = (res) => handed.push(res);
    try {
        const h = harness();
        h.type('an');
        h.advance(WAIT);
        const ok = h.json(ANSWER);
        h.calls[0].resolve(ok);
        await h.flush();
        h.type('an vinh');
        h.advance(WAIT);
        const refused = h.json({ message: 'Unauthenticated.' }, 401);
        h.calls[1].resolve(refused);
        await h.flush();
        assert.deepEqual(handed, [ok, refused]);
        assert.equal(h.view.status, 'error');
    } finally {
        delete globalThis.bsSessionTouch;
    }
});

test('a 429 shows the wait line, counts the server\'s seconds down, keeps the words and asks again by itself at 0', async () => {
    const h = harness();
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[0].resolve(h.json({}, 429, 'application/json', '3'));
    await h.flush();
    assert.equal(h.view.status, 'limit');
    assert.equal(h.view.wait, 3);
    assert.equal(h.view.q, 'gia cong');
    assert.equal(h.view.drop, true);
    h.advance(1000);
    assert.equal(h.view.wait, 2);
    // typing and refocusing while it counts send nothing and keep the line; «Thử lại» does not exist there
    h.view.q = 'gia cong inox';
    h.ctl.input();
    h.ctl.input(true);
    h.ctl.retry();
    h.advance(250);
    assert.equal(h.calls.length, 1);
    assert.equal(h.view.status, 'limit');
    h.advance(750);
    assert.equal(h.view.wait, 1);
    h.advance(1000);
    // at 0 the words typed meanwhile are asked, with the usual pause
    assert.equal(h.view.status, 'loading');
    assert.equal(h.view.q, 'gia cong inox');
    h.advance(WAIT);
    assert.equal(h.calls.length, 2);
    assert.match(h.calls[1].url, /q=gia%20cong%20inox$/);
    h.calls[1].resolve(h.json(ANSWER));
    await h.flush();
    assert.equal(h.view.status, 'done');
    assert.ok(h.view.rows.length > 0);
});

test('a 429 without Retry-After waits the fallback; the header is kept within 1..WAIT_MAX', async () => {
    assert.equal(retryAfter(null), WAIT_FALLBACK);
    assert.equal(retryAfter('abc'), WAIT_FALLBACK);
    assert.equal(retryAfter('0'), WAIT_FALLBACK);
    assert.equal(retryAfter('45'), 45);
    assert.equal(retryAfter('9999'), WAIT_MAX);
    const h = harness();
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[0].resolve(h.json({}, 429));
    await h.flush();
    assert.equal(h.view.status, 'limit');
    assert.equal(h.view.wait, WAIT_FALLBACK);
});

test('a countdown that ends with fewer than two characters left in the field shows the hints, and leaving the page stops it', async () => {
    const h = harness();
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[0].resolve(h.json({}, 429, 'application/json', '1'));
    await h.flush();
    h.view.q = '';
    // a first 429 waits at least 2 s, whatever shorter wait the server asked for
    h.advance(1000);
    assert.equal(h.view.status, 'limit');
    h.advance(1000);
    assert.equal(h.view.status, 'hint');
    assert.equal(h.calls.length, 1);
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[1].resolve(h.json({}, 429, 'application/json', '5'));
    await h.flush();
    h.ctl.destroy();
    h.advance(10000);
    assert.equal(h.view.wait, 5);
});

/** Runs the countdown one second at a time, as the page's timers do. */
const seconds = (h, n) => {
    for (let i = 0; i < n; i += 1) {
        h.advance(1000);
    }
};

test('429s in a row wait twice as long each time, so a short Retry-After is never asked every second; an answer resets it', async () => {
    const h = harness();
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[0].resolve(h.json({}, 429, 'application/json', '1'));
    await h.flush();
    assert.equal(h.view.wait, 2);
    seconds(h, 2);
    h.advance(WAIT);
    h.calls[1].resolve(h.json({}, 429, 'application/json', '1'));
    await h.flush();
    assert.equal(h.view.wait, 4);
    seconds(h, 4);
    h.advance(WAIT);
    h.calls[2].resolve(h.json({}, 429, 'application/json', '1'));
    await h.flush();
    assert.equal(h.view.wait, 8);
    seconds(h, 8);
    h.advance(WAIT);
    h.calls[3].resolve(h.json(ANSWER));
    await h.flush();
    assert.equal(h.view.status, 'done');
    h.type('gia cong inox');
    h.advance(WAIT);
    h.calls[4].resolve(h.json({}, 429, 'application/json', '1'));
    await h.flush();
    assert.equal(h.view.wait, 2, 'back to the first step after an answer');
});

test('a countdown that ends after the list was closed asks nothing and reopens nothing; the next typing asks', async () => {
    const h = harness();
    h.type('gia cong');
    h.advance(WAIT);
    h.calls[0].resolve(h.json({}, 429, 'application/json', '3'));
    await h.flush();
    // Esc, a click outside or the phone search shut: the list closes
    h.view.drop = false;
    seconds(h, 3);
    h.advance(WAIT);
    assert.equal(h.calls.length, 1);
    assert.equal(h.view.drop, false);
    assert.equal(h.view.status, 'idle');
    h.type('gia cong');
    h.advance(WAIT);
    assert.equal(h.calls.length, 2);
});

test('the live region reads the count, «none» or the lost answer, and the countdown line picks its form by the seconds left', async () => {
    const { d, part } = await bar();
    d.getElementById('root').dataset.quickText = JSON.stringify({
        found: 'Có :count kết quả', none: 'Không thấy mục nào khớp.', error: 'Chưa tìm được.',
        wait: ['Tìm lại được sau 1 giây.', 'Tìm lại được sau __N__ giây.'],
    });
    part.destroy();
    part.init();
    part.status = 'loading';
    assert.equal(part.said(), '');
    part.status = 'done';
    part.rows = [{}, {}, {}];
    assert.equal(part.said(), 'Có 3 kết quả');
    part.rows = [];
    assert.equal(part.said(), 'Không thấy mục nào khớp.');
    part.status = 'error';
    assert.equal(part.said(), 'Chưa tìm được.');
    part.wait = 1;
    assert.equal(part.waitText(), 'Tìm lại được sau 1 giây.');
    part.wait = 7;
    assert.equal(part.waitText(), 'Tìm lại được sau 7 giây.');
    part.destroy();
});
