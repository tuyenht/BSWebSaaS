// The shared writing frame (lazy chunk, mounted from app.js on any admin page that carries a
// [data-rich-editor] textarea). ONE call-site contract, zero per-page config:
//
//   <x-bs-admin::rich-editor target="description" :value="$description" />
//
// The Blade component renders the frame of design 06: a one-row formatting bar (the everyday
// buttons, the rest behind «Thêm công cụ»), the writing area and a footer with the block under the
// caret and the counts. This module drives that markup and uses Jodit only as the editing engine
// (its own toolbar and status bar are off): commands, paste cleaning, undo, the table and image
// handles, the source view.
//
// Livewire 4 bridge (verified against v4.3.3 source). Component writes stay DOM-only on
// purpose: Livewire.find(id) returns the $wire proxy itself, and $wire.$set(name, value,
// live = true) defaults to LIVE — a network round-trip per keystroke — so editors never
// talk to $wire directly:
//   · content OUT: mirror HTML into the component's hidden [data-rich-sync] input + `input`
//     event — plain wire:model (deferred by default in LW4) carries it with the next
//     request (Save).
//   · actions IN:  the image/video buttons .click() the hidden [data-rich-action] wire:click
//     buttons rendered by the blade component (host component must use the
//     WithMediaLibraryPicker trait, or the wire:click fails server-side).
//   · results back: PHP dispatch() → Livewire.on('admin-editor-insert-image|html') — the
//     official LW4 bus (a __livewire-guarded window listener; the callback receives the
//     dispatch params object directly). Applied to the editor that owned the request.
// Jodit's own dialogs (table cells, image size) follow the admin locale via <html lang>; Jodit
// ships no Vietnamese, so we register our own pack.

import { Jodit } from 'jodit';
import 'jodit/es2021/jodit.min.css';
import { engines, formText, keepNewest } from './admin-area-words.js';
import { clearText, countWords, linkVerdict, moveInlineStyles, quoteOf, readMinutes, sameText, showBarOnAutoplay, simpleHtml, simplify, unquote, pointInside } from './admin-rich-editor-text.js';
import { bindDrop, tagEvents } from './admin-rich-editor-tags.js';
import { bindVideoCards, changeVideo, guardCards, holdVideos, leaveCards, videoCards, videoEvents, videoOf } from './admin-rich-editor-video.js';
import { applyImage, buildImageSheet, fileName, imageHtml, linkOk as imageLinkOk, readImage, removeImage } from './admin-rich-editor-image.js';
// The bare `jodit` entry (esm/index.js → esm/plugins/index.js) ships only the "essential"
// plugins. Every tool whose command lives outside that set must import its plugin here, or the
// button renders but silently no-ops on click.
// tests/Feature/Admin/RichEditorContractTest pins tool↔plugin↔sanitizer consistency.
import 'jodit/esm/plugins/justify/justify.js'; // left/center/right/justify
import 'jodit/esm/plugins/indent/indent.js'; // indent/outdent (margin-left; padding-left in cells)
import 'jodit/esm/plugins/clean-html/clean-html.js'; // eraser (removeFormat)
import 'jodit/esm/plugins/source/source.js';
import 'jodit/esm/plugins/resizer/resizer.js'; // drag-resize frames (video, table; a picture takes a size in its sheet)
import 'jodit/esm/plugins/select-cells/select-cells.js'; // fires the cell popup + all table* commands
import 'jodit/esm/plugins/resize-cells/resize-cells.js'; // drag column widths
import 'jodit/esm/plugins/table-keyboard-navigation/table-keyboard-navigation.js';
import 'jodit/esm/plugins/paste/paste.js'; // consumes askBeforePasteHTML/defaultActionOnPaste
import jaPack from 'jodit/esm/langs/ja.js';
import zhPack from 'jodit/esm/langs/zh_cn.js';
import viPack from './admin-rich-editor-lang-vi.js';

// Every tool the frame offers, in the bar's order (the three lists are paragraph, fontsize and
// brush). Deliberately "just enough" (owner, benchmarked against the old T5G CKEditor set): NO
// templates/print/preview/find-replace/anchor/emoji — rare needs stay reachable via source view.
const FULL_BUTTONS = [
    'paragraph', 'bold', 'italic', 'ul', 'ol', 'link', 'libraryImage', 'embedVideo', 'undo', 'redo',
    'underline', 'strikethrough', 'superscript', 'subscript', 'fontsize', 'brush',
    'left', 'center', 'right', 'justify', 'outdent', 'indent', 'unlink', 'eraser',
    'table', 'hr', 'symbols', 'source', 'fullsize',
];

const BLOCKS = { p: 1, h1: 1, h2: 1, h3: 1, h4: 1, h5: 1, h6: 1, blockquote: 1, li: 1, td: 1, th: 1, figcaption: 1, figure: 1, pre: 1, table: 1, ul: 1, ol: 1 };

/** Admin UI locale → Jodit language key (unknown → en). */
function editorLanguage() {
    const lang = (document.documentElement.lang || 'en').toLowerCase().split('-')[0];

    return { vi: 'vi', ja: 'ja', zh: 'zh_cn', en: 'en' }[lang] ?? 'en';
}

let langsRegistered = false;

function registerLanguages() {
    if (langsRegistered) {
        return;
    }
    Jodit.lang.vi = viPack;
    Jodit.lang.ja = jaPack;
    Jodit.lang.zh_cn = zhPack;
    langsRegistered = true;
}

// The frame that owns the library-picker request — the Livewire insert event lands there.
let activeFrame = null;
let globalBound = false;
const frames = new Set();
// The video card whose dialog is open: its frame, the card, and what finds it again in a redrawn frame.
let videoEdit = null;
let videoEdits = 0;

// That card, where it is now; or where the very same text puts it after the frame was redrawn. Never a guess.
function pressedVideo(edit) {
    if (edit.frame.wrap.isConnected && edit.frame.editor.editor.contains(edit.card)) {
        return edit;
    }
    for (const frame of frames) {
        if (frame.target === edit.frame.target && frame.wrap.isConnected && frame.editor.value === edit.value) {
            const card = videoCards(frame.editor.editor)[edit.index];

            return card ? { ...edit, frame, card } : null;
        }
    }

    return null;
}

// «Lưu thay đổi» / «Xóa video»: the server's answer, applied to the card that was pressed.
function answerVideo(params) {
    const edit = videoEdit;
    if (!edit || params?.edit !== edit.token) {
        return;
    }
    videoEdit = null;
    const at = pressedVideo(edit);
    if (!at) {
        toast(params.gone);

        return;
    }
    at.frame.changeVideo(at.card, typeof params.html === 'string' ? params.html : null, params.saved);
}

// Livewire.on callbacks receive the PHP dispatch(...named args) as one params object.
function onLivewire(name, handler) {
    const hook = () => window.Livewire.on(name, handler);
    if (window.Livewire?.on) {
        hook();
    } else {
        // This chunk normally loads after Livewire boots (livewire:navigated), but on a cold
        // first paint the import can win the race — livewire:init still fires in LW4.
        document.addEventListener('livewire:init', hook, { once: true });
    }
}

function toast(text) {
    document.dispatchEvent(new CustomEvent('bs-toast', { detail: { text } }));
}

function bindGlobal() {
    if (globalBound) {
        return;
    }
    // The picture chosen in «Chọn ảnh» goes into the frame's image sheet, which places it.
    onLivewire('admin-editor-insert-image', (params) => {
        const url = params?.url;
        if (typeof url === 'string' && url !== '' && activeFrame) {
            activeFrame.picked(url);
        }
    });
    // Server-built fragments (video embeds) — inserted verbatim at the caret; the write-time
    // sanitizer remains the gate on what survives into the DOM.
    onLivewire('admin-editor-insert-html', (params) => {
        const html = params?.html;
        if (typeof html === 'string' && html !== '' && activeFrame) {
            activeFrame.insertEmbed(html);
        }
    });
    onLivewire('admin-editor-replace-video', answerVideo);
    // The dialog was closed without a change: back into the text, on the card it was opened from.
    onLivewire('admin-editor-video-closed', () => {
        const at = videoEdit && pressedVideo(videoEdit);
        videoEdit = null;
        if (at) {
            at.card.focus();
        } else if (activeFrame?.wrap.isConnected) {
            activeFrame.restore();
        }
    });
    // The server replaced a field's whole document (the editor took a newer saved version, or put
    // back the text kept on this device): the frame shows it. The carrier takes the same value
    // without an `input` event, as the server already holds it: the page does not read as changed.
    onLivewire('admin-editor-set-html', (params) => {
        const target = params?.target;
        const html = params?.html;
        if (typeof target !== 'string' || typeof html !== 'string') {
            return;
        }
        for (const frame of frames) {
            if (frame.target === target && frame.wrap.isConnected) {
                frame.setHtml(html);
            }
        }
    });
    // A button outside the frame that appends a ready fragment to the end of one editor (the
    // product's «Chèn bảng thông số»): [data-rich-append="<target>"] + data-rich-html + data-rich-toast.
    // Delegated, so a Livewire morph of the button never loses the handler.
    document.addEventListener('click', (event) => {
        const button = event.target.closest?.('[data-rich-append]');
        if (!button) {
            return;
        }
        const scope = button.closest('[wire\\:id]') || document;
        const frame = [...frames].find((f) => f.target === button.dataset.richAppend && scope.contains(f.wrap));
        if (!frame) {
            return;
        }
        frame.append(button.dataset.richHtml || '');
        if (button.dataset.richToast) {
            toast(button.dataset.richToast);
        }
    });
    globalBound = true;
}

