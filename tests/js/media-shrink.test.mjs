// Large pictures are made smaller before they are uploaded: resources/js/media-shrink.js on its own, then
// its three callers (the picker's uploader, the Dashboard uploader, «Thay tệp») on the real Uppy, with the
// browser's decoder and canvas replaced: `node --test tests/js/media-shrink.test.mjs`.
import assert from 'node:assert/strict';
import { register } from 'node:module';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

register(
    'data:text/javascript,' +
        encodeURIComponent(`export async function resolve(spec, ctx, next) {
            return spec.endsWith('.css') ? { url: 'data:text/javascript,', shortCircuit: true } : next(spec, ctx);
        }`),
);

const { window } = new JSDOM('<!doctype html><body></body>', { url: 'https://a.test/admin', pretendToBeVisual: true });
const { document } = window;
window.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
Object.assign(globalThis, {
    window, document, Element: window.Element, HTMLElement: window.HTMLElement, Node: window.Node,
    ResizeObserver: window.ResizeObserver, requestAnimationFrame: window.requestAnimationFrame, cancelAnimationFrame: window.cancelAnimationFrame,
});

const { MAX_WIDTH, shrinkPicture, sizeLimit } = await import('../../resources/js/media-shrink.js');
const { createPickerUploader } = await import('../../resources/js/media-picker-uploader.js');
const { createMediaUploader } = await import('../../resources/js/media-uppy.js');
const { mediaReplace } = await import('../../resources/js/admin-media-drawer.js');

const MB = 1048576;
const MAX = 10 * MB;
const WIDE = MAX_WIDTH + 1440;

// ── Pictures: a true head, the rest of the file empty ────────────────────────
const ascii = (s) => [...s].map((c) => c.charCodeAt(0));
const be = (n, size) => Array.from({ length: size }, (_, i) => (n >>> (8 * (size - 1 - i))) & 255);
const le = (n, size) => be(n, size).reverse();
const file = (head, name, type, size) => new File([new Uint8Array(head), new Uint8Array(Math.max(0, size - head.length))], name, { type, lastModified: 1 });

/** `turn`: the EXIF orientation, no EXIF block without one; width and height are the stored ones, before it. */
function jpeg(width, height, { size = 4 * MB, name = 'anh.jpg', turn = null, little = true } = {}) {
    const n = little ? le : be;
    const exif = [...ascii('Exif'), 0, 0, ...ascii(little ? 'II' : 'MM'), ...n(42, 2), ...n(8, 4), ...n(2, 2),
        ...n(0x0100, 2), ...n(3, 2), ...n(1, 4), ...n(7, 2), 0, 0, ...n(0x0112, 2), ...n(3, 2), ...n(1, 4), ...n(turn, 2), 0, 0, ...n(0, 4)];
    const colours = Array(70000 - 65535).fill(0);

    return file([0xff, 0xd8, ...(turn !== null ? [0xff, 0xe1, ...be(exif.length + 2, 2), ...exif] : []),
        0xff, 0xe2, 0xff, 0xff, ...Array(65533).fill(0), 0xff, 0xe2, ...be(colours.length + 2, 2), ...colours, // the frame comes late
        0xff, 0xff, 0xc2, 0, 17, 8, ...be(height, 2), ...be(width, 2), 3], name, 'image/jpeg', size);
}

const chunk = (kind, data) => [...be(data.length, 4), ...ascii(kind), ...data, 0, 0, 0, 0];
const png = (width, height, { size = 4 * MB, name = 'anh.png', colour = 6, before = [] } = {}) =>
    file([0x89, ...ascii('PNG'), 13, 10, 26, 10, ...chunk('IHDR', [...be(width, 4), ...be(height, 4), 8, colour, 0, 0, 0]),
        ...before.flatMap((k) => chunk(k, Array(8).fill(0))), ...be(1000, 4), ...ascii('IDAT')], name, 'image/png', size);

const riff = (body, size, name = 'anh.webp') => file([...ascii('RIFF'), 0, 0, 0, 0, ...ascii('WEBP'), ...body, ...Array(20).fill(0)], name, 'image/webp', size);
const webpX = (width, height, flags, size = 4 * MB) => riff([...ascii('VP8X'), 10, 0, 0, 0, flags, 0, 0, 0, ...le(width - 1, 3), ...le(height - 1, 3)], size);
const webpLossy = (width, height, size = 4 * MB) => riff([...ascii('VP8 '), 0, 0, 0, 0, 0, 0, 0, 0x9d, 1, 0x2a, ...le(width, 2), ...le(height, 2)], size);
const webpLossless = (width, height, alpha, size = 4 * MB) =>
    riff([...ascii('VP8L'), 0, 0, 0, 0, 0x2f, ...le(((width - 1) | ((height - 1) << 14) | (alpha ? 1 << 28 : 0)) >>> 0, 4)], size);

/**
 * A browser of a given picture size (as it is seen). `bytes` gives the size written for each type; a type
 * left out is one the browser cannot write, and it then answers with a PNG.
 */
function browser(width, height, { bytes = { 'image/jpeg': MB, 'image/png': 2 * MB, 'image/webp': MB }, decode = async () => {} } = {}) {
    const seen = { decoded: [], drawn: [], written: [], open: 0, most: 0 };
    const tools = {
        async decode(blob, toWidth) {
            seen.decoded.push(toWidth);
            seen.open++;
            seen.most = Math.max(seen.most, seen.open);
            try {
                await decode(blob);
            } catch (e) {
                seen.open--;
                throw e;
            }
            const k = toWidth ? toWidth / width : 1;

            return { image: 'picture', width: Math.round(width * k), height: Math.round(height * k), close: () => seen.open-- };
        },
        draw(image, w, h, opaque) {
            seen.drawn.push([w, h, opaque]);
            seen.open++;

            return {
                encode: async (type) => {
                    seen.written.push(type);
                    const as = type in bytes ? type : 'image/png';

                    return new Blob([new Uint8Array(bytes[as] ?? 2 * MB)], { type: as });
                },
                free: () => seen.open--,
            };
        },
    };

    return { tools, seen };
}

// ── The module ───────────────────────────────────────────────────────────────
test('a picture within the width and the size is the same file, and is not decoded', async () => {
    const { tools, seen } = browser(1, 1);
    for (const f of [jpeg(MAX_WIDTH, 1700), png(MAX_WIDTH, 100), webpX(MAX_WIDTH, 10, 0), webpLossy(800, 600), webpLossless(MAX_WIDTH, 20, true),
        png(1920, 16987, { size: 9 * MB })]) { // a tall screenshot stays readable
        assert.equal((await shrinkPicture(f, { maxBytes: MAX, tools })).file, f);
    }
    assert.deepEqual(seen.decoded, []);
});

