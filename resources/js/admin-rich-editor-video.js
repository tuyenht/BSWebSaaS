// The video of the writing frame (board 06): in the writing area it is a preview card, never a running
// player, and a press on the card opens its dialog (App\…\WithMediaLibraryPicker::openVideoEdit).
//
// The stored text keeps its own form, `<div class="video-embed"><iframe src="…"></iframe></div>`.
// holdVideos() turns that into the card the writing area shows. What stood in the box waits in the page's memory,
// and the box holds its ticket, `data-bs-card`: a random name that means nothing anywhere else. The browser leaves
// out what is not shown whenever it draws a block anew, but a box keeps its attributes; so what stands in the card
// itself is for the screen and the engine, and may go at any time. releaseVideos() writes the box from its ticket
// again; a card that leaves the page (cut, copied, dragged) leaves in the stored form.
//
// Both write on the text, so what they do not touch stays as it was, byte for byte. But whether a tag in a text is
// one is for the browser to say: a box or a ticket counts only where the browser, reading the text, has that
// element. What is written is read once more, and where it does not read as it should, a mark that stands on no
// element gets another name and the text is written again.
//
// Only a box that holds one video and nothing else becomes a card: a card is changed and removed whole, so
// words or a second video in its box would go with it. Such a box stays the engine's, marked so that the
// page's styles show all it holds. A playlist or a channel's live page stays a plain frame too: the dialog
// edits one video and would drop the list.
//
// Only the page's writing frame uses this; the page builder's text areas know no cards.
// Plain DOM and strings, testable without the page (tests/js/admin-rich-editor-video.test.mjs).

