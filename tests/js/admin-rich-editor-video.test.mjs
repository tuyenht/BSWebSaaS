// The video card of the writing frame (resources/js/admin-rich-editor-video.js and its wiring in
// admin-rich-editor.js), over the real Jodit: what is stored keeps its form, the player never loads in
// the writing area, and «Lưu thay đổi» / «Xóa» act on the card that was pressed. What is chosen
// and then cut, copied, pasted or typed over is in admin-rich-editor-video-carry.test.mjs: two files, as CI ends
// one after 60 s. `node --test tests/js/admin-rich-editor-video.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    A, B, C, OTHER, PLAYLIST, SAID, TEXT, VIMEO, WORDS, YT, calls, caret, click, doc, drawn, embed, here,
    inCard, key, listeners, mount, mountAt, place, press, proseAreas, toasts, undo, video, videosIn, wait, window,
} from './admin-rich-editor-video-frame.mjs';

const { holdVideos, releaseVideos, videoCards, videoLine, cardBeside } = video;

test('a held text gives back the stored one byte for byte, and no frame in it has an address to load', () => {
    for (const stored of [TEXT, embed(OTHER, ' video-embed--1x1'), '<p>chữ</p>', '<iframe src="https://www.youtube.com/embed/abcde"></iframe>', embed('https://evil.test/x')]) {
        assert.equal(releaseVideos(holdVideos(stored, WORDS)), stored);
    }
    const held = holdVideos(TEXT, WORDS);
    assert.equal(holdVideos(held, WORDS), held);
    const box = doc.createElement('div');
    box.innerHTML = held;
    assert.equal(videoCards(box).length, 3);
    assert.equal(box.querySelectorAll('iframe').length, 0);
});

test('the line of a card names the provider and only the options that are on', () => {
    assert.equal(videoLine(YT, 'video-embed', WORDS), 'YouTube · 16:9');
    assert.equal(videoLine(VIMEO.replaceAll('&amp;', '&'), 'video-embed video-embed--4x3', WORDS), 'Vimeo · tự phát · tắt tiếng · phát lại liên tục · 4:3');
    assert.equal(videoLine(OTHER.replaceAll('&amp;', '&'), 'video-embed video-embed--1x1', WORDS), 'YouTube · ẩn thanh điều khiển · 1:1');
});

test('opening a post and touching nothing changes nothing, and no player loads in the writing area', async () => {
    const at = mount();
    await wait();
    assert.equal(videoCards(at.body).length, 3);
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
    assert.equal(at.body.querySelectorAll('jodit').length, 0);
    assert.equal(at.text(), TEXT);
    click(at.body.querySelector('p'));
    at.body.dispatchEvent(new window.Event('blur'));
    await wait();
    assert.equal(at.carrier.value, TEXT);
    assert.equal(at.inputs(), 0);
});