test('a picture too wide becomes MAX_WIDTH wide, its height in proportion', async () => {
    for (const [f, w, h] of [
        [jpeg(3024, 4032), 3024, 4032], // a phone's portrait
        [jpeg(16000, 3000), 16000, 3000], // a panorama
        [jpeg(4032, 3024, { turn: 6 }), 3024, 4032], // the same portrait, as a phone stores it
        [jpeg(4032, 3024, { turn: 8, little: false }), 3024, 4032],
        [jpeg(4032, 3024, { turn: 3 }), 4032, 3024],
        [webpLossy(4000, 3000), 4000, 3000],
        [webpLossless(4000, 3000, false), 4000, 3000],
        [png(4000, 3000), 4000, 3000],
    ]) {
        const { tools, seen } = browser(w, h);
        const r = await shrinkPicture(f, { maxBytes: MAX, tools });
        const height = Math.round((h * MAX_WIDTH) / w);
        assert.deepEqual(r.before, { size: f.size, width: w, height: h });
        assert.deepEqual(r.after, { size: r.file.size, width: MAX_WIDTH, height });
        assert.deepEqual([r.file.name, r.file.type, seen.decoded, seen.open], [f.name, f.type, [MAX_WIDTH], 0]);
        assert.equal(seen.drawn[0][2], f.type !== 'image/png'); // only a picture that may be clear in places may come out empty there
    }
});

test('the width that counts is the one after the EXIF turn', async () => {
    const { tools, seen } = browser(1000, WIDE);
    const f = jpeg(WIDE, 1000, { turn: 6 });
    assert.equal((await shrinkPicture(f, { maxBytes: MAX, tools })).file, f);
    assert.deepEqual(seen.decoded, []);

    const wrong = browser(WIDE, 1000); // a browser that does not turn it
    const turned = jpeg(WIDE, MAX_WIDTH + 1, { turn: 6 });
    assert.equal((await shrinkPicture(turned, { maxBytes: MAX, tools: wrong.tools })).file, turned);
    assert.equal(wrong.seen.open, 0);
});

test('a picture over the limit but not too wide is written again at its own size', async () => {
    const { tools, seen } = browser(1920, 16987);
    const r = await shrinkPicture(jpeg(1920, 16987, { size: 12 * MB }), { maxBytes: MAX, tools });
    assert.deepEqual(r.after, { size: MB, width: 1920, height: 16987 });
    assert.deepEqual(seen.decoded, [null]);
});

test('a PNG stays a PNG, and turns into WebP only when it is still over the limit', async () => {
    const light = await shrinkPicture(png(WIDE, 3000), { maxBytes: MAX, ...browser(WIDE, 3000) });
    assert.equal(light.file.type, 'image/png');

    const heavy = { 'image/png': 11 * MB, 'image/webp': 3 * MB };
    const r = await shrinkPicture(png(WIDE, 3000, { size: 20 * MB, name: 'a.b.PNG' }), { maxBytes: MAX, ...browser(WIDE, 3000, { bytes: heavy }) });
    assert.deepEqual([r.file.name, r.file.type, r.file.size], ['a.b.webp', 'image/webp', 3 * MB]);

    // no WebP: too long a side, a type that must stay, a browser that cannot write it
    const tall = png(1920, 16987, { size: 12 * MB });
    const one = browser(1920, 16987, { bytes: heavy });
    assert.equal((await shrinkPicture(tall, { maxBytes: MAX, tools: one.tools })).file, tall);
    assert.deepEqual(one.seen.written, ['image/png']);
    const big = png(WIDE, 3000, { size: 20 * MB });
    assert.equal((await shrinkPicture(big, { maxBytes: MAX, keepType: true, ...browser(WIDE, 3000, { bytes: heavy }) })).file, big);
    assert.equal((await shrinkPicture(big, { maxBytes: MAX, ...browser(WIDE, 3000, { bytes: { 'image/png': 11 * MB } }) })).file, big);
});

test('where the browser writes no WebP, a WebP becomes a PNG or a JPEG, by its transparency', async () => {
    const bytes = { 'image/png': 2 * MB, 'image/jpeg': MB };
    const go = (f, o = {}) => shrinkPicture(f, { maxBytes: MAX, ...browser(WIDE, 3000, { bytes }), ...o });
    assert.deepEqual(await go(webpX(WIDE, 3000, 0x10)).then((r) => [r.file.name, r.file.type]), ['anh.png', 'image/png']);
    assert.deepEqual(await go(webpLossless(WIDE, 3000, true)).then((r) => r.file.type), 'image/png');
    assert.deepEqual(await go(webpLossy(WIDE, 3000)).then((r) => [r.file.name, r.file.type]), ['anh.jpg', 'image/jpeg']);
    const f = webpLossy(WIDE, 3000);
    assert.equal((await go(f, { keepType: true })).file, f);
});

test('animations, other files and bytes that are not of their type are not touched', async () => {
    const { tools, seen } = browser(WIDE, 3000);
    const big = 12 * MB;
    for (const f of [
        webpX(WIDE, 3000, 0x02, big), png(WIDE, 3000, { size: big, before: ['tEXt', 'acTL'] }),
        file(ascii('GIF89a'), 'a.gif', 'image/gif', big), file(ascii('%PDF'), 'a.pdf', 'application/pdf', big),
        file(ascii('<svg/>'), 'a.svg', 'image/svg+xml', 100), file(ascii('<?php'), 'a.jpg', 'image/jpeg', big),
        file([0xff, 0xd8, 0xff], 'cut.jpg', 'image/jpeg', 3), jpeg(WIDE, 3000, { size: 51 * MB }),
    ]) {
        assert.equal((await shrinkPicture(f, { maxBytes: MAX, tools })).file, f, f.name);
    }
    assert.deepEqual(seen.decoded, []);
});

test('a damaged EXIF block counts as no turn, and the picture is still shrunk', async () => {
    const entry = (tag, value) => [...be(tag, 2), ...be(3, 2), ...be(1, 4), ...be(value, 2), 0, 0];
    for (const [where, entries] of [[0xffff, entry(0x0112, 6)], [8, entry(0x0100, 7)]]) { // the list lies past the block; it holds fewer entries than it says
        const block = [...ascii('Exif'), 0, 0, ...ascii('MM'), ...be(42, 2), ...be(where, 4), ...be(9, 2), ...entries];
        const f = file([0xff, 0xd8, 0xff, 0xe1, ...be(block.length + 2, 2), ...block, 0xff, 0xc0, 0, 17, 8, ...be(3000, 2), ...be(WIDE, 2), 3], 'a.jpg', 'image/jpeg', 15 * MB);
        const r = await shrinkPicture(f, { maxBytes: MAX, ...browser(WIDE, 3000) });
        assert.deepEqual(r.before, { size: 15 * MB, width: WIDE, height: 3000 });
        assert.equal(r.after.width, MAX_WIDTH);
    }
});

