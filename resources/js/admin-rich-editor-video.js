// The video of the writing frame (board 06): in the writing area it is a preview card, never a running
// player, and a press on the card opens its dialog (App\…\WithMediaLibraryPicker::openVideoEdit).
//
// The stored text keeps its own form, `<div class="video-embed"><iframe src="…"></iframe></div>`.
// holdVideos() turns that into the card the writing area shows: the frame becomes an element of our own
// (`jodit-media`, its address in `data-bs-src`) that loads nothing and that the engine keeps as it is: it
// removes an iframe whose address it does not know, and puts a `<br>` in a box that holds only a tag it
// does not count as content. releaseVideos() takes exactly those additions off again. Both work on the
// text, so what they do not touch stays as it was, byte for byte. Plain DOM and strings, testable
// without the page (tests/js/admin-rich-editor-video.test.mjs).

const ATTRS = `(?:\\s+[^\\s"'=<>/]+(?:\\s*=\\s*(?:"[^"]*"|'[^']*'|[^\\s"'>]+))?)*\\s*`;
const WRAPPED = new RegExp(`<div(${ATTRS})>(\\s*)<iframe(${ATTRS})>([^<]*)</iframe>`, 'gi');
const PLAYER = /\ssrc="((?:https?:)?\/\/(?:www\.youtube(?:-nocookie)?\.com\/embed\/|player\.vimeo\.com\/video\/)[^"]*)"/i;
const VIDEO_CLASS = /\sclass="(?:[^"]*\s)?video-embed(?:\s[^"]*)?"/i;
const CARD = '[data-bs-card]';
const KEEPS_CONTENT = 'img, iframe, video, table, hr';

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** The line of a card: the provider and, of the options in its address, the ones that are on. */
export function videoLine(src, className, words = {}) {
    const query = new URLSearchParams(String(src).split('#')[0].split('?')[1] || '');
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

    return html.replace(WRAPPED, (all, div, gap, frame, inside) => {
        const src = PLAYER.exec(frame);
        if (!src || !VIDEO_CLASS.test(div)) {
            return all;
        }
        const address = src[1].replace(/&amp;/g, '&');
        const line = videoLine(address, /\sclass="([^"]*)"/i.exec(div)[1], words);
        const card = ` data-bs-card="" contenteditable="false" tabindex="0" role="button" aria-label="${esc(`${words.edit || ''}: ${line}`)}" data-bs-line="${esc(line)}"`;
        // a field, as the engine takes an empty span out; its word is no part of the text's words
        const del = `<input data-bs-card-del="" type="button" tabindex="-1" aria-hidden="true" value="${esc(words.remove || '')}" title="${esc(words.removeTitle || '')}">`;

        return `<div${div}${card}>${gap}${del}<jodit-media${frame.replace(/\ssrc="/i, ' data-bs-src="')}>${inside}</jodit-media>`;
    });
}

/** What the writing area holds → the text that is stored. */
export function releaseVideos(html) {
    if (typeof html !== 'string' || !html.includes('data-bs-')) {
        return html;
    }

    return html
        .replace(/<input data-bs-card-del=""[^>]*>/g, '')
        .replace(/<div\b[^>]*\sdata-bs-card=""[^>]*>/g, (tag) => tag.replace(/\s(?:data-bs-card|data-bs-line|contenteditable|tabindex|role|aria-label)="[^"]*"/g, ''))
        .replace(/<jodit-media\b[^>]*>/g, (tag) => tag.replace('<jodit-media', '<iframe').replace(/\sdata-bs-src="/, ' src="'))
        .replaceAll('</jodit-media>', '</iframe>');
}

/** The engine's own hooks, given with its options so they are in place before it takes its first text. */
export function videoEvents(words) {
    return {
        // the source view, undo and a document set from outside all come in as stored text
        beforeSetValueToEditor: (value) => (typeof value === 'string' ? holdVideos(value, words) : undefined),
        afterGetValueFromEditor: (data) => {
            data.value = releaseVideos(data.value);
        },
        // a card copied out of the writing area is pasted as the text it stands for
        processPaste: (event, text) => (typeof text === 'string' && text.includes('data-bs-') ? releaseVideos(text) : undefined),
    };
}

export const videoCards = (body) => [...body.querySelectorAll(CARD)];

/** The player address and wrapper classes of a card, as the server reads them. */
export function videoOf(card) {
    return { src: card.querySelector('jodit-media')?.getAttribute('data-bs-src') || '', className: card.className };
}

// The top block of the writing area that holds a node.
function topBlock(body, node) {
    let block = node;
    while (block && block.parentNode !== body) {
        block = block.parentNode;
    }

    return block;
}

// Nothing to delete between the caret and that edge of its block: no text, no picture, no table.
function atEdge(block, range, before) {
    const rest = block.ownerDocument.createRange();
    rest.selectNodeContents(block);
    if (before) {
        rest.setEnd(range.startContainer, range.startOffset);
    } else {
        rest.setStart(range.startContainer, range.startOffset);
    }

    return rest.toString().replace(/[\s\u200B\uFEFF]/g, '') === '' && !rest.cloneContents().querySelector(KEEPS_CONTENT);
}

/** The card a Backspace or Delete at this collapsed caret takes out (board 06), or null. */
export function cardBeside(body, range, key) {
    if (!range || !range.collapsed || !body.contains(range.startContainer)) {
        return null;
    }
    const back = key === 'Backspace';
    const card = (node) => (node?.nodeType === 1 && node.matches(CARD) ? node : null);
    if (range.startContainer === body) {
        return card(body.childNodes[back ? range.startOffset - 1 : range.startOffset]);
    }
    const block = topBlock(body, range.startContainer);
    if (!block || card(block)) {
        return card(block);
    }

    return atEdge(block, range, back) ? card(back ? block.previousElementSibling : block.nextElementSibling) : null;
}

/**
 * Put a server-built video (stored form) where a card is, or take the card out (html null): one step
 * for Undo. Returns the new card, if there is one.
 */
export function changeVideo(editor, card, html, words) {
    const doc = card.ownerDocument;
    let next = null;
    editor.synchronizeValues();
    if (html === null) {
        const after = card.nextSibling;
        const parent = card.parentNode;
        card.remove();
        const range = doc.createRange();
        if (after) {
            range.setStart(after, 0);
        } else {
            range.selectNodeContents(parent);
        }
        range.collapse(true);
        editor.s.selectRange(range);
    } else {
        const box = doc.createElement('div');
        box.innerHTML = holdVideos(html, words);
        next = box.firstElementChild;
        card.replaceWith(...box.childNodes);
    }
    editor.synchronizeValues();

    return next;
}

/**
 * Press, keys and «Xóa» on the cards of one writing area. `open(card)` asks for the dialog,
 * `remove(card)` takes it out; `usable()` is false while the area may not be written in.
 */
export function bindVideoCards(wrap, body, { open, remove, usable, range }) {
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
    const onKey = (event) => {
        if (!body.contains(event.target) || !usable() || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const own = event.target.matches?.(CARD) ? event.target : null;
        const erase = event.key === 'Backspace' || event.key === 'Delete';
        if (own && (event.key === 'Enter' || event.key === ' ')) {
            take(event);
            open(own);
        } else if (erase) {
            const card = own || cardBeside(body, range(), event.key);
            if (card) {
                take(event);
                remove(card);
            }
        }
    };
    wrap.addEventListener('click', onClick, true);
    wrap.addEventListener('keydown', onKey, true);

    return () => {
        wrap.removeEventListener('click', onClick, true);
        wrap.removeEventListener('keydown', onKey, true);
    };
}
