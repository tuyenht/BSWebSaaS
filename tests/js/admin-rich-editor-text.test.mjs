// The writing frame's pure rules (resources/js/admin-rich-editor-text.js) without a browser: the
// footer's word count and reading time, and the link dialog's check of an address.
// `node --test tests/js/admin-rich-editor-text.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { clearFormats, clearText, countWords, linkVerdict, moveInlineStyles, quoteOf, readMinutes, showBarOnAutoplay, unquote, pointInside } from '../../resources/js/admin-rich-editor-text.js';

test('counts words across spaces, tabs and new lines, and nothing as zero', () => {
    assert.equal(countWords('Câu chuyện  An\tVinh\nhai mươi năm'), 7);
    assert.equal(countWords(''), 0);
    assert.equal(countWords('   '), 0);
    assert.equal(countWords(null), 0);
});

test('reads at 200 words a minute, rounded, never under one minute', () => {
    assert.equal(readMinutes(0), 1);
    assert.equal(readMinutes(98), 1);
    assert.equal(readMinutes(299), 1);
    assert.equal(readMinutes(300), 2);
    assert.equal(readMinutes(1000), 5);
    assert.equal(readMinutes('x'), 1);
});

test('the link dialog waits on an empty field and the bare https:// it starts with', () => {
    assert.equal(linkVerdict(''), 'empty');
    assert.equal(linkVerdict('  https://  '), 'empty');
});

test('the link dialog takes a web address and refuses anything else', () => {
    assert.equal(linkVerdict('https://anvinh.vn/lien-he'), 'good');
    assert.equal(linkVerdict(' http://a.vn '), 'good');
    assert.equal(linkVerdict('abc'), 'bad');
    assert.equal(linkVerdict('anvinh.vn'), 'bad');
    assert.equal(linkVerdict('https://localhost'), 'bad');
    assert.equal(linkVerdict('https://a.b c'), 'bad'); // a space inside an address
    assert.equal(linkVerdict('javascript:alert(1)'), 'bad');
});

test('a colour or size on bold, italic or linked text moves onto a span inside it, which the save keeps', async () => {
    const { JSDOM } = await import('jsdom');
    const doc = new JSDOM('<!doctype html><body></body>').window.document;
    assert.equal(
        moveInlineStyles('<p><strong style="color: rgb(240, 101, 72); font-size: 20px;">gá</strong> và <a href="https://a.vn" style="color: red;">x</a></p>', doc),
        '<p><strong><span style="color: rgb(240, 101, 72); font-size: 20px;">gá</span></strong> và <a href="https://a.vn"><span style="color: red;">x</span></a></p>',
    );
    // nothing to move: the same string back, untouched
    const plain = '<p><span style="color: red;">a</span> <strong>b</strong></p>';
    assert.equal(moveInlineStyles(plain, doc), plain);
});

test('a frame saved with autoplay and a hidden bar shows the bar, as the storefront builds it', async () => {
    const { JSDOM } = await import('jsdom');
    const doc = new JSDOM('<!doctype html><body></body>').window.document;
    const wrap = (src) => `<p>a</p><div class="video-embed video-embed--4x3"><iframe src="${src.replaceAll('&', '&amp;')}" loading="lazy" allowfullscreen=""></iframe></div>`;
    const yt = 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&mute=1&loop=1&playlist=SxwkhMy4Ywo';
    assert.equal(showBarOnAutoplay(wrap(`${yt}&controls=0`), doc), wrap(yt));
    assert.equal(
        showBarOnAutoplay(wrap('https://player.vimeo.com/video/123456789?autoplay=1&muted=1&controls=0'), doc),
        wrap('https://player.vimeo.com/video/123456789?autoplay=1&muted=1'),
    );
    // no autoplay: the hidden bar is the editor's choice and stays
    const quiet = wrap('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&controls=0');
    assert.equal(showBarOnAutoplay(quiet, doc), quiet);
    // not a known player, or no hidden bar: untouched
    const other = wrap('https://evil.example/embed/x?autoplay=1&controls=0');
    assert.equal(showBarOnAutoplay(other, doc), other);
    const bar = wrap(yt);
    assert.equal(showBarOnAutoplay(bar, doc), bar);
    assert.equal(showBarOnAutoplay('', doc), '');
});

