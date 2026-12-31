// The video card of the writing frame (resources/js/admin-rich-editor-video.js and its wiring in
// admin-rich-editor.js), over the real Jodit: what is stored keeps its form, the player never loads in
// the writing area, and «Lưu thay đổi» / «Xóa» act on the card that was pressed.
// `node --test tests/js/admin-rich-editor-video.test.mjs`.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('<!doctype html><html lang="vi"><body></body></html>', { url: 'https://a.test/', pretendToBeVisual: true });
const doc = window.document;
for (const name of Object.getOwnPropertyNames(window)) {
    if (!(name in globalThis)) {
        globalThis[name] = window[name];
    }
}
for (const name of ['window', 'document', 'Event', 'MouseEvent', 'KeyboardEvent', 'CustomEvent', 'EventTarget', 'navigator']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}
window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
window.ResizeObserver = globalThis.ResizeObserver = class {
    observe() {}

    unobserve() {}

    disconnect() {}
};
registerHooks({
    resolve: (name, context, next) => (name.endsWith('.css') ? { url: 'data:text/javascript,', format: 'module', shortCircuit: true } : next(name, context)),
});

const video = await import('../../resources/js/admin-rich-editor-video.js');
const { createRichEditors } = await import('../../resources/js/admin-rich-editor.js');
const { holdVideos, releaseVideos, videoCards, videoLine, cardBeside } = video;

const WORDS = { edit: 'Sửa video', remove: 'Xóa', removeTitle: 'Xóa video', autoplay: 'tự phát · tắt tiếng', loop: 'phát lại liên tục', noControls: 'ẩn thanh điều khiển', saved: 'đã sửa', removed: 'đã xóa', gone: 'không còn' };
const embed = (src, modifier = '') => `<div class="video-embed${modifier}"><iframe src="${src}" loading="lazy" allow="accelerometer; autoplay" allowfullscreen=""></iframe></div>`;
const YT = 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0';
const VIMEO = 'https://player.vimeo.com/video/123456789?autoplay=1&amp;muted=1&amp;loop=1&amp;h=abc123def0';
const OTHER = 'https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?rel=0&amp;controls=0';
const TEXT = `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(YT)}<p>Ba</p>`;

test('a held text gives back the stored one byte for byte, and no frame in it has an address to load', () => {
    for (const stored of [TEXT, embed(OTHER, ' video-embed--1x1'), '<p>chữ</p>', '<iframe src="https://www.youtube.com/embed/abcde"></iframe>', embed('https://evil.test/x')]) {
        assert.equal(releaseVideos(holdVideos(stored, WORDS)), stored);
    }
    const held = holdVideos(TEXT, WORDS);
    assert.equal(holdVideos(held, WORDS), held);
    const box = doc.createElement('div');
    box.innerHTML = held;
    assert.equal(videoCards(box).length, 3);
    assert.equal(box.querySelectorAll('iframe').length, 0);
});

test('the line of a card names the provider and only the options that are on', () => {
    assert.equal(videoLine(YT, 'video-embed', WORDS), 'YouTube · 16:9');
    assert.equal(videoLine(VIMEO.replaceAll('&amp;', '&'), 'video-embed video-embed--4x3', WORDS), 'Vimeo · tự phát · tắt tiếng · phát lại liên tục · 4:3');
    assert.equal(videoLine(OTHER.replaceAll('&amp;', '&'), 'video-embed video-embed--1x1', WORDS), 'YouTube · ẩn thanh điều khiển · 1:1');
});

// ── the whole frame, as the page draws it ──
const toasts = [];
doc.addEventListener('bs-toast', (e) => toasts.push(e.detail.text));
const listeners = {};
const calls = [];
window.Livewire = {
    on: (name, fn) => (listeners[name] = fn),
    find: (id) => ({ openVideoEdit: (...args) => calls.push([id, ...args]) }),
};

const page = (value) => `<div wire:id="c1">
  <div data-rte="bodyHtml" data-rte-words='${JSON.stringify({ video: WORDS, blocks: {} })}'>
    <div class="rte-frame"><div class="rte-tbw"><div class="rte-tbs"><button data-rte-arr="-1"></button><button data-rte-arr="1"></button><div class="rte-tb"><span class="rte-gk"></span></div></div>
      <button data-rte-toggle><span class="rte-tgl-t"></span></button></div>
      <button data-rte-cmd="undo"></button>
      <textarea data-rich-editor data-rich-target="bodyHtml">${value.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</textarea>
      <button data-rte-tag></button><strong data-rte-n="chars"></strong><strong data-rte-n="words"></strong><strong data-rte-n="read"></strong></div>
    <dialog data-rte-sheet></dialog><dialog data-rte-link><input data-rte-link-in><p data-rte-link-note></p></dialog>
    <dialog data-rte-chars></dialog><dialog data-rte-img><input data-rte-img-link><input data-rte-img-alt><input data-rte-img-caption></dialog>
    <input type="color" data-rte-custom>
  </div>
  <input type="hidden" data-rich-sync="bodyHtml">
</div>`;

let frames = null;

function mount(value = TEXT) {
    frames?.destroy();
    doc.body.innerHTML = page(value);
    frames = createRichEditors(doc);
    const carrier = doc.querySelector('[data-rich-sync]');
    carrier.value = value;
    let inputs = 0;
    carrier.addEventListener('input', () => inputs++);
    const body = doc.querySelector('.jodit-wysiwyg');

    // what the writing area holds, as the text it stands for
    return { body, carrier, inputs: () => inputs, text: () => releaseVideos(body.innerHTML) };
}

