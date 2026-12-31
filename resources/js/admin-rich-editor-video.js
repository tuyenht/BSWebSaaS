// The video of the writing frame (board 06): in the writing area it is a preview card, never a running
// player, and a press on the card opens its dialog (App\…\WithMediaLibraryPicker::openVideoEdit).
//
// The stored text keeps its own form, `<div class="video-embed"><iframe src="…"></iframe></div>`.
// holdVideos() turns that into the card the writing area shows: the frame becomes an element of our own
// (`jodit-media`, its address in `data-bs-src`) that loads nothing and that the engine keeps as it is: it
// removes an iframe whose address it does not know, and puts a `<br>` in a box that holds only a tag it
// does not count as content. releaseVideos() takes exactly those additions off again. Both work on the
// text, so what they do not touch stays as it was, byte for byte.
//
// Only a box that holds one video and nothing else becomes a card: a card is changed and removed whole, so
// words or a second video in its box would go with it. Such a box stays the engine's, marked so that the
// page's styles show all it holds. A playlist or a channel's live page stays a plain frame too: the dialog
// edits one video and would drop the list.
//
// Only the page's writing frame uses this; the page builder's text areas know no cards.
// Plain DOM and strings, testable without the page (tests/js/admin-rich-editor-video.test.mjs).

const NAME = `[^\\s"'=<>/]+`;
const VALUE = `(?:\\s*=\\s*(?:"[^"]*"|'[^']*'|[^\\s"'>]+))?`;
const ATTRS = `(?:\\s+${NAME}${VALUE})*\\s*`;
const BOX = new RegExp(`<div(${ATTRS})>(?:(\\s*)<iframe(${ATTRS})>([^<]*)</iframe>(\\s*)</div>)?`, 'gi');
const HELD_BOX = new RegExp(`<div${ATTRS}>`, 'gi');
const HELD_FRAME = new RegExp(`<jodit-media${ATTRS}>(?:<hr>)?`, 'gi');
const HELD_DEL = new RegExp(`<input data-bs-card-del=""${ATTRS}>`, 'gi');
const PLAYER = /^(?:https?:)?\/\/(?:www\.youtube(?:-nocookie)?\.com\/embed\/(?!videoseries|live_stream)([\w-]{5,20})|player\.vimeo\.com\/video\/\d{6,12})(?=[/?#]|$)/i;
const VIDEO_CLASS = /\sclass="(?:[^"]*\s)?video-embed(?:\s[^"]*)?"/i;
const CARD = '[data-bs-card]';

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

const optionsOf = (src) => new URLSearchParams(String(src).split('#')[0].split('?')[1] || '');

// The player address in a frame's attributes when it plays one video, or null.
function playerOf(frame) {
    const src = /\ssrc="([^"]*)"/i.exec(frame)?.[1].replace(/&amp;/g, '&');
    const known = src && PLAYER.exec(src);
    const options = optionsOf(src);

    // a video that repeats names itself as its own playlist
    return known && !options.has('list') && [null, known[1]].includes(options.get('playlist')) ? src : null;
}

/** The line of a card: the provider and, of the options in its address, the ones that are on. */
export function videoLine(src, className, words = {}) {
    const query = optionsOf(src);
    const autoplay = query.get('autoplay') === '1';
    const ratio = /video-embed--(\d+)x(\d+)/.exec(className);

    return [
        /vimeo/i.test(String(src).split('?')[0]) ? 'Vimeo' : 'YouTube',
        autoplay ? words.autoplay : '',
        query.get('loop') === '1' ? words.loop : '',
        query.get('controls') === '0' && !autoplay ? words.noControls : '',
        ratio ? `${ratio[1]}:${ratio[2]}` : '16:9',
    ].filter(Boolean).join(' · ');
}

