// The picker's «Chụp ảnh» pane: resources/js/media-picker-camera.js and the `pickerCamera` island of
// resources/js/app.js, on the pane's own Blade markup: `node --test tests/js/media-picker-camera.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { register } from 'node:module';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

// app.js pulls every admin part in; here only the camera module is real, the others are nothing
const loaded = new SharedArrayBuffer(1); // read by the loader, which runs beside the tests: 1 = the panes' code is not served
const notServed = new Uint8Array(loaded);
register(
    'data:text/javascript,' +
        encodeURIComponent(`let notServed;
        export function initialize(loaded) { notServed = new Uint8Array(loaded); }
        export async function resolve(spec, ctx, next) {
            if (ctx.parentURL?.endsWith('/resources/js/app.js') && spec === './media-picker-camera.js' && notServed[0]) throw new Error('not served');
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

// ── files handed to the uploader ──────────────────────────────────────────────
const jpg = (name) => new File(['x'], name, { type: 'image/jpeg' });

/**
 * A page with its picker, as the server draws it. `took`: what each uploader was given, by its name. `call` waits for
 * `answers[i](draw)`: the i-th request is answered, its pane drawn by `draw`, and what waits for it has run.
 */
function page() {
    const took = [];
    const answers = [];
    globalThis.uploader = (el) => {
        el.made = true;

        return { addFiles: (files) => { if (files.length) took.push([el.id, ...files.map((f) => f.name)]); }, destroy() {} };
    };
    const shut = new WeakSet(); // pickers closed: hidden at once, taken off the page by a later answer
    const rootOf = (el) => el.closest('[data-picker-root]');
    window.Alpine.$data = (el) => ({ shut: shut.has(rootOf(el)) });
    document.body.replaceChildren();
    const el = document.body.appendChild(document.createElement('div'));
    const call = () => new Promise((res, rej) => {
        answers.push(Object.assign(async (draw = () => {}) => { draw(); res(); await tick(); }, { refuse: async () => { rej(new Error('offline')); await tick(); } }));
    });
    const wire = { $el: el, openPickerSource: call };
    /** A picker open on its source screen, in place of the one before. */
    const picker = () => {
        el.innerHTML = '<div data-picker-root><p></p></div>';
        const root = el.firstChild;
        const quick = Object.assign(parts.pickerQuickUpload(), { $wire: wire, $el: root.firstChild });

        const hand = (files) => quick.onDrop({ dataTransfer: { files } });

        return { root, hand, drop: (...files) => hand(files), close: () => shut.add(root) };
    };
    /** The uploader's pane comes onto the page; `loaded`: its code is in. */
    const draw = (id, into = el) => {
        into.innerHTML = `<div id="${id}" data-picker-uploader data-unloaded="Tải lại trang"><button>Chọn tệp</button></div>`;
        const pane = Object.assign(parts.pickerUploader(), { $el: into.firstChild });
        Object.defineProperty(pane, 'shut', { get: () => shut.has(rootOf(pane.$el)) });

        return { pane, loaded: pane.init() };
    };

    return { el, wire, took, answers, call, picker, draw, drop: (...files) => window.bsOpenPickerFiles(wire, files, call) };
}

test('«Dùng ảnh này» gives the photo to the uploader drawn in its picker; without one the photo stays to be used again', async () => {
    device();
    const at = page();
    const { self, press, state, el } = island(at.call);
    self.$wire.$el = document.createElement('div'); // the uploader counts where the photo was taken: in this picker
    await self.init();
    await tick();
    press('shoot');
    press('use');
    await at.answers[0].refuse();
    assert.equal(state(), 'shot');
    press('use');
    await at.answers[1](); // the storage is full: no uploader is drawn
    assert.equal(state(), 'shot');
    press('use');
    const root = el.parentElement;
    let drawn;
    await at.answers[2](() => { drawn = at.draw('tai-len', root); });
    await drawn.loaded;
    assert.equal(at.took.length, 1);
    assert.match(at.took[0].join(), /^tai-len,[^,]+\.jpg$/);
    self.destroy();
    document.body.removeAttribute('data-picker-root');
});

test('files dropped on the source screen or on the page go to the uploader their call draws, each file once', async () => {
    const at = page();
    const p = at.picker();
    const list = [jpg('a.jpg'), jpg('b.jpg')];
    p.hand(list);
    list.length = 0; // the drop's own list is emptied once the event is over
    let one;
    await at.answers[0](() => { one = at.draw('one', p.root); });
    await one.loaded;
    assert.deepEqual(at.took, [['one', 'a.jpg', 'b.jpg']]);

    const text = new File(['y'], 'ghi.txt', { type: 'text/plain' });
    const dropped = Object.assign(Object.create(window.FileList.prototype, { length: { value: 2, writable: true } }), { 0: jpg('c.jpg'), 1: text });
    const opens = window.bsOpenPickerFiles(at.wire, dropped, at.call, 'image/');
    dropped.length = 0;
    let two;
    await at.answers[1](() => { two = at.draw('two'); });
    await two.loaded;
    assert.deepEqual([await opens, at.took.slice(1)], [true, [['two', 'c.jpg']]]);
    assert.equal(await window.bsOpenPickerFiles(at.wire, [text], at.call, 'image/'), false); // no picture: nothing opens
    assert.equal(at.answers.length, 2);
});

test('a second drop joins the call on its way; one of another picker, of the page, or after the answer has its own', async () => {
    const at = page();
    const both = [at.drop(jpg('a.jpg')), at.drop(jpg('b.jpg'))];
    assert.equal(at.answers.length, 1); // a second call would draw the uploader anew
    let one;
    await at.answers[0](() => { one = at.draw('one'); });
    await one.loaded;
    assert.deepEqual([await Promise.all(both), at.took.flat().filter((n) => n !== 'one')], [[true, true], ['a.jpg', 'b.jpg']]);

    at.drop(jpg('c.jpg'));
    assert.equal(at.answers.length, 2);
    at.picker().drop(jpg('d.jpg'));
    assert.equal(at.answers.length, 3);
    at.picker().drop(jpg('e.jpg'));
    assert.equal(at.answers.length, 4);
    at.drop(jpg('f.jpg'));
    assert.equal(at.answers.length, 5);
    const root = at.el.firstChild;
    await at.answers[1](); // an older answer does not end the newest call
    at.drop(jpg('g.jpg'));
    assert.equal(at.answers.length, 5);
    assert.equal(root.isConnected, true);
    document.dispatchEvent(new window.Event('livewire:navigating'));
    at.drop(jpg('h.jpg'));
    assert.equal(at.answers.length, 6); // the next page asks for itself
    await at.answers[5]();
    // the library page: the panel's own source screen has no picker around it, and is still not the page's call
    at.drop(jpg('i.jpg'));
    const quick = Object.assign(parts.pickerQuickUpload(), { $wire: at.wire, $el: at.el });
    quick.stage([jpg('k.jpg')]);
    assert.equal(at.answers.length, 8);
});

test('files given to an uploader that is open already go up in it', async () => {
    const at = page();
    at.drop(jpg('a.jpg'));
    const one = at.draw('one'); // drawn by another answer meanwhile
    await one.loaded;
    await at.answers[0]();
    assert.deepEqual(at.took, [['one', 'a.jpg']]);
});

test('a picker that was closed or left takes its files with it: the next uploader sends only its own', async () => {
    const ways = {
        'closed before the answer, which comes with the next picker’s': async (at, p) => {
            p.close();
            const opens = at.drop(jpg('b.jpg'));
            let two;
            at.answers[0](() => { two = at.draw('two', at.picker().root); });
            await at.answers[1]();
            await two.loaded;

            return opens;
        },
        'closed before the answer': async (at, p) => {
            p.close();
            const opens = at.drop(jpg('b.jpg'));
            const one = at.draw('one', p.root);
            await at.answers[0]();
            await one.loaded;
            let two;
            await at.answers[1](() => { two = at.draw('two', at.picker().root); });
            await two.loaded;

            return opens;
        },
        'closed while the uploader’s code loads': async (at, p) => {
            const one = at.draw('one', p.root);
            at.answers[0]();
            await Promise.resolve();
            p.close();
            const opens = at.drop(jpg('b.jpg'));
            let two;
            at.answers[1](() => { two = at.draw('two', at.picker().root); });
            await Promise.all([one.loaded, two.loaded]);
            await tick();

            return opens;
        },
        'closed while the code loads, which is in before the next picker': async (at, p) => {
            const one = at.draw('one', p.root);
            at.answers[0]();
            await Promise.resolve();
            p.close();
            await one.loaded;
            const opens = at.drop(jpg('b.jpg'));
            let two;
            await at.answers[1](() => { two = at.draw('two', at.picker().root); });
            await two.loaded;

            return opens;
        },
        'back to the sources while the code loads': async (at, p) => {
            const one = at.draw('one', p.root);
            at.answers[0]();
            await Promise.resolve();
            p.root.innerHTML = '<p></p>';
            one.pane.destroy();
            p.drop(jpg('b.jpg'));
            let two;
            at.answers[1](() => { two = at.draw('two', p.root); });
            await Promise.all([one.loaded, two.loaded]);
            await tick();

            return true;
        },
        'the code does not load': async (at, p) => {
            notServed[0] = 1;
            const one = at.draw('one', p.root);
            at.answers[0]();
            await assert.rejects(one.loaded);
            notServed[0] = 0;
            assert.equal(one.pane.$el.innerHTML, '<p class="m-0 text-body text-text" role="alert">Tải lại trang</p>');
            p.close();
            const opens = at.drop(jpg('b.jpg'));
            let two;
            await at.answers[1](() => { two = at.draw('two', at.picker().root); });
            await two.loaded;

            return opens;
        },
    };
    for (const [way, go] of Object.entries(ways)) {
        const at = page();
        const p = at.picker();
        p.drop(jpg('a.jpg'));
        assert.equal(await go(at, p), true, way);
        assert.deepEqual(at.took, [['two', 'b.jpg']], way);
        assert.ok(!document.getElementById('one')?.made, way);
    }
});

test('no uploader for the page’s files: nothing is sent, now or by the next one', async () => {
    const at = page();
    const ends = [() => at.answers.at(-1)(), () => at.answers.at(-1).refuse(), () => { at.el.remove(); return at.answers.at(-1)(() => at.draw('late')); }];
    for (const end of ends) {
        const opens = at.drop(jpg('a.jpg'));
        await end();
        assert.equal(await opens, false);
    }
    // the cover may not be changed: the picker closed before is still on the page
    document.body.append(at.el);
    const p = at.picker();
    at.draw('old', p.root);
    p.close();
    const opens = at.drop(jpg('a.jpg'));
    await at.answers.at(-1)();
    assert.equal(await opens, false);
    const next = at.draw('next', at.picker().root);
    await next.loaded;
    assert.deepEqual(at.took, []);
});

test('the files of one picker never reach the picker of another part of the page', async () => {
    const at = page();
    const other = document.body.insertBefore(document.createElement('div'), at.el);
    const theirs = at.draw('theirs', other);
    await theirs.loaded;
    const p = at.picker();
    p.drop(jpg('a.jpg'));
    const opens = at.drop(jpg('b.jpg'));
    await at.answers[0]();
    await at.answers[1]();
    assert.deepEqual([await opens, at.took], [false, []]);
});

test('a camera whose code does not load says so in place of its buttons', async () => {
    const d = device();
    const { self, el } = island();
    el.dataset.unloaded = 'Tải lại <b>trang</b>';
    notServed[0] = 1;
    await assert.rejects(self.init());
    notServed[0] = 0;
    assert.equal(el.innerHTML, '<p class="m-0 text-body text-text" role="alert">Tải lại &lt;b&gt;trang&lt;/b&gt;</p>');
    assert.equal(d.tracks.length, 0);
    self.destroy();
    document.body.removeAttribute('data-picker-root');
});
