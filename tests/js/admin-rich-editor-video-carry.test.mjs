// A video in what is chosen in the writing frame: what a cut, a copy, a paste, a drag, a deletion or typing takes
// with it and what it leaves (resources/js/admin-rich-editor-video.js), over the real Jodit.
// `node --test tests/js/admin-rich-editor-video-carry.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    A, B, PLAYLIST, caret, choose, chooseText, clip, ctrlA, doc, down, drawn, engine, here, inCard, key, mount,
    mountAt, one, place, press, toasts, undo, video, videosIn, wait, window,
} from './admin-rich-editor-video-frame.mjs';

const { videoCards } = video;

test('text with a video in it is cut or copied and pasted with the video, through the editor’s own paste', async () => {
    const shaped = one('A').replace('video-embed"', 'video-embed video-embed--4x3"');
    const text = `<p>Một</p>${shaped}<p>Hai</p><p>Ba</p>`;
    for (const type of ['copy', 'cut']) {
        const at = mount(text);
        await wait();
        const lines = [...at.body.querySelectorAll('p')];
        at.body.focus();
        choose(lines[0], lines[1]);
        const data = clip(lines[0], type);
        assert.ok(data['text/html'].includes(shaped), `${type}: ${data['text/html']}`);
        assert.equal(data['text/html'].includes('data-bs-'), false);
        await wait();
        assert.equal(videosIn(at.text()), type === 'cut' ? '' : 'A');

        const last = [...at.body.querySelectorAll('p')].at(-1);
        caret(last.firstChild, last.textContent.length);
        clip(last, 'paste', data);
        await wait();
        const now = at.carrier.value;
        assert.equal(videosIn(now), type === 'cut' ? 'A' : 'AA', now);
        assert.equal(videoCards(at.body).length, type === 'cut' ? 1 : 2);
        assert.ok(now.lastIndexOf('video-embed--4x3') > now.indexOf('Ba'), now);
        assert.equal(/data-bs-|<jodit|bs-video/.test(now), false, now);
        assert.equal(inCard(), false);
    }
});

test('deleting every word of a text leaves its videos where they are', async () => {
    for (const [name, text, then] of [
        ['after them', `<p>Một</p>${A}${B}`, `<p><br></p>${A}${B}`],
        ['before them', `${A}<p>Hai</p>`, `${A}<p><br></p>`],
    ]) {
        for (const way of ['Delete', 'Backspace', 'command']) {
            const at = mount(text);
            await wait();
            const p = at.body.querySelector('p');
            at.body.focus();
            const range = doc.createRange();
            range.selectNodeContents(p.firstChild);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
            if (way === 'command') {
                Object.values((await import('jodit')).Jodit.instances).at(-1).execCommand('delete');
            } else {
                press(way);
            }
            await wait();
            assert.equal(at.carrier.value, then, `${name}, ${way}`);
            await undo();
            assert.equal(at.carrier.value, text, `${name}, ${way}`);
        }
    }
});

test('a pasted video keeps only what a player needs', async () => {
    const at = await mountAt('<p>Một¦</p>');
    clip(place(), 'paste', { 'text/html': `<div class="video-embed x" onclick="a()"><iframe src="https://www.youtube-nocookie.com/embed/AAAAAAAAAAA" onload="b()" srcdoc="c" style="position:fixed" allowfullscreen=""></iframe></div>` });
    await wait();
    assert.ok(at.carrier.value.includes('<div class="video-embed"><iframe src="https://www.youtube-nocookie.com/embed/AAAAAAAAAAA" allowfullscreen=""></iframe></div>'), at.carrier.value);
    assert.equal(/onclick|onload|srcdoc|position/.test(at.carrier.value), false);
});

test('a selection dragged out carries the video in its stored form', async () => {
    const at = mount(`<p>Một</p>${A}<p>Hai</p>`);
    await wait();
    const lines = at.body.querySelectorAll('p');
    at.body.focus();
    choose(lines[0], lines[1]);
    assert.ok(clip(lines[0], 'dragstart')['text/html'].includes(A));
    // the line above the video alone: the browser's own data still holds the box of the video, with no address
    chooseText(at.body, ['Một', 0], ['Hai', 0]);
    assert.equal(clip(lines[0], 'dragstart')['text/html'], 'Một');
    assert.equal(window.getSelection().toString(), 'Một');
});

