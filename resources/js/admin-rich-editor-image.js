// The picture of the writing frame's image sheet (board 06 «Thuộc tính ảnh» / «Chèn ảnh vào bài»), as
// plain DOM work the sheet in admin-rich-editor.js calls, so it is testable without Jodit
// (tests/js/admin-rich-editor-image.test.mjs).
//
// A picture in the document is one unit, the shape both server profiles keep
// (App\Modules\Shared\Support\RichTextSanitizer, `full` for products and `cms` for pages and posts):
//
//     <figure><a href="…"><img src="…" alt="…" data-size="md" data-align="left"></a><figcaption>…</figcaption></figure>
//
// the link and the caption optional; without a caption there is no figure. The size is a share of the
// text column (full 100%, lg 75%, md 50%, sm 33%) and the alignment where a narrower picture sits; the
// website draws both (RichHtml for pages, the same attributes for products).

/** The sizes and alignments of the sheet, in its order (RichTextSanitizer::IMAGE_SIZES / IMAGE_ALIGNS). */
export const SIZES = ['full', 'lg', 'md', 'sm'];
export const ALIGNS = ['left', 'center', 'right'];

/**
 * Whether a link typed in the sheet may be kept: none, an address starting with https:// (or http://),
 * or a path inside the website such as /lien-he. Never a protocol-relative //host or any other scheme.
 */
export function linkOk(value) {
    const s = String(value ?? '').trim();

    return s === '' || /^(?:https?:\/\/[^\s/]\S*|\/(?!\/)\S*)$/i.test(s);
}

/** The parts of the picture an img belongs to: the link around it, the figure around those. */
export function unitOf(img) {
    const parent = img.parentElement;
    // a link is the picture's own only when it holds nothing else (a link around words and a picture stays put)
    const alone = (el) => [...el.childNodes].every((n) => n === img || (n.nodeType === 3 && n.textContent.trim() === ''));
    const link = parent && parent.tagName === 'A' && alone(parent) ? parent : null;
    const inner = link || img;
    const up = inner.parentElement;
    const figure = up && up.tagName === 'FIGURE' ? up : null;

    return { img, link, figure, outer: figure || inner };
}

function captionOf(figure) {
    return figure ? [...figure.children].find((c) => c.tagName === 'FIGCAPTION') || null : null;
}

/** What the sheet shows for a picture already in the document. */
export function readImage(img) {
    const { link, figure } = unitOf(img);
    const cap = captionOf(figure);
    const size = img.getAttribute('data-size');
    const align = img.getAttribute('data-align');

    return {
        src: img.getAttribute('src') || '',
        alt: img.getAttribute('alt') || '',
        caption: cap ? cap.textContent.replace(/\s+/g, ' ').trim() : '',
        link: link ? link.getAttribute('href') || '' : '',
        size: SIZES.includes(size) ? size : 'full',
        align: ALIGNS.includes(align) ? align : 'center',
    };
}

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/**
 * The HTML of a picture with these values (an unknown size or alignment falls back to the default).
 * `captionHtml` keeps a caption's own formatting when its words did not change in the sheet.
 */
export function imageHtml(values, captionHtml = null) {
    const size = SIZES.includes(values.size) ? values.size : 'full';
    const align = ALIGNS.includes(values.align) ? values.align : 'center';
    const alt = String(values.alt ?? '').trim();
    const link = String(values.link ?? '').trim();
    const caption = String(values.caption ?? '').trim();
    let html = `<img src="${esc(values.src)}"${alt !== '' ? ` alt="${esc(alt)}"` : ''} data-size="${size}" data-align="${align}">`;
    if (link !== '' && linkOk(link)) {
        html = `<a href="${esc(link)}">${html}</a>`;
    }
    if (caption !== '') {
        html = `<figure>${html}<figcaption>${captionHtml ?? esc(caption)}</figcaption></figure>`;
    }

    return html;
}

/**
 * Put the sheet's values on a picture in the document: the whole unit (figure, link, img) is replaced
 * by the new one. Returns the new img. The drag handles' width and height give way to the chosen size.
 */
export function applyImage(img, values) {
    const { outer, figure } = unitOf(img);
    const cap = captionOf(figure);
    const before = readImage(img);
    const keep = cap && before.caption === String(values.caption ?? '').trim() ? cap.innerHTML : null;
    const box = outer.ownerDocument.createElement('div');
    box.innerHTML = imageHtml({ ...values, src: values.src || before.src }, keep);
    const next = box.firstElementChild;
    outer.replaceWith(next);

    return next.tagName === 'IMG' ? next : next.querySelector('img');
}

/** Take a picture out of the document, with its link and caption. */
export function removeImage(img) {
    unitOf(img).outer.remove();
}
