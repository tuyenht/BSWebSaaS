// The picker's «Google Drive» tile and pane: resources/js/media-picker-gdrive.js and its two islands of
// resources/js/app.js on the pane's own Blade markup, and the script of the page Google's window ends on:
// `node --test tests/js/media-picker-gdrive.test.mjs`.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { beforeEach, afterEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

// app.js pulls every admin part in; here only the pane's module is real, the others are nothing. While
// offline is 1 the pane's file does not load, and while it is 2 the one for large pictures does not.
// In this thread (not register(), whose own thread answers when it can): an import() then takes turns, not time.
let offline = 0;
registerHooks({
    resolve(spec, ctx, next) {
        if (spec === './media-picker-gdrive-large.js' && offline === 2) throw new Error('offline');
        if (!ctx.parentURL?.endsWith('/resources/js/app.js')) return next(spec, ctx);
        if (spec !== './media-picker-gdrive.js') return { url: 'data:text/javascript,', shortCircuit: true };
        if (offline === 1) throw new Error('offline');

        return next(spec, ctx);
    },
});

const source = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/media-picker-gdrive-pane.blade.php', import.meta.url), 'utf8')
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/@php[\s\S]*?@endphp/g, '')
    .replace(/@foreach \((\[[^\]]*\]) as [^)]*\)[\s\S]*?@endforeach/, (_, map) =>
        [...map.matchAll(/'(\w+)' =>/g)].map((m) => `<template data-icon="${m[1]}"><svg></svg></template>`).join(''))
    .replace(/@include\('admin::partials.media-picker-shrink-switch'\)/, '<div class="mp-rz"><button type="button" role="switch" aria-checked="true" data-rz disabled aria-disabled="true"></button></div>')
    .replace(/\{\{[\s\S]*?\}\}/g, '')
    .replace(/<x-bs-admin::icon[^>]*\/>/g, '<svg></svg>');

const { window } = new JSDOM('<!doctype html><html lang="vi"><head><meta name="csrf-token" content="tok"></head><body></body></html>', { url: 'https://a.test/admin', pretendToBeVisual: true });
const { document } = window;
Object.assign(globalThis, { window, document, Element: window.Element, HTMLElement: window.HTMLElement, localStorage: window.localStorage });

const channels = [];
window.BroadcastChannel = class {
    constructor(name) { this.name = name; this.closed = false; this.said = []; channels.push(this); }
    postMessage(data) { assert.equal(this.closed, false); this.said.push(data); }
    close() { this.closed = true; }
};

const { shrinkSwitch } = await import('../../resources/js/media-shrink-switch.js');
const { createPickerGdrive, pickCode, FEATURES, WINDOW_NAME } = await import('../../resources/js/media-picker-gdrive.js');

const parts = {};
window.Alpine = { data: (name, make) => { parts[name] = make; }, store: () => ({ retryPending() {} }), magic() {}, directive() {} };
await import('../../resources/js/app.js');
await import('../../resources/js/media-picker-gdrive-large.js'); // read from the disk now, not in the middle of a test
document.dispatchEvent(new window.Event('alpine:init'));

const msgs = { unsupported_type: 'sai loại', too_large: 'nặng :size', unexpected: 'lỗi', no_download: 'không tải được', not_found: 'mất', fetch_failed: 'chưa lấy', pick_expired: 'hết hạn', busy: 'bận', stopped: 'tải lại trang', resize_failed: 'không thu nhỏ được' };
const labels = { blocked: 'bị chặn', cancelled: 'đã đóng', expired: 'hết lượt', tooMany: 'quá 20, bạn chọn :count', organisation: 'tổ chức', silent: 'chưa trả lời', stopped: 'tải lại trang', notStarted: 'chờ một phút', waitHint: 'không thấy cửa sổ?', reopened: 'ở cửa sổ vừa mở', start: 'Chọn', retry: 'Thử lại', retryFile: 'Thử lại :name', headRun: 'Đang đưa :n · :ok', headDone: 'Đã thêm :ok trên :n.', waiting: 'Đang chờ', running: 'Đang đưa vào', shrinking: 'Đang thu nhỏ', metaShrunk: 'từ :from còn :size', done: 'Xong', failed: 'Chưa thêm được', meta: ':size · đã vào', metaNoSize: 'đã vào', nth: 'Tệp số :n' };

let calls; // every request: {name, body, init}
let answers; // name → queue of answers (the last one stays)
let submitted; // the forms sent to Google
let opened; // the windows asked for
let events; // Livewire events
let popup;
let pane;
let el;

const reply = (status, data, headers = {}) => ({
    status,
    redirected: false,
    headers: { get: (h) => (h === 'Content-Type' ? 'application/json' : headers[h] ?? null) },
    json: async () => data,
});

window.fetch = async (url, init) => {
    const name = url.split('/').pop();
    calls.push({ name, body: JSON.parse(init.body), init });
    const queue = answers[name] ?? [];
    const next = queue.length > 1 ? queue.shift() : queue[0] ?? reply(204, null);

    return typeof next === 'function' ? next() : next;
};
window.open = (...args) => { opened.push(args); return popup; };
window.HTMLFormElement.prototype.submit = function () {
    submitted.push(Object.fromEntries([['target', this.target], ['action', this.getAttribute('action')], ...[...this.elements].map((i) => [i.name, i.value])]));
};
window.Livewire = { dispatch: (name, detail) => events.push([name, detail]) };

const q = (s) => el.querySelector(s);
const press = (name) => q(`[data-gd-${name}]`).click();
const state = () => [...el.querySelectorAll('[data-gd-state]')].filter((p) => !p.hidden).map((p) => p.dataset.gdState).join();
const noteText = () => (q('[data-gd-note]').hidden ? null : q('[data-gd-note-text]').textContent);
const rows = () => [...el.querySelectorAll('.mp-up')].map((r) => [r.querySelector('.mp-upnm').textContent, r.querySelector('.mp-ups').textContent]);
const sent = (name) => calls.filter((c) => c.name === name);
// Reading a Blob and hashing take real time, more on a busy machine: nothing is judged while one is under way.
let underWay = 0;
const counted = (on, name) => {
    const real = on[name];
    on[name] = function (...args) {
        underWay++;

        return real.apply(this, args).finally(() => { underWay--; });
    };
};
counted(Blob.prototype, 'arrayBuffer');
counted(Object.getPrototypeOf(crypto.subtle), 'digest');
const flush = async () => { for (let i = 0; i < 20; i = underWay ? 0 : i + 1) await new Promise((r) => setImmediate(r)); };
const pass = async (ms) => { mock.timers.tick(ms); await flush(); mock.timers.tick(0); await flush(); };
const run = async (times = 6) => { for (let i = 0; i < times; i++) await pass(0); };