test('an orientation that does not exist counts as no turn', async () => {
    for (const turn of [0, 9, 255]) {
        const r = await shrinkPicture(jpeg(WIDE, 3000, { size: 15 * MB, turn }), { maxBytes: MAX, ...browser(WIDE, 3000) });
        assert.equal(r.after?.width, MAX_WIDTH, `orientation ${turn}`);
    }
});

test('a picture of more than 100 million pixels is not opened', async () => {
    const at = browser(10000, 10000);
    assert.equal((await shrinkPicture(jpeg(10000, 10000), { maxBytes: MAX, tools: at.tools })).after.width, MAX_WIDTH);
    const over = browser(10001, 10000);
    const f = jpeg(10001, 10000);
    assert.equal((await shrinkPicture(f, { maxBytes: MAX, tools: over.tools })).file, f);
    assert.deepEqual([at.seen.decoded.length, over.seen.decoded.length], [1, 0]);
});

test('a copy that is not lighter is not used', async () => {
    const f = jpeg(WIDE, 3000, { size: MB });
    assert.equal((await shrinkPicture(f, { maxBytes: MAX, ...browser(WIDE, 3000) })).file, f);
});

test('any failure gives the original back and leaves nothing open', async () => {
    const f = jpeg(WIDE, 3000);
    const broken = browser(WIDE, 3000, { decode: async () => { throw new Error('no memory'); } });
    assert.equal((await shrinkPicture(f, { tools: broken.tools })).file, f);
    const noCanvas = browser(WIDE, 3000);
    noCanvas.tools.draw = () => { throw new Error('empty'); };
    assert.equal((await shrinkPicture(f, { tools: noCanvas.tools })).file, f);
    const nothing = browser(WIDE, 3000);
    const { draw } = nothing.tools;
    nothing.tools.draw = (...a) => ({ ...draw(...a), encode: async () => null });
    assert.equal((await shrinkPicture(f, { tools: nothing.tools })).file, f);
    assert.deepEqual([broken.seen.open, noCanvas.seen.open, nothing.seen.open], [0, 0, 0]);
});

test('a picture that takes too long goes on as it is, and the next one has its turn', async () => {
    let release;
    const slow = browser(WIDE, 3000, { decode: () => new Promise((r) => { release = r; }) });
    const f = jpeg(WIDE, 3000);
    const next = shrinkPicture(f, { tools: slow.tools, limitMs: 40 });
    const after = shrinkPicture(f, { ...browser(WIDE, 3000) });
    assert.equal((await next).file, f);
    assert.equal((await after).after.width, MAX_WIDTH);
    release();
    await new Promise((r) => setTimeout(r, 5));
    assert.deepEqual([slow.seen.open, slow.seen.drawn.length], [0, 0]); // what came late is closed, not drawn
});

test('pictures take turns, and one no longer wanted is not decoded', async () => {
    const { tools, seen } = browser(WIDE, 3000, { decode: () => new Promise((r) => setTimeout(r, 5)) });
    let wanted = true;
    const all = [1, 2, 3].map(() => shrinkPicture(jpeg(WIDE, 3000), { tools, wanted: () => wanted }));
    await all[0];
    wanted = false;
    await Promise.all(all);
    assert.deepEqual([seen.most, seen.drawn.length, seen.open], [1, 1, 0]);
    assert.ok(seen.decoded.length < 3);
});

test('only pictures that can be shrunk may be chosen above the limit, up to 50 MB', () => {
    assert.equal(sizeLimit({ name: 'a.jpg', type: 'image/jpeg' }, MAX), 50 * MB);
    assert.equal(sizeLimit({ name: 'a.PNG', type: '' }, MAX), 50 * MB);
    assert.equal(sizeLimit({ name: 'a.gif', type: 'image/gif' }, MAX), MAX);
    assert.equal(sizeLimit({ name: 'a.pdf', type: '' }, MAX), MAX);
    assert.equal(sizeLimit({ name: 'a.jpg', type: 'image/jpeg' }, null), null);
});

// ── The callers ──────────────────────────────────────────────────────────────
const net = { presigned: [], put: [], posted: [], registered: [], status: 200 };
let decoding = 0; // pictures the browser was asked to open at a given width
let gate = null; // holds the decoder until it is released
const told = []; // what the page was told
const hold = () => { // the next pictures stay in the decoder until the function returned is called
    let release;
    gate = new Promise((r) => { release = r; });

    return release;
};
const later = () => new Promise((r) => setTimeout(r, 40)); // time for an answer that must not come
const until = async (ok) => {
    for (let i = 0; i < 400 && !ok(); i++) {
        await new Promise((r) => setTimeout(r, 5));
    }
    assert.ok(ok(), String(ok));
};

beforeEach(() => {
    Object.assign(net, { presigned: [], put: [], posted: [], registered: [], status: 200 });
    decoding = 0;
    gate = null;
    told.length = 0;
    window.Livewire = { dispatch: (...a) => told.push(a) };
    document.body.innerHTML = '';
    window.HTMLCanvasElement.prototype.toBlob = toBlob; // a test may put another in its place
});

globalThis.createImageBitmap = async (blob, { resizeWidth } = {}) => {
    if (resizeWidth) {
        decoding++;
        await gate;
    }

    return { width: resizeWidth ?? 640, height: resizeWidth ? 1000 : 480, close() {} };
};
window.HTMLCanvasElement.prototype.getContext = () => ({
    fillRect() {}, clearRect() {}, drawImage() {}, getImageData: () => ({ data: [40, 120, 200, 255] }),
});
const toBlob = function (done, type) {
    done(new Blob([new Uint8Array(MB)], { type }));
};
globalThis.fetch = async (url, { body, method }) => {
    if (method === 'PUT') {
        net.put.push(body);

        return { ok: true, status: 200 };
    }
    (url === '/presign' ? net.presigned : net.registered).push(JSON.parse(body));

    return { ok: true, status: 200, json: async () => ({ url: 'https://r2.test/x', headers: {}, tempKey: 't' }) };
};
globalThis.XMLHttpRequest = window.XMLHttpRequest = class extends window.EventTarget {
    upload = new window.EventTarget();
    readyState = 4;
    open(method, url) { this.url = url; }
    setRequestHeader() {}
    getAllResponseHeaders() { return 'etag: "x"'; }
    abort() {}
    send(body) {
        (this.url === '/upload' ? net.posted : net.put).push(body);
        this.status = net.status;
        this.responseText = '{}';
        setTimeout(() => {
            this.onload?.();
            this.dispatchEvent(new window.Event('load'));
        }, 0);
    }
};