// The white space of a tag as the browser knows it; a no-break space is none.
const GAP = '[ \\t\\n\\f\\r]';
const NAME = `[^ \\t\\n\\f\\r"'=<>/]+`;
const VALUE = `(?:${GAP}*=${GAP}*(?:"[^"]*"|'[^']*'|[^ \\t\\n\\f\\r"'<>]+))?`; // no run goes on past the next tag
const ATTRS = `(?:${GAP}+${NAME}${VALUE})*${GAP}*`;
const INSIDE = `${GAP}*<iframe(${ATTRS})>[^<]*</iframe>${GAP}*`;
const BOX = new RegExp(`<div(${ATTRS})>(?:(${INSIDE})</div>)?`, 'gi');
const ONE = new RegExp(`^${INSIDE}$`, 'i');
const ATTR = new RegExp(`${GAP}+(${NAME})(?:="([^"]*)"|${VALUE})`, 'g'); // its name, and its value in double quotes
const TAG = new RegExp(`<([a-z][\\w-]*)(${ATTRS})>((?:${GAP}|<br>)*)|</div>`, 'gi');
const HELD_INSIDE = new RegExp(`<input data-bs-card-del=""${ATTRS}>|<jodit-media${ATTRS}>(?:<hr>)?|</jodit-media>`, 'gi');
const MINE = /^(?:data-bs-card|data-bs-line|data-bs-mixed|contenteditable|tabindex|role|aria-label)$/i;
const PLAYER = /^(?:https?:)?\/\/(?:www\.youtube(?:-nocookie)?\.com\/embed\/(?!videoseries|live_stream)([\w-]{5,20})|player\.vimeo\.com\/video\/\d{6,12})(?=[/?#]|$)/i;
const MARK = /data-bs-(?=card|line|mixed)/gi;
const VIDEO_CLASS = new RegExp(`(?:^|${GAP})video-embed(?:${GAP}|$)`, 'i');
const CARD = '[data-bs-card]';

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

const optionsOf = (src) => new URLSearchParams(String(src).split('#')[0].split('?')[1] || '');

// The attributes in a tag's text, one by one: what looks like one inside the value of another is none.
const readAttrs = (attrs) => [...String(attrs).matchAll(ATTR)].map(([, name, value]) => [name.toLowerCase(), value]);
const namesOf = (attrs) => readAttrs(attrs).map(([name]) => name);

// The value of the one attribute of that name, written in double quotes as we and the server write it.
function valueOf(attrs, name) {
    const own = readAttrs(attrs).filter(([key]) => key === name);

    return own.length === 1 ? own[0][1] : undefined;
}

// The player address in a frame's attributes when it plays one video, or null.
function playerOf(frame) {
    const src = valueOf(frame, 'src')?.replace(/&amp;/g, '&');
    const known = src && PLAYER.exec(src);
    const options = optionsOf(src);

    // a video that repeats names itself as its own playlist
    return known && !options.has('list') && [null, known[1]].includes(options.get('playlist')) ? src : null;
}

// Whether the browser, in a document that is not shown and loads nothing, finds in this text the same as the
// patterns above: that one frame with these attributes and this address, none of which runs something.
function readsTheSame(inside, frame, src) {
    if (!globalThis.DOMParser) {
        return false;
    }
    const { body } = new globalThis.DOMParser().parseFromString(`<body>${inside}`, 'text/html');
    const found = body.firstElementChild;
    const names = [...(found?.attributes || [])].map(({ name }) => name);

    return found?.nodeName === 'IFRAME' && body.querySelectorAll('*').length === 1
        && [...body.childNodes].every((node) => node === found || (node.nodeType === 3 && !/[^ \t\n\f\r]/.test(node.data)))
        && names.join(' ') === namesOf(frame).join(' ') && found.getAttribute('src') === src
        && !names.some((name) => name === 'srcdoc' || name.startsWith('on'));
}

// The player address when this text is the frame of one video and nothing else, or null. Every road asks here
// before it takes a frame as a video. A card's frame does not pass through the engine's cleaning, so a frame is
// taken only when the browser reads it the same way; any other stays the engine's.
function oneVideo(inside) {
    const frame = ONE.exec(inside)?.[1];
    const src = frame ? playerOf(frame) : null;

    return src && readsTheSame(inside, frame, src) ? src : null;
}

// The videos of this page's cards: ticket → { inside, src }, and the same inside → its one ticket, so that a text
// held twice is the same text. All the writing frames of a page share them, and none goes while the page lives.
const videos = new Map();
const tickets = new Map();

function ticketOf(inside, src) {
    if (!tickets.has(inside)) {
        const ticket = [...globalThis.crypto.getRandomValues(new Uint8Array(16))].map((n) => n.toString(16).padStart(2, '0')).join('');
        tickets.set(inside, ticket);
        videos.set(ticket, { inside, src });
    }

    return tickets.get(inside);
}

// A text as the browser reads it, in a document that is not shown, loads nothing and runs nothing.
function read(html) {
    const { body } = new globalThis.DOMParser().parseFromString('<!doctype html>', 'text/html');
    body.innerHTML = html;

    return body;
}

// What a page that runs scripts reads as text, a document without scripts reads as tags.
const shown = (el) => !el.closest('noscript');

// The boxes of a text, by their number in the order of BOX, that are boxes to the browser too, and not words in a
// comment, in an attribute or in a tag that holds plain text.
function standing(html) {
    let n = 0;
    // (without quotes: then the number changes nothing in how the rest is read)
    const body = read(html.replace(BOX, (all) => `<div data-bs-n=${n++}${all.slice('<div'.length)}`));

    return new Set([...body.querySelectorAll('div[data-bs-n]')].filter(shown).map((el) => Number(el.getAttribute('data-bs-n'))));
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

// The card, as text, for a box with these attributes whose inside is one video with this address.
function cardOf(div, inside, src, words) {
    const line = videoLine(src, valueOf(div, 'class'), words);
    const card = ` data-bs-card="${ticketOf(inside, src)}" contenteditable="false" tabindex="0" role="button" aria-label="${esc(`${words.edit || ''}: ${line}`)}" data-bs-line="${esc(line)}"`;
    // a field, as the engine takes an empty span out; its word is no part of the text's words
    const del = `<input data-bs-card-del="" type="button" tabindex="-1" aria-hidden="true" value="${esc(words.remove || '')}" title="${esc(words.removeTitle || '')}">`;

    // the hidden rule tells the engine there is content: once the last words are deleted it empties a text
    // that holds no picture, table, frame or rule, and the videos would go too
    return `<div${div}${card}>${del}<jodit-media><hr></jodit-media></div>`;
}

/** Stored text → what the writing area holds. Text already held comes back with every card whole. */
export function holdVideos(text, words = {}) {
    const html = releaseVideos(text);
    if (typeof html !== 'string' || !/<iframe\b/i.test(html) || !globalThis.DOMParser) {
        return html;
    }
    const real = standing(html);
    let n = 0;
    const held = html.replace(BOX, (all, div, inside) => {
        if (!real.has(n++) || !VIDEO_CLASS.test(valueOf(div, 'class'))) {
            return all;
        }
        if (inside === undefined) {
            return `<div${div} data-bs-mixed="">`;
        }
        const src = oneVideo(inside);

        return src ? cardOf(div, inside, src, words) : all;
    });

    return held === html || storedTree(read(held)).innerHTML === storedTree(read(html)).innerHTML ? held : html;
}

/**
 * What the writing area holds → the text that is stored. Words that came into a card's box go after it. A ticket
 * that is not of this page, or stands where the browser has no such box, goes, and nothing is written for it.
 */
export function releaseVideos(html) {
    if (typeof html !== 'string' || !/data-bs-(?:card|mixed)/i.test(html) || !globalThis.DOMParser) {
        return html;
    }
    const text = storedText(html);
    const tree = storedTree(read(html)).innerHTML;

    if (read(text).innerHTML === tree) {
        return text;
    }
    const named = marksOnElements(html);
    if (named !== html) {
        return releaseVideos(named);
    }

    // Written out, a few odd trees read as other elements the next time. Such a text stays as it came, without its marks.
    return elements(read(tree)) === elements(storedTree(read(html))) ? tree : html.replace(MARK, 'data-was-');
}

// The text with its marks only where the browser has an element. Any other gets a name that means nothing: a name
// for a name changes nothing in how the text is read.
function marksOnElements(html) {
    let n = 0;
    const body = read(html.replace(MARK, () => `data-n${n++}-`));
    const real = new Set([...body.querySelectorAll('*')].filter(shown)
        .flatMap((el) => [...el.attributes].map(({ name }) => /^data-n(\d+)-/.exec(name)?.[1])));
    n = 0;

    return html.replace(MARK, (mark) => (real.has(String(n++)) ? mark : 'data-was-'));
}

// Every element of a tree with its attributes, without the words.
const elements = (root) => [...root.querySelectorAll('*')]
    .map((el) => (el.nodeName === 'TEMPLATE' ? el.innerHTML : el.cloneNode(false).outerHTML)).join('');

// The stored form, written on the text itself.
function storedText(html) {
    const boxes = []; // for each box that is open: whether its end is written already

    return html.replace(HELD_INSIDE, '').replace(TAG, (tag, name, attrs, gap) => {
        if (!name) {
            return boxes.pop() ? '' : tag;
        }
        const names = /data-bs-/i.test(attrs) ? namesOf(attrs) : [];
        const held = names.includes('data-bs-card');
        const own = held || names.includes('data-bs-mixed')
            ? attrs.replace(ATTR, (attr, key) => ((held ? MINE : /^data-bs-mixed$/i).test(key) ? '' : attr)) : attrs;
        const box = name.toLowerCase() === 'div';
        const video = box && held && videos.get(valueOf(attrs, 'data-bs-card'));
        if (box) {
            boxes.push(!!video);
        }

        return video ? `<${name}${own}>${video.inside}</div>` : `<${name}${own}>${gap}`;
    });
}

// The stored form, made of the elements the browser has: what the text above has to read as.
function storedTree(root) {
    for (const part of root.querySelectorAll('input[data-bs-card-del=""], jodit-media')) {
        if (part.firstChild?.nodeName === 'HR') {
            part.firstChild.remove();
        }
        part.replaceWith(...part.childNodes);
    }
    root.normalize();
    for (const el of root.querySelectorAll('[data-bs-card], [data-bs-mixed]')) {
        const ticket = el.getAttribute('data-bs-card');
        const mine = ticket === null ? /^data-bs-mixed$/ : MINE;
        [...el.attributes].filter(({ name }) => mine.test(name)).forEach(({ name }) => el.removeAttribute(name));
        const video = el.nodeName === 'DIV' && shown(el) && videos.get(ticket);
        if (video) {
            for (let first = el.firstChild; first?.nodeName === 'BR' || first?.nodeType === 3; first = el.firstChild) {
                first.data = first.data?.replace(/^[ \t\n\f\r]+/, '');
                if (first.data) {
                    break;
                }
                first.remove();
            }
            const rest = [...el.childNodes];
            el.innerHTML = video.inside;
            el.after(...rest);
        }
    }

    return root;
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
        // The cleaning of pasted text drops the box's class, and with it the video. So each box gets a mark that the
        // cleaning leaves alone, and the card made of it here waits. Once the browser has made the elements that go
        // in, each box that is one gives its place to its card; any other stays what the cleaning made of it.
        processPaste: (event, text) => {
            pasted = [];
            if (typeof text !== 'string' || !/<iframe\b|data-bs-/i.test(text) || !globalThis.DOMParser) {
                return undefined;
            }
            const html = releaseVideos(text);
            const real = standing(html);
            let n = 0;
            const marked = html.replace(BOX, (all, div, inside, frame) => {
                const name = valueOf(div, 'class');
                const kept = real.has(n++) && VIDEO_CLASS.test(name) && frame
                    ? `<iframe${frame.replace(ATTR, (attr, key) => (PASTED.test(key) ? attr : '')).trimEnd()}></iframe>` : '';
                const src = oneVideo(kept);
                if (!src) {
                    return all;
                }
                const shape = /(?:^|\s)(video-embed--\d+x\d+)(?!\S)/i.exec(name)?.[1];
                pasted.push({ src, card: cardOf(` class="video-embed${shape ? ` ${shape}` : ''}"`, kept, src, words) });

                return `<div rel=bs-video-${pasted.length - 1}${all.slice('<div'.length)}`;
            });

            return marked === text ? undefined : marked;
        },
        beforeInsertNode: (node) => {
            if (!pasted.length || !node.querySelectorAll) {
                return;
            }
            for (const box of node.querySelectorAll('[rel^="bs-video-"]')) {
                const video = pasted[box.getAttribute('rel').slice('bs-video-'.length)];
                const frame = box.children.length === 1 && box.firstElementChild;
                box.removeAttribute('rel');
                if (video && box.nodeName === 'DIV' && frame?.nodeName === 'IFRAME' && frame.getAttribute('src') === video.src) {
                    box.outerHTML = video.card;
                }
            }
            const walker = node.ownerDocument.createTreeWalker(node, 4); // text
            for (let text = walker.nextNode(); text; text = walker.nextNode()) {
                if (text.data.includes('<div rel="bs-video-')) {
                    text.data = text.data.replace(/<div rel="bs-video-\d+"/g, '<div');
                }
            }
        },
    };
}

export const videoCards = (body) => [...body.querySelectorAll(CARD)];

/** The player address and wrapper classes of a card, as the server reads them. */
export function videoOf(card) {
    return { src: videos.get(card.dataset.bsCard)?.src || '', className: card.className };
}

// ── places in the text around a card ──
const INLINE = /^(?:A|ABBR|B|CITE|CODE|DEL|EM|FONT|I|INS|KBD|LABEL|MARK|Q|S|SMALL|SPAN|STRIKE|STRONG|SUB|SUP|U)$/;
const LINE = /^(?:ADDRESS|H[1-6]|P|PRE)$/;
const HOLDER = /^(?:BLOCKQUOTE|DIV|LI|OL|UL)$/;
const FRAME = /^(?:BLOCKQUOTE|OL|TABLE|TBODY|TFOOT|THEAD|TR|UL)$/; // what a chosen part keeps around it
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

// The first (or last) thing in a node.
function tipOf(node, last) {
    const end = last ? node.lastChild : node.firstChild;

    return end?.nodeType === 3 && BLANK.test(end.data) ? beside(end, last ? 'previousSibling' : 'nextSibling') : end;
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
    const child = tipOf(node, last);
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

// A card, and a box of plain frames: a playlist, two players in one box.
const isVideo = (node) => isCard(node) || (node?.nodeType === 1 && node.matches('.video-embed') && BLANK.test(node.textContent));

// The last thing in the text before a node, in whatever list, quote or cell it stands; a video counts whole.
function lastBefore(body, node) {
    let near = node;
    while (near !== body && !beside(near, 'previousSibling')) {
        near = near.parentNode;
    }
    near = near === body ? null : beside(near, 'previousSibling');
    while (near && !isVideo(near) && tipOf(near, true)) {
        near = tipOf(near, true);
    }

    return near;
}

/**
 * The rule for a selection that ends at the very start of the block after a video, as a triple click on the line
 * above it or Shift+Down makes it: it looks like that line alone, so it ends with that line and the videos between
 * stay. So does one that ends at the start of a block with a card in it (a table with a video in a cell) when the
 * browser itself is to cut it or type over it (`redraws`): it draws that block anew, into the line, and leaves out
 * what a card does not show, the video's address. One that ends past that start, or holds nothing but videos, is
 * left as it is. Returns whether it moved.
 */
export function spareCards(editor, redraws = false) {
    const body = editor.editor;
    const range = editor.s.sel?.rangeCount ? editor.s.sel.getRangeAt(0) : null;
    if (!range || range.collapsed || !body.contains(range.commonAncestorContainer)) {
        return false;
    }
    const { endContainer: end, endOffset: at } = range;
    const passed = end.nodeType === 3 ? [end.data.slice(0, at)] : [...end.childNodes].slice(0, at).map((node) => (node.nodeType === 3 ? node.data : 'x'));
    // in front of a table or a rule, which has no words to start with, the browser ends it between the blocks
    let next = /^(?:HR|TABLE)$/.test(end.childNodes[at]?.nodeName) ? end.childNodes[at] : end;
    let near = next !== end || passed.every((text) => NOTHING.test(text)) ? lastBefore(body, next) : null;
    while (near && !beside(next, 'previousSibling')) {
        next = next.parentNode;
    }
    const between = isVideo(near);
    // (a rule has no place for the end but right in front of that block)
    if (!between && !(redraws && near && near.nodeName !== 'HR' && next.nodeType === 1 && next.querySelector(CARD))) {
        return false;
    }
    while (isVideo(near)) {
        near = lastBefore(body, near);
    }
    if (!near) {
        return false;
    }
    const line = range.cloneRange();
    const place = near.nodeName === 'BR' ? [near.parentNode, placeOf(near)] : edgeOf(near, true);
    if (place) {
        line.setEnd(...place);
    } else {
        line.setEndAfter(near);
    }
    const rest = line.cloneContents();
    [...rest.querySelectorAll('.video-embed')].filter(isVideo).forEach((video) => video.remove());
    // (an empty line in front of a table is let go of too: the browser would draw the table into it)
    if ((between || !next.outerHTML.includes('<table')) && BLANK.test(rest.textContent) && !rest.querySelector('hr, iframe, img, table, video')) {
        return false;
    }
    editor.s.selectRange(line);

    return true;
}

/**
 * The chosen part as HTML with what stands around it, as the browser's own copy has it: the bold, link or heading
 * of words in one line; the table, list and quotes of cells, items and blocks; the list of one item chosen whole.
 * Words of one paragraph, cell or item stay plain words.
 */
function partOf(chosen, body) {
    const box = body.ownerDocument.createElement('div');
    box.append(chosen.cloneContents());
    let node = chosen.commonAncestorContainer;
    const wrap = () => {
        const shell = node.cloneNode(false);
        shell.append(...box.childNodes);
        box.append(shell);
        node = node.parentNode;
    };
    if (node.nodeType === 3) {
        node = node.parentNode;
    }
    while (INLINE.test(node.nodeName)) {
        wrap();
    }
    if (/^(?:H[1-6]|PRE)$/.test(node.nodeName)) {
        wrap();

        return box;
    }
    const words = [...box.childNodes].every((part) => part.nodeType === 3 || INLINE.test(part.nodeName) || /^(?:BR|IMG)$/.test(part.nodeName));
    if (node.nodeName === 'LI' && node.innerHTML === box.innerHTML) {
        wrap();
    } else if (words) {
        return box;
    }
    while (node !== body && FRAME.test(node.nodeName)) {
        wrap();
    }

    return box;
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

// Whether a card has its own inside and nothing else.
const isWhole = (card) => card.childNodes.length === 2 && card.lastChild.nodeName === 'JODIT-MEDIA';

// A card that lost its inside, or got words into it, as it was: the words go after it, a caret in them with them.
// Only its own empty tag is read as text, to learn what belongs in it; what stands in it is moved as it is. The
// browser cleaned a piece from another page as it came in, and written out and read again it could be another one.
function mendCard(editor, card, words) {
    const caret = card.contains(editor.s.sel?.anchorNode);
    if (caret) {
        editor.s.save();
    }
    const box = card.ownerDocument.createElement('div');
    box.innerHTML = card.nodeName === 'DIV' ? holdVideos(card.cloneNode(false).outerHTML, words) : '';
    const drawn = [...(box.firstElementChild?.childNodes || [])];
    for (const part of card.querySelectorAll('input[data-bs-card-del], jodit-media')) {
        if (part.closest(CARD) === card) {
            if (part.firstChild?.nodeName === 'HR') {
                part.firstChild.remove();
            }
            part.replaceWith(...part.childNodes);
        }
    }
    if (drawn.length) {
        while (card.firstChild?.nodeName === 'BR' || (card.firstChild?.nodeType === 3 && BLANK.test(card.firstChild.data))) {
            card.firstChild.remove();
        }
        const rest = [...card.childNodes];
        card.replaceChildren(...drawn);
        card.after(...rest);
    }
    if (drawn.at(-1)?.nodeName !== 'JODIT-MEDIA') { // not a card of ours: a tag typed by hand, a box that lost its class
        [...card.attributes].filter(({ name }) => MINE.test(name)).forEach(({ name }) => card.removeAttribute(name));
    }
    if (caret) {
        editor.s.restore();
    }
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
export function bindVideoCards(wrap, editor, { open, remove, usable, range, words }) {
    const body = editor.editor;
    // Everything chosen with Ctrl+A has the videos at the end too, though the browser's range may be the very one
    // it makes for a line above them. Where the text ends with the video itself, with no line after it, that range
    // stops at the last words, and the video is not in it.
    let all = false;
    let line = false; // the last press in the text was a triple click, which chooses one line
    const spare = (redraws) => !all && spareCards(editor, redraws);
    const walls = [];
    const mend = () => {
        walls.splice(0).forEach((wall) => wall.remove());
        videoCards(body)
            .filter((card) => !isWhole(card))
            .forEach((card) => mendCard(editor, card, words));
    };
    editor.events
        .on('beforeCommand', (command) => {
            if (command === 'delete') {
                spare();
                // the engine joins what stands after the deleted part to the line before it, and would open a card
                (editor.s.isCollapsed() ? [] : videoCards(body)).forEach((card) => walls.push(new Comment()) && card.before(walls.at(-1)));
            }
        })
        .on('afterCommand', mend);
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
        if (event.button !== 2 && body.contains(event.target)) {
            all = false;
            line = event.detail > 2;
        }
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
        if (/^(?:Arrow|End|Home|Page)/.test(event.key)) {
            all = false;
            line = false;
        } else if (!plain && !event.altKey && event.key.toLowerCase() === 'a') {
            all = true;
        }
        if (own && plain && (event.key === 'Enter' || event.key === ' ')) {
            take(event);
            open(own);
        } else if (event.key === 'Backspace' || (event.key === 'Delete' && !event.shiftKey)) {
            const card = own || cardBeside(body, range(), event.key);
            if (card) {
                take(event);
                remove(card);
            }
        } else if (!own && plain && (event.key.length === 1 || /^(?:Enter|Process)$/.test(event.key))) {
            // «Process» is a letter on its way through an input method
            leaveCards(editor, true);
            spare(true);
            // over more than one cell the browser's letter drops the table as its cut does
            const chosen = range();
            if (chosen && !chosen.collapsed && byEngine(chosen, inOneCell(chosen.commonAncestorContainer))) {
                editor.execCommand('delete');
            }
        }
    };
    const inOneCell = (node) => /^T[DH]$/.test((node.nodeType === 1 ? node : node.parentElement).closest('table, td, th')?.nodeName);
    // Where the browser's own cut drops a card: right behind a line it empties, as it draws the block that stands
    // there into that line; and in a table that holds one, in a table inside one of its cells too, as it takes the
    // whole table once no cell has words (a letter typed in one cell does not: `kept`).
    const byEngine = ({ startContainer, startOffset, endContainer, endOffset }, kept) => {
        let next = startContainer.nodeType === 3 && startOffset ? null : endContainer.childNodes[endOffset];
        next = next?.nodeType === 3 && BLANK.test(next.data) ? beside(next, 'nextSibling') : next;
        while (next && !isCard(next) && tipOf(next)) {
            next = tipOf(next);
        }

        return isCard(next) || (!kept && [...body.querySelectorAll('table')]
            .some((table) => table.querySelector(CARD) && (table.contains(startContainer) || table.contains(endContainer))));
    };
    // Text with a card in it is cut, copied or dragged out in its stored form: the browser's own copy leaves
    // out what a card does not show. So is a cut that is the engine's.
    // Every other cut is the browser's: where whole lines stood it leaves the caret on an empty line, which the
    // engine's delete does not.
    const onCarry = (event) => {
        if (!body.contains(event.target) || (event.type === 'cut' && !usable())) {
            return;
        }
        leaveCards(editor);
        // A copy only of the one line of a triple click: pasted over itself it would put the video there twice. Lines
        // chosen in any other way may be the whole text, and a copy without its last video would not say so.
        // What is dragged away the browser cuts once it is dropped; what it carries was written before this.
        const copy = event.type === 'copy';
        const spared = (!copy || (line && !/\n/.test(String(editor.s.sel).trim()))) && spare(!copy);
        const chosen = range();
        const data = event.clipboardData || event.dataTransfer;
        if (!data || !chosen || chosen.collapsed) {
            return;
        }
        const box = partOf(chosen, body);
        const held = event.type === 'dragstart' ? spared : !copy && byEngine(chosen);
        if (!held && !box.querySelector(CARD)) {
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
    // The same cut when what was dragged is dropped: the browser takes it out of its old place, then puts it in.
    const onInput = (event) => {
        if (event.inputType === 'deleteByDrag' && body.contains(event.target) && usable() && byEngine(range())) {
            take(event);
            editor.execCommand('delete');
        }
    };
    const heard = { click: onClick, mousedown: onDown, keydown: onKey, copy: onCarry, cut: onCarry, dragstart: onCarry, beforeinput: onInput };
    Object.entries(heard).forEach(([name, fn]) => wrap.addEventListener(name, fn, true));

    // Whatever the browser did, with a key or without, its cards are whole before the engine reads the text; so is the
    // text after a command that broke off, as the engine's delete does where no words are chosen.
    const watch = new MutationObserver(mend);
    watch.observe(body, { childList: true, subtree: true });

    return () => {
        watch.disconnect();
        Object.entries(heard).forEach(([name, fn]) => wrap.removeEventListener(name, fn, true));
    };
}
