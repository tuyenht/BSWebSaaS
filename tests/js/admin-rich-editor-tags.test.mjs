// What a writing area takes in (resources/js/admin-rich-editor-tags.js): only the tags a post can have, by a paste, a
// drop and the source view, over the real Jodit. `node --test tests/js/admin-rich-editor-tags.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { clip, doc, drawn, embed, engine, mount, proseAreas, wait, window, YT } from './admin-rich-editor-video-frame.mjs';

const { keepPostTags, pastedText, POST_TAGS, tagEvents } = await import('../../resources/js/admin-rich-editor-tags.js');

const kept = (html) => {
    const box = doc.createElement('div');
    box.innerHTML = html;
    keepPostTags(box);

    return box.innerHTML;
};
const foreign = (root) => [...root.querySelectorAll('*')].map((el) => el.localName).filter((name) => !POST_TAGS.includes(name) && !name.startsWith('jodit'));
const HEAD = '<style>p{color:red}</style><link rel="stylesheet" href="https://b.test/a.css"><meta http-equiv="refresh" content="9"><base href="https://b.test/">'
    + '<title>Tên trang</title><noscript><p>Không chữ</p></noscript><svg><title>Hình</title></svg><template><p>Mẫu</p></template>';
const GONE = /style|link|meta|base|title|noscript|svg|template|form|input|button|color:red|Tên trang|Không chữ|Hình|Mẫu/;
const PAGE = `<html><head>${HEAD}</head><body><!--StartFragment-->${HEAD}<h1>Đầu đề</h1><section>Một <b>đậm</b></section>`
    + '<form action="https://b.test/"><p>Hai</p><input name="x" value="y"><button>Gửi</button></form><ul><li>Ba</li></ul>'
    + '<table><tbody><tr><td>Bốn</td></tr></tbody></table><a href="https://c.test/">Năm</a><!--EndFragment--></body></html>';
const paste = async (area, html, type = 'paste') => {
    area.body.focus();
    const range = doc.createRange();
    range.selectNodeContents(area.body.firstChild);
    range.collapse(false);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    clip(area.body.firstChild, type, { 'text/html': html, 'text/plain': 'chữ' });
    await drawn();
};

test('what belongs to a page, a form or a drawing goes; a post’s own tags stay as they are', () => {
    assert.equal(kept(`${HEAD}<p style="text-align: center">Một</p>`), '<p style="text-align: center">Một</p>');
    const post = '<h2>A</h2><p>B <strong>c</strong><br></p><hr><figure><img src="a.png" alt=""><figcaption>D</figcaption></figure><table><thead><tr><th>E</th></tr></thead><tbody><tr><td colspan="2">F</td></tr></tbody></table>';
    assert.equal(kept(post), post);
});

test('a large heading, a struck word and a table’s foot get the name the post has for them', () => {
    assert.equal(kept('<h1 style="text-align: center">A</h1><h6>B</h6><p><del>c</del><ins>d</ins></p>'), '<h2 style="text-align: center">A</h2><h5>B</h5><p><s>c</s><u>d</u></p>');
    assert.equal(kept('<table><caption>Bảng</caption><tfoot><tr><td>F</td></tr></tfoot></table>'), '<p>Bảng</p><table><tbody><tr><td>F</td></tr></tbody></table>');
});

test('words of any other tag stay, on lines of their own where they had them', () => {
    assert.equal(kept('<section>A</section><section><p>B</p></section><dl><dt>C</dt><dd>D</dd></dl>'), '<p>A</p><p>B</p><p>C</p><p>D</p>');
    assert.equal(kept('<pre>A\nB</pre><p><font color="red">C</font><abbr title="x">D</abbr></p>'), '<p>A<br>B</p><p>CD</p>');
    assert.equal(kept('<a href="https://a.test"><section>A</section><section>B</section></a>'), '<a href="https://a.test">A B</a>');
    assert.equal(kept('<section> </section>').trim(), '');
});