// Fire the hidden wire:click button the blade component renders next to the editor — the only
// cross-version-safe way to call a Livewire action from third-party JS.
function clickWireAction(frame, action) {
    activeFrame = frame;
    videoEdit = null;
    frame.leaveFullscreen(); // the media and video dialogs open over the page, not over a full-screen frame
    frame.save();
    frame.wrap.closest('[wire\\:id]')?.querySelector(`[data-rich-action="${action}"]`)?.click();
}

function readToolbarPref() {
    try {
        const o = JSON.parse(localStorage.getItem('bs-editor') || 'null');
        if (o && typeof o === 'object' && o.toolbar) {
            return o.toolbar === 'full';
        }
        const u = JSON.parse(localStorage.getItem('bs-ui') || 'null');

        return !!(u && u.editorToolbar === 'full');
    } catch {
        return false;
    }
}

function saveToolbarPref(full) {
    try {
        let o = JSON.parse(localStorage.getItem('bs-editor') || 'null');
        o = o && typeof o === 'object' ? o : {};
        o.toolbar = full ? 'full' : 'compact';
        localStorage.setItem('bs-editor', JSON.stringify(o));
    } catch {
        // private mode / blocked storage: the bar simply starts compact next time
    }
}

// An address of YouTube or Vimeo pasted alone becomes its video; the engine writes the frame as text, so only one
// whose address is plain is taken, and any other stays a link.
const A_VIDEO = /^<iframe width="\d+" height="\d+" src="https?:\/\/(?:www\.youtube\.com\/embed|player\.vimeo\.com\/video)\/[\w/-]+" frameborder="0" allowfullscreen><\/iframe>$/;

function videoFrame(url, size) {
    try {
        const frame = Jodit.modules.Helpers.convertMediaUrlToVideoEmbed(url, size);

        return A_VIDEO.test(frame) ? frame : url;
    } catch {
        return url; // an address that cannot be read
    }
}

function editorOptions(placeholder) {
    return {
        toolbar: false,
        statusbar: false,
        ...(placeholder ? { placeholder } : { showPlaceholder: false }),
        language: editorLanguage(),
        hidePoweredByJodit: true, // MIT license asks for the LICENSE file, not a UI credit
        tabIndex: 0, // Jodit's default -1 leaves the writing area out of the Tab order
        minHeight: 300,
        // Paste lands as cleaned HTML without the "keep formatting?" prompt; the server-side
        // sanitizer is the actual gate, this only keeps the UX quiet.
        askBeforePasteHTML: false,
        defaultActionOnPaste: 'insert_clear_html',
        video: { parseUrlToVideoEmbed: videoFrame },
        // Text from Word or Excel comes in the same way: headings, lists, tables and bold stay, Word's own
        // styles go, a merged table cell becomes a single one.
        disablePlugins: ['add-new-line'],
        // Source view stays a plain textarea: 'ace' (the default) AND beautifyHTML both load
        // libraries from cdnjs at runtime — a white-label/CSP violation.
        sourceEditor: 'area',
        beautifyHTML: false,
        // A picture is set in the frame's own image sheet (size, alignment, caption, link), not by
        // dragging: drag handles stay on videos and tables only.
        allowResizeTags: new Set(['iframe', 'table', 'jodit', 'video']),
    };
}

const escapeHtml = (s) => String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

