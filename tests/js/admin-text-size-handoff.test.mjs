// A text size picked on the sign-in page reaches the admin (partials/theme-boot.blade.php): the head
// script is read from the Blade file and run in a DOM without a browser. Covers adopting the mark into
// the pending buffer, a size of the member's own, a support session, a pending size already there,
// invalid marks and storage that throws.
// `node --test tests/js/admin-text-size-handoff.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const blade = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/theme-boot.blade.php', import.meta.url), 'utf8');
const script = blade.match(/\(function \(\) \{\s*try \{\s*var cfg[\s\S]*?\}\)\(\);/)?.[0];
assert.ok(script, 'the hand-over script is in the blade');

const AXES = { text_size: { attr: 'data-text-size', values: ['md', 'lg', 'xl', 'xxl'] } };

function run({ mark, pending, own = false, support = false, axes = AXES, breakStorage = false }) {
    const dom = new JSDOM('<!doctype html><html></html>', { url: 'https://a.test/admin', runScripts: 'outside-only' });
    const w = dom.window;
    if (mark !== undefined) w.localStorage.setItem('bs-text-size-picked', mark);
    if (pending !== undefined) w.localStorage.setItem('bs-admin-theme-pending', pending);
    w.__adminTheme = { axes, ownTextSize: own, supportSession: support };
    const read = w.Storage.prototype.getItem;
    if (breakStorage) w.Storage.prototype.getItem = () => { throw new Error('blocked'); };
    w.eval(script);
    w.Storage.prototype.getItem = read;
    return { mark: w.localStorage.getItem('bs-text-size-picked'), pending: w.localStorage.getItem('bs-admin-theme-pending') };
}

test('a member with no size of their own adopts the mark through the pending buffer, and the mark goes', () => {
    const r = run({ mark: 'xl' });
    assert.deepEqual(JSON.parse(r.pending), { text_size: 'xl' });
    assert.equal(r.mark, null);
});

test('the mark merges with other pending axes, and a pending text size already there wins', () => {
    assert.deepEqual(JSON.parse(run({ mark: 'lg', pending: '{"scheme":"dark"}' }).pending), { scheme: 'dark', text_size: 'lg' });
    const r = run({ mark: 'lg', pending: '{"text_size":"xxl"}' });
    assert.deepEqual(JSON.parse(r.pending), { text_size: 'xxl' });
    assert.equal(r.mark, null);
});

test('a member with their own size keeps it and the mark still goes', () => {
    const r = run({ mark: 'xl', own: true });
    assert.equal(r.pending, null);
    assert.equal(r.mark, null);
});

test('a support session writes nothing and applies nothing, and the mark still goes', () => {
    const r = run({ mark: 'xl', support: true });
    assert.equal(r.pending, null);
    assert.equal(r.mark, null);
});

test('a mark that is not an allowed level is dropped without a write', () => {
    for (const bad of ['', 'XL', 'huge', '__proto__', '{"a":1}']) {
        const r = run({ mark: bad });
        assert.equal(r.pending, null, bad);
        assert.equal(r.mark, null, bad);
    }
});

test('a corrupt pending buffer is replaced, and a plane without the text size axis takes nothing', () => {
    assert.deepEqual(JSON.parse(run({ mark: 'lg', pending: '["x"]' }).pending), { text_size: 'lg' });
    assert.deepEqual(JSON.parse(run({ mark: 'lg', pending: '{not json' }).pending), { text_size: 'lg' });
    const r = run({ mark: 'lg', axes: {} });
    assert.equal(r.pending, null);
    assert.equal(r.mark, null);
});

test('no mark changes nothing, and blocked storage never throws', () => {
    assert.deepEqual(run({}), { mark: null, pending: null });
    assert.doesNotThrow(() => run({ mark: 'xl', breakStorage: true }));
});
