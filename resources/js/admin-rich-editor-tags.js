// What a writing area takes in: only the tags a post can have, the same ones the server keeps when the post is
// saved (RichTextSanitizer; tests/Feature/Admin/RichEditorContractTest.php holds the two lists together). So what is
// seen after a paste, a drop or a change in the source view is what will be stored.
//
// keepPostTags() is the one place for every way in: the engine hands it whatever goes into its text before it does.
// pastedText() reads what comes from the clipboard in a document that is not shown, loads nothing and runs nothing,
// before the engine reads it in the page's own.
// Plain DOM, testable without the page (tests/js/admin-rich-editor-tags.test.mjs).

export const POST_TAGS = [
    'p', 'br', 'hr', 'strong', 'em', 'b', 'i', 'u', 's', 'sub', 'sup', 'ul', 'ol', 'li', 'a', 'h2', 'h3', 'h4', 'h5',
    'blockquote', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'span', 'div', 'iframe', 'figure', 'figcaption', 'img',
];

// The only frames a post can have, as the server keeps them: a player of YouTube or Vimeo.
const PLAYER = /^(?:https?:)?\/\/(?:www\.youtube(?:-nocookie)?\.com\/embed\/|player\.vimeo\.com\/video\/)/;
// What has no words of its own to keep.
const GONE = 'script,style,template,noscript,noembed,noframes,title,link,meta,base,object,embed,applet,svg,math,canvas,audio,video,select,datalist,textarea,input';
// What the post has under another name.
const AS = { h1: 'h2', h6: 'h5', strike: 's', del: 's', ins: 'u', tfoot: 'tbody', menu: 'ul', dir: 'ul' };
// What stands on lines of its own: a paragraph, unless it holds some or stands inside one.
const LINES = new Set(('address,article,aside,caption,center,dd,details,dialog,dt,fieldset,footer,form,header,hgroup,'
    + 'legend,listing,main,nav,pre,search,section,summary,xmp').split(','));
const HOLDS_LINES = 'p,div,ul,ol,li,table,blockquote,h2,h3,h4,h5,hr,figure,figcaption,iframe';
const IN_A_LINE = 'p,h1,h2,h3,h4,h5,h6,a,span,strong,em,b,i,u,s,sub,sup,del,ins,strike';
// Where a line of words ends.
const LINE_ENDS = `${HOLDS_LINES},br,h1,h6,menu,dir,tr,td,th,thead,tbody,tfoot`;
const KEPT = new Set(POST_TAGS);
// What the engine puts round a picture or a video while it works, and the two parts of a video's card (admin-rich-editor-video.js).
const OURS = 'jodit[data-jodit-temp],[data-bs-card]>jodit-media,[data-bs-card]>input[data-bs-card-del]';

// The names of attributes that no text has a use for: handlers, and what the page's own scripts read on its elements.
const ACTS = /^(?:on|x-)|^srcdoc$|[^\w-]/;
// What a frame and the card of a video keep when they are pasted (admin-rich-editor-video.js reads them next).
const ON_FRAME = /^(?:loading|allow|allowfullscreen|title)$/;
const ON_CARD = /^(?:data-bs-(?:card|line|mixed|card-del)|contenteditable|tabindex|role|aria-label|aria-hidden|type|value|title)$/;
const CARD = `[data-bs-card],[data-bs-mixed],${OURS}`;

// A text may hold more parts than one call takes as its arguments, so they are moved one by one.
function fill(to, from) {
    while (from.firstChild) {
        to.append(from.firstChild);
    }

    return to;
}

const unwrap = (el) => el.replaceWith(fill(el.ownerDocument.createDocumentFragment(), el));

// Line breaks that only show in preformatted text become real ones.
function breakLines(el) {
    const doc = el.ownerDocument;
    const walker = doc.createTreeWalker(el, 4); // text
    const texts = [];
    while (walker.nextNode()) {
        texts.push(walker.currentNode);
    }
    for (const text of texts) {
        const lines = text.data.split(/\r\n|[\r\n]/);
        if (lines.length > 1) {
            const all = doc.createDocumentFragment();
            lines.forEach((line, i) => (i ? all.append(doc.createElement('br'), line) : all.append(line)));
            text.replaceWith(all);
        }
    }
}

function rename(el, name) {
    const to = el.ownerDocument.createElement(name);
    if (el.hasAttribute('style')) {
        to.setAttribute('style', el.getAttribute('style'));
    }
    el.replaceWith(fill(to, el));

    return to;
}

// The words nearest to a place in its line, on one side, whatever tags of the line stand between; a picture counts as one.
function nearest(el, to, edge) {
    for (let node = el; ;) {
        while (!node[to]) {
            node = node.parentElement;
            if (!node || node.matches(LINE_ENDS) || LINES.has(node.localName)) {
                return '';
            }
        }
        node = node[to];
        while (node.nodeType === 1 && node[edge] && !node.matches(LINE_ENDS)) {
            node = node[edge];
        }
        const words = node.nodeType === 3 && node.data.replace(/[\u200B\uFEFF]/g, ''); // without the engine's own marks
        if (words) {
            return words;
        }
        if (node.nodeType === 1 && node.matches(`img,${LINE_ENDS}`)) {
            return node.localName === 'img' ? 'img' : '';
        }
    }
}

