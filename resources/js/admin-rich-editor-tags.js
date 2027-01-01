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

// What has no words of its own to keep.
const GONE = 'script,style,template,noscript,noembed,noframes,title,link,meta,base,object,embed,applet,svg,math,canvas,audio,video,select,datalist,textarea,input';
// What the post has under another name.
const AS = { h1: 'h2', h6: 'h5', strike: 's', del: 's', ins: 'u', tfoot: 'tbody', menu: 'ul', dir: 'ul' };
// What stands on lines of its own: a paragraph, unless it holds some or stands inside one.
const LINES = new Set(('address,article,aside,caption,center,dd,details,dialog,dt,fieldset,footer,form,header,hgroup,'
    + 'legend,listing,main,nav,pre,search,section,summary,xmp').split(','));
const HOLDS_LINES = 'p,div,ul,ol,table,blockquote,h2,h3,h4,h5,hr,figure,iframe';
const IN_A_LINE = 'p,h2,h3,h4,h5,a,span,strong,em,b,i,u,s,sub,sup';
const KEPT = new Set(POST_TAGS);
// The engine's own tags while it works, and the button of a video's card (admin-rich-editor-video.js).
const OURS = (el) => el.localName.startsWith('jodit') || el.matches('[data-bs-card]>input[data-bs-card-del]');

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
            text.replaceWith(...lines.flatMap((line, i) => (i ? [doc.createElement('br'), line] : [line])));
        }
    }
}

function rename(el, name) {
    const to = el.ownerDocument.createElement(name);
    if (el.hasAttribute('style')) {
        to.setAttribute('style', el.getAttribute('style'));
    }
    to.append(...el.childNodes);
    el.replaceWith(to);

    return to;
}

/**
 * Leaves in `root` only the tags a post can have: what belongs to a page's head, a form or a drawing goes, a large
 * heading becomes the post's largest, and of any other tag its words stay, on lines of their own where it had them.
 */
export function keepPostTags(root) {
    if (!root?.querySelectorAll) {
        return;
    }
    for (const el of root.querySelectorAll(GONE)) {
        if (!OURS(el)) {
            el.remove();
        }
    }
    // from the innermost out, so a block knows what it holds by then
    for (const el of [...root.querySelectorAll('*')].reverse()) {
        const name = el.localName;
        if (KEPT.has(name) || OURS(el)) {
            continue;
        }
        if (AS[name]) {
            rename(el, AS[name]);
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
            if (!el.querySelector(HOLDS_LINES) && /\S/.test(el.textContent) && !el.parentElement?.closest(IN_A_LINE)) {
                rename(el, 'p');
                continue;
            }
            el.append(' ');
        }
        el.replaceWith(...el.childNodes);
    }
}

/** Text from the clipboard as it may go to the engine: a post's tags, and nothing that runs. */
export function pastedText(text, doc = globalThis.document) {
    if (typeof text !== 'string' || !/<[a-z!]/i.test(text)) {
        return text;
    }
    const box = doc.implementation.createHTMLDocument('').body;
    box.innerHTML = text;
    keepPostTags(box);
    for (const el of box.querySelectorAll('*')) {
        for (const { name } of [...el.attributes]) {
            if (name.startsWith('on') || name === 'srcdoc') {
                el.removeAttribute(name);
            }
        }
    }

    return box.innerHTML;
}

/** The engine's hooks of a writing area, given with its options so they are in place before it takes its first text. */
export function tagEvents(more = {}) {
    return {
        ...more,
        safeHTML: keepPostTags,
        processPaste: (event, text, ...rest) => {
            const clean = pastedText(text);

            return more.processPaste?.(event, clean, ...rest) ?? (clean === text ? undefined : clean);
        },
    };
}

/**
 * What is dropped from outside the area the browser would put in as it came: it goes the way of a paste instead. What is
 * dragged inside the area only moves, and plain words are the browser's.
 */
export function bindDrop(editor) {
    const body = editor.editor;
    let own = false;
    body.addEventListener('dragstart', () => (own = true), true);
    body.addEventListener('dragend', () => (own = false), true);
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
