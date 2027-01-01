// What a writing area takes in (resources/js/admin-rich-editor-tags.js): only the tags a post can have, by a paste, a
// drop and the source view, over the real Jodit. `node --test tests/js/admin-rich-editor-tags.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { clip, doc, drawn, embed, engine, mount, wait, window, YT } from './admin-rich-editor-video-frame.mjs';

const { keepPostTags, pastedText, POST_TAGS } = await import('../../resources/js/admin-rich-editor-tags.js');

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
    assert.equal(kept('<section>A</section><section><p>B</p></section><dl><dt>C</dt><dd>D</dd></dl>'), '<p>A</p><p>B</p> <p>C</p><p>D</p>');
    assert.equal(kept('<pre>A\nB</pre><p><font color="red">C</font><abbr title="x">D</abbr></p>'), '<p>A<br>B</p><p>CD</p>');
    assert.equal(kept('<a href="https://a.test"><section>A</section><section>B</section></a>'), '<a href="https://a.test">A B </a>');
    assert.equal(kept('<section> </section>').trim(), '');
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
    assert.equal(out, '<p>Một</p><img src="https://b.test/a.png"><iframe></iframe>');
    assert.deepEqual(made, []);
    assert.equal(pastedText('1 < 2 & 3', doc), '1 < 2 & 3');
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

test('what is dragged inside the area is the browser’s to move, and so are plain words', async () => {
    const area = mount('<p>Chữ</p>');
    const drop = (data) => {
        const event = new window.Event('drop', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'dataTransfer', { value: { files: [], types: Object.keys(data), getData: (t) => data[t] || '' } });
        area.body.firstChild.dispatchEvent(event);

        return event.defaultPrevented;
    };
    area.body.firstChild.dispatchEvent(new window.Event('dragstart', { bubbles: true }));
    assert.equal(drop({ 'text/html': '<p>Chữ</p>' }), false);
    assert.equal(drop({ 'text/plain': 'chữ' }), false);
    assert.equal(drop({ 'text/html': '<p>Chữ</p>' }), true);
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
    assert.equal(area.text(), `<h2>Một</h2><p>Hai</p> ${embed(YT)}`);
});

test('a video is pasted as a card beside what goes', async () => {
    const area = mount('<p>Chữ</p>');
    await paste(area, `<noscript>${embed(YT)}</noscript><section>Một</section>${embed(YT)}`);
    assert.equal(area.body.querySelectorAll('[data-bs-card]').length, 1);
    assert.ok(area.text().includes('<p>Một</p>'));
    assert.doesNotMatch(area.text(), /noscript|section/);
});
