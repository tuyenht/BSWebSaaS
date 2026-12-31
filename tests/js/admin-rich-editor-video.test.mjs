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
const { createRichEditors, proseAreas } = await import('../../resources/js/admin-rich-editor.js');
const { holdVideos, releaseVideos, videoCards, videoLine, cardBeside } = video;

const WORDS = { edit: 'Sửa video', remove: 'Xóa', removeTitle: 'Xóa video', autoplay: 'tự phát · tắt tiếng', loop: 'phát lại liên tục', noControls: 'ẩn thanh điều khiển', removed: 'đã xóa' };
// the words that come with the server's answer
const SAID = { saved: 'đã sửa', gone: 'không còn' };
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

const page = (value, area = '') => `<div wire:id="c1">
  <div data-rte="bodyHtml" data-rte-words='${JSON.stringify({ video: WORDS, blocks: {} })}'>
    <div class="rte-frame"><div class="rte-tbw"><div class="rte-tbs"><button data-rte-arr="-1"></button><button data-rte-arr="1"></button><div class="rte-tb"><span class="rte-gk"></span></div></div>
      <button data-rte-toggle><span class="rte-tgl-t"></span></button></div>
      <button data-rte-cmd="undo"></button>
      <textarea data-rich-editor${area} data-rich-target="bodyHtml">${value.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</textarea>
      <button data-rte-tag></button><strong data-rte-n="chars"></strong><strong data-rte-n="words"></strong><strong data-rte-n="read"></strong></div>
    <dialog data-rte-sheet></dialog><dialog data-rte-link><input data-rte-link-in><p data-rte-link-note></p></dialog>
    <dialog data-rte-chars></dialog><dialog data-rte-img><input data-rte-img-link><input data-rte-img-alt><input data-rte-img-caption></dialog>
    <input type="color" data-rte-custom>
  </div>
  <input type="hidden" data-rich-sync="bodyHtml">
</div>`;

let frames = null;

function mount(value = TEXT, area = '') {
    frames?.destroy();
    doc.body.innerHTML = page(value, area);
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

    listeners['admin-editor-replace-video']({ edit: token - 1, html: null, ...SAID });
    assert.equal(videoCards(at.body).length, 3, 'an answer to an older press changes nothing');

    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER), ...SAID });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(OTHER)}<p>Ba</p>`);
    assert.ok(videoCards(at.body)[0] === first, 'the twin is left alone');
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
    assert.deepEqual(toasts, [SAID.saved]);

    await undo();
    assert.equal(at.carrier.value, TEXT);
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
});

test('«Xóa video», «Xóa» on the card and the keys take out exactly that video, and undo brings it back', async () => {
    const without = `<p>Một</p><p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(YT)}<p>Ba</p>`;
    const ways = {
        dialog: (at) => {
            click(videoCards(at.body)[0]);
            listeners['admin-editor-replace-video']({ edit: calls.at(-1)[1], html: null, ...SAID });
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
    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER), ...SAID });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(OTHER)}<p>Ba</p>`);

    at = mount();
    await wait();
    click(videoCards(at.body)[0]);
    token = calls.at(-1)[1];
    const newer = `<p>Khác</p>${embed(YT)}`;
    listeners['admin-editor-set-html']({ target: 'bodyHtml', html: newer });
    toasts.length = 0;
    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER), ...SAID });
    await wait();
    assert.equal(at.text(), newer);
    assert.deepEqual(toasts, [SAID.gone]);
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

// ── the keys, the caret and the clipboard ──
const one = (id) => embed(`https://www.youtube-nocookie.com/embed/${id.repeat(11)}?rel=0`);
const [A, B, C] = ['A', 'B', 'C'].map(one);
const PLAYLIST = embed('https://www.youtube-nocookie.com/embed/videoseries?list=PLabcdefghij');
const code = { Backspace: 8, Delete: 46, Enter: 13 };