/** Stored text → what the writing area holds. Text already held comes back unchanged. */
export function holdVideos(html, words = {}) {
    if (typeof html !== 'string' || !/<iframe\b/i.test(html)) {
        return html;
    }

    return html.replace(BOX, (all, div, gap, frame, inside, end) => {
        if (!VIDEO_CLASS.test(div) || div.includes(' data-bs-')) {
            return all;
        }
        if (frame === undefined) {
            return `<div${div} data-bs-mixed="">`;
        }
        const src = playerOf(frame);
        if (!src) {
            return all;
        }
        const line = videoLine(src, /\sclass="([^"]*)"/i.exec(div)[1], words);
        const card = ` data-bs-card="" contenteditable="false" tabindex="0" role="button" aria-label="${esc(`${words.edit || ''}: ${line}`)}" data-bs-line="${esc(line)}"`;
        // a field, as the engine takes an empty span out; its word is no part of the text's words
        const del = `<input data-bs-card-del="" type="button" tabindex="-1" aria-hidden="true" value="${esc(words.remove || '')}" title="${esc(words.removeTitle || '')}">`;

        // the hidden rule tells the engine there is content: once the last words are deleted it empties a text
        // that holds no picture, table, frame or rule, and the videos would go too
        return `<div${div}${card}>${gap}${del}<jodit-media${frame.replace(/\ssrc="/i, ' data-bs-src="')}><hr>${inside}</jodit-media>${end}</div>`;
    });
}