function picker(disk = 'r2', around = '') {
    document.body.innerHTML = `<div id="p"><div data-drop></div><div data-rz-hint="on"></div><div data-rz-hint="off" hidden></div><input data-input><button data-rz role="switch" aria-checked="true" disabled aria-disabled="true"></button><div data-up-head><span data-up-summary></span><button data-up-clear></button></div><div data-progress></div></div>`;
    const el = document.getElementById('p');
    if (around) {
        const dialog = document.createElement('div');
        dialog.setAttribute(around, '');
        document.body.append(dialog);
        dialog.append(el);
    }
    Object.assign(el.dataset, {
        disk, presignUrl: '/presign', registerUrl: '/register', uploadUrl: '/upload', maxBytes: String(MAX),
        allowed: 'image/jpeg,image/png,image/webp,image/gif,application/pdf',
        msgs: JSON.stringify({ too_large: 'Nặng :size', resize_failed: 'Không thu nhỏ được' }),
        labels: JSON.stringify({ done: 'Xong', failed: 'Hỏng', retry: 'Lại', stop: 'Dừng :name', drop: 'Bỏ :name', meta: ':size · :w × :h', metaNoDim: ':size', shrinking: 'Đang thu nhỏ', metaShrunk: 'Từ :from còn :size · :w × :h', metaShrunkNoDim: 'Từ :from còn :size', headRun: ':n', headDone: ':n', headErr: ':n' }),
    });
    const up = createPickerUploader(el);
    const rows = () => [...el.querySelectorAll('.mp-up')];

    return {
        up, el, rows,
        row: (i = 0) => rows()[i],
        drop(...files) {
            const e = new window.Event('drop', { cancelable: true });
            e.dataTransfer = { files };
            el.querySelector('[data-drop]').dispatchEvent(e);
        },
    };
}

test('the picker signs for, sends and records the smaller file, and the row tells its size', async () => {
    const p = picker();
    p.drop(jpeg(WIDE, 3000, { size: 20 * MB, name: 'xuong.jpg' }), jpeg(800, 600, { size: 2 * MB, name: 'nho.jpg' }));
    await until(() => p.rows().every((r) => r.dataset.st === 'done'));
    const of = (name) => net.presigned.find((b) => b.filename === name);
    assert.deepEqual(of('xuong.jpg'), { filename: 'xuong.jpg', mime: 'image/jpeg', size: MB });
    assert.deepEqual(of('nho.jpg'), { filename: 'nho.jpg', mime: 'image/jpeg', size: 2 * MB });
    assert.deepEqual(net.put.map((b) => b.size).sort(), [MB, 2 * MB]);
    assert.deepEqual(net.registered.map((b) => b.filename).sort(), ['nho.jpg', 'xuong.jpg']);
    const meta = (name) => p.rows().find((r) => r.textContent.includes(name)).querySelector('.mp-upmeta').textContent;
    assert.equal(meta('xuong'), `Từ 20,0 MB còn 1,0 MB · ${MAX_WIDTH} × 1000`);
    assert.equal(meta('nho'), '2,0 MB · 640 × 480');
    p.up.destroy();
});

test('a local upload sends the smaller file too, under its new name', async () => {
    window.HTMLCanvasElement.prototype.toBlob = (done, type) => done(new Blob([new Uint8Array(type === 'image/png' ? 11 * MB : MB)], { type }));
    const p = picker('local');
    p.drop(png(WIDE, 3000, { size: 20 * MB, name: 'so-do.png' }));
    await until(() => p.row()?.dataset.st === 'done');
    const sent = net.posted[0].get('file');
    assert.deepEqual([sent.name, sent.type, sent.size], ['so-do.webp', 'image/webp', MB]);
    assert.match(p.row().querySelector('.mp-upnm').textContent, /so-do\.webp/);
    p.up.destroy();
});

test('a PNG that became a WebP is signed for, sent and recorded as one', async () => {
    window.HTMLCanvasElement.prototype.toBlob = (done, type) => done(new Blob([new Uint8Array(type === 'image/png' ? 11 * MB : MB)], { type }));
    const p = picker();
    p.drop(png(WIDE, 3000, { size: 20 * MB, name: 'so-do.png' }));
    await until(() => p.row()?.dataset.st === 'done');
    assert.deepEqual(net.presigned, [{ filename: 'so-do.webp', mime: 'image/webp', size: MB }]);
    assert.deepEqual([net.put[0].type, net.put[0].size, net.registered[0].filename], ['image/webp', MB, 'so-do.webp']);
    p.up.destroy();
});

test('a canvas that stays empty or is read back wrong gives the original back', async () => {
    const proto = window.HTMLCanvasElement.prototype;
    const real = proto.getContext;
    const reads = (...dots) => {
        proto.getContext = () => ({ fillRect() {}, clearRect() {}, drawImage() {}, getImageData: () => ({ data: dots.length > 1 ? dots.shift() : dots[0] }) });
    };
    const clear = [0, 0, 0, 0];
    const drawn = [40, 120, 200, 255];
    const [photo, logo] = [jpeg(WIDE, 3000), png(WIDE, 3000)];
    try {
        for (const dot of [clear, [200, 120, 40, 255]]) {
            reads(dot, drawn);
            assert.equal((await shrinkPicture(photo)).file, photo);
        }
        reads(drawn, clear); // the dot holds, the picture was not drawn
        assert.equal((await shrinkPicture(photo)).file, photo);
        reads(drawn, clear); // a logo may be clear in its middle
        assert.equal((await shrinkPicture(logo)).after.width, MAX_WIDTH);
    } finally {
        proto.getContext = real;
    }
});

test('a picture the browser resized before it turned it is opened the other way', async () => {
    const { createImageBitmap: real, Image: none } = globalThis;
    let closed = 0;
    globalThis.createImageBitmap = async () => ({ width: MAX_WIDTH / 2, height: MAX_WIDTH, close: () => closed++ });
    globalThis.Image = class {
        naturalWidth = WIDE;
        naturalHeight = WIDE * 2;
        set src(url) { setTimeout(() => this.onload(), 0); }
    };
    try {
        const r = await shrinkPicture(jpeg(WIDE * 2, WIDE, { turn: 6 }));
        assert.deepEqual([r.after.width, r.after.height, closed], [MAX_WIDTH, MAX_WIDTH * 2, 1]);
    } finally {
        Object.assign(globalThis, { createImageBitmap: real, Image: none });
    }
});

