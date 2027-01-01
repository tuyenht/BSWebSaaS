// A video card's ticket (resources/js/admin-rich-editor-video.js): the card's video waits in the page, the text holds its
// ticket, and a ticket counts only where the browser has that box. Over the real Jodit, as
// admin-rich-editor-video.test.mjs. `node --test tests/js/admin-rich-editor-video-ticket.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    A, B, TEXT, WORDS, YT, clip, drawn, dropped, embed, engine, insideOf, mount, mountAt, place, ticketOf, undo, video, wait, window,
} from './admin-rich-editor-video-frame.mjs';

const { holdVideos, releaseVideos, videoCards, videoEvents } = video;

// Places where the browser has words and no box, each as [what opens it, what ends it].
const PLACES = {
    xmp: ['<xmp>', '</xmp>'], noembed: ['<noembed>', '</noembed>'], noframes: ['<noframes>', '</noframes>'], comment: ['<!-- ', ' -->'],
    frame: ['<iframe title="a">', '</iframe>'], noscript: ['<noscript>', '</noscript>'], template: ['<template>', '</template>'], plaintext: ['<plaintext>', ''],
};
const tagsIn = (html) => {
    const box = new window.DOMParser().parseFromString('', 'text/html').body;
    box.innerHTML = html;

    return [...box.querySelectorAll('*')].map((el) => el.nodeName).join(' ');
};
const titled = (title) => `<div class="video-embed"><iframe src="https://www.youtube.com/embed/AAAAAAAAAAA" title="${title}"></iframe></div>`;

test('a card’s video waits in the page; the text holds its ticket', () => {
    const held = holdVideos(TEXT, WORDS);
    const marks = [...held.matchAll(/data-bs-card="([^"]*)"/g)].map(([, mark]) => mark);
    assert.ok(marks.length === 3 && marks.every((mark) => /^[0-9a-f]{32}$/.test(mark)), marks.join());
    assert.ok(!/youtube|embed\/|%3C/.test(held.replace(/aria-label="[^"]*"|data-bs-line="[^"]*"/g, '')), held);
    assert.ok(marks[0] === marks[2] && marks[0] !== marks[1], 'the same video has the same ticket');
    assert.equal(holdVideos(TEXT, WORDS), held);
    assert.equal(releaseVideos(held), TEXT);
    assert.equal(releaseVideos(held.replaceAll(marks[0], 'f'.repeat(32))), TEXT.replaceAll(embed(YT), '<div class="video-embed"></div>'), 'a ticket nobody gave is no video');
    // any title can wait, one that is not whole text too
    assert.equal(releaseVideos(holdVideos(titled('\ud800'), WORDS)), titled('\ud800'));
});

test('a ticket counts only where the browser has that box', () => {
    for (const [name, [open, end]] of Object.entries(PLACES)) {
        const stored = titled(`${end.trim()}<b>THÊM</b>`);
        const held = holdVideos(stored, WORDS);
        const coded = encodeURIComponent(insideOf(stored)); // a mark that says the video itself: words, and they stay words
        const old = `<div class="video-embed" data-bs-card="${coded}"></div>`;
        for (const piece of [held, `<div data-bs-card="${ticketOf(stored)}"></div>`, old, old.replace(' class="video-embed"', '')]) {
            const text = `<p>Một</p>${open}${piece}${end}`;
            const released = releaseVideos(text);
            const again = holdVideos(text, WORDS);
            for (const now of [released, again, releaseVideos(again), holdVideos(released, WORDS), releaseVideos(holdVideos(released, WORDS))]) {
                assert.ok(!/AAAAAAAAAAA|THÊM|data-bs-/.test(now.replace(coded, '')), `${name}: ${now}`);
                assert.equal(tagsIn(now).replace(/ (?:INPUT|JODIT-MEDIA|HR)/g, ''), tagsIn(text).replace(/ (?:INPUT|JODIT-MEDIA|HR)/g, ''), `${name}: ${now}`);
            }
            // a real card in the same text is its video all the same
            const both = releaseVideos(`${holdVideos(B, WORDS)}${text}`);
            assert.ok(both.startsWith(B) && !both.replace(coded, '').includes('AAAAAAAAAAA'), `${name}: ${both}`);
        }
    }
});