beforeEach(() => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    calls = []; submitted = []; opened = []; events = []; answers = {}; channels.length = 0;
    popup = { opener: 'us' };
    document.body.innerHTML = source;
    el = document.querySelector('[data-picker-gdrive]');
    Object.assign(el.dataset, { startUrl: '/sources/drive', statusUrl: '/sources/status', filesUrl: '/sources/files', importUrl: '/sources/import', forgetUrl: '/sources/forget', pictureUrl: '/sources/picture', presignUrl: '/presign', registerUrl: '/register', uploadUrl: '/upload', disk: 'r2', maxBytes: '4194304', msgs: JSON.stringify(msgs), labels: JSON.stringify(labels) });
    pane = createPickerGdrive(el);
});
const islands = []; // an island left alive would close the next test's window in its stead
afterEach(() => { pane.destroy(); islands.splice(0).forEach((i) => i.destroy?.()); mock.timers.reset(); });

const files = (...list) => reply(200, { files: list.map((f, index) => ({ index, name: `ảnh ${index + 1}.jpg`, size: 2097152, mime: 'image/jpeg', ...f })) });
const ready = (...list) => { answers.status = [reply(200, { state: 'ready', count: list.length })]; answers.files = [files(...list)]; };
const ok = () => reply(200, { ulid: '01J' });
const go = async () => { press('start'); await pass(2000); await run(); };

// ── Large pictures ───────────────────────────────────────────────────────────
const MB = 1048576;
const PIECE = 2 * MB; // a part, as the server here cuts them
const be16 = (n) => [n >> 8, n & 255];
/** The bytes of a still JPEG of these sides, `size` of them in all. */
const jpeg = (size, width = 4000, height = 3000) => {
    const bytes = new Uint8Array(size);
    bytes.set([0xff, 0xd8, 0xff, 0xc2, 0, 17, 8, ...be16(height), ...be16(width), 3]);

    return bytes;
};
const animated = (size) => {
    const bytes = new Uint8Array(size);
    bytes.set([...'RIFF0000WEBPVP8X'].map((c) => c.charCodeAt(0)).concat(10, 0, 0, 0, 2));

    return bytes;
};
const part = (bytes, whole) => ({
    status: 200, redirected: false, blob: async () => new Blob([bytes]),
    headers: { get: (h) => ({ 'Content-Type': 'application/octet-stream', 'X-Picture-Size': String(whole) })[h] ?? null },
});
/** The server's answer to the request for a part just made: that part of `bytes`. */
const cut = (bytes) => () => {
    const n = sent('picture').at(-1).body.part;

    return part(bytes.slice(n * PIECE, (n + 1) * PIECE), bytes.length);
};
const asked = () => sent('picture').map((c) => [c.body.index, c.body.part]);
const lost = () => Promise.reject(new TypeError('offline'));
let up; // what went up: [url, what was said]
let upAnswers; // url → queue of answers; an endpoint without one takes the file
let draws; // the pictures the browser opened to make them smaller
let made; // how heavy the smaller picture is
let drawing; // holds the browser at a picture while it is set
globalThis.fetch = async (url, init) => {
    up.push([url, typeof init.body === 'string' ? JSON.parse(init.body) : init.body, init]);
    const next = upAnswers[url]?.shift();

    return (typeof next === 'function' ? next() : next) ?? { ok: true, ...reply(200, { url: 'https://storage.test/x', headers: {}, tempKey: 'key', ulid: '01J' }) };
};
globalThis.createImageBitmap = async (blob, { resizeWidth }) => {
    draws++;
    await drawing;

    return { width: resizeWidth, height: resizeWidth * 0.75, close() {} };
};
window.HTMLCanvasElement.prototype.getContext = () => ({ fillRect() {}, clearRect() {}, drawImage() {}, getImageData: () => ({ data: [40, 120, 200, 255] }) });
window.HTMLCanvasElement.prototype.toBlob = (done, type) => done(new Blob([new Uint8Array(made)], { type }));
beforeEach(() => { delete document.body.dataset.uploadFolder; document.documentElement.removeAttribute('data-bs-covered'); up = []; upAnswers = {}; draws = 0; made = MB; drawing = null; });
const large = { large: true, size: 5 * MB };
const wentUp = () => up.map(([url]) => url);
const message = () => q('.mp-upmsg')?.textContent;
const SENT = ['/presign', 'https://storage.test/x', '/register'];

test('the file for large pictures does not load: the row can be tried again, and nothing was asked for', async () => {
    offline = 2;
    ready(large);
    answers.picture = [cut(jpeg(5 * MB))];
    await go();
    offline = 0;
    assert.deepEqual([rows()[0][1], message(), asked().length], ['Chưa thêm được', 'lỗi', 0]);
    q('.mp-upx.rt').click();
    await run();
    assert.deepEqual(rows(), [['ảnh 1.jpg', 'Xong']]);
});

test('a large picture is fetched in parts, made smaller and sent up into the folder of the pick', async () => {
    el.parentElement.dataset.uploadFolder = 'bai-viet';
    ready(large, {});
    answers.import = [ok()];
    let held;
    answers.picture = [cut(jpeg(5 * MB)), () => new Promise((res) => { held = () => res(cut(jpeg(5 * MB))()); }), cut(jpeg(5 * MB))];
    press('start');
    el.parentElement.dataset.uploadFolder = 'khac'; // the page shows another folder from here on
    await pass(2000);
    await run();
    assert.deepEqual(rows()[0], ['ảnh 1.jpg', 'Đang thu nhỏ']);
    assert.equal(q('.mp-up').dataset.rz, '');
    assert.equal(q('.mp-upbar'), null);
    upAnswers['https://storage.test/x'] = [() => { assert.deepEqual(rows()[0], ['ảnh 1.jpg', 'Đang đưa vào']); }];
    held();
    await run(12);
    assert.deepEqual(asked(), [[0, 0], [0, 1], [0, 2]]);
    assert.equal(sent('picture')[0].body.pick, submitted[0].pick);
    assert.deepEqual(wentUp(), SENT);
    assert.deepEqual(up[0][1], { filename: 'ảnh 1.jpg', mime: 'image/jpeg', size: MB });
    assert.deepEqual([up[1][1].size, up[1][1].type], [MB, 'image/jpeg']);
    assert.deepEqual(up[2][1], { tempKey: 'key', filename: 'ảnh 1.jpg', folder: 'bai-viet' });
    assert.deepEqual(sent('import').map((c) => c.body.index), [1]); // the other one as it is
    assert.deepEqual(rows().map((r) => r[1]), ['Xong', 'Xong']);
    assert.equal(q('.mp-upmeta').textContent, 'từ 5,0 MB còn 1,0 MB');
    assert.deepEqual(events, [['media-uploaded', { failed: 0 }]]);
    assert.equal(sent('forget').length, 1);
});