function mountFrame(wrap) {
    const el = wrap.querySelector('[data-rich-editor]');
    const target = el.dataset.richTarget;
    const words = JSON.parse(wrap.dataset.rteWords || '{}');
    const q = (sel) => wrap.querySelector(sel);
    const tbw = q('.rte-tbw');
    const tbs = q('.rte-tbs');
    const tb = q('.rte-tb');
    const gk = q('.rte-gk');
    const toggle = q('[data-rte-toggle]');
    const arrows = { l: q('[data-rte-arr="-1"]'), r: q('[data-rte-arr="1"]') };
    const frameEl = q('.rte-frame');
    const sheet = q('[data-rte-sheet]');
    const linkDlg = q('[data-rte-link]');
    const linkIn = q('[data-rte-link-in]');
    const linkNote = q('[data-rte-link-note]');
    const linkOkBtn = q('[data-rte-link-ok]');
    const charsDlg = q('[data-rte-chars]');
    // the image sheet is drawn here, once, from the parts and words the page sends (board 06)
    const imgParts = q('template[data-rte-img-parts]');
    if (imgParts && !q('[data-rte-img]')) {
        imgParts.after(buildImageSheet(imgParts, words.img || {}, q('[data-rich-editor]').dataset.richTarget || ''));
    }
    const imgDlg = q('[data-rte-img]');
    const imgIn = {
        alt: q('[data-rte-img-alt]'),
        caption: q('[data-rte-img-caption]'),
        link: q('[data-rte-img-link]'),
    };
    const imgLinkErr = q('[data-rte-img-link-e]');
    const tag = q('[data-rte-tag]');
    const coarse = window.matchMedia('(any-pointer: coarse)');
    const fmt = new Intl.NumberFormat(document.documentElement.lang || 'vi');
    // The wire:model carrier lives OUTSIDE the wire:ignore wrapper (morph-safe) — writing
    // into it never touches the editor's DOM, so IME composition stays intact.
    const syncEl = wrap.closest('[wire\\:id]')?.querySelector(`[data-rich-sync="${target}"]`);

    // Frames saved with autoplay and a hidden bar show the bar, as the storefront builds them; set on the
    // field before the editor reads it, so the stored text stays as it is until the writer changes it.
    const videoWords = words.video || {};
    el.value = holdVideos(showBarOnAutoplay(el.value), videoWords);
    // The cards are this frame's own: the builder's text areas take editorOptions as they are.
    const editor = Jodit.make(el, { ...editorOptions(el.dataset.richPlaceholder), events: tagEvents(videoEvents(videoWords)) });
    guardCards(editor);
    const body = editor.editor;
    bindDrop(editor);
    // The writing area is what a screen reader lands on: give it the field's name.
    const name = el.getAttribute('aria-label') || document.querySelector(`label[for="${el.id}"]`)?.textContent?.trim();
    if (name) {
        body.setAttribute('aria-label', name);
    }
    body.setAttribute('role', 'textbox');
    body.setAttribute('aria-multiline', 'true');

    let saved = null;
    let tagNode = null;
    let openName = null;
    let ddHome = null;
    let measureN = 0;
    let raf = 0;
    let idle = 0;
    // The image sheet: the picture it edits (null while inserting a new one) and the values it shows.
    let imgNode = null;
    let img = null;

    const frame = { wrap, target, editor, videoWords };
    let quiet = false;

    const push = (raw) => {
        if (!syncEl || typeof raw !== 'string' || quiet) {
            return;
        }
        const value = moveInlineStyles(raw);
        if (syncEl.value === value) {
            return;
        }
        syncEl.value = value;
        syncEl.dispatchEvent(new Event('input', { bubbles: true }));
    };
    // A document the server set (admin-editor-set-html): shown, the carrier matched, nothing sent.
    frame.setHtml = (html) => {
        quiet = true;
        try {
            editor.value = showBarOnAutoplay(html);
        } finally {
            quiet = false;
        }
        if (syncEl) {
            syncEl.value = moveInlineStyles(editor.value);
        }
        counts();
    };

    // ── selection kept across a click on the bar or a dialog ──
    const liveRange = () => {
        const sel = editor.s.sel;
        if (!sel || !sel.rangeCount) {
            return null;
        }
        const r = sel.getRangeAt(0);

        return body.contains(r.commonAncestorContainer) ? r : null;
    };
    frame.save = () => {
        const r = liveRange();
        if (r) {
            saved = r.cloneRange();
        }
    };
    frame.restore = () => {
        if (editor.getMode() !== Jodit.constants.MODE_WYSIWYG) {
            return;
        }
        if (saved && body.contains(saved.commonAncestorContainer)) {
            editor.s.selectRange(saved);
        } else if (!liveRange()) {
            editor.s.focus();
        }
    };
    frame.append = (html) => {
        if (editor.getMode() !== Jodit.constants.MODE_WYSIWYG) {
            editor.toggleMode();
            syncSource();
        }
        editor.value = editor.value + html;
        push(editor.value);
        body.lastElementChild?.scrollIntoView?.({ block: 'nearest' });
    };

    const run = (command, value) => {
        frame.restore();
        editor.execCommand(command, false, value);
        frame.save();
    };
    const insert = (html) => {
        frame.restore();
        editor.s.insertHTML(html);
        frame.save();
    };

    // ── the video card (board 06) ──
    // guardCards puts it between the lines and the caret on the text after it
    frame.insertEmbed = (html) => insert(holdVideos(html, videoWords));
    frame.changeVideo = (card, html, saved) => {
        const next = changeVideo(editor, card, html, videoWords);
        frame.save();
        next?.focus();
        toast(html === null ? videoWords.removed : saved);
    };
    const openVideo = (card) => {
        const { src, className } = videoOf(card);
        activeFrame = frame;
        frame.leaveFullscreen();
        frame.save();
        push(editor.value);
        videoEdit = { token: ++videoEdits, frame, card, value: editor.value, index: videoCards(body).indexOf(card) };
        const host = wrap.closest('[wire\\:id]');
        window.Livewire.find(host.getAttribute('wire:id')).openVideoEdit(videoEdit.token, src, className);
    };
    const unbindVideoCards = bindVideoCards(wrap, editor, {
        open: openVideo,
        remove: (card) => frame.changeVideo(card, null),
        usable: () => editor.getMode() === Jodit.constants.MODE_WYSIWYG && !editor.getReadOnly?.() && !el.disabled,
        range: liveRange,
        words: videoWords,
    });

    // ── footer: block under the caret + counts ──
    const counts = () => {
        const text = body.innerText || '';
        const w = countWords(text);
        q('[data-rte-n="chars"]').textContent = fmt.format(text.replace(/\n/g, '').length);
        q('[data-rte-n="words"]').textContent = fmt.format(w);
        q('[data-rte-n="read"]').textContent = String(words.minutes || ':n').replace(':n', fmt.format(readMinutes(w)));
    };
    const blockName = (node) => {
        const t = node.tagName.toLowerCase();
        const b = words.blocks || {};
        if (/^h[1-6]$/.test(t)) {
            return String(b.h || '').replace(':n', t.slice(1));
        }
        if (t === 'li') {
            return node.parentElement?.tagName === 'OL' ? b.oli : b.li;
        }

        return b[t] || b.p;
    };
    const readTag = () => {
        const r = liveRange();
        let n = r ? r.startContainer : null;
        if (n && n.nodeType !== 1) {
            n = n.parentNode;
        }
        tagNode = null;
        while (n && n !== body) {
            if (BLOCKS[n.tagName.toLowerCase()]) {
                tagNode = n;
                break;
            }
            n = n.parentNode;
        }
        if (!r) {
            return; // the caret left the writing area: keep the last block shown
        }
        tag.hidden = !tagNode;
        if (tagNode) {
            const label = blockName(tagNode);
            tag.textContent = label;
            tag.title = String(words.pick || '').replace(':name', label);
        }
    };

    // ── «Thêm công cụ» ──
    const setFull = (full, focusFirst) => {
        for (const g of wrap.querySelectorAll('[data-rte-more]')) {
            g.hidden = !full;
        }
        toggle.setAttribute('aria-expanded', String(full));
        toggle.title = full ? words.lessTitle : words.moreTitle;
        toggle.setAttribute('aria-label', full ? words.less : words.more);
        q('.rte-tgl-t').textContent = full ? words.less : words.more;
        if (focusFirst) {
            q('[data-rte-more] button')?.focus();
        }
        schedule();
    };

    // ── narrow bar: ‹ › arrows, two rows, the strip stopping at a whole button ──
    const isNarrow = () => tbw.clientWidth < 600 || coarse.matches;
    const stripButtons = () => [...tb.querySelectorAll('.rte-g > button, .rte-g > span > button')].filter((b) => b.getClientRects().length);
    const lastIn = () => {
        let right = -Infinity;
        for (const b of stripButtons()) {
            right = Math.max(right, b.getBoundingClientRect().right);
        }

        return right > -Infinity && right <= tb.getBoundingClientRect().right + 0.5;
    };
    // One row only when the strip beside «Thêm công cụ» shows Kiểu · Đậm · Nghiêng · Danh sách whole.
    const needRows2 = () => {
        const cs = getComputedStyle(tbw);
        const inner = tbw.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
        const groups = [...tb.children].filter((e) => e.classList.contains('rte-g') && !e.classList.contains('rte-gk'));
        const first = groups[0];
        const list = groups[1];
        const listBtn = list?.querySelector('button');
        if (!first || !listBtn) {
            return false;
        }
        const ls = getComputedStyle(list);
        const sep = parseFloat(ls.marginLeft) + parseFloat(ls.paddingLeft) + parseFloat(ls.borderLeftWidth);
        const need = gk.getBoundingClientRect().width + sep + (listBtn.getBoundingClientRect().right - first.getBoundingClientRect().left);
        const avail = inner - toggle.getBoundingClientRect().width - 8 - 44 - 8;

        return need > avail + 0.5;
    };
    const setRows = (two) => {
        tbw.dataset.rows = two ? '2' : '1';
        if (two && gk.parentElement !== tbw) {
            tbw.insertBefore(gk, tbs);
        } else if (!two && gk.parentElement !== tb) {
            tb.insertBefore(gk, tb.firstChild);
        }
    };
    // Shrink the strip to the edge of the last whole button, so no half button sits beside "›".
    const markCut = () => {
        tb.style.maxWidth = '';
        if (!isNarrow()) {
            return;
        }
        const br = tb.getBoundingClientRect();
        if (br.width < 1) {
            return;
        }
        const R = stripButtons().map((b) => b.getBoundingClientRect());
        const fi = R.findIndex((r) => r.left >= br.left - 0.5);
        if (fi < 0) {
            return;
        }
        let lastR = 0;
        for (let i = fi; i < R.length; i++) {
            if (R[i].right <= br.right + 0.5) {
                lastR = Math.max(lastR, R[i].right);
            }
        }
        const cutNext = R.some((r) => r.left < br.right - 0.5 && r.right > br.right + 0.5);
        if (lastR && cutNext && br.right - lastR > 0.5) {
            tb.style.maxWidth = `${Math.floor(lastR - br.left)}px`;
        }
    };
    const measure = () => {
        const narrow = isNarrow();
        markCut();
        const atEnd = tb.scrollLeft + tb.clientWidth >= tb.scrollWidth - 1.5 || lastIn();
        const l = !(narrow && tb.scrollLeft > 1.5);
        const r = !(narrow && !atEnd);
        const two = narrow && needRows2();
        const changed = arrows.l.hidden !== l || arrows.r.hidden !== r || (tbw.dataset.rows === '2') !== two;
        arrows.l.hidden = l;
        arrows.r.hidden = r;
        setRows(two);
        wrap.dataset.narrow = narrow ? '1' : '0';
        // Arrows appearing or the second row change the strip's width: measure again (at most 3 times).
        if (changed && ++measureN < 4) {
            schedule();
        } else if (!changed) {
            measureN = 0;
        }
    };
    function schedule() {
        cancelAnimationFrame(raf);
        raf = requestAnimationFrame(measure);
    }

    // ── lists: a dropdown under the button, or a sheet from the bottom on a narrow/touch bar ──
    const ddOf = (name) => wrap.querySelector(`[data-rte-dd="${name}"]`);
    const trigger = (name) => q(`[data-rte-menu="${name}"]`);
    const menuItems = (box) => [...box.querySelectorAll('button, input')].filter((x) => x.getClientRects().length || x.type === 'color');
    const closeMenu = (focusTrigger) => {
        if (!openName) {
            return;
        }
        const name = openName;
        const dd = ddOf(name);
        openName = null;
        trigger(name).setAttribute('aria-expanded', 'false');
        if (ddHome) {
            ddHome.appendChild(dd);
            ddHome = null;
            if (sheet.open) {
                sheet.close();
            }
        }
        dd.hidden = true;
        if (focusTrigger) {
            trigger(name).focus();
        }
    };
    const openMenu = (name, byKeyboard) => {
        if (openName === name) {
            closeMenu();

            return;
        }
        closeMenu();
        frame.save();
        const dd = ddOf(name);
        openName = name;
        trigger(name).setAttribute('aria-expanded', 'true');
        dd.hidden = false;
        if (isNarrow()) {
            ddHome = dd.parentElement;
            q('.rte-sh-b').appendChild(dd);
            q('.rte-sh-t').textContent = words.sheet?.[name] || '';
            sheet.showModal();
            menuItems(dd)[0]?.focus();
        } else if (byKeyboard) {
            menuItems(dd)[0]?.focus();
        }
    };
    sheet.addEventListener('close', () => closeMenu());

    const setColorTab = (dd, tab) => {
        dd.dataset.tab = tab;
        for (const b of dd.querySelectorAll('[data-rte-ctab]')) {
            b.setAttribute('aria-pressed', String(b.dataset.rteCtab === tab));
        }
        const word = tab === 'bg' ? words.colorBg : words.colorText;
        for (const b of dd.querySelectorAll('[data-rte-color]')) {
            const t = String(word || '').replace(':hex', b.dataset.rteColor);
            b.title = t;
            b.setAttribute('aria-label', t);
        }
    };
    const applyColor = (hex) => {
        const dd = ddOf('color');
        run(dd.dataset.tab === 'bg' ? 'background' : 'forecolor', hex);
    };

    // ── link dialog ──
    const linkState = () => {
        const state = linkVerdict(linkIn.value);
        linkNote.dataset.state = state;
        linkNote.querySelector('span').textContent = { empty: words.linkEmpty, good: words.linkGood, bad: words.linkBad }[state];
        linkOkBtn.setAttribute('aria-disabled', String(state !== 'good'));

        return state === 'good';
    };
    const linkAt = (r) => {
        let n = r ? r.startContainer : null;
        if (n && n.nodeType === 3) {
            n = n.parentNode;
        }
        const a = n?.closest?.('a');

        return a && body.contains(a) ? a : null;
    };
    const openLink = () => {
        if (linkDlg.open) {
            return;
        }
        closeMenu();
        frame.save();
        linkIn.value = linkAt(saved)?.getAttribute('href') || 'https://';
        linkState();
        linkDlg.showModal();
        linkIn.focus();
        linkIn.setSelectionRange(linkIn.value.length, linkIn.value.length);
    };
    const linkOk = () => {
        if (!linkState()) {
            return;
        }
        const v = linkIn.value.trim();
        linkDlg.close();
        frame.restore();
        const r = liveRange();
        const a = linkAt(r);
        if (r && r.collapsed && a) {
            a.setAttribute('href', v);
            editor.synchronizeValues();
            toast(words.linkChanged);
        } else if (!r || r.collapsed) {
            insert(`<a href="${escapeHtml(v)}">${escapeHtml(v)}</a>`);
        } else {
            run('createLink', v);
        }
    };
    const unlink = () => {
        frame.restore();
        const r = liveRange();
        if (r && r.collapsed) {
            const a = linkAt(r);
            if (!a) {
                toast(words.unlinkNone);

                return;
            }
            a.replaceWith(...a.childNodes);
            body.normalize();
            editor.synchronizeValues();

            return;
        }
        run('unlink');
    };

    // Indent and quote act on the paragraph under the caret: before the caret was ever in the text there
    // is none, and the writer is told so.
    const placed = (word) => {
        if ((saved && body.contains(saved.commonAncestorContainer)) || liveRange()) {
            return true;
        }
        toast(word);

        return false;
    };
    const shift = (command) => {
        if (placed(words.indentNone)) {
            run(command);
        }
    };
    // The quote choice turns a paragraph into a quote, and a quote back into plain text.
    const quote = () => {
        if (editor.getMode() !== Jodit.constants.MODE_WYSIWYG || !placed(words.quoteNone)) {
            return;
        }
        frame.restore();
        const at = quoteOf(liveRange()?.startContainer, body);
        if (!at) {
            run('formatblock', 'blockquote');
            toast(words.quoteOn);

            return;
        }
        // the caret stays where it was in the text while the quote around it goes
        const live = liveRange();
        const start = pointInside(at, live.startContainer, live.startOffset);
        const end = pointInside(at, live.endContainer, live.endOffset);
        const first = unquote(at);
        const back = document.createRange();
        back.selectNodeContents(first);
        back.collapse(true);
        if (body.contains(start[0]) && body.contains(end[0])) {
            back.setStart(...start);
            back.setEnd(...end);
        }
        editor.s.selectRange(back);
        frame.save();
        editor.synchronizeValues();
        toast(words.quoteOff);
    };

    frame.leaveFullscreen = () => {
        if (frameEl.dataset.full === '1') {
            setFullscreen(false);
        }
    };
    const setFullscreen = (on) => {
        frameEl.dataset.full = on ? '1' : '0';
        document.documentElement.style.overflow = on ? 'hidden' : '';
        const b = q('[data-rte-cmd="fullsize"]');
        b.setAttribute('aria-pressed', String(on));
        b.title = on ? words.fullExit : words.full;
        b.setAttribute('aria-label', b.title);
        schedule();
    };
    const syncSource = () => {
        q('[data-rte-cmd="source"]').setAttribute('aria-pressed', String(editor.getMode() === Jodit.constants.MODE_SOURCE));
    };
    const table = () => {
        const cell = (n) => `<td>${escapeHtml(String(words.cell || 'Ô :n').replace(':n', n))}</td>`;
        insert(`<table><tbody><tr>${cell(1)}${cell(2)}${cell(3)}</tr><tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr></tbody></table><p><br></p>`);
    };

    // ── the image sheet (design 06): a new picture opens it once chosen in «Chọn ảnh»; a click on a picture reopens it ──
    const imgW = words.img || {};
    const imgShow = () => {
        const edit = imgNode !== null;
        q('[data-rte-img-title]').textContent = edit ? imgW.titleEdit : imgW.titleNew;
        q('[data-rte-img-ok-t]').textContent = edit ? imgW.save : imgW.insert;
        q('[data-rte-img-remove]').hidden = !edit;
        q('[data-rte-img-thumb]').src = img.src;
        q('[data-rte-img-name]').textContent = img.alt || fileName(img.src) || imgW.unnamed;
        for (const k of ['alt', 'caption', 'link']) {
            imgIn[k].value = img[k];
        }
        imgMark();
        imgLinkState(false);
    };
    // The pressed size and alignment, and the line under them that says how the text will run.
    const imgMark = () => {
        for (const b of imgDlg.querySelectorAll('[data-rte-img-size]')) {
            b.setAttribute('aria-pressed', String(b.dataset.rteImgSize === img.size));
        }
        for (const b of imgDlg.querySelectorAll('[data-rte-img-align]')) {
            b.setAttribute('aria-pressed', String(b.dataset.rteImgAlign === img.align));
        }
        const big = img.size === 'full' || img.size === 'lg';
        q('[data-rte-img-hint]').textContent = (imgW.hint || {})[big ? 'big' : img.align] || '';
    };
    // The link is checked when the field is left and on save; the message stays until the link is right.
    const imgLinkState = (show) => {
        const ok = imageLinkOk(imgIn.link.value);
        if (show || ok) {
            imgLinkErr.hidden = ok;
            imgIn.link.setAttribute('aria-invalid', String(!ok));
            if (ok) {
                imgIn.link.removeAttribute('aria-describedby');
            } else {
                imgIn.link.setAttribute('aria-describedby', imgLinkErr.id);
            }
        }

        return ok;
    };
    const imgOpen = () => {
        closeMenu();
        imgShow();
        imgDlg.showModal();
        imgIn.alt.focus();
    };
    // A picture in the text was clicked: its sheet, with what it holds.
    const imgEdit = (node) => {
        frame.save();
        imgNode = node;
        img = readImage(node);
        imgOpen();
    };
    const imgRead = () => {
        for (const k of ['alt', 'caption', 'link']) {
            img[k] = imgIn[k].value.trim();
        }
    };
    // «Đổi ảnh»: the sheet steps aside for «Chọn ảnh» and comes back with the new picture.
    const imgPick = () => {
        if (img) {
            imgRead();
        }
        imgDlg.close();
        clickWireAction(frame, 'image');
    };
    frame.picked = (url) => {
        // Back from «Đổi ảnh»: the values typed so far stay, the picture changes.
        if (img && (imgNode === null || body.contains(imgNode))) {
            img.src = url;
        } else {
            imgNode = null;
            img = { src: url, alt: '', caption: '', link: '', size: 'full', align: 'center' };
        }
        imgOpen();
    };
    const imgSave = () => {
        imgRead();
        if (!imgLinkState(true)) {
            imgIn.link.focus();

            return;
        }
        imgDlg.close();
        if (imgNode && body.contains(imgNode)) {
            applyImage(imgNode, img);
            editor.synchronizeValues();
            toast(imgW.saved);
        } else {
            insert(`${imageHtml(img)}<p><br></p>`);
            toast(imgW.inserted);
        }
        imgNode = null;
        img = null;
    };
    const imgRemove = () => {
        imgDlg.close();
        if (imgNode && body.contains(imgNode)) {
            removeImage(imgNode);
            editor.synchronizeValues();
            toast(imgW.removed);
        }
        imgNode = null;
        img = null;
    };
    // Tool name → what it does. Keys are FULL_BUTTONS (the contract test reads them).
    const TOOLS = {
        bold: () => run('bold'),
        italic: () => run('italic'),
        underline: () => run('underline'),
        strikethrough: () => run('strikethrough'),
        superscript: () => run('superscript'),
        subscript: () => run('subscript'),
        ul: () => run('insertUnorderedList'),
        ol: () => run('insertOrderedList'),
        link: openLink,
        unlink,
        libraryImage: () => {
            imgNode = null;
            img = null;
            clickWireAction(frame, 'image');
        },
        embedVideo: () => clickWireAction(frame, 'video'),
        undo: () => run('undo'),
        redo: () => run('redo'),
        left: () => run('justifyLeft'),
        center: () => run('justifyCenter'),
        right: () => run('justifyRight'),
        justify: () => run('justifyFull'),
        outdent: () => shift('outdent'),
        indent: () => shift('indent'),
        eraser: () => {
            if (editor.getMode() !== Jodit.constants.MODE_WYSIWYG) {
                return;
            }
            frame.restore();
            if (liveRange()?.collapsed === false) {
                run('removeFormat');
                toast(words.cleared);
            } else {
                const word = clearText(editor, body, liveRange());
                frame.save();
                toast(words[word]);
            }
        },
        table,
        hr: () => insert('<hr><p><br></p>'),
        symbols: () => {
            frame.save();
            charsDlg.showModal();
            charsDlg.querySelector('button')?.focus();
        },
        source: () => {
            editor.toggleMode();
            syncSource();
        },
        fullsize: () => setFullscreen(frameEl.dataset.full !== '1'),
    };

    // ── events ──
    const onMouseDown = (e) => {
        // Keep the caret in the writing area while a button of the bar or a list is pressed.
        if (e.target.closest('button') && !e.target.closest('dialog.rte-dlg, dialog[data-rte-img]')) {
            e.preventDefault();
        }
    };
    const onClick = (e) => {
        const b = e.target.closest('button');
        const dialog = e.target.closest('dialog');
        // A press on a dialog's backdrop closes it (the dialog element itself, outside its box).
        if (dialog && e.target === dialog) {
            const r = dialog.getBoundingClientRect();
            if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) {
                dialog.close();
            }

            return;
        }
        if (!b || !wrap.contains(b)) {
            return;
        }
        const d = b.dataset;
        if (d.rteCmd) {
            if (b.getAttribute('aria-disabled') !== 'true') {
                TOOLS[d.rteCmd]?.();
            }
        } else if (d.rteMenu) {
            openMenu(d.rteMenu, e.detail === 0);
        } else if (d.rteBlock) {
            closeMenu();
            if (d.rteBlock === 'blockquote') {
                quote();
            } else {
                run('formatblock', d.rteBlock);
            }
        } else if (d.rteSize) {
            closeMenu();
            frame.restore();
            const r = liveRange();
            if (!r || r.collapsed) {
                toast(words.sizeNeed);
            } else {
                run('fontsize', `${d.rteSize}px`);
            }
        } else if (d.rteCtab) {
            setColorTab(b.closest('[data-rte-dd]'), d.rteCtab);
        } else if (d.rteColor) {
            closeMenu();
            applyColor(d.rteColor);
        } else if (d.rteArr) {
            const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            tb.scrollBy({ left: Number(d.rteArr) * Math.max(120, tb.clientWidth * 0.7), behavior: reduce ? 'auto' : 'smooth' });
            setTimeout(schedule, 320);
        } else if (d.rteToggle !== undefined) {
            const full = toggle.getAttribute('aria-expanded') !== 'true';
            saveToolbarPref(full);
            setFull(full, full && e.detail === 0);
        } else if (d.rteTag !== undefined && tagNode && body.contains(tagNode)) {
            const r = document.createRange();
            r.selectNodeContents(tagNode);
            editor.s.selectRange(r);
            frame.save();
        } else if (d.rteChar) {
            charsDlg.close();
            insert(escapeHtml(d.rteChar));
        } else if (d.rteLinkOk !== undefined) {
            linkOk();
        } else if (d.rteImgSize) {
            img.size = d.rteImgSize;
            imgMark();
        } else if (d.rteImgAlign) {
            img.align = d.rteImgAlign;
            imgMark();
        } else if (d.rteImgPick !== undefined) {
            imgPick();
        } else if (d.rteImgOk !== undefined) {
            imgSave();
        } else if (d.rteImgRemove !== undefined) {
            imgRemove();
        } else if (d.rteClose !== undefined) {
            b.closest('dialog')?.close();
        }
    };
    const onKeyDown = (e) => {
        const t = e.target;
        // Inside an open list: arrows, Home/End move between its items; Esc closes it.
        const box = t.closest?.('[data-rte-dd]');
        if (box) {
            const L = menuItems(box);
            const i = L.indexOf(t);
            const next = { ArrowDown: i + 1, ArrowUp: i - 1, Home: 0, End: L.length - 1 }[e.key];
            if (next !== undefined && L.length) {
                e.preventDefault();
                L[(next + L.length) % L.length].focus();
            } else if (e.key === 'Escape' && !sheet.open) {
                e.preventDefault();
                closeMenu(true);
            }

            return;
        }
        if (t === linkIn && e.key === 'Enter') {
            e.preventDefault();
            linkOk();

            return;
        }
        if (e.key === 'Enter' && t.matches?.('[data-rte-img] input')) {
            e.preventDefault();
            imgSave();

            return;
        }
        if (e.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true' && t.closest?.('[data-rte-more]')) {
            e.preventDefault();
            saveToolbarPref(false);
            setFull(false);
            toggle.focus();

            return;
        }
        // Up / Down walk the buttons of the extra part of the bar.
        if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && t.closest?.('[data-rte-more]')) {
            const L = [...tb.querySelectorAll('[data-rte-more] button')].filter((x) => x.getClientRects().length && !x.closest('.rte-dd'));
            const i = L.indexOf(t);
            if (i >= 0) {
                e.preventDefault();
                L[(i + (e.key === 'ArrowUp' ? -1 : 1) + L.length) % L.length].focus();
            }
        }
    };
    const onDocDown = (e) => {
        if (openName && !sheet.open && !trigger(openName).parentElement.contains(e.target)) {
            closeMenu();
        }
    };
    const onDocKey = (e) => {
        // An Esc the frame already used (closing a list, folding the extra tools) does not also leave full screen.
        if (e.key === 'Escape' && !e.defaultPrevented && frameEl.dataset.full === '1' && !wrap.querySelector('dialog[open]') && !openName) {
            setFullscreen(false);
        }
    };
    // Only while the writing area has focus: when a dialog's field takes focus (Ctrl+K), the
    // browser can report a caret at the very start of the body, which would replace the kept one.
    const onSel = () => {
        if (document.activeElement === body && liveRange()) {
            if (liveRange().collapsed) {
                leaveCards(editor);
            }
            frame.save();
            readTag();
        }
    };
    const onScroll = () => {
        tb.style.maxWidth = '';
        clearTimeout(idle);
        idle = setTimeout(schedule, 140);
    };

    wrap.addEventListener('mousedown', onMouseDown);
    wrap.addEventListener('click', onClick);
    wrap.addEventListener('keydown', onKeyDown);
    linkIn.addEventListener('input', linkState);
    const onImgLinkBlur = () => imgLinkState(imgIn.link.value.trim() !== '');
    const onImgLinkInput = () => imgLinkErr.hidden || imgLinkState(false);
    imgIn.link.addEventListener('blur', onImgLinkBlur);
    imgIn.link.addEventListener('input', onImgLinkInput);
    const customEl = q('[data-rte-custom]');
    const onCustom = (e) => {
        closeMenu();
        applyColor(e.target.value);
    };
    customEl.addEventListener('change', onCustom);
    tb.addEventListener('scroll', onScroll, { passive: true });
    document.addEventListener('mousedown', onDocDown, true);
    document.addEventListener('keydown', onDocKey);
    document.addEventListener('selectionchange', onSel);
    const ro = new ResizeObserver(schedule);
    ro.observe(tbw);
    coarse.addEventListener?.('change', schedule);

    editor.events.on('change', (value) => {
        push(value);
        counts();
    });
    // Jodit's change observer is debounced (~100ms) — a type-then-click-Save inside that
    // window would miss the last keystrokes. Blur fires before the Save click completes,
    // so flushing here closes the race.
    editor.events.on(body, 'blur', () => push(editor.value));
    editor.events.on('focus', () => {
        activeFrame = frame;
    });
    // Pasted text arrives cleaned (editorOptions): say so, since it can look different from its source.
    editor.events.on('afterPaste', (e) => {
        if ([...(e?.clipboardData?.types || [])].includes('text/html')) {
            toast(words.pasted);
        }
    });
    // A click on a picture in the text opens its sheet.
    editor.events.on(body, 'click', (e) => {
        const pic = e.target?.closest?.('img');
        if (pic && body.contains(pic) && editor.getMode() === Jodit.constants.MODE_WYSIWYG) {
            e.preventDefault();
            activeFrame = frame;
            imgEdit(pic);
        }
    });
    // Ctrl+K opens our link dialog (not Jodit's); Ctrl+\ clears formatting; Ctrl+Shift+8 / 7 make lists.
    editor.events.on('beforeCommand', (command) => {
        if (command === 'openlinkdialog') {
            openLink();

            return false;
        }

        return undefined;
    });
    editor.events.on('keydown', (e) => {
        if (!(e.ctrlKey || e.metaKey)) {
            return undefined;
        }
        const k = e.shiftKey ? { Digit8: 'ul', Digit7: 'ol' }[e.code] : { Backslash: 'eraser', KeyK: 'link' }[e.code];
        if (!k) {
            return undefined;
        }
        e.preventDefault();
        TOOLS[k]();

        return false;
    });

    setFull(readToolbarPref(), false);
    counts();
    schedule();
    frames.add(frame);

    frame.destroy = () => {
        frames.delete(frame);
        if (activeFrame === frame) {
            activeFrame = null;
        }
        if (frameEl.dataset.full === '1') {
            document.documentElement.style.overflow = '';
        }
        wrap.removeEventListener('mousedown', onMouseDown);
        wrap.removeEventListener('click', onClick);
        wrap.removeEventListener('keydown', onKeyDown);
        unbindVideoCards();
        linkIn.removeEventListener('input', linkState);
        imgIn.link.removeEventListener('blur', onImgLinkBlur);
        imgIn.link.removeEventListener('input', onImgLinkInput);
        customEl.removeEventListener('change', onCustom);
        tb.removeEventListener('scroll', onScroll);
        ro.disconnect();
        cancelAnimationFrame(raf);
        clearTimeout(idle);
        coarse.removeEventListener?.('change', schedule);
        document.removeEventListener('mousedown', onDocDown, true);
        document.removeEventListener('keydown', onDocKey);
        document.removeEventListener('selectionchange', onSel);
        editor.destruct();
    };

    return frame;
}

