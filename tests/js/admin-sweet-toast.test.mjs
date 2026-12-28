// The admin's toast (resources/js/sweet-toast.js): what an error looks like, and one that stays until it is
// closed. `node --test tests/js/admin-sweet-toast.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { pretendToBeVisual: true, url: 'http://localhost/' });
for (const name of Object.getOwnPropertyNames(window).filter((n) => /^(document|HTML.*|SVG.*|Element|Node|Event|CustomEvent|MutationObserver|DOMParser)$/.test(n))) {
    globalThis[name] = window[name];
}
globalThis.window = window;
await import('../../resources/js/sweet-toast.js');
const { default: Swal } = await import('sweetalert2');

test('an error stays until it is closed, with a sign and a named close button', async () => {
    window.bsToast({ text: 'Chưa dịch được <b>mẫu</b>', icon: 'error', stay: true, close: 'Đóng' });
    await new Promise((ok) => setTimeout(ok, 100));
    const text = Swal.getHtmlContainer();
    assert.equal(text.textContent.trim(), 'Chưa dịch được <b>mẫu</b>', 'the word «error» is never shown');
    assert.ok(text.querySelector('span[aria-hidden="true"] > svg'));
    assert.equal(Swal.getCloseButton().getAttribute('aria-label'), 'Đóng');
    assert.equal(Swal.getTimerLeft(), undefined, 'no timer closes it');
    Swal.close();
});

test('a plain result closes by itself and has no close button', async () => {
    window.bsToast({ text: 'Đã lưu' });
    await new Promise((ok) => setTimeout(ok, 100));
    assert.ok(Swal.getTimerLeft() > 0);
    assert.equal(window.getComputedStyle(Swal.getCloseButton()).display, 'none');
    Swal.close();
});