test('a press on a card asks the server with that frame’s address and shape, and takes the right one of two alike', async () => {
    const at = mount();
    await wait();
    const [first, second, third] = videoCards(at.body);
    click(second);
    assert.deepEqual(calls.at(-1).slice(2), [VIMEO.replaceAll('&amp;', '&'), 'video-embed video-embed--4x3']);
    click(third);
    const [id, token, src] = calls.at(-1);
    assert.equal(id, 'c1');
    assert.equal(src, YT);

    listeners['admin-editor-replace-video']({ edit: token - 1, html: null, ...SAID });
    assert.equal(videoCards(at.body).length, 3, 'an answer to an older press changes nothing');

    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER), ...SAID });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(OTHER)}<p>Ba</p>`);
    assert.ok(videoCards(at.body)[0] === first, 'the twin is left alone');
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
    assert.deepEqual(toasts, [SAID.saved]);

    await undo();
    assert.equal(at.carrier.value, TEXT);
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
});

test('«Xóa video», «Xóa» on the card and the keys take out exactly that video, and undo brings it back', async () => {
    const without = `<p>Một</p><p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(YT)}<p>Ba</p>`;
    const ways = {
        dialog: (at) => {
            click(videoCards(at.body)[0]);
            listeners['admin-editor-replace-video']({ edit: calls.at(-1)[1], html: null, ...SAID });
        },
        press: (at) => {
            const del = videoCards(at.body)[0].querySelector('[data-bs-card-del]');
            assert.ok(del, videoCards(at.body)[0].outerHTML);
            click(del);
        },
        focused: (at) => key(videoCards(at.body)[0], 'Delete'),
        backspace: (at) => {
            const p = at.body.querySelectorAll('p')[1];
            caret(p.firstChild, 0);
            key(p, 'Backspace');
        },
        forward: (at) => {
            const p = at.body.querySelector('p');
            caret(p.firstChild, p.textContent.length);
            key(p, 'Delete');
        },
    };
    for (const [name, way] of Object.entries(ways)) {
        const at = mount();
        await wait();
        way(at);
        await wait();
        assert.equal(at.carrier.value, without, name);
        await undo();
        assert.equal(at.carrier.value, TEXT, name);
    }
});

test('Backspace inside words, or past a picture, leaves the video alone', () => {
    const box = doc.createElement('div');
    box.innerHTML = holdVideos(`${embed(YT)}<p>Hai<img src="/a.png"></p>`, WORDS);
    doc.body.replaceChildren(box);
    const p = box.querySelector('p');
    assert.equal(cardBeside(box, caret(p.firstChild, 1), 'Backspace'), null);
    assert.equal(cardBeside(box, caret(p, 2), 'Backspace'), null);
    assert.ok(cardBeside(box, caret(p.firstChild, 0), 'Backspace') === videoCards(box)[0]);
    assert.ok(cardBeside(box, caret(box, 1), 'Backspace') === videoCards(box)[0]);
});

test('Enter and Space open the focused card; a closed dialog gives the focus back to it', async () => {
    const at = mount();
    await wait();
    const card = videoCards(at.body)[2];
    assert.equal(card.tabIndex, 0);
    key(card, 'Enter');
    key(card, ' ');
    assert.equal(calls.length, 2);
    listeners['admin-editor-video-closed']();
    assert.ok(doc.activeElement === card);
});

test('a frame redrawn under an open dialog finds the video in the same text, and says so when the text is another', async () => {
    let at = mount();
    await wait();
    click(videoCards(at.body)[2]);
    let token = calls.at(-1)[1];
    at = mount();
    await wait();
    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER), ...SAID });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${embed(YT)}<p>Hai</p>${embed(VIMEO, ' video-embed--4x3')}${embed(OTHER)}<p>Ba</p>`);

    at = mount();
    await wait();
    click(videoCards(at.body)[0]);
    token = calls.at(-1)[1];
    const newer = `<p>Khác</p>${embed(YT)}`;
    listeners['admin-editor-set-html']({ target: 'bodyHtml', html: newer });
    toasts.length = 0;
    listeners['admin-editor-replace-video']({ edit: token, html: embed(OTHER), ...SAID });
    await wait();
    assert.equal(at.text(), newer);
    assert.deepEqual(toasts, [SAID.gone]);
});

test('a video put in goes in as a card, with a paragraph after it to write on', async () => {
    const at = mount('<p>Một</p>');
    await wait();
    caret(at.body.querySelector('p').firstChild, 3);
    at.body.focus();
    listeners['admin-editor-insert-html']({ html: embed(YT) });
    await wait();
    assert.equal(videoCards(at.body).length, 1);
    assert.equal(at.body.querySelectorAll('iframe').length, 0);
    assert.ok(at.carrier.value.includes(embed(YT)), at.carrier.value);
    assert.equal(videoCards(at.body)[0].nextElementSibling?.tagName, 'P');
});

test('Backspace and Delete take a video from the place right beside it', async () => {
    const taken = {
        'start of the text after it': ['Backspace', `${A}<p>¦Hai</p>`],
        'in bold there': ['Backspace', `${A}<p><strong>¦Hai</strong></p>`],
        'end of the text before it': ['Delete', `<p>Một¦</p>${A}<p>Hai</p>`],
        'in its own list item': ['Delete', `<ul><li>Hai¦${A}</li><li>Ba</li></ul>`],
    };
    for (const [name, [k, text]] of Object.entries(taken)) {
        const at = await mountAt(text);
        press(k);
        await wait();
        assert.equal(at.carrier.value, at.stored.replace(A, ''), name);
        assert.deepEqual(toasts.splice(0), [WORDS.removed], name);
    }
});

