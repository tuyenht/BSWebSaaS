// Whether the post editor's text is empty, asked on the client so that «Bắt đầu bài» and the empty post's card
// (entries/editor) leave with the first letter and no request. The rule of EntryProseBody::isBlank() (Cms).
export function blankText(html) {
    const text = String(html ?? '');

    return !/<(?:img|iframe|hr|table)\b/i.test(text)
        && text.replace(/<[^>]*>/g, '').replace(/&(?:nbsp|#160|#xa0|#8203|#x200b);/gi, '').replace(/[\s\u200b]+/g, '') === '';
}

if (typeof window !== 'undefined') {
    window.bsBlankText = blankText;
}
