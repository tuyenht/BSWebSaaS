// The picker's «Google Drive» pane: resources/js/media-picker-gdrive.js on the pane's own Blade markup:
// `node --test tests/js/media-picker-gdrive.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { beforeEach, afterEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/media-picker-gdrive-pane.blade.php', import.meta.url), 'utf8')
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/@php[\s\S]*?@endphp/g, '')
    .replace(/@foreach \((\[[^\]]*\]) as [^)]*\)[\s\S]*?@endforeach/, (_, map) =>
        [...map.matchAll(/'(\w+)' =>/g)].map((m) => `<template data-icon="${m[1]}"><svg></svg></template>`).join(''))
    .replace(/\{\{[\s\S]*?\}\}/g, '')
    .replace(/<x-bs-admin::icon[^>]*\/>/g, '<svg></svg>');

const { window } = new JSDOM('<!doctype html><html lang="vi"><head><meta name="csrf-token" content="tok"></head><body></body></html>', { url: 'https://a.test/admin', pretendToBeVisual: true });
const { document } = window;
Object.assign(globalThis, { window, document });

const channels = [];
window.BroadcastChannel = class {
    constructor(name) { this.name = name; this.closed = false; channels.push(this); }
    close() { this.closed = true; }
};

const { createPickerGdrive, pickCode } = await import('../../resources/js/media-picker-gdrive.js');

const msgs = { unsupported_type: 'sai loại', too_large: 'nặng :size', unexpected: 'lỗi', no_download: 'không tải được', not_found: 'mất', fetch_failed: 'chưa lấy', pick_expired: 'hết hạn', busy: 'bận', stopped: 'tải lại trang' };
const labels = { blocked: 'bị chặn', cancelled: 'đã đóng', expired: 'hết lượt', tooMany: 'quá 20, bạn chọn :count', organisation: 'tổ chức', silent: 'chưa trả lời', stopped: 'tải lại trang', notStarted: 'chờ một phút', waitHint: 'không thấy cửa sổ?', reopened: 'ở cửa sổ vừa mở', start: 'Chọn', retry: 'Thử lại', retryFile: 'Thử lại :name', headRun: 'Đang đưa :n · :ok', headDone: 'Đã thêm :ok trên :n.', waiting: 'Đang chờ', running: 'Đang đưa vào', done: 'Xong', failed: 'Chưa thêm được', meta: ':size · đã vào', metaNoSize: 'đã vào', nth: 'Tệp số :n' };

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
const flush = async () => { for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r)); };
const pass = async (ms) => { mock.timers.tick(ms); await flush(); mock.timers.tick(0); await flush(); };
const run = async (times = 6) => { for (let i = 0; i < times; i++) await pass(0); };

beforeEach(() => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    calls = []; submitted = []; opened = []; events = []; answers = {}; channels.length = 0;
    popup = { opener: 'us' };
    document.body.innerHTML = source;
    el = document.querySelector('[data-picker-gdrive]');
    Object.assign(el.dataset, { startUrl: '/sources/drive', statusUrl: '/sources/status', filesUrl: '/sources/files', importUrl: '/sources/import', forgetUrl: '/sources/forget', msgs: JSON.stringify(msgs), labels: JSON.stringify(labels) });
    pane = createPickerGdrive(el);
});
afterEach(() => { pane.destroy(); mock.timers.reset(); });

const files = (...list) => reply(200, { files: list.map((f, index) => ({ index, name: `ảnh ${index + 1}.jpg`, size: 2097152, mime: 'image/jpeg', ...f })) });
const ready = (...list) => { answers.status = [reply(200, { state: 'ready', count: list.length })]; answers.files = [files(...list)]; };
const ok = () => reply(200, { ulid: '01J' });
const go = async () => { press('start'); await pass(2000); await run(); };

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