const key = (el, k) => el.dispatchEvent(new window.KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true }));
const click = (el) => el.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
const wait = () => new Promise((ok) => setTimeout(ok, 400));
const caret = (node, offset) => {
    const range = doc.createRange();
    range.setStart(node, offset);
    range.collapse(true);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);

    return range;
};
const undo = async () => {
    click(doc.querySelector('[data-rte-cmd="undo"]'));
    await wait();
};

beforeEach(() => {
    toasts.length = 0;
    calls.length = 0;
});

test('opening a post and touching nothing changes nothing, and no player loads in the writing area', async () => {
    const at = mount();
    await wait();
    assert.equal(videoCards(at.body).length, 3);
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
    assert.equal(at.body.querySelectorAll('jodit').length, 0);
    assert.equal(at.text(), TEXT);
    click(at.body.querySelector('p'));
    at.body.dispatchEvent(new window.Event('blur'));
    await wait();
    assert.equal(at.carrier.value, TEXT);
    assert.equal(at.inputs(), 0);
});

test('a press on a card asks the server with that frame’s address and shape, and takes the right one of two alike', async () => {
    const at = mount();
    await wait();
    const [first, second, third] = videoCards(at.body);
    click(second);
    assert.deepEqual(calls.at(-1).slice(2), [VIMEO.replaceAll('&amp;', '&'), 'video-embed video-embed--4x3']);
    click(third);
    const [id, token, src] = calls.at(-1);
    assert.equal(id, 'c1');
    assert.equal(src, YT);

    listeners['admin-editor-replace-video']({ edit: token - 1, html: null });
    assert.equal(videoCards(at.body).length, 3, 'an answer to an older press changes nothing');

    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER) });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(OTHER)}<p>Ba</p>`);
    assert.ok(videoCards(at.body)[0] === first, 'the twin is left alone');
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
    assert.deepEqual(toasts, [WORDS.saved]);

    await undo();
    assert.equal(at.carrier.value, TEXT);
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
});

test('«Xóa video», «Xóa» on the card and the keys take out exactly that video, and undo brings it back', async () => {
    const without = `<p>Một</p><p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(YT)}<p>Ba</p>`;
    const ways = {
        dialog: (at) => {
            click(videoCards(at.body)[0]);
            listeners['admin-editor-replace-video']({ edit: calls.at(-1)[1], html: null });
        },
        press: (at) => {
            const del = videoCards(at.body)[0].querySelector('[data-bs-card-del]');
            assert.ok(del, videoCards(at.body)[0].outerHTML);
            click(del);
        },
        focused: (at) => key(videoCards(at.body)[0], 'Delete'),
        backspace: (at) => {
            const p = at.body.querySelectorAll('p')[1];
            caret(p.firstChild, 0);
            key(p, 'Backspace');
        },
        forward: (at) => {
            const p = at.body.querySelector('p');
            caret(p.firstChild, p.textContent.length);
            key(p, 'Delete');
        },
    };
    for (const [name, way] of Object.entries(ways)) {
        const at = mount();
        await wait();
        way(at);
        await wait();
        assert.equal(at.carrier.value, without, name);
        await undo();
        assert.equal(at.carrier.value, TEXT, name);
    }
});

test('Backspace inside words, or past a picture, leaves the video alone', () => {
    const box = doc.createElement('div');
    box.innerHTML = holdVideos(`${embed(YT)}<p>Hai<img src="/a.png"></p>`, WORDS);
    doc.body.replaceChildren(box);
    const p = box.querySelector('p');
    assert.equal(cardBeside(box, caret(p.firstChild, 1), 'Backspace'), null);
    assert.equal(cardBeside(box, caret(p, 2), 'Backspace'), null);
    assert.ok(cardBeside(box, caret(p.firstChild, 0), 'Backspace') === videoCards(box)[0]);
    assert.ok(cardBeside(box, caret(box, 1), 'Backspace') === videoCards(box)[0]);
});

test('Enter and Space open the focused card; a closed dialog gives the focus back to it', async () => {
    const at = mount();
    await wait();
    const card = videoCards(at.body)[2];
    assert.equal(card.tabIndex, 0);
    key(card, 'Enter');
    key(card, ' ');
    assert.equal(calls.length, 2);
    listeners['admin-editor-video-closed']();
    assert.ok(doc.activeElement === card);
});

test('a frame redrawn under an open dialog finds the video in the same text, and says so when the text is another', async () => {
    let at = mount();
    await wait();
    click(videoCards(at.body)[2]);
    let token = calls.at(-1)[1];
    at = mount();
    await wait();
    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER) });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(OTHER)}<p>Ba</p>`);

    at = mount();
    await wait();
    click(videoCards(at.body)[0]);
    token = calls.at(-1)[1];
    const newer = `<p>Khác</p>${embed(YT)}`;
    listeners['admin-editor-set-html']({ target: 'bodyHtml', html: newer });
    toasts.length = 0;
    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER) });
    await wait();
    assert.equal(at.text(), newer);
    assert.deepEqual(toasts, [WORDS.gone]);
});

test('a video put in goes in as a card, with a paragraph after it to write on', async () => {
    const at = mount('<p>Một</p>');
    await wait();
    caret(at.body.querySelector('p').firstChild, 3);
    at.body.focus();
    listeners['admin-editor-insert-html']({ html: embed(YT) });
    await wait();
    assert.equal(videoCards(at.body).length, 1);
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
    assert.ok(at.carrier.value.includes(embed(YT)), at.carrier.value);
    assert.equal(videoCards(at.body)[0].nextElementSibling?.tagName, 'P');
});

test('a card copied out of the writing area is pasted as the stored text', () => {
    assert.equal(video.videoEvents(WORDS).processPaste(null, holdVideos(embed(YT), WORDS)), embed(YT));
});
