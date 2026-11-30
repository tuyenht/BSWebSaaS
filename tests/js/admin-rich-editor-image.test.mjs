// The writing frame's image sheet (resources/js/admin-rich-editor-image.js) in a DOM without a
// browser: which links it keeps, how it reads a picture already in the document, and that what it
// writes reads back the same (the round trip the server profiles keep, RichTextSanitizerImageSheetTest).
// `node --test tests/js/admin-rich-editor-image.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { ALIGNS, SIZES, applyImage, imageHtml, linkOk, readImage, removeImage, unitOf } from '../../resources/js/admin-rich-editor-image.js';

const { document } = new JSDOM('<!doctype html><html><body></body></html>').window;

function doc(html) {
    const body = document.createElement('div');
    body.innerHTML = html;

    return body;
}

test('keeps no link, an https or http address, or a path inside the website', () => {
    for (const ok of ['', '   ', 'https://an-vinh.vn/san-pham', 'http://a.test/x?y=1#z', '/lien-he', '/', ' /tin-tuc ']) {
        assert.equal(linkOk(ok), true, ok);
    }
});

test('refuses every other link the sheet could be given', () => {
    const bad = [
        'javascript:alert(1)', 'JAVASCRIPT:alert(1)', ' javascript:alert(1)', 'data:text/html,<b>x</b>', 'vbscript:msgbox(1)',
        '//evil.test/x', 'https://', 'https:// a', 'lien-he', 'mailto:a@b.test', 'ftp://a.test', 'https://a.test/ b', '/x y',
    ];
    for (const value of bad) {
        assert.equal(linkOk(value), false, value);
    }
});

test('reads a bare picture with the defaults: full width, centred, no caption or link', () => {
    const img = doc('<p><img src="https://f.test/a.png" alt="Máy phay"></p>').querySelector('img');
    assert.deepEqual(readImage(img), { src: 'https://f.test/a.png', alt: 'Máy phay', caption: '', link: '', size: 'full', align: 'center' });
});

test('reads the caption, the link, the size and the alignment of a picture', () => {
    const img = doc('<figure><a href="/x"><img src="a.png" data-size="sm" data-align="right"></a><figcaption> Ảnh  <b>xưởng</b> </figcaption></figure>').querySelector('img');
    assert.deepEqual(readImage(img), { src: 'a.png', alt: '', caption: 'Ảnh xưởng', link: '/x', size: 'sm', align: 'right' });
});

test('ignores a size or alignment outside its list', () => {
    const img = doc('<img src="a.png" data-size="huge" data-align="middle">').querySelector('img');
    assert.equal(readImage(img).size, 'full');
    assert.equal(readImage(img).align, 'center');
});

test('writes the shape the server keeps, and escapes every value', () => {
    assert.equal(
        imageHtml({ src: 'https://f.test/a.png', alt: 'a "b" <c>', caption: 'x & <y>', link: '/lien-he?a=1&b=2', size: 'md', align: 'left' }),
        '<figure><a href="/lien-he?a=1&amp;b=2"><img src="https://f.test/a.png" alt="a &quot;b&quot; &lt;c&gt;" data-size="md" data-align="left"></a><figcaption>x &amp; &lt;y&gt;</figcaption></figure>',
    );
    assert.equal(imageHtml({ src: 'a.png', alt: '', caption: '', link: '', size: 'full', align: 'center' }), '<img src="a.png" data-size="full" data-align="center">');
});

test('never writes a link the sheet would refuse', () => {
    assert.equal(imageHtml({ src: 'a.png', link: 'javascript:alert(1)' }), '<img src="a.png" data-size="full" data-align="center">');
});

test('round-trips every size, alignment, caption and link', () => {
    for (const size of SIZES) {
        for (const align of ALIGNS) {
            for (const caption of ['', 'Chú thích']) {
                for (const link of ['', 'https://a.test/', '/x']) {
                    const values = { src: 'https://f.test/a.png', alt: 'Mô tả', caption, link, size, align };
                    const body = doc(imageHtml(values));
                    assert.deepEqual(readImage(body.querySelector('img')), values);
                }
            }
        }
    }
});

test('changes a picture in place: adds and removes the caption and the link', () => {
    const body = doc('<p>trước</p><img src="https://f.test/a.png" width="300" height="200" alt="a"><p>sau</p>');
    let img = applyImage(body.querySelector('img'), { alt: 'b', caption: 'Chú thích', link: '/x', size: 'sm', align: 'right' });
    assert.equal(body.innerHTML, '<p>trước</p><figure><a href="/x"><img src="https://f.test/a.png" alt="b" data-size="sm" data-align="right"></a><figcaption>Chú thích</figcaption></figure><p>sau</p>');
    img = applyImage(img, { alt: 'b', caption: '', link: '', size: 'lg', align: 'center' });
    assert.equal(body.innerHTML, '<p>trước</p><img src="https://f.test/a.png" alt="b" data-size="lg" data-align="center"><p>sau</p>');
    assert.equal(unitOf(img).outer, img);
});

test('keeps a caption\'s own formatting while its words stay the same', () => {
    const body = doc('<figure><img src="a.png"><figcaption>Ảnh <b>xưởng</b></figcaption></figure>');
    applyImage(body.querySelector('img'), { caption: 'Ảnh xưởng', size: 'md', align: 'left' });
    assert.equal(body.querySelector('figcaption').innerHTML, 'Ảnh <b>xưởng</b>');
    applyImage(body.querySelector('img'), { caption: 'Mới', size: 'md', align: 'left' });
    assert.equal(body.querySelector('figcaption').innerHTML, 'Mới');
});

test('changes the picture itself when another one was chosen', () => {
    const body = doc('<img src="a.png" alt="x">');
    applyImage(body.querySelector('img'), { src: 'b.png', alt: 'x', size: 'full', align: 'center' });
    assert.equal(body.querySelector('img').getAttribute('src'), 'b.png');
});

test('takes a picture out with its link and caption', () => {
    const body = doc('<p>a</p><figure><a href="/x"><img src="a.png"></a><figcaption>c</figcaption></figure><p>b</p>');
    removeImage(body.querySelector('img'));
    assert.equal(body.innerHTML, '<p>a</p><p>b</p>');
});

test('leaves a link that holds more than the picture where it is', () => {
    const body = doc('<p><a href="/x">chữ <img src="a.png"></a></p>');
    const { link, outer } = unitOf(body.querySelector('img'));
    assert.equal(link, null);
    assert.equal(outer.tagName, 'IMG');
});