test('a file Google did not describe at first is asked about once more, and a large one is made smaller', async () => {
    ready({ name: null, size: null, error: 'fetch_failed' }, { name: null, size: null, error: 'fetch_failed' });
    answers.files.push(reply(429, { reason: 'busy' }, { 'Retry-After': '2' }), files(large, { size: null, error: 'fetch_failed' }), files({}, {}));
    answers.picture = [cut(jpeg(5 * MB)), cut(jpeg(5 * MB)), cut(jpeg(5 * MB))];
    answers.import = [ok()];
    await go();
    assert.deepEqual([rows().map((r) => r[1]), asked()], [['Đang chờ', 'Đang chờ'], []]);
    await pass(2000);
    await run(12);
    assert.deepEqual([rows().map((r) => r[1]), asked(), wentUp()], [['Xong', 'Xong'], [[0, 0], [0, 1], [0, 2]], SENT]);
    assert.deepEqual([rows()[0][0], sent('import').map((c) => c.body.index), sent('files').length], ['ảnh 1.jpg', [1], 4]);
});

test('a file Google stays silent about is asked about again by «Thử lại», a large one then named and made smaller', async () => {
    const silent = { name: null, size: null, error: 'fetch_failed' };
    ready(silent);
    answers.files.push(files(silent), files(large));
    answers.import = [reply(422, { reason: 'fetch_failed', message: 'chưa lấy' })];
    await go();
    assert.deepEqual([rows()[0][1], asked()], ['Chưa thêm được', []]);
    let held;
    answers.picture = [() => new Promise((res) => { held = () => res(cut(jpeg(5 * MB))()); }), lost, cut(jpeg(5 * MB)), cut(jpeg(5 * MB))];
    q('.mp-upx.rt').click();
    await run();
    assert.deepEqual(rows(), [['ảnh 1.jpg', 'Đang thu nhỏ']]);
    held();
    await run(12);
    q('.mp-upx.rt').click(); // the line dropped: on from the part that is missing, the file known by now
    await run(12);
    assert.deepEqual([rows()[0][1], sent('import').length, wentUp()], ['Xong', 1, SENT]);
    assert.deepEqual([sent('files').length, asked()], [3, [[0, 0], [0, 1], [0, 1], [0, 2]]]);
});

test('a large picture Google described to nobody can be tried again when its import says it is too large', async () => {
    const silent = { name: null, size: null, error: 'fetch_failed' };
    ready(silent);
    answers.files.push(lost, files(large));
    answers.import = [reply(422, { reason: 'too_large', message: 'quá 10 MB' })];
    answers.picture = [cut(jpeg(5 * MB)), cut(jpeg(5 * MB)), cut(jpeg(5 * MB))];
    await go();
    await run();
    assert.deepEqual([rows()[0][1], !!q('.mp-upx.rt')], ['Chưa thêm được', true]);
    q('.mp-upx.rt').click();
    await run(12);
    assert.deepEqual([rows()[0][1], sent('import').length, wentUp()], ['Xong', 1, SENT]);
});

test('a file too heavy to make smaller is not offered again once Google has described it', async () => {
    for (const said of [{ size: 60 * MB }, { size: 60 * MB, error: 'too_large' }]) {
        ready({ name: null, size: null, error: 'fetch_failed' });
        answers.files.push(files(said));
        answers.import = [reply(422, { reason: 'too_large', message: 'quá 10 MB' })];
        await go();
        await run();
        assert.deepEqual([rows()[0][1], !!q('.mp-upx.rt')], ['Chưa thêm được', false]);
    }
});

test('a locked screen holds the second question about a file until it is open', async () => {
    ready({ name: null, size: null, error: 'fetch_failed' });
    answers.files.push(() => { document.documentElement.setAttribute('data-bs-covered', ''); return reply(423, {}); }, files(large));
    answers.picture = [cut(jpeg(5 * MB)), cut(jpeg(5 * MB)), cut(jpeg(5 * MB))];
    await go();
    assert.deepEqual([rows()[0][1], sent('import').length], ['Đang chờ', 0]);
    document.documentElement.removeAttribute('data-bs-covered');
    await run(12);
    assert.deepEqual([rows()[0][1], sent('import').length, asked().length], ['Xong', 0, 3]);
});

test('a picture made smaller at Google halfway comes whole at the next try', async () => {
    ready(large);
    answers.picture = [cut(jpeg(5 * MB)), reply(422, { reason: 'fetch_failed', message: 'chưa lấy' }), cut(jpeg(3 * MB)), cut(jpeg(3 * MB))];
    await go();
    assert.deepEqual([rows()[0][1], asked()], ['Chưa thêm được', [[0, 0], [0, 1]]]);
    q('.mp-upx.rt').click();
    await run(12);
    assert.deepEqual([rows()[0][1], asked().slice(2)], ['Xong', [[0, 0], [0, 1]]]);
});

test('with the switch off a file without a description goes straight to its import', async () => {
    q('[data-rz]').click();
    ready({ name: null, size: null, error: 'fetch_failed' });
    answers.import = [ok()];
    await go();
    assert.deepEqual([rows()[0][1], sent('files').length, asked()], ['Xong', 1, []]);
});

test('a picture that storage lost on the way can be tried again, and comes whole the second time', async () => {
    ready(large);
    answers.picture = Array.from({ length: 6 }, () => cut(jpeg(5 * MB)));
    upAnswers['/register'] = [{ ok: false, ...reply(422, { reason: 'upload_missing', message: 'mất' }) }];
    await go();
    assert.deepEqual([rows()[0][1], sent('forget').length], ['Chưa thêm được', 0]);
    q('.mp-upx.rt').click();
    await run(12);
    assert.deepEqual([rows(), wentUp()], [[['ảnh 1.jpg', 'Xong']], [...SENT, ...SENT]]);
});

test('without direct storage the smaller picture goes through the server', async () => {
    el.dataset.disk = 'local';
    ready(large);
    answers.picture = [cut(jpeg(5 * MB))];
    await go();
    assert.deepEqual([wentUp(), up[0][1].get('file').name, up[0][1].get('file').size, rows()[0][1]], [['/upload'], 'ảnh 1.jpg', MB, 'Xong']);
});

test('with the switch off a picture over the limit is refused unasked, and a wide one comes as it is', async () => {
    q('[data-rz]').click();
    assert.deepEqual([...el.querySelectorAll('[data-rz-hint]')].filter((h) => !h.hidden).map((h) => h.dataset.rzHint), ['off']);
    ready(large, { large: true, size: 3 * MB });
    answers.import = [ok()];
    await go();
    assert.deepEqual([asked(), draws, up, sent('import').map((c) => c.body.index)], [[], 0, [], [1]]);
    assert.deepEqual([rows().map((r) => r[1]), message(), q('.mp-upx.rt')], [['Chưa thêm được', 'Xong'], 'nặng 5,0 MB', null]);
});

test('the switch is one for the open picker, whichever pane shows it, and a new picker starts with it on', () => {
    const root = document.createElement('div');
    const paneIn = (host) => {
        const at = document.createElement('div');
        at.innerHTML = '<button data-rz></button>';
        host.append(at);

        return [shrinkSwitch(at), at.firstChild];
    };
    root.dataset.pickerRoot = '';
    const [first, button] = paneIn(root);
    button.click();
    const [second, other] = paneIn(root);
    assert.deepEqual([first(), second(), other.getAttribute('aria-checked')], [false, false, 'false']);
    other.click();
    assert.deepEqual([first(), second()], [true, true]);
    button.click();
    const next = document.createElement('div');
    next.dataset.pickerRoot = '';
    assert.equal(paneIn(next)[0](), true);
});