test('a part of a table, list or quote with a video in it is carried with what stands around it', async () => {
    const table = `<table class="t"><thead><tr><th>Một${A}</th><th>x</th></tr></thead><tbody><tr><td>Hai</td><td>y</td></tr></tbody></table>`;
    const parts = {
        'a whole table': [table, ['Một', 0], ['y', 1], table],
        'two cells of a row': [table, ['Một', 0], ['x', 1], `<table class="t"><thead><tr><th>Một${A}</th><th>x</th></tr></thead></table>`],
        'items of a numbered list': [`<ol start="3"><li>Một${A}</li><li>Hai</li><li>Ba</li></ol>`, ['Một', 1], ['Hai', 3], `<ol start="3"><li>ột${A}</li><li>Hai</li></ol>`],
        'items of an inner list': [`<ul><li>Đầu<ol><li>Một${A}</li><li>Hai</li></ol></li></ul>`, ['Một', 0], ['Hai', 3], `<ol><li>Một${A}</li><li>Hai</li></ol>`],
        'lines of a quote': [`<blockquote><p>Một</p>${A}<p>Hai</p></blockquote>`, ['Một', 0], ['Hai', 3], `<blockquote><p>Một</p>${A}<p>Hai</p></blockquote>`],
        'a table in a quote': [`<blockquote>${table}</blockquote>`, ['Một', 0], ['y', 1], `<blockquote>${table}</blockquote>`],
        'one item, whole': [`<ol><li>Một${A}Hai</li><li>Ba</li></ol>`, ['Một', 0], ['Hai', 3], `<ol><li>Một${A}Hai</li></ol>`],
        'a part of one item': [`<ol><li>Một${A}Hai</li><li>Ba</li></ol>`, ['Một', 1], ['Hai', 3], `ột${A}Hai`],
        'inside one cell': [`<table><tbody><tr><td>Một${A}Hai</td><td>x</td></tr></tbody></table>`, ['Một', 0], ['Hai', 3], `Một${A}Hai`],
        'lines of the text': [`<p>Một</p>${A}<p>Hai</p>`, ['Một', 0], ['Hai', 3], `<p>Một</p>${A}<p>Hai</p>`],
    };
    for (const [name, [text, from, to, then]] of Object.entries(parts)) {
        for (const type of ['copy', 'cut', 'dragstart']) {
            const at = mount(`${text}<p>Cuối</p>`);
            await drawn();
            chooseText(at.body, from, to);
            assert.equal(clip(place(), type)['text/html'], then, `${name}, ${type}`);
        }
    }
});

test('words cut in a table that holds a video keep their bold, link or heading, and no table or quote comes with them', async () => {
    const lines = {
        'a paragraph': ['<p style="text-align: center;">Một hai</p>', 7, 'Một hai'],
        bold: ['<p>x <strong>Một hai</strong></p>', 3, '<strong>Một</strong>'],
        'a bold link': ['<p><a href="https://a.vn/x"><strong>Một hai</strong></a></p>', 3, '<a href="https://a.vn/x"><strong>Một</strong></a>'],
        'a heading': ['<h2>Một hai</h2>', 3, '<h2>Một</h2>'],
        'a heading in a quote': ['<blockquote><h2>Một hai</h2></blockquote>', 7, '<h2>Một hai</h2>'],
        'a quote': ['<blockquote>Một hai</blockquote>', 7, 'Một hai'],
        'a cell': ['Một hai', 7, 'Một hai'],
        'a part of an item': ['<ol><li>Một hai</li><li>x</li></ol>', 3, 'Một'],
        'a whole item': ['<ol><li>Một hai</li><li>x</li></ol>', 7, '<ol><li>Một hai</li></ol>'],
    };
    for (const [name, [line, end, then]] of Object.entries(lines)) {
        const at = mount(`<table><tbody><tr><td>${line}</td><td>${A}</td></tr></tbody></table><p>Cuối</p>`);
        await drawn();
        chooseText(at.body, ['Một', 0], ['Một', end]);
        const data = clip(place(), 'cut');
        assert.equal(data['text/html'], then, name);
        assert.equal(data['text/plain'], 'Một hai'.slice(0, end), name);
        await wait();
        assert.equal(videosIn(at.carrier.value), 'A', name);
        assert.equal(at.carrier.value.includes('Một'), false, name);
    }
});

