// The writing frame's image sheet (resources/js/admin-rich-editor-image.js) in a DOM without a
// browser: which links it keeps, how it reads a picture already in the document, and that what it
// writes reads back the same (the round trip the server profiles keep, RichTextSanitizerImageSheetTest).
// `node --test tests/js/admin-rich-editor-image.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { ALIGNS, SIZES, applyImage, buildImageSheet, fileName, imageHtml, linkOk, readImage, removeImage, unitOf } from '../../resources/js/admin-rich-editor-image.js';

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

test('leaves a figure that holds more than the picture where it is: a change or a removal touches that picture alone', () => {
    const html = '<figure><img src="a.png" alt="a"><img src="b.png" alt="b"><figcaption>c</figcaption></figure>';
    let body = doc(html);
    const second = body.querySelectorAll('img')[1];
    assert.equal(unitOf(second).figure, null);
    assert.equal(unitOf(second).outer, second);
    assert.equal(readImage(second).caption, '');
    removeImage(second);
    assert.equal(body.innerHTML, '<figure><img src="a.png" alt="a"><figcaption>c</figcaption></figure>');

    body = doc(html);
    applyImage(body.querySelectorAll('img')[1], { alt: 'b', size: 'md', align: 'left' });
    assert.equal(body.innerHTML, '<figure><img src="a.png" alt="a"><img src="b.png" alt="b" data-size="md" data-align="left"><figcaption>c</figcaption></figure>');

    body = doc('<figure><img src="a.png"> chữ <figcaption>c</figcaption></figure>');
    assert.equal(unitOf(body.querySelector('img')).figure, null);
    // its own figure (the picture, its link, one caption) is still the unit
    body = doc('<figure>\n<a href="/x"><img src="a.png"></a>\n<figcaption>c</figcaption></figure>');
    assert.equal(unitOf(body.querySelector('img')).outer.tagName, 'FIGURE');
});

test('names a picture by its file name, even one whose address holds a malformed escape', () => {
    assert.equal(fileName('https://files.test/may%20phay.png?w=1#x'), 'may phay.png');
    assert.equal(fileName('https://files.test/a%zz.png'), 'a%zz.png');
    assert.equal(fileName(''), '');
});

// The sheet is drawn from the page's parts (one shared admin button of each look, the icons) and words.
function parts() {
    const tpl = document.createElement('template');
    const looks = ['opt', 'out', 'danger', 'main'].map((p) => `<button type="button" class="look-${p}" data-p="${p}"${p === 'opt' ? ' aria-pressed="false"' : ''}></button>`);
    const icons = ['ri-image-2', 'ri-close', 'ri-image-add', 'ri-error-warning', 'ri-align-left', 'ri-align-center', 'ri-align-right', 'ri-delete-bin', 'ri-check']
        .map((i) => `<svg class="size-5" data-i="${i}"><path d="M0 0"/></svg>`);
    tpl.innerHTML = looks.join('') + icons.join('');

    return tpl;
}
const words = {
    close: 'Đóng', closeEsc: 'Đóng (Esc)', change: 'Đổi ảnh', pickTitle: 'Chọn ảnh khác', alt: 'Mô tả ảnh', altPh: 'Ví dụ', cap: 'Chú thích', capPh: 'Ảnh: …',
    link: 'Liên kết', linkPh: 'https://', linkBad: 'Liên kết cần https://', size: 'Cỡ', align: 'Căn ảnh', reopen: 'Bấm vào ảnh', remove: 'Xóa ảnh', cancel: 'Hủy', save: 'Lưu',
    sizes: { full: 'Tràn khung', lg: 'Lớn', md: 'Vừa', sm: 'Nhỏ' }, sizeTitles: { full: 'Rộng 100%', lg: 'Rộng 75%', md: 'Rộng 50%', sm: 'Rộng 33%' },
    aligns: { left: 'Trái', center: 'Giữa', right: 'Phải' }, alignTitles: { left: 'Căn trái', center: 'Căn giữa', right: 'Căn phải' },
};

test('draws the sheet with every field named, in the shared button looks', () => {
    const dlg = buildImageSheet(parts(), words, 'bodyHtml');
    assert.equal(dlg.tagName, 'DIALOG');
    assert.equal(dlg.getAttribute('aria-labelledby'), 'rte-img-t-bodyHtml');
    assert.ok(dlg.querySelector('#rte-img-t-bodyHtml[data-rte-img-title]'));
    for (const [key, data] of [['alt', 'alt'], ['cap', 'caption'], ['link', 'link']]) {
        const input = dlg.querySelector(`[data-rte-img-${data}]`);
        assert.equal(input.id, `rte-img-${key}-bodyHtml`);
        assert.equal(dlg.querySelector(`label[for="${input.id}"]`).textContent, words[key]);
        assert.equal(input.placeholder, words[`${key}Ph`]);
    }
    const link = dlg.querySelector('[data-rte-img-link]');
    assert.equal(link.type, 'url');
    assert.equal(link.getAttribute('aria-invalid'), 'false');
    assert.equal(dlg.querySelector('[data-rte-img-link-e]').id, 'rte-img-link-e-bodyHtml');
    assert.equal(dlg.querySelector('[data-rte-img-link-e]').hidden, true);
    assert.deepEqual([...dlg.querySelectorAll('[data-rte-img-size]')].map((b) => [b.dataset.rteImgSize, b.textContent, b.title, b.className, b.getAttribute('aria-pressed')]),
        SIZES.map((s) => [s, words.sizes[s], words.sizeTitles[s], 'look-opt', 'false']));
    assert.deepEqual([...dlg.querySelectorAll('[data-rte-img-align]')].map((b) => [b.dataset.rteImgAlign, b.textContent, b.title, b.className, b.getAttribute('aria-pressed')]),
        ALIGNS.map((a) => [a, words.aligns[a], words.alignTitles[a], 'look-out', 'false']));
    for (const group of dlg.querySelectorAll('[role="group"]')) {
        assert.ok(dlg.querySelector(`#${group.getAttribute('aria-labelledby')}`).textContent.length > 0);
    }
    assert.equal(dlg.querySelector('[data-rte-img-remove]').className, 'look-danger');
    assert.equal(dlg.querySelector('[data-rte-img-remove]').hidden, true);
    assert.equal(dlg.querySelector('[data-rte-img-ok]').className, 'look-main');
    assert.equal(dlg.querySelector('[data-rte-img-pick]').className, 'look-main');
    assert.equal(dlg.querySelectorAll('[data-rte-close]').length, 2);
    assert.equal(dlg.querySelector('[data-p], [data-i]'), null);
});

test('draws the words as text, never as markup', () => {
    const dlg = buildImageSheet(parts(), { ...words, alt: '<img src=x onerror=alert(1)>', sizes: { full: '<b>x</b>' }, closeEsc: '" onclick="alert(1)' }, 'a"b');
    assert.equal(dlg.querySelector('label[for^="rte-img-alt-"]').textContent, '<img src=x onerror=alert(1)>');
    assert.equal(dlg.querySelector('[data-rte-img-size="full"]').textContent, '<b>x</b>');
    assert.equal(dlg.querySelector('[data-rte-close]').getAttribute('title'), '" onclick="alert(1)');
    assert.equal(dlg.querySelectorAll('img').length, 1);
    assert.equal(dlg.querySelector('[onclick], [onerror]'), null);
    assert.equal(dlg.querySelector('[data-rte-img-alt]').id, 'rte-img-alt-a"b');
});