/** What the writing area holds → the text that is stored. */
export function releaseVideos(html) {
    if (typeof html !== 'string' || !html.includes('data-bs-')) {
        return html;
    }

    return html
        .replace(HELD_DEL, '')
        .replace(HELD_BOX, (tag) => (tag.includes(' data-bs-card=""')
            ? tag.replace(/\s(?:data-bs-card|data-bs-line|contenteditable|tabindex|role|aria-label)="[^"]*"/g, '')
            : tag.replace(' data-bs-mixed=""', '')))
        .replace(HELD_FRAME, (tag) => tag.replace(/<hr>$/, '').replace('<jodit-media', '<iframe').replace(/\sdata-bs-src="/, ' src="'))
        .replaceAll('</jodit-media>', '</iframe>');
}

// What a pasted box and frame may keep: the engine's cleaning takes everything but the address, and the text
// may come from any page.
const PASTED = /^(?:src|loading|allow|allowfullscreen|title)$/i;

/** The engine's own hooks, given with its options so they are in place before it takes its first text. */
export function videoEvents(words) {
    let pasted = [];

    return {
        // the source view, undo and a document set from outside all come in as stored text
        beforeSetValueToEditor: (value) => (typeof value === 'string' ? holdVideos(value, words) : undefined),
        afterGetValueFromEditor: (data) => {
            data.value = releaseVideos(data.value);
        },
        // The cleaning of pasted text drops the box's class, and with it the video: each video waits outside,
        // a mark that the cleaning leaves alone holds its place, and it goes back in as a card.
        processPaste: (event, text) => {
            if (typeof text !== 'string') {
                return undefined;
            }
            pasted = [];
            const marked = releaseVideos(text).replace(BOX, (all, div, gap, frame) => {
                if (frame === undefined || !VIDEO_CLASS.test(div) || !playerOf(frame)) {
                    return all;
                }
                const shape = /\svideo-embed--\d+x\d+(?=[\s"])/i.exec(div)?.[0].trim();
                const kept = frame.replace(new RegExp(`\\s+(${NAME})${VALUE}`, 'g'), (attr, name) => (PASTED.test(name) ? attr : ''));
                pasted.push(`<div class="video-embed${shape ? ` ${shape}` : ''}"><iframe${kept.trimEnd()}></iframe></div>`);

                return `<div rel="bs-video-${pasted.length - 1}"></div>`;
            });

            return marked === text ? undefined : marked;
        },
        beforePasteInsert: (html) => (typeof html === 'string' && html.includes('bs-video-')
            ? html.replace(/<div rel="bs-video-(\d+)"><\/div>/g, (all, n) => holdVideos(pasted[n] || '', words))
            : undefined),
    };
}

export const videoCards = (body) => [...body.querySelectorAll(CARD)];

/** The player address and wrapper classes of a card, as the server reads them. */
export function videoOf(card) {
    return { src: card.querySelector('jodit-media')?.getAttribute('data-bs-src') || '', className: card.className };
}

// ── places in the text around a card ──
const INLINE = /^(?:A|ABBR|B|CITE|CODE|DEL|EM|FONT|I|INS|KBD|LABEL|MARK|Q|S|SMALL|SPAN|STRIKE|STRONG|SUB|SUP|U)$/;
const LINE = /^(?:ADDRESS|H[1-6]|P|PRE)$/;
const HOLDER = /^(?:BLOCKQUOTE|DIV|LI|OL|UL)$/;
const NOTHING = /^[\u200B\uFEFF]*$/; // the engine's own invisible marks
const SPACE = /^[\s\u200B\uFEFF]*$/; // every space, a kept one too
const BLANK = /^[ \t\r\n\f\u200B\uFEFF]*$/; // the white space between two blocks, which no one sees

const isCard = (node) => node?.nodeType === 1 && node.matches(CARD);
const cardAround = (node) => (node?.nodeType === 1 ? node : node?.parentElement)?.closest(CARD) || null;
const placeOf = (node) => [...node.parentNode.childNodes].indexOf(node);

// The nearest node on that side ('previousSibling' / 'nextSibling') that is not text of that kind.
function beside(node, way, empty = BLANK) {
    let next = node?.[way];
    while (next && next.nodeType === 3 && empty.test(next.data)) {
        next = next[way];
    }

    return next || null;
}

// The first (or last) place to write in a node, as [node, offset]; null for a card, a picture, a rule or a table.
function edgeOf(node, last) {
    if (node?.nodeType === 3) {
        return [node, last ? node.length : 0];
    }
    const name = node?.nodeName;
    const line = LINE.test(name) || INLINE.test(name);
    if (node?.nodeType !== 1 || !(line || HOLDER.test(name)) || node.matches('.video-embed, [contenteditable="false"]')) {
        return null;
    }
    const way = last ? 'previousSibling' : 'nextSibling';
    const end = last ? node.lastChild : node.firstChild;
    const child = end?.nodeType === 3 && BLANK.test(end.data) ? beside(end, way) : end;
    if (!child) {
        return [node, 0];
    }
    if (child.nodeName === 'BR') {
        return [node, placeOf(child)];
    }

    return edgeOf(child, last) || (line ? [node, last ? node.childNodes.length : 0] : null);
}

function caretTo(editor, [node, offset]) {
    const range = node.ownerDocument.createRange();
    range.setStart(node, offset);
    range.collapse(true);
    editor.editor.focus({ preventScroll: true });
    editor.s.selectRange(range);
}

// An empty paragraph (an empty line, in a list item or cell that holds nothing else) in front of `next`.
function blankLine(parent, next) {
    const br = parent.ownerDocument.createElement('br');
    if (/^(?:LI|TD|TH)$/.test(parent.nodeName) && !parent.childNodes.length) {
        parent.append(br);

        return [parent, 0];
    }
    const p = parent.ownerDocument.createElement('p');
    p.append(br);
    parent.insertBefore(p, next);

    return [p, 0];
}

// The caret on the text right after a card; on a new empty paragraph where there is none.
function writeAfter(editor, card) {
    caretTo(editor, edgeOf(beside(card, 'nextSibling'), false) || blankLine(card.parentNode, card.nextSibling));
}

// A card stands between the lines, never in one: put into the middle of a line it parts it in two.
function partLine(card) {
    for (let line = card.parentNode; LINE.test(line.nodeName) || INLINE.test(line.nodeName); line = card.parentNode) {
        const rest = line.cloneNode(false);
        while (card.nextSibling) {
            rest.append(card.nextSibling);
        }
        line.after(card, rest);
        for (const part of [line, rest]) {
            if (NOTHING.test(part.textContent) && !part.querySelector('br, img, iframe, video, input')) {
                part.remove();
            }
        }
    }
}

/**
 * No caret and no edge of a selection stands inside a card: what is typed, put in or dropped there would go
 * with the video. A caret moves to the text beside the card (with `write`, to a new line when there is none),
 * a selection takes the card whole. Returns whether it moved something.
 */
export function leaveCards(editor, write = false) {
    const range = editor.s.sel?.rangeCount ? editor.s.sel.getRangeAt(0) : null;
    const [from, to] = range ? [cardAround(range.startContainer), cardAround(range.endContainer)] : [];
    if ((!from && !to) || !editor.editor.contains(range.commonAncestorContainer)) {
        return false;
    }
    if (from && from === to && range.collapsed) {
        const at = edgeOf(beside(from, 'nextSibling'), false) || (write ? null : edgeOf(beside(from, 'previousSibling'), true));
        if (at) {
            caretTo(editor, at);
        } else if (write) {
            writeAfter(editor, from);
        }

        return !!at || write;
    }
    const whole = range.cloneRange();
    if (from) {
        whole.setStartBefore(from);
    }
    if (to) {
        whole.setEndAfter(to);
    }
    editor.s.selectRange(whole);

    return true;
}

/** The card a Backspace or Delete at this collapsed caret takes out (board 06), or null. */
export function cardBeside(body, range, key) {
    if (!range || !range.collapsed || !body.contains(range.startContainer)) {
        return null;
    }
    const back = key === 'Backspace';
    const way = back ? 'previousSibling' : 'nextSibling';
    let box = range.startContainer;
    let near = null;
    if (box.nodeType === 3) {
        if (!NOTHING.test(back ? box.data.slice(0, range.startOffset) : box.data.slice(range.startOffset))) {
            return null;
        }
        near = beside(box, way, NOTHING);
        box = box.parentNode;
    } else {
        near = box.childNodes[back ? range.startOffset - 1 : range.startOffset] || null;
        const empty = box === body ? BLANK : NOTHING;
        near = near?.nodeType === 3 && empty.test(near.data) ? beside(near, way, empty) : near;
    }
    // Out of bold, a link … and of one line or quote, the only one of its list item or cell: past that the
    // caret and the card are in different places, and the key is the editor's own.
    let left = false;
    while (!near && box !== body && (INLINE.test(box.nodeName) || (!left && (LINE.test(box.nodeName) || /^(?:BLOCKQUOTE|DIV)$/.test(box.nodeName))))) {
        left = left || !INLINE.test(box.nodeName);
        near = beside(box, way, left ? BLANK : NOTHING);
        box = box.parentNode;
    }

    return isCard(near) ? near : null;
}

/**
 * What keeps a card whole while the engine works: its keys never take a card out on their own (cardBeside
 * decides that), nothing is put inside a card, and a card put into a line stands on its own.
 */
export function guardCards(editor) {
    const body = editor.editor;
    const off = new Set();
    editor.o.delete = { ...editor.o.delete, disableCases: off };
    editor.events
        .on('backSpaceBeforeCases', (back, mark) => {
            // the engine looks past any space, out of the caret's block and into the next one
            const [way, end] = back ? ['previousSibling', 'lastChild'] : ['nextSibling', 'firstChild'];
            const past = (node) => (node?.nodeType === 3 && SPACE.test(node.data) ? beside(node, way, SPACE) : node);
            let box = mark;
            while (box !== body && !beside(box, way, SPACE)) {
                box = box.parentNode;
            }
            let near = box === body ? null : beside(box, way, SPACE);
            while (near && !isCard(near)) {
                near = past(near[end]);
            }
            off[near ? 'add' : 'delete']('remove-not-editable');
        })
        .on('backSpaceAfterDelete', () => {
            leaveCards(editor, true);
        })
        .on('beforeCommand', () => {
            leaveCards(editor);
        })
        .on('beforeInsertNode', () => {
            leaveCards(editor, true);
        })
        .on('afterInsertNode', () => {
            videoCards(body).forEach(partLine);
            leaveCards(editor, true);
        });
}

/**
 * Put a server-built video (stored form) where a card is, or take the card out (html null): one step
 * for Undo. Returns the new card, if there is one. After a removal the caret is with the text that stood
 * next to the card: where the writer had it there, else right after the card, else right before it.
 */
export function changeVideo(editor, card, html, words) {
    editor.synchronizeValues();
    let next = null;
    if (html === null) {
        const parent = card.parentNode;
        const after = beside(card, 'nextSibling');
        const before = beside(card, 'previousSibling');
        const live = editor.s.sel?.rangeCount ? editor.s.sel.getRangeAt(0) : null;
        const stays = live?.collapsed && [before, after].some((node) => edgeOf(node, false) && node.contains(live.startContainer))
            ? [live.startContainer, live.startOffset] : null;
        const follow = card.nextSibling;
        card.remove();
        caretTo(editor, stays || edgeOf(after, false) || edgeOf(before, true) || blankLine(parent, follow));
    } else {
        const box = card.ownerDocument.createElement('div');
        box.innerHTML = holdVideos(html, words);
        next = box.firstElementChild;
        card.replaceWith(...box.childNodes);
        // what is put in next goes beside this video, wherever the writer was before pressing it
        const at = edgeOf(beside(next, 'nextSibling'), false) || edgeOf(beside(next, 'previousSibling'), true);
        if (at) {
            caretTo(editor, at);
        }
    }
    editor.synchronizeValues();

    return next;
}

/**
 * Press, keys and «Xóa» on the cards of one writing area. `open(card)` asks for the dialog,
 * `remove(card)` takes it out; `usable()` is false while the area may not be written in.
 */
export function bindVideoCards(wrap, editor, { open, remove, usable, range }) {
    const body = editor.editor;
    const take = (event) => {
        event.preventDefault();
        event.stopPropagation();
    };
    const onClick = (event) => {
        const card = event.target.closest?.(CARD);
        if (!card || !body.contains(card) || !usable()) {
            return;
        }
        take(event);
        (event.target.closest('[data-bs-card-del]') ? remove : open)(card);
    };
    // «Xóa» takes neither the focus nor the caret from the text
    const onDown = (event) => {
        if (event.target.closest?.('[data-bs-card-del]')) {
            event.preventDefault();
        }
    };
    const onKey = (event) => {
        if (!body.contains(event.target) || !usable()) {
            return;
        }
        const own = isCard(event.target) ? event.target : null;
        const plain = !event.ctrlKey && !event.metaKey && !event.altKey;
        if (own && plain && (event.key === 'Enter' || event.key === ' ')) {
            take(event);
            open(own);
        } else if (event.key === 'Backspace' || (event.key === 'Delete' && !event.shiftKey)) {
            const card = own || cardBeside(body, range(), event.key);
            if (card) {
                take(event);
                remove(card);
            }
        } else if (!own && plain && (event.key === 'Enter' || event.key.length === 1)) {
            leaveCards(editor, true);
        }
    };
    // Text with a card in it is cut, copied or dragged out in its stored form: the browser's own copy leaves
    // out what a card does not show, and that is the video's address.
    const onCarry = (event) => {
        if (!body.contains(event.target) || (event.type === 'cut' && !usable())) {
            return;
        }
        leaveCards(editor);
        const chosen = range();
        const data = event.clipboardData || event.dataTransfer;
        if (!data || !chosen || chosen.collapsed) {
            return;
        }
        const box = body.ownerDocument.createElement('div');
        box.append(chosen.cloneContents());
        if (!box.querySelector(CARD)) {
            return;
        }
        data.setData('text/plain', String(editor.s.sel));
        data.setData('text/html', releaseVideos(box.innerHTML));
        if (event.type === 'dragstart') {
            return;
        }
        take(event);
        if (event.type === 'cut') {
            editor.execCommand('delete');
        }
    };
    const heard = { click: onClick, mousedown: onDown, keydown: onKey, copy: onCarry, cut: onCarry, dragstart: onCarry };
    Object.entries(heard).forEach(([name, fn]) => wrap.addEventListener(name, fn, true));

    return () => Object.entries(heard).forEach(([name, fn]) => wrap.removeEventListener(name, fn, true));
}