export function createRichEditors(root) {
    registerLanguages();
    bindGlobal();

    const mounted = [];
    for (const wrap of root.querySelectorAll('[data-rte]')) {
        if (wrap.querySelector('[data-rich-editor]')) {
            mounted.push(mountFrame(wrap));
        }
    }

    return {
        destroy() {
            for (const frame of mounted) {
                frame.destroy();
            }
            mounted.length = 0;
        },
    };
}

// ── «Soạn thảo» of the page builder (board 27, builder/prose.blade.php) ──
// Each formatted-text card is a writing area on the same engine as the frame above (Jodit, its own
// toolbar and status bar off, the same paste cleaning) under the card's own one-row bar, whose
// buttons are Jodit commands. Leaving an area cleans its HTML (moveInlineStyles: what the save
// keeps) and puts it into the card's hidden [data-pv-sync] field (deferred wire:model, as the
// frame's carrier); the server cleans it again on every save. A written body's card edits the
// same field as the editor's own frame, which is shown the same text (setHtml: nothing resent).
// The text of an area is the form's (formText, admin-area-words.js), whatever the last redraw drew: it
// starts from it, and after each Livewire update sync() mounts the new cards, lets go of the removed ones and shows a
// card whose text in the form is another one now (an undo) unless it is being written in. An area nobody wrote in says nothing:
// the browser spells a text its own way (a line break, a no-break space), and the engine tidies it a
// moment after it is shown or clicked in (a line break in a blank paragraph, an empty bold taken out).
// Until the member writes (PV_WRITES, a key that may write, a command, the bar) such a tidied text is the
// stored one still; a change that is more than tidying (sameText) is sent whatever made it. The panel's
// area for one block (partials/text-area.blade.php) is such a card too, marked data-tx-card: «Soạn thảo»
// lists its own cards only. A card with a row for the address ([data-pv-link], text-foot.blade.php) takes a
// link there, by the button or Ctrl+K, and says one thing at a time in the line under its text; the row is
// part of the card: going into it is not leaving the text. The other cards ask in the browser's own box.