test('the words of a cell are cut and the table stays when all it still holds is a video', async () => {
    const text = `<table><tbody><tr><td>Một hai</td><td>${A}</td></tr></tbody></table><p>Ba</p>`;
    const at = mount(text);
    await drawn();
    chooseText(at.body, ['Một', 0], ['Một', 7]);
    const event = new window.Event('cut', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'clipboardData', { value: { setData() {} } });
    assert.equal(place().dispatchEvent(event), false, 'the browser’s own cut, which drops such a table, does not run');
    await wait();
    assert.equal(at.carrier.value, text.replace('Một hai', '<br>'));
    await undo();
    assert.equal(at.carrier.value, text);
});

test('a letter typed over more than one cell of a table that holds a video leaves the table and the video', async () => {
    const text = `<p>Một</p><table><tbody><tr><td>Hai ba</td><td>${A}</td></tr></tbody></table><p>Ba</p>`;
    for (const [from, left] of [['Một', ''], ['Hai', 'Hai ba']]) {
        const at = mount(text);
        await drawn();
        chooseText(at.body, [from, 0], ['Hai', 6]);
        key(place(), 'x');
        // the browser puts the letter where the caret is; over the words of one cell it does it all by itself
        assert.equal(window.getSelection().toString(), left);
        assert.equal(here().collapsed, !left);
        await wait();
        assert.equal(videosIn(at.carrier.value), 'A');
        assert.equal(at.carrier.value.includes('<td>'), true);
    }
});

test('the words of a cell dragged away leave the table and the video in it', async () => {
    const text = `<table><tbody><tr><td>Một hai</td><td>${A}</td></tr></tbody></table><p>Ba</p>`;
    const at = mount(text);
    await drawn();
    chooseText(at.body, ['Một', 0], ['Một', 7]);
    // what the browser asks before it takes them out of their old place; a kept answer lets it drop the table
    const asked = (el) => el.dispatchEvent(new window.InputEvent('beforeinput', { inputType: 'deleteByDrag', bubbles: true, cancelable: true }));
    assert.equal(asked(place()), false);
    await wait();
    assert.equal(at.carrier.value, text.replace('Một hai', '<br>'));
    chooseText(at.body, ['Ba', 0], ['Ba', 2]);
    assert.equal(asked(place()), true, 'words of a line are the browser’s');
});

test('a cut that starts or ends in a table that holds a video keeps the table and the video', async () => {
    const table = (cells) => `<table><tbody><tr>${cells}</tr></tbody></table>`;
    for (const [name, text, then] of [
        ['from a line into it', `<p>Một</p>${table(`<td>Hai</td><td>${A}</td>`)}<p>Cuối</p>`, '<p>Một</p><table><tbody><tr><td>Hai</td></tr></tbody></table>'],
        ['from it to a line', `${table(`<td>${A}</td><td>Một</td>`)}<p>Hai</p><p>Cuối</p>`, '<table><tbody><tr><td>Một</td></tr></tbody></table><p>Hai</p>'],
        ['from a line into a table in one of its cells', `<p>Một</p>${table(`<td>${table('<td>Hai</td>')}</td><td>${A}</td>`)}<p>Cuối</p>`, `<p>Một</p>${table(`<td>${table('<td>Hai</td>')}</td>`)}`],
    ]) {
        const at = mount(text);
        await drawn();
        chooseText(at.body, ['Một', 0], ['Hai', 3]);
        assert.equal(clip(place(), 'cut')['text/html'], then, name);
        await wait();
        assert.equal(videosIn(at.carrier.value), 'A', name);
        assert.ok(at.carrier.value.includes('<table>'), name);
        assert.equal(/Một|Hai/.test(at.carrier.value), false, name);
    }
});