const words = (p) => p.rows().map((r) => r.querySelector('.mp-upmsg')?.textContent); // newest first

test('a GIF, a PDF, an animation or a file that is no picture over the limit is too large; a still picture that stays over it could not be made smaller', async () => {
    const p = picker();
    p.drop(file(ascii('GIF89a'), 'a.gif', 'image/gif', 11 * MB), file(ascii('%PDF'), 'a.pdf', 'application/pdf', 11 * MB));
    assert.deepEqual(words(p), ['Nặng 11,0 MB', 'Nặng 11,0 MB']); // at once
    const over = [
        webpX(WIDE, 3000, 0x02, 12 * MB), webpX(WIDE, 3000, 0x02, 51 * MB), png(WIDE, 3000, { size: 52 * MB, before: ['acTL'] }),
        file(ascii('GIF89a'), 'dong.jpg', 'image/jpeg', 12 * MB),
        jpeg(WIDE, 3000, { size: 53 * MB }), jpeg(10001, 10000, { size: 12 * MB }),
    ];
    for (const [i, f] of over.entries()) {
        p.drop(f);
        await until(() => p.row().dataset.st === 'err');
        assert.equal(words(p)[0], i < 4 ? `Nặng ${f.size / MB},0 MB` : 'Không thu nhỏ được', `file ${i}`);
        assert.equal(p.row().querySelector('.rt'), null);
    }
    assert.deepEqual([net.presigned, net.put, decoding], [[], [], 0]);
    p.up.destroy();
});

test('a browser that fails to make a picture over the limit smaller says so', async () => {
    window.HTMLCanvasElement.prototype.toBlob = (done) => done(null);
    const p = picker();
    p.drop(jpeg(WIDE, 3000, { size: 20 * MB }));
    await until(() => p.row()?.dataset.st === 'err');
    assert.deepEqual([words(p), net.presigned], [['Không thu nhỏ được'], []]);
    p.up.destroy();
});

const toggle = (p) => p.el.querySelector('[data-rz]').click();
const shown = (p) => [p.el.querySelector('[data-rz]').getAttribute('aria-checked'), ...[...p.el.querySelectorAll('[data-rz-hint]')].map((h) => h.hidden)];

test('with the switch off pictures are sent byte for byte, and one over the limit is too large', async () => {
    const p = picker('local');
    assert.deepEqual(shown(p), ['true', false, true]);
    toggle(p);
    assert.deepEqual(shown(p), ['false', true, false]);
    const wide = jpeg(WIDE, 3000, { size: 4 * MB, name: 'rong.jpg' });
    p.drop(wide, jpeg(WIDE, 3000, { size: 20 * MB, name: 'nang.jpg' }));
    await until(() => p.rows().every((r) => r.dataset.st !== 'run'));
    assert.deepEqual(words(p), ['Nặng 20,0 MB', undefined]);
    assert.equal(net.posted.length, 1);
    assert.deepEqual(new Uint8Array(await net.posted[0].get('file').arrayBuffer()), new Uint8Array(await wide.arrayBuffer()));
    assert.equal(decoding, 0);
    toggle(p);
    assert.deepEqual(shown(p), ['true', false, true]);
    p.up.destroy();
});

test('a file keeps the rule it was added under, a second try included', async () => {
    const p = picker('local');
    toggle(p);
    net.status = 422;
    p.drop(jpeg(WIDE, 3000, { size: 4 * MB }));
    await until(() => p.row()?.dataset.st === 'err');
    toggle(p);
    net.status = 200;
    p.row().querySelector('.rt').click();
    await until(() => p.row().dataset.st === 'done');
    assert.deepEqual([net.posted.map((b) => b.get('file').size), decoding], [[4 * MB, 4 * MB], 0]);

    const release = hold();
    p.drop(jpeg(WIDE, 3000, { size: 20 * MB, name: 'sau.jpg' }));
    await until(() => decoding === 1);
    toggle(p); // off while it is still being made smaller
    release();
    await until(() => p.row().dataset.st === 'done');
    assert.equal(net.posted[2].get('file').size, MB);

    toggle(p); // on
    net.status = 422;
    p.drop(jpeg(WIDE, 3000, { size: 20 * MB, name: 'lai.jpg' }));
    await until(() => p.row().dataset.st === 'err');
    toggle(p); // off before the second try of a picture that was to be made smaller
    net.status = 200;
    p.row().querySelector('.rt').click();
    await until(() => p.row().dataset.st === 'done');
    assert.equal(net.posted.at(-1).get('file').size, MB);
    p.up.destroy();
});

test('the same picture picked again after the switch changed goes up under the new rule, even while its batch runs', async () => {
    const p = picker();
    const [a, b] = ['a.jpg', 'b.jpg'].map((name) => jpeg(WIDE, 3000, { size: 5 * MB, name }));
    const named = (name) => p.rows().filter((r) => r.textContent.includes(name));
    const first = hold();
    p.drop(a, b);
    await until(() => decoding === 1);
    const second = hold();
    first();
    await until(() => named('a.jpg')[0].dataset.st === 'done'); // b.jpg is still being made smaller
    p.drop(a);
    await later();
    assert.deepEqual([named('a.jpg').length, net.put.length], [1, 1]); // the same rule: nothing new to do

    toggle(p);
    p.drop(a);
    await until(() => net.put.length === 2);
    await until(() => named('a.jpg')[0].dataset.st === 'done');
    assert.deepEqual([named('a.jpg').length, net.put.map((f) => f.size)], [1, [MB, 5 * MB]]);

    p.drop(b); // under the other rule while it is still being made smaller: that work is dropped
    await until(() => net.put.length === 3);
    second();
    await until(() => named('b.jpg')[0].dataset.st === 'done');
    await later();
    assert.deepEqual(net.put.map((f) => f.size), [MB, 5 * MB, 5 * MB]);
    assert.equal(told.length, 1);
    p.up.destroy();
});

/** The storage calls wait in `held` while their name is `on`, until they are let go. */
function slowCalls() {
    const real = globalThis.fetch;
    const held = { '/presign': [], '/register': [] };
    const on = { '/presign': false, '/register': false };
    globalThis.fetch = (url, o) => new Promise((answer, refuse) => {
        const go = () => { const n = net.presigned.length; return real(url, o).then((r) => (url === '/presign' ? { ...r, json: async () => ({ url: 'https://r2.test/x', headers: {}, tempKey: 't' + n }) } : r)).then(answer); };
        if (!on[url]) return go();
        o.signal?.addEventListener('abort', () => refuse(o.signal.reason));
        go.refuse = () => answer({ ok: false, status: 422, json: async () => ({ message: 'không nhận' }) });
        held[url].push(go);
    });

    return { held, on, restore: () => { globalThis.fetch = real; } };
}

