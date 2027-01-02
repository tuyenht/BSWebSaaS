// The product group beside a search box of a header row (<select class="sf-rw__cat">) in the storefront script: a
// search carries the group a visitor picked and can see, and no empty or hidden one.
// In a DOM without a browser: `node --test tests/js/sf-search-group.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!doctype html><html lang="vi"><body><form id="search"><select class="sf-rw__cat" name="danh-muc"><option value="">Tất cả</option><option value="may-cua">Máy cưa</option></select><input name="q" value="cưa"></form>
    <form id="other"><input name="danh-muc" value=""></form></body></html>`, { url: 'https://a.test/' });
const w = dom.window;
w.matchMedia = () => ({ matches: false, addEventListener() {} });
for (const name of ['window', 'document', 'location', 'navigator', 'CustomEvent', 'matchMedia', 'localStorage']) {
    Object.defineProperty(globalThis, name, { value: w[name], configurable: true, writable: true });
}
await import('../../resources/js/storefront.js');

const group = w.document.querySelector('.sf-rw__cat');

/** What a browser sends: the form's fields, after its `formdata` event. */
function sent(id, { value = '', onScreen = true } = {}) {
    group.value = value;
    Object.defineProperty(group, 'offsetParent', { value: onScreen ? w.document.body : null, configurable: true });
    const form = w.document.getElementById(id);
    const formData = new w.FormData(form);
    form.dispatchEvent(Object.assign(new w.Event('formdata', { bubbles: true }), { formData }));
    return Object.fromEntries(formData);
}

test('the group a visitor picked goes with the words', () => {
    assert.deepEqual(sent('search', { value: 'may-cua' }), { 'danh-muc': 'may-cua', q: 'cưa' });
});

test('no group picked: no empty group in the address', () => {
    assert.deepEqual(sent('search'), { q: 'cưa' });
});

test('a group on a screen that hides the choice is not sent, and is still chosen when it shows again', () => {
    assert.deepEqual(sent('search', { value: 'may-cua', onScreen: false }), { q: 'cưa' });
    assert.equal(group.value, 'may-cua');
    assert.equal(group.disabled, false);
});

test('another form keeps its own fields', () => {
    assert.deepEqual(sent('other'), { 'danh-muc': '' });
});
