// A page with one writing frame over the real Jodit, and what a writer does in it: the shared set-up of the tests of
// the video card, admin-rich-editor-video.test.mjs, …-carry.test.mjs and …-ticket.test.mjs.
import { registerHooks } from 'node:module';
import { beforeEach } from 'node:test';
import { JSDOM } from 'jsdom';

export const { window } = new JSDOM('<!doctype html><html lang="vi"><body></body></html>', { url: 'https://a.test/', pretendToBeVisual: true });
export const doc = window.document;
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

export const video = await import('../../resources/js/admin-rich-editor-video.js');
export const { createRichEditors, proseAreas } = await import('../../resources/js/admin-rich-editor.js');
const { holdVideos, releaseVideos } = video;

export const WORDS = { edit: 'Sửa video', remove: 'Xóa', removeTitle: 'Xóa video', autoplay: 'tự phát · tắt tiếng', loop: 'phát lại liên tục', noControls: 'ẩn thanh điều khiển', removed: 'đã xóa' };
// the words that come with the server's answer
export const SAID = { saved: 'đã sửa', gone: 'không còn' };
export const embed = (src, modifier = '') => `<div class="video-embed${modifier}"><iframe src="${src}" loading="lazy" allow="accelerometer; autoplay" allowfullscreen=""></iframe></div>`;
export const YT = 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0';
export const VIMEO = 'https://player.vimeo.com/video/123456789?autoplay=1&amp;muted=1&amp;loop=1&amp;h=abc123def0';
export const OTHER = 'https://www.youtube-nocookie.com/embed/aaaaaaaaaaa?rel=0&amp;controls=0';
export const TEXT = `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(YT)}<p>Ba</p>`;

// ── the whole frame, as the page draws it ──
export const toasts = [];
doc.addEventListener('bs-toast', (e) => toasts.push(e.detail.text));
export const listeners = {};
export const calls = [];
window.Livewire = {
    on: (name, fn) => (listeners[name] = fn),
    find: (id) => ({ openVideoEdit: (...args) => calls.push([id, ...args]) }),
};

const page = (value, area = '') => `<div wire:id="c1">
  <div data-rte="bodyHtml" data-rte-words='${JSON.stringify({ video: WORDS, blocks: {} })}'>
    <div class="rte-frame"><div class="rte-tbw"><div class="rte-tbs"><button data-rte-arr="-1"></button><button data-rte-arr="1"></button><div class="rte-tb"><span class="rte-gk"></span></div></div>
      <button data-rte-toggle><span class="rte-tgl-t"></span></button></div>
      <button data-rte-cmd="undo"></button><button data-rte-cmd="embedVideo"></button>
      <textarea data-rich-editor${area} data-rich-target="bodyHtml">${value.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</textarea>
      <button data-rte-tag></button><strong data-rte-n="chars"></strong><strong data-rte-n="words"></strong><strong data-rte-n="read"></strong></div>
    <dialog data-rte-sheet></dialog><dialog data-rte-link><input data-rte-link-in><p data-rte-link-note></p></dialog>
    <dialog data-rte-chars></dialog><dialog data-rte-img><input data-rte-img-link><input data-rte-img-alt><input data-rte-img-caption></dialog>
    <input type="color" data-rte-custom>
  </div>
  <input type="hidden" data-rich-sync="bodyHtml"><button data-rich-action="video"></button>
</div>`;

let frames = null;

export function mount(value = TEXT, area = '') {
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

export const key = (el, k) => el.dispatchEvent(new window.KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true }));
export const click = (el) => el.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
/** A press with the mouse: `detail` counts the clicks, three for a triple click. */
export const down = (el, { button = 0, detail = 1 } = {}) => el.dispatchEvent(new window.MouseEvent('mousedown', { button, detail, bubbles: true, cancelable: true }));
export const ctrlA = (el) => el.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'a', code: 'KeyA', ctrlKey: true, bubbles: true, cancelable: true }));
// past the 100 ms after which the engine hands its text on; short, as CI ends a test file after 60 s
export const wait = () => new Promise((ok) => setTimeout(ok, 150));
export const drawn = () => new Promise((ok) => setTimeout(ok, 20));
export const caret = (node, offset) => {
    const range = doc.createRange();
    range.setStart(node, offset);
    range.collapse(true);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);

    return range;
};
export const undo = async () => {
    click(doc.querySelector('[data-rte-cmd="undo"]'));
    await wait();
};