test('Backspace and Delete leave a video when anything at all stands between it and the caret', async () => {
    const kept = {
        'a kept space between': ['Backspace', `${A}<p>&nbsp;¦Hai</p>`],
        'a plain space between': ['Backspace', `${A}<p>Hai</p><p> ¦<b>x</b></p>`],
        'a line break between': ['Backspace', `${A}<p><br>¦Hai</p>`],
        'a line break before it': ['Delete', `<p>Một¦<br></p>${A}<p>Hai</p>`],
        'a space before it': ['Delete', `<p>Một¦&nbsp;</p>${A}<p>Hai</p>`],
        'the second item of a list': ['Backspace', `${A}<ul><li>Một</li><li>¦Hai</li></ul>`],
        'an item of the list before it': ['Delete', `<ul><li>Một</li><li>Hai¦</li></ul>${A}`],
        'an empty cell': ['Backspace', `${A}<table><tbody><tr><td><br></td><td>x</td></tr><tr><td><br></td><td>¦y</td></tr></tbody></table>`],
        'the last cell before it': ['Delete', `<table><tbody><tr><td>x</td><td>y¦</td></tr></tbody></table>${A}`],
        'a rule between': ['Backspace', `${A}<hr><p>¦Hai</p>`],
        'a picture between': ['Backspace', `${A}<p><img src="/a.png">¦Hai</p>`],
        'the middle of a word': ['Backspace', `${A}<p>Ha¦i</p>`],
    };
    for (const [name, [k, text]] of Object.entries(kept)) {
        const at = await mountAt(text);
        press(k);
        assert.equal(videosIn(at.text()), 'A', name);
        assert.deepEqual(toasts, [], name);
        assert.equal(inCard(), false, name);
    }
});