// Words that stood before, in and after a block that goes stay apart.
function spaced(el) {
    const inside = { nextSibling: el.firstChild, previousSibling: el.lastChild };
    if (/\S$/.test(nearest(el, 'previousSibling', 'lastChild')) && /^\S/.test(nearest(inside, 'nextSibling', 'firstChild'))) {
        el.before(' ');
    }
    if (/\S$/.test(nearest(inside, 'previousSibling', 'lastChild')) && /^\S/.test(nearest(el, 'nextSibling', 'firstChild'))) {
        el.after(' ');
    }
}

// A block that holds blocks goes: words that stand bare between them get a paragraph of their own.
function bareLines(el) {
    let run = [];
    const close = () => {
        if (run.some((node) => /\S/.test(node.textContent) && node.nodeType !== 8 || node.localName === 'img' || node.querySelector?.('img'))) {
            const line = el.ownerDocument.createElement('p');
            run[0].before(line);
            run.forEach((node) => line.append(node));
        } else if ([run[0]?.previousSibling, run.at(-1)?.nextSibling].some((node) => !node || node.matches?.(LINE_ENDS))) {
            run.forEach((node) => node.nodeType === 3 && node.remove()); // blanks beside a line's end; any other keep words apart
        }
        run = [];
    };
    for (const node of [...el.childNodes]) {
        if (node.matches?.(HOLDS_LINES) || node.querySelector?.(HOLDS_LINES)) {
            close();
        } else {
            run.push(node);
        }
    }
    close();
}

/**
 * Leaves in `root` only the tags a post can have, and no attribute that acts: what belongs to a page's head, a form or
 * a drawing goes, a large heading becomes the post's largest, and of any other tag its words stay, on lines of their
 * own where it had them.
 */
export function keepPostTags(root) {
    if (!root?.querySelectorAll) {
        return;
    }
    // before any element goes: one that is taken out is still there for whoever holds it
    for (const el of [root, ...root.querySelectorAll('*')]) {
        for (const { name } of [...el.attributes ?? []]) {
            if (ACTS.test(name)) {
                el.removeAttribute(name);
            }
        }
    }
    for (const el of root.querySelectorAll('iframe[src]')) {
        // without what a browser leaves out of an address, and its scheme in small letters, as the server writes it
        const address = el.getAttribute('src').replace(/[\t\n\r]+/g, '').replace(/^[\0- ]+/, '');
        if (!PLAYER.test(address.replace(/^https?:/i, (scheme) => scheme.toLowerCase()))) {
            el.remove();
        }
    }
    for (const el of root.querySelectorAll(GONE)) {
        if (!el.matches(OURS)) {
            el.remove();
        }
    }
    const feet = new Map();
    // from the innermost out, so a block knows what it holds by then
    for (const el of [...root.querySelectorAll('*')].reverse()) {
        const name = el.localName;
        if (KEPT.has(name) || el.matches(OURS)) {
            continue;
        }
        if (AS[name]) {
            const to = rename(el, AS[name]);
            const table = name === 'tfoot' && to.parentElement;
            if (table && table.localName === 'table') {
                table.insertBefore(to, feet.get(table) ?? null); // older pages write it before the rows it stands under
                feet.set(table, to);
            }
            continue;
        }
        if (LINES.has(name)) {
            if (/^(?:pre|listing|xmp)$/.test(name)) {
                breakLines(el);
            }
            const table = name === 'caption' && el.closest('table');
            if (table && root.contains(table)) {
                table.before(el); // words stand in no table outside its cells
            }
            if (!/[^\s\u200B]/.test(el.textContent) && !el.querySelector(`img,${HOLDS_LINES}`)) {
                // nothing to read in it: a space, without a look at what may be many more of them
                if (![el.previousSibling, el.nextSibling].some((node) => node?.nodeType === 1 && node.matches(LINE_ENDS))) {
                    el.before(' ');
                }
            } else if (el.parentElement?.closest(IN_A_LINE)) {
                spaced(el);
            } else if (el.querySelector(HOLDS_LINES)) {
                bareLines(el);
                spaced(el);
            } else if (/\S/.test(el.textContent)) {
                rename(el, 'p');
                continue;
            }
        }
        unwrap(el);
    }
}

