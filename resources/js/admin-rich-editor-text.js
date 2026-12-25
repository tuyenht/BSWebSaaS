// The writing frame's pure rules, kept apart from the editor engine so they can be tested
// without a browser (tests/js/admin-rich-editor-text.test.mjs).

const LINK_OK = /^https?:\/\/\S+\.\S+$/;

/** Reading time in whole minutes at 200 words a minute, never under one. */
export function readMinutes(words) {
    return Math.max(1, Math.round((Number(words) || 0) / 200));
}

/** Words in plain text, as the footer counts them. */
export function countWords(text) {
    return String(text || '').split(/\s+/u).filter((word) => word !== '').length;
}

/** The link dialog's verdict on an address: 'empty' (nothing typed yet), 'good' or 'bad'. */
export function linkVerdict(value) {
    const v = String(value || '').trim();
    if (v === '' || v === 'https://') {
        return 'empty';
    }

    return LINK_OK.test(v) ? 'good' : 'bad';
}

const STYLED_INLINE = 'strong[style],em[style],b[style],i[style],u[style],s[style],sub[style],sup[style],a[style]';

/**
 * A colour or size picked on bold, italic or linked text lands on that element's own `style`;
 * the save keeps inline styles only on <span> (and <p>, table cells), so they would be dropped.
 * Move each such style onto a <span> inside the element: same look, and it survives the save.
 */
export function moveInlineStyles(html, doc = globalThis.document) {
    if (!/<(?:strong|em|b|i|u|s|sub|sup|a)\b[^>]*\sstyle=/i.test(html)) {
        return html;
    }
    const tpl = doc.createElement('template');
    tpl.innerHTML = html;
    for (const el of tpl.content.querySelectorAll(STYLED_INLINE)) {
        const span = doc.createElement('span');
        span.setAttribute('style', el.getAttribute('style'));
        el.removeAttribute('style');
        while (el.firstChild) {
            span.appendChild(el.firstChild);
        }
        el.appendChild(span);
    }

    return tpl.innerHTML;
}

const PLAYER_SRC = /^https:\/\/(?:www\.youtube-nocookie\.com\/embed\/|player\.vimeo\.com\/video\/)/;

/**
 * A video that starts on its own keeps its bar (the storefront rebuilds it that way), but frames saved
 * before that rule can hold autoplay together with `controls=0`. The editor shows them as the storefront
 * does: the `controls=0` option is dropped from such a player's address. Nothing else changes, and the
 * stored text is not rewritten (this runs on what the editor loads or is handed).
 */
export function showBarOnAutoplay(html, doc = globalThis.document) {
    if (typeof html !== 'string' || !/<iframe\b/i.test(html) || !/controls=0/.test(html) || !/autoplay=1/.test(html)) {
        return html;
    }
    const tpl = doc.createElement('template');
    tpl.innerHTML = html;
    let changed = false;
    for (const frame of tpl.content.querySelectorAll('iframe[src]')) {
        const src = frame.getAttribute('src');
        const [base, query = ''] = src.split('?');
        if (!PLAYER_SRC.test(base)) {
            continue;
        }
        const options = query.split('&');
        if (!options.includes('autoplay=1') || !options.includes('controls=0')) {
            continue;
        }
        const kept = options.filter((option) => option !== 'controls=0');
        frame.setAttribute('src', `${base}?${kept.join('&')}`);
        changed = true;
    }

    return changed ? tpl.innerHTML : html;
}

// The quote around a place in the writing area (`body`), or null.
export function quoteOf(node, body) {
    const el = node && node.nodeType === 3 ? node.parentNode : node;
    const at = el && el.closest ? el.closest('blockquote') : null;

    return at && at !== body && body.contains(at) ? at : null;
}

const BLOCK = /^(ADDRESS|ARTICLE|ASIDE|BLOCKQUOTE|DETAILS|DIV|DL|FIGURE|H[1-6]|HR|IFRAME|OL|P|PRE|SECTION|TABLE|UL|VIDEO)$/;