test('a quote is found from the text inside it, and only inside the writing area', async () => {
    const { JSDOM } = await import('jsdom');
    const { document } = new JSDOM('<blockquote id="out"><div id="body"><p>a</p><blockquote id="in"><p><b>c</b></p></blockquote></div></blockquote>').window;
    const body = document.getElementById('body');
    assert.equal(quoteOf(body.querySelector('b').firstChild, body).id, 'in');
    assert.equal(quoteOf(body.querySelector('p').firstChild, body), null);
    assert.equal(quoteOf(null, body), null);
});

test('a quote goes and all it held stays, bare text as a paragraph', async () => {
    const { JSDOM } = await import('jsdom');
    const after = (html) => {
        const { body } = new JSDOM(`<body><blockquote>${html}</blockquote></body>`).window.document;
        unquote(body.firstChild);

        return body.innerHTML;
    };
    assert.equal(after('<p>a</p><p>b</p>'), '<p>a</p><p>b</p>');
    assert.equal(after('a <b>b</b>'), '<p>a <b>b</b></p>');
    assert.equal(after('a<p>b</p> c<hr>'), '<p>a</p><p>b</p><p> c</p><hr>');
    assert.equal(after('<p>a</p><blockquote><p>b</p></blockquote>'), '<p>a</p><blockquote><p>b</p></blockquote>');
    assert.equal(after(''), '<p><br></p>');
});

test('the text of a quote is moved out of it, not copied', async () => {
    const { JSDOM } = await import('jsdom');
    const { body } = new JSDOM('<body><blockquote>a <b>b</b></blockquote></body>').window.document;
    const text = body.querySelector('b').firstChild;
    unquote(body.firstChild);
    assert.equal(body.querySelector('p b').firstChild, text);
});

test('a caret told from the quote itself is told from what the quote holds', async () => {
    const { JSDOM } = await import('jsdom');
    const { body } = new JSDOM('<body><blockquote>ab<b>c</b></blockquote><blockquote></blockquote></body>').window.document;
    const [quote, empty] = body.children;
    assert.deepEqual(pointInside(quote, quote, 0), [quote.firstChild, 0]);
    assert.deepEqual(pointInside(quote, quote, 1), [quote.lastChild, 0]);
    assert.deepEqual(pointInside(quote, quote, 2), [quote.lastChild, 1]);
    assert.deepEqual(pointInside(quote, quote.firstChild, 1), [quote.firstChild, 1]);
    assert.deepEqual(pointInside(empty, empty, 0), [empty, 0]);
});

test('clearing a whole text takes colours, sizes and alignments, and leaves what the text is made of', async () => {
    const { JSDOM } = await import('jsdom');
    const clear = (html) => {
        const { body } = new JSDOM(`<!doctype html><body>${html}</body>`).window.document;
        const gone = clearFormats(body);

        return [gone, body.innerHTML];
    };
    assert.deepEqual(
        clear('<h2 class="x" style="text-align: center;">a</h2><p align="right" style="margin-left: 20px;"><strong><span style="color: red;">b</span></strong> <span><font color="red">c</font></span> <a href="https://a.vn" style="color: red;">d</a></p>'),
        [true, '<h2>a</h2><p><strong>b</strong> c <a href="https://a.vn">d</a></p>'],
    );
    // a table keeps its widths, a merged cell its reach
    assert.deepEqual(
        clear('<table style="width: 50%; background-color: red;"><tbody><tr><td colspan="2" style="color: red; width: 30%;">x</td></tr></tbody></table>'),
        [true, '<table style="width: 50%;"><tbody><tr><td colspan="2" style="width: 30%;">x</td></tr></tbody></table>'],
    );
    // nothing to take: a picture with its size, side and caption, a table's width, a video as the storefront builds it
    for (const same of [
        '<figure><a href="/x"><img src="/a.jpg" alt="A" data-size="md" data-align="left"></a><figcaption>c</figcaption></figure>',
        '<table style="width: 50%;"><tbody><tr><td>x</td></tr></tbody></table>',
        '<div class="video-embed video-embed--4x3"><iframe src="https://www.youtube-nocookie.com/embed/x" style="width: 100%;"></iframe></div>',
        '<blockquote><p>q <em>i</em></p></blockquote><ul><li>l</li></ul>',
        '<p>a<span data-jodit-selection_marker="start" style="display: none;"></span>b</p>',
        '<jodit data-jodit-temp="1" style="display: block; height: 154px;"><iframe src="https://player.vimeo.com/video/1"></iframe></jodit>',
        '<table style="height: 90px;"><tbody><tr><td style="height: 30px;">x</td></tr></tbody></table>',
    ]) {
        assert.deepEqual(clear(same), [false, same]);
    }
});

