// Pasting into the e-mail signature (resources/js/admin-email-signature.js): the words and the basic marks
// come through, nothing else, and the pasted source is read outside the page.
// `node --test tests/js/admin-email-signature-paste.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/settings/email' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.DOMParser = dom.window.DOMParser;
let make = null;
dom.window.Alpine = { data: (name, factory) => { make = factory; } };
await import('../../resources/js/admin-email-signature.js');

function paste(html) {
    let out = null;
    const editor = make({ layout: 'a', html: '', defaults: {} });
    editor.keep = () => {};
    editor.insert = (value) => { out = value; };
    editor.paste({ preventDefault() {}, clipboardData: { getData: (type) => (type === 'text/html' ? html : '') } });

    return out;
}

test('words, basic marks and web addresses are kept; styles and other attributes are not', () => {
    assert.equal(
        paste('<p style="color:red" class="x">Chào <b onclick="a()">bạn</b> <a href="https://a.test" target="_blank">web</a> <a href="javascript:a()">khác</a></p><h1>Tên</h1>'),
        '<p>Chào <b>bạn</b> <a href="https://a.test">web</a> <a>khác</a></p>Tên',
    );
});

test('drawings, frames and scripts are dropped with their content', () => {
    assert.equal(paste('<b>Một</b><svg><title><i>x</i></title><text>x</text></svg><iframe src="https://b.test"></iframe><script>a()</script><template><i>y</i></template>'), '<b>Một</b>');
});

test('the pasted source never becomes part of the page’s own document', () => {
    const made = [];
    const create = document.createElement.bind(document);
    document.createElement = (tag) => {
        const el = create(tag);
        made.push(el);

        return el;
    };
    paste('<b>Một</b><img src="https://b.test/a.png">');
    document.createElement = create;
    assert.ok(made.every((el) => el.innerHTML === ''));
});