test('picked again under the other rule: a late signature of the first is not used, and one being recorded is followed by the second', async () => {
    const { held, on, restore } = slowCalls();
    const p = picker();
    const a = jpeg(WIDE, 3000, { size: 5 * MB, name: 'a.jpg' });
    try {
        on['/presign'] = true;
        toggle(p); // off
        p.drop(a);
        await until(() => held['/presign'].length === 1);
        toggle(p); // on
        p.drop(a);
        await until(() => held['/presign'].length === 2);
        on['/register'] = true;
        held['/presign'][1](); // the second is signed first
        await until(() => net.presigned.length === 1);
        held['/presign'][0]();
        await until(() => held['/register'].length === 1);
        on['/presign'] = false;

        toggle(p); // off: the small copy is being recorded
        p.drop(a);
        await later();
        assert.deepEqual([net.put.length, p.rows().length, told.length], [1, 1, 0]);
        on['/register'] = false;
        held['/register'][0]();
        await until(() => net.registered.length === 2);
        await until(() => p.row().dataset.st === 'done');
        await later();
        assert.deepEqual(net.put.map((f) => f.size), [MB, 5 * MB]);
        assert.equal(net.registered[0].tempKey, 't0'); // the key of the bytes that were sent
        assert.deepEqual([p.rows().length, told.length], [1, 1]);

        on['/register'] = true;
        toggle(p); // on
        p.drop(a);
        await until(() => held['/register'].length === 2);
        toggle(p); // off, and on again: the copy being recorded is what is wanted after all
        p.drop(a);
        toggle(p);
        p.drop(a);
        on['/register'] = false;
        held['/register'][1]();
        await until(() => p.row().dataset.st === 'done');
        await later();
        assert.deepEqual(net.put.map((f) => f.size), [MB, 5 * MB, MB]);
    } finally {
        restore();
        p.up.destroy();
    }
});

/** A picture whose small copy is in storage and being recorded, the switch then put to off. */
async function recording(calls, around) {
    const p = picker('r2', around);
    const a = jpeg(WIDE, 3000, { size: 5 * MB, name: 'a.jpg' });
    calls.on['/register'] = true;
    p.drop(a);
    await until(() => calls.held['/register'].length === 1);
    toggle(p);

    return { p, a };
}

test('a picture waiting behind one being recorded is not sent once the pane is closed or its row taken away', async () => {
    for (const leave of [(p) => p.up.destroy(), (p) => p.row().querySelector('.mp-upx').click()]) {
        net.put.length = 0;
        const calls = slowCalls();
        const { p, a } = await recording(calls);
        try {
            p.drop(a);
            await later();
            leave(p);
            calls.on['/register'] = false;
            calls.held['/register'][0]();
            await later();
            assert.deepEqual(net.put.map((f) => f.size), [MB]);
        } finally {
            calls.restore();
            p.up.destroy();
        }
    }
});

test('a row taken away while it is recorded says nothing about the same picture picked again, and the page is still told', async () => {
    for (const answer of [(go) => go(), (go) => go.refuse()]) {
        told.length = net.put.length = 0;
        const calls = slowCalls();
        const { p, a } = await recording(calls);
        try {
            p.row().querySelector('.mp-upx').click();
            calls.on['/presign'] = true;
            p.drop(a);
            await until(() => calls.held['/presign'].length === 1);
            calls.on['/register'] = false;
            answer(calls.held['/register'][0]); // the first is answered, the second is not sent yet
            await later();
            assert.equal(p.row().dataset.st, 'run');
            calls.held['/presign'][0]();
            await until(() => p.row().dataset.st === 'done');
            await later();
            assert.deepEqual([net.put.map((f) => f.size), p.rows().length, told.length], [[MB, 5 * MB], 1, 1]);
        } finally {
            calls.restore();
            p.up.destroy();
        }
    }

    told.length = 0;
    const calls = slowCalls();
    const { p } = await recording(calls);
    try {
        p.row().querySelector('.mp-upx').click();
        calls.held['/register'][0]();
        await until(() => told.length === 1); // the library has it all the same
    } finally {
        calls.restore();
        p.up.destroy();
    }
});

test('a picture that follows goes to the folder open when it was picked', async () => {
    const calls = slowCalls();
    const { p, a } = await recording(calls, 'data-upload-folder');
    const panel = p.el.closest('[data-upload-folder]');
    try {
        panel.dataset.uploadFolder = 'mot';
        p.drop(a);
        await later();
        panel.dataset.uploadFolder = 'hai';
        calls.on['/register'] = false;
        calls.held['/register'][0]();
        await until(() => net.registered.length === 2);
        assert.equal(net.registered[1].folder, 'mot');

        await until(() => p.row().dataset.st === 'done');
        delete panel.dataset.uploadFolder; // an editor's picker: no folder, the file stays unsorted
        calls.on['/register'] = true;
        toggle(p);
        p.drop(a);
        await until(() => calls.held['/register'].length === 2);
        toggle(p);
        p.drop(a);
        calls.on['/register'] = false;
        calls.held['/register'][1]();
        await until(() => net.registered.length === 4);
        assert.equal(net.registered[3].folder, null);

        await until(() => p.row().dataset.st === 'done');
        panel.dataset.uploadFolder = ''; // the library with no folder open
        calls.on['/register'] = true;
        toggle(p);
        p.drop(a);
        await until(() => calls.held['/register'].length === 3);
        toggle(p);
        p.drop(a);
        panel.dataset.uploadFolder = 'hai';
        calls.on['/register'] = false;
        calls.held['/register'][2]();
        await until(() => net.registered.length === 6);
        assert.equal(net.registered[5].folder || null, null);
    } finally {
        calls.restore();
        p.up.destroy();
    }
});

test('a picture that failed can be picked again while its batch runs', async () => {
    const p = picker('local');
    net.status = 422;
    const a = jpeg(800, 600, { size: 2 * MB, name: 'a.jpg' });
    const release = hold();
    p.drop(a, jpeg(WIDE, 3000, { size: 20 * MB, name: 'b.jpg' }));
    await until(() => p.rows().at(-1).dataset.st === 'err');
    net.status = 200;
    p.drop(a);
    await until(() => net.posted.length === 2);
    release();
    await until(() => p.rows().length === 2 && p.rows().every((r) => r.dataset.st === 'done'));
    p.up.destroy();
});