// Take the quote away and keep what it held: its paragraphs, lists and tables stay as they are, text that
// stood in it bare becomes a paragraph. The text nodes are moved, never copied, so a caret in them holds. Returns the first piece.
export function unquote(quote) {
    const doc = quote.ownerDocument;
    const out = [];
    let run = null;
    for (const n of [...quote.childNodes]) {
        if (BLOCK.test(n.nodeName)) {
            run = null;
            out.push(n);
        } else if (run || n.nodeType !== 3 || n.textContent.trim() !== '') {
            if (!run) {
                run = doc.createElement('p');
                out.push(run);
            }
            run.append(n);
        }
    }
    if (out.length === 0) {
        out.push(doc.createElement('p'));
        out[0].append(doc.createElement('br'));
    }
    quote.replaceWith(...out);

    return out[0];
}

// The same place as [node, offset], told from a node inside the quote when it is told from the quote itself
// (where the editor leaves the caret after making one), so it still stands once the quote is gone.
export function pointInside(quote, node, offset) {
    if (node !== quote || !quote.firstChild) {
        return [node, offset];
    }
    const child = quote.childNodes[offset];
    if (child) {
        return [child, 0];
    }
    const last = quote.lastChild;

    return [last, last.nodeType === 3 ? last.length : last.childNodes.length];
}

// What shapes a table or a picture is no formatting of the words: it stays when they are cleared.
const SHAPE = ['width', 'height'];
const SHAPED = 'table,thead,tbody,tr,td,th,col,colgroup,img';
// A video with its frame, and what the writing area itself puts in the text while it works.
const APART = '.video-embed,iframe,jodit,[data-jodit-temp],[data-jodit-selection_marker]';

/**
 * Take the formatting off everything in `root`, in place (`self`: off `root` as well, a table's cell):
 * colours, sizes, fonts and alignments, and the <span>/<font> that only carried them. What the text is
 * made of stays: headings, bold, lists, links, quotes, tables with their widths, pictures with their
 * size, side and caption, videos.
 * Returns whether anything went.
 */
export function clearFormats(root, self = false) {
    let gone = false;
    for (const el of [...(self ? [root] : []), ...root.querySelectorAll('[style],[class],[align],span,font')]) {
        if (el.closest(APART)) {
            continue;
        }
        const kept = el.matches(SHAPED) ? SHAPE.map((k) => [k, el.style.getPropertyValue(k)]).filter(([, v]) => v !== '') : [];
        const style = kept.map(([k, v]) => `${k}: ${v};`).join(' ');
        gone = el.style.cssText !== style || gone;
        if (style === '') {
            el.removeAttribute('style');
        } else {
            el.setAttribute('style', style);
        }
        for (const name of ['class', 'align']) {
            gone = el.hasAttribute(name) || gone;
            el.removeAttribute(name);
        }
        if (el.matches('span,font')) {
            gone = true;
            el.replaceWith(...el.childNodes);
        }
    }

    return gone;
}

// The letter, picture or line break a place stands at, so the place is still there when the element around
// it is gone. Returns how to put a range's start back there, or false when that is gone too.
function letterAt(start, from) {
    let [node, offset, after] = [start, from, false];
    while (node.firstChild) {
        const child = node.childNodes[offset];
        after = !child;
        node = child || node.lastChild;
        offset = child ? 0 : node.nodeType === 3 ? node.length : node.childNodes.length;
    }

    return (body, range) => {
        if (!body.contains(node)) {
            return false;
        }
        if (node.nodeType === 3 || node === start) {
            range.setStart(node, offset);
        } else {
            range[after ? 'setStartAfter' : 'setStartBefore'](node); // beside a picture, never in it
        }

        return true;
    };
}

/**
 * «Xóa định dạng» with no words marked: the cells marked in a table, or else the whole text. The change
 * is one undo step of its own, and the caret stays at its letter. Returns the name of the message.
 */
export function clearText(editor, body, live) {
    // the same text put back changes nothing: the editor only closes the undo step that is open
    const step = () => (editor.value = editor.getNativeEditorValue());
    const cells = editor.getInstance('Table', editor.o).getAllSelectedCells().filter((cell) => body.contains(cell));
    const some = cells.length > 1; // one marked cell is just where the caret is
    const at = live ? letterAt(live.startContainer, live.startOffset) : null;
    step();
    const gone = some ? cells.map((cell) => clearFormats(cell, true)).includes(true) : clearFormats(body);
    if (!gone) {
        return 'clearNone';
    }
    const caret = body.ownerDocument.createRange();
    if (at && at(body, caret)) {
        editor.s.selectRange(caret);
    }
    step();

    return some ? 'cleared' : 'clearedAll';
}

