// The picker's «Chụp ảnh» pane: resources/js/media-picker-camera.js and the `pickerCamera` island of
// resources/js/app.js, on the pane's own Blade markup: `node --test tests/js/media-picker-camera.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { register } from 'node:module';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

// app.js pulls every admin part in; here only the camera module is real, the others are nothing
const loaded = new SharedArrayBuffer(1); // read by the loader, which runs beside the tests: 1 = the uploader is not served
const notServed = new Uint8Array(loaded);
register(
    'data:text/javascript,' +
        encodeURIComponent(`let notServed;
        export function initialize(loaded) { notServed = new Uint8Array(loaded); }
        export async function resolve(spec, ctx, next) {
            if (ctx.parentURL?.endsWith('/resources/js/app.js') && spec === './media-picker-uploader.js') {
                if (notServed[0]) throw new Error('not served');
                return { url: 'data:text/javascript,export const createPickerUploader = (el) => globalThis.uploader(el);', shortCircuit: true };
            }
            return ctx.parentURL?.endsWith('/resources/js/app.js') && spec !== './media-picker-camera.js'
                ? { url: 'data:text/javascript,', shortCircuit: true } : next(spec, ctx);
        }`),
    { data: loaded },
);

const blade = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/media-picker-camera-pane.blade.php', import.meta.url), 'utf8')
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/\{\{[\s\S]*?\}\}/g, '')
    .replace(/<x-bs-admin::icon[^>]*\/>/g, '')
    .replace(/<(\/?)x-bs-admin::button/g, '<$1button');

const { window } = new JSDOM('<!doctype html><body></body>', { url: 'https://a.test/admin', pretendToBeVisual: true });
const { document } = window;
Object.assign(globalThis, { window, document, Element: window.Element, HTMLElement: window.HTMLElement, localStorage: window.localStorage });
window.HTMLMediaElement.prototype.play = async () => {};
Object.defineProperty(window.HTMLVideoElement.prototype, 'videoWidth', { value: 640 });
Object.defineProperty(window.HTMLVideoElement.prototype, 'videoHeight', { value: 480 });
window.HTMLCanvasElement.prototype.getContext = () => ({ drawImage() {} });
window.HTMLCanvasElement.prototype.toDataURL = () => 'data:image/jpeg;base64,AAEC';

const urls = new Set(); // object URLs not revoked yet
let made = 0;
URL.createObjectURL = () => { const u = `blob:${++made}`; urls.add(u); return u; };
URL.revokeObjectURL = (u) => urls.delete(u);

const { createPickerCamera } = await import('../../resources/js/media-picker-camera.js');

const parts = {};
window.Alpine = { data: (name, make) => { parts[name] = make; }, store: () => ({ retryPending() {} }), magic() {}, directive() {} };
await import('../../resources/js/app.js');
document.dispatchEvent(new window.Event('alpine:init'));

const tick = async () => { for (let i = 0; i < 4; i++) { await new Promise((r) => setTimeout(r, 0)); } };
const refuse = (name) => async () => { throw new window.DOMException('x', name); };

/** A device whose camera gives a new stream per request; `tracks` holds every track ever given. */
function device(getUserMedia) {
    const tracks = [];
    const stream = () => {
        const t = { readyState: 'live', stop() { this.readyState = 'ended'; } };
        tracks.push(t);

        return { getTracks: () => [t] };
    };
    const media = {
        getUserMedia: getUserMedia ? () => getUserMedia(stream) : async () => stream(),
        enumerateDevices: async () => [{ kind: 'videoinput' }, { kind: 'videoinput' }],
    };
    Object.defineProperty(globalThis, 'navigator', { value: { mediaDevices: media }, configurable: true });

    return { tracks, media, live: () => tracks.filter((t) => t.readyState === 'live').length };
}

function pane() {
    document.body.innerHTML = blade;
    const el = document.querySelector('[data-picker-camera]');

    return {
        el,
        at: (name) => el.querySelector(`[data-cam-${name}]`),
        press: (name) => el.querySelector(`[data-cam-${name}]`).click(),
        state: () => [...el.querySelectorAll('[data-cam-state]')].filter((s) => !s.hidden).map((s) => s.dataset.camState).join(),
    };
}

function setup(getUserMedia, handOff = async () => true) {
    const d = device(getUserMedia);
    const p = pane();
    const handed = [];
    const cam = createPickerCamera(p.el, (files) => { handed.push(...files); return handOff(files); });

    return { d, ...p, handed, cam };
}