test('the switch holds for the open dialog: the pane opened again in it keeps it, a new dialog starts on', () => {
    for (const around of ['data-picker-root', 'data-upload-folder']) {
        const first = picker('r2', around);
        assert.equal(first.el.querySelector('[data-rz]').matches('[disabled], [aria-disabled]'), false); // drawn shut until now
        toggle(first);
        first.up.destroy();
        const dialog = first.el.parentElement;
        dialog.innerHTML = '';
        const pane = first.el.cloneNode(true);
        pane.querySelector('[data-rz]').setAttribute('aria-checked', 'true'); // as the server draws it
        dialog.append(pane);
        const again = createPickerUploader(pane);
        assert.equal(pane.querySelector('[data-rz]').getAttribute('aria-checked'), 'false', around);
        again.destroy();
        const next = picker('r2', around);
        assert.deepEqual(shown(next), ['true', false, true], around);
        next.up.destroy();
    }
});

test('a row says the picture is being made smaller only once it is decoded, without a progress bar', async () => {
    const p = picker();
    const release = hold();
    const state = () => p.rows().map((r) => [r.querySelector('.mp-ups').textContent, r.querySelector('.mp-upbar') !== null]).reverse();
    p.drop(...['mot.jpg', 'hai.jpg'].map((name) => jpeg(WIDE, 3000, { size: 20 * MB, name })));
    await until(() => decoding === 1);
    assert.deepEqual(state(), [['Đang thu nhỏ', false], ['0%', true]]); // the second waits its turn
    assert.equal(p.el.querySelector('[data-up-summary]').textContent, '2');
    assert.equal(p.rows()[1].querySelector('.mp-upx').getAttribute('aria-label'), 'Dừng mot.jpg');
    const after = [];
    const look = new window.MutationObserver(() => after.push(state()[0].join()));
    look.observe(p.el, { childList: true, subtree: true });
    release();
    await until(() => told.length > 0);
    look.disconnect();
    assert.ok(after.includes('0%,true'), 'made smaller: the bar is back while it goes up');
    p.up.destroy();

    const untouched = picker();
    const seen = [];
    const watch = new window.MutationObserver(() => seen.push(untouched.el.textContent.includes('Đang thu nhỏ')));
    watch.observe(untouched.el, { childList: true, subtree: true });
    untouched.drop(jpeg(800, 600, { size: MB }), webpX(WIDE, 3000, 0x02, 2 * MB));
    await until(() => untouched.rows().every((r) => r.dataset.st === 'done'));
    watch.disconnect();
    assert.ok(seen.length > 0 && !seen.includes(true));
    untouched.up.destroy();
});

test('a second try sends the same smaller file without shrinking again', async () => {
    const p = picker('local');
    net.status = 422;
    p.drop(jpeg(WIDE, 3000, { size: 20 * MB }));
    await until(() => p.row()?.dataset.st === 'err');
    net.status = 200;
    p.row().querySelector('.rt').click();
    await until(() => p.row().dataset.st === 'done');
    assert.equal(decoding, 1);
    assert.deepEqual(net.posted.map((b) => b.get('file').size), [MB, MB]);
    p.up.destroy();
});

test('a file taken off the list while it is shrunk is not sent; picked again, it is', async () => {
    const p = picker();
    let release;
    gate = new Promise((r) => { release = r; });
    const pick = () => jpeg(WIDE, 3000, { size: 20 * MB });
    p.drop(pick());
    p.drop(pick()); // the same file twice keeps its one row
    await until(() => decoding === 1);
    assert.equal(p.rows().length, 1);
    assert.equal(p.row().querySelector('.mp-ups').textContent, 'Đang thu nhỏ');
    p.row().querySelector('.mp-upx').click();
    assert.equal(p.rows().length, 0);
    p.drop(pick());
    gate = null;
    release();
    await until(() => p.row().dataset.st === 'done');
    assert.equal(net.presigned.length, 1);
    p.up.destroy();
});

const mixed = () => [
    jpeg(WIDE, 3000, { size: 20 * MB, name: 'to.jpg' }),
    jpeg(800, 600, { size: MB, name: 'nho.jpg' }),
    file(ascii('%PDF'), 'gia.pdf', 'application/pdf', MB),
];
const names = (calls) => calls.map((b) => b.filename).sort();
const states = (p) => p.rows().map((r) => [r.querySelector('.mp-upnm').textContent, r.dataset.st]); // newest first

test('files that need no shrinking go up at once, and the page is told once, when the last one is in', async () => {
    const p = picker();
    const release = hold();
    p.drop(...mixed());
    await until(() => net.registered.length === 2);
    assert.deepEqual(names(net.presigned), ['gia.pdf', 'nho.jpg']);
    await until(() => states(p).filter(([, st]) => st === 'done').length === 2);
    await later();
    assert.deepEqual(states(p), [['gia.pdf', 'done'], ['nho.jpg', 'done'], ['to.jpg', 'run']]);
    assert.deepEqual(told, []);
    release();
    await until(() => told.length > 0);
    await later();
    assert.deepEqual(states(p), [['gia.pdf', 'done'], ['nho.jpg', 'done'], ['to.jpg', 'done']]);
    assert.deepEqual([told, net.registered.length], [[['media-uploaded', { failed: 0 }]], 3]);
    p.up.destroy();
});

test('each picture goes up as soon as it is shrunk, one shrunk at a time', async () => {
    const p = picker();
    const first = hold();
    p.drop(...['mot.jpg', 'hai.jpg'].map((name) => jpeg(WIDE, 3000, { size: 20 * MB, name })));
    await until(() => decoding === 1);
    await later();
    assert.equal(decoding, 1);
    const second = hold();
    first();
    await until(() => net.registered.length === 1);
    await later();
    assert.deepEqual([names(net.registered), decoding, told], [['mot.jpg'], 2, []]);
    second();
    await until(() => told.length > 0);
    assert.deepEqual([names(net.registered), told], [['hai.jpg', 'mot.jpg'], [['media-uploaded', { failed: 0 }]]]);
    p.up.destroy();
});

test('taking the picture still being shrunk off the list ends the wait for it', async () => {
    const p = picker();
    const release = hold();
    p.drop(...mixed());
    await until(() => net.registered.length === 2 && decoding === 1);
    await later();
    assert.deepEqual(told, []);
    p.rows().find((r) => r.textContent.includes('to.jpg')).querySelector('.mp-upx').click();
    await until(() => told.length > 0);
    release();
    await later();
    assert.deepEqual([told, names(net.presigned)], [[['media-uploaded', { failed: 0 }]], ['gia.pdf', 'nho.jpg']]);
    p.up.destroy();
});