test('a video is held only where the browser has its box', () => {
    for (const [name, [open, end]] of Object.entries(PLACES)) {
        for (const video of [titled('a'), titled(`${end.trim()}<b>chữ</b>`), '<div class="video-embed"><p>chữ</p></div><iframe></iframe>']) {
            const text = `<p>Một</p>${open}${video}${end}`;
            assert.equal(holdVideos(text, WORDS), text, name);
            const held = holdVideos(`${B}${text}`, WORDS);
            assert.equal(held.match(/data-bs-card="/g)?.length, 1, name);
            assert.ok(held.endsWith(text), name);
            assert.equal(releaseVideos(held), `${B}${text}`, name);
        }
    }
});

test('what is taken out of a text moves no other words together', () => {
    const card = holdVideos(B, WORDS);
    const rows = ['<xmp></xm<jodit-media>p><b>THÊM</b></xmp>', '<xmp></xm</jodit-media>p><b>THÊM</b></xmp>', '<noembed></noe<input data-bs-card-del="">mbed><b>THÊM</b></noembed>',
        '<!-- <i -- data-bs-mixed=""><b>THÊM</b> -->', '<!-- <i -- data-bs-card="x"><b>THÊM</b> -->', '<!-- -<jodit-media>-><b>THÊM</b> -->'];
    for (const row of rows) {
        const released = releaseVideos(`${card}${row}`);
        assert.ok(released.startsWith(B), released);
        assert.ok(!tagsIn(released).split(' ').includes('B'), released);
        assert.ok(!tagsIn(holdVideos(released, WORDS)).split(' ').includes('B'), released);
    }
});

test('a text that reads as another one once it is written out stays as it came, without its marks', () => {
    const odd = '<form><math><mtext></form><form><mglyph><style></math><b>THÊM</b></style></mglyph></form></mtext></math></form>';
    const tags = (html) => tagsIn(html).replace(/ (?:INPUT|JODIT-MEDIA|HR|IFRAME)/g, '');
    const card = holdVideos(B, WORDS);
    for (const row of [`<div data-bs-card="">${odd}</div><!-- <p data-bs-card=""></p> -->`, `<div data-bs-mixed="">${odd}</div><xmp><p data-bs-card=""></p></xmp>`,
        `<div data-bs-card="">${odd}</div><xmp><jodit-media></xmp>`, `<div class="video-embed" data-bs-card="${ticketOf(B)}">${odd}chữ</div>`,
        `${card}<div data-bs-card="x">${odd}</div><!-- <p data-bs-mixed=""></p> -->`]) {
        const released = releaseVideos(row);
        for (const now of [released, holdVideos(row, WORDS), releaseVideos(holdVideos(row, WORDS))]) {
            assert.equal(tags(now), tags(row), now);
        }
        assert.ok(!/data-bs-/.test(released), released);
        assert.equal(releaseVideos(released), released);
        assert.ok(!row.startsWith(card) || released.startsWith(B), released);
    }
    // a line break the browser leaves out makes no text odd
    const block = `${holdVideos(B, WORDS)}<pre>\n\nchữ</pre><!-- <p data-bs-card=""></p> -->`;
    assert.ok(releaseVideos(block).startsWith(B), releaseVideos(block));
});

// Undo, redo, and the source view and back: each sets the whole text anew.
const setAnew = async () => {
    const editor = await engine();
    await undo();
    editor.history.redo();
    editor.toggleMode();
    await drawn();
    editor.toggleMode();
    await drawn();
};

test('a piece with a ticket among words stays words after undo and in the source view', async () => {
    for (const name of ['xmp', 'noembed', 'comment', 'frame']) {
        const [open, end] = PLACES[name];
        const at = mount(`<p>Một</p>${A}`);
        await drawn();
        await dropped(at, `<div>chữ${open}<div data-bs-card="${ticketOf(titled(`${end.trim()}<b>THÊM</b>`))}"></div>${end}</div>`);
        at.body.dispatchEvent(new window.Event('input', { bubbles: true }));
        await wait();
        await setAnew();
        assert.ok(at.body.textContent.includes('chữ'), name);
        assert.equal(videoCards(at.body).length, 1, name);
        assert.equal(at.body.querySelector('strong, b'), null, `${name}: ${at.body.innerHTML}`);
        assert.ok(!/THÊM|data-bs-/.test(at.text()), `${name}: ${at.text()}`);
    }
});

test('a pasted box is a card only when it is still a box once the cleaning is done', async () => {
    const stored = titled('</xmp><b>THÊM</b>');
    const old = encodeURIComponent(insideOf(stored));
    const rows = [
        // the browser knows no tag of that name: what stands in it is a box like any other
        [`<xm<col>p>${stored}</xmp>`, 2], [`<xm<col>p a="">${stored}${stored}</xmp>`, 3], [`<xm<meta rel=x>p a="">${stored}${stored}</xmp>`, 3],
        // words
        [`<xmp>${titled('a')}</xmp>`, 1],
        ...['<col>', '<meta x>'].flatMap((piece) => [ticketOf(stored), old].map((mark) => [`<xmp><div data-bs-${piece}card="${mark}"></div></xmp>`, 1])),
    ];
    for (const [row, cards] of rows) {
        const at = await mountAt(`<p>Một¦</p>${A}`);
        clip(place(), 'paste', { 'text/html': `<p>chữ</p>${row}<p>x</p>` });
        await drawn();
        assert.ok(!/THÊM|bs-video/.test(at.body.innerHTML), `${row}: ${at.body.innerHTML}`);
        await wait();
        await setAnew();
        assert.ok(at.body.textContent.includes('chữ'), row);
        assert.equal(videoCards(at.body).length, cards, `${row}: ${at.body.innerHTML}`);
        assert.ok(!/THÊM|bs-video/.test(at.body.innerHTML), `${row}: ${at.body.innerHTML}`);
    }
});

test('a long text of open tags with no end is read in one go', () => {
    const open = '<div a='.repeat(16000);
    const from = performance.now();
    videoEvents(WORDS).processPaste(null, `${open}"`);
    holdVideos(`<iframe>${open}`, WORDS);
    releaseVideos(`data-bs-card${'<a b='.repeat(16000)}`);
    // a run that went on past the next tag took some 20 s here, and four times as long for twice the text
    assert.ok(performance.now() - from < 4000);
});

test('a text that numbers a tag of its own keeps its words: none of them becomes a card', () => {
    const text = `<div a"b data-bs-n=1></div>${B}<xmp>${A}</xmp>`;
    const held = holdVideos(text, WORDS);
    assert.ok(held.endsWith(`<xmp>${A}</xmp>`), held);
    assert.equal(releaseVideos(held), text);
});
