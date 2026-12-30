// The website switcher's panel (resources/js/admin-site-switcher.js): search without marks, its place, a late or
// lost answer, and where the focus goes. `node --test tests/js/admin-site-switcher.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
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
    assert.equal(panel.failed, 'lost');
    assert.equal(panel.loaded, false);
    assert.equal(panel.busy, false);
    assert.deepEqual(panel.found, []);
    globalThis.fetch = async () => answer(SITES, 'https://a.test/admin/websites/new');
    await panel.load();
    assert.equal(panel.failed, '');
    assert.equal(panel.loaded, true, 'the arrival is said');
    assert.equal(panel.found.length, 3);
    assert.equal(panel.create, 'https://a.test/admin/websites/new');
});

test('an ended session offers the sign-in and a refusal no second try', async () => {
    let sent;
    for (const [status, why, type] of [[401, 'ended'], [0, 'ended', 'opaqueredirect'], [403, 'refused'], [500, 'lost']]) {
        globalThis.fetch = async (url, options) => { sent = options; return { ok: false, status, type }; };
        panel.toggle(button);
        await settled();
        assert.equal(panel.failed, why, `${status} ${type}`);
        assert.equal(sent.redirect, 'manual');
        panel.close(false);
    }
    globalThis.fetch = async () => { throw new TypeError('no network'); };
    panel.toggle(button);
    await settled();
    assert.equal(panel.failed, 'lost');
});

test('the rows of an earlier opening are gone as soon as it opens again', async () => {
    globalThis.fetch = async () => answer(SITES, 'https://a.test/admin/websites/new');
    panel.toggle(button);
    await settled();
    panel.close(false);
    let give;
    globalThis.fetch = () => new Promise((done) => { give = done; });
    panel.toggle(button);
    assert.deepEqual([panel.found, panel.create, panel.busy, panel.loaded], [[], null, true, false]);
    give(answer(SITES.slice(0, 2)));
    await settled();
    assert.equal(panel.found.length, 2);
});

// The menu drawer's trap: it takes the focus back whenever it leaves, until the panel's own trap has started.
function drawer() {
    const { document } = window;
    const box = document.body.appendChild(document.createElement('div'));
    box.append(button);
    const hold = (e) => !box.contains(e.target) && button.focus();
    document.addEventListener('focusin', hold);
    button.focus();
    return () => document.removeEventListener('focusin', hold);
}

test('opened from the menu drawer, the focus goes in once the drawer lets go, however late', async () => {
    const letGo = drawer();
    panel.toggle(button);
    await new Promise((done) => { setTimeout(done, 120); });
    assert.equal(window.document.activeElement.id, 'b', 'the drawer still holds it');
    letGo();
    await new Promise((done) => { setTimeout(done, 60); });
    assert.equal(window.document.activeElement.id, 'p');
});

test('closed before the drawer let go, it takes no focus afterwards', async () => {
    const letGo = drawer();
    panel.toggle(button);
    panel.close(true);
    letGo();
    await new Promise((done) => { setTimeout(done, 60); });
    assert.equal(window.document.activeElement.id, 'b');
});

test('Esc closes the panel alone wherever the focus is, and is left to a dialog over it', () => {
    const esc = (target) => { const e = { target, stopped: 0, stopPropagation: () => e.stopped++ }; panel.escape(e); return e.stopped; };
    assert.equal(esc(button), 0, 'closed: not its key');
    panel.toggle(button);
    window.document.body.insertAdjacentHTML('beforeend', '<div aria-modal="true"><button id="d"></button></div>');
    assert.equal(esc(window.document.getElementById('d')), 0);
    assert.equal(panel.open, true);
    assert.equal(esc(button), 1);
    assert.equal(panel.open, false);
    panel.toggle(button);
    panel.$refs.panel.setAttribute('aria-modal', 'true');
    assert.equal(esc(panel.$refs.panel), 1);
    assert.equal(panel.open, false);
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

test('the panel hears Esc before the menu drawer under it does', () => {
    const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/site-switch-panel.blade.php', import.meta.url), 'utf8');
    assert.ok(view.includes('x-on:keydown.escape.window.capture="escape($event)"'));
});