test('two whole lines cut, then typed: the words stand where the lines were, and the video stays', async () => {
    const text = `<p>Đầu</p><p>Một</p><p>Hai</p>${A}<p>Cuối</p>`;
    const at = mount(text);
    await drawn();
    chooseText(at.body, ['Một', 0], ['Hai', 3]);
    assert.deepEqual(clip(place(), 'cut'), {}, 'no video in it: the cut is the browser’s');
    here().insertNode(doc.createTextNode('mới'));
    place().querySelector('br')?.remove();
    place().dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait();
    assert.equal(at.carrier.value, `<p>Đầu</p><p>mới</p>${A}<p>Cuối</p>`);
});

test('all lines chosen by a plain press and copied: the video at the end is in the clipboard', async () => {
    const text = `<p>Một hai</p><p>Ba bốn</p>${A}<p><br></p>`;
    const triple = (p) => down(p, { detail: 3 });
    for (const [name, choosing, copied, written] of [
        ['a plain press', (p) => down(p), 'A'],
        ['a triple click', triple, ''],
        ['a triple click, then the menu', (p) => [triple(p), down(p, { button: 2 })], ''],
        ['a triple click, then a plain press', (p) => [triple(p), down(p)], 'A'],
        ['a triple click, then a key that moves the caret', (p) => [triple(p), key(p, 'End')], 'A'],
        ['a triple click, then Ctrl+A', (p) => [triple(p), ctrlA(p)], 'A'],
        // no press and no key says so, only what is chosen: more than one line
        ['a triple click, then «Select all» in a menu', triple, 'A', 'Một hai\n\nBa bốn\n\n'],
        ['a triple click, as the browser writes its line', triple, '', 'Ba bốn\n\n'],
    ]) {
        const at = mount(text);
        await drawn();
        const lines = at.body.querySelectorAll('p');
        at.body.focus();
        choosing(lines[0]);
        const range = doc.createRange();
        range.setStart(lines[0].firstChild, 0);
        range.setEnd(lines[2], 0);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        if (written) {
            // the browser writes a chosen text with a line break after each line, which jsdom does not
            window.getSelection().toString = () => written;
        }
        const html = clip(lines[0], 'copy')['text/html'] || '';
        delete window.getSelection().toString;
        assert.equal(videosIn(html), copied, name);
        assert.equal(html.startsWith('<p>Một hai</p><p>Ba bốn</p>'), copied === 'A', name);
        assert.equal(at.text(), text, name);
    }
});