// ── the camera module ─────────────────────────────────────────────────────────

test('overlapping start calls leave one live track and stop the overtaken stream', async () => {
    const answers = [];
    const { d, at, press, cam } = setup((stream) => new Promise((res) => answers.push(() => res(stream()))));
    at('switch').disabled = false; // an enabled button racing the pending start
    press('switch');
    answers.forEach((a) => a());
    await tick();
    assert.equal(d.tracks.length, 2);
    assert.equal(d.live(), 1);
    assert.equal(d.tracks[0].readyState, 'ended');
    cam.destroy();
    assert.equal(d.live(), 0);
});

test('destroy ends a stream that arrives after it', async () => {
    let answer;
    const { d, cam } = setup((stream) => new Promise((res) => { answer = () => res(stream()); }));
    cam.destroy();
    answer();
    await tick();
    assert.deepEqual(d.tracks.map((t) => t.readyState), ['ended']);
});

test('«Đổi camera» is off while a camera is starting, on once it runs', async () => {
    const answers = [];
    const { at, press, cam } = setup((stream) => new Promise((res) => answers.push(() => res(stream()))));
    at('switch').disabled = false;
    press('switch');
    assert.equal(at('switch').disabled, true);
    answers.forEach((a) => a());
    await tick();
    assert.equal(at('switch').disabled, false);
    press('switch');
    assert.equal(at('switch').disabled, true);
    cam.destroy();
});

test('a shot turns the camera off and is shown; «Chụp lại» drops it and opens the camera again', async () => {
    const before = urls.size;
    const { d, at, press, state, handed, cam } = setup();
    press('shoot');
    assert.equal(state(), 'live'); // still opening: nothing to take
    await tick();
    at('shoot').focus();
    press('shoot');
    assert.equal(state(), 'shot');
    assert.equal(d.live(), 0);
    assert.ok(urls.has(at('photo').getAttribute('src')));
    assert.equal(document.activeElement, at('use')); // the keyboard goes on from the new state

    press('retake');
    assert.equal(state(), 'live');
    assert.equal(urls.size, before);
    assert.equal(at('photo').hasAttribute('src'), false);
    assert.equal(document.activeElement, at('shoot'));
    await tick();
    assert.equal(d.live(), 1);
    assert.equal(handed.length, 0);
    cam.destroy();
    assert.equal(d.live(), 0);
});

test('leaving from the photo just taken keeps neither its object URL nor the camera', async () => {
    const before = urls.size;
    const { d, press, cam } = setup();
    await tick();
    press('shoot');
    assert.equal(urls.size, before + 1);
    cam.destroy();
    assert.equal(urls.size, before);
    assert.equal(d.live(), 0);
});

test('a failed hand-off keeps the photo to be used again; a used one joins «Ảnh đã chụp» until the next page', async () => {
    let ok = false;
    const { press, at, state, handed, cam } = setup(undefined, async () => ok);
    await tick();
    press('shoot');
    press('use');
    press('use'); // a second press while the first is on its way
    assert.equal(handed.length, 1);
    assert.equal(at('retake').disabled, true);
    await tick();
    assert.equal(state(), 'shot');
    assert.equal(at('use').disabled, false);
    assert.equal(at('send-err').hidden, false); // one alert above the buttons, the photo still shown
    assert.equal(at('send-err').getAttribute('role'), 'alert');
    assert.ok(at('photo').getAttribute('src'));
    assert.equal(document.activeElement, at('use'));

    ok = true;
    press('use');
    await tick();
    assert.equal(handed.length, 2);
    assert.equal(handed[1], handed[0]);
    assert.equal(handed[0].type, 'image/jpeg');
    assert.equal(at('send-err').hidden, true); // cleared on the retry
    cam.destroy();

    const again = setup();
    assert.equal(again.at('shots').hidden, false);
    assert.equal(again.at('row').querySelectorAll('img').length, 1);
    await tick();
    again.press('add'); // «Chụp thêm ảnh» takes one like the shutter
    assert.equal(again.state(), 'shot');
    again.cam.destroy();
    document.dispatchEvent(new window.Event('livewire:navigating'));
    assert.equal(urls.size, 0);

    const next = setup();
    assert.equal(next.at('shots').hidden, true);
    next.cam.destroy();
});