// What a pasted element keeps of one of its attributes, null for nothing: its address, and what the steps after this
// one read.
function pastedValue(el, name, value) {
    switch (name) {
        case 'href':
        case 'src':
            // without line breaks, as a browser reads it: a later step edits the text line by line
            return /^(?:javascript:|vbscript:|data:(?!image\/))/i.test(value.replace(/[\0- \uFEFF]+/g, '')) ? null : value.replace(/[\t\n\r]+/g, '');
        case 'style': // where Word says that a paragraph is a list's
            return value.match(/mso-list:[^;]*/gi)?.join(';') ?? null;
        case 'id': // the wrapper Google Docs puts round a text
            return value.startsWith('docs-internal-guid-') ? value : null;
        case 'class': // the box of a video
            return el.localName === 'div' && value.match(/(?<!\S)video-embed(?:--\d+x\d+)?(?!\S)/gi)?.join(' ') || null;
        default:
            return el.localName === 'iframe' && ON_FRAME.test(name) || ON_CARD.test(name) && el.matches(CARD) ? value : null;
    }
}

/** Text from the clipboard as it may go to the engine: a post's tags with their addresses, and nothing that runs. */
export function pastedText(text, doc = globalThis.document) {
    if (typeof text !== 'string' || !/<[a-z!/?]/i.test(text)) {
        return text;
    }
    const box = doc.implementation.createHTMLDocument('').body;
    box.innerHTML = text;
    keepPostTags(box);
    // a card is known by its attributes, so all are judged before any goes
    // (the engine edits the text it gets by patterns, so no value holds what looks like a tag)
    const judged = [...box.querySelectorAll('*')].map((el) => [el, [...el.attributes].map(({ name, value }) => [name, value, pastedValue(el, name, value)?.replace(/</g, '%3C').replace(/>/g, '%3E') ?? null])]);
    for (const [el, attrs] of judged) {
        for (const [name, value, keep] of attrs) {
            if (keep === null) {
                el.removeAttribute(name);
            } else if (keep !== value) {
                el.setAttribute(name, keep);
            }
        }
    }
    // no browser shows the words in a frame, and one without an address shows nothing
    box.querySelectorAll('iframe').forEach((el) => (el.getAttribute('src') ? el.replaceChildren() : el.remove()));
    const walker = box.ownerDocument.createTreeWalker(box, 128); // comments
    const notes = [];
    while (walker.nextNode()) {
        notes.push(walker.currentNode);
    }
    // all but the two that say where the copied part begins and ends
    notes.forEach((note) => /^(?:Start|End)Fragment$/i.test(note.data) || note.remove());

    return box.innerHTML;
}

// What only the page's own step reads has no use after it.
function readText(text, doc = globalThis.document) {
    const box = doc.implementation.createHTMLDocument('').body;
    box.innerHTML = text;
    for (const el of box.querySelectorAll('*')) {
        for (const { name } of [...el.attributes]) {
            if (ON_FRAME.test(name) || ON_CARD.test(name)) {
                el.removeAttribute(name);
            }
        }
    }

    return box.innerHTML;
}

// What was copied as words too is pasted as those when none of its tags could stay.
function orWords(clean, event) {
    if (/<(?:img|iframe|hr|table)\b/i.test(clean) || /[^\s\u200B]/.test(clean.replace(/<[^>]*>|&nbsp;/g, ''))) {
        return clean;
    }
    const plain = (event?.clipboardData ?? event?.dataTransfer)?.getData('text/plain') ?? '';

    return /\S/.test(plain) ? plain.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\r\n|[\r\n]/g, '<br>') : clean;
}

/** The engine's hooks of a writing area, given with its options so they are in place before it takes its first text. */
export function tagEvents(more = {}) {
    return {
        ...more,
        safeHTML: keepPostTags,
        processPaste: (event, text, ...rest) => {
            event.preventDefault(); // the engine says so at its end; a step that fails must not leave the text to the browser
            let clean = pastedText(text);
            clean = clean === text ? text : orWords(clean, event);

            const given = more.processPaste?.(event, clean, ...rest) ?? clean;
            if (typeof given === 'string' && /<[a-z]/i.test(clean) && /<iframe\b|data-(?:bs|jodit)-/i.test(text)) {
                return readText(given);
            }

            return given === text ? undefined : given;
        },
    };
}

// Whether what is being dragged comes from a writing area of this page. Its own words leave it on a move, and with
// them the place a «dragend» would be told at: a mouse that moves with no button held says the drag is over too.
let own = false;
const over = (event) => {
    if (event.type === 'dragend' || !event.buttons) {
        own = false;
    }
};

/**
 * What is dropped from outside the browser would put in as it came: it goes the way of a paste instead. What is dragged
 * inside an area or from one to another of the page only moves, and plain words are the browser's.
 */
export function bindDrop(editor) {
    const body = editor.editor;
    body.addEventListener('dragstart', () => {
        own = true;
        for (const name of ['dragend', 'mousemove']) {
            body.ownerDocument.addEventListener(name, over, { capture: true, passive: true });
        }
    }, true);
    body.addEventListener('drop', (event) => {
        const data = event.dataTransfer;
        if (!own && data?.getData('text/html')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (!editor.getReadOnly()) {
                editor.e.fire('paste', event);
            }
        }
        own = false;
    }, true);
}