beforeEach(() => {
    toasts.length = 0;
    calls.length = 0;
});

// ── the keys, the caret and the clipboard ──
export const one = (id) => embed(`https://www.youtube-nocookie.com/embed/${id.repeat(11)}?rel=0`);
export const [A, B, C] = ['A', 'B', 'C'].map(one);
export const PLAYLIST = embed('https://www.youtube-nocookie.com/embed/videoseries?list=PLabcdefghij');
const code = { Backspace: 8, Delete: 46, Enter: 13 };

/** A frame with the caret where the text has «¦»; its text no longer has the mark. */
export async function mountAt(marked) {
    const stored = marked.replace('¦', '');
    const at = mount(stored);
    await drawn();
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

export const here = () => window.getSelection().getRangeAt(0);
export const place = () => (here().startContainer.nodeType === 3 ? here().startContainer.parentElement : here().startContainer);
export const inCard = () => !!place().closest('.video-embed');
export const press = (k) => {
    place().dispatchEvent(new window.KeyboardEvent('keydown', { key: k, code: k, keyCode: code[k], which: code[k], bubbles: true, cancelable: true }));
};
export const videosIn = (html) => (html.match(/embed\/(\w)/g) || []).map((m) => m.at(-1)).join('');

// The browser's own cut, which jsdom has not: the lines chosen become one, with the caret in it.
function browserCut() {
    const range = here();
    const [first, last] = [range.startContainer, range.endContainer].map((node) => (node.nodeType === 3 ? node.parentElement : node).closest('p, h1, h2, li, td'));
    range.deleteContents();
    if (last !== first) {
        first.append(...last.childNodes);
        last.remove();
    }
    if (!first.textContent) {
        first.replaceChildren(doc.createElement('br'));
        caret(first, 0);
    }
    first.dispatchEvent(new window.Event('input', { bubbles: true }));
}

/** A clipboard event as the browser fires it: the page reads and writes the same data; a cut it lets through is the browser's. */
export function clip(el, type, data = {}) {
    const event = new window.Event(type, { bubbles: true, cancelable: true });
    const store = { getData: (t) => data[t] || '', setData: (t, v) => (data[t] = v), get types() { return Object.keys(data); }, files: [], items: [] };
    Object.defineProperty(event, 'clipboardData', { value: store });
    Object.defineProperty(event, 'dataTransfer', { value: store });
    if (el.dispatchEvent(event) && type === 'cut' && el.closest('[contenteditable="true"]') && !here().collapsed) {
        browserCut();
    }

    return data;
}
export const engine = async () => Object.values((await import('jodit')).Jodit.instances).at(-1);
/** The text chosen between two places, each as [the words it is in, how far into them]. */
export const chooseText = (body, [from, at], [to, end]) => {
    const words = (text) => {
        const walker = doc.createTreeWalker(body, window.NodeFilter.SHOW_TEXT);
        while (!walker.nextNode().data.includes(text));

        return walker.currentNode;
    };
    const range = doc.createRange();
    range.setStart(words(from), at);
    range.setEnd(words(to), end);
    body.focus();
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
};
export const choose = (from, to) => {
    const range = doc.createRange();
    range.setStartBefore(from);
    range.setEndAfter(to);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
};

// what stands in the box of a stored video, and the ticket this page gives for it
export const insideOf = (stored) => stored.slice(stored.indexOf('>') + 1, -'</div>'.length);
export const ticketOf = (stored) => /data-bs-card="([^"]*)"/.exec(holdVideos(stored, WORDS))[1];

// What a drop does: the piece is put into the text with its attributes, past the engine's own cleaning.
export const dropped = async (at, piece) => {
    const box = doc.createElement('div');
    box.innerHTML = piece;
    const [node] = box.childNodes;
    let times = 0;
    const own = node.replaceChildren;
    node.replaceChildren = function (...parts) {
        if (++times > 5) {
            throw new Error('drawn again and again');
        }
        own.apply(this, parts);
    };
    at.body.append(node);
    await drawn();

    return times;
};