test('a blocked camera says so and «Thử lại» opens it once allowed; no camera is its own state', async () => {
    let allowed = false;
    const { d, at, press, state, cam } = setup(async (stream) => (allowed ? stream() : refuse('NotAllowedError')()));
    await tick();
    assert.equal(state(), 'denied');
    at('retry').focus();
    press('retry');
    await tick();
    assert.equal(state(), 'denied');
    assert.equal(document.activeElement, at('retry'));
    allowed = true;
    press('retry');
    await tick();
    assert.equal(state(), 'live');
    assert.equal(d.live(), 1);
    cam.destroy();

    const none = setup(refuse('NotFoundError'));
    await tick();
    assert.equal(none.state(), 'none');
    none.cam.destroy();

    Object.defineProperty(globalThis, 'navigator', { value: {}, configurable: true }); // not a secure page
    const p = pane();
    const bare = createPickerCamera(p.el, async () => true);
    assert.equal(p.state(), 'denied');
    bare.destroy();
});

test('a camera held by another app has its own words; «Thử lại» opens it once it is free', async () => {
    for (const name of ['NotReadableError', 'TrackStartError']) {
        let free = false;
        const { d, el, press, state, cam } = setup(async (stream) => (free ? stream() : refuse(name)()));
        await tick();
        assert.equal(state(), 'busy', name);
        assert.ok(!el.querySelector('[data-cam-state="busy"]').textContent.includes('ổ khóa'));
        const retry = el.querySelector('[data-cam-state="busy"] [data-cam-retry]');
        retry.focus();
        retry.click();
        await tick();
        assert.equal(state(), 'busy');
        assert.equal(document.activeElement, retry);
        free = true;
        retry.click();
        await tick();
        assert.equal(state(), 'live');
        assert.equal(d.live(), 1);
        cam.destroy();
    }
    // allowed in between, but another app holds it by then: the focus goes to the shown card's own button
    let name = 'NotAllowedError';
    const turned = setup(async () => refuse(name)());
    await tick();
    assert.equal(turned.state(), 'denied');
    const retryOf = (state) => turned.el.querySelector(`[data-cam-state="${state}"] [data-cam-retry]`);
    retryOf('denied').focus();
    name = 'NotReadableError';
    retryOf('denied').click();
    await tick();
    assert.equal(turned.state(), 'busy');
    assert.ok(document.activeElement === retryOf('busy'));
    turned.cam.destroy();

    const other = setup(refuse('SecurityError')); // anything else is still the permission card
    await tick();
    assert.equal(other.state(), 'denied');
    other.cam.destroy();
});

test('the keyboard is on the shutter after the locked screen, unless it already has a place', async () => {
    const { at, cam } = setup();
    const cover = async (on) => { document.documentElement.toggleAttribute('data-bs-covered', on); await tick(); };
    await tick();
    const other = document.body.appendChild(document.createElement('input'));
    at('switch').focus();
    await cover(true);
    other.focus(); // the locked screen takes it, and cannot give it back to a button that is off
    other.blur();
    await cover(false);
    assert.ok(document.activeElement === at('shoot'));

    await cover(true);
    other.focus();
    await cover(false);
    assert.ok(document.activeElement === other);
    cam.destroy();
});

test('the camera is off while the locked screen covers the page and comes back with it', async () => {
    const { d, press, state, cam } = setup();
    const cover = async (on) => { document.documentElement.toggleAttribute('data-bs-covered', on); await tick(); };
    await tick();
    assert.equal(d.live(), 1);
    await cover(true);
    assert.equal(d.live(), 0);
    await cover(false);
    assert.equal(d.live(), 1);
    assert.equal(d.tracks.length, 2);

    press('shoot'); // a photo waiting to be used: nothing to turn off, and nothing to open afterwards
    await cover(true);
    await cover(false);
    assert.equal(state(), 'shot');
    assert.equal(d.live(), 0);

    await cover(true);
    press('retake'); // asked for under the cover: waits for the page
    await tick();
    assert.equal(d.live(), 0);
    await cover(false);
    assert.equal(d.live(), 1);
    cam.destroy();
    const asked = d.tracks.length;
    await cover(true);
    await cover(false);
    assert.equal(d.live(), 0);
    assert.equal(d.tracks.length, asked); // not even asked for again
});