/** A frame with the caret where the text has «¦»; its text no longer has the mark. */
async function mountAt(marked) {
    const stored = marked.replace('¦', '');
    const at = mount(stored);
    await new Promise((ok) => setTimeout(ok, 20));
    // the mark's place, found in a second copy of the held text
    const twin = doc.createElement('div');
    twin.innerHTML = holdVideos(marked, WORDS);
    const walker = doc.createTreeWalker(twin, window.NodeFilter.SHOW_TEXT);
    while (!walker.nextNode().data.includes('¦'));
    let node = walker.currentNode;
    let offset = node.data.indexOf('¦');
    node.data = node.data.replace('¦', '');
    if (!node.data) {
        offset = [...node.parentNode.childNodes].indexOf(node);
        node = node.parentNode;
        node.childNodes[offset].remove();
    }
    const path = [];
    for (let n = node; n !== twin; n = n.parentNode) {
        path.unshift([...n.parentNode.childNodes].indexOf(n));
    }
    at.body.focus();
    caret(path.reduce((n, i) => n.childNodes[i], at.body), offset);
    doc.dispatchEvent(new window.Event('selectionchange'));

    return { ...at, stored };
}

const here = () => window.getSelection().getRangeAt(0);
const place = () => (here().startContainer.nodeType === 3 ? here().startContainer.parentElement : here().startContainer);
const inCard = () => !!place().closest('.video-embed');
const press = (k) => {
    place().dispatchEvent(new window.KeyboardEvent('keydown', { key: k, code: k, keyCode: code[k], which: code[k], bubbles: true, cancelable: true }));
};
const videosIn = (html) => (html.match(/embed\/(\w)/g) || []).map((m) => m.at(-1)).join('');

test('Backspace and Delete take a video from the place right beside it', async () => {
    const taken = {
        'start of the text after it': ['Backspace', `${A}<p>¦Hai</p>`],
        'in bold there': ['Backspace', `${A}<p><strong>¦Hai</strong></p>`],
        'end of the text before it': ['Delete', `<p>Một¦</p>${A}<p>Hai</p>`],
        'in its own list item': ['Delete', `<ul><li>Hai¦${A}</li><li>Ba</li></ul>`],
    };
    for (const [name, [k, text]] of Object.entries(taken)) {
        const at = await mountAt(text);
        press(k);
        await wait();
        assert.equal(at.carrier.value, at.stored.replace(A, ''), name);
        assert.deepEqual(toasts.splice(0), [WORDS.removed], name);
    }
});

test('Backspace and Delete leave a video when anything at all stands between it and the caret', async () => {
    const kept = {
        'a kept space between': ['Backspace', `${A}<p>&nbsp;¦Hai</p>`],
        'a plain space between': ['Backspace', `${A}<p>Hai</p><p> ¦<b>x</b></p>`],
        'a line break between': ['Backspace', `${A}<p><br>¦Hai</p>`],
        'a line break before it': ['Delete', `<p>Một¦<br></p>${A}<p>Hai</p>`],
        'a space before it': ['Delete', `<p>Một¦&nbsp;</p>${A}<p>Hai</p>`],
        'the second item of a list': ['Backspace', `${A}<ul><li>Một</li><li>¦Hai</li></ul>`],
        'an item of the list before it': ['Delete', `<ul><li>Một</li><li>Hai¦</li></ul>${A}`],
        'an empty cell': ['Backspace', `${A}<table><tbody><tr><td><br></td><td>x</td></tr><tr><td><br></td><td>¦y</td></tr></tbody></table>`],
        'the last cell before it': ['Delete', `<table><tbody><tr><td>x</td><td>y¦</td></tr></tbody></table>${A}`],
        'a rule between': ['Backspace', `${A}<hr><p>¦Hai</p>`],
        'a picture between': ['Backspace', `${A}<p><img src="/a.png">¦Hai</p>`],
        'the middle of a word': ['Backspace', `${A}<p>Ha¦i</p>`],
    };
    for (const [name, [k, text]] of Object.entries(kept)) {
        const at = await mountAt(text);
        press(k);
        assert.equal(videosIn(at.text()), 'A', name);
        assert.deepEqual(toasts, [], name);
        assert.equal(inCard(), false, name);
    }
});