test('a selection that ends where the line after a video starts is that of the line above it, and the video stays', async () => {
    // [the text, where the selection starts and ends, the text once it is deleted]
    const lines = {
        'a line': [`<p>Một hai</p>${A}<p>Ba</p>`, ['Một', 0], ['Ba', 0], `<p><br></p>${A}<p>Ba</p>`],
        'a line over two videos': [`<p>Một hai</p>${A}${B}<p>Ba</p>`, ['Một', 0], ['Ba', 0], `<p><br></p>${A}${B}<p>Ba</p>`],
        'a bold line, and bold after it': [`<h2><strong>Một hai</strong></h2>${A}<p><strong>Ba</strong></p>`, ['Một', 3], ['Ba', 0], `<h2><strong>Một</strong></h2>${A}<p><strong>Ba</strong></p>`],
        'a list item': [`<ul><li>Một hai${A}</li><li>Ba</li></ul>`, ['Một', 3], ['Ba', 0], `<ul><li>Một${A}</li><li>Ba</li></ul>`],
        'a video at the start of a quote': [`<p>Một hai</p><blockquote>${A}<p>Ba</p></blockquote>`, ['Một', 0], ['Ba', 0], `<p><br></p><blockquote>${A}<p>Ba</p></blockquote>`],
        'the last cell of a table': [`<table><tbody><tr><td>x</td><td>Một hai</td></tr></tbody></table>${A}<p>Ba</p>`, ['Một', 0], ['Ba', 0], `<table><tbody><tr><td>x</td><td><br></td></tr></tbody></table>${A}<p>Ba</p>`],
        'a line that ends in a line break': [`<p>Một hai<br></p>${A}<p>Ba</p>`, ['Một', 3], ['Ba', 0], `<p>Một<br></p>${A}<p>Ba</p>`],
        'a playlist, which is no card': [`<p>Một hai</p>${PLAYLIST}<p>Ba</p>${A}`, ['Một', 0], ['Ba', 0], `<p><br></p>${PLAYLIST}<p>Ba</p>${A}`],
        'white space between the blocks': [`<p>Một hai</p>\n${A}\n<p>Ba</p>`, ['Một', 0], ['Ba', 0], `<p><br></p>\n${A}\n<p>Ba</p>`],
        // the video is what is chosen
        'nothing but the video': [`<p>Một hai</p>${A}<p>Ba</p>`, ['Một', 7], ['Ba', 0], null],
        'words after the video too': [`<p>Một hai</p>${A}<p>Ba</p>`, ['Một', 3], ['Ba', 1], '<p>Mộta</p>'],
        'one video whole, up to the line after the next': [`<p>Một</p>${A}<p>Hai</p>${B}<p>Ba</p>`, ['Một', 0], ['Ba', 0], null, 'B'],
    };
    for (const [name, [text, from, to, then, left = '']] of Object.entries(lines)) {
        for (const way of name === 'a line' ? ['Delete', 'Backspace', 'cut'] : ['Delete', 'cut']) {
            const at = mount(text);
            await drawn();
            chooseText(at.body, from, to);
            if (way === 'cut') {
                // with no video in what is cut the browser cuts, what is left of the selection
                const html = clip(place(), 'cut')['text/html'] || '';
                assert.equal(videosIn(html), [...videosIn(text)].filter((id) => !(then === null ? left : videosIn(then)).includes(id)).join(''), `${name}, ${way}: ${html}`);
            } else {
                press(way);
            }
            await wait();
            if (then === null) {
                assert.equal(videosIn(at.carrier.value), left, `${name}, ${way}`);
            } else {
                assert.equal(at.carrier.value, then, `${name}, ${way}`);
            }
            if (name === 'a line' || name === 'words after the video too') {
                await undo();
                assert.equal(at.carrier.value, text, `${name}, ${way}`);
            }
        }
    }
});

// What the browser chooses for a triple click on the line of these words: up to the front of the block after it.
const chooseLine = (body, words, end, offset) => {
    chooseText(body, [words, 0], [words, 0]);
    const range = here().cloneRange();
    range.setEnd(end, offset);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
};
const front = (node) => [node.parentNode, [...node.parentNode.childNodes].indexOf(node)];

test('a line chosen up to the front of a block that holds a video ends with that line before the browser cuts it, drags it away or types over it', async () => {
    const table = `<table><tbody><tr><td>Ba</td><td>${A}</td></tr></tbody></table>`;
    const blocks = {
        'a table': [`<p>Một hai</p>${table}<p>Cuối</p>`, 'table'],
        'a table on its own line of the source': [`<h2>Một hai</h2>\n${table}\n<p>Cuối</p>`, 'table'],
        'a table at the start of the next item': [`<ul><li>Một hai</li><li>\n${table}</li></ul>`, 'table'],
        'a table in a cell': [`<p>Một hai</p><table><tbody><tr><td>${table}</td><td>x</td></tr></tbody></table>`, 'table'],
        'the first cell': [`<p>Một hai</p>${table}`, 'td'],
        'a quote': [`<p>Một hai</p><blockquote>Ba${A}</blockquote>`, 'blockquote'],
    };
    for (const [name, [text, tag]] of Object.entries(blocks)) {
        for (const way of ['cut', 'dragstart', 'x', 'Process']) {
            const at = mount(text);
            await drawn();
            const next = at.body.querySelector(tag);
            chooseLine(at.body, 'Một hai', ...(tag === 'table' ? front(next) : [next, 0]));
            const { startContainer: words } = here();
            if (way === 'cut') {
                assert.deepEqual(clip(place(), way), {}, `${name}: no video in it, the cut is the browser’s`);
                await wait();
                assert.equal(at.carrier.value, text.replace('Một hai', '<br>'), name);
            } else {
                (way === 'dragstart' ? clip : key)(place(), way);
                assert.ok(here().endContainer === words && here().endOffset === 7, `${name}, ${way}`);
            }
        }
    }
});