test('words that stand bare in a block that goes keep a line of their own, and nothing is left after it', () => {
    assert.equal(kept('<article><p>A</p>đuôi <b>b</b></article><aside>Bên lề<p>C</p></aside>'), '<p>A</p><p>đuôi <b>b</b></p><p>Bên lề</p><p>C</p>');
    assert.equal(kept('<section>\n<p>A</p>\n</section>'), '<p>A</p>');
    assert.equal(kept('<section><img src="a.png"><p>A</p></section>'), '<p><img src="a.png"></p><p>A</p>');
    assert.equal(kept('<nav><li>A</li><li>B</li></nav><section><figcaption>C</figcaption></section>'), '<li>A</li><li>B</li><figcaption>C</figcaption>');
    assert.equal(kept('<p>Một<section>hai</section>ba</p>'.replace(/<(\/?)p>/g, '<$1h3>')), '<h3>Một hai ba</h3>');
});

test('words of blocks inside a line stay apart, whatever stands between them', () => {
    for (const [from, to] of [
        ['<a><span><header>Một</header></span><span><section>Hai</section></span></a>', '<a><span>Một</span><span> Hai</span></a>'],
        ['<a><x-t><header>Một</header></x-t><x-t><section>Hai</section></x-t></a>', '<a>Một Hai</a>'],
        ['<a><section>Một</section><!-- c --><section>Hai</section></a>', '<a>Một<!-- c --> Hai</a>'],
        ['<h3>Một<a><section>Hai</section></a><b>ba</b></h3>', '<h3>Một<a> Hai </a><b>ba</b></h3>'],
        ['<h3>Một<span>\uFEFF</span><section>Hai</section></h3>', '<h3>Một<span>\uFEFF</span> Hai</h3>'],
        ['<h1>Một<section><header>Hai</header></section>ba</h1>', '<h2>Một Hai ba</h2>'],
        ['<h6>Một<section>Hai</section></h6>', '<h5>Một Hai</h5>'],
        ['<del>Một<section>Hai</section></del>', '<s>Một Hai</s>'],
        ['<strike>Một<section>Hai</section></strike>', '<s>Một Hai</s>'],
        ['<ins>Một<section>Hai</section></ins>', '<u>Một Hai</u>'],
        ['<b>Một\uFEFF<section>Hai</section></b>', '<b>Một\uFEFF Hai</b>'],
        ['<b><img src="a.png"><section>Hai</section></b>', '<b><img src="a.png"> Hai</b>'],
        // a block with nothing in it, in a line and outside one, and words left at the edge of a block that held others
        ['<b>Một<section></section>Hai</b>', '<b>Một Hai</b>'],
        ['<b><span>Một<section></section></span>Hai</b>', '<b><span>Một </span>Hai</b>'],
        ['<b>Một<section>\u200B</section>Hai</b>', '<b>Một \u200BHai</b>'],
        ['Một<section></section>Hai', 'Một Hai'],
        ['<details>Một<section></section>Hai</details>', '<p>Một Hai</p>'],
        ['<p>Một</p><section></section><p>Hai</p>', '<p>Một</p><p>Hai</p>'],
        ['<header><b><h3>Một</h3><section>Hai</section></b></header>Ba', '<b><h3>Một</h3>Hai</b> Ba'],
        ['<header><b><h3>1</h3><section>Hai</section></b><footer><b>Ba<h3>4</h3></b></footer></header>', '<b><h3>1</h3>Hai</b> <b>Ba<h3>4</h3></b>'],
        ['<main><a><h3>1</h3>Hai</a>\n<a>Ba<h3>4</h3></a></main>', '<a><h3>1</h3>Hai</a>\n<a>Ba<h3>4</h3></a>'],
        // no word beside it in its line: nothing is added
        ['<ul><li><p>Một</p><a><section>Hai</section></a></li><li>Ba</li></ul>', '<ul><li><p>Một</p><a>Hai</a></li><li>Ba</li></ul>'],
        ['<b>Một<br><section>Hai</section><br>ba</b>', '<b>Một<br>Hai<br>ba</b>'],
    ]) {
        assert.equal(kept(from), to);
    }
    assert.equal(kept('<section><!-- c --><p>A</p></section>'), '<!-- c --><p>A</p>');
});