test('a picture that needs no change comes as it is, in the bytes Google has', async () => {
    ready({ large: true, size: 3 * MB });
    answers.picture = [cut(jpeg(3 * MB, 1000, 4000))]; // tall, and no wider than the website shows
    answers.import = [reply(429, {}, { 'Retry-After': '2' }), ok()];
    await go();
    await pass(2000);
    await run();
    assert.deepEqual([asked().length, draws, up, sent('import').length, rows()[0][1]], [2, 0, [], 2, 'Xong']);
    assert.equal(q('.mp-upmeta').textContent, '3,0 MB · đã vào');
});

for (const [what, bytes, text] of [['an animation over the limit is too large', animated(5 * MB), 'nặng 5,0 MB'], ['a picture that cannot be made light enough says so', jpeg(5 * MB), 'không thu nhỏ được']]) {
    test(`${what}, and no second try is offered`, async () => {
        made = 4.5 * MB;
        ready(large);
        answers.picture = [cut(bytes)];
        await go();
        assert.deepEqual([message(), q('.mp-upx.rt'), up, sent('import').length, sent('forget').length], [text, null, [], 0, 1]);
    });
}

test('busy and a locked screen hold the picture where it is, and it goes on from there', async () => {
    ready(large);
    answers.picture = [cut(jpeg(5 * MB)), reply(429, {}, { 'Retry-After': '3' }), cut(jpeg(5 * MB)), reply(423, null), cut(jpeg(5 * MB))];
    await go();
    await pass(2000);
    assert.deepEqual(asked(), [[0, 0], [0, 1]]);
    await pass(1000);
    await run();
    assert.deepEqual(asked().slice(2), [[0, 1], [0, 2]]);
    await pass(60000);
    assert.equal(asked().length, 4);
    upAnswers['/register'] = [reply(423, null)];
    window.dispatchEvent(new window.Event('focus'));
    await run();
    assert.deepEqual([asked().slice(4), wentUp(), sent('forget').length], [[[0, 2]], SENT, 0]);
    window.dispatchEvent(new window.Event('focus'));
    await run();
    assert.deepEqual([asked().length, draws, wentUp(), rows()[0][1]], [5, 1, [...SENT, ...SENT], 'Xong']);
});

test('a screen covered between two parts asks for none until it is open', async () => {
    ready(large);
    answers.picture = [() => { document.documentElement.setAttribute('data-bs-covered', ''); return cut(jpeg(5 * MB))(); }, cut(jpeg(5 * MB))];
    await go();
    await pass(60000);
    assert.equal(asked().length, 1);
    document.documentElement.removeAttribute('data-bs-covered');
    await run();
    assert.deepEqual([asked(), rows()[0][1]], [[[0, 0], [0, 1], [0, 2]], 'Xong']);
});

test('a download cut off is taken up again at the part that is missing', async () => {
    ready(large);
    answers.picture = [cut(jpeg(5 * MB)), lost, cut(jpeg(5 * MB))];
    await go();
    assert.deepEqual([rows()[0][1], sent('forget').length], ['Chưa thêm được', 0]);
    q('.mp-upx.rt').click();
    await run();
    assert.deepEqual([asked(), rows()[0][1], sent('forget').length], [[[0, 0], [0, 1], [0, 1], [0, 2]], 'Xong', 1]);
});

for (const [what, second] of [['of another size', () => part(new Uint8Array(PIECE), 9 * MB)], ['with nothing in it', () => part(new Uint8Array(0), 5 * MB)], ['longer than the whole', () => part(new Uint8Array(5 * MB), 5 * MB)]]) {
    test(`a second part ${what} ends the download, and the next try starts at the first`, async () => {
        ready(large);
        answers.picture = [cut(jpeg(5 * MB)), second, cut(jpeg(5 * MB))];
        await go();
        assert.deepEqual([message(), up, asked().length], ['chưa lấy', [], 2]);
        q('.mp-upx.rt').click();
        await run();
        assert.deepEqual([asked().slice(2), rows()[0][1]], [[[0, 0], [0, 1], [0, 2]], 'Xong']);
    });
}

test('a picture that did not arrive is sent up again without being fetched again', async () => {
    ready(large);
    answers.picture = [cut(jpeg(5 * MB))];
    upAnswers['https://storage.test/x'] = [{ ok: false, status: 503 }];
    await go();
    assert.deepEqual([message(), wentUp()], ['lỗi', SENT.slice(0, 2)]);
    q('.mp-upx.rt').click();
    await run();
    assert.deepEqual([asked().length, draws, rows()[0][1]], [3, 1, 'Xong']);
});

test('the library refuses the smaller picture in its own words', async () => {
    ready(large);
    answers.picture = [cut(jpeg(5 * MB))];
    upAnswers['/presign'] = [reply(422, { reason: 'storage_full', message: 'Hết dung lượng.' })];
    await go();
    assert.deepEqual([message(), q('.mp-upx.rt'), wentUp(), sent('forget').length], ['Hết dung lượng.', null, ['/presign'], 1]);
});

for (const [at, answer] of [['/presign', reply(401, {})], ['/register', { ok: true, ...reply(200, {}), redirected: true }]]) {
    test(`a session that ended at ${at} ends the whole list`, async () => {
        ready(large, {});
        answers.picture = [cut(jpeg(5 * MB))];
        upAnswers[at] = [answer];
        await go();
        assert.deepEqual([rows().map((r) => r[1]), message(), sent('import').length], [['Chưa thêm được', 'Chưa thêm được'], 'tải lại trang', 0]);
    });
}

test('a pick that ran out during the download ends the whole list', async () => {
    ready(large, {});
    answers.picture = [cut(jpeg(5 * MB)), reply(410, { state: 'expired' })];
    await go();
    assert.deepEqual([rows().map((r) => r[1]), message(), up], [['Chưa thêm được', 'Chưa thêm được'], 'hết hạn', []]);
});

const never = (init) => new Promise((_, no) => init().signal.addEventListener('abort', () => no(new TypeError('aborted'))));
let release; // lets the browser go on with the picture it holds
for (const [what, hold] of [
    ['the download', () => { answers.picture = [cut(jpeg(5 * MB)), () => never(() => calls.at(-1).init)]; }],
    ['the drawing', () => { drawing = new Promise((res) => { release = res; }); }],
    ['the sending', () => { upAnswers['https://storage.test/x'] = [() => never(() => up.at(-1)[2])]; }],
]) {
    for (const [how, leave] of [['a closed pane', () => pane.destroy()], ['a page that is left', () => window.dispatchEvent(new window.Event('pagehide'))], ['a new pick', () => { answers.status = [reply(200, { state: 'waiting' })]; press('more'); }]]) {
        test(`${how} during ${what} stops it, and nothing more goes up`, async () => {
            release = null;
            ready(large);
            answers.picture = [cut(jpeg(5 * MB))];
            hold();
            await go();
            const before = [asked().length, up.length];
            leave();
            release?.();
            await run();
            await pass(60000);
            assert.deepEqual([asked().length, up.length], before);
            assert.deepEqual([events, sent('import').length, sent('forget').length], [[], 0, 1]);
            if (what !== 'the drawing') assert.equal((what === 'the download' ? sent('picture').at(-1).init : up.at(-1)[2]).signal.aborted, true);
        });
    }
}

