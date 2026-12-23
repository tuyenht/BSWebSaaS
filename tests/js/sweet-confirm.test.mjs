// The confirm dialog's `closed` option (resources/js/sweet-confirm.js) with the real SweetAlert2 in a DOM
// without a browser: the answer comes once the dialog is gone and the focus is back, and always comes.
// `node --test tests/js/sweet-confirm.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body><button id="open">Xuất bản</button></body></html>', { url: 'https://a.test/admin', pretendToBeVisual: true });
// the library reads the browser's classes (HTMLElement, DOMParser…) as globals
for (const name of Object.getOwnPropertyNames(dom.window)) {
    if (/^(document|DOMParser|MutationObserver|Node|Event|CustomEvent|Element|(HTML|SVG)\w*Element)$/.test(name)) {
        globalThis[name] = dom.window[name];
    }
}
globalThis.getComputedStyle = dom.window.getComputedStyle.bind(dom.window);
globalThis.window = dom.window;
dom.window.scrollTo = () => {};
dom.window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
const { default: Swal } = await import('sweetalert2');
await import('../../resources/js/sweet-confirm.js');

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const until = async (seen) => {
    for (let i = 0; i < 200 && ! seen(); i++) {
        await wait(10);
    }
    assert.ok(seen());
};
const answered = (promise) => Promise.race([promise, wait(3000).then(() => 'never')]);
const ask = async () => {
    document.getElementById('open').focus();
    const answer = window.bsConfirm({ text: 'Xuất bản?', closed: true, danger: false });
    await until(() => Swal.getPopup()?.textContent.includes('Xuất bản?'));

    return { answer };   // in an object: a promise returned as it is would be waited for here
};

test('the answer comes after the focus is back on the button that opened the dialog', async () => {
    const { answer } = await ask();
    let focus = null;
    const told = answer.then((ok) => {
        focus = document.activeElement.id;

        return ok;
    });
    Swal.clickConfirm();
    assert.equal(await answered(told), true);
    assert.equal(focus, 'open');
});

test('cancelled: answered as well', async () => {
    const { answer } = await ask();
    Swal.clickCancel();
    assert.equal(await answered(answer), false);
});

test('a toast right after «OK» does not swallow the answer', async () => {
    const { answer } = await ask();
    Swal.clickConfirm();
    await wait(30);
    Swal.fire({ toast: true, text: 'Đã đọc hết' });
    assert.equal(await answered(answer), true);
    Swal.close();
});

test('another dialog in its place: answered as not confirmed', async () => {
    const { answer } = await ask();
    Swal.fire({ text: 'Khác' });
    assert.ok(! await answered(answer));
    Swal.close();
});