test('a table’s foot stands under its rows wherever it was written', () => {
    assert.equal(
        kept('<table><thead><tr><th>A</th></tr></thead><tfoot><tr><td>Tổng</td></tr></tfoot><tbody><tr><td>B</td></tr></tbody></table>'),
        '<table><thead><tr><th>A</th></tr></thead><tbody><tr><td>B</td></tr></tbody><tbody><tr><td>Tổng</td></tr></tbody></table>',
    );
    assert.equal(
        kept('<table><tfoot><tr><td>1</td></tr></tfoot><tfoot><tr><td>2</td></tr></tfoot><tbody><tr><td>B</td></tr></tbody></table>'),
        '<table><tbody><tr><td>B</td></tr></tbody><tbody><tr><td>1</td></tr></tbody><tbody><tr><td>2</td></tr></tbody></table>',
    );
    // a table in a cell has a foot of its own
    assert.equal(
        kept('<table><tfoot><tr><td><table><tfoot><tr><td>1</td></tr></tfoot><tbody><tr><td>A</td></tr></tbody></table></td></tr></tfoot><tbody><tr><td>B</td></tr></tbody></table>'),
        '<table><tbody><tr><td>B</td></tr></tbody><tbody><tr><td><table><tbody><tr><td>A</td></tr></tbody><tbody><tr><td>1</td></tr></tbody></table></td></tr></tbody></table>',
    );
});

test('the engine’s own tags stay only where the engine puts them', () => {
    assert.equal(kept('<p><jodit-foo>A</jodit-foo><jodit>B</jodit><jodit-media>C</jodit-media></p>'), '<p>ABC</p>');
    const wrapped = '<jodit data-jodit-temp="1"><iframe></iframe></jodit>';
    assert.equal(kept(wrapped), wrapped);
});

test('the parts of a very long block are moved a few at a time, as a call takes only so many', () => {
    const kinds = [[window.Element.prototype, 'append'], [window.DocumentFragment.prototype, 'append'], [window.Element.prototype, 'replaceWith'], [window.CharacterData.prototype, 'replaceWith']];
    const real = kinds.map(([on, name]) => on[name]);
    let most = 0;
    kinds.forEach(([on, name], i) => (on[name] = function (...args) {
        most = Math.max(most, args.length);

        return real[i].apply(this, args);
    }));
    try {
        assert.equal(kept(`<pre>${'a\n'.repeat(500)}</pre>`).match(/<br>/g).length, 500);
        assert.equal(kept(`<form>${'<br>'.repeat(500)}<h1>A</h1></form><h1>${'<br>'.repeat(500)}</h1>`).match(/<br>/g).length, 1000);
    } finally {
        kinds.forEach(([on, name], i) => (on[name] = real[i]));
    }
    assert.ok(most > 0 && most < 5, `${most}`);
});

test('many blocks in one line are each looked at once, not once for every other', () => {
    const real = Object.getOwnPropertyDescriptor(window.Node.prototype, 'previousSibling');
    let steps = 0;
    Object.defineProperty(window.Node.prototype, 'previousSibling', { ...real, get() {
        steps += 1;

        return real.get.call(this);
    } });
    try {
        for (const one of ['<section></section>', '<section></section><!-- c -->', '<span><section><b></b></section></span>', '<section>a</section>']) {
            steps = 0;
            kept(`<a>Một${one.repeat(400)}</a>`);
            assert.ok(steps > 0 && steps < 400 * 12, `${one}: ${steps}`);
        }
    } finally {
        Object.defineProperty(window.Node.prototype, 'previousSibling', real);
    }
});

test('a text that cannot be cleaned is not left to the browser', () => {
    const event = new window.Event('paste', { cancelable: true });
    const real = doc.implementation.createHTMLDocument;
    doc.implementation.createHTMLDocument = () => {
        throw new Error('full');
    };
    try {
        assert.throws(() => tagEvents().processPaste(event, '<p>A</p>'), /full/);
    } finally {
        doc.implementation.createHTMLDocument = real;
    }
    assert.ok(event.defaultPrevented);
});

test('the clipboard’s text is read outside the page, and nothing in it runs', () => {
    const made = [];
    const create = doc.createElement;
    doc.createElement = function (...args) {
        const el = create.apply(this, args);
        made.push(el);

        return el;
    };
    const out = pastedText('<p onclick="a()">Một</p><img src="https://b.test/a.png" onerror="a()"><iframe srcdoc="<p>x</p>"></iframe>', doc);
    doc.createElement = create;
    assert.equal(out, '<p>Một</p><img src="https://b.test/a.png">');
    assert.deepEqual(made, []);
    assert.equal(pastedText('1 < 2 & 3', doc), '1 < 2 & 3');
});