test('a blocked window says so and starts nothing', () => {
    popup = null;
    press('start');
    assert.equal(state(), 'start');
    assert.equal(noteText(), 'bị chặn');
    assert.equal(submitted.length, 0);
});

test('a click opens the window, cuts its opener and posts a fresh code of 40 letters or digits', () => {
    const submit = window.HTMLFormElement.prototype.submit;
    let openerAtSubmit;
    window.HTMLFormElement.prototype.submit = function () { openerAtSubmit = popup.opener; submit.call(this); };
    press('start');
    window.HTMLFormElement.prototype.submit = submit;
    assert.equal(openerAtSubmit, 'us'); // cut after the form: without it WebKit opens a second window
    assert.equal(opened[0][1], 'bs-drive-pick');
    assert.equal(popup.opener, null);
    assert.equal(state(), 'wait');
    assert.match(submitted[0].pick, /^[A-Za-z0-9]{40}$/);
    assert.deepEqual([submitted[0].target, submitted[0].action, submitted[0]._token, submitted[0].folder], ['bs-drive-pick', '/sources/drive', 'tok', '']);
    assert.equal(q('[data-gd-wait-hint]').textContent, 'không thấy cửa sổ?');
    press('reopen');
    assert.equal(q('[data-gd-wait-hint]').textContent, 'ở cửa sổ vừa mở');
    assert.notEqual(submitted[1].pick, submitted[0].pick);
    assert.deepEqual(sent('forget').map((c) => [c.body.pick, c.init.keepalive]), [[submitted[0].pick, true]]);
    assert.notEqual(pickCode(), pickCode());
});

test('the second half of a double click starts nothing; the folder of the upload panel goes along', () => {
    el.parentElement.dataset.uploadFolder = 'bai-viet';
    press('start');
    q('[data-gd-reopen]').dispatchEvent(new window.MouseEvent('click', { detail: 2, bubbles: true }));
    assert.equal(submitted.length, 1);
    assert.equal(submitted[0].folder, 'bai-viet');
    delete el.parentElement.dataset.uploadFolder;
});

test('waiting, then ready: the files come one at a time and the page is told once', async () => {
    let open = 0;
    let most = 0;
    const slow = () => new Promise((res) => { most = Math.max(most, ++open); window.setTimeout(() => {}, 0); setImmediate(() => { open--; res(ok()); }); });
    answers.status = [reply(200, { state: 'waiting' }), reply(200, { state: 'ready', count: 3 })];
    answers.files = [files({}, { name: '', size: null }, { error: 'too_large', size: 20971520 })];
    answers.import = [slow];
    press('start');
    await pass(2000);
    assert.equal(state(), 'wait');
    await pass(2000);
    await run();
    assert.equal(state(), 'list');
    assert.equal(most, 1);
    assert.deepEqual(sent('import').map((c) => c.body.index), [0, 1]);
    assert.deepEqual(rows(), [['ảnh 1.jpg', 'Xong'], ['Tệp số 2', 'Xong'], ['ảnh 3.jpg', 'Chưa thêm được']]);
    assert.equal(q('.mp-upmsg').textContent, 'nặng 20,0 MB');
    assert.equal(q('[data-gd-head]').textContent, 'Đã thêm 2 trên 3.');
    assert.deepEqual(events, [['media-uploaded', { failed: 1 }]]);
    assert.equal(sent('forget').length, 1); // the one failure cannot be tried again: nothing is left to ask for
    assert.equal(q('[data-gd-more]').hidden, false);
});

test('a picture field asks for no PDF; the library page takes it', async () => {
    const pdf = { name: 'thực đơn.pdf', mime: 'application/pdf' };
    el.dataset.picturesOnly = '1';
    ready({}, pdf);
    answers.import = [ok()];
    await go();
    assert.deepEqual(sent('import').map((c) => [c.body.index, c.body.pictures]), [[0, true]]);
    assert.deepEqual(rows(), [['ảnh 1.jpg', 'Xong'], ['thực đơn.pdf', 'Chưa thêm được']]);
    assert.equal(q('.mp-upmsg').textContent, 'sai loại');
    el.dataset.picturesOnly = '';
    press('more');
    await pass(2000);
    await run();
    assert.deepEqual(rows()[1], ['thực đơn.pdf', 'Xong']);
    assert.equal(sent('import').at(-1).body.pictures, false);
});

test('all in: the pick is forgotten and the event carries no failure', async () => {
    ready({});
    answers.import = [ok()];
    await go();
    assert.deepEqual(events, [['media-uploaded', { failed: 0 }]]);
    assert.equal(sent('forget').length, 1);
});

for (const [data, text] of [
    [{ state: 'cancelled' }, 'đã đóng'],
    [{ state: 'failed', reason: 'too_many', count: 26 }, 'quá 20, bạn chọn 26'],
    [{ state: 'failed', reason: 'organisation' }, 'tổ chức'],
    [{ state: 'failed', reason: 'exchange' }, 'chưa trả lời'],
]) {
    test(`a pick that ended (${data.reason ?? data.state}) is back at the start with its sentence`, async () => {
        answers.status = [reply(200, data)];
        await go();
        assert.equal(state(), 'start');
        assert.equal(noteText(), text);
    });
}

test('a start the server never took is no pick that ran out', async () => {
    answers.status = [reply(200, { state: 'expired' })];
    press('start');
    for (let i = 0; i < 12; i++) await pass(2000);
    assert.equal(noteText(), 'chờ một phút');
});

test('«expired» right after the click is the form still on its way; later it is said', async () => {
    answers.status = [reply(200, { state: 'expired' }), reply(200, { state: 'waiting' }), reply(200, { state: 'expired' })];
    press('start');
    await pass(2000);
    assert.equal(state(), 'wait');
    for (let i = 0; i < 12; i++) await pass(2000);
    assert.equal(noteText(), 'hết lượt');
});

test('429 waits as long as asked, and a hint from the return page does not cut it short', async () => {
    answers.status = [reply(429, {}, { 'Retry-After': '10' }), reply(200, { state: 'waiting' })];
    press('start');
    await pass(2000);
    channels[0].onmessage({ data: 'back' });
    await pass(9000);
    assert.equal(sent('status').length, 1);
    await pass(1000);
    assert.equal(sent('status').length, 2);
});