test('a key takes one video of two that touch', async () => {
    const at = await mountAt(`<p>Một</p>${A}${B}<p>¦Hai</p>`);
    press('Backspace');
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${A}<p>Hai</p>`);
});

test('after a video is taken out the caret is with the text beside it, and the next video goes there', async () => {
    const top = '<p>Đầu</p><p>Giữa</p>';
    // [the text, which video, the text the caret is on, the stored text once C is put in]
    const places = {
        'text after it': [`${top}${A}<p>Ba</p>`, 0, 'Ba', `${top}${C}<p>Ba</p>`],
        'the last thing': [`${top}${A}`, 0, 'Giữa', `${top}${C}<p><br></p>`],
        'the first of two': [`${top}${A}${B}<p>Ba</p>`, 0, 'Giữa', `${top}${C}<p><br></p>${B}<p>Ba</p>`],
        'the first thing': [`${A}<p>Ba</p>`, 0, 'Ba', `${C}<p>Ba</p>`],
        'the only thing': [A, 0, '', `${C}<p><br></p>`],
        'one of only two': [A + B, 1, '', `${A}${C}<p><br></p>`],
        'in a list item': [`<p>Đầu</p><ul><li>x${A}</li><li>y</li></ul>`, 0, 'x', `<p>Đầu</p><ul><li>x${C}<p><br></p></li><li>y</li></ul>`],
    };
    const ways = {
        press: (card) => click(card.querySelector('[data-bs-card-del]')),
        dialog: (card) => {
            click(card);
            listeners['admin-editor-replace-video']({ edit: calls.at(-1)[1], html: null, ...SAID });
        },
        key: (card) => key(card, 'Delete'),
    };
    for (const [name, [text, n, words, then]] of Object.entries(places)) {
        // every way ends in the same removal: all of them once, then one
        for (const [way, take] of Object.entries(ways).slice(0, name === 'text after it' ? 3 : 1)) {
            const at = mount(text);
            await new Promise((ok) => setTimeout(ok, 20));
            take(videoCards(at.body)[n]);
            await wait();
            assert.equal(place().textContent.replace(/[\u200B\uFEFF]/g, ''), words, `${name}, ${way}`);
            assert.equal(inCard(), false, `${name}, ${way}`);
            listeners['admin-editor-insert-html']({ html: C });
            await wait();
            assert.equal(at.carrier.value, then, `${name}, ${way}`);
            assert.equal(inCard(), false, `${name}, ${way}`);
        }
    }
});

test('a video put in parts the line it is put into, and never lands in another video’s box', async () => {
    const at = await mountAt('<p>Một¦ hai</p>');
    listeners['admin-editor-insert-html']({ html: A });
    listeners['admin-editor-insert-html']({ html: B });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${A}${B}<p> hai</p>`);
    assert.equal(videoCards(at.body).length, 2);

    // a caret the browser leaves inside a card
    const other = mount(`<p>Một</p>${A}<p>Hai</p>`);
    await wait();
    other.body.focus();
    caret(videoCards(other.body)[0], 0);
    listeners['admin-editor-insert-html']({ html: B });
    await wait();
    assert.equal(other.carrier.value, `<p>Một</p>${A}${B}<p>Hai</p>`);
});

test('a box with words, a picture or a second video in it is no card: all of it stays, untouched and after an edit', async () => {
    const player = A.slice('<div class="video-embed">'.length, -'</div>'.length);
    const boxes = [
        `<div class="video-embed">${player}chữ gõ nhầm chỗ</div>`,
        `<div class="video-embed">${player}<p>Một dòng</p><img src="/a.png"></div>`,
        `<div class="video-embed video-embed--4x3">${player}${B.slice('<div class="video-embed">'.length)}`,
        `<div class="video-embed">${player}${B}</div>`,
    ];
    for (const box of boxes) {
        const text = `<p>Một</p>${box}<p>Hai</p>`;
        assert.equal(releaseVideos(holdVideos(text, WORDS)), text);
        const at = mount(text);
        await wait();
        assert.equal(at.carrier.value, text);
        assert.equal(at.inputs(), 0);
        const outer = at.body.querySelector('.video-embed');
        assert.equal(outer.hasAttribute('data-bs-card'), false);
        assert.equal(outer.hasAttribute('data-bs-mixed'), true, 'marked for the styles that show all of it');
        click(outer);
        assert.equal(calls.length, 0);
        at.body.querySelector('p').append('!');
        at.body.dispatchEvent(new window.Event('input', { bubbles: true }));
        await wait();
        const now = at.carrier.value;
        assert.ok(now.startsWith('<p>Một!</p>'), now);
        assert.equal(videosIn(now), videosIn(text));
        assert.equal(doc.createRange().createContextualFragment(now).textContent, doc.createRange().createContextualFragment(text).textContent.replace('Một', 'Một!'));
        assert.equal(now.includes('data-bs-'), false);
    }
});