const ACTING = 'x-data="{}" x-init="a()" x-on:click="a()" @click="a()" :class="b" wire:init="a" wire:click="a" onclick="a()"';

test('of a pasted tag only its address comes in, and what the next steps read', () => {
    const plain = (html) => pastedText(html, doc);
    assert.equal(plain(`<p ${ACTING} class="d" id="e" style="position:fixed;color:red" tabindex="0" contenteditable="false" data-rte-cmd="undo">Một</p>`), '<p>Một</p>');
    assert.equal(plain(`<a href="https://c.test/" target="_top" ping="https://b.test/" ${ACTING}>Hai</a><img src="a.png" srcset="b.png 2x" usemap="#m">`), '<a href="https://c.test/">Hai</a><img src="a.png">');
    assert.equal(plain('<a href=" java\tscript:a()">Ba</a><a href="vbscript:a">Bốn</a><iframe src="data:text/html,a"></iframe>'), '<a>Ba</a><a>Bốn</a>');
    assert.equal(plain('<a href="mailto:a@b.test">Năm</a><img src="data:image/png;base64,AA==">'), '<a href="mailto:a@b.test">Năm</a><img src="data:image/png;base64,AA==">');
    // Word's lists, the wrapper of Google Docs, and a video
    assert.equal(plain('<p style="color:red;mso-list:l0 level1 lfo1;position:fixed">A</p>'), '<p style="mso-list:l0 level1 lfo1">A</p>');
    assert.equal(plain('<b style="font-weight:normal" id="docs-internal-guid-1">A</b>'), '<b id="docs-internal-guid-1">A</b>');
    const video = `<div class="video-embed video-embed--16x9"><iframe src="${YT}" allowfullscreen="" loading="lazy"></iframe></div>`;
    assert.equal(plain(video.replace('video-embed ', 'fixed video-embed ').replace('<iframe', `<iframe name="n" ${ACTING}`)), video);
});

test('a text that holds only the end of a tag, or a remark, is read outside the page too', () => {
    assert.equal(pastedText('</x>A', doc), 'A');
    assert.equal(pastedText('<?x>A', doc), 'A');
    assert.equal(pastedText('1 < 2 & 3', doc), '1 < 2 & 3');
});

test('a mark that the engine takes out later hides no address', () => {
    assert.equal(pastedText('<a href="java\uFEFFscript:a()">A</a>', doc), '<a>A</a>');
});

test('an address of the same site stays, whatever word it begins with', () => {
    for (const address of ['data-sheet.html', 'database/a', 'javascript-co-ban.html', '/vbscript', '#data']) {
        assert.equal(pastedText(`<a href="${address}">A</a>`, doc), `<a href="${address}">A</a>`);
    }
});

test('the address of a video pasted alone becomes its frame, and only a plain one does', async () => {
    const pasted = async (address) => {
        const area = mount('<p>Chữ</p>');
        await paste(area, address);

        return [area.body.querySelector('iframe')?.getAttribute('src') ?? null, area.body.querySelector('a')?.textContent ?? null];
    };
    assert.deepEqual(await pasted('https://www.youtube.com/watch?v=SxwkhMy4Ywo&pp=ygUD%3D%3D'), ['https://www.youtube.com/embed/SxwkhMy4Ywo', null]);
    assert.deepEqual(await pasted('https://youtu.be/SxwkhMy4Ywo?si=a'), ['https://www.youtube.com/embed/SxwkhMy4Ywo', null]);
    assert.deepEqual(await pasted('https://vimeo.com/123456789/abc123'), ['https://player.vimeo.com/video/123456789/abc123', null]);
    for (const address of ['https://www.youtube.com/watch?v=Sxw%22khM', 'https://www.youtube.com/watch?v=Sxw%', 'https://www.youtube.com/@kenh', 'https://c.test/a?v=1']) {
        assert.deepEqual(await pasted(address), [null, address]);
    }
});