test('busy while the files are listed keeps waiting and asks again by itself', async () => {
    ready({});
    answers.files.unshift(reply(429, { reason: 'busy' }, { 'Retry-After': '2' }));
    answers.import = [ok()];
    await go();
    assert.equal(state(), 'wait');
    await pass(2000);
    await run();
    assert.equal(state(), 'list');
});

test('a locked screen stops the questions and keeps the pick until it is open', async () => {
    answers.status = [reply(423, null), reply(200, { state: 'waiting' })];
    press('start');
    document.documentElement.setAttribute('data-bs-covered', '');
    await pass(2000);
    await pass(60000);
    assert.equal(sent('status').length, 0);
    assert.equal(sent('forget').length, 0);
    document.documentElement.removeAttribute('data-bs-covered');
    await run();
    assert.equal(sent('status').length, 1);
    window.dispatchEvent(new window.Event('focus')); // 423 without the cover: a return to the tab asks again
    await run();
    assert.equal(sent('status').length, 2);
    assert.equal(state(), 'wait');
});

for (const [name, answer] of [['a page in place of JSON', { ...reply(200, {}), headers: { get: () => 'text/html' } }], ['419', reply(419, {})], ['403', reply(403, {})], ['a redirect', { ...reply(200, {}), redirected: true }]]) {
    test(`${name} ends the questions and asks to load the page again`, async () => {
        answers.status = [answer];
        await go();
        await pass(60000);
        assert.equal(noteText(), 'tải lại trang');
        assert.equal(q('[data-gd-start-label]').textContent, 'Chọn');
        assert.equal(sent('status').length, 1);
    });
}

test('a few lost questions are borne before the note', async () => {
    answers.status = [() => Promise.reject(new TypeError('offline'))];
    press('start');
    for (let i = 0; i < 3; i++) await pass(10000);
    assert.equal(state(), 'wait');
    await pass(10000);
    assert.equal(noteText(), 'chưa trả lời');
});

test('a request that never answers is given up: a question after 20 seconds, a file after 60', async () => {
    const never = () => new Promise((_, no) => calls.at(-1).init.signal.addEventListener('abort', () => no(new TypeError('aborted'))));
    ready({});
    answers.status.unshift(never);
    answers.import = [never];
    press('start');
    await pass(2000);
    await pass(19000);
    assert.equal(sent('status').length, 1);
    await pass(1000);
    await pass(2000);
    await run();
    assert.equal(state(), 'list');
    await pass(59000);
    assert.deepEqual(rows(), [['ảnh 1.jpg', 'Đang đưa vào']]);
    await pass(1000);
    await run();
    assert.deepEqual(rows(), [['ảnh 1.jpg', 'Chưa thêm được']]);
    assert.ok(q('.mp-upx.rt'));
});

test('pauses the server asked for do not count as lost questions', async () => {
    ready({});
    const busy = reply(429, {}, { 'Retry-After': '1' });
    answers.files.unshift(busy, busy, busy, busy, () => Promise.reject(new TypeError('offline')));
    answers.import = [ok()];
    await go();
    for (let i = 0; i < 6; i++) await pass(30000);
    await run();
    assert.equal(state(), 'list');
});

test('a pause is as long as asked again after a good answer', async () => {
    const busy = reply(429, {}, { 'Retry-After': '2' });
    ready({});
    answers.status.unshift(busy, busy, busy);
    answers.files.unshift(busy);
    answers.import = [ok()];
    press('start');
    for (const wait of [2000, 2000, 4000, 8000]) await pass(wait);
    await run();
    assert.equal(sent('files').length, 1);
    await pass(2000);
    await run();
    assert.equal(state(), 'list');
});

for (const reason of ['fetch_failed', 'busy', 'storage_failed', 'upload_session_invalid', 'unexpected']) {
    test(`${reason} leaves a button to try the file again`, async () => {
        ready({});
        answers.import = [reply(422, { reason, message: 'x' })];
        await go();
        assert.equal(el.querySelectorAll('.mp-upx.rt').length, 1);
        assert.equal(sent('forget').length, 0);
    });
}

for (const status of [401, 403, 419]) {
    test(`${status} in the middle of the files asks to load the page again, with no button to try again`, async () => {
        ready({}, {});
        answers.import = [reply(status, {})];
        await go();
        assert.deepEqual([...el.querySelectorAll('.mp-upmsg')].map((m) => m.textContent), ['tải lại trang', 'tải lại trang']);
        assert.equal(el.querySelectorAll('.mp-upx.rt').length, 0);
        assert.equal(sent('import').length, 1);
    });
}

test('a pane brought back as an earlier island left it is at the start again', async () => {
    ready({});
    answers.import = [reply(422, { reason: 'too_large', message: 'nặng' })];
    await go();
    assert.equal(state(), 'list');
    pane.destroy();
    pane = createPickerGdrive(el);
    assert.equal(state(), 'start');
    assert.equal(noteText(), null);
    assert.equal(rows().length, 0);
    press('start');
    assert.equal(state(), 'wait');
});

test('an answer for an older code is ignored', async () => {
    let late;
    answers.status = [() => new Promise((res) => { late = () => res(reply(200, { state: 'cancelled' })); }), reply(200, { state: 'waiting' })];
    press('start');
    await pass(2000);
    press('reopen');
    late();
    await run();
    assert.equal(state(), 'wait');
    assert.equal(noteText(), null);
});

test('«Hủy» forgets without a note; leaving stops the questions and closes the channel', async () => {
    press('start');
    press('cancel');
    assert.equal(state(), 'start');
    assert.equal(noteText(), null);
    assert.equal(channels[0].closed, true);
    press('start');
    pane.destroy();
    await pass(60000);
    assert.equal(sent('status').length, 0);
    assert.equal(sent('forget').length, 2);
    assert.ok(channels.every((c) => c.closed));
});

test('a part that failed can be tried again where that can help, and the busy one comes by itself', async () => {
    ready({}, {}, {});
    answers.import = [
        reply(422, { reason: 'storage_failed', message: 'chưa lưu' }),
        reply(429, { reason: 'busy' }, { 'Retry-After': '2' }),
        ok(),
        reply(422, { reason: 'storage_full', message: 'hết chỗ' }),
        ok(),
    ];
    await go();
    assert.deepEqual(rows().map((r) => r[1]), ['Chưa thêm được', 'Đang chờ', 'Đang chờ']);
    await pass(2000);
    await run();
    assert.equal(sent('forget').length, 0); // kept while a file can be tried again
    assert.equal(el.querySelectorAll('.mp-upx.rt').length, 1);
    assert.equal(q('.mp-upx.rt').getAttribute('aria-label'), 'Thử lại ảnh 1.jpg');
    q('.mp-upx.rt').click();
    await run();
    assert.deepEqual(rows().map((r) => r[1]), ['Xong', 'Xong', 'Chưa thêm được']);
    assert.deepEqual(events.map((e) => e[1].failed), [2, 1]);
});