/** A writing area with an editor that keeps, as Jodit does, one undo step per value it is given. */
const writing = async (html) => {
    const { JSDOM } = await import('jsdom');
    const doc = new JSDOM(`<!doctype html><body>${html}</body>`).window.document;
    const steps = [];
    const caret = [];
    const marked = [];
    const editor = {
        getInstance: () => ({ getAllSelectedCells: () => marked }),
        getNativeEditorValue: () => doc.body.innerHTML,
        set value(text) { steps.push([text, caret.length]); },
        s: { selectRange: (r) => caret.push([r.startContainer, r.startOffset]) },
    };
    const at = (node, offset) => ({ startContainer: node, startOffset: offset });

    return { body: doc.body, editor, steps, caret, at, marked };
};
const RED = '<p>a <span style="color: red;">bcd<b>e</b></span> f</p>';
const PLAIN = '<p>a bcd<b>e</b> f</p>';

test('nothing marked: the whole text is cleared as one undo step, after the step of what was typed', async () => {
    const { body, editor, steps, caret, at } = await writing(RED);
    const letters = body.querySelector('span').firstChild;
    assert.equal(clearText(editor, body, at(letters, 2)), 'clearedAll');
    assert.deepEqual(steps, [[RED, 0], [PLAIN, 1]], 'the caret is back before the step closes');
    assert.deepEqual(caret, [[letters, 2]]);
    // a caret told from an element that goes stands at the letter it was at
    const other = await writing(RED);
    const bold = other.body.querySelector('b').firstChild;
    clearText(other.editor, other.body, other.at(other.body.querySelector('span'), 1));
    assert.deepEqual(other.caret, [[bold, 0]]);
    const end = await writing(RED);
    const last = end.body.querySelector('b').firstChild;
    clearText(end.editor, end.body, end.at(end.body.querySelector('span'), 2));
    assert.deepEqual(end.caret, [[last, 1]]);
    // beside a picture or a line break the caret stays on its side, never in it
    for (const [offset, place] of [[1, 2], [2, 3]]) {
        const pic = await writing('<p>a<span style="color: red;">b<br></span></p>');
        clearText(pic.editor, pic.body, pic.at(pic.body.querySelector('span'), offset));
        assert.deepEqual(pic.caret, [[pic.body.querySelector('p'), place]]);
    }
    // no caret at all: cleared the same
    const none = await writing(RED);
    assert.equal(clearText(none.editor, none.body, null), 'clearedAll');
    assert.deepEqual([none.body.innerHTML, none.caret], [PLAIN, []]);
});

test('a text with no formatting is said to have none, and no undo step is made of it', async () => {
    const { body, editor, steps } = await writing(PLAIN);
    assert.equal(clearText(editor, body, null), 'clearNone');
    assert.equal(steps.length, 1);
});

test('marked cells of a table are cleared alone; one marked cell is only where the caret is', async () => {
    const red = ' style="width: 50%; background-color: red;"';
    const words = '<span style="color: red;">y</span>';
    const table = `<p style="color: red;">x</p><table><tbody><tr>${`<td${red}>${words}</td>`.repeat(3)}</tr></tbody></table>`;
    const two = await writing(table);
    two.marked.push(...[...two.body.querySelectorAll('td')].slice(0, 2));
    assert.equal(clearText(two.editor, two.body, null), 'cleared');
    const cells = [...two.body.querySelectorAll('td')].map((td) => [td.getAttribute('style'), td.innerHTML]);
    assert.deepEqual(cells, [['width: 50%;', 'y'], ['width: 50%;', 'y'], ['width: 50%; background-color: red;', words]]);
    assert.equal(two.body.querySelector('p').getAttribute('style'), 'color: red;', 'the rest of the text is left alone');

    const one = await writing(table);
    // a mark left on a cell that is gone from the text counts for nothing
    one.marked.push(one.body.querySelector('td'), two.body.querySelector('td'));
    assert.equal(clearText(one.editor, one.body, null), 'clearedAll');
    assert.equal(one.body.querySelector('[style*=color]'), null);
});
