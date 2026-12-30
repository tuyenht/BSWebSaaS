// The website switcher's panel (resources/js/admin-site-switcher.js): search without marks, its place, a late or
// lost answer, and where the focus goes. `node --test tests/js/admin-site-switcher.test.mjs`.
import assert from 'node:assert/strict';
import { register } from 'node:module';
import { beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

// The part imports its styles, which the build takes out; here they are an empty module.
register(
    'data:text/javascript,' +
        encodeURIComponent("export async function load(url, ctx, next) { return url.endsWith('.css') ? { format: 'module', source: '', shortCircuit: true } : next(url, ctx); }"),
);

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin' });
globalThis.window = window;
globalThis.CustomEvent = window.CustomEvent;
const { bsSiteButton, bsSiteSwitcher, spotOf } = await import('../../resources/js/admin-site-switcher.js');

const SITES = [
    { name: 'An Vinh', domain: 'anvinh.example', current: true, url: 'https://a.test/admin' },
    { name: 'Nhà hàng Sen Vàng', domain: 'senvang.example', current: false, url: 'https://senvang.example/admin' },
    { name: 'Đo Đo', domain: 'quan.example', current: false, url: 'https://quan.example/admin' },
];
const answer = (sites = SITES, create = null) => ({ ok: true, json: async () => ({ sites, create }) });
let sheet;
let panel;
let button;

beforeEach(() => {
    sheet = false;
    window.matchMedia = () => ({ matches: sheet });
    window.document.body.innerHTML = '<button id="b"></button><div id="p" tabindex="-1"></div>';
    button = window.document.getElementById('b');
    button.getBoundingClientRect = () => ({ left: 12, bottom: 130, width: 200 });
    panel = bsSiteSwitcher({ url: 'https://a.test/admin/websites/mine', lang: 'vi' });
    panel.$refs = { panel: window.document.getElementById('p') };
    panel.$nextTick = (fn) => fn();
    globalThis.fetch = async () => answer();
});

const settled = () => new Promise((done) => { setTimeout(done, 5); });

test('the search finds a name without its marks, and an address', async () => {
    panel.toggle(button);
    await settled();
    assert.equal(panel.found.length, 3);
    for (const [words, name] of [['sen vang', 'Nhà hàng Sen Vàng'], ['NHÀ HÀNG', 'Nhà hàng Sen Vàng'], ['do do', 'Đo Đo'], ['quan.ex', 'Đo Đo']]) {
        panel.q = words;
        assert.deepEqual(panel.found.map((site) => site.name), [name], words);
    }
    panel.q = 'không có';
    assert.equal(panel.none, true);
});

test('it stands under its button, inside the window; narrow, it is a sheet with no place of its own', () => {
    assert.deepEqual(spotOf({ left: 12, bottom: 130 }, 1280, 800), { left: '12px', top: '136px', maxHeight: '480px' });
    assert.deepEqual(spotOf({ left: 1200, bottom: 700 }, 1280, 800), { left: '972px', top: '706px', maxHeight: '220px' });
    sheet = true;
    panel.toggle(button);
    assert.equal(panel.sheet, true);
    assert.deepEqual(panel.spot, {});
});

test('it opens on itself, asks again at every opening, and gives the focus back', async () => {
    let asked = 0;
    globalThis.fetch = async () => { asked++; return answer(); };
    panel.toggle(button);
    assert.equal(window.document.activeElement.id, 'p');
    await settled();
    panel.toggle(button);
    assert.equal(panel.open, false);
    await settled();
    assert.equal(window.document.activeElement.id, 'b');
    panel.toggle(button);
    await settled();
    assert.equal(asked, 2);
});

test('a lost answer says so and shows no row; the next try fills the list', async () => {
    globalThis.fetch = async () => ({ ok: false, status: 503 });
    panel.toggle(button);
    await settled();
    assert.equal(panel.failed, true);
    assert.equal(panel.busy, false);
    assert.deepEqual(panel.found, []);
    globalThis.fetch = async () => answer(SITES, 'https://a.test/admin/websites/new');
    await panel.load();
    assert.equal(panel.failed, false);
    assert.equal(panel.found.length, 3);
    assert.equal(panel.create, 'https://a.test/admin/websites/new');
});

test('an answer that comes after the panel closed changes nothing', async () => {
    let give;
    globalThis.fetch = () => new Promise((done) => { give = done; });
    panel.toggle(button);
    panel.close(false);
    give(answer());
    await settled();
    assert.deepEqual(panel.sites, []);
    assert.equal(panel.open, false);
});

test('the current website closes the panel; another one is a plain link', async () => {
    panel.toggle(button);
    await settled();
    let stopped = 0;
    const press = { preventDefault: () => stopped++ };
    panel.pick(press, SITES[1]);
    assert.equal(stopped, 0);
    assert.equal(panel.open, true);
    panel.pick(press, SITES[0]);
    assert.equal(stopped, 1);
    assert.equal(panel.open, false);
});

test('only the button that opened it says it is open', async () => {
    const one = Object.assign(bsSiteButton(), { $root: button });
    const other = Object.assign(bsSiteButton(), { $root: window.document.getElementById('p') });
    one.init();
    other.init();
    panel.toggle(button);
    assert.deepEqual([one.open, other.open], [true, false]);
    panel.close(false);
    assert.deepEqual([one.open, other.open], [false, false]);
    one.destroy();
    other.destroy();
});