const PV_BLOCK = { h2: 'h2', h3: 'h3', p: 'p', quote: 'blockquote' };
const PV_RUN = { bold: 'bold', italic: 'italic', underline: 'underline', ul: 'insertUnorderedList', ol: 'insertOrderedList', clear: 'removeFormat' };
const PV_KEEP = 'img, iframe, video, table, hr';
const PV_CARD = '[data-pv-card], [data-tx-card]';
// a button of the bar is pressed while the caret is in what it makes
const PV_ON = { bold: 'strong, b', italic: 'em, i', underline: 'u', h2: 'h2', h3: 'h3', p: 'p', quote: 'blockquote', link: 'a[href]' };
const PV_LINE = 'p, li, h1, h2, h3, h4, h5, h6, td, th, pre';
// where the caret was in the text left last: the panel and the large card write the same field, and going
// from one to the other goes on where one was
let spot = null;
const PV_ROW = ['keydown', 'input', 'change', 'focusout'];
const PV_WRITES = ['beforeinput', 'input', 'paste', 'cut', 'drop', 'compositionstart'];
// keys that only move the caret or read; any other key may write (the engine answers some itself, with no
// beforeinput). A shortcut that formats is a command of the engine's
const PV_READS = /^(Shift|Control|Alt|AltGraph|Meta|CapsLock|NumLock|ScrollLock|Escape|Arrow\w+|Home|End|Page\w+|ContextMenu|PrintScreen|F\d+)$/;