test('a pick that ran out in the middle fails what is left, with no second try', async () => {
    ready({}, {}, {});
    answers.import = [reply(422, { reason: 'fetch_failed', message: 'chưa lấy' }), reply(410, { state: 'expired' })];
    await go();
    assert.deepEqual(rows().map((r) => r[1]), ['Chưa thêm được', 'Chưa thêm được', 'Chưa thêm được']);
    assert.equal(el.querySelectorAll('.mp-upx.rt').length, 0);
    assert.equal(sent('import').length, 2);
});

test('names from Google are written as text', async () => {
    ready({ name: '<img src=x>.png' });
    answers.import = [ok()];
    await go();
    assert.equal(q('.mp-up img'), null);
    assert.equal(rows()[0][0], '<img src=x>.png');
});

// ── the window the tile opened ───────────────────────────────────────────────

/** A window as window.open gives it, and whether it was closed. */
const fresh = () => ({ opener: 'us', closed: false, close() { this.closed = true; } });
/** The pane drawn again, handed what the click on the tile opened. */
const handed = (win) => { pane.destroy(); calls = []; pane = createPickerGdrive(el, win); };
const hash = (code) => createHash('sha256').update(code).digest('hex');

test('the window of the tile is sent to Google and the pane waits at once', async () => {
    const win = fresh();
    handed(win);
    assert.equal(state(), 'wait');
    assert.equal(opened.length, 0);
    assert.equal(submitted.length, 1);
    assert.match(submitted[0].pick, /^[A-Za-z0-9]{40}$/);
    assert.deepEqual([submitted[0].target, win.opener, win.closed], ['bs-drive-pick', null, false]);
    assert.ok(document.activeElement === q('[data-gd-wait-text]'));
    answers.status = [reply(200, { state: 'cancelled' })];
    await pass(2000);
    assert.equal(noteText(), 'đã đóng');
    assert.ok(document.activeElement === q('[data-gd-start]'));
});

test('a window the browser blocked, or closed before the pane came, leaves the button with its sentence', () => {
    for (const [win, text] of [[null, 'bị chặn'], [{ ...fresh(), closed: true }, 'đã đóng']]) {
        handed(win);
        assert.equal(state(), 'start');
        assert.equal(noteText(), text);
        assert.equal(submitted.length, 0);
        assert.ok(document.activeElement === q('[data-gd-start]'));
    }
});

test('a screen locked meanwhile sends the window nowhere and closes it', () => {
    const win = fresh();
    document.documentElement.setAttribute('data-bs-covered', '');
    handed(win);
    document.documentElement.removeAttribute('data-bs-covered');
    assert.equal(win.closed, true);
    assert.deepEqual([state(), noteText(), submitted.length], ['start', null, 0]);
});

// ── the files are here: the window may close ─────────────────────────────────

test('the return page is told once the files are here, by the hash of this pick alone, and again when it asks later', async () => {
    ready({});
    answers.status.unshift(reply(200, { state: 'waiting' }));
    answers.import = [ok()];
    press('start');
    channels[0].onmessage({ data: 'back' });
    await run();
    assert.equal(sent('status').length, 1); // it spoke: asked at once
    assert.deepEqual(channels[0].said, []);
    await pass(2000);
    await run();
    assert.equal(state(), 'list');
    const mark = hash(submitted[0].pick);
    assert.deepEqual(channels[0].said, [mark]);
    assert.equal(sent('forget').length, 1); // the pick is over, and a page that loads only now still hears it
    channels[0].onmessage({ data: 'back' });
    channels[0].onmessage({ data: hash('the pick of another tab') }); // is not answered: two tabs would never stop
    assert.deepEqual(channels[0].said, [mark, mark]);
});

test('nothing is said for a pick without files, nor after the pane is left or a new pick begun', async () => {
    answers.status = [reply(200, { state: 'failed', reason: 'too_many', count: 26 })];
    await go();
    assert.deepEqual(channels[0].said, []);
    ready({});
    answers.import = [reply(422, { reason: 'fetch_failed' })];
    await go();
    assert.equal(channels[1].said.length, 1);
    press('more');
    assert.equal(channels[1].closed, true);
    channels[2].onmessage({ data: 'back' });
    assert.deepEqual(channels[2].said, []);
    pane.destroy();
    assert.ok(channels.every((c) => c.closed));
});

test('the files listed for a pane left meanwhile are not confirmed', async () => {
    let late;
    ready({});
    answers.files = [() => new Promise((res) => { late = () => res(files({})); })];
    await go();
    pane.destroy();
    late();
    await run();
    assert.deepEqual(channels[0].said, []);
});

test('a hash that is ready only after a new pick began is not said, nor one the browser cannot make', async () => {
    const { subtle } = crypto;
    let late;
    const give = (value) => Object.defineProperty(crypto, 'subtle', { value, configurable: true });
    try {
        give({ digest: () => new Promise((res) => { late = () => res(new ArrayBuffer(32)); }) });
        ready({});
        answers.import = [reply(422, { reason: 'fetch_failed' })];
        await go();
        press('more');
        late();
        await run();
        assert.deepEqual(channels.map((c) => c.said), [[], []]);
        give(undefined); // plain http
        await go();
        assert.equal(state(), 'list');
        assert.ok(channels.every((c) => c.said.length === 0));
    } finally {
        delete crypto.subtle;
    }
    assert.equal(crypto.subtle, subtle);
});

test('a page that is left closes the channel, the list of files on screen or not', async () => {
    ready({});
    answers.import = [ok()];
    await go();
    assert.equal(channels[0].closed, false);
    window.dispatchEvent(new window.Event('pagehide'));
    assert.equal(channels[0].closed, true);
});

test('the word of the return page is heard while this tab is hidden behind it', async () => {
    answers.status = [reply(200, { state: 'waiting' })];
    press('start');
    Object.defineProperty(document, 'hidden', { value: true, configurable: true });
    document.dispatchEvent(new window.Event('visibilitychange'));
    await run();
    assert.equal(sent('status').length, 0);
    channels[0].onmessage({ data: 'back' });
    await run();
    delete document.hidden;
    assert.equal(sent('status').length, 1);
});

test('the return page closes on the hash of its own pick alone, and a page without files never', () => {
    const script = readFileSync(new URL('../../app/Modules/Admin/resources/views/drive-return.blade.php', import.meta.url), 'utf8').match(/<script>([\s\S]*?)<\/script>/)[1];
    const mine = hash('my pick');
    for (const [pick, closes] of [[mine, 1], ['', 0]]) {
        const js = script.replace(/\{\{ \$received[^}]*\}\}/, pick ? '?done=1' : '').replace('{{ $pick }}', pick);
        assert.ok(!js.includes('{{'));
        let closed = 0;
        const button = new window.EventTarget();
        channels.length = 0;
        new Function('window', 'document', 'history', 'location', 'BroadcastChannel', js)(
            { BroadcastChannel: window.BroadcastChannel, close: () => { closed++; } }, { getElementById: () => button }, { replaceState() {} }, { pathname: '/r' }, window.BroadcastChannel,
        );
        assert.deepEqual(channels[0].said, ['back']);
        for (const data of ['back', hash('another pick'), '', undefined, null]) channels[0].onmessage?.({ data });
        assert.equal(closed, 0);
        channels[0].onmessage?.({ data: mine });
        assert.equal(closed, closes);
        button.dispatchEvent(new window.Event('click'));
        assert.equal(closed, closes + 1);
    }
});

