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
// website draws both with the same classes (RichHtml::pictures for pages, RichHtml::sheetPictures for products).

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

/** A picture's file name as people read it, from its address; a malformed escape (a%zz.png) is shown as it is. */
export function fileName(src) {
    const raw = String(src ?? '').split(/[?#]/)[0].split('/').pop() || '';
    try {
        return decodeURIComponent(raw);
    } catch {
        return raw;
    }
}

/** The parts of the picture an img belongs to: the link around it, the figure around those. */
export function unitOf(img) {
    const parent = img.parentElement;
    // a link is the picture's own only when it holds nothing else (a link around words and a picture stays put)
    const alone = (el) => [...el.childNodes].every((n) => n === img || (n.nodeType === 3 && n.textContent.trim() === ''));
    const link = parent && parent.tagName === 'A' && alone(parent) ? parent : null;
    const inner = link || img;
    const up = inner.parentElement;
    // a figure is the picture's own only when it holds the picture and at most one caption: one that
    // holds more (two pictures, words) stays, and a change or a removal touches this picture alone
    const own = (fig) => {
        const kids = [...fig.childNodes].filter((n) => n !== inner && !(n.nodeType === 3 && n.textContent.trim() === '') && n.nodeType !== 8);

        return kids.length <= 1 && kids.every((n) => n.nodeType === 1 && n.tagName === 'FIGCAPTION');
    };
    const figure = up && up.tagName === 'FIGURE' && own(up) ? up : null;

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

/**
 * The sheet itself, drawn once per writing frame when the frame starts, so its markup is not part of
 * every page and every Livewire answer. `parts` is the frame's `<template data-rte-img-parts>`: one
 * shared admin button of each look (`data-p` opt, out, danger, main) and the icons (`data-i`), so the
 * sheet keeps the component library's looks; `w` holds its words (rich-editor `words.img`), `id` the
 * frame's target, which the ids of the fields and titles end in. Returns the `<dialog>`.
 */
export function buildImageSheet(parts, w, id) {
    const part = (sel) => parts.content.querySelector(sel).cloneNode(true);
    const t = (s) => esc(s ?? '');
    const icon = (name, cls) => {
        const svg = part(`[data-i="${name}"]`);
        svg.removeAttribute('data-i');
        svg.setAttribute('class', cls);

        return svg.outerHTML;
    };
    const btn = (look, attrs, inner) => {
        const b = part(`[data-p="${look}"]`);
        b.removeAttribute('data-p');
        for (const [k, v] of Object.entries(attrs)) {
            b.setAttribute(k, v);
        }
        b.innerHTML = inner;

        return b.outerHTML;
    };
    const glyph = 'size-[1.15em]';
    const label = 'text-small font-medium';
    const field = 'field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text';
    const input = (key, extra = '') =>
        `<div class="flex flex-col gap-1.5"><label for="rte-img-${key}-${t(id)}" class="${label}">${t(w[key])}</label>` +
        `<input id="rte-img-${key}-${t(id)}" type="text" class="${field}" data-rte-img-${key === 'cap' ? 'caption' : key} placeholder="${t(w[`${key}Ph`])}">${extra}</div>`;
    const sizes = SIZES.map((s) => btn('opt', { 'data-rte-img-size': s, title: (w.sizeTitles || {})[s] || '' }, t((w.sizes || {})[s]))).join('');
    const aligns = ALIGNS.map((a) => btn('out', { 'aria-pressed': 'false', 'data-rte-img-align': a, title: (w.alignTitles || {})[a] || '' }, icon(`ri-align-${a}`, glyph) + t((w.aligns || {})[a]))).join('');

    const dlg = parts.ownerDocument.createElement('dialog');
    dlg.className = 'm-auto w-[560px] max-w-[calc(100%-32px)] max-h-[calc(100dvh-48px)] flex-col overflow-hidden rounded-lg border-0 bg-surface p-0 text-text shadow-[0_12px_32px_rgb(56_65_74/0.22)] backdrop:bg-[rgb(52_58_64/0.5)] open:flex';
    dlg.setAttribute('data-rte-img', '');
    dlg.setAttribute('aria-labelledby', `rte-img-t-${id}`);
    dlg.innerHTML =
        `<div class="flex flex-none items-center gap-3 border-b border-border px-[18px] py-[15px]">` +
        `<span class="flex size-[34px] flex-none items-center justify-center rounded-lg bg-primary-soft text-primary-text" aria-hidden="true">${icon('ri-image-2', 'size-[1.1em]')}</span>` +
        `<span class="min-w-0 font-semibold text-text-strong" id="rte-img-t-${t(id)}" data-rte-img-title></span>` +
        `<button type="button" class="hit-area ms-auto flex-none text-text-muted hover:text-text" data-rte-close title="${t(w.closeEsc)}" aria-label="${t(w.close)}">${icon('ri-close', 'size-5')}</button>` +
        `</div><div class="flex min-h-0 flex-col gap-3.5 overflow-auto px-[18px] py-4">` +
        `<div class="flex flex-wrap items-start gap-3.5"><img src="data:," alt="" class="aspect-video w-[132px] flex-none rounded-md border border-border bg-surface-hover object-cover" data-rte-img-thumb>` +
        `<div class="flex min-w-0 flex-[1_1_220px] flex-col gap-2"><span class="truncate text-small" data-rte-img-name></span><div class="flex flex-wrap gap-2">` +
        btn('main', { 'data-rte-img-pick': '', title: w.pickTitle || '' }, `${icon('ri-image-add', glyph)}<span data-rte-img-pick-t>${t(w.change)}</span>`) +
        `</div></div></div>${input('alt')}${input('cap')}` +
        input('link', `<p id="rte-img-link-e-${t(id)}" class="flex items-start gap-1.5 text-caption text-danger-text [overflow-wrap:anywhere]" data-rte-img-link-e role="alert" hidden>${icon('ri-error-warning', 'mt-px size-4 flex-none')}<span>${t(w.linkBad)}</span></p>`) +
        `<div class="flex flex-wrap gap-4"><div class="flex min-w-0 flex-[1_1_240px] flex-col gap-1.5"><span class="${label}" id="rte-img-sz-l-${t(id)}">${t(w.size)}</span>` +
        `<div class="flex flex-wrap gap-1.5" role="group" aria-labelledby="rte-img-sz-l-${t(id)}">${sizes}</div></div>` +
        `<div class="flex min-w-0 flex-[1_1_240px] flex-col gap-1.5"><span class="${label}" id="rte-img-al-l-${t(id)}">${t(w.align)}</span>` +
        `<div class="flex flex-wrap gap-2" role="group" aria-labelledby="rte-img-al-l-${t(id)}">${aligns}</div>` +
        `<span class="text-caption text-text-muted [overflow-wrap:anywhere]" data-rte-img-hint aria-live="polite"></span></div></div></div>` +
        `<div class="flex flex-none flex-wrap items-center gap-2.5 border-t border-border bg-surface-muted px-[18px] py-[13px]">` +
        `<span class="min-w-0 flex-[1_1_150px] text-caption text-text-muted">${t(w.reopen)}</span>` +
        btn('danger', { 'data-rte-img-remove': '', hidden: '' }, icon('ri-delete-bin', glyph) + t(w.remove)) +
        btn('out', { 'data-rte-close': '' }, t(w.cancel)) +
        btn('main', { 'data-rte-img-ok': '' }, `${icon('ri-check', glyph)}<span data-rte-img-ok-t>${t(w.save)}</span>`) +
        `</div>`;
    // the link field takes the address keyboard and the browser's address suggestions
    const link = dlg.querySelector('[data-rte-img-link]');
    link.type = 'url';
    link.setAttribute('inputmode', 'url');
    link.setAttribute('autocomplete', 'url');
    link.setAttribute('aria-invalid', 'false');
    link.classList.add('aria-invalid:border-danger-text');

    return dlg;
}
