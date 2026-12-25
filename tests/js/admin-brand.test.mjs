// The admin's brand colour in the page head and its preview (resources/js/admin-brand.js): the last page made
// decides the colour, however the page came back, and a colour chosen is painted over whatever is there.
// `node --test tests/js/admin-brand.test.mjs`.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('<!doctype html><html><head></head><body></body></html>');
const { document } = window;
Object.assign(globalThis, { window, document });
const registered = {};
window.Alpine = { data: (name, make) => { registered[name] = make; } };
const { brandPreview, keepNewestBrand } = await import('../../resources/js/admin-brand.js');

const BLUE = '#2050a0', GREEN = '#056b30';
const block = (at, colour) => `<style data-brand-at="${at}">:root{--color-primary:${colour};}</style>`;
const colour = () => window.getComputedStyle(document.documentElement).getPropertyValue('--color-primary').trim();
const TOKENS = { blue: { 'color-primary': BLUE }, green: { 'color-primary': GREEN, 'color-brand-50': '#eeffee' } };

beforeEach(() => { document.head.innerHTML = '<style>body{margin:0}</style>'; });

test('a page change keeps the block made last, wherever it stands, and touches no other style', () => {
    document.head.innerHTML += block(200, GREEN) + block(100, BLUE); // the older one added last: Back, or a page fetched before the save
    document.dispatchEvent(new window.Event('livewire:navigated'));

    assert.equal(colour(), GREEN);
    assert.equal(document.head.querySelectorAll('style').length, 2);
});

test('of two blocks made at the same moment the later in the page stays, and a page without one is left alone', () => {
    keepNewestBrand();
    assert.equal(document.head.querySelectorAll('style').length, 1);

    document.head.innerHTML += block(100, BLUE) + block(100, GREEN);
    keepNewestBrand();
    assert.equal(colour(), GREEN);
});

test('the chosen colour is painted over a newer block, the one the page was printed with included', () => {
    document.head.innerHTML += block(100, BLUE) + block(200, GREEN);
    const preview = brandPreview(TOKENS);

    preview.paint('blue');
    assert.equal(colour(), BLUE);
    preview.paint('green');
    assert.equal(colour(), GREEN);
    assert.equal(document.head.querySelectorAll('style').length, 4, 'one preview at a time');
});

test('an unknown colour paints nothing, and leaving the page takes the preview away', () => {
    document.head.innerHTML += block(100, BLUE);
    const preview = brandPreview(TOKENS);

    preview.paint('green');
    preview.paint('toString');
    assert.equal(colour(), BLUE);
    preview.paint('green');
    preview.destroy();
    assert.equal(colour(), BLUE);
    assert.equal(document.head.querySelectorAll('style').length, 2);
});

test('a colour that was saved outlives the page, an older page coming back included', () => {
    document.head.innerHTML += block(100, BLUE);
    const preview = brandPreview(TOKENS);

    preview.paint('green');
    preview.keep('green', 200);
    preview.destroy();
    document.head.insertAdjacentHTML('beforeend', block(150, BLUE)); // fetched before the save
    document.dispatchEvent(new window.Event('livewire:navigated'));

    assert.equal(colour(), GREEN);
    assert.equal(document.head.querySelectorAll('style').length, 2);
    preview.keep('toString', 300);
    assert.equal(colour(), GREEN);
});

test('a colour picked while a save is on its way stays painted', () => {
    document.head.innerHTML += block(100, BLUE);
    const preview = brandPreview({ ...TOKENS, plum: { 'color-primary': '#9d174d' } });

    preview.paint('green');
    preview.paint('plum'); // before the answer to saving green
    preview.keep('green', 200);
    assert.equal(colour(), '#9d174d');
    preview.destroy();
    assert.equal(colour(), GREEN);
});

test('the page finds the preview by its name', () => {
    document.dispatchEvent(new window.Event('alpine:init'));
    assert.equal(registered.brandPreview, brandPreview);
});

test('nothing of the preview is data a reactive component would watch', () => {
    assert.deepEqual(Object.values(brandPreview(TOKENS)).filter((value) => typeof value !== 'function'), []);
});