test('the camera is off in a tab nobody looks at and behind the «session ended» dialog, and comes back after', async () => {
    const { d, state, cam } = setup();
    const ended = async (on) => { document.documentElement.toggleAttribute('data-bs-session-ended', on); await tick(); };
    const hidden = async (on) => {
        Object.defineProperty(document, 'hidden', { value: on, configurable: true });
        document.dispatchEvent(new window.Event('visibilitychange'));
        await tick();
    };
    await tick();
    for (const away of [hidden, ended]) {
        assert.equal(d.live(), 1);
        await away(true);
        assert.equal(d.live(), 0);
        await away(false);
        assert.equal(d.live(), 1);
        assert.equal(state(), 'live');
    }

    await hidden(true); // both at once: the camera waits for the last of them
    await ended(true);
    await hidden(false);
    assert.equal(d.live(), 0);
    await ended(false);
    assert.equal(d.live(), 1);

    cam.destroy();
    const asked = d.tracks.length;
    await hidden(true);
    await hidden(false);
    assert.equal(d.live(), 0);
    assert.equal(d.tracks.length, asked); // not even asked for again
});

// ── the island in app.js ──────────────────────────────────────────────────────

/** The island as Alpine runs it inside the picker: `shut` comes from the picker root and is watched. */
function island(openPickerSource = async () => {}) {
    const p = pane();
    p.el.parentElement.setAttribute('data-picker-root', '');
    const watchers = [];
    let shut = false;
    const self = parts.pickerCamera();
    self.$el = p.el;
    self.$wire = { openPickerSource, $el: document.body };
    self.$watch = (key, fn) => { assert.equal(key, 'shut'); watchers.push(fn); };
    Object.defineProperty(self, 'shut', { get: () => shut, set: (v) => { shut = v; watchers.forEach((fn) => fn(v)); } });

    return { ...p, self };
}

test('closing the picker turns the camera off', async () => {
    const d = device();
    const { self } = island();
    await self.init();
    await tick();
    assert.equal(d.live(), 1);
    self.shut = true;
    assert.equal(d.live(), 0);
    self.destroy();
});

test('the library page has no picker around the pane: the camera opens there, and goes off when the pane leaves', async () => {
    const d = device();
    const p = pane();
    document.body.removeAttribute('data-picker-root');
    const self = parts.pickerCamera();
    self.$el = p.el;
    self.$watch = (key) => assert.fail(`nothing on this page has «${key}» to watch`);
    await self.init();
    await tick();
    assert.equal(p.state(), 'live');
    assert.equal(d.live(), 1);
    self.destroy();
    assert.equal(d.live(), 0);
});

test('leaving the page turns the camera off', async () => {
    const d = device();
    const { self } = island();
    await self.init();
    await tick();
    assert.equal(d.live(), 1);
    document.dispatchEvent(new window.Event('livewire:navigating'));
    assert.equal(d.live(), 0);
    self.destroy();
});

test('a picker closed, or a page left, while the camera module is loading never turns the camera on', async () => {
    for (const leave of [(s) => { s.shut = true; }, () => document.dispatchEvent(new window.Event('livewire:navigating'))]) {
        const d = device();
        const { self } = island();
        const loading = self.init();
        leave(self);
        await loading;
        await tick();
        assert.equal(d.live(), 0);
        assert.equal(d.tracks.length, 0);
        self.destroy();
    }
});

test('«Dùng ảnh này» adds the photo to files still waiting; when the uploader does not open only that photo leaves', async () => {
    device();
    let open;
    const asked = [];
    const { self, press, state } = island((source) => { asked.push(source); return new Promise((res, rej) => { open = { res, rej }; }); });
    await self.init();
    await tick();
    const other = new File(['x'], 'khac.jpg', { type: 'image/jpeg' });
    window.__pendingPickerFiles = [other];
    press('shoot');
    press('use');
    assert.deepEqual(asked, ['device']);
    assert.equal(window.__pendingPickerFiles.length, 2);
    assert.equal(window.__pendingPickerFiles[0], other);
    open.rej(new Error('offline'));
    await tick();
    assert.deepEqual(window.__pendingPickerFiles, [other]);
    assert.equal(state(), 'shot');

    window.__pendingPickerFiles = null;
    press('use');
    open.rej(new Error('offline'));
    await tick();
    assert.equal(window.__pendingPickerFiles, null);
    self.destroy();
});