test('a frame that is no player of YouTube or Vimeo is left out, whatever way it comes in', () => {
    for (const address of ['https://a.test/x', '//a.test/www.youtube.com/embed/a', 'https://www.youtube.com.a.test/embed/a', 'http://a.test/?//player.vimeo.com/video/1', '/a', '\u00A0//player.vimeo.com/video/123456789', 'https://Player.Vimeo.com/video/123456789']) {
        assert.equal(kept(`<p>A</p><iframe src="${address}"></iframe>`), '<p>A</p>');
        assert.equal(pastedText(`<p>A</p><iframe src="${address}"></iframe>`, doc), '<p>A</p>');
    }
    for (const address of [YT, 'https://www.youtube-nocookie.com/embed/videoseries?list=PLa', '//player.vimeo.com/video/123456789', ' HTTPS://player.vimeo.com/video/123456789 ']) {
        assert.equal(pastedText(`<iframe src="${address}"></iframe>`, doc), `<iframe src="${address}"></iframe>`);
    }
    assert.equal(pastedText(`<iframe src="\n${YT}"></iframe>`, doc), `<iframe src="${YT}"></iframe>`);
});

test('what only the page’s own step reads has gone after it, and an address holds no line break', () => {
    const event = { preventDefault() {} };
    const after = (html, more) => tagEvents(more).processPaste(event, html);
    assert.equal(after(`<iframe src="${YT}" title="a" allow="camera" loading="lazy" allowfullscreen=""></iframe>`), `<iframe src="${YT}"></iframe>`);
    assert.equal(after('<p data-bs-mixed="" contenteditable="false" tabindex="0" role="button" title="a">A</p>'), '<p>A</p>');
    assert.equal(after('<jodit data-jodit-temp="1" contenteditable="false" role="button"><p>A</p></jodit>').replace(/<\/?jodit>/g, ''), '<p>A</p>');
    // the step may take its own mark away first
    assert.equal(after('<p data-bs-mixed="" contenteditable="false" role="button">A</p>', { processPaste: (_, html) => html.replace(' data-bs-mixed=""', '') }), '<p>A</p>');
    let given = '';
    after(`<div class="video-embed"><iframe src="${YT}" title="a"></iframe></div>`, {
        processPaste: (_, html) => {
            given = html;
        },
    });
    assert.ok(given.includes('title="a"'));
    assert.equal(after('<a href="https://c.test/\n\u200B\na">A</a>'), '<a href="https://c.test/\u200Ba">A</a>');
});

test('a step that fails leaves the copied text to nobody', () => {
    const event = new window.Event('paste', { cancelable: true });
    const { processPaste } = tagEvents({
        processPaste: () => {
            throw new Error('a');
        },
    });
    assert.throws(() => processPaste(event, '<p>A</p>'));
    assert.ok(event.defaultPrevented);
});

test('of the clipboard’s remarks only the two that bound the copied part come in', () => {
    assert.equal(pastedText('<!--a--><!--StartFragment--><p>Một<!--b--></p><!--EndFragment--><!--c-->', doc), '<!--StartFragment--><p>Một</p><!--EndFragment-->');
});

test('a changed source leaves no attribute that acts', async () => {
    assert.equal(kept(`<p ${ACTING} style="color:red">Một</p><section ${ACTING}>Hai</section><iframe srcdoc="a"></iframe>`), '<p style="color:red">Một</p><p>Hai</p><iframe></iframe>');
    const area = mount('<p>Chữ</p>');
    (await engine()).value = `<p ${ACTING} style="color:red">Một</p>`;
    await wait();
    assert.equal(area.body.innerHTML, '<p style="color:red">Một</p>');
});

test('an element that goes loses its acting attributes too, and so does the one that is cleaned', () => {
    const box = doc.createElement('div');
    box.innerHTML = `<details ${ACTING}>A</details><video ${ACTING}></video><section ${ACTING}><p>B</p></section>`;
    const all = [box, ...box.querySelectorAll('*')];
    box.setAttribute('onclick', 'a()');
    keepPostTags(box);
    assert.deepEqual(all.flatMap((el) => [...el.attributes].map(({ name }) => name)), []);
    assert.equal(box.innerHTML, '<p>A</p><p>B</p>');
});