const mayWrite = (e) => !PV_READS.test(e.key) && !((e.ctrlKey || e.metaKey) && !e.altKey && /^[acfprst]$/i.test(e.key));
// a key while a letter is being composed is the keyboard's (Safari says so by its code only)
const isComposing = (e) => e.isComposing || e.keyCode === 229;
const isLinkKey = (e) => (e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && String(e.key).toLowerCase() === 'k';

// the form's own frame of the field $target shows $html too, now or once it starts
const toFrames = (target, html) => {
    for (const frame of frames) {
        if (frame.target === target && frame.wrap.isConnected) {
            frame.setHtml(html);
        }
    }
};

export function proseAreas(root) {
    registerLanguages();
    keepNewest();
    const words = JSON.parse(root.dataset.pvWords || '{}');
    const areas = new Map();

    const cardOf = (el) => el?.closest?.(PV_CARD) || null;
    const stateOf = (card) => (card ? areas.get(card.querySelector('[data-pv-area]')) : undefined);
    const liveRange = (st) => {
        const sel = st.editor.s.sel;
        if (!sel || !sel.rangeCount) {
            return null;
        }
        const r = sel.getRangeAt(0);

        return st.body.contains(r.commonAncestorContainer) ? r : null;
    };
    const keep = (st) => {
        const r = liveRange(st);
        if (r) {
            st.saved = r.cloneRange();
        }
    };
    const restore = (st) => {
        if (liveRange(st)) {
            return;
        }
        if (st.saved && st.body.contains(st.saved.commonAncestorContainer)) {
            st.editor.s.selectRange(st.saved);
        } else {
            st.editor.s.focus();
        }
    };
    // the area's HTML as it is kept: '' for an area with nothing in it
    const htmlOf = (st) => (st.body.textContent.trim() === '' && !st.body.querySelector(PV_KEEP) ? '' : st.simple ? simpleHtml(st.editor.value) : moveInlineStyles(st.editor.value));
    // $html as the browser spells it, with what a save keeps of it
    const spelt = (st, html) => {
        if (st.simple) {
            return simpleHtml(html);
        }
        const tpl = document.createElement('template');
        tpl.innerHTML = html;

        return tpl.innerHTML;
    };
    // the newest text of a card: the form's; as it was drawn only where the form has none
    const textOf = (card) => {
        const field = card.querySelector('[data-pv-sync]');
        const text = field ? formText(field) : undefined;

        return typeof text === 'string' ? text : card.dataset.pvNow || '';
    };
    // the form's text is what the area holds now: st.text as it was sent, st.base as the engine spells it,
    // st.last as the engine spells what the field has (st.sent)
    const settle = (st, text) => {
        st.text = text;
        st.sent = text;
        st.base = htmlOf(st);
        st.last = st.base;
        st.wrote = false;
        st.owed = false;
    };
    const push = (st) => {
        const now = htmlOf(st);
        if (!st.wrote && (now === st.last || sameText(now, st.last))) {
            st.base = st.base === st.last ? now : st.base;
            st.last = now;

            return;
        }
        const html = now === st.base ? st.text : now;
        st.last = now;
        const sync = st.card.querySelector('[data-pv-sync]');
        // the field is checked too: a server reply can rewrite it (cleaned HTML) while the area keeps focus
        if (html === st.sent && (!sync || textOf(st.card) === html || spelt(st, textOf(st.card)) === spelt(st, html))) {
            return;
        }
        st.sent = html;
        st.owed = false;
        if (!sync) {
            return;
        }
        sync.value = html;
        sync.dispatchEvent(new Event('input', { bubbles: true }));
        st.told = false;
        toFrames(sync.getAttribute('wire:model'), html);
    };

    // an area of the panel (data-pv-send) is left: its field changed, sent as any field of the panel is
    const tell = (st) => {
        push(st);
        if (!st.told) {
            st.told = true;
            if (st.card.dataset.pvSend !== undefined) {
                st.card.querySelector('[data-pv-sync]')?.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
    };

    // the engine keeps invisible characters of its own in the text: they are no part of a line or a place in it
    const seen = (text) => text.replace(/\uFEFF/g, '');
    const lineText = (el) => seen(el.textContent).replace(/\s+/g, ' ').trim();
    const leaveSpot = (st) => {
        const r = st.saved;
        const line = around(st, PV_LINE);
        spot = null;
        if (!r || !line || !line.contains(r.startContainer)) {
            return;
        }
        const upTo = r.cloneRange();
        upTo.setStart(line, 0);
        upTo.setEnd(r.startContainer, r.startOffset);
        const before = upTo.cloneContents();
        spot = {
            target: st.card.querySelector('[data-pv-sync]')?.getAttribute('wire:model'),
            line: [...st.body.querySelectorAll(PV_LINE)].indexOf(line),
            text: lineText(line),
            at: seen(before.textContent).length + before.querySelectorAll('br').length,   // a break counts as one
        };
    };
    // the caret where it was left; the line must still say the same, or another text is in this field now
    const toSpot = (st) => {
        const line = spot && spot.target === st.card.querySelector('[data-pv-sync]')?.getAttribute('wire:model')
            ? st.body.querySelectorAll(PV_LINE)[spot.line] : null;
        if (!line || lineText(line) !== spot.text) {
            return;
        }
        const r = document.createRange();
        r.selectNodeContents(line);
        r.collapse(false);
        let left = spot.at;
        const walk = document.createTreeWalker(line, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
        for (let node = walk.nextNode(); node; node = walk.nextNode()) {
            if (node.nodeName === 'BR') {
                if (left === 0) {
                    r.setStartBefore(node);
                    break;
                }
                left--;
            } else if (node.nodeType === 3) {
                const length = seen(node.data).length;
                if (left <= length) {
                    let i = 0;
                    for (let n = left; n > 0; i++) {
                        n -= node.data[i] === '\uFEFF' ? 0 : 1;
                    }
                    r.setStart(node, i);
                    break;
                }
                left -= length;
            }
        }
        r.collapse(true);
        st.editor.s.selectRange(r);
        line.scrollIntoView({ block: 'nearest' });
    };

    // the element of $names the caret stands in, inside the area
    const around = (st, names) => {
        const r = liveRange(st) || st.saved;
        let at = r?.startContainer;
        // a selection made around an element starts in it
        for (let inner = r && !r.collapsed && at.nodeType === 1 ? at.childNodes[r.startOffset] : null; inner; inner = inner.firstChild) {
            at = inner;
        }
        const el = (at?.nodeType === 1 ? at : at?.parentElement)?.closest(names);

        return el && el !== st.body && st.body.contains(el) ? el : null;
    };
    const linking = (st) => st.row?.hidden === false;
    // the area or its link row has the focus
    const inside = (st) => st.body.contains(document.activeElement) || !!st.row?.contains(document.activeElement);
    // the line under the text: words chosen, else more text below, else what Enter does
    const say = (st) => {
        const r = st.body.contains(document.activeElement) ? liveRange(st) : null;
        const now = r && !r.collapsed && r.toString().trim() !== '' ? 'chosen' : st.host.dataset.pvMore !== undefined ? 'more' : 'enter';
        for (const line of st.lines) {
            line.hidden = line.dataset.pvSay !== now;
        }
    };
    // whether more text waits below what the area shows: more than the blank under the last line, which stays
    // out of sight while one writes there
    const reach = (st) => {
        const box = st.scroller;
        st.host.toggleAttribute('data-pv-more', box.scrollHeight - box.clientHeight - box.scrollTop > 16);
        say(st);
    };
    const paint = (st) => {
        const list = around(st, 'ul, ol')?.localName;
        for (const button of st.card.querySelectorAll('[data-pv-cmd]')) {
            const cmd = button.dataset.pvCmd;
            if (PV_ON[cmd] || PV_RUN[cmd]?.endsWith('List')) {
                button.setAttribute('aria-pressed', String(PV_ON[cmd] ? around(st, PV_ON[cmd]) !== null || (cmd === 'link' && linking(st)) : list === cmd));
            }
        }
    };
    const onCaret = () => {
        for (const st of areas.values()) {
            if (liveRange(st)) {
                paint(st);
            }
            say(st);
        }
    };

    // the link row away, the caret and the words chosen back in the area when the row had the focus
    const closeLink = (st) => {
        if (!linking(st)) {
            return;
        }
        if (inside(st)) {
            st.body.focus({ preventScroll: true });
            if (st.saved && st.body.contains(st.saved.commonAncestorContainer)) {
                st.editor.s.selectRange(st.saved);
            }
        }
        st.row.hidden = true;
        paint(st);
        say(st);
    };
    const badLink = (st, bad) => {
        const why = st.row.querySelector('[data-pv-link-bad]');
        why.hidden = !bad;
        st.url.setAttribute('aria-invalid', String(bad));
        st.url.toggleAttribute('aria-describedby', bad);
        if (bad) {
            st.url.setAttribute('aria-describedby', why.id);
        }
    };

    // the form's text into the area
    const show = (st, text) => {
        // the same text spelt the server's way stays as it is, caret and undo with it
        if (spelt(st, text) !== spelt(st, st.sent)) {
            // putting it there is no typing: the engine's own change says nothing
            st.quiet = true;
            st.editor.value = text;
            st.quiet = false;
            st.saved = null;
            // the words a link was being put on are gone
            closeLink(st);
        }
        settle(st, text);
        paint(st);
    };
    // the area after the form's text: one being written in keeps its own until it is left; one only clicked
    // in shows the form's, or the next letter typed would send the old text back
    const follow = (st, left = false) => {
        const text = textOf(st.card);
        st.owed = text !== st.sent;
        if (st.owed && (left || !((st.wrote || st.last !== st.base) && inside(st)))) {
            show(st, text);
        }
    };

    const mount = (host) => {
        const card = cardOf(host);
        const now = textOf(card);
        const ta = document.createElement('textarea');
        ta.value = now;
        host.replaceChildren(ta);
        if (card.dataset.pvSend !== undefined) {
            // the engine's own «change» as one writes is no field left: heard outside, each would be a request
            ta.addEventListener('change', (e) => e.stopPropagation());
        }
        const simple = card.dataset.pvSimple !== undefined;
        // a simple text holds no video, so the address of one stays a link
        const more = simple ? { link: { processVideoLink: false } } : {};
        const editor = Jodit.make(ta, { ...editorOptions(host.dataset.pvPh), ...more, minHeight: Number(host.dataset.pvMin) || 180, events: tagEvents() });
        const body = editor.editor;
        body.setAttribute('role', 'textbox');
        body.setAttribute('aria-multiline', 'true');
        if (host.dataset.pvLabel) {
            body.setAttribute('aria-label', host.dataset.pvLabel);
        }
        const st = { host, card, editor, body, saved: null, told: true, simple };
        st.row = card.querySelector('[data-pv-link]');
        st.url = st.row?.querySelector('[data-pv-url]');
        st.lines = card.querySelectorAll('[data-pv-say]');
        st.scroller = body.closest('.jodit-workplace') || host;
        const line = card.querySelector('[data-pv-line]');
        if (line) {
            body.setAttribute('aria-describedby', line.id);
        }
        settle(st, now);
        paint(st);
        st.onOut = (e) => {
            keep(st);
            leaveSpot(st);
            say(st);
            // from the text to its link row, or back: not left
            if (e.relatedTarget && (st.body.contains(e.relatedTarget) || st.row?.contains(e.relatedTarget))) {
                return;
            }
            tell(st);
            // what the engine still tidies of the text just written is no writing
            st.wrote = false;
            // a text held back while the area was written in
            if (st.owed) {
                follow(st, true);
            }
        };
        body.addEventListener('focusout', st.onOut);
        st.onIn = () => say(st);
        body.addEventListener('focusin', st.onIn);
        if (st.row) {
            st.row.hidden = true;
            // the address is the row's own: no field of the form, so nothing outside hears it typed
            st.onRow = (e) => {
                if (e.type === 'focusout') {
                    st.onOut(e);
                } else if (e.type !== 'keydown') {
                    e.stopPropagation();
                    badLink(st, false);
                } else if (!isComposing(e) && (e.key === 'Escape' || isLinkKey(e) || (e.key === 'Enter' && e.target === st.url))) {
                    e.preventDefault();
                    e.stopPropagation();
                    if (e.key === 'Escape') {
                        closeLink(st);
                    } else if (e.key === 'Enter') {
                        applyLink(st);
                    }
                }
            };
            PV_ROW.forEach((name) => st.row.addEventListener(name, st.onRow));
        }
        // before the engine answers the same event
        st.onWrite = () => {
            st.wrote = true;
        };
        st.onKey = (e) => {
            // before the engine, the builder and the page answer the same key
            if (st.row && !isComposing(e) && (isLinkKey(e) || (e.key === 'Escape' && linking(st)))) {
                e.preventDefault();
                e.stopImmediatePropagation();
                if (e.key === 'Escape') {
                    keep(st);
                    closeLink(st);
                } else {
                    openLink(st);
                }

                return;
            }
            // Tab writes in a table only (its last cell gets a new row)
            if (e.key === 'Tab' ? around(st, 'td, th') : mayWrite(e)) {
                st.wrote = true;
            }
        };
        PV_WRITES.forEach((name) => body.addEventListener(name, st.onWrite, true));
        body.addEventListener('keydown', st.onKey, true);
        bindDrop(editor);
        editor.events.on('beforeCommand', (name) => {
            if (String(name).toLowerCase() !== 'selectall') {
                st.wrote = true;
            }
        });
        // Jodit's change (debounced) puts the text into the card's field as it is typed, so the unsaved
        // guard sees it; the field's input is held back from the server while the area is written in
        // (typed() in admin-builder.js), so no request follows a keystroke
        editor.events.on('change', () => st.quiet || push(st));
        // a simple text shows what a save will keep of what was pasted into it
        editor.events.on('afterPaste', () => {
            if (st.simple) {
                editor.s.save();
                simplify(body);
                editor.s.restore();
                editor.synchronizeValues();
            }
        });
        areas.set(host, st);
        if (st.lines.length > 0) {
            st.onReach = () => reach(st);
            st.scroller.addEventListener('scroll', st.onReach, { passive: true });
            st.sized = new ResizeObserver(st.onReach);
            st.sized.observe(body);
            st.sized.observe(st.scroller);
        }
    };
    const unmount = (host, st) => {
        st.body.removeEventListener('focusout', st.onOut);
        st.body.removeEventListener('focusin', st.onIn);
        if (st.row) {
            PV_ROW.forEach((name) => st.row.removeEventListener(name, st.onRow));
            st.row.hidden = true;
        }
        st.sized?.disconnect();
        st.scroller.removeEventListener('scroll', st.onReach);
        host.removeAttribute('data-pv-more');
        PV_WRITES.forEach((name) => st.body.removeEventListener(name, st.onWrite, true));
        st.body.removeEventListener('keydown', st.onKey, true);
        st.editor.destruct();
        host.replaceChildren();
        areas.delete(host);
    };

    const badUrl = (url) => linkVerdict(url) !== 'good' && !/^\/(?![/\\])\S*$/.test(url);
    // $url on the words chosen or on the link the caret is in (old); '' takes that link away, its words stay
    const setLink = (st, url, old) => {
        restore(st);
        const r = liveRange(st);
        if (url === '') {
            st.editor.s.save();
            old.replaceWith(...old.childNodes);
            st.editor.s.restore();
            st.editor.synchronizeValues();
        } else if (old && (!r || r.collapsed)) {
            old.setAttribute('href', url);
            st.editor.synchronizeValues();
        } else if (!r || r.collapsed) {
            st.editor.s.insertHTML(`<a href="${escapeHtml(url)}">${escapeHtml(url)}</a>`);
        } else {
            st.editor.execCommand('createLink', false, url);
        }
    };
    const askLink = (st) => {
        const old = around(st, 'a[href]');
        const raw = window.prompt(words.ask || '', old?.getAttribute('href') || 'https://');
        if (raw === null) {
            return;
        }
        const url = raw.trim();
        if (linkVerdict(url) === 'empty') {
            if (old) {
                setLink(st, '', old);
            }
        } else if (badUrl(url)) {
            toast(words.bad || '');
        } else {
            setLink(st, url, old);
        }
    };
    // what a link would go on: the link the caret is in, whether words are chosen; null for neither
    const linkAt = (st) => {
        const r = liveRange(st) || st.saved;
        const old = around(st, 'a[href]');
        const chosen = !!r && !r.collapsed && st.body.contains(r.commonAncestorContainer) && r.toString().trim() !== '';
        if (!old && !chosen) {
            toast(words.pick || '');

            return null;
        }

        // changing the address of the link itself, and nothing beside it
        return { old, own: !!old && (!chosen || old.contains(r.commonAncestorContainer)) };
    };
    const openLink = (st) => {
        // already being typed: the address stays
        if (linking(st) && st.row.contains(document.activeElement)) {
            st.url.focus();

            return;
        }
        const at = linkAt(st);
        if (!at) {
            return;
        }
        keep(st);
        st.url.value = at.old?.getAttribute('href') || 'https://';
        badLink(st, false);
        st.row.hidden = false;
        st.url.focus();
        paint(st);
    };
    const applyLink = (st) => {
        const at = linkAt(st);
        if (!at) {
            return;
        }
        const url = st.url.value.trim();
        const gone = linkVerdict(url) === 'empty';
        const same = at.own && url === at.old.getAttribute('href');
        if (gone ? !at.old : !same && badUrl(url)) {
            badLink(st, true);
            st.url.focus();

            return;
        }
        closeLink(st);
        if (!same) {
            setLink(st, gone ? '' : url, at.old);
            keep(st);
            st.wrote = true;
            push(st);
            paint(st);
        }
    };
    const run = (st, cmd) => {
        if (cmd === 'link' && st.row) {
            openLink(st);

            return;
        }
        if (cmd === 'link') {
            askLink(st);
        } else {
            restore(st);
            if (PV_BLOCK[cmd]) {
                st.editor.execCommand('formatblock', false, PV_BLOCK[cmd]);
            } else if (PV_RUN[cmd]) {
                st.editor.execCommand(PV_RUN[cmd]);
            }
        }
        keep(st);
        st.wrote = true;
        push(st);
        paint(st);
    };

    // a press on the bar keeps the caret where it is in the area
    const onDown = (e) => {
        if (e.target.closest?.('[data-pv-cmd], [data-pv-link] button')) {
            e.preventDefault();
        }
    };
    const onClick = (e) => {
        const button = e.target.closest?.('[data-pv-cmd], [data-pv-link] button');
        const st = button && root.contains(button) ? stateOf(cardOf(button)) : undefined;
        if (st && button.dataset.pvCmd) {
            run(st, button.dataset.pvCmd);
        } else if (st) {
            (button.dataset.pvLinkOk === undefined ? closeLink : applyLink)(st);
        }
    };
    root.addEventListener('mousedown', onDown);
    root.addEventListener('click', onClick);
    document.addEventListener('selectionchange', onCaret);

    const sync = () => {
        const hosts = new Set(root.querySelectorAll('[data-pv-area]'));
        for (const [host, st] of areas) {
            if (!hosts.has(host) || !host.isConnected) {
                unmount(host, st);
            }
        }
        for (const host of hosts) {
            const st = areas.get(host);
            if (st) {
                follow(st);
            } else {
                mount(host);
            }
        }
    };
    sync();
    const engine = {
        root,
        sync,
        // what was typed a moment ago into its field, before an answer is
        push: () => areas.forEach((st) => push(st)),
        // the newest words of a field, put back after an answer
        back: toFrames,
        // another block's text is in this field now: nothing written here goes into it
        moved: (field) => {
            const st = stateOf(cardOf(field));
            if (st) {
                st.wrote = false;
                st.last = st.base = htmlOf(st);
            }
        },
    };
    engines.add(engine);

    return {
        sync,
        // the area of the block at $i (data-pv-i) into view, the caret in it, where it was left when this text
        // was the last one written in; none named: the panel's one
        focus(i) {
            const card = root.querySelector(i === undefined ? '[data-tx-card]' : `[data-pv-card][data-pv-i="${i}"]`);
            const st = stateOf(card);
            if (st) {
                card.scrollIntoView({ block: 'nearest' });
                st.editor.s.focus();
                toSpot(st);
            }
        },
        // every area's HTML into its field (before a call that must carry it)
        flush() {
            for (const st of areas.values()) {
                tell(st);
            }
        },
        destroy() {
            engines.delete(engine);
            root.removeEventListener('mousedown', onDown);
            root.removeEventListener('click', onClick);
            document.removeEventListener('selectionchange', onCaret);
            for (const [host, st] of areas) {
                unmount(host, st);
            }
        },
    };
}