test('a drop whose uploader does not open takes back only its own files', async () => {
    const other = new File(['x'], 'khac.jpg', { type: 'image/jpeg' });
    const dropped = new File(['y'], 'tha.jpg', { type: 'image/jpeg' });
    const self = parts.pickerQuickUpload();
    let fail;
    self.$wire = { openPickerSource: () => new Promise((_, rej) => { fail = rej; }), $el: document.body };
    const files = [dropped];
    self.onDrop({ dataTransfer: { files } });
    files.length = 0; // the drop's own list is emptied once the event is over
    assert.deepEqual(window.__pendingPickerFiles, [dropped]);
    window.bsStagePickerFiles([other], 'image/');
    fail(new Error('offline'));
    await tick();
    assert.deepEqual(window.__pendingPickerFiles, [other]);
    window.__pendingPickerFiles = null;
});

test('an answer that draws no uploader (the storage is full) leaves no file behind, and the photo stays to be used again', async () => {
    device();
    let draw = () => {};
    const { self, press, state } = island(async () => draw());
    await self.init();
    await tick();
    press('shoot');
    press('use');
    await tick();
    assert.equal(window.__pendingPickerFiles, null);
    assert.equal(state(), 'shot');

    draw = () => { document.body.insertAdjacentHTML('beforeend', '<div data-picker-uploader></div>'); };
    press('use');
    await tick();
    assert.equal(window.__pendingPickerFiles.length, 1); // the uploader drawn collects it
    self.destroy();
    window.__pendingPickerFiles = null;
});

test('a page left before the answer, or a dropped file refused, leaves no file for the next uploader to send', async () => {
    const [photo, text] = [new File(['x'], 'anh.jpg', { type: 'image/jpeg' }), new File(['y'], 'ghi.txt', { type: 'text/plain' })];
    const page = document.createElement('div');
    page.innerHTML = '<div data-picker-uploader></div>'; // the late answer is drawn into the page that was left
    const wire = { $el: page, openPickerSource: async () => {} };
    const self = parts.pickerQuickUpload();
    self.$wire = wire;
    self.onDrop({ dataTransfer: { files: [photo] } });
    await tick();
    assert.equal(window.__pendingPickerFiles, null);
    assert.equal(await window.bsOpenPickerFiles(wire, [photo], async () => {}), false);
    assert.equal(window.__pendingPickerFiles, null);

    document.body.replaceChildren(page);
    const asPane = wire.openPickerSource;
    wire.openPickerSource = () => assert.fail('opened by the call given, not the picker’s own');
    const dropped = { 0: photo, 1: text, length: 2 }; // a drop's own list: no array, and emptied after the event
    const opens = window.bsOpenPickerFiles(wire, dropped, async () => {}, 'image/');
    dropped.length = 0;
    assert.equal(await opens, true);
    wire.openPickerSource = asPane;
    assert.deepEqual(window.__pendingPickerFiles, [photo]); // the uploader drawn collects it
    window.__pendingPickerFiles = null;
    page.innerHTML = ''; // the storage is full, or the cover may not be changed
    assert.equal(await window.bsOpenPickerFiles(wire, [photo], async () => false), false);
    assert.equal(window.__pendingPickerFiles, null);
    const refused = window.bsOpenPickerFiles(wire, Object.assign(Object.create(window.FileList.prototype, { length: { value: 1 } }), { 0: photo }), async () => false);
    assert.equal(await refused, false);
    assert.equal(window.__pendingPickerFiles, null);
    let asked = 0;
    assert.equal(await window.bsOpenPickerFiles(wire, [text], async () => { asked++; }, 'image/'), false);
    assert.equal(asked, 0);
});