const SIMPLE = 'P,BR,STRONG,EM,U,A,UL,OL,LI,BLOCKQUOTE,H3,H4'.split(',');
const SIMPLE_AS = { B: 'strong', I: 'em' };
const SIMPLE_ROW = 'H1,H2,H5,H6,DIV,TR,FIGCAPTION,CAPTION,PRE,DT,DD,ADDRESS'.split(',');
const SIMPLE_GONE = 'img, picture, video, audio, iframe, object, embed, svg, canvas, hr, script, style, template';
const SIMPLE_BLOCKS = 'p, ul, ol, blockquote, h3, h4';

/**
 * Leaves in `root` only what a simple text keeps (paragraphs, bold, italic, underline, links, lists, quotes,
 * small headings, no style), as the server does on every save (RichTextSanitizer::simple): anything else
 * becomes its words, a large heading or a row of a table a paragraph. The editor's own caret marks
 * (`data-jodit-…`) stay. Returns whether something changed.
 */
export function simplify(root) {
    const doc = root.ownerDocument;
    let changed = false;
    for (const el of root.querySelectorAll(SIMPLE_GONE)) {
        el.remove();
        changed = true;
    }
    const swap = (el, name) => {
        const to = name ? doc.createElement(name) : null;
        if (to) {
            to.append(...el.childNodes);
            el.replaceWith(to);
        } else {
            el.replaceWith(...el.childNodes);
        }
        changed = true;
    };
    // from the innermost out, so a row knows whether it already holds paragraphs
    for (const el of Array.from(root.querySelectorAll('*')).reverse()) {
        if (Array.from(el.attributes).some((a) => a.name.startsWith('data-jodit'))) {
            continue;
        }
        const name = el.nodeName.toUpperCase();
        if (SIMPLE.includes(name)) {
            for (const a of Array.from(el.attributes)) {
                if (!(name === 'A' && a.name === 'href')) {
                    el.removeAttribute(a.name);
                    changed = true;
                }
            }
        } else if (SIMPLE_AS[name]) {
            swap(el, SIMPLE_AS[name]);
        } else if (name === 'TD' || name === 'TH') {
            el.append(' ');
            swap(el, null);
        } else {
            swap(el, SIMPLE_ROW.includes(name) && !el.querySelector(SIMPLE_BLOCKS) && !el.closest('p, h3, h4') ? 'p' : null);
        }
    }

    return changed;
}

/** simplify() for HTML in a string, read without running or loading anything it names. */
export function simpleHtml(html, doc = globalThis.document) {
    const box = doc.implementation.createHTMLDocument('').body;
    box.innerHTML = html;
    simplify(box);

    return box.innerHTML;
}

const INLINE_AS = { b: 'strong', i: 'em' };
const INLINE = /^(strong|em|u|s|sub|sup|a|span)$/;

// What a text holds, spelt one way: its elements with their attributes, its words and its line breaks (\u0001)
function held(node) {
    return Array.from(node.childNodes, (n) => {
        if (n.nodeType !== 1) {
            return n.nodeType === 3 ? n.data.replace(/[\u200b\ufeff]/g, '') : '';
        }
        const name = INLINE_AS[n.localName] || n.localName;
        const inner = held(n).replace(/\u0001+$/, '');
        if (name === 'br') {
            return '\u0001';
        }

        return inner === '' && INLINE.test(name) ? '' : `<${[name, ...Array.from(n.attributes, (a) => JSON.stringify([a.name, a.value])).sort()].join(' ')}>${inner}</>`;
    }).join('');
}

/**
 * Whether two texts differ at most in what the editor tidies by itself: a line break that ends a
 * block, an empty bold or link, <b> for <strong>, marks nobody sees. Everything else is the same.
 */
export function sameText(a, b, doc = globalThis.document) {
    const [one, two] = [a, b].map((html) => {
        const tpl = doc.createElement('template');
        tpl.innerHTML = html;

        return held(tpl.content);
    });

    return one === two;
}