test('a key takes one video of two that touch', async () => {
    const at = await mountAt(`<p>Một</p>${A}${B}<p>¦Hai</p>`);
    press('Backspace');
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${A}<p>Hai</p>`);
});

test('after a video is taken out the caret is with the text beside it, and the next video goes there', async () => {
    const top = '<p>Đầu</p><p>Giữa</p>';
    // [the text, which video, the text the caret is on, the stored text once C is put in]
    const places = {
        'text after it': [`${top}${A}<p>Ba</p>`, 0, 'Ba', `${top}${C}<p>Ba</p>`],
        'the last thing': [`${top}${A}`, 0, 'Giữa', `${top}${C}<p><br></p>`],
        'the first of two': [`${top}${A}${B}<p>Ba</p>`, 0, 'Giữa', `${top}${C}<p><br></p>${B}<p>Ba</p>`],
        'the first thing': [`${A}<p>Ba</p>`, 0, 'Ba', `${C}<p>Ba</p>`],
        'the only thing': [A, 0, '', `${C}<p><br></p>`],
        'one of only two': [A + B, 1, '', `${A}${C}<p><br></p>`],
        'in a list item': [`<p>Đầu</p><ul><li>x${A}</li><li>y</li></ul>`, 0, 'x', `<p>Đầu</p><ul><li>x${C}<p><br></p></li><li>y</li></ul>`],
    };
    const ways = {
        press: (card) => click(card.querySelector('[data-bs-card-del]')),
        dialog: (card) => {
            click(card);
            listeners['admin-editor-replace-video']({ edit: calls.at(-1)[1], html: null, ...SAID });
        },
        key: (card) => key(card, 'Delete'),
    };
    for (const [name, [text, n, words, then]] of Object.entries(places)) {
        // every way ends in the same removal: all of them once, then one
        for (const [way, take] of Object.entries(ways).slice(0, name === 'text after it' ? 3 : 1)) {
            const at = mount(text);
            await drawn();
            take(videoCards(at.body)[n]);
            await wait();
            assert.equal(place().textContent.replace(/[\u200B\uFEFF]/g, ''), words, `${name}, ${way}`);
            assert.equal(inCard(), false, `${name}, ${way}`);
            listeners['admin-editor-insert-html']({ html: C });
            await wait();
            assert.equal(at.carrier.value, then, `${name}, ${way}`);
            assert.equal(inCard(), false, `${name}, ${way}`);
        }
    }
});

test('a video put in parts the line it is put into, and never lands in another video’s box', async () => {
    const at = await mountAt('<p>Một¦ hai</p>');
    listeners['admin-editor-insert-html']({ html: A });
    listeners['admin-editor-insert-html']({ html: B });
    await wait();
    assert.equal(at.carrier.value, `<p>Một</p>${A}${B}<p> hai</p>`);
    assert.equal(videoCards(at.body).length, 2);

    // a caret the browser leaves inside a card
    const other = mount(`<p>Một</p>${A}<p>Hai</p>`);
    await wait();
    other.body.focus();
    caret(videoCards(other.body)[0], 0);
    listeners['admin-editor-insert-html']({ html: B });
    await wait();
    assert.equal(other.carrier.value, `<p>Một</p>${A}${B}<p>Hai</p>`);
});

test('a box with words, a picture or a second video in it is no card: all of it stays, untouched and after an edit', async () => {
    const player = A.slice('<div class="video-embed">'.length, -'</div>'.length);
    const boxes = [
        `<div class="video-embed">${player}chữ gõ nhầm chỗ</div>`,
        `<div class="video-embed">${player}<p>Một dòng</p><img src="/a.png"></div>`,
        `<div class="video-embed video-embed--4x3">${player}${B.slice('<div class="video-embed">'.length)}`,
        `<div class="video-embed">${player}${B}</div>`,
    ];
    for (const box of boxes) {
        const text = `<p>Một</p>${box}<p>Hai</p>`;
        assert.equal(releaseVideos(holdVideos(text, WORDS)), text);
        const at = mount(text);
        await wait();
        assert.equal(at.carrier.value, text);
        assert.equal(at.inputs(), 0);
        const outer = at.body.querySelector('.video-embed');
        assert.equal(outer.hasAttribute('data-bs-card'), false);
        assert.equal(outer.hasAttribute('data-bs-mixed'), true, 'marked for the styles that show all of it');
        click(outer);
        assert.equal(calls.length, 0);
        at.body.querySelector('p').append('!');
        at.body.dispatchEvent(new window.Event('input', { bubbles: true }));
        await wait();
        const now = at.carrier.value;
        assert.ok(now.startsWith('<p>Một!</p>'), now);
        assert.equal(videosIn(now), videosIn(text));
        assert.equal(doc.createRange().createContextualFragment(now).textContent, doc.createRange().createContextualFragment(text).textContent.replace('Một', 'Một!'));
        assert.equal(now.includes('data-bs-'), false);
    }
});

test('a playlist, a channel’s live page and a player of another host stay plain frames', async () => {
    const plain = [
        PLAYLIST,
        embed('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?list=PLabcdefghij'),
        embed('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?playlist=aaaaaaaaaaa,bbbbbbbbbbb'),
        embed('https://www.youtube.com/embed/live_stream?channel=UCabcdefghij'),
        embed('https://evil.test/embed/x'),
    ];
    for (const box of plain) {
        assert.equal(holdVideos(box, WORDS), box);
        const at = mount(`<p>Một</p>${box}`);
        await wait();
        assert.equal(videoCards(at.body).length, 0);
        assert.equal(at.carrier.value, `<p>Một</p>${box}`);
        assert.equal(at.inputs(), 0);
    }
    // a video that repeats is its own playlist
    assert.ok(holdVideos(embed('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?loop=1&amp;playlist=SxwkhMy4Ywo'), WORDS).includes('data-bs-card'));
});

test('while the text may not be written in, a press and a key on a card do nothing', async () => {
    const { Jodit } = await import('jodit');
    const text = `<p>Một</p>${A}<p>Hai</p>`;
    for (const lock of ['readonly', 'disabled', 'read-only later']) {
        const at = mount(text, lock === 'read-only later' ? '' : ` ${lock}`);
        if (lock === 'read-only later') {
            Object.values(Jodit.instances).at(-1).setReadOnly(true);
        }
        await wait();
        const [card] = videoCards(at.body);
        click(card);
        click(card.querySelector('[data-bs-card-del]'));
        key(card, 'Enter');
        key(card, 'Delete');
        await wait();
        assert.equal(calls.length, 0, lock);
        assert.deepEqual(toasts, [], lock);
        assert.equal(at.text(), text, lock);
        assert.equal(at.carrier.value, text, lock);
    }
});

test('the source view shows the stored form, and what is written there comes back as a card', async () => {
    const { Jodit } = await import('jodit');
    const at = mount(`<p>Một</p>${A}`);
    await wait();
    const editor = Object.values(Jodit.instances).at(-1);
    editor.setMode(Jodit.constants.MODE_SOURCE);
    await wait();
    assert.equal(editor.value, `<p>Một</p>${A}`);
    const area = doc.querySelector('.jodit-source textarea, textarea.jodit-source__mirror');
    assert.equal(area.value, `<p>Một</p>${A}`);
    area.value = `<p>Hai</p>${B}<p>Ba</p>`;
    area.dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait();
    editor.setMode(Jodit.constants.MODE_WYSIWYG);
    await wait();
    assert.equal(videoCards(at.body).length, 1);
    assert.equal(at.carrier.value, `<p>Hai</p>${B}<p>Ba</p>`);
});

test('the page builder’s text areas know no cards: a video there is a plain frame, and the text stays as it was', async () => {
    const text = `<p>Chữ</p>${A}`;
    doc.body.innerHTML = '<div id="root"><div data-pv-card><button type="button" data-pv-cmd="bold"></button><div data-pv-area></div><input type="hidden" data-pv-sync></div></div>';
    const root = doc.getElementById('root');
    const field = root.querySelector('[data-pv-sync]');
    root.firstElementChild.dataset.pvNow = text;
    field.value = text;
    const engine = proseAreas(root);
    await wait();
    const body = root.querySelector('.jodit-wysiwyg');
    assert.equal(videoCards(body).length, 0);
    assert.equal(body.querySelectorAll('jodit-media').length, 0);
    // the wrapper that gives a player its drag handles there
    assert.equal(body.querySelector('iframe').parentElement.nodeName, 'JODIT');
    assert.equal(field.value, text);
    engine.destroy();
});

test('«Xóa» on a card leaves the caret where the writer had it in the text beside', async () => {
    const at = await mountAt(`<p>Mộ¦t</p>${A}<p>Hai</p>`);
    const del = videoCards(at.body)[0].querySelector('[data-bs-card-del]');
    assert.equal(del.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true })), false, 'the press takes no focus');
    click(del);
    await wait();
    assert.equal(at.carrier.value, '<p>Một</p><p>Hai</p>');
    assert.deepEqual([place().textContent, here().startOffset], ['Một', 2]);
});

test('after a video is changed the next one goes beside it, wherever the caret was before', async () => {
    const at = await mountAt(`<p>Đầ¦u</p><p>Một</p>${A}<p>Hai</p>`);
    click(videoCards(at.body)[0]);
    listeners['admin-editor-replace-video']({ edit: calls.at(-1)[1], html: B, ...SAID });
    await wait();
    listeners['admin-editor-insert-html']({ html: C });
    await wait();
    assert.equal(at.carrier.value, `<p>Đầu</p><p>Một</p>${B}${C}<p>Hai</p>`);
});

test('a cell or a list item left with nothing keeps an empty line to write on', async () => {
    for (const text of [`<ul><li>${A}</li><li>Ba</li></ul>`, `<table><tbody><tr><td>${A}</td><td>x</td></tr></tbody></table>`]) {
        const at = mount(text);
        await drawn();
        click(at.body.querySelector('[data-bs-card-del]'));
        await wait();
        assert.equal(at.carrier.value, text.replace(A, '<br>'));
    }
});

test('an answer for a pressed video does nothing once the dialog was opened to put in another', async () => {
    const at = mount(`<p>Một</p>${A}<p>Hai</p>`);
    await drawn();
    click(videoCards(at.body)[0]);
    const token = calls.at(-1)[1];
    click(doc.querySelector('[data-rte-cmd="embedVideo"]'));
    listeners['admin-editor-replace-video']({ edit: token, html: null, ...SAID });
    await wait();
    assert.equal(at.text(), `<p>Một</p>${A}<p>Hai</p>`);
    assert.deepEqual(toasts, []);
});