test('a playlist, a channel’s live page and a player of another host stay plain frames', async () => {
    const plain = [
        PLAYLIST,
        embed('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?list=PLabcdefghij'),
        embed('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?playlist=aaaaaaaaaaa,bbbbbbbbbbb'),
        embed('https://www.youtube.com/embed/live_stream?channel=UCabcdefghij'),
        embed('https://evil.test/embed/x'),
    ];
    for (const box of plain) {
        assert.equal(holdVideos(box, WORDS), box);
        const at = mount(`<p>Một</p>${box}`);
        await wait();
        assert.equal(videoCards(at.body).length, 0);
        assert.equal(at.carrier.value, `<p>Một</p>${box}`);
        assert.equal(at.inputs(), 0);
    }
    // a video that repeats is its own playlist
    assert.ok(holdVideos(embed('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?loop=1&amp;playlist=SxwkhMy4Ywo'), WORDS).includes('data-bs-card'));
});

/** A clipboard event as the browser fires it: the page reads and writes the same data. */
function clip(el, type, data = {}) {
    const event = new window.Event(type, { bubbles: true, cancelable: true });
    const store = { getData: (t) => data[t] || '', setData: (t, v) => (data[t] = v), get types() { return Object.keys(data); }, files: [], items: [] };
    Object.defineProperty(event, 'clipboardData', { value: store });
    Object.defineProperty(event, 'dataTransfer', { value: store });
    el.dispatchEvent(event);

    return data;
}
const choose = (from, to) => {
    const range = doc.createRange();
    range.setStartBefore(from);
    range.setEndAfter(to);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
};

test('text with a video in it is cut or copied and pasted with the video, through the editor’s own paste', async () => {
    const shaped = one('A').replace('video-embed"', 'video-embed video-embed--4x3"');
    const text = `<p>Một</p>${shaped}<p>Hai</p><p>Ba</p>`;
    for (const type of ['copy', 'cut']) {
        const at = mount(text);
        await wait();
        const lines = [...at.body.querySelectorAll('p')];
        at.body.focus();
        choose(lines[0], lines[1]);
        const data = clip(lines[0], type);
        assert.ok(data['text/html'].includes(shaped), `${type}: ${data['text/html']}`);
        assert.equal(data['text/html'].includes('data-bs-'), false);
        await wait();
        assert.equal(videosIn(at.text()), type === 'cut' ? '' : 'A');

        const last = [...at.body.querySelectorAll('p')].at(-1);
        caret(last.firstChild, last.textContent.length);
        clip(last, 'paste', data);
        await wait();
        const now = at.carrier.value;
        assert.equal(videosIn(now), type === 'cut' ? 'A' : 'AA', now);
        assert.equal(videoCards(at.body).length, type === 'cut' ? 1 : 2);
        assert.ok(now.lastIndexOf('video-embed--4x3') > now.indexOf('Ba'), now);
        assert.equal(/data-bs-|<jodit|bs-video/.test(now), false, now);
        assert.equal(inCard(), false);
    }
});

test('deleting every word of a text leaves its videos where they are', async () => {
    for (const [name, text, then] of [
        ['after them', `<p>Một</p>${A}${B}`, `<p><br></p>${A}${B}`],
        ['before them', `${A}<p>Hai</p>`, `${A}<p><br></p>`],
    ]) {
        for (const way of ['Delete', 'Backspace', 'command']) {
            const at = mount(text);
            await wait();
            const p = at.body.querySelector('p');
            at.body.focus();
            const range = doc.createRange();
            range.selectNodeContents(p.firstChild);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
            if (way === 'command') {
                Object.values((await import('jodit')).Jodit.instances).at(-1).execCommand('delete');
            } else {
                press(way);
            }
            await wait();
            assert.equal(at.carrier.value, then, `${name}, ${way}`);
            await undo();
            assert.equal(at.carrier.value, text, `${name}, ${way}`);
        }
    }
});