test('a pasted frame comes in empty or not at all, and no kept value holds what looks like a tag', () => {
    assert.equal(pastedText(`<iframe src="${YT}"><p>A</p></iframe>`, doc), `<iframe src="${YT}"></iframe>`);
    assert.equal(pastedText('<p>A</p><iframe src="javascript:a()"></iframe><iframe></iframe>', doc), '<p>A</p>');
    assert.equal(pastedText('<a href="https://c.test/<b>?q=1">A</a><img src="a<b>.png">', doc), '<a href="https://c.test/%3Cb%3E?q=1">A</a><img src="a%3Cb%3E.png">');
});

test('when none of the copied tags can stay, its words come in', async () => {
    for (const [html, plain, want] of [
        ['<math><mi>x</mi></math>', 'x < 1 & y', 'x &lt; 1 &amp; y'],
        ['<svg><text>A</text></svg>', 'Một\r\nHai', 'Một<br>Hai'],
        ['<textarea>A</textarea>', '  ', ''],
        ['<svg></svg><p>Ba</p>', 'Khác', '<p>Ba</p>'],
        ['<svg></svg><img src="a.png">', 'Khác', '<img src="a.png">'],
    ]) {
        assert.equal(tagEvents().processPaste({ preventDefault() {}, clipboardData: { getData: () => plain } }, html), want);
    }
    const area = mount('<p>Chữ</p>');
    await paste(area, '<svg><text>A</text></svg>');
    assert.equal(area.body.textContent.replace(/\uFEFF/g, ''), 'Chữchữ');
});

for (const [name, type] of [['a paste', 'paste'], ['a drop from another page', 'drop']]) {
    test(`${name} brings in only a post’s tags, with its headings, lists, tables and links`, async () => {
        const area = mount('<p>Chữ</p>');
        await paste(area, PAGE, type);
        assert.deepEqual(foreign(area.body), []);
        assert.doesNotMatch(area.text(), GONE);
        for (const part of ['<h2>Đầu đề</h2>', '<b>đậm</b>', '<p>Hai</p>', '<li>Ba</li>', '<td>Bốn</td>', 'href="https://c.test/"']) {
            assert.ok(area.text().includes(part), `${part} in ${area.text()}`);
        }
    });
}