test('a second try and a second drop while a picture is shrunk wait for it too, and the failures are counted', async () => {
    const p = picker('local');
    const release = hold();
    net.status = 422;
    p.drop(...mixed());
    await until(() => states(p).filter(([, st]) => st === 'err').length === 2);
    net.status = 200;
    p.rows().find((r) => r.textContent.includes('nho.jpg')).querySelector('.rt').click();
    await until(() => states(p)[1][1] === 'done');
    p.drop(png(500, 500, { size: MB, name: 'them.png' }));
    await until(() => states(p)[0][1] === 'done');
    await later();
    assert.deepEqual(told, []);
    release();
    await until(() => told.length > 0);
    await later();
    assert.deepEqual(states(p), [['them.png', 'done'], ['gia.pdf', 'err'], ['nho.jpg', 'done'], ['to.jpg', 'done']]);
    assert.deepEqual([told, net.posted.length], [[['media-uploaded', { failed: 1 }]], 5]);
    p.up.destroy();
});

test('closing the pane while a picture is shrunk sends nothing', async () => {
    const p = picker();
    let release;
    gate = new Promise((r) => { release = r; });
    p.drop(jpeg(WIDE, 3000, { size: 20 * MB }));
    await until(() => decoding === 1);
    p.up.destroy();
    release();
    await new Promise((r) => setTimeout(r, 30));
    assert.deepEqual([net.presigned, net.put], [[], []]);
});

function dashboard(disk = 'r2') {
    document.body.innerHTML = '<div id="d"></div>';
    const el = document.getElementById('d');
    Object.assign(el.dataset, { disk, presignUrl: '/presign', registerUrl: '/register', uploadUrl: '/upload', maxBytes: String(MAX), allowed: 'image/jpeg,image/webp,image/gif,application/pdf' });

    return createMediaUploader(el);
}

test('the Dashboard uploader shrinks as well, and refuses the rest in Uppy\'s own words', async () => {
    const uppy = dashboard();
    const said = [];
    uppy.on('info-visible', () => said.push(uppy.getState().info.at(-1).message));
    uppy.addFiles([file(ascii('GIF89a'), 'a.gif', 'image/gif', 11 * MB), webpX(WIDE, 3000, 0x02, 12 * MB), jpeg(WIDE, 3000, { size: 20 * MB })]);
    await until(() => net.registered.length === 1 && said.length === 2);
    assert.deepEqual(net.presigned, [{ filename: 'anh.jpg', mime: 'image/jpeg', size: MB }]);
    assert.equal(said[0].replace('a.gif', ''), said[1].replace('anh.webp', ''));
    await until(() => told.length > 0);
    uppy.destroy();
});

test('the Dashboard uploader sends the other files at once too, and tells the page once', async () => {
    for (const end of ['shrunk', 'removed']) {
        Object.assign(net, { presigned: [], registered: [] });
        told.length = decoding = 0;
        const uppy = dashboard();
        const release = hold();
        uppy.addFiles(mixed());
        await until(() => net.registered.length === 2 && decoding === 1);
        uppy.addFile(jpeg(640, 480, { size: MB, name: 'sau.jpg' })); // a second drop
        await until(() => net.registered.length === 3);
        await later();
        assert.deepEqual([names(net.registered), told], [['gia.pdf', 'nho.jpg', 'sau.jpg'], []]);
        if (end === 'removed') {
            uppy.removeFile(uppy.getFiles().find((f) => f.name === 'to.jpg').id);
            await until(() => told.length > 0);
        }
        release();
        await until(() => told.length > 0);
        await later();
        assert.deepEqual([told, net.registered.length], [[['media-uploaded']], end === 'shrunk' ? 4 : 3]);
        uppy.destroy();
    }
});

test('a file the Dashboard sends a second time is told to the page too', async () => {
    const uppy = dashboard();
    net.status = 422;
    uppy.addFile(jpeg(WIDE, 3000, { size: 20 * MB }));
    await until(() => uppy.getFiles()[0].error);
    await later();
    assert.deepEqual(told, []);
    net.status = 200;
    await uppy.retryUpload(uppy.getFiles()[0].id);
    await until(() => told.length > 0);
    assert.deepEqual([told, decoding, net.registered.length], [[['media-uploaded']], 1, 1]);
    uppy.destroy();
});

test('a failed file the local disk takes again with the next drop: the page is told once, with both', async () => {
    const uppy = dashboard('local');
    net.status = 422;
    uppy.addFile(jpeg(640, 480, { size: MB, name: 'hong.jpg' }));
    await until(() => uppy.getFiles()[0].error);
    await later();
    net.status = 200;
    uppy.addFile(jpeg(640, 480, { size: MB, name: 'moi.jpg' }));
    await until(() => told.length > 0);
    assert.deepEqual(uppy.getFiles().map((f) => f.progress.uploadComplete), [true, true]);
    await later();
    assert.deepEqual(told, [['media-uploaded']]);
    uppy.destroy();
});

function replace(types = ['image/jpeg', 'image/png', 'image/webp', 'image/gif']) {
    const calls = { failed: [], asked: [] };
    const wire = { replaceFailed: (...a) => calls.failed.push(a), replaceDetail: async (...a) => calls.asked.push(a) };
    window.Livewire = { find: () => wire };
    const part = Object.assign(mediaReplace({ ulid: 'U', presign: '/presign', types, max: MAX }), { $wire: { $id: 1 } });
    part.init();

    return { part, calls };
}

test('«Thay tệp» sends the smaller file under the same type, and never another type', async () => {
    const { part, calls } = replace();
    await part.send(jpeg(WIDE, 3000, { size: 20 * MB }));
    assert.deepEqual(net.presigned, [{ filename: 'anh.jpg', mime: 'image/jpeg', size: MB, replaces: 'U' }]);
    assert.deepEqual([net.put[0].size, net.put[0].type, calls.asked], [MB, 'image/jpeg', [['U', 't']]]);

    window.HTMLCanvasElement.prototype.toBlob = (done, type) => done(new Blob([new Uint8Array(type === 'image/png' ? 11 * MB : MB)], { type }));
    await part.send(png(WIDE, 3000, { size: 20 * MB }));
    await part.send(file(ascii('GIF89a'), 'a.gif', 'image/gif', 11 * MB));
    assert.deepEqual(calls.failed.map((c) => c[0]), ['too_large', 'too_large']);
    assert.equal(net.presigned.length, 1);
});

test('«Thay tệp» closed while the picture is shrunk sends nothing and says so once', async () => {
    const { part, calls } = replace();
    let release;
    gate = new Promise((r) => { release = r; });
    const sending = part.send(jpeg(WIDE, 3000, { size: 20 * MB }));
    await until(() => decoding === 1);
    part.destroy();
    release();
    await sending;
    assert.deepEqual([net.presigned, calls.failed, calls.asked], [[], [['replace_gone']], []]);
});
