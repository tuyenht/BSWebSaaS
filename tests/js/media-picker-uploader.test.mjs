// Files handed to the picker's uploader from outside it (a drop on the page, a photo just taken):
// resources/js/media-picker-uploader.js on the real Uppy: `node --test tests/js/media-picker-uploader.test.mjs`.
import assert from 'node:assert/strict';
import { register } from 'node:module';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

register(
    'data:text/javascript,' +
        encodeURIComponent(`export async function resolve(spec, ctx, next) {
            return spec.endsWith('.css') ? { url: 'data:text/javascript,', shortCircuit: true } : next(spec, ctx);
        }`),
);

const { window } = new JSDOM('<!doctype html><body></body>', { url: 'https://a.test/admin', pretendToBeVisual: true });
const { document } = window;
Object.assign(globalThis, { window, document, Element: window.Element, HTMLElement: window.HTMLElement, Node: window.Node });
const { createPickerUploader } = await import('../../resources/js/media-picker-uploader.js');

test('files handed to the open uploader get one row each', () => {
    document.body.innerHTML = '<div id="p"><div data-drop></div><input data-input><div data-up-head><span data-up-summary></span><button data-up-clear></button></div><div data-progress></div></div>';
    const el = document.getElementById('p');
    Object.assign(el.dataset, { // one byte at most: the rows come at once, and nothing is sent
        disk: 'r2', presignUrl: '/presign', registerUrl: '/register', uploadUrl: '/upload', maxBytes: '1', allowed: 'image/jpeg',
        msgs: JSON.stringify({ too_large: 'Nặng :size' }),
        labels: JSON.stringify({ failed: 'Hỏng', drop: 'Bỏ :name', meta: ':size · :w × :h', metaNoDim: ':size', headRun: ':n', headDone: ':n', headErr: ':n' }),
    });
    const files = (...names) => names.map((name) => new File(['xx'], name, { type: 'image/jpeg' }));
    const names = () => ['a.jpg', 'b.jpg', 'c.jpg'].map((name) => [...el.querySelectorAll('.mp-up')].filter((row) => row.textContent.includes(name)).length);

    const uploader = createPickerUploader(el);
    uploader.addFiles([]);
    assert.deepEqual(names(), [0, 0, 0]);
    uploader.addFiles(files('a.jpg'));
    uploader.addFiles(files('b.jpg', 'c.jpg'));
    assert.deepEqual(names(), [1, 1, 1]);
    uploader.destroy();
});