/** What a drop of `data` on `at` does: true when the page takes it over from the browser. */
const dropped = (at, data) => {
    const event = new window.Event('drop', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', { value: { files: [], types: Object.keys(data), getData: (t) => data[t] || '' } });
    at.dispatchEvent(event);

    return event.defaultPrevented;
};
const from = (at, name, init = {}) => at.dispatchEvent(new window.MouseEvent(name, { bubbles: true, ...init }));

/** Two text areas of the page builder, over the real engine. */
const cards = (simple = false) => {
    mount('<p>Chữ</p>');
    const root = doc.createElement('div');
    root.innerHTML = `<div data-pv-card${simple ? ' data-pv-simple' : ''} data-pv-now="&lt;p&gt;Chữ&lt;/p&gt;"><div data-pv-area></div><input type="hidden" data-pv-sync></div>`.repeat(2);
    doc.body.append(root);
    const areas = proseAreas(root);

    return { bodies: [...root.querySelectorAll('.jodit-wysiwyg')], end: () => (areas.destroy(), root.remove()) };
};

test('what is dragged inside the area is the browser’s to move, and so are plain words', () => {
    const at = mount('<p>Chữ</p>').body.firstChild;
    from(at, 'dragstart');
    assert.equal(dropped(at, { 'text/html': '<p>Chữ</p>' }), false);
    assert.equal(dropped(at, { 'text/plain': 'chữ' }), false);
    assert.equal(dropped(at, { 'text/html': '<p>Chữ</p>' }), true);
});

test('words dragged from one area of the page to another move, and the next drop from outside is cleaned again', () => {
    const { bodies: [one, two], end } = cards();
    from(one.firstChild, 'dragstart');
    from(two.firstChild, 'mousemove', { buttons: 1 });
    assert.equal(dropped(two.firstChild, { 'text/html': '<p>Chữ</p>' }), false);
    // dropped outside every area, and the words that left told nobody the drag was over
    from(one.firstChild, 'dragstart');
    from(doc.body, 'mousemove');
    assert.equal(dropped(two.firstChild, { 'text/html': '<p>Chữ</p>' }), true);
    // given up with a key: the end is told, and no mouse has moved since
    from(one.firstChild, 'dragstart');
    from(one.firstChild, 'dragend', { buttons: 1 });
    assert.equal(dropped(two.firstChild, { 'text/html': '<p>Chữ</p>' }), true);
    end();
});

for (const type of ['paste', 'drop']) {
    test(`a text area of the page builder takes in only a post’s tags by a ${type}`, async () => {
        const { bodies: [body], end } = cards();
        await paste({ body }, PAGE, type);
        assert.deepEqual(foreign(body), []);
        assert.doesNotMatch(body.innerHTML, GONE);
        assert.ok(body.innerHTML.includes('<h2>Đầu đề</h2>') && body.innerHTML.includes('<p>Hai</p>'), body.innerHTML);
        end();
    });
}

test('the address of a video stays a link in a simple text, which holds no video', async () => {
    const address = 'https://youtu.be/SxwkhMy4Ywo';
    for (const [simple, want] of [[true, [null, address]], [false, ['https://www.youtube.com/embed/SxwkhMy4Ywo', undefined]]]) {
        const { bodies: [body], end } = cards(simple);
        await paste({ body }, address);
        await wait();
        assert.deepEqual([body.querySelector('iframe')?.getAttribute('src') ?? null, body.querySelector('a')?.textContent], want, body.innerHTML);
        end();
    }
});

test('an area that cannot be written in takes no drop, and the browser puts nothing in it', async () => {
    const at = mount('<p>Chữ</p>').body.firstChild;
    (await engine()).setReadOnly(true);
    assert.equal(dropped(at, { 'text/html': '<p>Hai</p>' }), true);
    await drawn();
    assert.equal(doc.querySelector('.jodit-wysiwyg').textContent, 'Chữ');
});

test('text from Word keeps its headings, lists, tables and links', async () => {
    const area = mount('<p>Chữ</p>');
    await paste(area, `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word"><head><meta name=Generator content="Microsoft Word 15"><style>p.MsoNormal{margin:0}</style></head><body lang=VI><!--StartFragment-->
<h1>Báo giá<o:p></o:p></h1><p class=MsoNormal>Kính gửi <b>anh</b><o:p>&nbsp;</o:p></p>
<p class=MsoListParagraphCxSpFirst style='mso-list:l0 level1 lfo1'><![if !supportLists]><span style='mso-list:Ignore'>·<span>&nbsp; </span></span><![endif]>Mục một<o:p></o:p></p>
<p class=MsoListParagraphCxSpLast style='mso-list:l0 level1 lfo1'><![if !supportLists]><span style='mso-list:Ignore'>·<span>&nbsp; </span></span><![endif]>Mục hai<o:p></o:p></p>
<table class=MsoTableGrid><tr><td width=10><p class=MsoNormal>Ô</p></td></tr></table><p class=MsoNormal><a href="https://c.test/">Liên kết</a></p><!--EndFragment--></body></html>`);
    assert.deepEqual(foreign(area.body), []);
    for (const part of ['<h2>Báo giá', '<b>anh</b>', '<li>Mục một', '<li>Mục hai', '<p>Ô</p></td>', '<a href="https://c.test/">Liên kết</a>']) {
        assert.ok(area.text().includes(part), `${part} in ${area.text()}`);
    }
    assert.doesNotMatch(area.text(), /Mso|·|o:p|StartFragment/);
});

test('the source view puts only a post’s tags into the text, and a video stays a card', async () => {
    const area = mount('<p>Chữ</p>');
    const editor = await engine();
    editor.value = `${HEAD}<h1>Một</h1><form><p>Hai</p></form>${embed(YT)}`;
    await wait();
    assert.deepEqual(foreign(area.body).filter((name) => name !== 'input'), []);
    assert.equal(area.body.querySelectorAll('input').length, 1); // the card's own button
    assert.equal(area.body.querySelectorAll('[data-bs-card]').length, 1);
    assert.equal(area.text(), `<h2>Một</h2><p>Hai</p>${embed(YT)}`);
});

test('a video is pasted as a card beside what goes', async () => {
    const area = mount('<p>Chữ</p>');
    await paste(area, `<noscript>${embed(YT)}</noscript><section>Một</section>${embed(YT)}`);
    assert.equal(area.body.querySelectorAll('[data-bs-card]').length, 1);
    assert.ok(area.text().includes('<p>Một</p>'));
    assert.doesNotMatch(area.text(), /noscript|section/);
});