test('a pasted video keeps only what a player needs', async () => {
    const at = await mountAt('<p>Một¦</p>');
    clip(place(), 'paste', { 'text/html': `<div class="video-embed x" onclick="a()"><iframe src="https://www.youtube-nocookie.com/embed/AAAAAAAAAAA" onload="b()" srcdoc="c" style="position:fixed" allowfullscreen=""></iframe></div>` });
    await wait();
    assert.ok(at.carrier.value.includes('<div class="video-embed"><iframe src="https://www.youtube-nocookie.com/embed/AAAAAAAAAAA" allowfullscreen=""></iframe></div>'), at.carrier.value);
    assert.equal(/onclick|onload|srcdoc|position/.test(at.carrier.value), false);
});

test('a selection dragged out carries the video in its stored form', async () => {
    const at = mount(`<p>Một</p>${A}<p>Hai</p>`);
    await wait();
    const lines = at.body.querySelectorAll('p');
    at.body.focus();
    choose(lines[0], lines[1]);
    assert.ok(clip(lines[0], 'dragstart')['text/html'].includes(A));
});

test('while the text may not be written in, a press and a key on a card do nothing', async () => {
    const { Jodit } = await import('jodit');
    const text = `<p>Một</p>${A}<p>Hai</p>`;
    for (const lock of ['readonly', 'disabled', 'read-only later']) {
        const at = mount(text, lock === 'read-only later' ? '' : ` ${lock}`);
        if (lock === 'read-only later') {
            Object.values(Jodit.instances).at(-1).setReadOnly(true);
        }
        await wait();
        const [card] = videoCards(at.body);
        click(card);
        click(card.querySelector('[data-bs-card-del]'));
        key(card, 'Enter');
        key(card, 'Delete');
        await wait();
        assert.equal(calls.length, 0, lock);
        assert.deepEqual(toasts, [], lock);
        assert.equal(at.text(), text, lock);
        assert.equal(at.carrier.value, text, lock);
    }
});

test('the source view shows the stored form, and what is written there comes back as a card', async () => {
    const { Jodit } = await import('jodit');
    const at = mount(`<p>Một</p>${A}`);
    await wait();
    const editor = Object.values(Jodit.instances).at(-1);
    editor.setMode(Jodit.constants.MODE_SOURCE);
    await wait();
    assert.equal(editor.value, `<p>Một</p>${A}`);
    const area = doc.querySelector('.jodit-source textarea, textarea.jodit-source__mirror');
    assert.equal(area.value, `<p>Một</p>${A}`);
    area.value = `<p>Hai</p>${B}<p>Ba</p>`;
    area.dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait();
    editor.setMode(Jodit.constants.MODE_WYSIWYG);
    await wait();
    assert.equal(videoCards(at.body).length, 1);
    assert.equal(at.carrier.value, `<p>Hai</p>${B}<p>Ba</p>`);
});

test('the page builder’s text areas know no cards: a video there is a plain frame, and the text stays as it was', async () => {
    const text = `<p>Chữ</p>${A}`;
    doc.body.innerHTML = '<div id="root"><div data-pv-card><button type="button" data-pv-cmd="bold"></button><div data-pv-area></div><input type="hidden" data-pv-sync></div></div>';
    const root = doc.getElementById('root');
    const field = root.querySelector('[data-pv-sync]');
    root.firstElementChild.dataset.pvNow = text;
    field.value = text;
    const engine = proseAreas(root);
    await wait();
    const body = root.querySelector('.jodit-wysiwyg');
    assert.equal(videoCards(body).length, 0);
    assert.equal(body.querySelectorAll('jodit-media').length, 0);
    // the wrapper that gives a player its drag handles there
    assert.equal(body.querySelector('iframe').parentElement.nodeName, 'JODIT');
    assert.equal(field.value, text);
    engine.destroy();
});
