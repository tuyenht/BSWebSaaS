// The confirm dialog's `closed` option (resources/js/sweet-confirm.js) with the real SweetAlert2 in a DOM
// without a browser: the answer comes once the dialog is gone and the focus is back, and always comes.
// Also the shared toast (sweet-toast.js). `node --test tests/js/sweet-confirm.test.mjs`.
import { readFileSync } from 'node:fs';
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
const sizes = new Set(); // the size watchers running now; a browser tells each one once at its start
globalThis.ResizeObserver = class {
    constructor(told) {
        this.told = told;
    }

    observe() {
        sizes.add(this);
        this.told();
    }

    disconnect() {
        sizes.delete(this);
    }
};
dom.window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
const { default: Swal } = await import('sweetalert2');
await import('../../resources/js/admin-opener.js'); // window.bsOpener / bsFocusBack, as app.js loads it
await import('../../resources/js/sweet-confirm.js');
await import('../../resources/js/sweet-toast.js');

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

test('a button turned off while its request ran still gets the focus back', async () => {
    const button = document.getElementById('open');
    button.focus();
    button.blur(); // as the browser does to a button turned off: the question opens with the focus on the page
    const answer = window.bsConfirm({ text: 'Chuyển?', closed: true });
    await until(() => Swal.getPopup()?.textContent.includes('Chuyển?'));
    Swal.clickCancel();
    assert.equal(await answered(answer), false);
    assert.equal(document.activeElement, button);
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

test('a name with angle brackets is shown as typed, in the title, the text, the note and every button', async () => {
    const name = 'Tủ <b>điện</b> & "khóa"';
    for (const extra of [{}, { note: name }]) {
        const answer = window.bsConfirm({ title: name, text: name, confirm: name, deny: name, cancel: name, ...extra });
        await until(() => Swal.getTitle()?.textContent);
        const parts = { title: Swal.getTitle(), text: Swal.getHtmlContainer(), confirm: Swal.getConfirmButton(), deny: Swal.getDenyButton(), cancel: Swal.getCancelButton() };
        for (const [part, el] of Object.entries(parts)) {
            assert.ok(el.textContent.includes(name), part);
            assert.equal(el.querySelector('b'), null, part);
        }
        if (extra.note) {
            assert.equal(parts.text.querySelector('.bs-swal-note').textContent, name);
        }
        Swal.clickCancel();
        assert.equal(await answered(answer), false);
        await until(() => ! Swal.isVisible());
    }
});

test('every kind of box draws its buttons with the admin\'s own classes and no colour set from script', async () => {
    const kinds = [
        { opts: { icon: 'trash-danger' }, confirm: 'sx-ud-d' },
        { opts: { icon: 'trash' }, confirm: 'sx-ud-d' },
        { opts: { danger: false }, confirm: 'sx-ud-p' },
        { opts: { icon: 'publish', danger: false }, confirm: 'sx-ud-p' },
        { opts: { icon: 'logout' }, confirm: 'sx-ud-d' },
        { opts: { danger: false, deny: 'Thoát không lưu' }, confirm: 'sx-ud-p', stack: true },
    ];
    for (const { opts, confirm, stack = false } of kinds) {
        const kind = JSON.stringify(opts);
        const answer = window.bsConfirm({ text: kind, confirm: 'Được', cancel: 'Hủy', ...opts });
        await until(() => Swal.getPopup()?.textContent.includes(kind));
        assert.ok(Swal.getPopup().classList.contains('bs-swal'), kind);
        assert.equal(Swal.getActions().classList.contains('bs-swal-stack'), stack, kind);
        const buttons = [[Swal.getConfirmButton(), confirm], [Swal.getCancelButton(), 'sx-ud-s'], [Swal.getDenyButton(), 'sx-ud-x']];
        for (const [button, own] of buttons) {
            assert.ok(button.classList.contains('sx-ud-b') && button.classList.contains(own), `${kind} ${own}`);
            assert.ok(! button.classList.contains('swal2-styled'), kind);
        }
        for (const el of [Swal.getPopup(), Swal.getIcon(), ...buttons.map(([button]) => button)]) {
            assert.doesNotMatch(el.getAttribute('style') ?? '', /color|background(?!-)|shadow/, kind);
        }
        Swal.clickCancel();
        assert.equal(await answered(answer), false);
        await until(() => ! Swal.isVisible());
    }
});

test('a result message asked for with the error icon shows the warning glyph, not the word', async () => {
    window.bsToast({ text: 'Chưa dịch được', icon: 'error', stay: true });
    await until(() => Swal.getHtmlContainer()?.textContent.includes('Chưa dịch được'));
    assert.equal(Swal.getHtmlContainer().textContent.trim(), 'Chưa dịch được');
    assert.ok(Swal.getHtmlContainer().querySelector('svg path[d^="M12 22C6.47715"]'));
    Swal.close();
});

test('while a toast that stays is up, the screen\'s own message is kept above it; the spot goes with the toast, closed or replaced', async () => {
    const over = () => document.documentElement.style.getPropertyValue('--toast-over');
    const toast = async (detail) => {
        document.dispatchEvent(new window.CustomEvent('bs-toast', { detail }));
        await until(() => Swal.getPopup()?.textContent.includes(detail.text));
    };
    await toast({ text: 'giữ chữ của họ', stay: true });
    await until(() => over() !== '');
    assert.match(over(), /^\d+px$/);
    await toast({ text: 'đã lưu' });
    assert.equal(over(), '');
    await toast({ text: 'giữ chữ rồi thay ngay', stay: true });
    await toast({ text: 'đã lưu lần nữa' });
    await wait(50);
    assert.equal(over(), '', 'one replaced before it had opened leaves nothing behind');
    await toast({ text: 'giữ chữ lần hai', stay: true });
    await until(() => over() !== '');
    Swal.getCloseButton().click();
    await until(() => over() === '');
});

test('a toast that grows lifts the screen\'s own message with it, until it is closed', async () => {
    const over = () => document.documentElement.style.getPropertyValue('--toast-over');
    document.dispatchEvent(new window.CustomEvent('bs-toast', { detail: { text: 'chữ sẽ xuống dòng', stay: true } }));
    await until(() => sizes.size === 1);
    Object.defineProperty(Swal.getPopup(), 'offsetHeight', { value: 90 });
    [...sizes][0].told();
    assert.equal(over(), '108px');
    Swal.getCloseButton().click();
    await until(() => over() === '');
    assert.equal(sizes.size, 0);
});

test('leaving the page: no toast is left in the page kept for Back, also one already closing', async () => {
    const kept = () => {
        document.dispatchEvent(new window.CustomEvent('livewire:navigating'));

        return document.documentElement.cloneNode(false).outerHTML + document.body.outerHTML; // not the library's stylesheet
    };
    for (const closing of [false, true]) {
        document.dispatchEvent(new window.CustomEvent('bs-toast', { detail: { text: 'giữ chữ của họ', stay: true } }));
        await until(() => sizes.size === 1);
        if (closing) {
            // a browser plays the closing animation, so the toast is still in the page after «close»
            const seen = globalThis.getComputedStyle;
            globalThis.getComputedStyle = dom.window.getComputedStyle = () => ({ getPropertyValue: () => '1' });
            Swal.close();
            globalThis.getComputedStyle = dom.window.getComputedStyle = seen;
            assert.ok(document.querySelector('.swal2-toast'));
        }
        const html = kept();
        assert.doesNotMatch(html, /swal2-toast|swal2-shown|giữ chữ của họ|--toast-over/);
        await wait(20);
        assert.equal(sizes.size, 0);
    }
});

test('leaving the page: no question is left in the page kept for Back, and it is answered as not confirmed', async () => {
    const kept = () => {
        document.dispatchEvent(new window.CustomEvent('livewire:navigating'));

        return document.documentElement.cloneNode(false).outerHTML + document.body.outerHTML;
    };
    for (const closed of [false, true]) {
        document.getElementById('open').focus();
        const answer = window.bsConfirm({ text: 'Bỏ vào Thùng rác?', closed });
        await until(() => Swal.getPopup()?.textContent.includes('Bỏ vào Thùng rác?'));
        const confirm = Swal.getConfirmButton();
        document.activeElement.blur();
        assert.doesNotMatch(kept(), /swal2-|Bỏ vào Thùng rác|aria-hidden="true"/);
        confirm.click();
        assert.equal(await answered(answer), false);
        await wait(30);
        assert.notEqual(document.activeElement.id, 'open', 'nothing is focused on a page being left');
    }
});

test('leaving the page: a question already on its way out goes too, with the answer it had', async () => {
    const { answer } = await ask();
    const seen = globalThis.getComputedStyle;
    // a browser plays the closing animation, so the question is still in the page after the press
    globalThis.getComputedStyle = dom.window.getComputedStyle = () => ({ getPropertyValue: () => '1' });
    Swal.clickCancel();
    globalThis.getComputedStyle = dom.window.getComputedStyle = seen;
    assert.ok(document.querySelector('.swal2-container'));
    document.dispatchEvent(new window.CustomEvent('livewire:navigating'));
    assert.equal(document.querySelector('.swal2-container'), null);
    assert.doesNotMatch(document.body.className + document.documentElement.className, /swal2-/);
    assert.equal(await answered(answer), false);
});

test('a page left while the library loads is not asked its question on the next one', async () => {
    const own = document.body;
    const answer = window.bsConfirm({ text: 'Của trang cũ?' });
    document.documentElement.replaceChild(own.cloneNode(true), own);
    assert.equal(await answered(answer), false);
    assert.equal(document.querySelector('.swal2-container'), null);
});

test('the box takes the colours of the colour scheme, outside any layer so that they win over SweetAlert2\'s own', () => {
    const css = readFileSync(new URL('../../resources/css/admin-unsaved.css', import.meta.url), 'utf8');
    const box = css.match(/^\.swal2-popup\.bs-swal \{[\s\S]*?^\}/m)?.[0] ?? '';
    for (const token of ['background: var(--color-surface)', 'color: var(--color-text)', 'color: var(--color-text-strong)']) {
        assert.ok(box.includes(token), token);
    }
});