test('a second drop while the uploader is on its way joins the first; leaving the page drops both at once', async () => {
    const [one, two] = ['mot.jpg', 'hai.jpg'].map((name) => new File(['x'], name, { type: 'image/jpeg' }));
    document.body.innerHTML = '<div data-picker-uploader></div>';
    const answers = [];
    const open = () => new Promise((done) => { answers.push(done); });
    const drop = (file) => window.bsOpenPickerFiles({ $el: document.body }, [file], open);
    const both = [drop(one), drop(two)];
    assert.equal(answers.length, 1); // a second call would draw the uploader anew
    assert.deepEqual(window.__pendingPickerFiles, [one, two]);
    answers[0]();
    assert.deepEqual(await Promise.all(both), [true, true]);
    window.__pendingPickerFiles = null; // collected
    await tick();

    drop(one);
    assert.equal(answers.length, 2); // the first call is over
    const other = document.createElement('div');
    window.bsOpenPickerFiles({ $el: other }, [two], async () => {}); // another part of the page has its own call
    assert.equal(window.__pendingPickerFiles.length, 2);
    await tick();
    assert.deepEqual(window.__pendingPickerFiles, [one]);
    let paneAsked = 0;
    const self = parts.pickerQuickUpload(); // so has the picker itself, which may be closed while it waits
    self.$wire = { $el: document.body, openPickerSource: () => { paneAsked++; return new Promise(() => {}); } };
    self.onDrop({ dataTransfer: { files: [two] } });
    assert.equal(paneAsked, 1);
    drop(two);
    assert.equal(answers.length, 3);
    answers.pop();
    document.dispatchEvent(new window.Event('livewire:navigating'));
    assert.equal(window.__pendingPickerFiles, null); // before the answer: the next page's uploader may open first
    drop(two);
    assert.equal(answers.length, 3);
    answers[1]();
    await tick();
    drop(one);
    assert.equal(answers.length, 3); // the late answer of the page left ends nothing here
    answers[2]();
    await tick();
    window.__pendingPickerFiles = null;
});

let current = null; // the pane on screen: Alpine ends it when the next one takes its place
/** A page whose uploaders note the files they take; `close` hides the picker on screen, as its ✕ does. */
function hosts() {
    const took = [];
    const shut = new Map();
    window.Alpine.$data = (el) => ({ shut: shut.get(el) === 'now' });
    globalThis.uploader = (el) => {
        const collect = () => {
            const mine = window.__pendingPickerFiles ?? [];
            window.__pendingPickerFiles = null;
            if (mine.length) took.push([el.id, ...mine.map((f) => f.name)]);
        };
        collect();

        return { collect, destroy() {} };
    };
    const watchers = new Map();
    const draw = (id) => {
        current?.destroy();
        document.body.innerHTML = `<div data-picker-root><div id="${id}" data-picker-uploader></div></div>`;
        const pane = parts.pickerUploader();
        current = pane;
        pane.$el = document.getElementById(id);
        Object.defineProperty(pane, 'shut', { get: () => shut.has(pane.$el) });
        pane.$watch = (key, fn) => { assert.equal(key, 'shut'); watchers.set(pane.$el, fn); };

        return { pane, loaded: pane.init() };
    };

    const close = (when = 'now') => {
        const pane = document.querySelector('[data-picker-uploader]');
        shut.set(pane, when);
        watchers.get(pane)(true);
    };

    return { took, draw, close };
}

test('a picker closed while it waited takes nothing: the files dropped on the page go to the picker they open', async () => {
    const [a, b, c] = ['a.jpg', 'b.jpg', 'c.jpg'].map((name) => new File(['x'], name, { type: 'image/jpeg' }));
    const answers = [];
    const call = () => new Promise((done) => { answers.push(done); });
    const wire = { $el: document.body, openPickerSource: call };
    const quick = parts.pickerQuickUpload();
    quick.$wire = wire;
    const { took, draw, close } = hosts();

    quick.onDrop({ dataTransfer: { files: [a] } });
    const opens = [b, c].map((f) => window.bsOpenPickerFiles(wire, [f], call)); // the picker was closed just before
    assert.equal(answers.length, 2);
    const first = draw('first');
    close();
    answers[0]();
    await first.loaded;
    await tick();
    assert.deepEqual([took, window.__pendingPickerFiles], [[], [b, c]]);
    const second = draw('second');
    answers[1]();
    await second.loaded;
    assert.deepEqual([await Promise.all(opens), took, window.__pendingPickerFiles], [[true, true], [['second', 'b.jpg', 'c.jpg']], null]);

    // that one is closed too, and the page's next call is refused: it takes nothing unseen
    took.length = answers.length = 0;
    close();
    const refused = window.bsOpenPickerFiles(wire, [b], call);
    answers[0]();
    assert.deepEqual([await refused, took, window.__pendingPickerFiles], [false, [], null]);

    // closed after the answer, while the uploader's code is on its way
    took.length = answers.length = 0;
    quick.onDrop({ dataTransfer: { files: [a] } });
    const third = draw('third');
    answers[0]();
    close('later');
    await third.loaded;
    await tick();
    assert.deepEqual([took, window.__pendingPickerFiles], [[], null]);
    delete window.Alpine.$data;
});