// ── the tile and the pane's island in app.js ─────────────────────────────────

/** An Alpine part as it runs inside the picker: `shut` comes from the picker root and is watched. */
function island(name, $el) {
    const watchers = [];
    let shut = false;
    const self = parts[name]();
    self.$el = $el;
    self.$watch = (key, fn) => { assert.equal(key, 'shut'); watchers.push(fn); };
    islands.push(self);
    Object.defineProperty(self, 'shut', { get: () => shut, set: (v) => { shut = v; watchers.forEach((fn) => fn(v)); } });

    return self;
}

/** The tile in an open picker, before the server has answered: the pane is not drawn yet. */
function tile() {
    document.body.innerHTML = '<div data-picker-root><button></button></div>';
    const self = island('pickerDriveTile', document.querySelector('button'));
    self.init();

    return self;
}

/** The server's answer to the tile: the action ends, with the pane drawn or not. */
const hooks = [];
window.Livewire.interceptAction = (fn) => hooks.push(fn);
const redirects = [];
window.Livewire.interceptRequest = (fn) => fn({ onRedirect: (cb) => redirects.push(cb) });
/** The name a window has after an admin page started in it. */
const namesLeft = ['pb-frame-a', WINDOW_NAME].map((name) => {
    hooks.length = 0;
    redirects.length = 0;
    window.name = name;
    document.dispatchEvent(new window.Event('livewire:init'));

    return window.name;
});
function action(over = {}) {
    const ends = [];
    hooks.forEach((fn) => fn({ action: { name: 'openPickerSource', params: ['gdrive'], isCancelled: () => false, ...over }, onFinish: (cb) => ends.push(cb) }));

    return (drawn) => {
        if (drawn) {
            document.querySelector('[data-picker-root]').innerHTML = source;
            Object.assign(document.querySelector('[data-picker-gdrive]').dataset, el.dataset);
        }
        ends.forEach((cb) => cb());
    };
}
const settled = async () => { for (let i = 0; i < 3; i++) await flush(); };

test('a pane whose file does not load closes the window', async () => {
    popup = fresh();
    const end = action();
    tile().open();
    end(true);
    offline = 1;
    const pane = document.querySelector('[data-picker-gdrive]');
    pane.dataset.unloaded = 'Tải lại trang';
    await assert.rejects(island('pickerGdrive', pane).init(), /offline/);
    assert.equal(pane.querySelector('[role="alert"]').textContent, 'Tải lại trang');
    assert.equal(pane.querySelector('button'), null);
    offline = 0;
    assert.equal(popup.closed, true);
});

test('an answer that sends the page elsewhere closes the window; one the person closed does not hold the tile', () => {
    popup = fresh();
    const button = tile();
    button.open();
    redirects.forEach((cb) => cb());
    assert.equal(popup.closed, true);
    popup = fresh();
    button.open();
    popup.close();
    popup = fresh();
    button.open();
    assert.equal(opened.length, 3);
    button.shut = true;
});

test('a tile still busy with the press before opens no second window', () => {
    popup = fresh();
    const button = tile();
    button.open();
    button.$el.setAttribute('aria-busy', 'true');
    redirects.forEach((cb) => cb()); // the answer sends the page elsewhere, and the person stays
    button.open();
    assert.equal(opened.length, 1);
    button.$el.removeAttribute('aria-busy');
    button.open();
    assert.equal(opened.length, 2);
    button.shut = true;
});

test('on the library page, which has no dialog to shut, the tile opens the window all the same', () => {
    document.body.innerHTML = '<div><button></button></div>';
    popup = fresh();
    const self = island('pickerDriveTile', document.querySelector('button'));
    self.$watch = () => assert.fail('there is no `shut` to watch');
    self.init();
    self.open();
    assert.equal(opened.length, 1);
    window.dispatchEvent(new window.Event('pagehide'));
});

test('a press on the tile opens one window in the click itself, and the pane takes it over', async () => {
    popup = fresh();
    const button = tile();
    const end = action();
    button.open();
    assert.deepEqual(opened, [['', WINDOW_NAME, FEATURES]]);
    button.open();
    action({ isCancelled: () => true })(false); // the second click, dropped by the page's own guard
    assert.equal(opened.length, 1);
    assert.equal(popup.closed, false);
    end(true);
    const self = island('pickerGdrive', document.querySelector('[data-picker-gdrive]'));
    await self.init();
    await settled();
    assert.equal(opened.length, 1);
    assert.equal(submitted.length, 1);
    assert.equal(document.querySelector('[data-gd-state="wait"]').hidden, false);
    self.destroy();
    assert.equal(popup.closed, false); // it is on Google's page: «Hủy» and leaving end the pick, as before

    // the pane drawn again with no press before it waits for its button
    const again = island('pickerGdrive', document.querySelector('[data-picker-gdrive]'));
    await again.init();
    await settled();
    assert.equal(submitted.length, 1);
    assert.equal(document.querySelector('[data-gd-state="start"]').hidden, false);
    again.destroy();
});

test('a pane the server does not open closes the window, and the tile can be pressed again', () => {
    for (const answer of [fresh(), null, fresh()]) {
        popup = answer;
        const button = tile();
        const end = action();
        button.open();
        end(false);
        assert.ok(answer === null || answer.closed);
    }
    assert.equal(opened.length, 3);
    const end = action({ params: ['device'] });
    popup = fresh();
    const button = tile();
    button.open();
    end(false);
    assert.equal(popup.closed, false); // another source's answer says nothing of it
    button.shut = true;
});

test('a page that runs in the window of an earlier pick has given its name up, and another window keeps its own', () => {
    assert.deepEqual(namesLeft, ['pb-frame-a', '']);
});

test('a picker closed or a page left before the pane is there closes the window', async () => {
    const leave = [(s) => { s.shut = true; }, () => document.dispatchEvent(new window.Event('livewire:navigating')), () => window.dispatchEvent(new window.Event('pagehide'))];
    for (const go of leave) {
        popup = fresh();
        const button = tile();
        button.open();
        go(button);
        assert.equal(popup.closed, true);
    }
    for (const go of [leave[0], leave[1], (s) => s.destroy()]) { // while the pane's file is on its way
        popup = fresh();
        const end = action();
        tile().open();
        end(true);
        const self = island('pickerGdrive', document.querySelector('[data-picker-gdrive]'));
        const loading = self.init();
        go(self);
        assert.equal(popup.closed, true);
        await loading;
        assert.equal(submitted.length, 0);
    }
});