test('an empty line chosen up to the front of a table that holds a video: a letter goes on that line, Delete takes it out', async () => {
    for (const way of ['x', 'Delete']) {
        const at = mount(`<p>Một</p><p><br></p><table><tbody><tr><td>Ba</td><td>${A}</td></tr></tbody></table>`);
        await drawn();
        const line = at.body.querySelectorAll('p')[1];
        at.body.focus();
        const range = doc.createRange();
        range.setStart(line, 0);
        range.setEnd(...front(at.body.querySelector('table')));
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        if (way === 'x') {
            key(line, way);
            assert.ok(here().collapsed && here().startContainer === line);
        } else {
            press(way);
            await wait();
            assert.equal(at.carrier.value.includes('<br>'), false);
            assert.equal(videosIn(at.carrier.value), 'A');
        }
    }
});

test('a video between a line and a table or a rule stays when only the line is chosen', async () => {
    for (const [tag, block] of [['table', '<table><tbody><tr><td>Ba</td><td>x</td></tr></tbody></table>'], ['hr', '<hr>']]) {
        const text = `<p>Một hai</p>${A}${block}<p>Cuối</p>`;
        for (const way of ['Delete', 'cut', 'x']) {
            const at = mount(text);
            await drawn();
            chooseLine(at.body, 'Một hai', ...front(at.body.querySelector(tag)));
            if (way === 'cut') {
                assert.deepEqual(clip(place(), way), {}, tag);
            } else if (way === 'x') {
                key(place(), way);
                assert.equal(here().endContainer.data, 'Một hai', tag);
                continue;
            } else {
                press(way);
            }
            await wait();
            assert.equal(at.carrier.value, text.replace('Một hai', '<br>'), `${tag}, ${way}`);
        }
    }
});

test('typing, Enter and a paste over such a line leave the video too, and a copy after a triple click has the line alone', async () => {
    const text = `<p>Một hai</p>${A}<p>Ba</p>`;
    const line = mount(text);
    await drawn();
    down(line.body.querySelector('p'), { detail: 3 });
    chooseText(line.body, ['Một', 0], ['Ba', 0]);
    assert.deepEqual(clip(place(), 'copy'), {}, 'no video in it: the browser copies what is chosen');
    assert.equal(window.getSelection().toString(), 'Một hai');
    // a letter by itself, and one on its way through an input method: the browser puts it over what is chosen
    for (const letter of ['x', 'Process']) {
        const at = mount(text);
        await drawn();
        chooseText(at.body, ['Một', 0], ['Ba', 0]);
        key(place(), letter);
        assert.equal(window.getSelection().toString(), 'Một hai', letter);
        assert.ok(here().endContainer === at.body.querySelector('p').firstChild, letter);
    }
    for (const [name, act, then] of [
        ['Enter', () => press('Enter'), `<p><br></p><p><br></p>${A}<p>Ba</p>`],
        ['paste', () => clip(place(), 'paste', { 'text/html': '<b>dán</b>' }), `<p><b>dán</b></p>${A}<p>Ba</p>`],
    ]) {
        const at = mount(text);
        await drawn();
        chooseText(at.body, ['Một', 0], ['Ba', 0]);
        act();
        await wait();
        assert.equal(at.carrier.value, then, name);
    }
});