test('a picker closed while the uploader’s code loads leaves nothing for the next picker, even one that opens first', async () => {
    const [a, b] = ['a.jpg', 'b.jpg'].map((name) => new File(['x'], name, { type: 'image/jpeg' }));
    const answers = [];
    const call = () => new Promise((done) => { answers.push(done); });
    const wire = { $el: document.body, openPickerSource: call };
    const { took, draw, close } = hosts();
    window.bsOpenPickerFiles(wire, [a], call);
    const first = draw('first');
    answers[0]();
    await Promise.resolve(); // answered; the code is still on its way
    await Promise.resolve();
    close();
    window.bsOpenPickerFiles(wire, [b], call);
    const second = draw('second');
    answers[1]();
    await Promise.all([first.loaded, second.loaded]);
    await tick();
    assert.deepEqual([answers.length, took, window.__pendingPickerFiles], [2, [['second', 'b.jpg']], null]);
    delete window.Alpine.$data;
});

test('an uploader that does not load leaves the files of a call still on its way to the picker that call opens', async () => {
    const [a, b] = ['a.jpg', 'b.jpg'].map((name) => new File(['x'], name, { type: 'image/jpeg' }));
    const answers = [];
    const call = () => new Promise((done) => { answers.push(done); });
    const wire = { $el: document.body, openPickerSource: call };
    const { took, draw } = hosts();
    window.bsStagePickerFiles([a]);
    window.bsOpenPickerFiles(wire, [b], call);
    notServed[0] = 1;
    await assert.rejects(draw('first').loaded);
    notServed[0] = 0;
    assert.deepEqual(window.__pendingPickerFiles, [b]);
    const second = draw('second');
    answers[0]();
    await second.loaded;
    await tick();
    assert.deepEqual([took, window.__pendingPickerFiles], [[['second', 'b.jpg']], null]);
    delete window.Alpine.$data;
});

test('files whose own call draws nothing new go to the uploader that is on screen already', async () => {
    const [a, b] = ['a.jpg', 'b.jpg'].map((name) => new File(['x'], name, { type: 'image/jpeg' }));
    const answers = [];
    const call = () => new Promise((done) => { answers.push(done); });
    const wire = { $el: document.body, openPickerSource: call };
    const quick = parts.pickerQuickUpload();
    quick.$wire = wire;
    const { took, draw } = hosts();
    const old = draw('zero');
    await old.loaded;
    window.bsOpenPickerFiles(wire, [a], call); // on the library page, its panel opening meanwhile
    const pane = draw('one');
    answers[0]();
    await pane.loaded;
    old.pane.destroy(); // said again once the next one is open: that one still takes files
    quick.onDrop({ dataTransfer: { files: [b] } });
    answers[1]();
    await tick();
    assert.deepEqual([took, window.__pendingPickerFiles], [[['one', 'a.jpg'], ['one', 'b.jpg']], null]);
    delete window.Alpine.$data;
});

test('an uploader left while it loads, or that does not load, leaves no file for the next one to send', async () => {
    const file = (name) => new File(['x'], name, { type: 'image/jpeg' });
    const made = [];
    globalThis.uploader = (el) => { made.push(el); return { destroy() {} }; };
    document.body.removeAttribute('data-picker-root');
    const open = () => {
        document.body.innerHTML = '<div data-picker-uploader></div>';
        const self = parts.pickerUploader();
        self.$el = document.querySelector('[data-picker-uploader]');
        self.$watch = (key) => assert.fail(`nothing on the library page has «${key}» to watch`);

        return { self, loading: self.init() };
    };
    const later = file('sau.jpg');

    window.__pendingPickerFiles = [file('hong.jpg')];
    notServed[0] = 1;
    await assert.rejects(open().loading);
    notServed[0] = 0;
    assert.equal(window.__pendingPickerFiles, null);

    window.__pendingPickerFiles = [file('truoc.jpg')];
    const left = open();
    document.body.innerHTML = '';
    window.bsStagePickerFiles([later], 'image/'); // another hand-off, made meanwhile
    await left.loading;
    assert.deepEqual([made.length, window.__pendingPickerFiles], [0, [later]]);

    const first = open(); // left and opened again before the file is in: the second one collects
    const second = open();
    await first.loading;
    assert.deepEqual(window.__pendingPickerFiles, [later]);
    await second.loading;
    assert.deepEqual(made, [second.self.$el]);
    window.__pendingPickerFiles = null;
});