test('what is chosen with Ctrl+A goes with the video at the end; a press or an arrow key after it chooses anew', async () => {
    const text = `<p>Một hai</p>${A}<p><br></p>`;
    for (const [name, then, left] of [
        ['at once', () => {}, ''],
        ['after a press with the other button', (p) => down(p, { button: 2 }), ''],
        ['after a press in the text', (p) => down(p), 'A'],
        ['after an arrow key', (p) => key(p, 'ArrowLeft'), 'A'],
    ]) {
        const at = mount(text);
        await drawn();
        const [line, last] = at.body.querySelectorAll('p');
        at.body.focus();
        ctrlA(line);
        then(line);
        // the range the browser makes, for Ctrl+A and for a triple click on the line alike
        const range = doc.createRange();
        range.setStart(line.firstChild, 0);
        range.setEnd(last, 0);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        press('Delete');
        await wait();
        assert.equal(videosIn(at.carrier.value), left, name);
    }
});

test('a pasted box with a player of any other host, or a playlist, gets no pass around the cleaning', async () => {
    for (const src of ['https://evil.test/embed/AAAAAAAAAAA', 'https://www.youtube.com.evil.test/embed/AAAAAAAAAAA', 'https://www.youtube-nocookie.com/embed/videoseries?list=PLabcdefghij']) {
        const at = await mountAt('<p>Một¦</p>');
        clip(place(), 'paste', { 'text/html': `<div class="video-embed"><iframe src="${src}" allow="camera; microphone" title="x"></iframe></div>` });
        await wait();
        assert.equal(videoCards(at.body).length, 0, src);
        assert.equal(/video-embed|camera/.test(at.carrier.value), false, at.carrier.value);
    }
});

test('a caret or an edge of a selection inside a card is moved out before anything is done with it', async () => {
    const text = `<p>Một</p>${A}<p>Hai</p>`;
    const inside = async (stored = text) => {
        const at = mount(stored);
        await drawn();
        at.body.focus();
        caret(videoCards(at.body)[0], 0);
        assert.equal(inCard(), true);

        return at;
    };
    key((await inside()).body, 'x');
    assert.equal(place().textContent, 'Hai', 'typing');

    await inside();
    doc.dispatchEvent(new window.Event('selectionchange'));
    assert.equal(place().textContent, 'Hai', 'the caret put there');

    const at = await inside();
    (await engine()).execCommand('justifyCenter');
    await wait();
    assert.equal(at.carrier.value, text.replace('<p>Hai', '<p style="text-align: center;">Hai'), 'a command');

    const item = await inside(`<ul><li>${A}</li><li>Hai</li></ul>`);
    (await engine()).execCommand('deleteWordButton');
    assert.equal(inCard(), false, 'after a deletion there is a line of its own to write on');
    await wait();
    assert.equal(item.carrier.value, `<ul><li>${A}<p><br></p></li><li>Hai</li></ul>`);

    const other = await inside();
    const range = doc.createRange();
    range.setStart(other.body.querySelector('p').firstChild, 0);
    range.setEnd(videoCards(other.body)[0], 1);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    assert.equal(clip(place(), 'copy')['text/html'], `<p>Một</p>${A}`, 'a copy');
});

test('Shift+Delete beside a video is the browser’s cut and takes no video', async () => {
    const at = await mountAt(`<p>Một¦</p>${A}<p>Hai</p>`);
    place().dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Delete', code: 'Delete', keyCode: 46, which: 46, shiftKey: true, bubbles: true, cancelable: true }));
    await wait();
    assert.equal(at.carrier.value, at.stored);
    assert.deepEqual(toasts, []);
});

test('a cut in a text that may not be written in puts nothing on the clipboard', async () => {
    const at = mount(`<p>Một</p>${A}<p>Hai</p>`);
    await drawn();
    (await engine()).setReadOnly(true);
    chooseText(at.body, ['Một', 0], ['Hai', 3]);
    assert.deepEqual(clip(place(), 'cut'), {});
    assert.equal(at.carrier.value, `<p>Một</p>${A}<p>Hai</p>`);
});
